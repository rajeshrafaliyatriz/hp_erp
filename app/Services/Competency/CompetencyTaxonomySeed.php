<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * STARTING THE COMPETENCY TAXONOMY FROM TODAY'S COMPETENCY TYPES (FO2; decisions DEC5 = A and DEC16 = A, 5 Dec 2026). The rules; the command `capability:taxonomy-seed` is only its mouth.
 *
 * WHAT IS THERE TODAY (measured on live, SELECT, 5 Dec): `competency.competency_type` is free text - technical 23 (22 + 1), Functional / functional 16, clinical 6, professional 15, leadership 2, behavioural /
 * Behavior 3 - and "migrated" on all 199 competencies of organisation 1 (a marker of how they got here, not a category) and two blanks in organisation 6. The owner decided: a two-level tree seeded from those
 * types; the "migrated" ones wait in a visible "needs a category" queue; spellings are merged only after a dry run he can read.
 *
 * THE PROPOSAL, per organisation (nothing is guessed that the data does not say):
 *   - every distinct type becomes a GROUP. Types are the same group when they differ only by capitals or spacing ("Technical", " technical ") - and, unless the run says --case-only, when they are the one
 *     known spelling variant of the same word (SPELLINGS: Behavior / Behaviour / Behavioral are Behavioural). Every merge is named in the output, with the reason, so the owner can read it first.
 *   - each group starts with ONE category called "General": today's data holds one level, so the second level is honestly not known yet; people add the real categories and move competencies later.
 *   - "migrated" and a blank type are NOT a category: those competencies get no group and stay in the queue. Nothing is filed by guessing.
 *   - archived competencies are filed like any other (restoring one must not bring back an unfiled competency); deleted ones count for nothing.
 *   - the competency rows themselves are never touched: the old text, the approval state and the version stay as they were.
 * Display name of a group: the way it was typed when there is a capitalised spelling (most frequent first); a word typed all in lower case is written with a capital ("technical" -> "Technical"); a merged
 * spelling takes the canonical word ("Behavioural").
 *
 * APPLY (the lead runs it, after the owner has read the dry run): one transaction per organisation; groups and categories that already exist (found by name, capitals ignored) are reused, never duplicated; a
 * competency that already has a link is never moved; it never overwrites a filled value; running it again changes nothing; one audit row per organisation; the before-image of the tree is saved first by the
 * command, and the summary lists every row created so ROLLBACK can remove exactly those - and only those that are still as the seed left them (a competency a person filed under a seeded category afterwards keeps that
 * category and its group).
 */
final class CompetencyTaxonomySeed
{
    public const FORMAT = 'capability-taxonomy-seed/1';

    public const DEFAULT_CATEGORY = 'General';

    /** Folded values that say how a competency arrived, not what it is. They never become a group. */
    public const MARKERS = ['migrated'];

    /** Folded spelling variant => the folded word it is merged into (skipped by --case-only). */
    public const SPELLINGS = ['behavior' => 'behavioural', 'behaviour' => 'behavioural', 'behavioral' => 'behavioural'];

    /**
     * The five standard groups an organisation whose competencies were IMPORTED FROM SKILLS (type marker "migrated") is offered (owner decision of 7 Dec 2026: "organise organisation 1's 199
     * real competencies into the five standard groups, reviewing the classification properly and avoiding incorrect automatic categorisation").
     */
    public const STANDARD_GROUPS = ['Core', 'Functional', 'Technical', 'Leadership', 'Behavioural'];

    /**
     * The imported skill's OWN category (folded) => the standard group. ONLY the direct matches are listed: a category that names a standard group, plus "Digital & Data Skills" (programming,
     * cyber security, data analytics are technical skills). "Compliance & Regulatory Skills" and "Cognitive & Thinking Skills" are deliberately NOT here: no standard group is an obvious
     * match, so those competencies stay in the "needs a category" queue for a person to place (nothing is guessed).
     */
    public const SKILL_CATEGORY_GROUPS = [
        'functional skills'              => 'Functional',
        'technical skills'               => 'Technical',
        'digital & data skills'          => 'Technical',
        'leadership & management skills' => 'Leadership',
        // 7 Dec 2026, owner decision 3 of the legacy skill migration (L1): "Critical Core Skills" is the competency framework's OWN name for the Core group (40 catalogue skills, 24 of them O*NET). A REVIEWED rule: see REVIEWED_RULES.
        'critical core skills'           => 'Core',
    ];

    /**
     * The entries of SKILL_CATEGORY_GROUPS that are REVIEWED rules (folded category => its name as people read it). They are printed as their own block in the dry run, with the number of competencies they place, and
     * they are NEVER applied to the organisations in REAL_LIBRARY_TENANTS.
     */
    public const REVIEWED_RULES = ['critical core skills' => 'Critical Core Skills'];

    /**
     * Organisations whose imported competencies are REAL (DEC25: organisation 1's 199 `SKILL-n` competencies). A reviewed rule is withheld there: re-filing one of them needs a before-image and the owner's word, and the
     * dry run says how many would have matched. This is the one place to change if the owner ever says yes.
     */
    public const REAL_LIBRARY_TENANTS = [1];

    // ------------------------------------------------------------------ the merge rule (pure)

    /** The comparison form of a type: spaces collapsed, outer spaces off, lower case. */
    public static function fold(?string $type): string
    {
        return CompetencyTaxonomy::foldName($type);
    }

    /**
     * What one stored type is: a blank, a marker, or a type - and for a type the key it merges under.
     *
     * @return array{kind: string, fold: string, key: string, spelling: bool}
     */
    public static function classify(?string $type, bool $caseOnly = false): array
    {
        $fold = self::fold($type);
        if ($fold === '') {
            return ['kind' => 'blank', 'fold' => '', 'key' => '', 'spelling' => false];
        }
        if (in_array($fold, self::MARKERS, true)) {
            return ['kind' => 'marker', 'fold' => $fold, 'key' => $fold, 'spelling' => false];
        }
        $key = (! $caseOnly && isset(self::SPELLINGS[$fold])) ? self::SPELLINGS[$fold] : $fold;

        return ['kind' => 'type', 'fold' => $fold, 'key' => $key, 'spelling' => $key !== $fold];
    }

    /**
     * The proposal from rows of competencies - pure, no database.
     *
     * @param  iterable<object|array>  $rows  `id` and `competency_type` of each competency that is not deleted
     * @return array{competencies: int, groups: list<array<string, mixed>>, queue: array{total: int, blank: int, markers: array<string,int>}}
     */
    public static function propose(iterable $rows, bool $caseOnly = false): array
    {
        $groups = [];
        $blank = 0;
        $markers = [];
        $total = 0;

        foreach ($rows as $row) {
            $row = (array) $row;
            $total++;
            $type = isset($row['competency_type']) ? (string) $row['competency_type'] : null;
            $class = self::classify($type, $caseOnly);

            if ($class['kind'] === 'blank') {
                $blank++;
                continue;
            }
            if ($class['kind'] === 'marker') {
                $markers[$class['fold']] = ($markers[$class['fold']] ?? 0) + 1;
                continue;
            }

            $key = $class['key'];
            $text = CompetencyTaxonomy::cleanName($type);
            $groups[$key] ??= ['key' => $key, 'ids' => [], 'texts' => [], 'spelling' => false];
            $groups[$key]['ids'][] = (int) $row['id'];
            $groups[$key]['texts'][$text] = ($groups[$key]['texts'][$text] ?? 0) + 1;
            $groups[$key]['spelling'] = $groups[$key]['spelling'] || $class['spelling'];
        }

        $out = [];
        foreach ($groups as $group) {
            $texts = $group['texts'];
            uksort($texts, fn ($a, $b) => ($texts[$b] <=> $texts[$a]) ?: strcmp((string) $a, (string) $b));
            $spellings = [];
            foreach ($texts as $text => $count) {
                $spellings[] = ['text' => (string) $text, 'count' => (int) $count];
            }

            $out[] = [
                'name'           => self::displayName($group['key'], $group['spelling'], array_column($spellings, 'text')),
                'competencies'   => count($group['ids']),
                'merge'          => $group['spelling'] ? 'spelling' : (count($spellings) > 1 ? 'capitals' : null),
                'spellings'      => $spellings,
                'competency_ids' => $group['ids'],
            ];
        }
        usort($out, fn ($a, $b) => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])) ?: strcmp($a['name'], $b['name']));
        ksort($markers);

        return [
            'competencies' => $total,
            'groups'       => $out,
            'queue'        => ['total' => $blank + array_sum($markers), 'blank' => $blank, 'markers' => $markers],
        ];
    }

    /** @param list<string> $spellingsMostFrequentFirst */
    private static function displayName(string $key, bool $merged, array $spellingsMostFrequentFirst): string
    {
        if ($merged) {
            return self::titleCase($key);
        }
        foreach ($spellingsMostFrequentFirst as $text) {
            if ($text !== mb_strtolower($text)) {
                return $text; // somebody deliberately capitalised it: keep it as typed
            }
        }

        return self::titleCase($spellingsMostFrequentFirst[0] ?? $key);
    }

    private static function titleCase(string $text): string
    {
        return mb_convert_case($text, MB_CASE_TITLE, 'UTF-8');
    }

    // ------------------------------------------------------------------ the plan (reads)

    /** The organisations that have at least one competency that is not deleted, for the dry run of every organisation. @return list<int> */
    public static function tenantsWithCompetencies(): array
    {
        return DB::table('competency')->whereNull('deleted_at')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($t) => (int) $t)->filter(fn ($t) => $t > 0)->values()->all();
    }

    /**
     * The proposal measured against what the organisation already has in the tree: what exists, what would be created, how many competencies would be filed and how many already are.
     * Sends SELECT statements only, and works while the taxonomy tables are not there yet (then nothing exists).
     *
     * @return array<string, mixed>
     */
    public static function plan(int $sid, bool $caseOnly = false): array
    {
        $rows = DB::table('competency')->where('sub_institute_id', $sid)->whereNull('deleted_at')->orderBy('id')->get(['id', 'competency_type']);

        // 7 Dec 2026: a competency imported FROM A SKILL (the marker "migrated") is placed by the skill's own category, where that category names a standard group directly.
        $placement = self::legacySkillPlacement($rows, $sid);
        $fromSkills = $placement['groups'];
        if ($fromSkills !== []) {
            $rows = $rows->map(function ($row) use ($fromSkills) {
                if (isset($fromSkills[(int) $row->id])) {
                    $row->competency_type = $fromSkills[(int) $row->id];
                }

                return $row;
            });
        }

        $proposal = self::propose($rows, $caseOnly);

        // An organisation placed this way is offered ALL FIVE standard groups, so a person can file the few that were left in the queue.
        if ($fromSkills !== []) {
            $have = [];
            foreach ($proposal['groups'] as $group) {
                $have[CompetencyTaxonomy::foldName($group['name'])] = true;
            }
            foreach (self::STANDARD_GROUPS as $name) {
                if (! isset($have[CompetencyTaxonomy::foldName($name)])) {
                    $proposal['groups'][] = ['name' => $name, 'competencies' => 0, 'merge' => null, 'spellings' => [], 'competency_ids' => [], 'standard' => true];
                }
            }
            usort($proposal['groups'], fn ($a, $b) => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])));
        }

        $present = CompetencyTaxonomy::available();

        $groupsByFold = [];
        $categoriesByGroup = [];
        $linked = [];
        if ($present) {
            foreach (DB::table(CompetencyTaxonomy::TREE)->where('sub_institute_id', $sid)->get(['id', 'parent_id', 'name']) as $node) {
                if ((int) $node->parent_id === 0) {
                    $groupsByFold[CompetencyTaxonomy::foldName($node->name)] = (int) $node->id;
                } else {
                    $categoriesByGroup[(int) $node->parent_id][CompetencyTaxonomy::foldName($node->name)] = (int) $node->id;
                }
            }
            $linked = array_flip(DB::table(CompetencyTaxonomy::LINK)->where('sub_institute_id', $sid)->pluck('competency_id')->map(fn ($v) => (int) $v)->all());
        }

        $totals = ['groups_to_create' => 0, 'categories_to_create' => 0, 'to_file' => 0, 'already_filed' => 0];
        $groups = [];
        foreach ($proposal['groups'] as $group) {
            $groupId = $groupsByFold[CompetencyTaxonomy::foldName($group['name'])] ?? null;
            $categoryId = $groupId !== null ? ($categoriesByGroup[$groupId][CompetencyTaxonomy::foldName(self::DEFAULT_CATEGORY)] ?? null) : null;
            $already = count(array_filter($group['competency_ids'], fn ($id) => isset($linked[$id])));
            $toFile = count($group['competency_ids']) - $already;

            // A group is only started when there is something to put in it: a type whose competencies are all filed already (by hand, or by an earlier run) needs nothing.
            // The five STANDARD groups of an organisation placed from its skills are the exception: they are offered even while empty.
            if ($toFile > 0 || ! empty($group['standard'])) {
                $totals['groups_to_create'] += $groupId === null ? 1 : 0;
                $totals['categories_to_create'] += $categoryId === null ? 1 : 0;
            }
            $totals['to_file'] += $toFile;
            $totals['already_filed'] += $already;

            $groups[] = $group + ['group_exists' => $groupId !== null, 'category_exists' => $categoryId !== null, 'to_file' => $toFile, 'already_filed' => $already];
        }

        return [
            'tenant'         => $sid,
            'tables_present' => $present,
            'case_only'      => $caseOnly,
            'competencies'   => $proposal['competencies'],
            'groups'         => $groups,
            'queue'          => $proposal['queue'],
            'totals'         => $totals,
            'reviewed_rule'  => self::reviewedRuleBlock($placement, $sid),
        ];
    }

    /**
     * The reviewed rule's own block of the dry run (null when it places nothing and withholds nothing here).
     *
     * @param  array{groups: array<int, string>, reviewed: list<int>, withheld: list<int>}  $placement
     * @return array{category: string, group: string, competencies: int, competency_ids: list<int>, withheld: int, protected: bool}|null
     */
    private static function reviewedRuleBlock(array $placement, int $sid): ?array
    {
        if ($placement['reviewed'] === [] && $placement['withheld'] === []) {
            return null;
        }
        $key = array_key_first(self::REVIEWED_RULES);

        return [
            'category'       => self::REVIEWED_RULES[$key],
            'group'          => self::SKILL_CATEGORY_GROUPS[$key],
            'competencies'   => count($placement['reviewed']),
            'competency_ids' => $placement['reviewed'],
            'withheld'       => count($placement['withheld']),
            'protected'      => in_array($sid, self::REAL_LIBRARY_TENANTS, true),
        ];
    }

    /**
     * For the competencies that were IMPORTED FROM SKILLS (type marker "migrated"): the standard group the imported skill's own category names directly, competency id => group name.
     * A competency is placed ONLY when it has at least one skill item, every skill item has a category listed in SKILL_CATEGORY_GROUPS, and they all point at the SAME group; anything
     * else (no skill item, an unlisted category such as "Compliance & Regulatory Skills", two different groups) is left out and stays in the queue. Sends SELECT statements only, and
     * answers [] while the skill tables are not there. The reviewed rules (REVIEWED_RULES) apply here too, except to $sid in REAL_LIBRARY_TENANTS.
     *
     * @param  iterable<object|array>  $rows  `id` and `competency_type` of each competency that is not deleted
     * @return array<int, string>
     */
    public static function legacySkillGroups(iterable $rows, ?int $sid = null): array
    {
        return self::legacySkillPlacement($rows, $sid)['groups'];
    }

    /**
     * legacySkillGroups() and what the REVIEWED rules did: the competencies they placed ("reviewed") and the ones they would have placed in an organisation of REAL_LIBRARY_TENANTS, where they are
     * withheld ("withheld": those stay in the queue exactly as they did before the rule existed).
     *
     * @param  iterable<object|array>  $rows  `id` and `competency_type` of each competency that is not deleted
     * @return array{groups: array<int, string>, reviewed: list<int>, withheld: list<int>}
     */
    public static function legacySkillPlacement(iterable $rows, ?int $sid = null): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            if (self::classify($row['competency_type'] ?? null)['kind'] === 'marker') {
                $ids[] = (int) $row['id'];
            }
        }
        if ($ids === []
            || ! CompetencyTaxonomy::hasColumns('competency_kasba_item', ['competency_id', 'kasba_type', 'item_id'])
            || ! CompetencyTaxonomy::hasColumns('s_users_skills', ['id', 'category'])) {
            return ['groups' => [], 'reviewed' => [], 'withheld' => []];
        }

        $protected = $sid !== null && in_array($sid, self::REAL_LIBRARY_TENANTS, true);
        $items = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('competency_kasba_item as i')
                ->leftJoin('s_users_skills as s', 's.id', '=', 'i.item_id')
                ->whereIn('i.competency_id', $chunk)
                ->whereRaw('LOWER(i.kasba_type) = ?', ['skill'])
                ->get(['i.competency_id', 's.category']) as $item) {
                $items[] = [(int) $item->competency_id, CompetencyTaxonomy::foldName($item->category)];
            }
        }

        $placed = self::placeBySkillCategory($items, false);
        $now = $protected ? self::placeBySkillCategory($items, true) : $placed;

        return [
            'groups'   => $now['groups'],
            'reviewed' => array_values(array_filter(array_keys($now['groups']), fn ($id) => isset($now['reviewed'][$id]))),
            // placed when the reviewed rules apply, not placed when they are withheld: exactly what the withholding kept back
            'withheld' => array_values(array_filter(array_keys($placed['groups']), fn ($id) => ! isset($now['groups'][$id]))),
        ];
    }

    /**
     * The placement itself, from each skill item's folded category.
     *
     * @param  list<array{0: int, 1: string}>  $items  competency id and folded skill category
     * @return array{groups: array<int, string>, reviewed: array<int, true>}
     */
    private static function placeBySkillCategory(array $items, bool $withholdReviewed): array
    {
        $groupOf = [];
        $reviewed = [];
        foreach ($items as [$id, $category]) {
            $group = self::SKILL_CATEGORY_GROUPS[$category] ?? null;
            if ($group !== null && $withholdReviewed && isset(self::REVIEWED_RULES[$category])) {
                $group = null; // a reviewed rule is withheld here
            }
            if ($group !== null && isset(self::REVIEWED_RULES[$category])) {
                $reviewed[$id] = true;
            }
            if ($group === null) {
                $groupOf[$id] = false; // one skill with no direct match keeps the whole competency in the queue
            } elseif (! array_key_exists($id, $groupOf)) {
                $groupOf[$id] = $group;
            } elseif ($groupOf[$id] !== false && $groupOf[$id] !== $group) {
                $groupOf[$id] = false; // two different groups: not obvious, queue
            }
        }

        return ['groups' => array_filter($groupOf, fn ($g) => $g !== false), 'reviewed' => $reviewed];
    }

    // ------------------------------------------------------------------ apply (writes; the caller has the before-image and names the connection)

    /**
     * Create what the plan says, in ONE transaction for the organisation. Groups and categories are found again by name inside the transaction (never trusted from the plan); a competency that
     * has any link is skipped. One audit row. Returns every row created, so the summary can undo exactly this.
     *
     * @param  array<string, mixed>  $plan  one organisation's plan()
     * @return array{tenant: int, created_nodes: list<array<string, mixed>>, created_links: list<array<string, mixed>>, groups: int, categories: int, filed: int, queue: int}
     */
    public static function apply(array $plan): array
    {
        $sid = (int) $plan['tenant'];

        return DB::transaction(function () use ($plan, $sid) {
            $nodes = [];
            $links = [];
            $groupsMade = 0;
            $categoriesMade = 0;
            $existing = array_flip(DB::table(CompetencyTaxonomy::LINK)->where('sub_institute_id', $sid)->pluck('competency_id')->map(fn ($v) => (int) $v)->all());

            foreach ($plan['groups'] as $group) {
                $todo = array_values(array_filter($group['competency_ids'], fn ($id) => ! isset($existing[$id])));
                if ($todo === [] && empty($group['standard'])) {
                    continue;
                }

                $groupId = self::findNode($sid, 0, $group['name']);
                if ($groupId === null) {
                    $made = CompetencyTaxonomy::createNode($sid, null, $group['name'], 0);
                    $groupId = $made['id'];
                    $nodes[] = ['id' => $groupId, 'parent_id' => 0, 'name' => $made['name']];
                    $groupsMade++;
                }
                $categoryId = self::findNode($sid, $groupId, self::DEFAULT_CATEGORY);
                if ($categoryId === null) {
                    $made = CompetencyTaxonomy::createNode($sid, null, self::DEFAULT_CATEGORY, $groupId);
                    $categoryId = $made['id'];
                    $nodes[] = ['id' => $categoryId, 'parent_id' => $groupId, 'name' => $made['name']];
                    $categoriesMade++;
                }

                foreach ($todo as $competencyId) {
                    $linkId = (int) DB::table(CompetencyTaxonomy::LINK)->insertGetId([
                        'sub_institute_id' => $sid, 'competency_id' => $competencyId, 'taxonomy_id' => $categoryId,
                        'created_by' => null, 'updated_by' => null, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $links[] = ['id' => $linkId, 'competency_id' => $competencyId, 'taxonomy_id' => $categoryId];
                    $existing[$competencyId] = true;
                }
            }

            $queue = (int) $plan['queue']['total'];
            if ($nodes !== [] || $links !== []) {
                self::audit(
                    $sid,
                    'created_competency_taxonomy',
                    'Started the competency taxonomy from the old categories: ' . self::tally($groupsMade, 'group') . ' and ' . self::tally($categoriesMade, 'category', 'categories') . ' added, '
                        . self::tally(count($links), 'competency', 'competencies') . ' filed; ' . $queue . ' still ' . ($queue === 1 ? 'needs' : 'need') . ' a category.'
                );
            }

            return ['tenant' => $sid, 'created_nodes' => $nodes, 'created_links' => $links, 'groups' => $groupsMade, 'categories' => $categoriesMade, 'filed' => count($links), 'queue' => $queue];
        });
    }

    // ------------------------------------------------------------------ rollback

    /**
     * Remove exactly what an apply created - and only what is still as the seed left it. A link a person has since moved, a category a person has filed another competency under or renamed, a group
     * that has gained a category: all stay, and are listed. $execute false only reports what would go.
     *
     * @param  array<string, mixed>  $created  one organisation's entry of the summary: created_nodes, created_links
     * @return array{removed_links: int, kept_links: list<array<string, mixed>>, removed_nodes: int, kept_nodes: list<array<string, mixed>>}
     */
    public static function rollback(int $sid, array $created, bool $execute): array
    {
        $work = function () use ($sid, $created, $execute): array {
            $removableLinkIds = [];
            $keptLinks = [];
            foreach ($created['created_links'] ?? [] as $link) {
                $row = DB::table(CompetencyTaxonomy::LINK)
                    ->where('id', (int) $link['id'])->where('sub_institute_id', $sid)
                    ->where('competency_id', (int) $link['competency_id'])->where('taxonomy_id', (int) $link['taxonomy_id'])
                    ->first(['id']);
                if ($row) {
                    $removableLinkIds[] = (int) $row->id;
                } else {
                    $keptLinks[] = $link;
                }
            }
            if ($execute && $removableLinkIds !== []) {
                foreach (array_chunk($removableLinkIds, 400) as $chunk) {
                    DB::table(CompetencyTaxonomy::LINK)->where('sub_institute_id', $sid)->whereIn('id', $chunk)->delete();
                }
            }

            // categories before groups: a group is empty only after its seeded categories have gone
            $nodes = $created['created_nodes'] ?? [];
            usort($nodes, fn ($a, $b) => ((int) $b['parent_id'] !== 0) <=> ((int) $a['parent_id'] !== 0));
            $removedNodes = 0;
            $keptNodes = [];
            $gone = [];
            foreach ($nodes as $node) {
                $row = DB::table(CompetencyTaxonomy::TREE)->where('id', (int) $node['id'])->where('sub_institute_id', $sid)->first();
                if (! $row || (int) $row->parent_id !== (int) $node['parent_id'] || CompetencyTaxonomy::foldName($row->name) !== CompetencyTaxonomy::foldName($node['name'])) {
                    $keptNodes[] = $node + ['why' => 'it was renamed, moved or removed since'];
                    continue;
                }
                $stillFiled = DB::table(CompetencyTaxonomy::LINK)->where('sub_institute_id', $sid)->where('taxonomy_id', (int) $row->id)
                    ->when($removableLinkIds !== [], fn ($q) => $q->whereNotIn('id', $removableLinkIds))->exists();
                $children = DB::table(CompetencyTaxonomy::TREE)->where('sub_institute_id', $sid)->where('parent_id', (int) $row->id)
                    ->when($gone !== [], fn ($q) => $q->whereNotIn('id', $gone))->exists();
                if ($stillFiled || $children) {
                    $keptNodes[] = $node + ['why' => $stillFiled ? 'a competency has been filed under it since' : 'it has gained a category since'];
                    continue;
                }
                if ($execute) {
                    DB::table(CompetencyTaxonomy::TREE)->where('id', (int) $row->id)->where('sub_institute_id', $sid)->delete();
                }
                $gone[] = (int) $row->id;
                $removedNodes++;
            }

            if ($execute && ($removableLinkIds !== [] || $removedNodes > 0)) {
                self::audit(
                    $sid,
                    'deleted_competency_taxonomy',
                    'Took back the start of the competency taxonomy: ' . self::tally($removedNodes, 'group or category', 'groups and categories') . ' removed, '
                        . self::tally(count($removableLinkIds), 'filing') . ' undone; ' . (count($keptNodes) + count($keptLinks)) . ' kept because a person has worked on them since.'
                );
            }

            return ['removed_links' => count($removableLinkIds), 'kept_links' => $keptLinks, 'removed_nodes' => $removedNodes, 'kept_nodes' => $keptNodes];
        };

        return $execute ? DB::transaction($work) : $work();
    }

    // ------------------------------------------------------------------ small helpers

    /** The id of the node called $name (capitals ignored) directly under $parentId, or null. */
    private static function findNode(int $sid, int $parentId, string $name): ?int
    {
        $wanted = CompetencyTaxonomy::foldName($name);
        foreach (DB::table(CompetencyTaxonomy::TREE)->where('sub_institute_id', $sid)->where('parent_id', $parentId)->get(['id', 'name']) as $node) {
            if (CompetencyTaxonomy::foldName($node->name) === $wanted) {
                return (int) $node->id;
            }
        }

        return null;
    }

    /** The audit row of a seed run. No person did it: the actor is empty, which the audit centre shows as System. */
    private static function audit(int $sid, string $action, string $description): void
    {
        DB::table('s_competency_activity_log')->insert([
            'sub_institute_id' => $sid,
            'user_id'          => null,
            'actor_name'       => null,
            'action'           => $action,
            'description'      => $description,
            'subject_type'     => 'competency_taxonomy',
            'subject_id'       => null,
            'subject_name'     => 'Competency taxonomy',
            'changes'          => null,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    private static function tally(int $n, string $one, ?string $many = null): string
    {
        return $n . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
    }
}
