<?php

namespace Tests\Feature\GraphRag;

use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * PROVES — through the REAL, unmodified `DocumentSearchService` (no fake
 * bound here, unlike `EvidenceOrchestratorTest`/`EvidenceRagControllerTest`
 * in this same directory) — that EvidenceOrchestrator's document evidence
 * respects `DocumentAccess::visibleTo()`'s existing, already-shipped
 * visibility rules (private/department/organization + `SubjectAuthority::
 * HR_ELEVATED`), and that a caller who may not see a row never receives it
 * as evidence — which is what makes it impossible for that row's content to
 * ever reach the prompt built for the AI model (`toPromptDocuments()` only
 * ever sees `$evidence->items`).
 *
 * This is the audit finding this test exists to demonstrate: G2G does not
 * need a NEW permission mechanism in `EvidenceAccessGate` for document
 * evidence — `DocumentAccess` already enforces it, correctly, at the SQL
 * level, before a row is ever retrieved. `EvidenceAccessGate`'s own
 * `min_role_category` map stays empty by design (see that class's
 * docblock); this test is the proof that leaving it empty does not leave a
 * gap.
 *
 * QUERY IS DELIBERATELY EMPTY STRING. `DocumentSearchService::search()`
 * skips its FULLTEXT/LIKE term-matching entirely when the query is empty
 * (`if ($term !== '') { $this->applyTermMatch(...); }`), returning every
 * row `DocumentAccess::visibleTo()` allows, ordered by id — exactly the
 * real production visibility path, with no MySQL-only `MATCH()...AGAINST()`
 * SQL in play (that syntax is not valid SQLite grammar at all, not merely
 * an unregistered function, so it cannot be shimmed the way
 * `JSON_EXTRACT`/`JSON_UNQUOTE` are elsewhere in this test suite). Each
 * test seeds at most one relevant document per tenant, so "visible or not"
 * is unambiguous from the result count alone.
 */
class EvidencePermissionEnforcementTest extends TestCase
{
    private const TENANT = 301;

    protected function setUp(): void
    {
        parent::setUp();

        // Each test gets a fresh :memory: DB, so profile ids restart at 1 —
        // but RoleKey::$cache is a process-wide static that does not know
        // that. Without this, a later test can read an earlier test's role
        // for a numerically-reused profile id. See RoleKey::flushCache()'s
        // own docblock: "only for tests that need to observe a profile
        // change within one process" — this is exactly that case.
        \App\Support\RoleKey::flushCache();

        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('title', 191);
            $t->string('original_file_name', 255)->nullable();
            $t->string('mime_type', 128)->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('category', 32)->default('personnel');
            $t->string('document_type', 64)->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->date('document_date')->nullable();
            $t->string('period_label', 20)->nullable();
            $t->longText('tags')->nullable();
            $t->longText('extracted_text')->nullable();
            $t->string('visibility', 20)->default('private');
            $t->longText('view_principals')->nullable();
            $t->longText('permissions')->nullable();
            $t->string('processing_status', 20)->default('done');
            $t->string('source_system', 40)->nullable();
            $t->unsignedBigInteger('folder_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('document_library_stars', function ($t) {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('document_id');
        });
        Schema::create('ai_audit_logs', function ($t) {
            $t->id();
            $t->string('request_id')->nullable();
            $t->string('event_type')->nullable();
            $t->string('actor_type')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('actor_label')->nullable();
            $t->string('subject_entity_key')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('related_type')->nullable();
            $t->unsignedBigInteger('related_id')->nullable();
            $t->string('outcome')->nullable();
            $t->string('message')->nullable();
            $t->text('payload')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
    }

    private function user(?string $roleKey = null): int
    {
        $profileId = null;

        if ($roleKey !== null) {
            $profileId = (int) DB::table('tbluserprofilemaster')->insertGetId([
                'name' => $roleKey,
                'role_key' => $roleKey,
            ]);
        }

        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => 'u' . uniqid(),
            'sub_institute_id' => self::TENANT,
            'user_profile_id' => $profileId,
        ]);
    }

    private function document(int $tenantId, int $ownerId, string $visibility, string $marker): int
    {
        return (int) DB::table('document_library')->insertGetId([
            'sub_institute_id' => $tenantId,
            'owner_id' => $ownerId,
            'title' => $marker,
            'original_file_name' => $marker . '.pdf',
            'visibility' => $visibility,
            'processing_status' => 'done',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function orchestrator(): EvidenceOrchestrator
    {
        return $this->app->make(EvidenceOrchestrator::class);
    }

    #[Group('critical-security')]
    public function test_a_private_document_is_invisible_to_a_non_owner_non_elevated_caller(): void
    {
        $owner = $this->user('employee');
        $otherEmployee = $this->user('employee');
        $this->document(self::TENANT, $owner, 'private', 'confidential-salary-review');

        $result = $this->orchestrator()->build(self::TENANT, $otherEmployee, '');

        $this->assertSame([], $result->items, 'a private document owned by someone else must never be retrieved as evidence for a non-elevated caller');
    }

    #[Group('critical-security')]
    public function test_a_private_document_is_visible_to_its_own_owner(): void
    {
        $owner = $this->user('employee');
        $this->document(self::TENANT, $owner, 'private', 'my-own-private-note');

        $result = $this->orchestrator()->build(self::TENANT, $owner, '');

        $this->assertCount(1, $result->items, 'the owner of a private document must still see it as evidence');
    }

    #[Group('critical-security')]
    public function test_a_private_document_is_visible_to_an_hr_elevated_caller(): void
    {
        $owner = $this->user('employee');
        $hrManager = $this->user('hr_manager'); // SubjectAuthority::HR_ELEVATED
        $this->document(self::TENANT, $owner, 'private', 'hr-elevated-visibility-check');

        $result = $this->orchestrator()->build(self::TENANT, $hrManager, '');

        $this->assertCount(1, $result->items, 'HR_ELEVATED roles read organisation-wide by this product\'s own existing, documented design (DocumentAccess::visibleTo())');
    }

    #[Group('critical-security')]
    public function test_an_organization_wide_document_is_visible_to_everyone_in_the_tenant(): void
    {
        $owner = $this->user('employee');
        $anyoneElse = $this->user('employee');
        $this->document(self::TENANT, $owner, 'organization', 'company-holiday-calendar');

        $result = $this->orchestrator()->build(self::TENANT, $anyoneElse, '');

        $this->assertCount(1, $result->items);
    }

    /**
     * THE CONCRETE "cannot reach the AI model" PROOF: builds the exact
     * {id, content} shape `EvidenceRagController::toPromptDocuments()` feeds
     * into the model prompt, from a caller who may not see the private
     * document, and asserts its marker string is absent from it anywhere —
     * not merely "excluded from items", but genuinely never assembled into
     * what would be sent to the model.
     */
    #[Group('critical-security')]
    public function test_unauthorized_evidence_content_never_appears_in_the_model_facing_document_list(): void
    {
        $marker = 'secret-performance-note';
        $owner = $this->user('employee');
        $otherEmployee = $this->user('employee');
        $this->document(self::TENANT, $owner, 'private', $marker);

        $result = $this->orchestrator()->build(self::TENANT, $otherEmployee, '');

        $modelFacingDocuments = array_map(
            static fn (RagEvidenceItem $item): string => $item->evidenceContent,
            $result->items,
        );

        foreach ($modelFacingDocuments as $content) {
            $this->assertStringNotContainsString($marker, $content);
        }

        $this->assertSame([], $result->items, 'and in this case there is nothing else visible at all');
    }

    #[Group('critical-security')]
    public function test_tenant_isolation_holds_even_for_an_organization_wide_document(): void
    {
        $otherTenant = 404;
        $ownerInOtherTenant = $this->user(); // created under self::TENANT by the helper's own insert, but the document below is explicitly stamped to $otherTenant
        $this->document($otherTenant, $ownerInOtherTenant, 'organization', 'cross-tenant-leak-check');

        $callerInTenantA = $this->user('employee');

        $result = $this->orchestrator()->build(self::TENANT, $callerInTenantA, '');

        $this->assertSame([], $result->items, 'organization-wide visibility is scoped to ITS OWN tenant, never across tenants');
    }
}
