<?php

namespace Tests\Feature\Releases;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Domain\Audit\SummaryRenderer;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsReleasesWorld;
use Tests\TestCase;

/**
 * The life of a release (CONTRACT.md section 3): the four statuses, the one path between them, what each move sets and who it is recorded under. The server decides all of it; a
 * request that tries to decide any of it is ignored.
 */
class ReleaseLifecycleTest extends TestCase
{
    use BuildsReleasesWorld;

    /** @var array{id: int, profile: int, tenant: int, h: array<string, string>} */
    private array $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReleasesWorld();
        $this->owner = $this->owner();
    }

    protected function tearDown(): void
    {
        $this->tearDownReleasesWorld();
        parent::tearDown();
    }

    private const STATUSES = ['draft', 'upcoming', 'published', 'withdrawn'];

    private const ALLOWED = ['draft' => ['upcoming', 'published'], 'upcoming' => ['draft', 'published'], 'published' => ['withdrawn'], 'withdrawn' => ['published']];

    private function payload(object $event): array
    {
        return json_decode((string) $event->payload, true);
    }

    // ─── the path ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_move_between_two_statuses_is_allowed_or_refused_exactly_as_the_contract_says(): void
    {
        $n = 0;
        $moves = 0;

        foreach (self::STATUSES as $from) {
            foreach (self::STATUSES as $to) {
                $id = $this->release('1.' . ++$n . '.0', $from, ['release_date' => '2026-12-30']);
                $before = $this->row($id);
                $response = $this->releases('POST', "/{$id}/status", $this->owner, ['to' => $to, 'reason' => 'It had a mistake in it']);
                $moves++;

                if (in_array($to, self::ALLOWED[$from], true)) {
                    $response->assertOk();
                    $this->assertSame($to, $response->json('data.status'), "{$from} to {$to}");
                    $this->assertSame(2, $response->json('data.rev'), "{$from} to {$to} is a write");
                    $this->assertSame($to, $this->row($id)['status']);

                    continue;
                }

                $response->assertStatus(422);
                $this->assertFalse($response->json('success'));
                $this->assertSame('That change is not possible from here', $response->json('message'), "{$from} to {$to}");
                $this->assertSame(['to' => ['That change is not possible from here']], $response->json('errors'));
                $this->assertSame($before, $this->row($id), "{$from} to {$to} refused: not one column of the row changed");
            }
        }

        $this->assertSame(16, $moves);
    }

    public function test_a_word_that_is_no_status_at_all_is_refused_and_so_is_nothing(): void
    {
        $id = $this->release('1.0.0', 'draft');

        foreach (['archived', '', 'PUBLISHED ', null, 3, ['published']] as $to) {
            $response = $this->releases('POST', "/{$id}/status", $this->owner, ['to' => $to]);

            if ($to === 'PUBLISHED ') {
                $response->assertOk();      // a person's capitals and a stray space are not a different word
                $this->assertSame('published', $response->json('data.status'));

                continue;
            }

            $response->assertStatus(422);
            $this->assertSame(['to' => ['Choose draft, upcoming, published or withdrawn']], $response->json('errors'), var_export($to, true));
        }
    }

    public function test_a_status_change_may_carry_the_rev_it_was_read_at_and_a_stale_one_is_409_and_changes_nothing(): void
    {
        $id = $this->release('1.0.0', 'draft', ['release_date' => '2026-12-30']);
        // a second platform owner edits the text: the release is at rev 2 now, and a tab that was opened before that still shows rev 1 and text it never read
        $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 1, 'title' => 'The text the first tab never saw'])->assertOk();
        $before = $this->row($id);
        $events = DB::table('g2g_event')->count();

        foreach ([['published', 1], ['upcoming', '1'], ['draft', 1], ['withdrawn', 1], ['published', 3], ['published', 99]] as [$to, $rev]) {
            $stale = $this->releases('POST', "/{$id}/status", $this->owner, ['to' => $to, 'reason' => 'Not read', 'rev' => $rev])->assertStatus(409);

            $this->assertFalse($stale->json('success'), "{$to} at rev {$rev}");
            $this->assertSame('Someone else changed this release. Reload it and try again', $stale->json('message'), 'the sentence of a stale save');
            $this->assertSame($before, $this->row($id), "{$to} at rev {$rev}: not one column changed");
        }

        $this->assertSame($events, DB::table('g2g_event')->count(), 'and no event was written');

        // a rev that cannot be one is refused the way a save refuses it, and changes nothing either (an EMPTY one is not here: the framework turns an empty field into null before it
        // reaches the service, and null is "no rev", below)
        foreach ([0, -1, 'abc', 1.5, [2], true] as $unusable) {
            $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published', 'rev' => $unusable])
                ->assertStatus(422)->assertJsonPath('errors.rev.0', 'Reload the release and try again');
        }
        $this->assertSame($before, $this->row($id));

        // the rev it was read at: the move is made (and the rev goes up by one, as for every write)
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'upcoming', 'rev' => 2])->assertOk()->assertJsonPath('data.status', 'upcoming')->assertJsonPath('data.rev', 3);
        // no rev at all: as it always was
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.rev', 4);
        // a rev that is null, or empty, is no rev; one that arrives as text (a form field) is a number
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => 'Wrong notes', 'rev' => null])->assertOk()->assertJsonPath('data.rev', 5);
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published', 'rev' => '5'])->assertOk()->assertJsonPath('data.rev', 6);
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => 'Wrong notes again', 'rev' => ''])->assertOk()->assertJsonPath('data.rev', 7);
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published', 'rev' => 7])->assertOk()->assertJsonPath('data.rev', 8);

        // a stale rev is stale before it is anything else: the answer to a tab that is behind is "reload", not "that change is not possible from here"
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'draft', 'rev' => 4])->assertStatus(409);
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'draft', 'rev' => 8])->assertStatus(422)->assertJsonPath('errors.to.0', 'That change is not possible from here');
        $this->releases('POST', '/9999/status', $this->owner, ['to' => 'published', 'rev' => 1])->assertNotFound();
    }

    // ─── what each move sets ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_publishing_sets_the_moment_and_the_person_on_the_server_and_defaults_the_date_to_today(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $this->at('2026-12-24 08:30:00');

        $data = $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk()->json('data');

        $this->assertSame('2026-12-24T08:30:00Z', $data['published_at']);
        $this->assertSame('2026-12-24', $data['release_date'], 'no date was given: today');
        $this->assertTrue($data['is_current']);
        $this->assertSame($this->owner['id'], $this->row($id)['published_by']);
        $this->assertSame('2026-12-24 08:30:00', $this->row($id)['published_at'], 'stored as the application stores time');
        $this->assertNull($this->row($id)['revised_at'], 'a first publication is not a revision');
    }

    public function test_today_is_the_day_the_people_who_publish_read_not_the_servers(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $this->at('2026-12-23 22:00:00');      // 03:30 on the 24th in Asia/Kolkata, the zone people read times in

        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk();

        $this->assertSame('2026-12-24', substr((string) $this->row($id)['release_date'], 0, 10));
    }

    public function test_a_date_that_was_given_is_kept_when_it_is_published(): void
    {
        $id = $this->release('1.0.0', 'draft', ['release_date' => '2026-12-31']);

        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk();

        $this->assertSame('2026-12-31', substr((string) $this->row($id)['release_date'], 0, 10));
    }

    public function test_scheduling_needs_a_release_date_and_says_so_under_that_field(): void
    {
        $id = $this->release('1.0.0', 'draft');

        $response = $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'upcoming'])->assertStatus(422);

        $this->assertSame('Add a release date before scheduling this release', $response->json('message'));
        $this->assertSame(['release_date' => ['Add a release date before scheduling this release']], $response->json('errors'));
        $this->assertSame('draft', $this->row($id)['status']);

        $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 1, 'release_date' => '2026-12-30'])->assertOk();
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'upcoming'])->assertOk();
        $this->assertNull($this->row($id)['published_at'], 'upcoming is not published');
    }

    public function test_withdrawing_needs_a_reason_of_at_most_255_characters(): void
    {
        $id = $this->release('1.0.0', 'published');

        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn'])
            ->assertStatus(422)->assertJsonPath('errors.reason.0', 'Enter the reason for withdrawing it');
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => '   '])->assertStatus(422);
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => str_repeat('x', 256)])
            ->assertStatus(422)->assertJsonPath('errors.reason.0', 'The reason for withdrawing it can be at most 255 characters');
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => ['no']])->assertStatus(422);
        $this->assertSame('published', $this->row($id)['status'], 'not one refusal withdrew it');

        $this->at('2026-12-25 12:00:00');
        $data = $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => str_repeat('é', 255)])->assertOk()->json('data');

        $this->assertSame('withdrawn', $data['status']);
        $this->assertSame(str_repeat('é', 255), $data['withdraw_reason']);
        $this->assertSame('2026-12-25T12:00:00Z', $data['withdrawn_at']);
        $this->assertSame($this->owner['id'], $this->row($id)['withdrawn_by']);
        $this->assertFalse($data['is_current'], 'a withdrawn release is never current');
    }

    public function test_restoring_keeps_the_first_publication_clears_the_withdrawal_and_marks_a_revision(): void
    {
        $id = $this->release('1.0.0', 'draft');

        $this->at('2026-12-24 08:00:00');
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk();
        $this->at('2026-12-25 09:00:00');
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => 'Wrong release notes'])->assertOk();
        $this->at('2026-12-26 10:00:00');

        $data = $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk()->json('data');

        $this->assertSame('2026-12-24T08:00:00Z', $data['published_at'], 'the first publication, not the restoration');
        $this->assertSame('2026-12-26T10:00:00Z', $data['revised_at']);
        $this->assertNull($data['withdrawn_at']);
        $this->assertNull($data['withdraw_reason']);
        $row = $this->row($id);
        $this->assertSame([$this->owner['id'], $this->owner['id'], null, null], [$row['published_by'], $row['revised_by'], $row['withdrawn_by'], $row['withdrawn_at']]);
        $this->assertSame(4, $row['rev'], 'published, withdrawn, restored: three writes after the first');
    }

    public function test_a_request_cannot_decide_the_status_the_moments_the_source_or_who_made_it(): void
    {
        $created = $this->releases('POST', '', $this->owner, [
            'version' => '1.0.0', 'title' => 'First', 'status' => 'published', 'source' => 'github', 'published_at' => '2020-01-01 00:00:00', 'published_by' => 999,
            'created_by' => 999, 'rev' => 50, 'withdrawn_at' => '2020-01-01 00:00:00',
        ])->assertStatus(201)->json('data');

        $row = $this->row($created['id']);
        $this->assertSame(['draft', 'manual', null, null, 1, $this->owner['id'], null], [
            $row['status'], $row['source'], $row['published_at'], $row['published_by'], $row['rev'], $row['created_by'], $row['withdrawn_at'],
        ]);

        $this->releases('PUT', "/{$created['id']}", $this->owner, [
            'rev' => 1, 'title' => 'Second', 'status' => 'published', 'source' => 'github', 'published_at' => '2020-01-01 00:00:00', 'created_by' => 999, 'updated_by' => 999,
        ])->assertOk();

        $row = $this->row($created['id']);
        $this->assertSame(['Second', 'draft', 'manual', null, $this->owner['id'], $this->owner['id']], [$row['title'], $row['status'], $row['source'], $row['published_at'], $row['created_by'], $row['updated_by']]);

        $this->releases('POST', "/{$created['id']}/status", $this->owner, ['to' => 'published', 'published_at' => '2020-01-01 00:00:00', 'published_by' => 999, 'status' => 'withdrawn'])->assertOk();

        $row = $this->row($created['id']);
        $this->assertSame(['published', '2026-12-23 10:00:00', $this->owner['id']], [$row['status'], $row['published_at'], $row['published_by']]);
    }

    // ─── what a save does to a published release ───────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_of_a_published_release_marks_it_revised_and_a_save_of_a_draft_does_not(): void
    {
        $draft = $this->release('1.0.0', 'draft');
        $published = $this->release('1.1.0', 'published');
        $this->at('2026-12-24 08:30:00');

        $this->releases('PUT', "/{$draft}", $this->owner, ['rev' => 1, 'title' => 'Draft, renamed'])->assertOk();
        $data = $this->releases('PUT', "/{$published}", $this->owner, ['rev' => 1, 'title' => 'Published, renamed'])->assertOk()->json('data');

        $this->assertNull($this->row($draft)['revised_at']);
        $this->assertSame('2026-12-24T08:30:00Z', $data['revised_at']);
        $this->assertSame($this->owner['id'], $this->row($published)['revised_by']);
        $this->assertSame('2026-12-20T09:00:00Z', $data['published_at'], 'a revision leaves the publication as it was');

        $this->assertCount(1, $this->events('releases.updated'));
        $this->assertCount(1, $this->events('releases.revised'));
    }

    public function test_the_version_can_be_changed_while_draft_or_upcoming_and_never_after(): void
    {
        $draft = $this->release('1.0.0', 'draft');
        $upcoming = $this->release('1.1.0', 'upcoming');
        $published = $this->release('1.2.0', 'published');

        $data = $this->releases('PUT', "/{$draft}", $this->owner, ['rev' => 1, 'version' => '1.0.1'])->assertOk()->json('data');
        $this->assertSame('1.0.1', $data['version']);
        $this->assertSame([1, 0, 1], [$this->row($draft)['ver_major'], $this->row($draft)['ver_minor'], $this->row($draft)['ver_patch']]);

        $this->releases('PUT', "/{$upcoming}", $this->owner, ['rev' => 1, 'version' => '2.0.0'])->assertOk();
        $this->assertSame(2, $this->row($upcoming)['ver_major']);

        $this->releases('PUT', "/{$published}", $this->owner, ['rev' => 1, 'version' => '1.2.1'])
            ->assertStatus(422)->assertJsonPath('errors.version.0', 'The version of a published release cannot be changed');
        $this->assertSame('1.2.0', $this->row($published)['version']);

        // the same version written again is no change
        $this->releases('PUT', "/{$published}", $this->owner, ['rev' => 1, 'version' => '1.2.0'])->assertOk();
        $this->assertSame(1, $this->row($published)['rev']);

        // one that is taken
        $this->releases('PUT', "/{$draft}", $this->owner, ['rev' => 2, 'version' => '1.2.0'])
            ->assertStatus(422)->assertJsonPath('errors.version.0', 'That version already exists');
    }

    // ─── delete ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_only_a_draft_can_be_deleted_and_its_changes_and_documents_go_with_it(): void
    {
        $draft = $this->release('1.0.0', 'draft');
        $this->line($draft, ['title' => 'One']);
        $this->line($draft, ['title' => 'Two', 'sort_order' => 1]);
        $this->doc($draft);
        $other = $this->release('1.1.0', 'draft');
        $this->line($other);
        $this->doc($other, ['slug' => 'kept']);

        $this->releases('DELETE', "/{$draft}", $this->owner)->assertOk()->assertJsonPath('data', ['deleted' => true]);

        $this->assertNull(DB::table('g2g_releases')->where('id', $draft)->first());
        $this->assertSame(0, DB::table('g2g_release_items')->where('release_id', $draft)->count());
        $this->assertSame(0, DB::table('g2g_release_docs')->where('release_id', $draft)->count());
        $this->assertSame([1, 1, 1], [DB::table('g2g_releases')->where('id', $other)->count(), DB::table('g2g_release_items')->where('release_id', $other)->count(), DB::table('g2g_release_docs')->where('release_id', $other)->count()], 'another release is untouched');
        $this->releases('GET', '/1.0.0', $this->owner)->assertNotFound();
    }

    public function test_an_upcoming_a_published_and_a_withdrawn_release_cannot_be_deleted(): void
    {
        foreach (['upcoming', 'published', 'withdrawn'] as $position => $status) {
            $id = $this->release('1.' . $position . '.0', $status);
            $this->line($id);

            $this->releases('DELETE', "/{$id}", $this->owner)
                ->assertStatus(422)->assertJsonPath('message', 'Only a draft can be deleted. Withdraw a published release instead');

            $this->assertSame($status, $this->row($id)['status']);
            $this->assertSame(1, DB::table('g2g_release_items')->where('release_id', $id)->count(), "the {$status} release kept its changes");
        }

        $this->assertSame([], $this->events('releases.deleted'));
        $this->releases('DELETE', '/9999', $this->owner)->assertNotFound();
    }

    // ─── the audit ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_kind_of_change_writes_one_event_under_the_actors_own_organisation_with_the_release_as_its_subject(): void
    {
        // an owner whose request names ANOTHER organisation: the rows still go under their own
        $header = $this->owner['h'] + ['X-AI-Institute-Id' => '2'];
        $call = fn (string $method, string $path, array $body = []) => $this->withHeaders($header)->json($method, '/api/platform/releases' . $path, $body);

        $id = $call('POST', '', ['version' => '1.0.0', 'title' => 'First', 'release_date' => '2026-12-30'])->assertStatus(201)->json('data.id');
        $call('PUT', "/{$id}", ['rev' => 1, 'title' => 'First, renamed'])->assertOk();
        $call('POST', "/{$id}/status", ['to' => 'upcoming'])->assertOk();
        $call('POST', "/{$id}/status", ['to' => 'draft'])->assertOk();
        $call('POST', "/{$id}/status", ['to' => 'published'])->assertOk();
        $call('PUT', "/{$id}", ['rev' => 5, 'summary' => 'Now with a summary'])->assertOk();
        $call('POST', "/{$id}/status", ['to' => 'withdrawn', 'reason' => 'A mistake'])->assertOk();
        $call('POST', "/{$id}/status", ['to' => 'published'])->assertOk();
        $other = $call('POST', '', ['version' => '1.1.0', 'title' => 'Second'])->assertStatus(201)->json('data.id');
        $call('DELETE', "/{$other}")->assertOk();

        $expected = [
            'releases.created' => 2, 'releases.updated' => 1, 'releases.scheduled' => 1, 'releases.unscheduled' => 1, 'releases.published' => 1,
            'releases.revised' => 1, 'releases.withdrawn' => 1, 'releases.restored' => 1, 'releases.deleted' => 1,
        ];

        foreach ($expected as $type => $count) {
            $events = $this->events($type);
            $this->assertCount($count, $events, $type);

            foreach ($events as $event) {
                $this->assertSame([1, 'release', $this->owner['id']], [(int) $event->sub_institute_id, $event->entity_type, (int) $event->actor_id], $type . ': the actor\'s own organisation, never the selected one');
            }
        }

        $this->assertSame(0, DB::table('g2g_event')->where('sub_institute_id', 2)->count(), 'nothing under the organisation the request named');
        $this->assertSame(array_sum($expected), DB::table('g2g_event')->count(), 'and no other event');

        $withdrawn = $this->payload($this->events('releases.withdrawn')[0]);
        $this->assertSame(['1.0.0', 'published', 'withdrawn'], [$withdrawn['with']['version'], $withdrawn['with']['from'], $withdrawn['with']['to']]);
        $this->assertArrayNotHasKey('reason', $withdrawn['with'], 'the reason stays on the release, where platform owners read it, and is not in the Audit Log');
        $this->assertStringNotContainsString('A mistake', (string) json_encode(DB::table('g2g_event')->get()), 'and it is nowhere else in the log either');
        $this->assertSame($id, (int) $this->events('releases.withdrawn')[0]->entity_id);
        $this->assertSame('1.1.0', $this->payload($this->events('releases.deleted')[0])['with']['version']);
    }

    public function test_no_event_of_a_release_carries_its_title_its_summary_a_change_a_document_or_the_reason_for_withdrawing_it(): void
    {
        // The Audit Log of an organisation is read by its administrators and auditors. A draft is for platform owners, and so is the reason a release was withdrawn.
        $markers = [
            'Zulu-Title-Marker', 'Zulu-Renamed-Marker', 'Zulu-Summary-Marker', 'Zulu-Line-Marker', 'Zulu-Detail-Marker', 'Zulu-Action-Marker', 'Zulu-Doc-Marker', 'Zulu-Body-Marker',
            'Zulu-Reason-Marker', 'Zulu-Other-Marker', 'Zulu-Imported-Marker',
        ];
        $this->module('/module/crm', 'Sales & Marketing Intelligence');

        // the audit columns too: the sentence and the name of the subject are stored in them, and they are what a person reads in the Audit Log
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();

        $id = $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => 'Zulu-Title-Marker', 'summary' => 'Zulu-Summary-Marker', 'release_date' => '2026-12-30'])->assertStatus(201)->json('data.id');
        $this->releases('PUT', "/{$id}", $this->owner, [
            'rev' => 1, 'title' => 'Zulu-Renamed-Marker',
            'items' => [['kind' => 'new', 'title' => 'Zulu-Line-Marker', 'detail' => 'Zulu-Detail-Marker', 'admin_action' => 'Zulu-Action-Marker', 'module_link' => '/module/crm']],
            'docs' => [['title' => 'Zulu-Doc-Marker', 'body' => 'Zulu-Body-Marker']],
        ])->assertOk();
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'upcoming'])->assertOk();
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk();
        $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 4, 'summary' => 'Zulu-Summary-Marker, revised'])->assertOk();
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => 'Zulu-Reason-Marker'])->assertOk();

        $owners = $this->releases('GET', '/1.0.0', $this->owner)->assertOk();
        $this->assertSame('Zulu-Reason-Marker', $owners->json('data.withdraw_reason'), 'the platform owner who reads the release still sees the reason');

        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk();
        $other = $this->releases('POST', '', $this->owner, ['version' => '1.1.0', 'title' => 'Zulu-Other-Marker'])->assertStatus(201)->json('data.id');
        $this->releases('DELETE', "/{$other}", $this->owner)->assertOk();

        $types = array_column(DB::table('g2g_event')->get()->all(), 'type');
        sort($types);
        $this->assertSame(
            ['releases.created', 'releases.created', 'releases.deleted', 'releases.published', 'releases.restored', 'releases.revised', 'releases.scheduled', 'releases.updated', 'releases.withdrawn'],
            $types,
            'every kind of event was written',
        );

        $stored = (string) json_encode(DB::table('g2g_event')->get(), JSON_UNESCAPED_UNICODE);

        foreach ($markers as $marker) {
            $this->assertStringNotContainsString($marker, $stored, "{$marker} reached the Audit Log");
        }

        foreach (DB::table('g2g_event')->get() as $event) {
            $with = $this->payload($event)['with'] ?? [];

            $this->assertArrayNotHasKey('title', $with, $event->type);
            $this->assertArrayNotHasKey('reason', $with, $event->type);
            $this->assertSame('Release ' . $with['version'], $event->subject_label, 'the subject is still the release as a person knows it');
            $this->assertStringContainsString('release ' . $with['version'], (string) $event->summary, 'and the sentence still says which one');
        }

        $this->assertSame('Asha Rao withdrew release 1.0.0', DB::table('g2g_event')->where('type', 'releases.withdrawn')->value('summary'));
    }

    public function test_a_save_that_changes_nothing_writes_no_event_and_no_new_rev(): void
    {
        $id = $this->release('1.0.0', 'published', ['title' => 'Same', 'summary' => 'Words']);
        $before = $this->row($id);

        $data = $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 1, 'title' => 'Same', 'summary' => 'Words', 'release_date' => '2026-12-20', 'items' => [], 'docs' => []])->assertOk()->json('data');

        $this->assertSame($before, $this->row($id));
        $this->assertSame(1, $data['rev']);
        $this->assertSame([], $this->events('releases.revised'));
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_an_owner_whose_account_has_no_organisation_cannot_make_a_change_that_could_not_be_recorded(): void
    {
        $homeless = $this->owner(self::ORG, ['sub_institute_id' => null]);
        $header = $homeless['h'] + ['X-AI-Institute-Id' => '1'];       // the scope needs SOME organisation to act on; the audit row needs the actor's own

        $response = $this->withHeaders($header)->json('POST', '/api/platform/releases', ['version' => '1.0.0', 'title' => 'First'])->assertStatus(422);

        $this->assertSame('Your account is not part of an organisation, so this change cannot be recorded', $response->json('message'));
        $this->assertSame(0, DB::table('g2g_releases')->count(), 'nothing was written');
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_a_change_that_fails_half_way_leaves_nothing_behind_and_no_event(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $line = $this->line($id, ['title' => 'Original']);

        // the second step of the save (a new document) fails: the first (the edit of a change) must not stay
        DB::unprepared("CREATE TRIGGER boom BEFORE INSERT ON g2g_release_docs WHEN NEW.slug = 'boom' BEGIN SELECT RAISE(ABORT, 'boom'); END");

        $this->releases('PUT', "/{$id}", $this->owner, [
            'rev' => 1, 'title' => 'Renamed',
            'items' => [['id' => $line, 'kind' => 'new', 'title' => 'Edited']],
            'docs' => [['slug' => 'boom', 'title' => 'Boom', 'body' => 'x']],
        ])->assertStatus(500)->assertJsonPath('message', 'The request could not be completed.');

        $this->assertSame('Original', DB::table('g2g_release_items')->where('id', $line)->value('title'));
        $this->assertSame(['Release 1.0.0', 1], [$this->row($id)['title'], $this->row($id)['rev']]);
        $this->assertSame(0, DB::table('g2g_release_docs')->count());
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_the_audit_catalogue_knows_every_event_in_its_own_module_in_plain_words(): void
    {
        AuditCatalogue::flush();
        $types = ['created', 'updated', 'revised', 'scheduled', 'unscheduled', 'published', 'withdrawn', 'restored', 'deleted'];

        foreach ($types as $type) {
            $definition = AuditCatalogue::definition('releases.' . $type);

            $this->assertNotNull($definition, $type);
            $this->assertSame('releases', $definition['module'], $type);
            $this->assertSame('Releases', AuditCatalogue::moduleName($definition['module']));
            $this->assertSame('release', $definition['subject']);
            $this->assertContains($definition['tier'], ['business', 'activity']);
            $this->assertNotSame('', trim($definition['label']));
            $this->assertStringNotContainsString('!', $definition['summary']);
        }

        $this->assertSame('activity', AuditCatalogue::definition('releases.updated')['tier'], 'an edit before anybody relied on the release is an activity');
        $this->assertSame('business', AuditCatalogue::definition('releases.revised')['tier']);
        $this->assertSame('releases', AuditCatalogue::moduleFor('releases.published'));
        $this->assertArrayHasKey('releases', (array) config('audit.modules'));

        $sentence = SummaryRenderer::render(AuditCatalogue::definition('releases.withdrawn')['summary'], ['actor' => 'Asha Rao', 'with' => ['version' => '1.2.0']]);
        $this->assertSame('Asha Rao withdrew release 1.2.0', $sentence);

        // no sentence has a place for a title or a reason: even when it is handed one it does not print it
        $handed = ['actor' => 'Asha Rao', 'with' => ['version' => '1.2.0', 'title' => 'Zulu-Title-Marker', 'reason' => 'Zulu-Reason-Marker']];
        foreach ($types as $type) {
            $this->assertStringNotContainsString('Zulu-', SummaryRenderer::render(AuditCatalogue::definition('releases.' . $type)['summary'], $handed), $type);
        }
    }
}
