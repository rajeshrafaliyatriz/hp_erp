<?php

namespace Tests\Feature\Concerns;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostTarget;
use App\Models\auth\tbluserModel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/**
 * The tables, users and accounts a social-publishing feature test needs, on the in-memory database. Meta and LinkedIn are never reachable from a test that uses this:
 * every request must be faked (`Http::preventStrayRequests()`).
 */
trait BuildsSocialWorld
{
    protected const PAGE = '1111111111';

    protected const IG = '2222222222';

    protected const LI = '3333333333';

    protected const YT = 'UC4444444444444444444444';

    protected int $admin;

    protected int $writer;

    protected int $otherTenantAdmin;

    protected function buildSocialWorld(bool $moveMenu = false): void
    {
        Http::preventStrayRequests();
        Sleep::fake();
        Storage::fake('digitalocean');
        config([
            'signals_connectors.meta.app_id' => '123456789012345', 'signals_connectors.meta.app_secret' => str_repeat('a1', 16),
            'signals_connectors.meta.login_config_id' => null, 'social_publishing.login_config_id' => null,
            'social_publishing.require_second_approver' => false,
        ]);

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->integer('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->string('page_type')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('menu_id');
            $t->integer('profile_id');
            foreach (['can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->timestamp('created_at')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'],
            ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee'],
        ]);
        $root = DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Sales & Marketing', 'access_link' => '/module/crm', 'level' => 1]);
        if ($moveMenu) {
            DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'Marketing', 'access_link' => '/module/crm/marketing', 'parent_id' => $root, 'level' => 2]);
        }
        foreach ([
            '2026_11_04_120000_create_g2g_data_connector_tables', '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync',
            '2027_02_06_090000_create_g2g_social_publishing_tables', '2027_02_06_090100_add_social_posts_menu_entry',
            '2027_02_06_090200_add_youtube_to_social_publishing',
            '2027_02_07_090000_extend_social_publishing_for_video_and_calendar',
            '2027_02_08_090000_create_g2g_social_agent_tables',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        // An employee who may write posts but not decide on them.
        DB::table('tblgroupwise_rights_g2g')->insert([
            'menu_id' => DB::table('tblmenumaster_g2g')->where('access_link', '/module/crm/marketing/social-posts')->value('id'), 'profile_id' => 2,
            'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1,
        ]);
        Cache::flush();
        $this->admin = $this->socialUser(1);
        $this->writer = $this->socialUser(2);
        $this->otherTenantAdmin = $this->socialUser(1, 2);
    }

    protected function socialUser(int $profile, int $tenant = 1): int
    {
        return DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'first_name' => 'User', 'last_name' => (string) $profile, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
    }

    protected function as(int $user): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . tbluserModel::find($user)->createToken('t')->plainTextToken]);
    }

    protected function connector(string $type = 'facebook_page', bool $publishing = true, int $tenant = 1, array $extra = []): DataConnector
    {
        $account = match ($type) {
            'facebook_page' => self::PAGE, 'instagram_business' => self::IG, 'youtube' => self::YT, default => self::LI,
        };

        $connector = DataConnector::create(array_merge([
            'sub_institute_id' => $tenant, 'type' => $type, 'name' => $type, 'product_key' => 'p', 'external_account_id' => $account, 'account_name' => 'Acme',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'read-token'],
        ], $publishing ? ['publish_status' => 'granted', 'publish_account_id' => $account, 'publish_credentials' => ['access_token' => 'publish-token']] : []));

        if ($extra !== []) {
            $connector->forceFill($extra)->save();
        }

        return $connector;
    }

    /** A post straight in the database, in any state, for list and calendar tests. */
    protected function makePost(DataConnector $connector, array $post = [], array $target = []): SocialPost
    {
        $row = SocialPost::create($post + ['sub_institute_id' => $connector->sub_institute_id, 'message' => 'Admissions are open.', 'status' => 'draft', 'created_by' => $this->writer]);
        SocialPostTarget::create($target + [
            'sub_institute_id' => $connector->sub_institute_id, 'post_id' => $row->id, 'connector_id' => $connector->id, 'platform' => $connector->type,
            'external_account_id' => $connector->external_account_id, 'account_name' => 'Acme', 'status' => 'pending',
        ]);

        return $row;
    }

    /** A draft written through the API by the writer. */
    protected function draft(DataConnector $connector, array $extra = []): array
    {
        return $this->as($this->writer)->post('/api/social/posts', $extra + ['message' => 'Admissions are open.', 'connector_ids' => [$connector->id]], ['Accept' => 'application/json'])
            ->assertStatus(201)->json('data');
    }

    protected function box(string $type, string $payload): string
    {
        return pack('N', 8 + strlen($payload)) . $type . $payload;
    }

    /** A tiny but structurally real MP4 / MOV: a file type box, a media box and a movie box with a movie header and a sound track and a picture track. */
    protected function movie(int $seconds = 12, int $width = 1080, int $height = 1920, array $options = []): string
    {
        $version = $options['version'] ?? 0;
        $rotated = $options['rotated'] ?? false;
        $brand = $options['brand'] ?? 'isom';
        $duration = $seconds * 1000;
        $mvhd = $this->box('mvhd', $version === 1
            ? chr(1) . "\0\0\0" . pack('J', 0) . pack('J', 0) . pack('N', 1000) . pack('J', $duration) . str_repeat("\0", 80)
            : chr(0) . "\0\0\0" . pack('N', 0) . pack('N', 0) . pack('N', 1000) . pack('N', $duration) . str_repeat("\0", 80));
        $matrix = $rotated ? pack('N*', 0, 0x00010000, 0, 0xFFFF0000, 0, 0, 0, 0, 0x40000000) : pack('N*', 0x00010000, 0, 0, 0, 0x00010000, 0, 0, 0, 0x40000000);
        $tkhd = fn (int $w, int $h) => $this->box('tkhd', $version === 1
            ? chr(1) . "\0\0\3" . pack('J', 0) . pack('J', 0) . pack('N', 1) . pack('N', 0) . pack('J', $duration) . str_repeat("\0", 8) . pack('n4', 0, 0, 0, 0) . $matrix . pack('N', $w << 16) . pack('N', $h << 16)
            : chr(0) . "\0\0\3" . pack('N', 0) . pack('N', 0) . pack('N', 1) . pack('N', 0) . pack('N', $duration) . str_repeat("\0", 8) . pack('n4', 0, 0, 0, 0) . $matrix . pack('N', $w << 16) . pack('N', $h << 16));
        $moov = $this->box('moov', $mvhd . $this->box('trak', $tkhd(0, 0)) . $this->box('trak', $tkhd($width, $height)));
        $ftyp = $this->box('ftyp', $brand . pack('N', 512) . $brand . 'iso2');
        $mdat = $this->box('mdat', str_repeat('x', 4000));

        return ($options['moovFirst'] ?? false) ? $ftyp . $moov . $mdat : $ftyp . $mdat . $moov;
    }

    protected function clip(string $name = 'clip.mp4', array $movie = []): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->movie(...$movie));
    }

    /** Written, submitted and approved. */
    protected function approvedPost(DataConnector $connector, array $extra = []): array
    {
        $post = $this->draft($connector, $extra);
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertOk();

        return $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/approve", ['content_hash' => $post['content_hash']])->assertOk()->json('data');
    }
}
