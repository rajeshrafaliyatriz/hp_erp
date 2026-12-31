<?php

namespace App\Services\Competency;

/**
 * WHICH COURSE-TO-COMPETENCY LINKS ARE BROKEN, AND WHAT EACH ONE DESERVES - WITH NO DATABASE IN IT.
 *
 * `course_competency_map` is a plain join table: no status, no deleted_at, no foreign key. Its two sides can be deleted without the link noticing, and the readers that only look at the map
 * (the gap responder, the learning assigner, the course builder) then think a competency "has a course" when the course is gone. The command `competency:repair-course-links` reads the table
 * and the two tables it points at, hands plain arrays to THIS class, and writes only what this class decided - so every decision here can be tested with arrays and cannot drift from the command.
 *
 * WHAT "EXISTS" MEANS (the product's own rule; every join is on the id AND the organisation AND deleted_at):
 *   a COURSE      is a `sub_std_map` row of the link's organisation with deleted_at NULL (status 0 is a draft, still a course; `display_name` is its title)
 *   a COMPETENCY  is a `competency` row of the link's organisation with deleted_at NULL (`code`, `name`)
 *
 * THE SEVEN WORDS (a link has at most one word for its course side and one for its competency side; a clean link is `healthy`):
 *   course_missing / competency_missing        the row is gone from its table
 *   course_other_org / competency_other_org    the row exists but belongs to another organisation, or to none
 *   course_deleted / competency_deleted        the row exists in this organisation and is soft-deleted
 * When a row is both another organisation's and deleted, the organisation wins: whose it is matters more than whether it was deleted.
 *
 * ONE PROPOSAL PER BROKEN LINK, never more and never a guess:
 *   relink_course      the course side can be healed: exactly ONE live course of the SAME organisation has the same normalised title
 *   relink_competency  the competency side can be healed: exactly ONE live competency of the SAME organisation has the same code
 *   relink_both        both sides were broken and both can be healed
 *   retire             the link can never be healthy (a side whose row is gone has no title or code to match, or nothing matches, or the healed pair would already exist)
 *   needs_person       two or more candidates: a person who knows the courses chooses
 * A side that can be healed does not help when the other side cannot: a link is relinked only when EVERY broken side has exactly one target, otherwise it is retired (or, with
 * more than one candidate and nothing hopeless, handed to a person).
 *
 * THE UNIQUE KEY: `uq_ccm` is (course_id, competency_id) over the whole table. A relink whose new pair is already held (by a healthy link, an unrepaired one, or a relink proposed a
 * moment earlier in the same run) is retired instead, because it would duplicate a link that already says the same thing.
 */
final class CourseLinkAudit
{
    public const HEALTHY = 'healthy';

    public const COURSE_MISSING = 'course_missing';

    public const COURSE_DELETED = 'course_deleted';

    public const COURSE_OTHER_ORG = 'course_other_org';

    public const COMPETENCY_MISSING = 'competency_missing';

    public const COMPETENCY_DELETED = 'competency_deleted';

    public const COMPETENCY_OTHER_ORG = 'competency_other_org';

    public const RELINK_COURSE = 'relink_course';

    public const RELINK_COMPETENCY = 'relink_competency';

    public const RELINK_BOTH = 'relink_both';

    public const RETIRE = 'retire';

    public const NEEDS_PERSON = 'needs_person';

    /** The proposals that change the table. `needs_person` changes nothing until a person decides. */
    public const CHANGING = [self::RELINK_COURSE, self::RELINK_COMPETENCY, self::RELINK_BOTH, self::RETIRE];

    /** Every class a link can be in, in the order a report lists them. */
    public const CLASSES = [
        self::HEALTHY,
        self::COURSE_MISSING, self::COURSE_DELETED, self::COURSE_OTHER_ORG,
        self::COMPETENCY_MISSING, self::COMPETENCY_DELETED, self::COMPETENCY_OTHER_ORG,
    ];

    /** What each problem word says, as the middle of a sentence ("the course ... "). */
    private const IN_WORDS = [
        self::COURSE_MISSING => 'the course no longer exists',
        self::COURSE_DELETED => 'the course was deleted',
        self::COURSE_OTHER_ORG => 'the course belongs to another organisation',
        self::COMPETENCY_MISSING => 'the competency no longer exists',
        self::COMPETENCY_DELETED => 'the competency was deleted',
        self::COMPETENCY_OTHER_ORG => 'the competency belongs to another organisation',
    ];

    /**
     * The words a person would type, compared without caring how they were typed: lower case, no space at either end, every run of spaces (tabs, no-break spaces) one space.
     * An empty answer means "nothing to compare": two empty titles are not "the same title".
     */
    public static function normalise(?string $text): string
    {
        $text = (string) $text;
        $collapsed = preg_replace('/\s+/u', ' ', $text);

        return trim(mb_strtolower($collapsed ?? $text));
    }

    /**
     * The words for one link: ['healthy'], or the problem of its course side and then the problem of its competency side.
     *
     * @param  int  $organisation  the link's own organisation (`course_competency_map.sub_institute_id`)
     * @param  ?array{org:?int, deleted:bool}  $course  the `sub_std_map` row the link points at, or null when there is none
     * @param  ?array{org:?int, deleted:bool}  $competency  the `competency` row the link points at, or null when there is none
     * @return list<string>
     */
    public static function classify(int $organisation, ?array $course, ?array $competency): array
    {
        $problems = array_values(array_filter([
            self::sideProblem($organisation, $course, self::COURSE_MISSING, self::COURSE_OTHER_ORG, self::COURSE_DELETED),
            self::sideProblem($organisation, $competency, self::COMPETENCY_MISSING, self::COMPETENCY_OTHER_ORG, self::COMPETENCY_DELETED),
        ]));

        return $problems === [] ? [self::HEALTHY] : $problems;
    }

    /**
     * One decision for each link of ONE organisation, in id order.
     *
     * @param  list<array{id:int, sub_institute_id:int, course_id:int, competency_id:int, course:?array{org:?int, deleted:bool, title:?string}, competency:?array{org:?int, deleted:bool, code:?string}}>  $links
     * @param  array<string, list<int>>  $liveCoursesByTitle  normalised title => ids of the LIVE courses of this organisation
     * @param  array<string, list<int>>  $liveCompetenciesByCode  normalised code => ids of the LIVE competencies of this organisation
     * @param  array<string, true>  $takenPairs  "course:competency" of EVERY row of the table (the unique key is table-wide)
     * @return list<array<string, mixed>>
     */
    public static function plan(array $links, array $liveCoursesByTitle, array $liveCompetenciesByCode, array $takenPairs = []): array
    {
        usort($links, fn (array $a, array $b) => $a['id'] <=> $b['id']);

        $taken = $takenPairs;
        $decisions = [];

        foreach ($links as $link) {
            $organisation = (int) $link['sub_institute_id'];
            $classes = self::classify($organisation, $link['course'] ?? null, $link['competency'] ?? null);

            $decision = [
                'id' => (int) $link['id'],
                'institute' => $organisation,
                'course_id' => (int) $link['course_id'],
                'competency_id' => (int) $link['competency_id'],
                'classes' => $classes,
                'problem' => $classes === [self::HEALTHY] ? '' : self::problemInWords($classes),
                'proposal' => null,
                'to_course_id' => null,
                'to_competency_id' => null,
                'candidates' => ['course' => [], 'competency' => []],
                'why' => '',
            ];

            if ($classes === [self::HEALTHY]) {
                $decisions[] = $decision;

                continue;
            }

            $course = self::courseSide($link['course'] ?? null, $classes, $liveCoursesByTitle);
            $competency = self::competencySide($link['competency'] ?? null, $classes, $liveCompetenciesByCode);
            $decision['candidates'] = ['course' => $course['candidates'], 'competency' => $competency['candidates']];

            $hopeless = array_values(array_filter([$course, $competency], fn (array $side) => $side['state'] === 'none'));
            $unclear = array_values(array_filter([$course, $competency], fn (array $side) => $side['state'] === 'ambiguous'));

            if ($hopeless !== []) {
                $decision['proposal'] = self::RETIRE;
                $decision['why'] = implode(' ', array_column($hopeless, 'why')) . ' The link cannot be made healthy, so it is retired.';
            } elseif ($unclear !== []) {
                $decision['proposal'] = self::NEEDS_PERSON;
                $decision['why'] = implode(' ', array_column(array_values(array_filter([$course, $competency], fn (array $side) => $side['state'] !== 'ok')), 'why')) . ' A person who knows the courses chooses.';
            } else {
                $toCourse = $course['state'] === 'heal' ? $course['to'] : (int) $link['course_id'];
                $toCompetency = $competency['state'] === 'heal' ? $competency['to'] : (int) $link['competency_id'];
                $pair = $toCourse . ':' . $toCompetency;

                if (isset($taken[$pair])) {
                    $decision['proposal'] = self::RETIRE;
                    $decision['why'] = "A link between course {$toCourse} and competency {$toCompetency} already exists, so relinking this one would only duplicate it. The link is retired.";
                } else {
                    $taken[$pair] = true;
                    $decision['proposal'] = match (true) {
                        $course['state'] === 'heal' && $competency['state'] === 'heal' => self::RELINK_BOTH,
                        $course['state'] === 'heal' => self::RELINK_COURSE,
                        default => self::RELINK_COMPETENCY,
                    };
                    $decision['to_course_id'] = $course['state'] === 'heal' ? $toCourse : null;
                    $decision['to_competency_id'] = $competency['state'] === 'heal' ? $toCompetency : null;
                    $decision['why'] = implode(' ', array_column(array_values(array_filter([$course, $competency], fn (array $side) => $side['state'] === 'heal')), 'why'));
                }
            }

            $decisions[] = $decision;
        }

        return $decisions;
    }

    /**
     * What a plan comes to: how many links, how many are healthy, how many broken (a link counts under each of its problem words), and how many carry each proposal.
     *
     * @param  list<array<string, mixed>>  $decisions
     * @return array{links:int, healthy:int, broken:int, by_class:array<string,int>, by_proposal:array<string,int>}
     */
    public static function summarise(array $decisions): array
    {
        $byClass = array_fill_keys(self::CLASSES, 0);
        $byProposal = array_fill_keys([self::RELINK_COURSE, self::RELINK_COMPETENCY, self::RELINK_BOTH, self::RETIRE, self::NEEDS_PERSON], 0);
        $healthy = 0;

        foreach ($decisions as $decision) {
            foreach ($decision['classes'] as $class) {
                $byClass[$class]++;
            }
            if ($decision['classes'] === [self::HEALTHY]) {
                $healthy++;
            } elseif ($decision['proposal'] !== null) {
                $byProposal[$decision['proposal']]++;
            }
        }

        return ['links' => count($decisions), 'healthy' => $healthy, 'broken' => count($decisions) - $healthy, 'by_class' => $byClass, 'by_proposal' => $byProposal];
    }

    /** "The course no longer exists and the competency no longer exists." */
    private static function problemInWords(array $classes): string
    {
        return ucfirst(implode(' and ', array_map(fn (string $class) => self::IN_WORDS[$class], $classes))) . '.';
    }

    /** The problem of one side (course or competency), or null when that side is fine. Whose it is beats whether it was deleted. */
    private static function sideProblem(int $organisation, ?array $row, string $missing, string $otherOrg, string $deleted): ?string
    {
        if ($row === null) {
            return $missing;
        }
        $owner = $row['org'] ?? null;
        if ($owner === null || (int) $owner !== $organisation) {
            return $otherOrg;
        }

        return empty($row['deleted']) ? null : $deleted;
    }

    /**
     * What can be done about the course side: `ok` (nothing wrong), `heal` (exactly one live course has the title), `ambiguous` (several do) or `none` (the row is gone, has no title, or nothing matches).
     *
     * @return array{state:string, to:?int, candidates:list<int>, why:string}
     */
    private static function courseSide(?array $course, array $classes, array $liveCoursesByTitle): array
    {
        $problem = array_values(array_intersect($classes, [self::COURSE_MISSING, self::COURSE_DELETED, self::COURSE_OTHER_ORG]))[0] ?? null;
        if ($problem === null) {
            return ['state' => 'ok', 'to' => null, 'candidates' => [], 'why' => ''];
        }
        if ($problem === self::COURSE_MISSING || $course === null) {
            return ['state' => 'none', 'to' => null, 'candidates' => [], 'why' => 'The course row is gone, so there is no title to match.'];
        }

        $title = (string) ($course['title'] ?? '');
        $key = self::normalise($title);
        if ($key === '') {
            return ['state' => 'none', 'to' => null, 'candidates' => [], 'why' => 'The course has no title to match.'];
        }

        return self::oneOf($liveCoursesByTitle[$key] ?? [], 'course', "title \"{$title}\"");
    }

    /** The same question for the competency side, asked of the code. */
    private static function competencySide(?array $competency, array $classes, array $liveCompetenciesByCode): array
    {
        $problem = array_values(array_intersect($classes, [self::COMPETENCY_MISSING, self::COMPETENCY_DELETED, self::COMPETENCY_OTHER_ORG]))[0] ?? null;
        if ($problem === null) {
            return ['state' => 'ok', 'to' => null, 'candidates' => [], 'why' => ''];
        }
        if ($problem === self::COMPETENCY_MISSING || $competency === null) {
            return ['state' => 'none', 'to' => null, 'candidates' => [], 'why' => 'The competency row is gone, so there is no code to match.'];
        }

        $code = (string) ($competency['code'] ?? '');
        $key = self::normalise($code);
        if ($key === '') {
            return ['state' => 'none', 'to' => null, 'candidates' => [], 'why' => 'The competency has no code to match.'];
        }

        return self::oneOf($liveCompetenciesByCode[$key] ?? [], 'competency', "code \"{$code}\"");
    }

    /**
     * Zero, one or several live candidates, in words. Ids are made unique and sorted so the same data always gives the same sentence.
     *
     * @param  list<int|string>  $candidates
     * @return array{state:string, to:?int, candidates:list<int>, why:string}
     */
    private static function oneOf(array $candidates, string $what, string $matched): array
    {
        $ids = array_values(array_unique(array_map('intval', $candidates)));
        sort($ids);

        return match (count($ids)) {
            0 => ['state' => 'none', 'to' => null, 'candidates' => [], 'why' => "No live {$what} of this organisation has the {$matched}."],
            1 => ['state' => 'heal', 'to' => $ids[0], 'candidates' => $ids, 'why' => "Relink to {$what} {$ids[0]}, the only live {$what} of this organisation with the {$matched}."],
            default => ['state' => 'ambiguous', 'to' => null, 'candidates' => $ids, 'why' => "More than one live {$what} of this organisation has the {$matched}: " . implode(', ', $ids) . '.'],
        };
    }
}
