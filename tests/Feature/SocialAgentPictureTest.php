<?php

namespace Tests\Feature;

use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\Card\CardRenderer;
use App\Domain\Social\Agent\Card\CardText;
use App\Domain\Social\Agent\Picture\PictureChain;
use App\Domain\Social\Agent\Picture\PictureFailed;
use App\Domain\Social\Agent\Picture\PictureMaker;
use App\Domain\Social\Agent\Picture\PictureNormalizer;
use App\Domain\Social\Agent\Picture\PicturePrompt;
use App\Domain\Social\Agent\Picture\PictureResult;
use App\Domain\Social\Agent\Picture\ProviderParking;
use App\Domain\Social\Agent\Picture\Sources\PictureSource;
use App\Domain\Social\Agent\Picture\Sources\SourceUnavailable;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The picture chain (Hugging Face -> Cloudflare -> Pollinations -> designed card) and the card itself. No real network: every request is faked,
 * a request nobody faked fails the test. Every key in here is a made-up word.
 */
class SocialAgentPictureTest extends TestCase
{
    /** @var list<string> */
    private array $temp = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'social_agent.picture.order' => ['huggingface', 'cloudflare', 'pollinations', 'card'],
            'social_agent.picture.size' => 1080,
            'social_agent.picture.timeout' => 5,
            'social_agent.picture.park_minutes' => 360,
            'social_agent.hf.token' => 'bem-test-hf-key',
            'social_agent.hf.models' => ['black-forest-labs/FLUX.1-schnell', 'stabilityai/stable-diffusion-xl-base-1.0'],
            'social_agent.hf.base' => 'https://hf.test/models',
            'social_agent.cf.account' => 'abcdef0123456789abcdef0123456789',
            'social_agent.cf.token' => 'bem-test-cf-key',
            'social_agent.cf.model' => '@cf/black-forest-labs/flux-1-schnell',
            'social_agent.cf.base' => 'https://cf.test/client/v4',
            'social_agent.pollinations.enabled' => true,
            'social_agent.pollinations.base' => 'https://poll.test',
        ]);

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->temp as $file) {
            @unlink($file);
        }
        $this->travelBack();

        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function draft(array $over = []): AgentDraft
    {
        return AgentDraft::fromArray($over + [
            'headline' => 'Teachers get their evenings back',
            'caption' => 'A short caption.',
            'hashtags' => ['#ScholarClone', '#Schools', '#Teachers'],
            'cta' => 'Book a demo',
            'image_prompt' => 'A friendly teacher at a desk in a bright classroom, flat illustration',
            'kicker' => 'For busy schools',
            'icon' => 'school',
            'motif' => 'books',
            'theme' => 'navy',
            'product' => 'ScholarClone',
        ]);
    }

    /** A picture big enough to count as one (noise does not compress): well over 8 KB. */
    private function image(string $type = 'jpeg', int $w = 480, int $h = 360): string
    {
        $im = imagecreatetruecolor($w, $h);
        mt_srand(11);
        for ($y = 0; $y < $h; $y += 4) {
            for ($x = 0; $x < $w; $x += 4) {
                imagefilledrectangle($im, $x, $y, $x + 3, $y + 3, (int) imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
        }
        ob_start();
        match ($type) {
            'png' => imagepng($im),
            'webp' => imagewebp($im, null, 90),
            default => imagejpeg($im, null, 90),
        };

        return (string) ob_get_clean();
    }

    private function jpegResponse(?string $bytes = null): mixed
    {
        return Http::response($bytes ?? $this->image(), 200, ['Content-Type' => 'image/jpeg']);
    }

    private function cloudflareResponse(?string $bytes = null): mixed
    {
        return Http::response(['result' => ['image' => base64_encode($bytes ?? $this->image('png'))], 'success' => true, 'errors' => []], 200);
    }

    /** A file that starts like a PNG and says it is $w x $h pixels (nothing real inside): what a hostile service could send. */
    private function claimedPng(int $w, int $h): string
    {
        return "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.pack('NN', $w, $h)."\x08\x06\x00\x00\x00".pack('N', 0).str_repeat("\x00", 9000);
    }

    /** A real PNG of $w x $h pixels that is a few KB (flat colour and a few lines). */
    private function flatPng(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, (int) imagecolorallocate($im, 30, 90, 200));
        mt_srand(5);
        imagesetthickness($im, 3);
        for ($i = 0; $i < 400; $i++) {
            imageline($im, mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, $w), mt_rand(0, $h), (int) imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
        }
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /** A picture source that does whatever the test hands it. */
    private function source(string $name, callable $generate): PictureSource
    {
        return new class($name, $generate) implements PictureSource
        {
            public function __construct(private string $name, private $generate)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function configured(): bool
            {
                return true;
            }

            public function generate(string $prompt, int $size, int $timeoutSeconds): string
            {
                return ($this->generate)($prompt);
            }
        };
    }

    private function chain(): PictureChain
    {
        return app(PictureChain::class);
    }

    private function keep(PictureResult $result): PictureResult
    {
        $this->temp[] = $result->path;

        return $result;
    }

    /** @return list<string> the host of each request, in the order they were sent */
    private function hosts(): array
    {
        return Http::recorded()->map(fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_HOST))->values()->all();
    }

    private function assertSquareJpeg(PictureResult $result, int $size = 1080): void
    {
        $this->assertFileExists($result->path);
        $info = getimagesize($result->path);
        $this->assertNotFalse($info);
        $this->assertSame([$size, $size, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);
        $this->assertSame('image/jpeg', $result->mime);
        $this->assertSame([$size, $size], [$result->width, $result->height]);
    }

    // ---------------------------------------------------------------- the chain

    public function test_the_chain_can_be_resolved_and_asks_the_sources_in_order_then_draws_the_card(): void
    {
        $this->assertInstanceOf(PictureChain::class, $this->chain());
        $this->assertInstanceOf(PictureMaker::class, $this->chain());

        Http::fake([
            'hf.test/*' => Http::response('server error', 500),
            'cf.test/*' => Http::response(['success' => false, 'errors' => [['message' => 'internal']]], 500),
            'poll.test/*' => Http::response('busy', 503),
        ]);

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        $this->assertSame(['hf.test', 'cf.test', 'poll.test'], $this->hosts(), 'huggingface -> cloudflare -> pollinations');
        $this->assertSame('card', $result->provider);
        $this->assertSame('Hugging Face did not answer, Cloudflare did not answer, Pollinations did not answer, so the card was used.', $result->note);
        $this->assertSquareJpeg($result);
    }

    public function test_the_first_working_source_wins_and_later_ones_are_not_asked(): void
    {
        Http::fake(['hf.test/*' => $this->jpegResponse()]);

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        $this->assertSame('huggingface', $result->provider);
        $this->assertNull($result->note);
        $this->assertSame(['hf.test'], $this->hosts());
        $this->assertSquareJpeg($result);
    }

    public function test_huggingface_sends_the_documented_request(): void
    {
        Http::fake(['hf.test/*' => $this->jpegResponse()]);

        $this->keep($this->chain()->make($this->draft(), 'photo', 6));

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://hf.test/models/black-forest-labs/FLUX.1-schnell'
                && $request->hasHeader('Authorization', 'Bearer bem-test-hf-key')
                && ($body['parameters'] ?? null) === ['num_inference_steps' => 4]
                && str_ends_with((string) ($body['inputs'] ?? ''), PicturePrompt::SUFFIX)
                && mb_strlen((string) $body['inputs']) <= 600;
        });
    }

    public function test_huggingface_402_parks_it_and_the_next_call_does_not_contact_it(): void
    {
        Http::fake([
            'hf.test/*' => Http::response('{"error":"You have exceeded your monthly included credits for Inference Providers."}', 402),
            'cf.test/*' => $this->cloudflareResponse(),
        ]);

        $first = $this->keep($this->chain()->make($this->draft(), 'auto', 6));
        $this->assertSame('cloudflare', $first->provider);
        $this->assertTrue((new ProviderParking())->isParked('huggingface'));
        $this->assertSame('credit', (new ProviderParking())->reason('huggingface'));

        $second = $this->keep($this->chain()->make($this->draft(), 'auto', 6));
        $this->assertSame('cloudflare', $second->provider);
        $this->assertSame(['hf.test', 'cf.test', 'cf.test'], $this->hosts(), 'the second run went straight to Cloudflare');
    }

    public function test_a_body_that_says_the_credit_is_used_parks_the_source_whatever_the_status(): void
    {
        Http::fake([
            'hf.test/*' => Http::response('Monthly included credits are used up', 403),
            'cf.test/*' => $this->cloudflareResponse(),
        ]);

        $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        $this->assertSame('credit', (new ProviderParking())->reason('huggingface'), 'the sentence wins over the 403');
    }

    public function test_a_refused_key_is_skipped_and_rested(): void
    {
        Http::fake([
            'hf.test/*' => Http::response('Unauthorized', 401),
            'cf.test/*' => $this->cloudflareResponse(),
        ]);

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));
        $this->assertSame('cloudflare', $result->provider);
        $this->assertSame('rejected', (new ProviderParking())->reason('huggingface'));

        $this->keep($this->chain()->make($this->draft(), 'auto', 6));
        $this->assertSame(['hf.test', 'cf.test', 'cf.test'], $this->hosts());
    }

    public function test_a_model_that_was_removed_hands_over_to_the_next_model(): void
    {
        Http::fake([
            'hf.test/models/black-forest-labs/*' => Http::response('Not Found', 404),
            'hf.test/models/stabilityai/*' => $this->jpegResponse(),
        ]);

        $result = $this->keep($this->chain()->make($this->draft(), 'photo', 6));

        $this->assertSame('huggingface', $result->provider);
        $urls = Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->values()->all();
        $this->assertSame(['https://hf.test/models/black-forest-labs/FLUX.1-schnell', 'https://hf.test/models/stabilityai/stable-diffusion-xl-base-1.0'], $urls);
    }

    public function test_a_429_rests_huggingface_for_a_short_while_only(): void
    {
        Http::fake(['hf.test/*' => Http::response('slow down', 429), 'cf.test/*' => $this->cloudflareResponse()]);

        $this->keep($this->chain()->make($this->draft(), 'auto', 6));
        $this->assertSame('busy', (new ProviderParking())->reason('huggingface'));

        $this->travel(6)->minutes();
        $this->assertFalse((new ProviderParking())->isParked('huggingface'), 'five minutes, not six hours');
    }

    public function test_cloudflare_base64_json_is_decoded_and_the_body_is_only_prompt_and_steps(): void
    {
        config(['social_agent.picture.order' => ['cloudflare', 'card']]);
        // a wide PNG: the chain must crop it to a square JPEG
        Http::fake(['cf.test/*' => $this->cloudflareResponse($this->image('png', 640, 360))]);

        $result = $this->keep($this->chain()->make($this->draft(), 'photo', 6));

        $this->assertSame('cloudflare', $result->provider);
        $this->assertSquareJpeg($result);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();
            $keys = array_keys($body);
            sort($keys);

            return $request->url() === 'https://cf.test/client/v4/accounts/abcdef0123456789abcdef0123456789/ai/run/@cf/black-forest-labs/flux-1-schnell'
                && $keys === ['prompt', 'steps']          // a "seed" field is refused with HTTP 400
                && $body['steps'] === 6
                && $request->hasHeader('Authorization', 'Bearer bem-test-cf-key')
                && str_ends_with($body['prompt'], 'No text, no letters, no logos, no watermarks.');
        });
    }

    public function test_cloudflare_daily_allowance_parks_it_until_the_next_utc_midnight(): void
    {
        config(['social_agent.picture.order' => ['cloudflare', 'card']]);
        Http::fake(['cf.test/*' => Http::response(['success' => false, 'errors' => [['code' => 4006, 'message' => 'you have used up your daily free allocation of 10,000 neurons']]], 400)]);

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        $this->assertSame('card', $result->provider);
        $this->assertSame('Cloudflare credit is finished, so the card was used.', $result->note);
        $parking = new ProviderParking();
        $this->assertTrue($parking->isParked('cloudflare'));

        $midnight = Carbon::now('UTC')->addDay()->startOfDay();
        $this->travelTo($midnight->copy()->subMinutes(1));
        $this->assertTrue($parking->isParked('cloudflare'), 'still resting a minute before 00:00 UTC');
        $this->travelTo($midnight->copy()->addMinutes(1));
        $this->assertFalse($parking->isParked('cloudflare'), 'awake a minute after 00:00 UTC');
    }

    public function test_pollinations_needs_no_key_and_asks_for_a_square_picture(): void
    {
        config(['social_agent.hf.token' => '', 'social_agent.cf.token' => '']);
        Http::fake(['poll.test/*' => $this->jpegResponse($this->image('jpeg', 800, 500))]);

        $result = $this->keep($this->chain()->make($this->draft(), 'photo', 6));

        $this->assertSame('pollinations', $result->provider);
        $this->assertSquareJpeg($result);
        Http::assertSent(function (Request $request): bool {
            $url = $request->url();

            return $request->method() === 'GET'
                && str_starts_with($url, 'https://poll.test/prompt/')
                && str_contains($url, 'width=1080&height=1080&nologo=true&model=flux')
                && str_contains($url, rawurlencode('No text, no letters, no logos, no watermarks.'))
                && ! $request->hasHeader('Authorization');
        });
    }

    public function test_photo_mode_throws_one_plain_sentence_when_every_source_fails(): void
    {
        Http::fake([
            'hf.test/*' => Http::response('{"error":"monthly included credits used"}', 402),
            'cf.test/*' => Http::response('nope', 500),
            'poll.test/*' => Http::response('nope', 500),
        ]);

        try {
            $this->chain()->make($this->draft(), 'photo', 6);
            $this->fail('photo mode must not fall back to the card');
        } catch (PictureFailed $e) {
            $this->assertSame('No picture could be made: Hugging Face credit is finished, Cloudflare did not answer, Pollinations did not answer.', $e->getMessage());
        }
    }

    public function test_photo_mode_with_no_key_says_what_is_missing(): void
    {
        config(['social_agent.hf.token' => '', 'social_agent.cf.account' => '', 'social_agent.pollinations.enabled' => false]);
        Http::fake();

        $this->expectException(PictureFailed::class);
        $this->expectExceptionMessage('No picture could be made: Hugging Face is not set up, Cloudflare is not set up.');
        $this->chain()->make($this->draft(), 'photo', 6);
    }

    public function test_photo_mode_when_the_order_lists_no_picture_service_says_so(): void
    {
        config(['social_agent.picture.order' => ['card']]);
        Http::fake();

        $this->expectException(PictureFailed::class);
        $this->expectExceptionMessage('No picture service is set up on this server.');
        $this->chain()->make($this->draft(), 'photo', 6);
    }

    public function test_auto_mode_never_fails_and_the_note_says_why_the_card_was_used(): void
    {
        config(['social_agent.cf.account' => '', 'social_agent.pollinations.enabled' => false]);
        Http::fake(['hf.test/*' => Http::response('Payment Required', 402)]);

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        $this->assertSame('card', $result->provider);
        $this->assertSame('Hugging Face credit is finished, Cloudflare is not set up, so the card was used.', $result->note);
        $this->assertSquareJpeg($result);
    }

    public function test_card_mode_makes_no_http_call_at_all(): void
    {
        Http::fake();

        $result = $this->keep($this->chain()->make($this->draft(), 'card', 6));

        Http::assertNothingSent();
        $this->assertSame('card', $result->provider);
        $this->assertNull($result->note);
        $this->assertSquareJpeg($result);
    }

    public function test_unknown_names_and_sources_without_a_key_are_skipped_in_silence(): void
    {
        config(['social_agent.picture.order' => ['bogus', 'huggingface', 'nothing-here', 'card'], 'social_agent.hf.token' => '']);
        Http::fake();

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        Http::assertNothingSent();
        $this->assertSame('card', $result->provider);
        $this->assertSame('Hugging Face is not set up, so the card was used.', $result->note);
        $this->assertStringNotContainsStringIgnoringCase('bogus', (string) $result->note);

        // an order that never listed an AI source: the card was the plan, nothing to explain
        config(['social_agent.picture.order' => ['bogus', 'card']]);
        $this->assertNull($this->keep($this->chain()->make($this->draft(), 'auto', 6))->note);
    }

    public function test_an_answer_that_is_too_small_or_not_a_picture_counts_as_failed(): void
    {
        Http::fake([
            'hf.test/*' => Http::response('tiny', 200, ['Content-Type' => 'image/png']),
            'cf.test/*' => Http::response(['result' => ['image' => base64_encode(random_bytes(12000))], 'success' => true], 200),   // big enough, but not a picture
            'poll.test/*' => $this->jpegResponse(),
        ]);

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        $this->assertSame('pollinations', $result->provider);
        $this->assertSame(['hf.test', 'cf.test', 'poll.test'], $this->hosts());
    }

    public function test_every_result_is_a_1080_square_jpeg_whatever_the_source_sent(): void
    {
        $shapes = [
            ['png', 640, 360],
            ['jpeg', 300, 900],
            ['webp', 512, 512],
        ];
        foreach ($shapes as [$type, $w, $h]) {
            Http::fake(['hf.test/*' => Http::response($this->image($type, $w, $h), 200, ['Content-Type' => 'image/'.$type])]);
            $result = $this->keep($this->chain()->make($this->draft(), 'photo', 6));
            $this->assertSame('huggingface', $result->provider, $type);
            $this->assertSquareJpeg($result);
        }

        config(['social_agent.picture.size' => 720]);
        $this->assertSquareJpeg($this->keep($this->chain()->make($this->draft(), 'photo', 6)), 720);
    }

    public function test_the_prompt_is_cleaned_cut_to_600_characters_and_always_ends_with_the_no_text_sentence(): void
    {
        $long = str_repeat("A bright school corridor,\nwith happy children. ", 60);
        $prompt = PicturePrompt::finish($long);

        $this->assertLessThanOrEqual(600, mb_strlen($prompt));
        $this->assertStringEndsWith(PicturePrompt::SUFFIX, $prompt);
        $this->assertStringNotContainsString("\n", $prompt);
        $this->assertSame($prompt, PicturePrompt::finish($prompt), 'finishing twice changes nothing');
        $this->assertSame(PicturePrompt::SUFFIX, PicturePrompt::finish("  \n\t "));

        $this->assertStringContainsString('A friendly flat illustration for a post about: Plan the term.', $this->chain()->promptOf($this->draft(['image_prompt' => '', 'headline' => 'Plan the term'])));
    }

    // ---------------------------------------------------------------- hostile answers

    public function test_a_picture_that_claims_to_be_huge_is_refused_before_it_is_decoded(): void
    {
        // 6000 x 6000 is 36 million pixels: about 300 MB to decode, and running out of memory cannot be caught.
        try {
            PictureNormalizer::toSquareJpeg($this->claimedPng(6000, 6000));
            $this->fail('a 36-megapixel picture must be refused');
        } catch (SourceUnavailable $e) {
            $this->assertSame('unusable', $e->kind);
            $this->assertStringContainsString('too big', $e->getMessage());
        }

        // through the chain: Hugging Face sends that, Cloudflare has a real picture
        Http::fake(['hf.test/*' => Http::response($this->claimedPng(6000, 6000), 200, ['Content-Type' => 'image/png']), 'cf.test/*' => $this->cloudflareResponse()]);
        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));
        $this->assertSame('cloudflare', $result->provider);

        config(['social_agent.picture.order' => ['huggingface', 'card']]);
        $card = $this->keep($this->chain()->make($this->draft(), 'auto', 6));
        $this->assertSame('card', $card->provider);
        $this->assertSame('Hugging Face sent a picture that could not be used, so the card was used.', $card->note);
    }

    public function test_a_picture_that_would_not_fit_in_the_memory_that_is_left_is_skipped_with_a_plain_note(): void
    {
        $bytes = $this->flatPng(1500, 1500);   // 2.25 megapixels: fine in size, but it needs about 33 MB to open

        try {
            PictureNormalizer::toSquareJpeg($bytes, 1080, 90, 8192, memory_get_usage(true) + 8 * 1048576);
            $this->fail('with 8 MB left, a 1500 x 1500 picture must be skipped');
        } catch (SourceUnavailable $e) {
            $this->assertSame('unusable', $e->kind);
            $this->assertSame('There is not enough memory on this server to open that picture.', $e->getMessage());
        }

        $path = PictureNormalizer::toSquareJpeg($bytes, 1080, 90, 8192, 0);   // no limit: the same picture is fine
        $this->temp[] = $path;
        $this->assertSame([1080, 1080, IMAGETYPE_JPEG], array_slice(getimagesize($path), 0, 3));
    }

    public function test_an_answer_that_announces_more_than_20_mb_is_refused(): void
    {
        $big = ['Content-Length' => (string) (30 * 1024 * 1024)];
        Http::fake([
            'hf.test/*' => Http::response('x', 200, $big + ['Content-Type' => 'image/jpeg']),
            'cf.test/*' => Http::response('x', 200, $big + ['Content-Type' => 'application/json']),
            'poll.test/*' => Http::response('x', 200, $big + ['Content-Type' => 'image/jpeg']),
        ]);

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        $this->assertSame('card', $result->provider);
        $this->assertSame('Hugging Face sent a picture that could not be used, Cloudflare sent a picture that could not be used, Pollinations sent a picture that could not be used, so the card was used.', $result->note);
    }

    public function test_a_redirect_is_never_followed(): void
    {
        config(['social_agent.picture.order' => ['huggingface', 'card']]);
        Http::fake([
            'hf.test/*' => Http::response('', 302, ['Location' => 'https://evil.test/pic.jpg']),
            'evil.test/*' => $this->jpegResponse(),   // would make a picture if the redirect were followed
        ]);

        $result = $this->keep($this->chain()->make($this->draft(), 'auto', 6));

        $this->assertSame('card', $result->provider);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'evil.test'));
    }

    public function test_any_other_error_inside_a_source_moves_on_and_auto_still_gives_a_card(): void
    {
        Log::spy();
        config(['social_agent.picture.order' => ['huggingface', 'cloudflare', 'card']]);
        $broken = fn (): string => throw new \TypeError('imagecreatefromstring(): Argument #1 ($data) must be of type string');

        // one broken source: the next one is asked
        $chain = new PictureChain(null, null, ['huggingface' => $this->source('huggingface', $broken), 'cloudflare' => $this->source('cloudflare', fn (): string => $this->image())]);
        $result = $this->keep($chain->make($this->draft(), 'auto', 6));
        $this->assertSame('cloudflare', $result->provider);
        $this->assertFalse((new ProviderParking())->isParked('huggingface'), 'a crash is not a reason to rest the source');

        // every source broken: auto promises the card, and the note says why
        $chain = new PictureChain(null, null, ['huggingface' => $this->source('huggingface', $broken), 'cloudflare' => $this->source('cloudflare', $broken)]);
        $result = $this->keep($chain->make($this->draft(), 'auto', 6));
        $this->assertSame('card', $result->provider);
        $this->assertSame('Hugging Face had an error, Cloudflare had an error, so the card was used.', $result->note);

        // photo mode has no card to fall back on: the same one plain sentence
        try {
            $chain->make($this->draft(), 'photo', 6);
            $this->fail('photo mode must say that nothing worked');
        } catch (PictureFailed $e) {
            $this->assertSame('No picture could be made: Hugging Face had an error, Cloudflare had an error.', $e->getMessage());
        }

        // never swallowed in silence: every crash is logged with its class
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'social_agent.picture.source_error' && str_contains((string) ($context['error'] ?? ''), 'TypeError'))->atLeast()->times(4);
    }

    // ---------------------------------------------------------------- the card: long words and labels

    public function test_a_label_is_shrunk_then_wrapped_and_no_word_is_ever_cut(): void
    {
        $width = static fn (string $s, float $size): float => mb_strlen($s) * $size * 0.6;   // stand-in for the font: every letter is 0.6 of the size wide

        // 30 characters in a pill with 480 of room: smaller type, still one line, every word whole
        $fit = CardText::fitLabel('Book an admissions walkthrough', $width, 480, 30, 26, 2, 28, 24);
        $this->assertSame(['Book an admissions walkthrough'], $fit['lines']);
        $this->assertSame(26.0, $fit['size']);
        $this->assertFalse($fit['cut']);

        // 47 characters: two even lines, and the type stays between 24 and 28 so the pill keeps its height
        $fit = CardText::fitLabel('Book a free demonstration for your school today', $width, 480, 30, 26, 2, 28, 24);
        $this->assertCount(2, $fit['lines']);
        $this->assertGreaterThanOrEqual(24, $fit['size']);
        $this->assertLessThanOrEqual(28, $fit['size']);
        $this->assertSame('Book a free demonstration for your school today', implode(' ', $fit['lines']));
        foreach ($fit['lines'] as $line) {
            $this->assertLessThanOrEqual(480, $width($line, $fit['size']));
        }

        // a label that can never fit: whole words and an ellipsis, never half a word
        $fit = CardText::fitLabel(implode(' ', array_fill(0, 12, 'Walkthrough')), $width, 480, 30, 26, 2, 28, 24);
        $this->assertTrue($fit['cut']);
        $this->assertLessThanOrEqual(2, count($fit['lines']));
        $joined = implode(' ', $fit['lines']);
        $this->assertStringEndsWith('…', $joined);
        foreach (explode(' ', rtrim($joined, '…')) as $word) {
            $this->assertSame('Walkthrough', $word);
        }
        foreach ($fit['lines'] as $line) {
            $this->assertLessThanOrEqual(480, $width($line, $fit['size']));
        }

        // a one-line label (the kicker) shrinks and then drops whole words
        $fit = CardText::fitLabel('For growing school networks today', $width, 250, 31, 24);
        $this->assertCount(1, $fit['lines']);
        $this->assertSame('For growing…', $fit['lines'][0]);

        // and the ellipsis helper itself never cuts a word that has company
        $this->assertSame('Enterprise Brain…', CardText::ellipsize('Enterprise Brain Initiative', static fn (string $s): float => (float) mb_strlen($s), 18.0));
    }

    public function test_a_very_long_word_is_broken_with_a_hyphen_at_a_sensible_place(): void
    {
        $width = static fn (string $s, float $size): float => mb_strlen($s) * $size * 0.6;

        $fit = CardText::fit('Antidisestablishmentarianism', $width, 520, 580, 118, 50, 5, 1.05);
        $this->assertGreaterThanOrEqual(2, count($fit['lines']));
        $this->assertFalse($fit['cut']);
        foreach (array_slice($fit['lines'], 0, -1) as $line) {
            $this->assertStringEndsWith('-', $line, 'every piece but the last ends with a hyphen');
        }
        $this->assertSame('Antidisestablishmentarianism', str_replace('-', '', implode('', $fit['lines'])), 'no letter lost');
        foreach ($fit['lines'] as $line) {
            $this->assertLessThanOrEqual(520, $width($line, $fit['size']));
            $this->assertGreaterThanOrEqual(3, mb_strlen(rtrim($line, '-')), 'no scraps of one or two letters');
        }

        // a word with a hyphen of its own breaks at that hyphen first
        $fit = CardText::fit('Antidisestablishmentarianism-ready schools', $width, 520, 580, 118, 50, 5, 1.05);
        $this->assertSame('Antidisestablishmentarianismreadyschools', str_replace(['-', ' '], '', implode('', $fit['lines'])));
        $this->assertLessThanOrEqual(5, count($fit['lines']));
        foreach ($fit['lines'] as $line) {
            $this->assertLessThanOrEqual(520, $width($line, $fit['size']));
        }
    }

    public function test_the_qa_cases_render_whole(): void
    {
        $renderer = new CardRenderer();
        $cases = [
            ['cta' => 'Book an admissions walkthrough'],
            ['product' => 'Enterprise Brain Insight', 'cta' => 'Request access'],
            ['headline' => 'Antidisestablishmentarianism', 'kicker' => 'For growing school networks today'],
            ['product' => 'Enterprise Brain Initiative', 'cta' => 'Book a free demonstration for your school today'],
        ];

        foreach ($cases as $over) {
            foreach (['headline', 'cta'] as $variant) {
                $path = $renderer->render($this->draft($over), $variant);
                $this->temp[] = $path;
                $this->assertSame([1080, 1080, IMAGETYPE_JPEG], array_slice(getimagesize($path), 0, 3));
            }
        }
    }

    // ---------------------------------------------------------------- the card

    public function test_every_theme_motif_and_icon_renders_as_a_1080_jpeg(): void
    {
        $renderer = new CardRenderer();
        $icons = AgentDraft::ICONS;
        $seen = ['themes' => [], 'motifs' => [], 'icons' => []];
        $n = 0;

        foreach (AgentDraft::THEMES as $theme) {
            foreach (AgentDraft::MOTIFS as $motif) {
                $icon = $icons[$n % count($icons)];
                $n++;
                $path = $renderer->render($this->draft(['theme' => $theme, 'motif' => $motif, 'icon' => $icon]));
                $this->temp[] = $path;

                $info = getimagesize($path);
                $this->assertSame([1080, 1080, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]], "$theme/$motif/$icon");
                $this->assertGreaterThan(30000, filesize($path), 'a drawn card, not a blank one');
                $this->assertLessThan(400000, filesize($path));
                $seen['themes'][$theme] = $seen['motifs'][$motif] = $seen['icons'][$icon] = true;
            }
        }

        $this->assertCount(4, $seen['themes']);
        $this->assertCount(6, $seen['motifs']);
        $this->assertCount(12, $seen['icons'], 'every icon was drawn at least once');
    }

    public function test_a_theme_is_painted_with_its_own_field_colour(): void
    {
        $renderer = new CardRenderer();
        $expected = ['navy' => [7, 25, 67], 'blue' => [37, 99, 235], 'green' => [239, 250, 241], 'sand' => [246, 239, 227]];

        foreach ($expected as $theme => $rgb) {
            $path = $renderer->render($this->draft(['theme' => $theme]));
            $this->temp[] = $path;
            $im = imagecreatefromjpeg($path);
            $px = imagecolorat($im, 20, 1060);   // bottom-left corner: always plain field
            foreach ([($px >> 16) & 255, ($px >> 8) & 255, $px & 255] as $i => $channel) {
                $this->assertEqualsWithDelta($rgb[$i], $channel, 5, "$theme channel $i");
            }
        }
    }

    public function test_the_end_card_renders_in_every_theme_and_with_missing_words(): void
    {
        $renderer = new CardRenderer();

        foreach (AgentDraft::THEMES as $theme) {
            $path = $renderer->render($this->draft(['theme' => $theme]), 'cta');
            $this->temp[] = $path;
            $this->assertSame([1080, 1080], array_slice(getimagesize($path), 0, 2));
        }

        foreach ([['product' => '', 'cta' => 'Book a demo'], ['product' => 'ScholarClone', 'cta' => ''], ['product' => '', 'cta' => '']] as $words) {
            $path = $renderer->render($this->draft($words), 'cta');
            $this->temp[] = $path;
            $this->assertSame(IMAGETYPE_JPEG, getimagesize($path)[2]);
        }
    }

    public function test_a_200_character_headline_and_hostile_text_do_not_crash(): void
    {
        $renderer = new CardRenderer();
        $cases = [
            'words' => ['headline' => trim(str_repeat('Learning moves forward ', 9))],
            'one long word' => ['headline' => str_repeat('W', 200)],
            'emoji and control characters' => ['headline' => "Plan \u{1F4DA} the \u{200D}\u{FE0F} term\x07\x00 &#8364; now", 'kicker' => "\u{1F680} New", 'cta' => "Go \u{1F449}"],
            'empty headline' => ['headline' => '', 'kicker' => '', 'product' => '', 'cta' => ''],
            'other scripts are dropped, not drawn as boxes' => ['headline' => 'Plan the term नमस्ते 学校', 'product' => '学校'],
            'everything too long' => ['headline' => str_repeat('Big words here ', 14), 'kicker' => str_repeat('K', 80), 'product' => str_repeat('P', 120), 'cta' => str_repeat('Call to action ', 8)],
        ];

        foreach ($cases as $name => $over) {
            foreach (['headline', 'cta'] as $variant) {
                $path = $renderer->render($this->draft($over), $variant);
                $this->temp[] = $path;
                $info = getimagesize($path);
                $this->assertSame([1080, 1080, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]], "$name / $variant");
            }
        }
    }

    public function test_text_is_cleaned_and_fitted_so_nothing_can_run_over_an_edge(): void
    {
        $this->assertSame('Learn more now', CardText::clean("Learn \u{1F4DA} more\u{200D}\u{FE0F}\x07 now"));
        $this->assertSame('Pay & #8364; later', CardText::clean('Pay &#8364; later'), 'GD would read an entity as a character code');
        $this->assertSame('Plan the term', CardText::clean('Plan the term नमस्ते 学校'));
        $this->assertSame('Café déjà vu', CardText::clean("Caf\u{00E9} d\u{00E9}j\u{00E0} vu"));
        $this->assertSame('Short', CardText::clean('Short', 40));
        $this->assertSame('abcde abcde abcde…', CardText::clean(str_repeat('abcde ', 10), 20), 'a cap drops whole words, it never cuts one');

        // a stand-in for the font: every letter is 0.6 of the size wide
        $width = static fn (string $s, float $size): float => mb_strlen($s) * $size * 0.6;
        foreach ([str_repeat('Learning moves forward ', 9), str_repeat('W', 200), 'Plan the term', 'A', str_repeat('Extraordinarily ', 12)] as $text) {
            $fit = CardText::fit(CardText::clean($text), $width, 520, 580, 118, 50, 5, 1.05);
            $this->assertNotEmpty($fit['lines'], $text);
            $this->assertLessThanOrEqual(5, count($fit['lines']), $text);
            foreach ($fit['lines'] as $line) {
                $this->assertLessThanOrEqual(520.5, $width($line, $fit['size']), "a line of '$text' is too wide");
            }
            $this->assertLessThanOrEqual(580, count($fit['lines']) * $fit['size'] * 1.05, 'too tall: '.$text);
        }

        $short = CardText::fit('Plan the term', $width, 520, 580, 118, 50, 5, 1.05);
        $this->assertGreaterThan(60, $short['size'], 'a short headline is set big');
        $this->assertFalse($short['cut']);
        $this->assertTrue(CardText::fit(str_repeat('W', 200), $width, 520, 580, 118, 50, 5, 1.05)['cut'], 'what cannot fit is cut, with an ellipsis');
    }
}
