<?php

namespace Tests\Feature\Concerns;

use App\Domain\Portfolio\ProductOffer;
use App\Domain\Signals\Products\ProductCatalog;
use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\AgentRunner;
use App\Domain\Social\Agent\Picture\PictureMaker;
use App\Domain\Social\Agent\Picture\PictureResult;
use App\Domain\Social\Agent\Video\VideoFailed;
use App\Domain\Social\Agent\Video\VideoMaker;
use App\Domain\Social\Agent\Video\VideoResult;
use App\Services\DeepSeekService;

/**
 * What the social agent tests need on top of BuildsSocialWorld: two products in the portfolio (with internal notes that must never reach a prompt), a faked model, a faked picture maker and
 * a video maker that says it is not set up. Nothing reaches a network. Call buildSocialWorld() first, then buildAgentWorld().
 */
trait BuildsAgentWorld
{
    protected \ArrayObject $prompts;

    protected function buildAgentWorld(): void
    {
        config([
            'social_agent.enabled' => true, 'social_agent.daily_enabled' => true, 'social_agent.spawn' => false, 'social_agent.max_runs_per_tenant_day' => 12,
            'product_isolation.builtin_owner_tenants' => [1], 'social_publishing.display_timezone' => 'Asia/Kolkata', 'ai.provider.gemini.api_key' => 'test-gemini-key-not-real',
        ]);
        ProductCatalog::forgetCustom();
        foreach (['2026_09_30_220000_create_g2g_portfolio_and_partners_tables', '2026_10_27_200000_add_icp_config_to_g2g_product_offers_table'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        $this->offer('SC-01', 'Scholar K-12', 'Scholar School Office', 'Runs the daily work of a school office in one place.', 'Live – with client', ['N12'], ['UNIV']);
        $this->offer('G2-01', 'G2G', 'G2G Capability', 'Maps the skills of every role in an organisation.', 'Built – no production client', ['N01'], ['PSU']);
        $this->prompts = new \ArrayObject();
        $this->app->instance(PictureMaker::class, new class(fn (): string => $this->jpeg()) implements PictureMaker {
            public function __construct(private \Closure $path)
            {
            }

            public function make(AgentDraft $draft, string $mode, int $tenant): PictureResult
            {
                return new PictureResult(($this->path)(), 'image/jpeg', 'card', 'The designed card was used.');
            }
        });
        $this->app->instance(VideoMaker::class, new class implements VideoMaker {
            public function status(): array
            {
                return ['available' => false, 'reason' => 'ffmpeg was not found.'];
            }

            public function make(PictureResult $picture, AgentDraft $draft, int $tenant): VideoResult
            {
                throw new VideoFailed('No video is made in this test.');
            }
        });
    }

    /** A real (tiny) JPEG on disk, as the picture makers hand it over. */
    protected function jpeg(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bec-pic');
        $image = imagecreatetruecolor(32, 32);
        imagefill($image, 0, 0, imagecolorallocate($image, 7, 25, 67));
        imagejpeg($image, $path, 80);
        imagedestroy($image);

        return $path;
    }

    protected function offer(string $id, string $parent, string $name, string $does, string $readiness, array $needs, array $segments): void
    {
        ProductOffer::create([
            'sub_institute_id' => 1, 'offer_id' => $id, 'name' => $name, 'parent_product' => $parent, 'what_it_does' => $does, 'readiness_status' => $readiness,
            'needs_solved' => $needs, 'primary_segments' => $segments, 'notes' => 'PLANTED-INTERNAL-NOTE', 'proof_points' => 'PLANTED-PROOF', 'typical_deal_band' => 'PLANTED-BAND',
            'pricing_model' => 'PLANTED-PRICE-MODEL',
        ]);
    }

    /** @param  list<array|\Throwable>  $answers  what the model returns, one per call (every call is kept in $this->prompts) */
    protected function fakeDeepSeek(array $answers): void
    {
        $this->app->instance(DeepSeekService::class, new class($answers, $this->prompts) extends DeepSeekService {
            public function __construct(private array $answers, private \ArrayObject $log)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function chatJson(array $messages, array $options = []): array
            {
                $this->log->append(['messages' => $messages, 'options' => $options]);
                $next = array_shift($this->answers) ?? [];
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }
        });
    }

    /** @return array<string, mixed> a valid answer of the model */
    protected function answer(array $over = []): array
    {
        return $over + [
            'headline' => 'One screen for the whole school office',
            'kicker' => 'ScholarClone',
            'caption' => 'School offices lose hours every week moving between registers, fee books and notice boards. ScholarClone brings the daily office work into one place, so a principal can see what is pending without asking three people. Start with one task and grow from there.',
            'hashtags' => ['#ScholarClone', '#SchoolManagement', '#SchoolOffice'],
            'cta' => 'Book a demo',
            'image_prompt' => 'A friendly flat illustration of a school office desk with a laptop and a calendar',
            'icon' => 'school', 'motif' => 'laptop', 'theme' => 'blue',
            'schedule_when' => null, 'publish_without_review' => false,
        ];
    }

    /** @return array<string, mixed> a run after phase A, made through the API */
    protected function startedRun(array $input = [], ?int $as = null): array
    {
        $this->fakeDeepSeek([$this->answer()]);

        return $this->as($as ?? $this->writer)->postJson('/api/social/agent/runs', $input + ['product_key' => 'scholarclone', 'picture_mode' => 'card'])->assertCreated()->json('data');
    }

    /** @return array{id: int} a run whose picture is made (status ready) */
    protected function readyRun(array $input = [], ?int $as = null): array
    {
        $run = $this->startedRun($input, $as);
        app(AgentRunner::class)->work($run['id']);

        return ['id' => $run['id']];
    }

    /** The user message of the n-th call to the model. */
    protected function lastUser(int $call): string
    {
        $messages = $this->prompts[$call]['messages'];

        return (string) end($messages)['content'];
    }
}
