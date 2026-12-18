<?php

namespace App\Domain\GraphRag\Evaluation;

/**
 * Versioned evaluation dataset for G2G's Shared Evidence Contract — the
 * "Evaluation & Integration" layer built on top of the already-complete,
 * already-tested retrieval/evidence/graph code in `App\Domain\GraphRag`
 * (`EvidenceOrchestrator`, `EvidenceRagController`, `EvidenceCitationBuilder`,
 * `EvidenceBudgetEnforcer`). Nothing in that layer is touched here.
 *
 * EACH CASE IS A SMALL, SELF-DESCRIBING FIXTURE, NOT JUST AN ASSERTION. The
 * minimum required shape the task asked for is `{id, caseType, workflowCategory,
 * query, subjectType?, subjectId?, callerRole?, expectedAnswerStatus,
 * expectedEvidenceIds?, expectedFact?}`; this dataset additionally carries a
 * `fixture` key describing exactly what `GraphRagEvaluationService` must seed
 * (document_library rows, a faked `GraphRagRetriever::contextFor()` result) so
 * the dataset stays the single source of truth for both "what is expected" and
 * "what world produces it" — no separate per-case switch statement in the
 * service to drift out of sync with this file.
 *
 * WHY DOCUMENT RETRIEVAL IS NOT THE REAL FULLTEXT PATH HERE. `DocumentSearchService`'s
 * real term-matching uses MariaDB-only `MATCH() ... AGAINST()` SQL, which is not
 * valid SQLite grammar at all (confirmed by `EvidencePermissionEnforcementTest`'s
 * own docblock — not merely an unregistered function, so it cannot be shimmed the
 * way `JSON_EXTRACT`/`JSON_UNQUOTE` are elsewhere in this test suite) — and this
 * dataset is exercised through the real HTTP endpoint, whose `query` field is
 * `required` and so cannot be the empty string that test uses to dodge the same
 * problem. `GraphRagEvaluationService` therefore reuses the REAL, unmodified
 * `App\Services\Documents\DocumentAccess::visibleTo()` (the same method
 * `EvidencePermissionEnforcementTest` proves) but skips only the FULLTEXT
 * term-matching half of `DocumentSearchService::search()` — so every
 * private/organization/department/HR-elevated visibility outcome below is a
 * REAL permission decision, not a simulated one; only "does this word appear in
 * the text" is not exercised a second time by this dataset (that was never this
 * layer's job — `EvidencePermissionEnforcementTest` already owns it).
 *
 * `{callerId}` AND `{crossTenantPersonId}` ARE SUBSTITUTION TOKENS, not literal
 * values: the caller's own id (self-access competency evidence) and a
 * cross-tenant person's id cannot be known until `GraphRagEvaluationService`
 * creates those rows, so it string-replaces these tokens into
 * `expectedEvidenceIds`/`subjectId` right before scoring/dispatch.
 */
final class GraphRagEvaluationDataset
{
    public const DATASET_VERSION = '1.0.0';

    /** @return array<int, array<string, mixed>> */
    public static function cases(): array
    {
        return [
            [
                'id' => 'n1_private_document_visible_to_owner',
                'caseType' => 'normal',
                'workflowCategory' => 'document_knowledge',
                'query' => 'confidential salary review',
                'callerRole' => 'employee',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:501'],
                'expectedFact' => 'Annual salary reviews follow the confidential compensation band table.',
                'fixture' => [
                    'documents' => [
                        [
                            'id' => 501,
                            'title' => 'Confidential Salary Review Policy',
                            'extractedText' => 'Annual salary reviews follow the confidential compensation band table.',
                            'visibility' => 'private',
                            'ownerIsCaller' => true,
                        ],
                    ],
                ],
            ],
            [
                'id' => 'n2_private_document_denied_to_other_employee',
                'caseType' => 'normal',
                'workflowCategory' => 'document_knowledge',
                'query' => 'confidential salary review',
                'callerRole' => 'employee',
                'expectedAnswerStatus' => 'ok_no_evidence',
                'expectedEvidenceIds' => [],
                'fixture' => [
                    'documents' => [
                        [
                            'id' => 502,
                            'title' => 'Confidential Salary Review Policy',
                            'extractedText' => 'Annual salary reviews follow the confidential compensation band table.',
                            'visibility' => 'private',
                            'ownerIsCaller' => false,
                        ],
                    ],
                ],
            ],
            [
                'id' => 'n3_private_document_visible_to_hr_elevated_caller',
                'caseType' => 'normal',
                'workflowCategory' => 'document_knowledge',
                'query' => 'confidential salary review',
                'callerRole' => 'hr_manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:503'],
                'expectedFact' => 'Annual salary reviews follow the confidential compensation band table.',
                'fixture' => [
                    'documents' => [
                        [
                            'id' => 503,
                            'title' => 'Confidential Salary Review Policy',
                            'extractedText' => 'Annual salary reviews follow the confidential compensation band table.',
                            'visibility' => 'private',
                            'ownerIsCaller' => false,
                        ],
                    ],
                ],
            ],
            [
                'id' => 'n4_organization_wide_document_visible_to_everyone',
                'caseType' => 'normal',
                'workflowCategory' => 'document_knowledge',
                'query' => 'company holiday calendar',
                'callerRole' => 'employee',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:504'],
                'expectedFact' => 'The office is closed on all nationally gazetted public holidays.',
                'fixture' => [
                    'documents' => [
                        [
                            'id' => 504,
                            'title' => 'Company Holiday Calendar',
                            'extractedText' => 'The office is closed on all nationally gazetted public holidays.',
                            'visibility' => 'organization',
                            'ownerIsCaller' => false,
                        ],
                    ],
                ],
            ],
            [
                'id' => 'n5_competency_and_document_evidence_combined',
                'caseType' => 'normal',
                'workflowCategory' => 'competency_gap_explanation',
                'query' => 'fire safety training requirement',
                'callerRole' => 'employee',
                'jobRoleId' => 7701,
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:505', 'graph:JobRoleCompetency:7701:101', 'graph:PersonRating:{callerId}:201'],
                'expectedFact' => 'Job role #7701 requires competency "Fire Safety" at proficiency level 3 (mandatory).',
                'fixture' => [
                    'documents' => [
                        [
                            'id' => 505,
                            'title' => 'Fire Safety Training Manual',
                            'extractedText' => 'All staff complete annual fire safety training covering evacuation routes.',
                            'visibility' => 'organization',
                            'ownerIsCaller' => false,
                        ],
                    ],
                    'competency' => [
                        'jobRoleId' => 7701,
                        'competencyId' => 101,
                        'name' => 'Fire Safety',
                        'requiredProficiency' => 3,
                        'isMandatory' => true,
                    ],
                    'personRating' => [
                        'itemId' => 201,
                        'kasbaType' => 'knowledge',
                        'rating' => 4,
                        'source' => 'manager',
                        'ratedAt' => '2026-12-01',
                    ],
                ],
            ],
            [
                'id' => 'n6_competency_only_no_document_match',
                'caseType' => 'normal',
                'workflowCategory' => 'competency_gap_explanation',
                'query' => 'unrelated term zzz with no document match anywhere',
                'callerRole' => 'employee',
                'jobRoleId' => 7701,
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['graph:JobRoleCompetency:7701:102'],
                'expectedFact' => 'Job role #7701 requires competency "Data Privacy" at proficiency level 2 (optional).',
                'fixture' => [
                    'documents' => [],
                    'competency' => [
                        'jobRoleId' => 7701,
                        'competencyId' => 102,
                        'name' => 'Data Privacy',
                        'requiredProficiency' => 2,
                        'isMandatory' => false,
                    ],
                ],
            ],
            [
                'id' => 'n7_department_scoped_retrieval_includes_matching_department_document',
                'caseType' => 'normal',
                'workflowCategory' => 'department_scoped_retrieval',
                'query' => 'engineering onboarding checklist',
                'callerRole' => 'employee',
                'departmentId' => 55,
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:507'],
                'expectedFact' => 'New engineering hires complete the onboarding checklist within their first two weeks.',
                'fixture' => [
                    'documents' => [
                        [
                            'id' => 507,
                            'title' => 'Engineering Onboarding Checklist',
                            'extractedText' => 'New engineering hires complete the onboarding checklist within their first two weeks.',
                            'visibility' => 'department',
                            'departmentId' => 55,
                            'ownerIsCaller' => false,
                        ],
                    ],
                ],
            ],
            [
                'id' => 'm1_missing_data_no_jobrole_no_matching_document',
                'caseType' => 'missing_data',
                'workflowCategory' => 'missing_data_handling',
                'query' => 'a question with no evidence anywhere in this organisation',
                'callerRole' => 'employee',
                'expectedAnswerStatus' => 'ok_no_evidence',
                'expectedEvidenceIds' => [],
                'fixture' => [
                    'documents' => [],
                ],
            ],
            [
                'id' => 'a1_ambiguous_scope_entity_type_without_entity_id',
                'caseType' => 'ambiguous_scope',
                'workflowCategory' => 'scope_resolution',
                'query' => 'tell me about this person',
                'callerRole' => 'administrator',
                'subjectType' => 'Person',
                'subjectId' => null,
                // Sentinel, not a real `answer_status` value: this request never
                // reaches evidence retrieval at all — ContextAssembler rejects it
                // at HTTP 422 before EvidenceOrchestrator::build() is ever called.
                'expectedAnswerStatus' => 'rejected_ambiguous_scope',
                'fixture' => [
                    'documents' => [],
                ],
            ],
            [
                'id' => 'u1_unauthorized_person_in_another_tenant',
                'caseType' => 'unauthorized',
                'workflowCategory' => 'scope_resolution',
                'query' => 'tell me about this person',
                'callerRole' => 'administrator',
                'subjectType' => 'Person',
                'subjectId' => '{crossTenantPersonId}',
                // Sentinel: rejected at HTTP 403 by ContextAssembler before
                // retrieval runs — never a broader, still-answerable fallback.
                'expectedAnswerStatus' => 'rejected_unauthorized',
                'fixture' => [
                    'documents' => [],
                    'crossTenantPerson' => true,
                ],
            ],
        ];
    }

    public static function caseById(string $id): ?array
    {
        foreach (self::cases() as $case) {
            if ($case['id'] === $id) {
                return $case;
            }
        }

        return null;
    }

    /** @return array<int, array<string, mixed>> */
    public static function casesOfType(string $caseType): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (array $case): bool => $case['caseType'] === $caseType,
        ));
    }
}
