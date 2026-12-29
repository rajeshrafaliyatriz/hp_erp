<?php

namespace App\Domain\Social\Agent\Picture;

use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\Card\CardRenderer;
use App\Domain\Social\Agent\Picture\Sources\CloudflarePicture;
use App\Domain\Social\Agent\Picture\Sources\HuggingFacePicture;
use App\Domain\Social\Agent\Picture\Sources\PictureSource;
use App\Domain\Social\Agent\Picture\Sources\PollinationsPicture;
use App\Domain\Social\Agent\Picture\Sources\SourceCreditFinished;
use App\Domain\Social\Agent\Picture\Sources\SourceRejected;
use App\Domain\Social\Agent\Picture\Sources\SourceUnavailable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes the picture of a post: AI sources in the configured order, then the designed card.
 *
 *  - 'card'  the card only, no network
 *  - 'photo' AI sources only; PictureFailed (one plain sentence) when none works
 *  - 'auto'  AI sources, then the card; never fails, and the note says in one sentence why the card was used
 *
 * Which sources exist and in what order comes from config('social_agent.picture.order'). A source without a key is skipped silently, an unknown name too.
 * A source that says its credit is finished is parked (ProviderParking) and not asked again for a while. Every result is a square JPEG of picture.size
 * in a new file in the system temp folder: the caller moves it into the media store and deletes the temp file.
 */
final class PictureChain implements PictureMaker
{
    /** Words used in the note ("Hugging Face credit is finished, ..."). */
    private const LABELS = ['huggingface' => 'Hugging Face', 'cloudflare' => 'Cloudflare', 'pollinations' => 'Pollinations'];

    /** @var array<string, PictureSource> */
    private array $sources;

    /** @param  array<string, PictureSource>|null  $sources  by name; only tests pass this */
    public function __construct(private ?CardRenderer $card = null, private ?ProviderParking $parking = null, ?array $sources = null)
    {
        $this->card ??= new CardRenderer();
        $this->parking ??= new ProviderParking();
        $this->sources = $sources ?? [
            'huggingface' => new HuggingFacePicture(),
            'cloudflare' => new CloudflarePicture(),
            'pollinations' => new PollinationsPicture(),
        ];
    }

    public function make(AgentDraft $draft, string $mode, int $tenant): PictureResult
    {
        $mode = strtolower(trim($mode));
        if (! in_array($mode, ['card', 'photo', 'auto'], true)) {
            $mode = 'auto';
        }

        $size = max(256, (int) config('social_agent.picture.size', 1080));

        if ($mode === 'card') {
            return $this->cardResult($draft, $size, null);
        }

        $prompt = PicturePrompt::finish($this->promptOf($draft));
        $timeout = max(5, (int) config('social_agent.picture.timeout', 45));
        $quality = (int) config('social_agent.picture.jpeg_quality', 90);

        /** @var array<string, string> $problems source name => credit | busy | rejected | unset | down | unusable | error | off */
        $problems = [];

        foreach ($this->order() as $name) {
            if ($name === 'card') {
                if ($mode === 'auto') {
                    break; // the card sits in the order: nothing after it is tried
                }

                continue;
            }

            $source = $this->sources[$name] ?? null;
            if ($source === null) {
                continue; // an unknown name in the order is skipped without a word
            }

            if (! $source->configured()) {
                $problems[$name] = $name === 'pollinations' ? 'off' : 'unset';

                continue;
            }

            if ($this->parking->isParked($name)) {
                $problems[$name] = $this->parking->reason($name) ?? 'credit';

                continue;
            }

            try {
                $bytes = $source->generate($prompt, $size, $timeout);
                $path = PictureNormalizer::toSquareJpeg($bytes, $size, $quality);

                return new PictureResult($path, 'image/jpeg', $name, null, $size, $size);
            } catch (SourceCreditFinished $e) {
                $this->park($name, $e);
                $problems[$name] = $e->kind;
            } catch (SourceRejected) {
                $this->parking->parkForMinutes($name, (int) config('social_agent.picture.rejected_park_minutes', 60), 'rejected');
                $problems[$name] = 'rejected';
            } catch (SourceUnavailable $e) {
                $problems[$name] = $e->kind;
            } catch (Throwable $e) {
                // Anything else a source or the picture reader throws (a GD error, say) must not end the run: 'auto' promises the card. It is logged and named in the note.
                Log::warning('social_agent.picture.source_error', ['tenant' => $tenant, 'source' => $name, 'error' => $e::class.': '.mb_substr($e->getMessage(), 0, 200)]);
                $problems[$name] = 'error';
            }

            Log::info('social_agent.picture.source_failed', ['tenant' => $tenant, 'source' => $name, 'why' => $problems[$name]]);
        }

        $why = $this->sentence($problems);

        if ($mode === 'photo') {
            throw new PictureFailed($why === '' ? 'No picture service is set up on this server.' : 'No picture could be made: '.$why.'.');
        }

        // The note only explains a fall-back. Nothing to say when the order never listed an AI source (the card was the plan).
        $note = null;
        if ($why !== '') {
            $note = $why.', so the card was used.';
        } elseif ($problems !== []) {
            $note = 'No picture service is set up on this server, so the card was used.';
        }

        return $this->cardResult($draft, $size, $note);
    }

    /** The words sent to the picture model, before the "no text" sentence is added. */
    public function promptOf(AgentDraft $draft): string
    {
        $prompt = PicturePrompt::clean($draft->imagePrompt);
        if ($prompt !== '') {
            return $prompt;
        }

        $about = PicturePrompt::clean($draft->headline !== '' ? $draft->headline : $draft->product);

        return $about === '' ? 'A friendly flat illustration of a bright classroom.' : 'A friendly flat illustration for a post about: '.$about.'.';
    }

    /** @return list<string> */
    private function order(): array
    {
        $order = [];
        foreach ((array) config('social_agent.picture.order', []) as $name) {
            $name = strtolower(trim((string) $name));
            if ($name !== '' && ! in_array($name, $order, true)) {
                $order[] = $name;
            }
        }

        return $order === [] ? ['huggingface', 'cloudflare', 'pollinations', 'card'] : $order;
    }

    private function park(string $name, SourceCreditFinished $e): void
    {
        if ($e->untilUtcMidnight) {
            $this->parking->parkUntilUtcMidnight($name, $e->kind);

            return;
        }

        $this->parking->parkForMinutes($name, $e->parkMinutes ?? (int) config('social_agent.picture.park_minutes', 360), $e->kind);
    }

    /** "Hugging Face credit is finished, Cloudflare is not set up" (a source that was switched off on purpose is left out). */
    private function sentence(array $problems): string
    {
        $parts = [];
        foreach ($problems as $name => $kind) {
            $label = self::LABELS[$name] ?? ucfirst($name);
            $parts[] = match ($kind) {
                'credit' => $label.' credit is finished',
                'busy' => $label.' is busy',
                'rejected' => $label.' did not accept the key',
                'unset' => $label.' is not set up',
                'down' => $label.' did not answer',
                'unusable' => $label.' sent a picture that could not be used',
                'error' => $label.' had an error',
                default => null,
            };
        }

        return implode(', ', array_filter($parts));
    }

    private function cardResult(AgentDraft $draft, int $size, ?string $note): PictureResult
    {
        try {
            $file = $this->card->render($draft, 'headline');

            $info = @getimagesize($file);
            if ($info === false || (int) $info[0] !== $size || (int) $info[1] !== $size) {
                $bytes = (string) @file_get_contents($file);
                @unlink($file);
                $file = PictureNormalizer::toSquareJpeg($bytes, $size, (int) config('social_agent.picture.jpeg_quality', 90), 1024);
            }
        } catch (Throwable $e) {
            Log::warning('social_agent.picture.card_failed', ['error' => $e->getMessage()]);

            throw new PictureFailed('The card could not be drawn on this server.', 0, $e);
        }

        return new PictureResult($file, 'image/jpeg', 'card', $note, $size, $size);
    }
}
