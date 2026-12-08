<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController;
use App\Http\Middleware\RequireMatrixGate;
use App\Http\Middleware\RequireProfile;
use App\Models\auth\tbluserModel;
use App\Support\Competency\ProficiencyDescriptions;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;
use Tests\Support\CreatesEventStore;

/**
 * "What level 3 looks like", per competency: type it, save it, read it back (FO7, 7 Dec 2026; owner points 6 and 19; gap GAP4).
 *
 * The REAL controller (`levels`, `saveLevels`, `store`, `update`, `detail` and the batch read `levelDescriptions`) behind the REAL gates, with REAL Sanctum tokens, on in-memory tables: the
 * identity comes from the token, never from the request. Tenant ids 7101 / 7102 are sentinels.
 *
 * Pinned, and why:
 *  - post then read: five different texts come back each on ITS OWN level, and each sits in ITS row (a description saved against the wrong level cannot hide);
 *  - an empty row stays empty (no row is stored for it) and clearing a level removes the row, so the level returns to the organisation default;
 *  - a description is saved exactly as typed up to 500 characters (counted as characters, not bytes), and 501 is REFUSED with a sentence that names the level - never cut - and nothing
 *    is written, not even the valid half of the same request; the limit holds on create and edit as well, because the competency form saves its levels there;
 *  - another organisation's competency is not found, first, on every endpoint, and its texts never come out of the batch read;
 *  - the batch read answers authored texts only (never the organisation default) and only for this organisation;
 *  - the drawer's read puts an authored text in `description` (it used to put it in `name` and show "No description.");
 *  - the person who may not edit is refused by the gate before the controller runs - the gate the route carries today (`profile:admin,hr`) and the matrix lock it should carry.
 */
class CompetencyLevelDescriptionsTest extends TestCase
{
    use CreatesEventStore;

    private const T = 7101;

    private const OTHER = 7102;

    private const LINK = '/module/capability-intelligence/competency-library';

    private const MENU = 702;

    /** @var array<string,string> who => plain token */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createEventStoreTable();
        RoleKey::flushCache();
        Cache::flush();
        config(['competency.matrix_gates_off' => false, 'competency.matrix_gates_exempt_tenants' => []]);

        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('competency_type')->nullable();
            $t->string('criticality')->nullable();
            $t->string('status')->default('active');
            $t->string('approve_status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_frameworks', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('status')->nullable();
        });
        Schema::create('s_competency_framework_items', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('framework_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('required_proficiency')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->string('department')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type')->default('skill');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
            $t->timestamps();
        });
        Schema::create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
        });
        // the real table's columns (SHOW COLUMNS on dev and live, 7 Dec 2026), with its UNIQUE (competency_id, level)
        Schema::create('competency_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('level');
            $t->text('descriptor')->nullable();
            $t->text('indicators')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['competency_id', 'level']);
        });
        Schema::create('s_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_type')->nullable();
            $t->text('description')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->text('description')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->text('changes')->nullable();
            $t->timestamps();
        });

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('school_setup', function ($t) {
            $t->increments('id');
        });
        DB::table('school_setup')->insert([['id' => self::T], ['id' => self::OTHER]]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('menu_name')->nullable();
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->increments('id');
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
            $t->text('sub_institute_id')->nullable();
        });

        DB::table('tblmenumaster_g2g')->insert(['id' => self::MENU, 'menu_name' => 'Competency Library', 'access_link' => self::LINK, 'status' => 1]);
        foreach ([[911, self::T, 'Admin', 'administrator'], [912, self::T, 'HR', 'hr_manager'], [913, self::T, 'HR (view only)', 'hr_manager'], [914, self::T, 'Employee', 'employee'], [915, self::OTHER, 'HR other org', 'hr_manager']] as [$id, $tenant, $name, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'role_key' => $role]);
        }
        $this->rights(911, 1, 0, 0, 0, self::T);   // the administrator role passes the lock whatever its rows say
        $this->rights(912, 1, 1, 1, 1, self::T);   // HR holding the right
        $this->rights(913, 1, 0, 0, 0, self::T);   // HR with view only (like today on every organisation)
        $this->rights(914, 1, 0, 0, 0, self::T);
        $this->rights(915, 1, 1, 1, 1, self::OTHER);

        foreach (['admin' => [1, 911, self::T], 'hr' => [2, 912, self::T], 'hr_view' => [3, 913, self::T], 'employee' => [4, 914, self::T], 'other_hr' => [5, 915, self::OTHER]] as $key => [$id, $profile, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => $key, 'first_name' => ucfirst($key), 'last_name' => 'Tester', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
            $this->tokens[$key] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }

        // this organisation: competencies 1 and 2 (and a retired 3); the other organisation's own competency 9
        foreach ([[1, self::T, 'Stakeholder Management'], [2, self::T, 'Negotiation'], [3, self::T, 'Retired one'], [9, self::OTHER, 'Other organisation competency']] as [$id, $tenant, $name]) {
            DB::table('competency')->insert([
                'id' => $id, 'sub_institute_id' => $tenant, 'code' => 'C' . $id, 'name' => $name, 'approve_status' => 'Approved',
                'deleted_at' => $id === 3 ? '2026-11-01 00:00:00' : null,
            ]);
        }
        // the organisation's generic scale, as on dev: six rows, the sixth is kept and hidden
        foreach ([1 => 'Basic understanding.', 2 => 'Routine tasks.', 3 => 'Complex tasks alone.', 4 => 'The expert others ask.', 5 => 'Sets the standard.', 6 => 'Industry authority.'] as $level => $text) {
            DB::table('s_proficiency_levels')->insert(['sub_institute_id' => self::T, 'skill_id' => null, 'proficiency_type' => (string) $level, 'description' => $text]);
        }
    }

    private function rights(int $profile, int $v, int $a, int $e, int $d, int $tenant): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => self::MENU, 'profile_id' => $profile, 'can_view' => $v, 'can_add' => $a, 'can_edit' => $e, 'can_delete' => $d, 'sub_institute_id' => (string) $tenant]);
    }

    private function asking(string $who, string $method, array $body = []): Request
    {
        $request = Request::create('/api/competency-library/x', $method, $body);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$who]);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    private function reply(Response $response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? []];
    }

    private function controller(): CompetencyLibraryCrudController
    {
        return new CompetencyLibraryCrudController();
    }

    private function readLevels(int $competency, string $who = 'admin'): array
    {
        return $this->reply($this->controller()->levels($this->asking($who, 'GET'), $competency));
    }

    /** The PUT, called straight on the controller (the gates are tested on their own below). */
    private function saveLevels(int $competency, array $levels, string $who = 'admin'): array
    {
        return $this->reply($this->controller()->saveLevels($this->asking($who, 'PUT', ['levels' => $levels]), $competency));
    }

    private function row(int $level, ?string $descriptor, ?string $indicators = null): array
    {
        return ['level' => $level, 'descriptor' => $descriptor, 'indicators' => $indicators];
    }

    /** @return array<int,string|null> level => stored descriptor, from the raw table */
    private function stored(int $competency): array
    {
        return DB::table('competency_proficiency_levels')->where('competency_id', $competency)->orderBy('level')->pluck('descriptor', 'level')->all();
    }

    private function audit(string $action): array
    {
        return DB::table('s_competency_activity_log')->where('action', $action)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    // ------------------------------------------------------------------ post, then read

    public function test_five_texts_posted_come_back_each_on_its_own_level_and_each_sits_in_its_own_row(): void
    {
        $typed = [
            1 => 'Knows the vocabulary and can follow a plan.',
            2 => "Handles routine work alone;\nasks when it is new.",
            3 => 'Works alone and teaches the people around them. "Quotes" & <b>marks</b> stay as typed.',
            4 => 'The person others ask when it is hard.',
            5 => 'Sets the standard for the whole organisation.',
        ];
        $answer = $this->saveLevels(1, array_map(fn ($level) => $this->row($level, $typed[$level]), array_keys($typed)));

        $this->assertSame(200, $answer['status']);
        $this->assertSame(5, $answer['body']['data']['written']);

        $read = $this->readLevels(1);
        $this->assertSame(200, $read['status']);
        $this->assertCount(5, $read['body']['data']['levels']);
        foreach ($read['body']['data']['levels'] as $row) {
            $this->assertSame($typed[$row['level']], $row['descriptor'], 'level ' . $row['level'] . ' reads back what was typed');
            $this->assertTrue($row['is_authored']);
        }
        $this->assertSame($typed, $this->stored(1), 'each text sits in the row of its own level');

        $raw = DB::table('competency_proficiency_levels')->where('competency_id', 1)->where('level', 3)->first();
        $this->assertSame(self::T, (int) $raw->sub_institute_id);
        $this->assertSame(1, (int) $raw->updated_by, 'the author is the token owner');
        $this->assertSame([], $this->stored(2), 'a neighbouring competency is untouched');
    }

    public function test_an_empty_row_stays_empty_and_clearing_a_level_removes_its_row_so_it_returns_to_the_default(): void
    {
        $this->saveLevels(1, [$this->row(1, null), $this->row(2, 'Two.'), $this->row(3, ''), $this->row(4, '   '), $this->row(5, 'Five.')]);

        $this->assertSame([2 => 'Two.', 5 => 'Five.'], $this->stored(1), 'only the two typed levels have a row; an empty one is never stored as an empty string');
        $read = $this->readLevels(1)['body']['data']['levels'];
        $this->assertSame([false, true, false, false, true], array_column($read, 'is_authored'));
        $this->assertNull($read[2]['descriptor']);
        $this->assertSame('Complex tasks alone.', $read[2]['default_descriptor'], 'an undescribed level still shows what it inherits');

        // clearing one that was typed
        $this->saveLevels(1, [$this->row(1, null), $this->row(2, ''), $this->row(3, null), $this->row(4, null), $this->row(5, 'Five.')]);
        $this->assertSame([5 => 'Five.'], $this->stored(1));
    }

    // ------------------------------------------------------------------ the limit

    public function test_exactly_500_characters_are_saved_as_typed_counted_as_characters_and_501_is_refused_with_a_sentence_and_nothing_is_written(): void
    {
        $five = str_repeat('a', 500);
        $accent = str_repeat('é', 500);   // 500 characters, 1,000 bytes: the limit is characters
        $this->assertSame(200, $this->saveLevels(1, [$this->row(2, $five), $this->row(3, $accent)])['status']);
        $this->assertSame([2 => $five, 3 => $accent], $this->stored(1), '500 characters are stored whole, not cut');

        $answer = $this->saveLevels(2, [$this->row(1, 'A short, valid text.'), $this->row(3, str_repeat('b', 501))]);

        $this->assertSame(422, $answer['status']);
        $message = $answer['body']['message'];
        $this->assertStringContainsString('Level 3', $message);
        $this->assertStringContainsString('501', $message);
        $this->assertStringContainsString('500', $message);
        $this->assertStringContainsString('nothing was saved', $message);
        $this->assertSame([], $this->stored(2), 'not even the valid level 1 of the same request was written');
    }

    public function test_the_limit_holds_on_create_and_on_edit_because_the_competency_form_saves_its_levels_there(): void
    {
        $tooLong = str_repeat('c', 501);

        $made = $this->reply($this->controller()->store($this->asking('admin', 'POST', ['name' => 'Brand new one', 'levels' => [$this->row(2, $tooLong)]])));
        $this->assertSame(422, $made['status']);
        $this->assertStringContainsString('Level 2', $made['body']['message']);
        $this->assertSame(0, DB::table('competency')->where('name', 'Brand new one')->count(), 'nothing was created');

        $edit = $this->reply($this->controller()->update($this->asking('admin', 'PUT', ['description' => 'Changed', 'levels' => [$this->row(4, $tooLong)]]), 1));
        $this->assertSame(422, $edit['status']);
        $this->assertStringContainsString('Level 4', $edit['body']['message']);
        $this->assertNull(DB::table('competency')->where('id', 1)->value('description'), 'the edit was refused as a whole');
        $this->assertSame([], $this->stored(1));

        // and within the limit, the form's route still writes them
        $ok = $this->reply($this->controller()->update($this->asking('admin', 'PUT', ['levels' => [$this->row(4, 'Fine.')]]), 1));
        $this->assertSame(200, $ok['status']);
        $this->assertSame([4 => 'Fine.'], $this->stored(1));
    }

    // ------------------------------------------------------------------ another organisation

    public function test_another_organisations_competency_is_not_found_first_and_nothing_is_written_for_it(): void
    {
        $this->assertSame(404, $this->readLevels(9)['status'], 'a read of the other organisation\'s competency');
        $this->assertSame(404, $this->saveLevels(9, [$this->row(3, 'Hijacked.')])['status']);
        // 404 comes BEFORE the limit check: a refusal that depended on the text would tell a stranger the competency exists
        $this->assertSame(404, $this->saveLevels(9, [$this->row(3, str_repeat('d', 501))])['status']);
        $this->assertSame(404, $this->saveLevels(3, [$this->row(3, 'Retired.')])['status'], 'a retired competency is not found either');
        $this->assertSame([], DB::table('competency_proficiency_levels')->get()->all());

        // and the other organisation's own HR can write theirs, which this organisation then cannot read
        $this->assertSame(200, $this->saveLevels(9, [$this->row(3, 'Their words.')], 'other_hr')['status']);
        $this->assertSame(404, $this->readLevels(9, 'hr')['status']);
        $this->assertSame([3 => 'Their words.'], $this->stored(9));
    }

    // ------------------------------------------------------------------ the batch read

    public function test_the_batch_read_answers_authored_texts_of_this_organisation_only(): void
    {
        $this->saveLevels(1, [$this->row(1, 'One of one.'), $this->row(3, 'Three of one.')]);
        $this->saveLevels(2, [$this->row(3, 'Three of two.')]);
        $this->saveLevels(9, [$this->row(3, 'Their words.')], 'other_hr');
        // a row with indicators but no descriptor is not a description
        DB::table('competency_proficiency_levels')->insert(['sub_institute_id' => self::T, 'competency_id' => 2, 'level' => 5, 'descriptor' => null, 'indicators' => 'Only signs', 'created_at' => now(), 'updated_at' => now()]);

        $answer = $this->reply($this->controller()->levelDescriptions($this->asking('employee', 'GET', ['ids' => '1,2,9,3,abc,-4,1'])));

        $this->assertSame(200, $answer['status']);
        $this->assertSame(
            ['1' => ['1' => 'One of one.', '3' => 'Three of one.'], '2' => ['3' => 'Three of two.']],
            $answer['body']['data']['descriptions'],
            'authored text only; the other organisation\'s competency 9, the retired 3 and the unwritten levels are absent, and the organisation default is never mixed in'
        );

        // an array works as well as a comma list; nothing asked = an empty answer, not an error
        $arrayForm = $this->reply($this->controller()->levelDescriptions($this->asking('employee', 'GET', ['ids' => [2]])));
        $this->assertSame(['2' => ['3' => 'Three of two.']], $arrayForm['body']['data']['descriptions']);
        $none = $this->reply($this->controller()->levelDescriptions($this->asking('employee', 'GET')));
        $this->assertSame(200, $none['status']);
        $this->assertEmpty($none['body']['data']['descriptions']);

        // the other organisation reads its own
        $theirs = $this->reply($this->controller()->levelDescriptions($this->asking('other_hr', 'GET', ['ids' => '1,9'])));
        $this->assertSame(['9' => ['3' => 'Their words.']], $theirs['body']['data']['descriptions']);

        // a runaway list is refused, said in words
        $many = $this->reply($this->controller()->levelDescriptions($this->asking('employee', 'GET', ['ids' => implode(',', range(1, 201))])));
        $this->assertSame(422, $many['status']);
        $this->assertStringContainsString('200', $many['body']['message']);
    }

    // ------------------------------------------------------------------ the drawer read

    public function test_the_drawers_proficiency_block_shows_an_authored_text_as_the_description_and_five_levels_only(): void
    {
        $this->saveLevels(1, [$this->row(3, 'Works alone and teaches the people around them.', 'Observable sign'), $this->row(1, 'Follows a plan.')]);

        // `detail()` builds its proficiency block with this one call; the rest of `detail()` reads MySQL's information_schema, which the in-memory test database does not have.
        $proficiency = ProficiencyDescriptions::drawer(1, self::T);

        $this->assertSame('competency', $proficiency['scope']);
        $this->assertSame([1, 2, 3, 4, 5], array_column($proficiency['levels'], 'level'), 'five levels, never the hidden sixth');
        $byLevel = array_column($proficiency['levels'], null, 'level');
        $this->assertSame('Works alone and teaches the people around them.', $byLevel[3]['description']);
        $this->assertNotSame('Works alone and teaches the people around them.', $byLevel[3]['name'], 'the text is not the heading');
        $this->assertTrue($byLevel[3]['is_authored']);
        $this->assertSame('Routine tasks.', $byLevel[2]['description'], 'a level nobody described shows the organisation default');
        $this->assertFalse($byLevel[2]['is_authored']);

        $none = ProficiencyDescriptions::drawer(2, self::T);
        $this->assertSame('organisation', $none['scope']);
        $this->assertSame([false, false, false, false, false], array_column($none['levels'], 'is_authored'));
    }

    // ------------------------------------------------------------------ the audit trail

    public function test_a_change_leaves_one_audit_row_a_resend_leaves_none_and_a_failing_audit_never_fails_the_save(): void
    {
        $this->saveLevels(1, [$this->row(3, 'Works alone.')]);
        $rows = $this->audit('updated_competency_levels');
        $this->assertCount(1, $rows);
        $this->assertSame(self::T, (int) $rows[0]['sub_institute_id']);
        $this->assertSame(1, (int) $rows[0]['subject_id']);
        $this->assertStringContainsString('Stakeholder Management', $rows[0]['description']);
        $this->assertStringContainsString('Works alone.', $rows[0]['description'], 'the readable diff is in the description');

        $this->saveLevels(1, [$this->row(3, 'Works alone.')]);
        $this->assertCount(1, $this->audit('updated_competency_levels'), 'sending the same text again changes nothing and logs nothing');

        Schema::drop('s_competency_activity_log');
        $answer = $this->saveLevels(1, [$this->row(3, 'Works alone and teaches.')]);
        $this->assertSame(200, $answer['status'], 'the competency is already saved; the log must not fail it');
        $this->assertSame([3 => 'Works alone and teaches.'], $this->stored(1));
    }

    // ------------------------------------------------------------------ the gates

    public function test_the_put_is_refused_by_the_gate_it_carries_today_for_anyone_who_is_not_hr_or_admin_and_nothing_is_written(): void
    {
        $gate = fn (string $who) => $this->reply((new RequireProfile())->handle(
            $this->asking($who, 'PUT', ['levels' => [$this->row(3, 'Typed by ' . $who)]]),
            fn (Request $r) => $this->controller()->saveLevels($r, 1),
            'admin',
            'hr'
        ));

        $this->assertSame(403, $gate('employee')['status']);
        $this->assertSame([], $this->stored(1));
        $this->assertSame(200, $gate('hr')['status']);
        $this->assertSame([3 => 'Typed by hr'], $this->stored(1));
        $this->assertSame(200, $gate('admin')['status']);

        // no token at all is a 401 before anything else
        $bare = Request::create('/api/competency-library/x', 'PUT', ['levels' => []]);
        $this->assertSame(401, (new RequireProfile())->handle($bare, fn () => response('ok'), 'admin', 'hr')->getStatusCode());
    }

    public function test_the_matrix_lock_the_route_should_carry_refuses_employee_and_view_only_hr_and_lets_the_edit_right_through(): void
    {
        $gate = fn (string $who, int $competency = 1) => $this->reply((new RequireMatrixGate())->handle(
            $this->asking($who, 'PUT', ['levels' => [$this->row(3, 'Typed by ' . $who)]]),
            fn (Request $r) => $this->controller()->saveLevels($r, $competency),
            self::LINK . '@edit'
        ));

        foreach (['employee', 'hr_view'] as $who) {
            $answer = $gate($who);
            $this->assertSame(403, $answer['status'], $who);
            $this->assertStringContainsString('edit rights', $answer['body']['message'], $who);
        }
        $this->assertSame([], $this->stored(1));

        $this->assertSame(200, $gate('hr')['status']);
        $this->assertSame(200, $gate('admin')['status']);
        // holding the right in ANOTHER organisation does not reach this one: the lock passes, the controller then does not find the competency
        $this->assertSame(404, $gate('other_hr')['status']);
        $this->assertSame([3 => 'Typed by admin'], $this->stored(1));
    }
}
