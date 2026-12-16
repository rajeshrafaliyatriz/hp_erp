<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\Actor;
use App\Domain\Fields\FieldAuthority;
use App\Domain\Fields\FieldDefinition;
use App\Domain\Fields\FieldResolver;
use App\Domain\Fields\Surface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the scope rules R1 to R5 against the hand-written truth table `scope-vectors.json`. There is deliberately NO TypeScript copy of these rules (the contract says the client renders what
 * the server resolved and never decides scope itself), so this is the file's only reader; what the two languages DO share is the validation of an answer (`validation-vectors.json`, run by
 * `ValidatorVectorsTest` here and by `lib/fields/validation-vectors.test.ts` in the front end). Every case of the file is its own
 * data-provider row, so a failure names the case. The organisations of the file are numbered in the order the file lists them (P = 1, B1 = 2, B2 = 3, O = 4, X = 5).
 */
final class ScopeVectorsTest extends TestCase
{
    /** The tracked folder is lower-case `docs/`, the one on disk is `Docs/`. */
    private const FILE = 'docs/platform-services/field-settings/_evidence/vectors/scope-vectors.json';

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, int>, 2: array<string, ?string>}> */
    public static function resolveCases(): array
    {
        $vectors = self::vectors();
        $rows = [];

        foreach ($vectors['cases'] as $case) {
            $rows[$case['id']] = [$case, self::orgIds($vectors), $vectors['hierarchy']];
        }

        return $rows;
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, int>}> */
    public static function canEditCases(): array
    {
        $vectors = self::vectors();
        $rows = [];

        foreach ($vectors['canEdit'] as $case) {
            $rows[$case['id']] = [$case, self::orgIds($vectors)];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, int>  $ids
     * @param  array<string, ?string>  $hierarchy
     */
    #[DataProvider('resolveCases')]
    public function test_the_resolver_returns_exactly_the_visible_ids_in_order(array $case, array $ids, array $hierarchy): void
    {
        $definitions = array_map(static fn (array $d): FieldDefinition => self::definition($d, $ids), $case['defs']);

        $this->assertNotSame([], $case['asks'], 'a case that asks nothing proves nothing');

        foreach ($case['asks'] as $orgName => $expectedIds) {
            $orgId = $orgName === '_none' ? null : $ids[$orgName];
            $parentName = $orgName === '_none' ? null : ($hierarchy[$orgName] ?? null);
            $parentId = $parentName === null ? null : $ids[$parentName];
            $states = $orgName === '_none' ? [] : self::statesFor($case['orgState'] ?? [], $orgName);

            // Visibility is a question about the organisation, so the answer must not move with the screen.
            foreach (Surface::all() as $surface) {
                $actor = new Actor(userId: 1, orgId: $orgId, roleKey: 'employee', profileId: 1);
                $got = array_map(
                    static fn ($field): int => $field->definition->id,
                    FieldResolver::resolve($definitions, $orgId, $parentId, $states, $surface, $actor),
                );

                $this->assertSame($expectedIds, $got, "case {$case['id']}: organisation {$orgName} on the {$surface} surface");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, int>  $ids
     */
    #[DataProvider('canEditCases')]
    public function test_the_authority_agrees_with_the_edit_vector(array $case, array $ids): void
    {
        $definition = self::definition($case['def'] + ['key' => 'k'], $ids);
        $request = $case['request'];
        $orgId = $ids[$request['org']];
        $actor = new Actor(userId: 1, orgId: $orgId, roleKey: 'administrator', profileId: 1, isPlatformOwner: $request['platformOwner'], isDelegate: $request['delegate']);

        $this->assertSame($case['expect'], FieldAuthority::canManage($definition, $orgId, $actor), "case {$case['id']}");
    }

    public function test_the_file_is_not_empty_so_a_missing_provider_cannot_pass_silently(): void
    {
        $vectors = self::vectors();

        $this->assertGreaterThanOrEqual(13, count($vectors['cases']));
        $this->assertGreaterThanOrEqual(8, count($vectors['canEdit']));
        $this->assertSame(['P', 'B1', 'B2', 'O', 'X'], array_keys($vectors['hierarchy']));
    }

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        $path = dirname(__DIR__, 3) . '/' . self::FILE;

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $vectors
     * @return array<string, int>
     */
    private static function orgIds(array $vectors): array
    {
        $ids = [];
        $next = 1;

        foreach (array_keys($vectors['hierarchy']) as $name) {
            $ids[$name] = $next++;
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $d
     * @param  array<string, int>  $ids
     */
    private static function definition(array $d, array $ids): FieldDefinition
    {
        return FieldBuilder::definition([
            'id' => $d['id'],
            'key' => $d['key'] ?? 'k' . $d['id'],
            'scope' => $d['scope'],
            'ownerOrgId' => isset($d['owner']) ? $ids[$d['owner']] : null,
            'state' => $d['state'] ?? 'active',
            'sortOrder' => $d['sort'] ?? 0,
            'legacyCommonToAll' => $d['legacyCommonToAll'] ?? false,
            'originOrgId' => isset($d['origin']) ? $ids[$d['origin']] : null,
        ]);
    }

    /**
     * The on/off choices of ONE organisation: the file keys them by organisation name, then by field id.
     *
     * @param  array<string, array<string|int, bool>>  $orgState
     * @return array<int, bool>
     */
    private static function statesFor(array $orgState, string $orgName): array
    {
        $states = [];

        foreach ($orgState[$orgName] ?? [] as $fieldId => $enabled) {
            $states[(int) $fieldId] = $enabled;
        }

        return $states;
    }
}
