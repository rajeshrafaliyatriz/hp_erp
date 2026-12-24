<?php

namespace Tests\Support;

use App\Domain\Releases\ReleaseVersion;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * The world the Releases (Track B) tests run in, on the in-memory sqlite database: the REAL migration of the three release tables and of the event store (so the audit rows are real
 * rows), the tables a request passes through (tokens, users, profiles, the menu and the rights matrix, with the columns the code reads, including `deleted_at` on the menu and a TEXT
 * `sub_institute_id` list on it) and `platform_owners`.
 *
 * The clock is frozen at Wednesday 2026-12-23 10:00:00 UTC (`NOW`), so every stored moment is a known string; a test that needs time to pass moves it with `at()`.
 *
 *   person(['/module/hrit-solutions' => ['view']])       a signed-in person of ORG whose profile holds exactly those rights on the menu rows of those links
 *   owner()                                               the same, and a platform owner
 *   module('/module/hrit-solutions', 'HRIT Management')   a level-1 menu row (switched on, open to every organisation)
 *   release('1.0.0', 'published')                         a release row written straight into the table (not through the writer): the reader's tests start from known rows
 */
trait BuildsReleasesWorld
{
    /** The organisation of the people. */
    protected const ORG = 1;

    protected const OTHER_ORG = 2;

    protected const NOW = '2026-12-23 10:00:00';

    /** @var list<array{id: int, profile: int, tenant: int, h: array<string, string>}> */
    protected array $people = [];

    protected function buildReleasesWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        // visibleToTenant() asks MySQL's FIND_IN_SET: 1-based place of the WHOLE item in a comma list, 0 when absent, NULL for a NULL list.
        DB::connection()->getPdo()->sqliteCreateFunction(
            'FIND_IN_SET',
            fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1),
            2
        );

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));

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
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->tinyInteger('is_admin')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->nullable()->default(0);
            $t->integer('level')->default(1);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->text('sub_institute_id')->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
        });
        // platform_owners as the production table has it, with only the columns the code reads (its own migration is raw MariaDB DDL).
        Schema::create('platform_owners', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });

        // The real event store (the audit rows are real rows) and the real release tables.
        (require base_path('database/migrations/2026_08_10_140000_create_g2g_event_store.php'))->up();
        (require base_path('database/migrations/2027_01_26_090000_create_release_tables.php'))->up();

        Cache::flush();
        RoleKey::flushCache();
        $this->people = [];
    }

    protected function tearDownReleasesWorld(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        RoleKey::flushCache();
    }

    /** Move the clock. @param  string  $utc  e.g. '2026-12-24 08:30:00' */
    protected function at(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
    }

    // ─── people ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One row of the rights matrix. `$stamp` is the organisation the row is stamped with (null = a legacy, unstamped row).
     *
     * @param  list<string>  $verbs  view, add, edit, delete
     * @param  array<string, mixed>  $over  right_view / right_add ... ('allow' | 'deny') and anything else
     */
    protected function grant(int $profile, string $link, array $verbs, ?int $stamp = self::ORG, array $over = []): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => $stamp,
            'menu_id' => (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id'),
            'profile_id' => $profile,
        ] + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1)) + $over);
    }

    /**
     * A signed-in person with exactly the given rights. Their `h` is the header that carries their token.
     *
     * @param  array<string, list<string>>  $rights  link => verbs (stamped with the person's organisation)
     * @param  array<string, mixed>  $over  columns of tbluser
     * @param  bool  $withProfile  false = a user whose profile cannot be resolved
     * @return array{id: int, profile: int, tenant: int, h: array<string, string>}
     */
    protected function person(array $rights = [], int $tenant = self::ORG, array $over = [], bool $withProfile = true): array
    {
        $profile = $withProfile ? (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => 'P' . uniqid(), 'role_key' => 'employee', 'sub_institute_id' => $tenant]) : 0;

        foreach ($rights as $link => $verbs) {
            $this->grant($profile, $link, $verbs, $tenant);
        }

        $id = DB::table('tbluser')->insertGetId($over + [
            'user_name' => 'u' . uniqid(), 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => $tenant, 'user_profile_id' => $withProfile ? $profile : null, 'status' => 1,
        ]);

        return $this->people[] = [
            'id' => (int) $id, 'profile' => $profile, 'tenant' => $tenant,
            'h' => ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken],
        ];
    }

    /** A platform owner (with a profile that holds no right on any module: an owner needs none). @return array{id: int, profile: int, tenant: int, h: array<string, string>} */
    protected function owner(int $tenant = self::ORG, array $over = []): array
    {
        $owner = $this->person([], $tenant, $over);

        DB::table('platform_owners')->insert(['user_id' => $owner['id'], 'revoked_at' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW]);

        return $owner;
    }

    /** Take a person's platform-owner right away without deleting the row (the way `platform:owner revoke` does). */
    protected function revokeOwner(array $owner): void
    {
        DB::table('platform_owners')->where('user_id', $owner['id'])->update(['revoked_at' => self::NOW]);
    }

    // ─── the menu ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A level-1 menu row (a module). Returns its id.
     *
     * @param  array<string, mixed>  $over
     */
    protected function module(string $link, string $name, array $over = []): int
    {
        return (int) DB::table('tblmenumaster_g2g')->insertGetId($over + [
            'menu_name' => $name, 'access_link' => $link, 'parent_id' => 0, 'level' => 1, 'status' => 1, 'sub_institute_id' => null, 'sort_order' => 1,
        ]);
    }

    // ─── releases written straight into the tables ───────────────────────────────────────────────────────────────────────────────────

    /**
     * A release row, as the writer would have left it. `published` gets a moment and a person; the others get none.
     *
     * @param  array<string, mixed>  $over  columns of g2g_releases
     */
    protected function release(string $version = '1.0.0', string $status = 'published', array $over = []): int
    {
        $parts = ReleaseVersion::parse($version);

        return (int) DB::table('g2g_releases')->insertGetId($over + [
            'version' => $version, 'ver_major' => $parts['major'], 'ver_minor' => $parts['minor'], 'ver_patch' => $parts['patch'],
            'title' => 'Release ' . $version, 'summary' => null, 'status' => $status,
            'release_date' => in_array($status, ['upcoming', 'published', 'withdrawn'], true) ? '2026-12-20' : null,
            'published_at' => in_array($status, ['published', 'withdrawn'], true) ? '2026-12-20 09:00:00' : null,
            'published_by' => in_array($status, ['published', 'withdrawn'], true) ? 1 : null,
            'rev' => 1, 'source' => 'manual', 'created_by' => 1, 'updated_by' => 1, 'created_at' => '2026-12-19 09:00:00', 'updated_at' => '2026-12-19 09:00:00',
        ]);
    }

    /** One change of a release. @param  array<string, mixed>  $over */
    protected function line(int $releaseId, array $over = []): int
    {
        return (int) DB::table('g2g_release_items')->insertGetId($over + [
            'release_id' => $releaseId, 'kind' => 'new', 'module_link' => null, 'module_label' => null, 'title' => 'A change', 'detail' => null, 'admin_action' => null,
            'refs' => null, 'sort_order' => 0, 'created_at' => '2026-12-19 09:00:00', 'updated_at' => '2026-12-19 09:00:00',
        ]);
    }

    /** One document of a release. @param  array<string, mixed>  $over */
    protected function doc(int $releaseId, array $over = []): int
    {
        return (int) DB::table('g2g_release_docs')->insertGetId($over + [
            'release_id' => $releaseId, 'slug' => 'a-document', 'title' => 'A document', 'module_link' => null, 'module_label' => null, 'body' => 'Some words.', 'sort_order' => 0,
            'created_by' => 1, 'updated_by' => 1, 'created_at' => '2026-12-19 09:00:00', 'updated_at' => '2026-12-19 09:00:00',
        ]);
    }

    // ─── the API ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A call to the Releases API as a person (or with no token at all when `$as` is null).
     *
     * @param  array{h: array<string, string>}|null  $as
     * @param  array<string, mixed>  $body
     */
    protected function releases(string $method, string $path, ?array $as, array $body = []): TestResponse
    {
        // `withHeaders` is remembered for the rest of the test: every call starts from none, so a call "with no token" really has none.
        $this->flushHeaders();

        return $this->withHeaders($as['h'] ?? [])->json($method, '/api/platform/releases' . $path, $body);
    }

    /** @return list<object> the audit events of one type, oldest first */
    protected function events(string $type): array
    {
        return DB::table('g2g_event')->where('type', $type)->orderBy('id')->get()->all();
    }

    /** @return array<string, mixed> the stored row of a release */
    protected function row(int $id): array
    {
        return (array) DB::table('g2g_releases')->where('id', $id)->first();
    }
}
