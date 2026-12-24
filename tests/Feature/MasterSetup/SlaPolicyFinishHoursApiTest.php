<?php

namespace Tests\Feature\MasterSetup;

use App\Http\Controllers\Api\Crm\CrmSlaPolicyController;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsTicketFinishWorld;
use Tests\TestCase;

/**
 * THE SLA POLICY EDITOR SAVES THE FINISH HOURS (Master Setup B9, owner's answer of 24 Dec 2026): next to "first response within (hours)", a priority gets "finish hours": the time a ticket of that
 * priority has to be finished. Empty = no finish time for that priority.
 *
 * The REAL `CrmSlaPolicyController` (`index`, `store`, `updateEscalation`, `destroy`) against the in-memory database with the real `crm_sla_policies` migrations plus the new one (`BuildsTicketFinishWorld`).
 * Only the token step is replaced: the identity is organisation 10's (or 11's where a test says so). The route's rights are the ones the screen already needed (Tickets, edit): no new route.
 *
 * WHAT NEVER MOVES: the answers before this change were recorded from the UNCHANGED back end into tests/Fixtures/crm_support/before_finish_time/policies-*.json. Taking `"resolutionHours":...,` out of today's
 * answer must give those bytes back.
 */
class SlaPolicyFinishHoursApiTest extends TestCase
{
    use BuildsTicketFinishWorld;

    private const NEW_KEY = '/"resolutionHours":(?:null|[0-9.]+),/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTicketFinishWorld();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function policies(int $tenant = self::FW_T): CrmSlaPolicyController
    {
        $controller = new class extends CrmSlaPolicyController {
            public int $tenant = 10;

            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 1, 'user' => null];
            }
        };
        $controller->tenant = $tenant;

        return $controller;
    }

    /** @param array<string, mixed> $body */
    private function save(array $body, int $tenant = self::FW_T): JsonResponse
    {
        return $this->policies($tenant)->store(Request::create('/api/crm/sla-policies', 'POST', $body));
    }

    private function row(int $id): ?object
    {
        return DB::table('crm_sla_policies')->where('id', $id)->first();
    }

    /** @return array<string, mixed> the `data` of an answer; the two hours keys of a saved policy are read as numbers (JSON prints a whole number without its fraction: 4 and 4.0 are the same value) */
    private function data(JsonResponse $response): array
    {
        $data = json_decode($response->getContent(), true)['data'];

        foreach (['responseHours', 'resolutionHours'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (float) $data[$key];
            }
        }

        return $data;
    }

    private function golden(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/crm_support/before_finish_time/' . $name . '.json'));
    }

    // ── saving ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_new_policy_is_saved_with_its_finish_hours_and_answered_with_them(): void
    {
        $response = $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => 8]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('{"status":1,"message":"SLA policy saved.","data":{"id":"1","priority":"Urgent","responseHours":4,"resolutionHours":8,"escalateToUserId":null,"escalateToName":null,"autoReassignOnBreach":false}}', $response->getContent());
        $this->assertSame(8.0, (float) $this->row(1)->resolution_hours);
        $this->assertSame(4.0, (float) $this->row(1)->response_hours);
        $this->assertSame(self::FW_T, (int) $this->row(1)->sub_institute_id);
    }

    public function test_the_finish_hours_may_be_part_of_an_hour(): void
    {
        $response = $this->save(['priority' => 'High', 'responseHours' => 1, 'resolutionHours' => 1.5]);

        $this->assertSame(1.5, $this->data($response)['resolutionHours']);
        $this->assertSame(1.5, (float) $this->row(1)->resolution_hours);
    }

    public function test_an_existing_policy_changes_its_finish_hours_and_stays_one_row(): void
    {
        $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => 8]);

        $changed = $this->save(['priority' => 'Urgent', 'responseHours' => 3, 'resolutionHours' => 12.5]);

        $this->assertSame(200, $changed->getStatusCode(), 'saved again for the same priority: the existing row is updated');
        $this->assertSame(['id' => '1', 'priority' => 'Urgent', 'responseHours' => 3.0, 'resolutionHours' => 12.5, 'escalateToUserId' => null, 'escalateToName' => null, 'autoReassignOnBreach' => false], $this->data($changed));
        $this->assertSame(1, DB::table('crm_sla_policies')->count());
        $this->assertSame([3.0, 12.5], [(float) $this->row(1)->response_hours, (float) $this->row(1)->resolution_hours]);
    }

    /** @return array<string, array{0: mixed}> */
    public static function emptyValues(): array
    {
        return ['null, as a screen sends a cleared box' => [null], 'the empty string, as a form sends it' => ['']];
    }

    #[DataProvider('emptyValues')]
    public function test_an_empty_finish_hours_clears_it_and_the_priority_has_no_finish_time(mixed $empty): void
    {
        $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => 8]);

        $cleared = $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => $empty]);

        $this->assertSame(200, $cleared->getStatusCode());
        $this->assertNull($this->data($cleared)['resolutionHours']);
        $this->assertNull($this->row(1)->resolution_hours, 'saved as NULL, not as zero');
        $this->assertSame(4.0, (float) $this->row(1)->response_hours, 'the reply time is untouched');
    }

    #[DataProvider('emptyValues')]
    public function test_a_new_policy_may_be_saved_with_no_finish_hours(mixed $empty): void
    {
        $response = $this->save(['priority' => 'Normal', 'responseHours' => 24, 'resolutionHours' => $empty]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertNull($this->data($response)['resolutionHours']);
        $this->assertNull($this->row(1)->resolution_hours);
    }

    public function test_a_save_that_does_not_name_the_finish_hours_never_touches_them(): void
    {
        $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => 8]);

        // a screen that only knows the reply time (or an import): the finish hours are not in the request at all
        $replyOnly = $this->save(['priority' => 'Urgent', 'responseHours' => 6]);

        $this->assertSame(200, $replyOnly->getStatusCode());
        $this->assertSame(['responseHours' => 6.0, 'resolutionHours' => 8.0], ['responseHours' => $this->data($replyOnly)['responseHours'], 'resolutionHours' => $this->data($replyOnly)['resolutionHours']]);
        $this->assertSame(8.0, (float) $this->row(1)->resolution_hours, 'what was saved for the finish time stays');
        $this->assertSame(6.0, (float) $this->row(1)->response_hours);
    }

    // ── checking ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function badFinishHours(): array
    {
        return [
            'zero' => [0, 'The finish hours field must be at least 0.25.'],
            'a fifth of an hour' => [0.2, 'The finish hours field must be at least 0.25.'],
            'negative' => [-1, 'The finish hours field must be at least 0.25.'],
            'not a number' => ['abc', 'The finish hours field must be a number.'],
            'more than a year' => [8760.01, 'The finish hours field must not be greater than 8760.'],
            'far more than a year' => [100000, 'The finish hours field must not be greater than 8760.'],
        ];
    }

    #[DataProvider('badFinishHours')]
    public function test_finish_hours_are_checked_like_the_reply_hours_and_nothing_is_saved_when_they_are_wrong(mixed $bad, string $message): void
    {
        $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => 8]);

        $response = $this->save(['priority' => 'Urgent', 'responseHours' => 9, 'resolutionHours' => $bad]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['status' => 0, 'message' => $message], json_decode($response->getContent(), true));
        $this->assertSame([4.0, 8.0], [(float) $this->row(1)->response_hours, (float) $this->row(1)->resolution_hours], 'nothing of the request was saved');
    }

    public function test_the_edges_are_accepted(): void
    {
        foreach ([0.25, 8760] as $edge) {
            $response = $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => $edge]);

            $this->assertContains($response->getStatusCode(), [200, 201], "finish hours {$edge}");
            $this->assertSame((float) $edge, (float) $this->row(1)->resolution_hours);
        }
    }

    public function test_the_reply_hours_are_checked_first_and_their_message_is_the_one_it_always_was(): void
    {
        $this->seedFinishStory();

        $bad = $this->save(['priority' => 'Low', 'responseHours' => 0]);
        $this->assertSame($this->golden('policies-store-invalid'), $bad->getContent() . '|' . $bad->getStatusCode(), 'the same bytes as before this change');

        // both wrong: the reply hours still speak first
        $both = $this->save(['priority' => 'Low', 'responseHours' => 0, 'resolutionHours' => 0]);
        $this->assertSame('The response hours field must be at least 0.25.', json_decode($both->getContent(), true)['message']);
    }

    // ── what never moves ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_is_the_old_answer_with_one_more_key_on_every_row(): void
    {
        $this->seedFinishStory();

        $raw = $this->policies()->index(Request::create('/api/crm/sla-policies', 'GET'))->getContent();

        $this->assertSame(3, preg_match_all(self::NEW_KEY, $raw), 'one on each of the three rows');
        $this->assertSame($this->golden('policies-index'), preg_replace(self::NEW_KEY, '', $raw), 'take it out and the old answer is back, byte for byte');
        $this->assertStringContainsString('{"id":"1","priority":"Urgent","responseHours":4,"resolutionHours":8,"escalateToUserId":null', $raw);
        $this->assertStringContainsString('{"id":"2","priority":"High","responseHours":2,"resolutionHours":24,"escalateToUserId":null', $raw);
        $this->assertStringContainsString('{"id":"3","priority":"Normal","responseHours":24,"resolutionHours":null,"escalateToUserId":null', $raw);
    }

    public function test_a_save_that_names_no_finish_hours_answers_the_old_answer_with_one_more_key(): void
    {
        $this->seedFinishStory();

        $new = $this->save(['priority' => 'Low', 'responseHours' => 36]);
        $this->assertSame($this->golden('policies-store-new'), preg_replace(self::NEW_KEY, '', $new->getContent()) . '|' . $new->getStatusCode());
        $this->assertNull($this->data($new)['resolutionHours']);

        $again = $this->save(['priority' => 'Low', 'responseHours' => 12]);
        $this->assertSame($this->golden('policies-store-existing'), preg_replace(self::NEW_KEY, '', $again->getContent()) . '|' . $again->getStatusCode());
    }

    // ── another organisation ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_organisations_policies_never_cross_into_another(): void
    {
        $this->seedFinishStory();   // organisation 10: Urgent 4/8, High 2/24, Normal 24/none (ids 1 to 3); organisation 11: Urgent 4/2 (id 4)

        $mine = $this->data($this->policies(self::FW_T)->index(Request::create('/api/crm/sla-policies', 'GET')));
        $theirs = $this->data($this->policies(self::FW_OTHER)->index(Request::create('/api/crm/sla-policies', 'GET')));
        $this->assertSame(['2', '3', '1'], array_column($mine['policies'], 'id'));
        $this->assertSame([['4', 2.0]], array_map(fn ($p) => [$p['id'], (float) $p['resolutionHours']], $theirs['policies']));

        // saving the same priority in one organisation changes that organisation's row only
        $this->save(['priority' => 'Urgent', 'responseHours' => 5, 'resolutionHours' => 9], self::FW_T);
        $this->assertSame([5.0, 9.0], [(float) $this->row(1)->response_hours, (float) $this->row(1)->resolution_hours]);
        $this->assertSame([4.0, 2.0], [(float) $this->row(4)->response_hours, (float) $this->row(4)->resolution_hours], "organisation 11's row is untouched");

        $this->save(['priority' => 'Urgent', 'responseHours' => 7, 'resolutionHours' => 3], self::FW_OTHER);
        $this->assertSame([5.0, 9.0], [(float) $this->row(1)->response_hours, (float) $this->row(1)->resolution_hours], "organisation 10's row is untouched");
        $this->assertSame([7.0, 3.0], [(float) $this->row(4)->response_hours, (float) $this->row(4)->resolution_hours]);

        // a priority only one has is a new row in that one's own organisation
        $created = $this->save(['priority' => 'Critical', 'responseHours' => 1, 'resolutionHours' => 2], self::FW_OTHER);
        $this->assertSame(self::FW_OTHER, (int) $this->row((int) $this->data($created)['id'])->sub_institute_id);

        // and it cannot be removed or edited from the wrong organisation
        $removed = $this->policies(self::FW_T)->destroy(Request::create('/api/crm/sla-policies/4', 'DELETE'), 4);
        $this->assertSame(404, $removed->getStatusCode());
        $this->assertNotNull($this->row(4));
        $escalated = $this->policies(self::FW_T)->updateEscalation(Request::create('/api/crm/sla-policies/4/escalation', 'PATCH', ['autoReassignOnBreach' => false]), 4);
        $this->assertSame(404, $escalated->getStatusCode());
    }

    // ── the escalation settings ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_escalation_settings_answer_the_finish_hours_and_never_change_them(): void
    {
        $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => 8]);
        DB::table('tbluser')->insert(['id' => 7, 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => self::FW_T]);

        $response = $this->policies()->updateEscalation(Request::create('/api/crm/sla-policies/1/escalation', 'PATCH', ['escalateToUserId' => 7, 'autoReassignOnBreach' => true]), 1);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['id' => '1', 'priority' => 'Urgent', 'responseHours' => 4.0, 'resolutionHours' => 8.0, 'escalateToUserId' => '7', 'escalateToName' => 'Asha Rao', 'autoReassignOnBreach' => true], $this->data($response));
        $this->assertSame(8.0, (float) $this->row(1)->resolution_hours);

        // saving the times again keeps who it is escalated to
        $this->save(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => 10]);
        $this->assertSame([7, 1, 10.0], [(int) $this->row(1)->escalate_to_user_id, (int) $this->row(1)->auto_reassign_on_breach, (float) $this->row(1)->resolution_hours]);
    }

    public function test_removing_a_policy_removes_its_finish_hours_with_it(): void
    {
        $this->seedFinishStory();

        $response = $this->policies()->destroy(Request::create('/api/crm/sla-policies/1', 'DELETE'), 1);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($this->row(1));
        $this->assertNotNull($this->row(4), "another organisation's Urgent policy stays");
    }

    // ── a host the migration has not reached ───────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_the_migration_has_not_reached_lists_and_saves_the_reply_time_as_always(): void
    {
        $this->seedFinishStory();
        Schema::table('crm_sla_policies', fn ($t) => $t->dropColumn('resolution_hours'));
        $this->assertFalse(Schema::hasColumn('crm_sla_policies', 'resolution_hours'));

        $raw = $this->policies()->index(Request::create('/api/crm/sla-policies', 'GET'))->getContent();
        $this->assertSame($this->golden('policies-index'), preg_replace(self::NEW_KEY, '', $raw), 'the list is the old answer plus the key, empty');
        $this->assertSame(3, substr_count($raw, '"resolutionHours":null,'));

        // a save with no finish hours in it, and one that clears them (nothing to clear), work exactly as before
        $new = $this->save(['priority' => 'Low', 'responseHours' => 36]);
        $this->assertSame($this->golden('policies-store-new'), preg_replace(self::NEW_KEY, '', $new->getContent()) . '|' . $new->getStatusCode());
        $cleared = $this->save(['priority' => 'Low', 'responseHours' => 12, 'resolutionHours' => null]);
        $this->assertSame(200, $cleared->getStatusCode());
        $this->assertSame(12.0, (float) $this->row(5)->response_hours);
        $emptyText = $this->save(['priority' => 'Low', 'responseHours' => 20, 'resolutionHours' => '']);
        $this->assertSame(200, $emptyText->getStatusCode());
    }

    public function test_a_host_the_migration_has_not_reached_says_so_in_plain_words_instead_of_losing_the_finish_hours(): void
    {
        $this->seedFinishStory();
        Schema::table('crm_sla_policies', fn ($t) => $t->dropColumn('resolution_hours'));

        $response = $this->save(['priority' => 'Urgent', 'responseHours' => 9, 'resolutionHours' => 8]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('{"status":0,"message":"Finish hours cannot be saved on this system yet. Ask your administrator to finish the update."}', $response->getContent());
        $this->assertSame(4.0, (float) $this->row(1)->response_hours, 'nothing of the request was saved, not even the reply time');

        $newPriority = $this->save(['priority' => 'Brand new', 'responseHours' => 2, 'resolutionHours' => 5]);
        $this->assertSame(422, $newPriority->getStatusCode());
        $this->assertSame(0, DB::table('crm_sla_policies')->where('priority', 'Brand new')->count());
    }
}
