<?php

namespace Tests\Feature;

use App\Domain\Social\Mp4Probe;
use App\Domain\Social\SocialPlatforms;
use App\Domain\Social\SocialPost;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsSocialWorld;
use Tests\TestCase;

/** One file per post: what is accepted, what is read from it, where it goes, and the rules each platform puts on it. */
class SocialMediaStoreTest extends TestCase
{
    use BuildsSocialWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSocialWorld();
    }

    // ── the header reader ──

    public function test_the_probe_reads_length_and_picture_size_wherever_the_movie_box_is(): void
    {
        $dir = sys_get_temp_dir() . '/mp4probe_' . uniqid();
        mkdir($dir);
        $write = function (string $name, string $bytes) use ($dir) {
            file_put_contents("{$dir}/{$name}", $bytes);

            return "{$dir}/{$name}";
        };
        $this->assertSame(['duration_ms' => 12000, 'width' => 1080, 'height' => 1920], Mp4Probe::probe($write('end.mp4', $this->movie())), 'movie box after the media box');
        $this->assertSame(['duration_ms' => 12000, 'width' => 1080, 'height' => 1920], Mp4Probe::probe($write('first.mp4', $this->movie(12, 1080, 1920, ['moovFirst' => true]))));
        $this->assertSame(['duration_ms' => 95000, 'width' => 1920, 'height' => 1080], Mp4Probe::probe($write('v1.mov', $this->movie(95, 1920, 1080, ['version' => 1, 'brand' => 'qt  ']))), 'the 64-bit version of the boxes');
        $this->assertSame(['duration_ms' => 12000, 'width' => 1920, 'height' => 1080], Mp4Probe::probe($write('turned.mp4', $this->movie(12, 1080, 1920, ['rotated' => true]))), 'a picture turned a quarter is as wide as it shows');
        $nothing = ['duration_ms' => null, 'width' => null, 'height' => null];
        $this->assertSame($nothing, Mp4Probe::probe($write('text.mp4', 'this is not a movie at all')));
        $this->assertSame($nothing, Mp4Probe::probe($write('cut.mp4', substr($this->movie(), 0, 40))));
        $this->assertSame($nothing, Mp4Probe::probe($write('empty.mp4', '')));
        $this->assertSame($nothing, Mp4Probe::probe("{$dir}/missing.mp4"));
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }

    // ── storing ──

    public function test_a_video_is_stored_with_its_length_and_size_and_an_image_replaces_it(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->as($this->writer)->post('/api/social/posts', ['message' => 'Watch this', 'connector_ids' => [$fb->id], 'video' => $this->clip()], ['Accept' => 'application/json'])
            ->assertStatus(201)->json('data');

        $media = $post['media'];
        $this->assertSame('video', $media['kind']);
        $this->assertSame('video/mp4', $media['mime']);
        $this->assertSame(12000, $media['duration_ms']);
        $this->assertSame([1080, 1920], [$media['width'], $media['height']]);
        $this->assertGreaterThan(4000, $media['size']);
        $this->assertNull($post['image_url']);
        $this->assertNotEmpty($media['url']);
        $row = SocialPost::find($post['id']);
        $this->assertSame('video', $row->media_kind);
        $this->assertSame(64, strlen($row->media_hash));
        $this->assertSame('public/g2g_social/1/' . basename($row->media_path), $row->media_path);
        $this->assertStringEndsWith('.mp4', $row->media_path);
        Storage::disk('digitalocean')->assertExists($row->media_path);

        $swapped = $this->as($this->writer)->post("/api/social/posts/{$post['id']}", ['message' => 'Watch this', 'connector_ids' => [$fb->id], 'image' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])
            ->assertOk()->json('data');
        $this->assertSame('image', $swapped['media']['kind']);
        $this->assertNotNull($swapped['image_url']);
        $this->assertNull($swapped['media']['duration_ms']);
        $this->assertNotSame($row->media_path, SocialPost::find($post['id'])->media_path, 'a new name every time: an earlier approval never points at a replaced file');
    }

    public function test_a_quicktime_video_is_kept_as_such(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->as($this->writer)->post('/api/social/posts', ['message' => 'Clip', 'connector_ids' => [$fb->id], 'video' => $this->clip('take.mov', [8, 1280, 720, ['brand' => 'qt  ']])], ['Accept' => 'application/json'])
            ->assertStatus(201)->json('data');
        $this->assertSame('video/quicktime', $post['media']['mime']);
        $this->assertStringEndsWith('.mov', SocialPost::find($post['id'])->media_path);
    }

    public function test_a_file_that_is_not_what_its_name_says_or_too_big_or_two_files_are_refused_with_a_sentence(): void
    {
        $fb = $this->connector('facebook_page');
        $send = fn (array $extra) => $this->as($this->writer)->post('/api/social/posts', ['message' => 'x', 'connector_ids' => [$fb->id]] + $extra, ['Accept' => 'application/json']);

        $send(['video' => UploadedFile::fake()->createWithContent('fake.mp4', 'just some text, not a movie')])->assertStatus(422)->assertJsonPath('code', 'file_type');
        $send(['image' => UploadedFile::fake()->createWithContent('doc.pdf', '%PDF-1.4 not an image')])->assertStatus(422)->assertJsonPath('code', 'file_type');
        $send(['image' => UploadedFile::fake()->createWithContent('pic.png', 'not really a png')])->assertStatus(422)->assertJsonPath('code', 'file_type');
        // A real movie under a picture's name (and a real picture under a movie's name) is refused: the bytes decide, not the name.
        $send(['image' => UploadedFile::fake()->createWithContent('sneaky.jpg', $this->movie())])->assertStatus(422)->assertJsonPath('code', 'file_type');
        $still = UploadedFile::fake()->image('still.jpg');   // held in a variable: the temporary file goes when the object does
        $jpeg = (string) file_get_contents($still->getRealPath());
        $send(['video' => UploadedFile::fake()->createWithContent('still.mp4', $jpeg)])->assertStatus(422)->assertJsonPath('code', 'file_type');
        $send(['image' => UploadedFile::fake()->image('a.jpg'), 'video' => $this->clip()])->assertStatus(422)->assertJsonPath('code', 'one_file');
        $send(['video' => UploadedFile::fake()->createWithContent('empty.mp4', '')])->assertStatus(422);

        config(['social_publishing.max_video_kb' => 1]);
        $big = $send(['video' => $this->clip()])->assertStatus(422)->assertJsonPath('code', 'file_too_large');
        $this->assertStringContainsString('the most allowed is', $big->json('message'));
        config(['social_publishing.max_image_kb' => 1]);
        $send(['image' => UploadedFile::fake()->image('big.jpg', 600, 600)->size(50)])->assertStatus(422)->assertJsonPath('code', 'file_too_large');
        $this->assertSame(0, SocialPost::count(), 'a refused file leaves no post behind');
    }

    public function test_the_file_can_be_taken_off_a_post_and_a_post_with_a_file_keeps_it_when_nothing_is_sent(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->draft($fb, ['image' => UploadedFile::fake()->image('a.jpg')]);
        $body = ['message' => 'Different words', 'connector_ids' => [$fb->id]];

        $kept = $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}", $body)->assertOk()->json('data');
        $this->assertSame($post['media']['url'], $kept['media']['url'], 'saving without a file does not drop the one that is there');

        $gone = $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}", $body + ['remove_media' => '1'])->assertOk()->json('data');
        $this->assertNull($gone['media']);
        $this->assertNull($gone['image_url']);
        $row = SocialPost::find($post['id']);
        $this->assertNull($row->media_path);
        $this->assertNull($row->media_kind);
        $this->assertNull($row->media_size);
        $this->assertNull($row->media_duration_ms);

        $with = $this->draft($fb, ['image' => UploadedFile::fake()->image('a.jpg')]);
        $this->as($this->writer)->postJson("/api/social/posts/{$with['id']}", ['message' => 'Different words', 'connector_ids' => [$fb->id], 'remove_image' => '1'])->assertOk()->assertJsonPath('data.media', null);
    }

    // ── what each platform says about the post ──

    public function test_submitting_runs_the_rules_of_every_chosen_platform(): void
    {
        $ig = $this->connector('instagram_business');
        $fb = $this->connector('facebook_page');
        $submit = fn (int $id) => $this->as($this->writer)->postJson("/api/social/posts/{$id}/submit");

        $textOnly = $this->draft($ig);
        $submit($textOnly['id'])->assertStatus(422)->assertJsonPath('code', 'instagram_needs_media');

        $png = $this->draft($ig, ['image' => UploadedFile::fake()->image('a.png')]);
        $submit($png['id'])->assertStatus(422)->assertJsonPath('code', 'instagram_needs_jpeg');

        $short = $this->draft($ig, ['video' => $this->clip('s.mp4', [2])]);
        $submit($short['id'])->assertStatus(422)->assertJsonPath('code', 'instagram_video_short');

        $long = $this->draft($ig, ['video' => $this->clip('l.mp4', [1000])]);
        $submit($long['id'])->assertStatus(422)->assertJsonPath('code', 'instagram_video_long');

        $fine = $this->draft($ig, ['video' => $this->clip('ok.mp4', [30])]);
        $submit($fine['id'])->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $facebookOnly = $this->draft($fb);
        $submit($facebookOnly['id'])->assertOk();
        $both = $this->draft($ig, ['connector_ids' => [$ig->id, $fb->id], 'image' => UploadedFile::fake()->image('a.jpg')]);
        $submit($both['id'])->assertOk();
    }

    public function test_the_platform_rules_say_what_is_wrong_in_plain_words_and_text_is_counted_as_it_is_sent(): void
    {
        $post = new SocialPost(['message' => str_repeat('a', 2195), 'link_url' => 'https://example.com/abc']);
        // No file: the link is a link field on Facebook and LinkedIn, so it is not part of the text; on Instagram it is added to the caption.
        $this->assertSame(str_repeat('a', 2195), SocialPlatforms::text($post, 'facebook_page'));
        $this->assertSame(str_repeat('a', 2195) . "\n\nhttps://example.com/abc", SocialPlatforms::text($post, 'instagram_business'));
        $post->media_path = 'x.jpg';
        $post->media_mime = 'image/jpeg';
        $this->assertStringEndsWith('https://example.com/abc', SocialPlatforms::text($post, 'facebook_page'), 'with a file the link has no field of its own, so it goes in the text');

        $codes = array_column(SocialPlatforms::violations($post, ['instagram_business', 'facebook_page']), 'code');
        $this->assertSame(['caption_too_long'], $codes);
        $long = new SocialPost(['message' => str_repeat('a', 3001), 'media_kind' => 'video', 'media_mime' => 'video/mp4', 'media_duration_ms' => 4000000]);
        $found = collect(SocialPlatforms::violations($long, ['facebook_page', 'linkedin', 'instagram_business']));
        $this->assertEqualsCanonicalizing(['facebook_text_long', 'linkedin_text_long', 'caption_too_long', 'facebook_video_long', 'instagram_video_long', 'linkedin_video_long'], $found->pluck('code')->all());
        $this->assertStringContainsString('minutes', $found->firstWhere('code', 'instagram_video_long')['message']);
        // What each platform takes of a video, beyond its length: LinkedIn only MP4, Instagram up to 300 MB, Facebook up to 40 minutes.
        $mov = new SocialPost(['message' => 'x', 'media_kind' => 'video', 'media_mime' => 'video/quicktime', 'media_duration_ms' => 20000, 'media_size' => 5 * 1024 * 1024]);
        $this->assertSame(['linkedin_video_type'], array_column(SocialPlatforms::violations($mov, ['facebook_page', 'instagram_business', 'linkedin']), 'code'));
        $big = new SocialPost(['message' => 'x', 'media_kind' => 'video', 'media_mime' => 'video/mp4', 'media_duration_ms' => 20000, 'media_size' => 350 * 1024 * 1024]);
        $this->assertSame(['instagram_video_big'], array_column(SocialPlatforms::violations($big, ['facebook_page', 'instagram_business', 'linkedin']), 'code'));
        $long = new SocialPost(['message' => 'x', 'media_kind' => 'video', 'media_mime' => 'video/mp4', 'media_duration_ms' => 41 * 60 * 1000]);
        $this->assertEqualsCanonicalizing(['facebook_video_long', 'instagram_video_long'], array_column(SocialPlatforms::violations($long, ['facebook_page', 'instagram_business']), 'code'));
        $this->assertSame(['video/mp4'], SocialPlatforms::capabilities('linkedin')['video_types']);
        $this->assertSame(300, SocialPlatforms::capabilities('instagram_business')['max_video_mb']);
        $this->assertSame([], SocialPlatforms::violations(new SocialPost(['message' => 'Hello']), ['facebook_page', 'linkedin']));
        $this->assertSame(2200, SocialPlatforms::shortestLimit(['facebook_page', 'instagram_business']));
        $this->assertSame(3000, SocialPlatforms::shortestLimit(['linkedin']));
        $this->assertSame(3000, SocialPlatforms::shortestLimit([]));
        $this->assertSame('LinkedIn', SocialPlatforms::label('linkedin'));
        $this->assertFalse(SocialPlatforms::known('twitter'));
    }

    public function test_a_video_that_is_a_little_over_the_limit_says_so_in_exact_minutes_and_seconds(): void
    {
        $over = new SocialPost(['message' => 'x', 'media_kind' => 'video', 'media_mime' => 'video/mp4', 'media_duration_ms' => (40 * 60 + 30) * 1000]);
        $found = collect(SocialPlatforms::violations($over, ['facebook_page']));
        $this->assertSame('Facebook takes videos up to 40 minutes. This one is 40 minutes 30 seconds.', $found->firstWhere('code', 'facebook_video_long')['message']);
        $round = new SocialPost(['message' => 'x', 'media_kind' => 'video', 'media_mime' => 'video/mp4', 'media_duration_ms' => 3000 * 1000]);
        $this->assertSame('Facebook takes videos up to 40 minutes. This one is 50 minutes.', collect(SocialPlatforms::violations($round, ['facebook_page']))->firstWhere('code', 'facebook_video_long')['message']);
    }

    public function test_the_length_of_the_words_is_counted_the_way_a_person_sees_it_not_with_two_characters_for_a_line_break(): void
    {
        $fb = $this->connector('facebook_page');
        // A browser sends every line break as two characters (CR LF). 1,600 lines of one letter is 3,199 visible characters but 4,799 raw ones.
        $lines = implode("\r\n", array_fill(0, 1500, 'a'));   // 1,500 letters + 1,499 breaks = 2,999 characters as a person sees them
        $this->assertSame(2999, mb_strlen(str_replace("\r\n", "\n", $lines)));
        $post = $this->as($this->writer)->post('/api/social/posts', ['message' => $lines, 'connector_ids' => [$fb->id]], ['Accept' => 'application/json'])->assertStatus(201)->json('data');
        $this->assertStringNotContainsString("\r", $post['message'], 'the words are stored with one line break each');
        $this->assertSame(2999, mb_strlen($post['message']));

        $tooLong = implode("\r\n", array_fill(0, 1501, 'a'));   // 3,001 characters
        $this->as($this->writer)->post('/api/social/posts', ['message' => $tooLong, 'connector_ids' => [$fb->id]], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid');
        // Editing counts the same way: exactly 3,000 as a person sees it is fine.
        $this->as($this->writer)->post("/api/social/posts/{$post['id']}", ['message' => $lines . 'b', 'connector_ids' => [$fb->id]], ['Accept' => 'application/json'])->assertOk();
    }
}
