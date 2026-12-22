<?php

namespace App\Support\Competency;

/**
 * A FRAMEWORK IS AN APPROVED MODEL A ROLE CAN ADOPT - the pure rules (FO9, DEC3 = A, 7 Dec 2026). No database in here: the controllers load the rows (always inside one organisation) and hand them over.
 *
 * ONE MEMBERSHIP SOURCE. Two records said which competencies belong to a framework and they never agreed (measured 7 Dec: 0 of 11 on dev tenant 6; 11 of 11 on live tenant 6; 0 of 155 on tenant 1):
 *
 *     competency.framework_id                  the FILING. One competency sits in one framework, which a join table cannot enforce, and it is what the Competency Library form writes.
 *     s_competency_framework_items             a target row per (framework, competency) with an optional level.
 *
 * Decision: `competency.framework_id` IS membership. A target row only carries the optional DEFAULT LEVEL of a member. A target row for a competency that is not a member (it is filed under another
 * framework, under none, or no longer exists) is an ORPHAN: it is reported and never read as a default. A member with no target row (or a row with no level) has NO default level - and nothing in
 * this class ever invents one.
 *
 * WHAT A ROLE'S FRAMEWORK IS. `s_competency_frameworks.jobrole_id`, as it always was. A framework that is ARCHIVED expects nothing of its role any more, so it is left out of "not applied" and
 * "contradicts" and cannot be adopted. A framework tied to a role that no longer exists, an ARCHIVED competency and a deleted competency are never offered either (an archived competency is not
 * offered for a new choice anywhere: see CompetencyArchive).
 *
 * The three lists a person can act on:
 *   not applied   a member of the role's framework that the role does not require        -> adopt the framework (it adds the ones that carry a default level)
 *   contradicts   the role's level differs from the member's DEFAULT level                -> reported only; a deliberate override stays listed
 *   no framework  a requirement whose competency has no filing (none / the framework is gone / the competency is gone) -> file the competency in the Competency Library
 * and the fourth is informational: orphan target rows.
 */
final class FrameworkAdoption
{
    /** The matrix lock both adoption calls ask for (the same screen and right as every other Competency Framework add). */
    public const LOCK = '/module/capability-intelligence/competency-framework@add';

    public const MIN_LEVEL = 1;

    public const MAX_LEVEL = 5;

    /** The only framework state that expects nothing: archived. Draft and active both expect it (a draft is shown as such in the dialog). */
    public static function isOpen(?string $status): bool
    {
        return strtolower(trim((string) $status)) !== 'archived';
    }

    /** A level the engine can express (1-5), or null. A 0, a 6 or text is "no level", never clamped into a real one. */
    public static function level($value): ?int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        $level = (int) $value;

        return ($level >= self::MIN_LEVEL && $level <= self::MAX_LEVEL) ? $level : null;
    }

    /** @return array<string,mixed> */
    private static function row($row): array
    {
        return is_array($row) ? $row : (array) $row;
    }

    /**
     * The default level of each MEMBER, by "frameworkId:competencyId". A target row that is not a member's own filing is not a default for anybody.
     *
     * @param  array<int, array<string,mixed>>  $competencies  keyed by competency id (framework_id)
     * @param  iterable<mixed>  $items
     * @return array<string,int>
     */
    public static function defaults(array $competencies, iterable $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $item = self::row($item);
            $competency = $competencies[(int) $item['competency_id']] ?? null;
            $level = self::level($item['required_proficiency'] ?? null);
            if ($competency === null || $level === null || (int) ($competency['framework_id'] ?? 0) !== (int) $item['framework_id']) {
                continue;
            }
            $out[(int) $item['framework_id'] . ':' . (int) $item['competency_id']] = $level;
        }

        return $out;
    }

    /**
     * THE FOUR RECONCILIATION LISTS from the canonical source.
     *
     * @param  iterable<mixed>  $frameworks    live frameworks of ONE organisation: id, name, status, jobrole_id
     * @param  iterable<mixed>  $competencies  live competencies of the SAME organisation: id, name, framework_id, approve_status
     * @param  iterable<mixed>  $items         target rows of the organisation: framework_id, competency_id, required_proficiency
     * @param  iterable<mixed>  $requirements  role requirements of the organisation: jobrole_id, competency_id, required_proficiency
     * @param  array<int,string>  $roleNames   live roles of the organisation, id => name
     * @return array{not_applied: list<array<string,mixed>>, no_framework: list<array<string,mixed>>, contradicts: list<array<string,mixed>>, orphan_targets: list<array<string,mixed>>}
     */
    public static function reconcile(iterable $frameworks, iterable $competencies, iterable $items, iterable $requirements, array $roleNames): array
    {
        $fw = [];
        foreach ($frameworks as $f) {
            $f = self::row($f);
            $fw[(int) $f['id']] = $f;
        }
        $comp = [];
        foreach ($competencies as $c) {
            $c = self::row($c);
            $comp[(int) $c['id']] = $c;
        }
        $items = array_map([self::class, 'row'], is_array($items) ? $items : iterator_to_array($items, false));
        $requirements = array_map([self::class, 'row'], is_array($requirements) ? $requirements : iterator_to_array($requirements, false));

        $default = self::defaults($comp, $items);
        $held = [];
        foreach ($requirements as $r) {
            $held[(int) $r['jobrole_id'] . ':' . (int) $r['competency_id']] = $r;
        }

        // members of each framework, never an archived competency
        $members = [];
        foreach ($comp as $c) {
            $fid = $c['framework_id'] === null ? 0 : (int) $c['framework_id'];
            if ($fid > 0 && isset($fw[$fid]) && !CompetencyArchive::isArchived($c['approve_status'] ?? null)) {
                $members[$fid][] = $c;
            }
        }

        // 1. NOT APPLIED
        $notApplied = [];
        foreach ($fw as $f) {
            $role = $f['jobrole_id'] === null ? 0 : (int) $f['jobrole_id'];
            if ($role === 0 || !isset($roleNames[$role]) || !self::isOpen($f['status'] ?? null)) {
                continue;
            }
            foreach ($members[(int) $f['id']] ?? [] as $c) {
                if (isset($held[$role . ':' . (int) $c['id']])) {
                    continue;
                }
                $notApplied[] = [
                    'framework_id'     => (int) $f['id'],
                    'framework_name'   => $f['name'],
                    'jobrole_id'       => $role,
                    'jobrole'          => $roleNames[$role],
                    'competency_id'    => (int) $c['id'],
                    'competency_name'  => $c['name'],
                    // the default level of this member, or null: the framework gave none
                    'framework_target' => $default[(int) $f['id'] . ':' . (int) $c['id']] ?? null,
                ];
            }
        }

        // 2. NO FRAMEWORK, and 3. CONTRADICTS - both read the requirements
        $noFramework = [];
        $contradicts = [];
        foreach ($requirements as $r) {
            $role = (int) $r['jobrole_id'];
            $c = $comp[(int) $r['competency_id']] ?? null;
            $level = self::level($r['required_proficiency'] ?? null);

            $reason = null;
            if ($c === null) {
                $reason = 'competency_missing';
            } elseif ($c['framework_id'] === null || (int) $c['framework_id'] === 0) {
                $reason = 'not_filed';
            } elseif (!isset($fw[(int) $c['framework_id']])) {
                $reason = 'framework_missing';
            }

            if ($reason !== null) {
                $noFramework[] = [
                    'jobrole_id'      => $role,
                    'jobrole'         => $roleNames[$role] ?? null,
                    'competency_id'   => (int) $r['competency_id'],
                    'competency_name' => $c['name'] ?? null,
                    'role_target'     => $r['required_proficiency'] !== null ? (int) $r['required_proficiency'] : null,
                    'reason'          => $reason,
                ];
                continue;
            }

            $f = $fw[(int) $c['framework_id']];
            if ((int) ($f['jobrole_id'] ?? 0) !== $role || !isset($roleNames[$role]) || !self::isOpen($f['status'] ?? null)) {
                continue;
            }
            $framework = $default[(int) $f['id'] . ':' . (int) $c['id']] ?? null;
            if ($framework !== null && $level !== null && $framework !== $level) {
                $contradicts[] = [
                    'framework_id'     => (int) $f['id'],
                    'framework_name'   => $f['name'],
                    'jobrole_id'       => $role,
                    'jobrole'          => $roleNames[$role],
                    'competency_id'    => (int) $c['id'],
                    'competency_name'  => $c['name'],
                    'framework_target' => $framework,
                    'role_target'      => $level,
                ];
            }
        }

        // 4. ORPHAN TARGETS - a target row whose competency does not claim that framework (unchanged from before this step)
        $orphans = [];
        foreach ($items as $it) {
            $c = $comp[(int) $it['competency_id']] ?? null;
            if ($c !== null && (int) ($c['framework_id'] ?? 0) === (int) $it['framework_id']) {
                continue;
            }
            $orphans[] = [
                'framework_id'           => (int) $it['framework_id'],
                'framework_name'         => $fw[(int) $it['framework_id']]['name'] ?? null,
                'competency_id'          => (int) $it['competency_id'],
                'competency_name'        => $c['name'] ?? null,
                'competency_filed_under' => ($c !== null && $c['framework_id'] !== null) ? (int) $c['framework_id'] : null,
                'competency_missing'     => $c === null,
            ];
        }

        $byRoleThenCompetency = fn (array $a, array $b): int => [strtolower((string) ($a['jobrole'] ?? '')), strtolower((string) ($a['competency_name'] ?? '')), $a['competency_id']]
            <=> [strtolower((string) ($b['jobrole'] ?? '')), strtolower((string) ($b['competency_name'] ?? '')), $b['competency_id']];
        usort($notApplied, $byRoleThenCompetency);
        usort($noFramework, $byRoleThenCompetency);
        usort($contradicts, $byRoleThenCompetency);

        return ['not_applied' => $notApplied, 'no_framework' => $noFramework, 'contradicts' => $contradicts, 'orphan_targets' => $orphans];
    }

    /**
     * THE PREVIEW: what adopting this framework would do for one role.
     *
     * @param  iterable<mixed>  $members     the framework's members (this organisation's live competencies filed under it): id, name, code, approve_status
     * @param  array<int,int>  $defaults     competency id => default level (members only)
     * @param  array<int,int|null>  $held    competency id => the level the role ALREADY requires
     * @param  array<int,string>  $unusable  competency id => why it cannot be added now (the approval gate)
     * @return array{proposals: list<array<string,mixed>>, already_required: list<array<string,mixed>>, archived_skipped: int, counts: array<string,int>}
     */
    public static function preview(iterable $members, array $defaults, array $held, array $unusable): array
    {
        $proposals = [];
        $already = [];
        $archived = 0;

        foreach ($members as $m) {
            $m = self::row($m);
            $id = (int) $m['id'];

            if (CompetencyArchive::isArchived($m['approve_status'] ?? null)) {
                $archived++;
                continue;
            }
            $default = isset($defaults[$id]) ? self::level($defaults[$id]) : null;

            if (array_key_exists($id, $held)) {
                $already[] = [
                    'competency_id'     => $id,
                    'name'              => $m['name'],
                    'required_level'    => $held[$id] !== null ? (int) $held[$id] : null,
                    'framework_default' => $default,
                    'differs'           => $default !== null && $held[$id] !== null && (int) $held[$id] !== $default,
                ];
                continue;
            }

            if (isset($unusable[$id])) {
                $status = 'blocked';
                $reason = 'Not approved: ' . $unusable[$id] . '.';
            } elseif ($default === null) {
                $status = 'no_default';
                $reason = 'The framework gives no default level. Choose one in Role requirements.';
            } else {
                $status = 'ready';
                $reason = null;
            }

            $proposals[] = [
                'competency_id'  => $id,
                'name'           => $m['name'],
                'code'           => $m['code'] ?? null,
                'proposed_level' => $default,
                'status'         => $status,
                'reason'         => $reason,
            ];
        }

        $byName = fn (array $a, array $b): int => [strtolower((string) $a['name']), $a['competency_id']] <=> [strtolower((string) $b['name']), $b['competency_id']];
        usort($proposals, $byName);
        usort($already, $byName);

        $count = fn (string $status): int => count(array_filter($proposals, fn ($p) => $p['status'] === $status));

        return [
            'proposals'        => $proposals,
            'already_required' => $already,
            'archived_skipped' => $archived,
            'counts'           => [
                'ready'            => $count('ready'),
                'no_default'       => $count('no_default'),
                'blocked'          => $count('blocked'),
                'already_required' => count($already),
            ],
        ];
    }

    /**
     * THE PLAIN SENTENCE for a preview that has nothing to apply, or null when something can be added.
     *
     * @param  array{counts: array<string,int>}  $preview
     */
    public static function nothingToAdd(string $status, int $members, array $preview): ?string
    {
        if (!self::isOpen($status)) {
            return 'This framework is archived, so no role can adopt it. Set it back to draft or active first.';
        }
        if ($members === 0) {
            return 'No competency is filed under this framework yet. File competencies under it in the Competency Library, then come back.';
        }
        $c = $preview['counts'];
        if ($c['ready'] > 0) {
            return null;
        }
        if ($c['blocked'] > 0 && $c['no_default'] === 0) {
            return 'Every competency this role is missing is waiting for approval, so none can be added yet.';
        }
        if ($c['no_default'] > 0 || $c['blocked'] > 0) {
            return 'The framework gives no default level for the competencies this role is missing, so nothing can be added from here. Choose the levels in Role requirements.';
        }

        return 'This role already requires every competency in the framework.';
    }

    /**
     * WHICH OF THE CONFIRMED COMPETENCIES MAY BE WRITTEN. Writes nothing; answers what to add, what the role already holds (left alone), or one refusal.
     *
     * Rules: an id that is not a member of the framework is refused (422); a member that the role already requires is left alone and reported; a member with no default level is refused
     * (422) - this class never writes a level the framework did not give; everything else goes to the writer, which still applies the approval gate.
     *
     * @param  list<int|string>  $confirmed
     * @param  array{proposals: list<array<string,mixed>>, already_required: list<array<string,mixed>>}  $preview
     * @param  array<int,string>  $names  competency id => name, for the sentences (any competency of the organisation)
     * @return array{add: list<array{competency_id:int, name:string, level:int}>, already: list<int>, refusal: ?string}
     */
    public static function select(array $confirmed, array $preview, array $names = []): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $confirmed), fn ($i) => $i > 0)));
        $out = ['add' => [], 'already' => [], 'refusal' => null];

        if ($ids === []) {
            $out['refusal'] = 'Choose at least one competency to add.';

            return $out;
        }

        $proposal = [];
        foreach ($preview['proposals'] as $p) {
            $proposal[(int) $p['competency_id']] = $p;
        }
        $already = [];
        foreach ($preview['already_required'] as $a) {
            $already[(int) $a['competency_id']] = true;
        }
        $label = fn (int $id): string => $names[$id] ?? ('competency ' . $id);

        $outside = array_values(array_filter($ids, fn ($id) => !isset($proposal[$id]) && !isset($already[$id])));
        if ($outside !== []) {
            $out['refusal'] = 'Not part of this framework (or archived): ' . implode(', ', array_map($label, $outside)) . '. Nothing was added.';

            return $out;
        }

        // "no default" is about the LEVEL, so a row that is also blocked by the approval gate but carries no level is refused here too (the writer would otherwise be handed a level of nothing)
        $noDefault = array_values(array_filter($ids, fn ($id) => isset($proposal[$id]) && $proposal[$id]['proposed_level'] === null));
        if ($noDefault !== []) {
            $out['refusal'] = 'The framework gives no default level for: ' . implode(', ', array_map($label, $noDefault)) . '. Choose their levels in Role requirements. Nothing was added.';

            return $out;
        }

        foreach ($ids as $id) {
            if (isset($already[$id])) {
                $out['already'][] = $id;
                continue;
            }
            $out['add'][] = ['competency_id' => $id, 'name' => (string) $proposal[$id]['name'], 'level' => (int) $proposal[$id]['proposed_level']];
        }

        return $out;
    }
}
