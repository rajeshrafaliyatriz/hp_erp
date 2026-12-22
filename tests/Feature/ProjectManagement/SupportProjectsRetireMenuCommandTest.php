<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `php artisan support-projects:retire-menu` (Docs/project-management-merge/CONTRACT.md D5, release 2; built and proved here on SQLite, NOT run by the first release): the "Support Projects"
 * menu row and its rights come out of the menu with a before-image, and go back with --restore.
 *
 * The safeguards proved here:
 *   - a dry run writes nothing (the default), not even a before-image
 *   - --apply needs --before-image=<file>; the before-image is written FIRST (when it cannot be written nothing is deleted), an existing file is never overwritten; then the rights and the
 *     menu row go in one transaction and the cached menu id is forgotten; a row with another address, or a look-alike address, is never touched, nor are the Support root, Tickets and FAQ
 *   - a second --apply finds nothing to do
 *   - --restore puts the rows back with their own ids, byte for byte, refuses (writes nothing) when an id or the address is taken, and a second --restore changes nothing
 *   - a host other than the dev host is refused unless it is named; a row that has children is left alone
 */
class SupportProjectsRetireMenuCommandTest extends TestCase
{
    private string $dir;

    private const LINK = '/module/crm/support/projects';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'retire-support-projects-' . bin2hex(random_bytes(4));
        File::makeDirectory($this->dir, 0775, true);

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->text('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->integer('can_view')->default(0);
            $t->integer('can_add')->default(0);
            $t->integer('can_edit')->default(0);
            $t->integer('can_delete')->default(0);
        });
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 456, 'menu_name' => 'Support', 'parent_id' => 199, 'access_link' => '/module/crm/support', 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => ''],
            ['id' => 457, 'menu_name' => 'Tickets', 'parent_id' => 456, 'access_link' => SupportProjects::TICKETS_LINK, 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => ''],
            ['id' => 458, 'menu_name' => 'FAQ', 'parent_id' => 456, 'access_link' => '/module/crm/support/faq', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => ''],
            ['id' => 515, 'menu_name' => 'Support Projects', 'parent_id' => 456, 'access_link' => self::LINK, 'status' => 1, 'sort_order' => 4, 'sub_institute_id' => ''],
            ['id' => 516, 'menu_name' => 'Look-alike', 'parent_id' => 456, 'access_link' => self::LINK . '/archive', 'status' => 1, 'sort_order' => 5, 'sub_institute_id' => ''],
        ]);
        DB::table('tblgroupwise_rights_g2g')->insert([
            ['id' => 1, 'sub_institute_id' => '6', 'menu_id' => 515, 'profile_id' => 16, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1],
            ['id' => 2, 'sub_institute_id' => '7', 'menu_id' => 515, 'profile_id' => 20, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0],
            ['id' => 3, 'sub_institute_id' => '6', 'menu_id' => 457, 'profile_id' => 16, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1],
            ['id' => 4, 'sub_institute_id' => '6', 'menu_id' => 516, 'profile_id' => 16, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0],
            ['id' => 5, 'sub_institute_id' => '6', 'menu_id' => 456, 'profile_id' => 16, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0],
        ]);
        Cache::put('menu_id_for_link:' . self::LINK, 515, 300);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        Cache::forget('menu_id_for_link:' . self::LINK);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'menu' => DB::table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'rights' => DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** @return array{0: int, 1: string} */
    private function retire(array $options = []): array
    {
        $code = Artisan::call('support-projects:retire-menu', $options);

        return [$code, Artisan::output()];
    }

    private function image(string $name = 'before.json'): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $name;
    }

    public function test_a_dry_run_lists_what_it_would_delete_with_the_ids_and_writes_nothing(): void
    {
        $before = $this->snapshot();

        [$code, $out] = $this->retire();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('menu row 515 "Support Projects"', $out);
        $this->assertStringContainsString('right 1 on menu row 515', $out);
        $this->assertStringContainsString('right 2 on menu row 515', $out);
        $this->assertStringContainsString('1 menu row(s) [ids 515] and 2 right(s) [ids 1, 2]', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertStringNotContainsString('Tickets', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue(Cache::has('menu_id_for_link:' . self::LINK), 'a dry run does not touch the cache either');
        $this->assertSame([], glob($this->dir . '/*'), 'no before-image from a dry run');
    }

    public function test_apply_without_a_before_image_is_refused_and_nothing_is_deleted(): void
    {
        $before = $this->snapshot();

        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('--apply needs --before-image=<file>', $out);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_saves_the_before_image_then_deletes_the_row_and_its_rights_and_nothing_else_and_forgets_the_cached_id(): void
    {
        $before = $this->snapshot();

        [$code, $out] = $this->retire(['--apply' => true, '--before-image' => $this->image()]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('DONE: menu row(s) 515 and 2 right(s) are gone', $out);
        $after = $this->snapshot();
        $this->assertSame([456, 457, 458, 516], array_column($after['menu'], 'id'), 'only the exact address is gone: the root, Tickets, FAQ and a look-alike address stay');
        $this->assertSame([3, 4, 5], array_column($after['rights'], 'id'), 'only the rights on that row are gone');
        $this->assertFalse(Cache::has('menu_id_for_link:' . self::LINK), 'the cached menu id is forgotten');

        $image = json_decode((string) file_get_contents($this->image()), true);
        $this->assertSame('support-projects-retire-menu-before-image/1', $image['format']);
        $this->assertSame(self::LINK, $image['link']);
        $this->assertSame([515], array_column($image['menu'], 'id'));
        $this->assertSame([1, 2], array_column($image['rights'], 'id'));
        $this->assertSame($before['rights'][0], $image['rights'][0], 'the before-image holds the row as it was');
        $this->assertSame($before['menu'][3], $image['menu'][0]);
    }

    public function test_an_existing_file_is_never_overwritten_and_an_image_that_cannot_be_written_means_nothing_is_deleted(): void
    {
        $before = $this->snapshot();
        file_put_contents($this->image(), 'the before-image of an earlier run');

        [$code, $out] = $this->retire(['--apply' => true, '--before-image' => $this->image()]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('not overwritten', $out);
        $this->assertSame('the before-image of an earlier run', file_get_contents($this->image()));
        $this->assertSame($before, $this->snapshot());

        file_put_contents($this->dir . '/in-the-way', 'a file, not a folder');
        [$code, $out] = $this->retire(['--apply' => true, '--before-image' => $this->dir . '/in-the-way/images/before.json']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not be saved', $out);
        $this->assertSame($before, $this->snapshot(), 'no image, no delete');
    }

    public function test_a_second_apply_finds_nothing_to_do_and_writes_no_second_image(): void
    {
        $this->retire(['--apply' => true, '--before-image' => $this->image()]);
        $after = $this->snapshot();

        [$code, $out] = $this->retire(['--apply' => true, '--before-image' => $this->image('second.json')]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($after, $this->snapshot());
        $this->assertFileDoesNotExist($this->image('second.json'));
    }

    public function test_restore_puts_every_row_back_with_its_own_id_byte_for_byte_and_a_second_restore_changes_nothing(): void
    {
        $before = $this->snapshot();
        $this->retire(['--apply' => true, '--before-image' => $this->image()]);
        Cache::put('menu_id_for_link:' . self::LINK, 999, 300);   // a stale id

        [$code, $out] = $this->retire(['--restore' => $this->image()]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('RESTORED: menu row(s) 515 and 2 right(s)', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(Cache::has('menu_id_for_link:' . self::LINK), 'the cache is forgotten after a restore too');

        [$again, $outAgain] = $this->retire(['--restore' => $this->image()]);
        $this->assertSame(0, $again);
        $this->assertStringContainsString('Nothing to do', $outAgain);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_whole_round_trip_apply_restore_apply_restore_is_stable(): void
    {
        $before = $this->snapshot();

        foreach (['one.json', 'two.json'] as $file) {
            $this->assertSame(0, $this->retire(['--apply' => true, '--before-image' => $this->image($file)])[0]);
            $this->assertSame(0, $this->retire(['--restore' => $this->image($file)])[0]);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_restore_refuses_and_writes_nothing_when_an_id_or_the_address_is_taken(): void
    {
        $this->retire(['--apply' => true, '--before-image' => $this->image()]);
        DB::table('tblmenumaster_g2g')->insert(['id' => 515, 'menu_name' => 'Something else', 'parent_id' => 456, 'access_link' => '/module/crm/support/other', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => '']);
        $held = $this->snapshot();

        [$code, $out] = $this->retire(['--restore' => $this->image()]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('REFUSED', $out);
        $this->assertSame($held, $this->snapshot());

        DB::table('tblmenumaster_g2g')->where('id', 515)->delete();
        DB::table('tblmenumaster_g2g')->insert(['id' => 900, 'menu_name' => 'Support Projects', 'parent_id' => 456, 'access_link' => self::LINK, 'status' => 1, 'sort_order' => 4, 'sub_institute_id' => '']);
        $held = $this->snapshot();

        [$code, $out] = $this->retire(['--restore' => $this->image()]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('REFUSED', $out, 'the address was made again under another id');
        $this->assertSame($held, $this->snapshot());
    }

    public function test_restore_will_not_restore_a_row_with_another_address_nor_read_a_file_this_command_did_not_write(): void
    {
        $forged = $this->image('forged.json');
        file_put_contents($forged, json_encode(['format' => 'support-projects-retire-menu-before-image/1', 'menu' => [['id' => 900, 'menu_name' => 'Tickets', 'parent_id' => 456, 'access_link' => SupportProjects::TICKETS_LINK, 'status' => 1, 'sort_order' => 1]], 'rights' => []]));
        $before = $this->snapshot();

        [$code, $out] = $this->retire(['--restore' => $forged]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('another address', $out);
        $this->assertSame($before, $this->snapshot());

        $other = $this->image('other.json');
        file_put_contents($other, json_encode(['format' => 'crm-contacts-menu-before-image/1', 'menu' => [], 'rights' => []]));
        [$code, $out] = $this->retire(['--restore' => $other]);
        [$missing] = $this->retire(['--restore' => $this->image('no-such-file.json')]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('not a before-image written by this command', $out);
        $this->assertSame(2, $missing);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_row_that_has_children_is_left_alone(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => 600, 'menu_name' => 'Child', 'parent_id' => 515, 'access_link' => self::LINK . '-child', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => '']);
        $before = $this->snapshot();

        [$code, $out] = $this->retire(['--apply' => true, '--before-image' => $this->image()]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('would be orphaned', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertFileDoesNotExist($this->image());
        $this->assertSame(0, $this->retire()[0], 'the dry run reports it without failing');
    }

    public function test_a_host_that_is_not_the_dev_host_is_refused_unless_it_is_named_and_apply_with_restore_is_two_runs(): void
    {
        $before = $this->snapshot();
        $original = config('database.default');
        config(['database.connections.prod' => ['driver' => 'mysql', 'host' => '128.199.17.97', 'database' => 'x']]);
        config(['database.default' => 'prod']);

        [$code, $out] = $this->retire(['--apply' => true, '--before-image' => $this->image()]);
        config(['database.default' => $original]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('Refusing to run on host', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertFileDoesNotExist($this->image());

        // Named, the host is the one the run is for (here: the test database under its own name).
        $this->assertSame(0, $this->retire(['--connection' => $original])[0]);
        [$code, $out] = $this->retire(['--connection' => 'nope']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString("no database connection named 'nope'", $out);

        [$code, $out] = $this->retire(['--apply' => true, '--restore' => 'x.json']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('two different runs', $out);
    }

    public function test_it_does_not_run_where_the_menu_tables_are_not(): void
    {
        Schema::drop('tblgroupwise_rights_g2g');

        [$code, $out] = $this->retire();

        $this->assertSame(2, $code);
        $this->assertStringContainsString('Nothing was done', $out);
    }
}
