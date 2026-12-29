<?php

namespace App\Domain\Social\Agent\Video;

use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\Card\CardRenderer;
use App\Domain\Social\Agent\Picture\PictureNormalizer;
use App\Domain\Social\Agent\Picture\PictureResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * A short offline video made with ffmpeg alone (no AI video service, no Node, no browser): three stills, 1080 x 1080, 30 fps, about 12 seconds.
 *
 *   1. the picture with a slow zoom (Ken Burns), about 6 s
 *   2. crossfade to the headline card, about 4 s, a very slight zoom
 *   3. crossfade to the end card (product name and call to action), about 2.5 s
 *
 * When the picture IS the card (picture mode "card"), scene 2 would repeat scene 1, so it is left out.
 *
 * Encoded like the K12 video engine (lms_k12/video-engine/scripts/encode.mjs): libx264 preset medium crf 20, yuv420p, 30 fps, +faststart, plus a silent
 * AAC track (48 kHz stereo) because Instagram wants H.264 + AAC in an MP4. ffmpeg runs through Symfony Process with an ARGUMENT ARRAY, never a shell string.
 * The file is written as ".part.mp4", checked with ffprobe, and only then renamed, so a broken file never has the real name.
 */
final class FfmpegVideoMaker implements VideoMaker
{
    public function __construct(private ?CardRenderer $card = null)
    {
        $this->card ??= new CardRenderer();
    }

    public function status(): array
    {
        $key = 'social_agent:video:status:'.md5($this->ffmpeg().'|'.$this->ffprobe().'|'.(int) config('social_agent.video.enabled', true));

        /** @var array{available: bool, reason: ?string} */
        return Cache::remember($key, 60, fn (): array => $this->check());
    }

    public function make(PictureResult $picture, AgentDraft $draft, int $tenant): VideoResult
    {
        $status = $this->status();
        if (! $status['available']) {
            throw new VideoFailed($status['reason'] ?? 'Video is not available on this server.');
        }
        if (! is_file($picture->path) || ! is_readable($picture->path)) {
            throw new VideoFailed('The picture for the video could not be found, so no video was made.');
        }

        $cfg = (array) config('social_agent.video', []);
        $size = max(256, (int) ($cfg['size'] ?? 1080));
        $fps = max(10, min(60, (int) ($cfg['fps'] ?? 30)));
        $seconds = max(6, min(30, (int) ($cfg['seconds'] ?? 12)));
        $xfade = max(2, (int) round((float) ($cfg['xfade_seconds'] ?? 0.8) * $fps));   // crossfade length in frames
        $timeout = max(30, (int) ($cfg['timeout'] ?? 240));

        $final = PictureNormalizer::tempPath('mp4', 'social-agent-video-');
        $part = substr($final, 0, -4).'.part.mp4';
        $stills = [];

        try {
            // The scenes: file, how long it stays (weight) and how far it zooms in.
            $scenes = [['file' => $picture->path, 'weight' => 6.0, 'zoom' => 0.12]];
            if ($picture->provider !== 'card') {
                $stills[] = $headlineCard = $this->card->render($draft, 'headline');
                $scenes[] = ['file' => $headlineCard, 'weight' => 4.0, 'zoom' => 0.04];
            } else {
                $scenes[0]['weight'] = 8.0;
            }
            $stills[] = $endCard = $this->card->render($draft, 'cta');
            $scenes[] = ['file' => $endCard, 'weight' => 2.5, 'zoom' => 0.03];

            $total = array_sum(array_column($scenes, 'weight'));
            $frames = [];
            foreach ($scenes as $scene) {
                $frames[] = max($xfade * 2 + 6, (int) round($scene['weight'] / $total * ($seconds + (count($scenes) - 1) * $xfade / $fps) * $fps));
            }
            $length = array_sum($frames) - (count($scenes) - 1) * $xfade;   // frames in the finished video

            $argv = $this->arguments($scenes, $frames, $xfade, $length, $size, $fps, $part);
            $process = new Process($argv, null, null, null, (float) $timeout);

            try {
                $process->run();
            } catch (Throwable $e) {
                Log::warning('social_agent.video.process_error', ['tenant' => $tenant, 'error' => $e->getMessage()]);

                throw new VideoFailed('ffmpeg stopped before the video was ready.', 0, $e);
            }

            if (! $process->isSuccessful() || ! is_file($part) || filesize($part) < 4096) {
                Log::warning('social_agent.video.ffmpeg_failed', ['tenant' => $tenant, 'exit' => $process->getExitCode(), 'tail' => $this->tail($process->getErrorOutput())]);

                throw new VideoFailed('ffmpeg could not build the video.');
            }

            $info = $this->probe($part);
            $problem = $this->problemWith($info, $size);
            if ($problem !== null) {
                Log::warning('social_agent.video.check_failed', ['tenant' => $tenant, 'info' => $info, 'problem' => $problem]);

                throw new VideoFailed('The video was built but failed its check ('.$problem.'), so it was not used.');
            }

            if (! @rename($part, $final)) {
                throw new VideoFailed('The finished video could not be saved on this server.');
            }

            return new VideoResult($final, (int) round($info['duration'] * 1000), 'video/mp4', $size, $size);
        } finally {
            foreach ($stills as $file) {
                @unlink($file);
            }
            if (is_file($part)) {
                @unlink($part);
            }
        }
    }

    /**
     * What ffprobe says about a video file.
     *
     * @return array{video: ?string, audio: ?string, width: int, height: int, duration: float}
     */
    public function probe(string $file): array
    {
        $empty = ['video' => null, 'audio' => null, 'width' => 0, 'height' => 0, 'duration' => 0.0];

        try {
            $process = new Process([$this->ffprobe(), '-v', 'error', '-show_entries', 'stream=codec_type,codec_name,width,height:format=duration', '-of', 'json', $file], null, null, null, 30.0);
            $process->run();
        } catch (Throwable) {
            return $empty;
        }
        if (! $process->isSuccessful()) {
            return $empty;
        }

        $json = json_decode($process->getOutput(), true);
        if (! is_array($json)) {
            return $empty;
        }

        $out = $empty;
        foreach ((array) ($json['streams'] ?? []) as $stream) {
            if (($stream['codec_type'] ?? '') === 'video' && $out['video'] === null) {
                $out['video'] = (string) ($stream['codec_name'] ?? '');
                $out['width'] = (int) ($stream['width'] ?? 0);
                $out['height'] = (int) ($stream['height'] ?? 0);
            } elseif (($stream['codec_type'] ?? '') === 'audio' && $out['audio'] === null) {
                $out['audio'] = (string) ($stream['codec_name'] ?? '');
            }
        }
        $out['duration'] = (float) ($json['format']['duration'] ?? 0);

        return $out;
    }

    // ---- ffmpeg arguments ----

    /**
     * @param  list<array{file: string, weight: float, zoom: float}>  $scenes
     * @param  list<int>  $frames  frames per scene
     * @return list<string>
     */
    private function arguments(array $scenes, array $frames, int $xfade, int $length, int $size, int $fps, string $part): array
    {
        $cfg = (array) config('social_agent.video', []);
        $big = $size * 3;   // zoompan moves in whole pixels: working on a 3x picture keeps the slow zoom smooth

        $argv = [$this->ffmpeg(), '-nostdin', '-hide_banner', '-loglevel', 'error', '-y'];
        foreach ($scenes as $scene) {
            array_push($argv, '-i', $scene['file']);
        }
        array_push($argv, '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo');

        $graph = [];
        foreach ($scenes as $i => $scene) {
            $graph[] = sprintf(
                "[%d:v]scale=%d:%d:flags=bicubic,zoompan=z='1+%.4f*on/%d':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)':d=%d:s=%dx%d:fps=%d,scale=out_color_matrix=bt709:out_range=tv,setsar=1,format=yuv420p[v%d]",
                $i, $big, $big, $scene['zoom'], $frames[$i], $frames[$i], $size, $size, $fps, $i
            );
        }
        $last = 'v0';
        $elapsed = $frames[0];
        for ($i = 1; $i < count($scenes); $i++) {
            $offset = ($elapsed - $xfade) / $fps;
            $graph[] = sprintf('[%s][v%d]xfade=transition=fade:duration=%.3f:offset=%.3f[x%d]', $last, $i, $xfade / $fps, $offset, $i);
            $last = 'x'.$i;
            $elapsed += $frames[$i] - $xfade;
        }

        array_push(
            $argv,
            '-filter_complex', implode(';', $graph),
            '-map', '['.$last.']', '-map', (count($scenes)).':a',
            '-c:v', 'libx264', '-preset', (string) ($cfg['preset'] ?? 'medium'), '-crf', (string) ($cfg['crf'] ?? 20), '-profile:v', 'high',
            '-pix_fmt', 'yuv420p', '-r', (string) $fps,
            '-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709', '-color_range', 'tv',
            '-c:a', 'aac', '-b:a', '128k', '-ar', '48000', '-ac', '2',
            '-movflags', '+faststart', '-shortest', '-t', sprintf('%.3f', $length / $fps),
        );
        if (($threads = (int) ($cfg['threads'] ?? 2)) > 0) {
            array_push($argv, '-threads', (string) $threads);
        }
        $argv[] = $part;

        return $argv;
    }

    /** One plain reason the finished file is not good enough, or null when it is. */
    private function problemWith(array $info, int $size): ?string
    {
        $min = (float) config('social_agent.video.min_seconds', 3);
        $max = (float) config('social_agent.video.max_seconds', 60);

        return match (true) {
            $info['video'] !== 'h264' => 'it is not H.264 video',
            $info['audio'] !== 'aac' => 'it has no AAC sound track',
            $info['width'] !== $size || $info['height'] !== $size => 'it is not '.$size.' by '.$size,
            $info['duration'] < $min || $info['duration'] > $max => 'its length is not between '.(int) $min.' and '.(int) $max.' seconds',
            default => null,
        };
    }

    // ---- is ffmpeg usable ----

    /** @return array{available: bool, reason: ?string} */
    private function check(): array
    {
        if (! (bool) config('social_agent.video.enabled', true)) {
            return ['available' => false, 'reason' => 'Video is switched off in the settings.'];
        }

        $version = $this->capture([$this->ffmpeg(), '-hide_banner', '-version'], 10);
        if ($version === null) {
            return ['available' => false, 'reason' => 'ffmpeg was not found on this server, so video is switched off.'];
        }

        $filters = $this->capture([$this->ffmpeg(), '-hide_banner', '-filters'], 20) ?? '';
        if (preg_match('/^\s*\S+\s+zoompan\s/m', $filters) !== 1 || preg_match('/^\s*\S+\s+xfade\s/m', $filters) !== 1) {
            return ['available' => false, 'reason' => 'ffmpeg on this server is too old (it has no zoompan or xfade filter), so video is switched off.'];
        }

        $encoders = $this->capture([$this->ffmpeg(), '-hide_banner', '-encoders'], 20) ?? '';
        if (preg_match('/\blibx264\b/', $encoders) !== 1 || preg_match('/^\s*\S+\s+aac\s/m', $encoders) !== 1) {
            return ['available' => false, 'reason' => 'ffmpeg on this server cannot write H.264 video with sound, so video is switched off.'];
        }

        if ($this->capture([$this->ffprobe(), '-hide_banner', '-version'], 10) === null) {
            return ['available' => false, 'reason' => 'ffprobe was not found on this server, so video is switched off.'];
        }

        return ['available' => true, 'reason' => null];
    }

    /** Output of a quick command, or null when it did not start or did not succeed. @param  list<string>  $argv */
    private function capture(array $argv, int $timeout): ?string
    {
        try {
            $process = new Process($argv, null, null, null, (float) $timeout);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function ffmpeg(): string
    {
        return trim((string) config('social_agent.video.ffmpeg', 'ffmpeg')) ?: 'ffmpeg';
    }

    /** FFPROBE_PATH, or the ffprobe that sits beside the configured ffmpeg file, or plain "ffprobe" from the PATH. */
    private function ffprobe(): string
    {
        $configured = trim((string) config('social_agent.video.ffprobe', 'ffprobe')) ?: 'ffprobe';
        if ($configured !== 'ffprobe') {
            return $configured;
        }

        $ffmpeg = $this->ffmpeg();
        if (str_contains($ffmpeg, '/') || str_contains($ffmpeg, '\\')) {
            $beside = dirname($ffmpeg).DIRECTORY_SEPARATOR.(PHP_OS_FAMILY === 'Windows' ? 'ffprobe.exe' : 'ffprobe');
            if (is_file($beside)) {
                return $beside;
            }
        }

        return 'ffprobe';
    }

    /** The last line ffmpeg printed (for the log; it never holds a key). */
    private function tail(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

        return mb_substr((string) end($lines), 0, 300);
    }
}
