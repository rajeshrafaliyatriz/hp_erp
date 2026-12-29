<?php

namespace Tests\Feature;

use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\Card\CardRenderer;
use App\Domain\Social\Agent\Picture\PictureResult;
use App\Domain\Social\Agent\Video\FfmpegVideoMaker;
use App\Domain\Social\Agent\Video\VideoFailed;
use App\Domain\Social\Agent\Video\VideoMaker;
use Tests\TestCase;

/**
 * The offline video (ffmpeg only). The tests that really encode are skipped on a machine without ffmpeg, so this file never fails a server that
 * has none; the "no ffmpeg" behaviour is tested with a program name that cannot exist.
 */
class SocialAgentVideoTest extends TestCase
{
    /** @var list<string> */
    private array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function draft(): AgentDraft
    {
        return new AgentDraft(
            headline: 'Teachers get their evenings back with one weekly plan',
            caption: 'A short caption.',
            hashtags: ['#ScholarClone', '#Schools', '#Teachers'],
            cta: 'Book a demo',
            imagePrompt: 'A friendly teacher at a desk',
            kicker: 'For busy schools',
            icon: 'school',
            motif: 'books',
            theme: 'navy',
            product: 'ScholarClone',
        );
    }

    /** A picture file, drawn by the card renderer so no network is needed. */
    private function picture(string $provider): PictureResult
    {
        $path = (new CardRenderer())->render($this->draft());
        $this->temp[] = $path;

        return new PictureResult($path, 'image/jpeg', $provider);
    }

    private function maker(): FfmpegVideoMaker
    {
        $maker = new FfmpegVideoMaker();
        $status = $maker->status();
        if (! $status['available']) {
            $this->markTestSkipped((string) $status['reason']);
        }

        return $maker;
    }

    public function test_the_maker_can_be_resolved_and_reports_its_status_as_one_plain_sentence(): void
    {
        $maker = app(FfmpegVideoMaker::class);
        $this->assertInstanceOf(VideoMaker::class, $maker);

        $status = $maker->status();
        $this->assertIsBool($status['available']);
        $this->assertSame($status['available'], $status['reason'] === null);
    }

    public function test_a_missing_ffmpeg_switches_video_off_with_a_reason_and_make_refuses(): void
    {
        config(['social_agent.video.ffmpeg' => 'bem-no-such-ffmpeg', 'social_agent.video.ffprobe' => 'bem-no-such-ffprobe']);
        $maker = new FfmpegVideoMaker();

        $this->assertSame(['available' => false, 'reason' => 'ffmpeg was not found on this server, so video is switched off.'], $maker->status());

        try {
            $maker->make($this->picture('huggingface'), $this->draft(), 6);
            $this->fail('no ffmpeg, no video');
        } catch (VideoFailed $e) {
            $this->assertSame('ffmpeg was not found on this server, so video is switched off.', $e->getMessage());
        }
    }

    public function test_the_switch_in_the_settings_turns_video_off(): void
    {
        config(['social_agent.video.enabled' => false]);

        $status = (new FfmpegVideoMaker())->status();
        $this->assertFalse($status['available']);
        $this->assertSame('Video is switched off in the settings.', $status['reason']);
    }

    public function test_a_video_is_made_from_a_picture_and_two_cards_and_leaves_no_temp_files(): void
    {
        $maker = $this->maker();

        // Work in a temp folder of our own so nothing else on the machine can be counted by mistake.
        $own = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bem-video-'.bin2hex(random_bytes(4));
        mkdir($own);
        config(['social_agent.picture.tmp_dir' => $own]);

        try {
            $picture = $this->picture('huggingface');   // the caller owns this file
            $result = $maker->make($picture, $this->draft(), 6);

            $this->assertFileExists($result->path);
            $this->assertStringEndsWith('.mp4', $result->path);
            $this->assertSame('video/mp4', $result->mime);
            $this->assertSame([1080, 1080], [$result->width, $result->height]);

            $info = $maker->probe($result->path);
            $this->assertSame('h264', $info['video']);
            $this->assertSame('aac', $info['audio'], 'Instagram wants H.264 + AAC');
            $this->assertSame([1080, 1080], [$info['width'], $info['height']]);
            $this->assertGreaterThanOrEqual(8, $info['duration']);
            $this->assertLessThanOrEqual(16, $info['duration']);
            $this->assertEqualsWithDelta($info['duration'] * 1000, $result->durationMs, 5);
            $this->assertLessThan(5 * 1024 * 1024, filesize($result->path));

            $left = array_map('basename', glob($own.DIRECTORY_SEPARATOR.'*') ?: []);
            sort($left);
            $expected = [basename($picture->path), basename($result->path)];
            sort($expected);
            $this->assertSame($expected, $left, 'only the picture and the finished video remain: the two cards and the .part file are gone');
        } finally {
            foreach (glob($own.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($own);
        }
    }

    public function test_a_card_as_the_picture_does_not_play_the_same_card_twice(): void
    {
        config(['social_agent.video.seconds' => 6]);
        $maker = $this->maker();

        $result = $maker->make($this->picture('card'), $this->draft(), 6);
        $this->temp[] = $result->path;

        $info = $maker->probe($result->path);
        $this->assertSame(['h264', 'aac', 1080, 1080], [$info['video'], $info['audio'], $info['width'], $info['height']]);
        $this->assertEqualsWithDelta(6.0, $info['duration'], 0.6);
    }

    public function test_a_missing_picture_file_is_refused_in_plain_words(): void
    {
        $maker = $this->maker();

        $this->expectException(VideoFailed::class);
        $this->expectExceptionMessage('The picture for the video could not be found, so no video was made.');
        $maker->make(new PictureResult(sys_get_temp_dir().DIRECTORY_SEPARATOR.'bem-not-there.jpg'), $this->draft(), 6);
    }
}
