<?php

namespace App\Services\TaskManagement;

/**
 * DUTY MATCHER (S1, 30 Dec 2026): from the TITLE of a task, which duties of the assignee's job role is it most likely an instance of?
 *
 * WHAT IT IS FOR. A task can be linked to a duty of its assignee's job role (`task.jobrole_task_id` -> `s_user_jobrole_task`) and most are not. `rank` lists the candidate duties best first; `suggest` keeps the ones
 * worth showing. The CALLER decides which duties are the candidates (for a person: the alive duties of the roles in `tbluser.jobtitle_id` and the comma list `tbluser.allocated_standards`) and hands them in.
 *
 * WHAT IT IS NOT. It never writes and never reads (no database, no model, no network, no clock, no facade) and it never decides: it only PROPOSES; a person accepts or ignores. The same input always
 * gives the same answer in the same order.
 *
 * HOW IT SCORES. Both texts are cut into words, lower-cased, stripped of small words ("the", "of", ...) and folded to a stem (plural, -ing, -ed and a closing silent e, never below three letters), so "preparing
 * reports" and "prepare report" are the same. Title and duty are then two sets of stems, compared with a WEIGHTED DICE score from 0 to 1: 2 x (weight of the shared stems) / (weight of the title's stems + weight
 * of the duty's stems). A stem weighs ln(1 + N / df), N = how many candidate duties there are, df = how many of them use the stem, so a word that only one duty uses counts more than a word every duty uses.
 * A title that reads the same as a duty (after lower case and one space) scores 1 and is marked `exact`. A text with no stem never matches. The score is a ranking and a cut-off, not a probability.
 * ONE CHOICE BEYOND THAT RECIPE: a word of the title that NO candidate duty uses (a product, a ticket, a place) counts `UNUSED_WORD_SHARE` = a quarter of the heaviest weight, not all of it. A title says more
 * than the duty it is an instance of (7 stems against 5 on organisation 6), and without this the extra detail drags down the score of a right match. (Setting the share to 1.0 gives the plain recipe back.)
 *
 * HOW GOOD IT IS (organisation 6 of the development database: 645 tasks already linked to a duty, the link hidden from the matcher; numbers in Docs/week-2026-12-28/_evidence/S1/duty-match-hitrate-org6.txt):
 *  - It is a NEAR-DUPLICATE FINDER, not a mind reader. Only 153 of the 645 titles share even one word with the duty they are linked to (among the person's own role duties). The 17 titles that equal their duty
 *    text are found every time the duty is among the candidates (14 of 14; the other 3 are linked to a duty of a role the person does not hold). The other 628 links are loose (a note about some work, linked to
 *    a general line of the job description) and wording alone finds few of them: at 0.40 it shows 13 of them and 7 are right.
 *  - THRESHOLD 0.50 is the one to start with, wherever a wrong suggestion costs something (a link a manager approves): a suggestion for 20 of 645 tasks (3.1%); the first suggestion is the linked duty for 18 of
 *    them (90%), and the linked duty is among the first three for the same 18. 0.55: 17 tasks (2.6%), 17 right. For a hint a person may simply ignore, 0.40: 27 tasks (4.2%), 78% right, 82% within the first
 *    three. 0.35: 38 (5.9%), 79%. 0.30: 80 (12%) but only 60% right. 0.20: 301 (47%), 25% right, too weak to show a person.
 *  - A person's own history says more than wording does on this organisation: the duty a person has linked most often (leaving the task itself out) is the right one for 54% of the tasks and is in their
 *    top three for 80%. Use history as a second source next to this class, not inside it.
 *
 * WHAT WAS TRIED (organisation 6; score = how many of the 60 tasks the matcher is MOST sure about have the linked duty as first suggestion; this version 41; 300 resamplings of the tasks): the plain recipe (an
 * unused title word at full weight) 35 (this version is better in 98% of the resamplings); plus stems for -ion / -ment / -er 39; plus verb synonym groups (build / develop / code, fix / repair, review / check / audit ...) 35: they
 * raise the tasks that share a concept with the right duty from 153 to 245 and the right first suggestion not at all; plus more stop words 38; flat idf 40; square-root idf 41; a bonus when every word of the duty
 * is in the title 41 (it never fires except on equal texts); the share of the duty covered instead of Dice 39; no stemming 39 (113 tasks share a word instead of 153); plural-only stemming 41 (142). Nothing
 * beat this version, so the simple one stays.
 */
final class DutyMatcher
{
    /**
     * Small words that carry no meaning of their own, space separated (turned into a lookup once). Kept short on purpose: adding more made the matcher worse.
     */
    private const STOP_WORDS = 'a an the of to for and or in on at by with from as is are be been being was were am this that these those it its per via '
        . 'into onto over than then so if not no but will can may we our you your they their us';

    /** How much a word of the title that NONE of the candidate duties uses counts, against the heaviest word a duty can have (see the class note). */
    private const UNUSED_WORD_SHARE = 0.25;

    /** @var array<string, int>|null */
    private static ?array $stop = null;

    /** Lower case, outer spaces trimmed, every run of white space one space: the form in which two texts are compared when they must be EQUAL. */
    public static function normalise(string $text): string
    {
        // mb_scrub: a broken byte must not stop the preg_* calls below (with /u they answer null for invalid UTF-8)
        $text = mb_strtolower(mb_scrub($text, 'UTF-8'), 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text), ' ');
    }

    /**
     * The stems of a text, each once, in the order they first appear. Words are cut at anything that is not a letter or a digit; one-character words (a lone letter or digit) and small words are dropped;
     * a number with two digits or more stays. Scripts that write vowels as combining marks (Hindi, Gujarati) are cut at the marks, which still reads the same text the same way on both sides.
     *
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        $stop = self::$stop ??= array_flip(explode(' ', self::STOP_WORDS));
        $stems = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', self::normalise($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) < 2 || isset($stop[$word])) {
                continue;
            }
            $stems[self::stem($word)] = true;
        }

        // a stem like "2026" turned into an integer array key: give every stem back as text
        return array_map('strval', array_keys($stems));
    }

    /**
     * Every candidate duty that shares something with the title, best first: score from high to low, then the exact one, then the lower id. A title or a duty without a stem never matches.
     *
     * @param  list<array{id: int, task: string}>  $duties  the candidates; other keys are ignored, a repeated id counts once (the first)
     * @return list<array{id: int, score: float, exact: bool}>
     */
    public static function rank(string $title, array $duties): array
    {
        $titleStems = self::tokens($title);
        if ($titleStems === []) {
            return [];
        }
        $titleSet = array_flip($titleStems);
        $titleNorm = self::normalise($title);

        $candidates = [];
        foreach ($duties as $duty) {
            if (! \is_array($duty) || ! isset($duty['id'])) {
                continue;
            }
            $id = (int) $duty['id'];
            if (! isset($candidates[$id])) {
                $text = (string) ($duty['task'] ?? '');
                $candidates[$id] = ['norm' => self::normalise($text), 'stems' => array_flip(self::tokens($text))];
            }
        }
        $n = \count($candidates);

        // df: in how many of the candidate duties does each stem appear
        $df = [];
        foreach ($candidates as $candidate) {
            foreach ($candidate['stems'] as $stem => $unused) {
                $df[$stem] = ($df[$stem] ?? 0) + 1;
            }
        }
        $weight = static fn (string|int $stem): float => isset($df[$stem]) ? log(1 + $n / $df[$stem]) : self::UNUSED_WORD_SHARE * log(1 + $n);

        $titleWeight = 0.0;
        foreach ($titleStems as $stem) {
            $titleWeight += $weight($stem);
        }

        $ranked = [];
        foreach ($candidates as $id => $candidate) {
            if ($candidate['stems'] === []) {
                continue;
            }
            $dutyWeight = 0.0;
            $shared = 0.0;
            foreach ($candidate['stems'] as $stem => $unused) {
                $w = $weight($stem);
                $dutyWeight += $w;
                if (isset($titleSet[$stem])) {
                    $shared += $w;
                }
            }
            $exact = $candidate['norm'] === $titleNorm;
            $score = $exact ? 1.0 : round(min(1.0, 2 * $shared / ($titleWeight + $dutyWeight)), 4);
            if ($score > 0) {
                $ranked[] = ['id' => (int) $id, 'score' => $score, 'exact' => $exact];
            }
        }

        // best score first; on a tie the exact one, then the lower id: the same input gives the same order whatever order the duties came in
        usort($ranked, static fn (array $a, array $b): int => [$b['score'], $b['exact'], $a['id']] <=> [$a['score'], $a['exact'], $b['id']]);

        return $ranked;
    }

    /**
     * The first `$limit` candidates whose score reaches `$threshold` (0.50 to start with, see the class note): what a screen may show a person to accept or ignore.
     *
     * @param  list<array{id: int, task: string}>  $duties
     * @return list<array{id: int, score: float, exact: bool}>
     */
    public static function suggest(string $title, array $duties, float $threshold, int $limit = 3): array
    {
        $out = [];
        if ($limit < 1) {
            return $out;
        }
        foreach (self::rank($title, $duties) as $row) {
            if ($row['score'] < $threshold) {
                break; // the list is sorted: everything after this one is lower
            }
            $out[] = $row;
            if (\count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** One stem: plural, then -ing / -ed, then a closing silent e, so "preparing reports" and "prepare report" meet. Never below three letters; short words and words with a digit are left as they are. */
    private static function stem(string $word): string
    {
        if (mb_strlen($word) <= 3 || preg_match('/\d/', $word) === 1) {
            return $word;
        }

        if (str_ends_with($word, 'ies') && mb_strlen($word) > 4) {
            $word = substr($word, 0, -3) . 'y'; // policies -> policy
        } elseif (str_ends_with($word, 'ied') && mb_strlen($word) > 4) {
            $word = substr($word, 0, -3) . 'y'; // applied -> apply
        } elseif (preg_match('/(ss|x|ch|sh)es$/', $word) === 1) {
            $word = substr($word, 0, -2); // processes -> process, boxes -> box
        } elseif (str_ends_with($word, 's') && preg_match('/(ss|us|is)$/', $word) === 0) {
            $word = substr($word, 0, -1); // reports -> report, but not process / status / analysis
        }

        // "eed" words (need, speed) are not past tenses
        $suffix = match (true) {
            str_ends_with($word, 'ing') => 'ing',
            str_ends_with($word, 'ed') && ! str_ends_with($word, 'eed') => 'ed',
            default => null,
        };
        if ($suffix !== null) {
            $rest = substr($word, 0, -\strlen($suffix));
            // a vowel must be left ("string", "bring" are not -ing words) and at least three letters
            if (mb_strlen($rest) >= 3 && preg_match('/[aeiouy]/', $rest) === 1) {
                // a doubled closing consonant came from the ending ("planned" -> "plan"), except f, h, l, s, z ("staff", "install", "pass", "buzz")
                if (mb_strlen($rest) > 3 && preg_match('/([bcdgjkmnp-rtv-y])\1$/', $rest) === 1) {
                    $rest = substr($rest, 0, -1);
                }
                $word = $rest;
            }
        }

        // prepare / preparing / prepared all end in "prepar"
        return str_ends_with($word, 'e') && mb_strlen($word) > 3 ? substr($word, 0, -1) : $word;
    }
}
