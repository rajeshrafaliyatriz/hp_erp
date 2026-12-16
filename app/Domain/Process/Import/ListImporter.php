<?php

namespace App\Domain\Process\Import;

use App\Domain\Process\Library\GraphShape;
use App\Domain\Process\Library\PlainText;
use App\Services\HRMS\DepartmentProcedureParser;

/**
 * "Paste a list": a written procedure read into steps, to be reviewed and then edited as steps (Docs/platform-services/process-builder/CONTRACT.md section 1, decision M9).
 *
 * The old text mini-language ("1. Do the thing (Role) [approval]") is no longer a way to AUTHOR a process; it is a way to bring one in. This wraps
 * `DepartmentProcedureParser` (the Department tab's reader, which also reads the richer five-column form) and answers with steps and connections ready for the editor, and with
 * `issues`: what could not be read or was read with a caveat, each with its LINE NUMBER and a plain sentence. Nothing is stored. There is no AI toggle: a line this cannot read is
 * said so, never guessed at.
 *
 * ── WHAT "FORGIVING" MEANS HERE, AND WHAT IT DOES NOT MEAN ─────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The parser itself failed silently in five ways (PB-04, PB-26), each of which cost somebody a step or a person without a word. Each is now either READ or EXPLAINED:
 *
 *   "(HR)."            the full stop after the role made the whole role vanish. Trailing punctuation after "(Role)" or "[approval]" is tolerated: read as if it were not there.
 *   "[aproval]"        a typo in the sign-off tag left the word in the step's name and made it an ordinary task. A near miss of "approval" is read as the tag and SAID; any
 *                      other tag in brackets stays in the name and is SAID.
 *   "(see form)"       a note in brackets was taken for the person who does the step. A bracket that begins like a note is kept as the step's instruction and SAID.
 *   "(Finance) then"   a role in the middle of the line is not at the end, so it was not read. SAID, with how to fix it.
 *   41+ steps          the parser stops at 40 and used to forget everything after, even the "Completion:" line. Every line from there on is SAID, by number.
 *
 * Whatever the parser could not read as a step comes back with its line number, in the order it was written. Line numbers are those of the text the person pasted. A line that
 * is plainly not meant to be a step (a short first line, which is the list's title, or a line that ends with a colon, which is a heading) is a NOTE ("title_line",
 * "heading_line"), not a problem: leaving it out loses nothing, and a first-time user pasting a title must not be told something went wrong. Anything else it could not read
 * is a problem ("not_a_step").
 *
 * This class never writes. It never assigns a PERSON: a role is matched only when the words are exactly a role's name; everything else stays as a suggestion ("actor_hint")
 * beside a step with nobody chosen, which the editor shows and Publish refuses until somebody is.
 */
class ListImporter
{
    /** The parser stops here. Mirrors DepartmentProcedureParser::MAX_STEPS, which is private: the importer must say what lies beyond it. */
    public const PARSER_STEP_LIMIT = 40;

    /** The longest first line that is taken for a title. A longer one is a paragraph, and a paragraph that could not be read is said so. */
    private const TITLE_MAX = 100;

    private const STEP_LINE = '/^\d+[.)]\s*(.+)$/u';

    private const LIST_HEADING = '/^(?:preconditions?|inputs?|outputs?|hands over to|handovers?|hand off to)\s*[:\-]/i';

    private const BULLET_LINE = '/^[-*•]\s*(.+)$/u';

    /** Words that make a bracket a note ("see form", "per policy", "if needed", "e.g. weekly") rather than a person or role. */
    private const NOTE_START = '/^(?:see|refer|ref|per|note|e\.g\.?|eg|i\.e\.?|ie|optional|if|as|cf|using|via|form|attach(?:ed)?|from|with|when|then|etc)\b/i';

    /** The exact words of a role, as a person writes it, and the role key it is. A role is matched only on these; "HR" alone is ambiguous and stays a suggestion. */
    private const ROLE_WORDS = [
        'administrator' => 'administrator', 'admin' => 'administrator', 'employee' => 'employee', 'reporting manager' => 'reporting_manager',
        'department head' => 'department_head', 'head of department' => 'department_head', 'hr manager' => 'hr_manager', 'hr executive' => 'hr_executive',
        'executive' => 'executive', 'auditor' => 'auditor', 'recruiter' => 'recruiter',
    ];

    public function __construct(private readonly DepartmentProcedureParser $parser)
    {
    }

    /**
     * @param  string  $scopeType  'department' | 'module' | 'organization': decides what "Department Head" means and whether department rules can be cited
     * @return array{
     *   steps: list<array<string, mixed>>,
     *   edges: list<array<string, mixed>>,
     *   issues: list<array{line: ?int, code: string, severity: string, message: string, text: ?string}>,
     *   meta: array<string, mixed>
     * }
     */
    public function preview(string $sourceText, string $scopeType = 'department', int $departmentId = 0, ?string $departmentName = null): array
    {
        $text = str_replace(["\xEF\xBB\xBF", "\r\n", "\r"], ['', "\n", "\n"], $sourceText);
        $lines = explode("\n", $text);
        $issues = [];

        [$fixed, $bulletRange] = $this->forgive($lines, $issues);

        $spec = $this->parser->parse(implode("\n", $fixed), $departmentId, $departmentName ?? 'This department', null, 'Untitled process');

        $stepLines = $this->stepLines($fixed);
        $cutLine = count($stepLines) > self::PARSER_STEP_LIMIT ? $stepLines[self::PARSER_STEP_LIMIT] : null;

        $this->explainUnread($fixed, $spec['issues'], $cutLine, $issues);
        $this->explainRules($fixed, $spec['issues'], $issues);
        if ($spec['steps'] === []) {
            $issues[] = $this->issue(null, 'no_steps', 'problem', 'No steps found. Start each step on its own line with a number, like "1. Check the form (HR)".');
        }
        if ($bulletRange !== null) {
            $issues[] = $this->issue(
                $bulletRange[0], 'bullets_as_steps', 'note',
                $bulletRange[0] === $bulletRange[1] ? 'Line ' . $bulletRange[0] . ' starts with a dash, so it is read as a step.' : 'Lines ' . $bulletRange[0] . ' to ' . $bulletRange[1] . ' start with a dash, so each one is read as a step.',
                null, false
            );
        }

        $steps = $this->steps($spec, $stepLines, $scopeType, $issues);
        [$steps, $edges] = $this->graph($spec, $steps);

        usort($issues, fn (array $a, array $b) => [$a['line'] ?? PHP_INT_MAX, $a['code']] <=> [$b['line'] ?? PHP_INT_MAX, $b['code']]);

        return [
            'steps' => $steps,
            'edges' => $edges,
            'issues' => $issues,
            'meta' => [
                'name' => $spec['name'], 'objective' => $spec['objective'], 'trigger' => $spec['trigger'], 'completion' => $spec['completion'],
                'preconditions' => array_map(fn (array $p) => $p['text'], $spec['preconditions']), 'inputs' => $spec['inputs'], 'outputs' => $spec['outputs'], 'handoffs' => $spec['handoffs'],
                'steps_read' => count($spec['steps']),
            ],
        ];
    }

    // ─── before the parser: forgive what can be forgiven, and say what was changed ─────────────────────────────────────────────────────────────────────

    /**
     * The same lines, one for one (so line numbers still mean what the person sees), with the forgivable slips put right.
     *
     * @param  list<string>  $lines
     * @param  list<array<string, mixed>>  $issues
     * @return array{0: list<string>, 1: ?array{0: int, 1: int}}  the lines to parse, and the first and last line that were bullets read as steps
     */
    private function forgive(array $lines, array &$issues): array
    {
        $fixed = $lines;

        // A paste of a plain bulleted list ("- one", "- two") has no numbered line and no list heading: the bullets ARE the steps. With either present, a bullet is a list
        // item (that is how the parser reads "Inputs:" and its items), so it is left alone.
        $numbered = false;
        $heading = false;
        foreach ($lines as $line) {
            $trim = trim($line);
            $numbered = $numbered || preg_match(self::STEP_LINE, $trim) === 1;
            $heading = $heading || preg_match(self::LIST_HEADING, $trim) === 1;
        }
        $bulletRange = null;
        if (! $numbered && ! $heading) {
            $n = 0;
            foreach ($lines as $i => $line) {
                if (preg_match(self::BULLET_LINE, trim($line), $m) === 1) {
                    $fixed[$i] = (++$n) . '. ' . trim($m[1]);
                    $bulletRange = [$bulletRange[0] ?? $i + 1, $i + 1];
                }
            }
        }

        foreach ($fixed as $i => $line) {
            $trim = trim($line);
            if (preg_match(self::STEP_LINE, $trim, $m) !== 1 || trim($m[1]) === '') {
                continue;
            }
            preg_match('/^\d+/', $trim, $n);
            $number = $n[0];
            $body = trim($m[1]);
            $simple = substr_count($body, '|') < 4;   // the five-column form is read cell by cell; a full stop at the end of its last cell is part of the cell

            if ($simple) {
                // "(HR)." / "[approval];" the mark after the closing bracket is not part of the role or the tag.
                $body = preg_replace('/([)\]])\s*[.;:,!]+\s*$/u', '$1', $body) ?? $body;
            }
            $body = $this->readTags($body, $i + 1, $issues);

            $fixed[$i] = $number . '. ' . $body;
        }

        return [$fixed, $bulletRange];
    }

    /**
     * The tags in square brackets of one step: `[approval]` and `[BR-01]` are read by the parser; a near miss of "approval" is put right and said; anything else is left
     * where it is and said.
     */
    private function readTags(string $body, int $line, array &$issues): string
    {
        return preg_replace_callback('/\[\s*([^\[\]]{1,60}?)\s*\]/u', function (array $m) use ($line, &$issues): string {
            $tag = $m[1];

            if (preg_match('/^approval(?:\s*:\s*[a-z0-9_.]{1,100})?$/i', $tag) === 1 || preg_match('/^BR-\d{1,4}(?:\s*,\s*BR-\d{1,4})*$/i', $tag) === 1) {
                return $m[0];
            }

            $word = preg_replace('/[^a-z]/', '', strtolower(explode(':', $tag, 2)[0])) ?? '';
            if (strlen($word) >= 5 && levenshtein($word, 'approval') <= 2) {
                $rest = str_contains($tag, ':') ? ':' . trim(explode(':', $tag, 2)[1]) : '';
                $issues[] = $this->issue($line, 'approval_tag_typo', 'note', '"[' . $tag . ']" looks like [approval], so this is made an approval step. Check that this is what you meant.');

                return '[approval' . $rest . ']';
            }

            $issues[] = $this->issue($line, 'unknown_tag', 'note', '"[' . $tag . ']" is not a known tag, so it stays in the step\'s name.');

            return $m[0];
        }, $body) ?? $body;
    }

    // ─── after the parser: what it could not read ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The line number (1-based) of each line the parser takes for a step, in order. The parser tests exactly this pattern first and stops counting at the limit. @return list<int> */
    private function stepLines(array $fixed): array
    {
        $lines = [];
        foreach ($fixed as $i => $line) {
            if (preg_match(self::STEP_LINE, trim($line), $m) === 1 && trim($m[1]) !== '') {
                $lines[] = $i + 1;
            }
        }

        return $lines;
    }

    /**
     * Every line the parser reported as "Not read as a step", by number, and every line past the 40-step stop. The parser quotes the first 80 characters of an unread line, so
     * the line is found by that quote. A line is named by number even when the same words appear twice.
     *
     * @param  list<string>  $fixed
     * @param  list<string>  $parserIssues
     * @param  list<array<string, mixed>>  $issues
     */
    private function explainUnread(array $fixed, array $parserIssues, ?int $cutLine, array &$issues): void
    {
        $unread = [];
        foreach ($parserIssues as $text) {
            if (preg_match('/^Not read as a step: "(.*)"$/su', $text, $m) === 1) {
                $unread[$m[1]] = true;
            }
        }

        // The first line with anything on it: a person pasting a list often puts its name there ("Procedure: Hiring approval").
        $first = null;
        foreach ($fixed as $i => $raw) {
            if (trim($raw) !== '') {
                $first = $i;
                break;
            }
        }

        foreach ($fixed as $i => $raw) {
            $line = $i + 1;
            $trim = trim($raw);
            if ($trim === '') {
                continue;
            }
            if ($cutLine !== null && $line >= $cutLine) {
                $issues[] = $this->issue($line, 'step_limit', 'problem', 'Not read. A paste can hold up to ' . self::PARSER_STEP_LIMIT . ' steps. Add the rest in the step editor, or paste them as a second list.', $trim);

                continue;
            }
            if (! isset($unread[mb_substr($trim, 0, 80)])) {
                continue;
            }

            // A title or a heading is not a step and nothing is lost by leaving it out, so it is a NOTE (a first-time user pasting a title must not be told something is wrong).
            // Only a SHORT first line counts as a title: a whole paragraph there is text that could not be read, and is said so.
            if ($i === $first && mb_strlen($trim) <= self::TITLE_MAX && preg_match(self::STEP_LINE, $trim) !== 1) {
                $issues[] = $this->issue($line, 'title_line', 'note', 'This line is read as a title and is left out.', $trim);
            } elseif (str_ends_with($trim, ':') && preg_match(self::STEP_LINE, $trim) !== 1) {
                $issues[] = $this->issue($line, 'heading_line', 'note', 'This line is read as a heading and is left out.', $trim);
            } else {
                $issues[] = $this->issue($line, 'not_a_step', 'problem', 'This line is not read as a step. Start each step on its own line with a number, like "1. Check the form (HR)".', $trim);
            }
        }
    }

    /**
     * A rule code the department does not have ("BR-07"): the parser reports it without a line. Outside a department there are no rules to cite, so the same answer.
     *
     * @param  list<string>  $fixed
     * @param  list<string>  $parserIssues
     * @param  list<array<string, mixed>>  $issues
     */
    private function explainRules(array $fixed, array $parserIssues, array &$issues): void
    {
        foreach ($parserIssues as $text) {
            if (preg_match('/^Cites an unknown rule code "([^"]+)"/', $text, $m) !== 1) {
                continue;
            }
            $code = $m[1];
            $line = null;
            foreach ($fixed as $i => $raw) {
                if (stripos($raw, $code) !== false) {
                    $line = $i + 1;
                    break;
                }
            }
            $issues[] = $this->issue($line, 'unknown_rule', 'note', 'The rule ' . $code . ' was not found in this department\'s rules, so it was not linked.');
        }
    }

    // ─── steps and connections ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<int>  $stepLines
     * @param  list<array<string, mixed>>  $issues
     * @return list<array<string, mixed>>
     */
    private function steps(array $spec, array $stepLines, string $scopeType, array &$issues): array
    {
        $defaults = (array) config('process_builder_templates.default_days', []);
        $out = [];

        foreach ($spec['steps'] as $i => $read) {
            $line = $stepLines[$i] ?? null;
            $type = $read['is_approval'] ? 'approval' : 'task';

            $title = $read['user_action'] ?? ($read['system_action'] !== '' ? $read['system_action'] : ($read['decision'] ?? $read['result'] ?? ''));
            $title = PlainText::line($title, PHP_INT_MAX);
            if ($title === '') {
                $issues[] = $this->issue($line, 'empty_step', 'problem', 'This step has no words after its number, so it is left out.');

                continue;
            }

            $notes = [];
            if ($read['user_action'] !== null && $read['system_action'] !== '') {
                $notes[] = 'System: ' . $read['system_action'];
            }
            if ($read['decision'] !== null && $read['decision'] !== $title) {
                $notes[] = 'Decision: ' . $read['decision'];
            }
            if ($read['result'] !== null && $read['result'] !== $title) {
                $notes[] = 'Result: ' . $read['result'];
            }

            if (mb_strlen($title) > 191) {
                $issues[] = $this->issue($line, 'title_cut', 'note', 'This step\'s name is longer than 191 characters, so it is cut. The full text is in the step\'s instructions.');
                array_unshift($notes, $title);
                $title = mb_substr($title, 0, 191);
            }

            $config = [];
            $assigneeType = null;
            $assigneeValue = null;
            $actor = $read['actor'] === null ? null : PlainText::line($read['actor'], 100);

            if ($actor !== null && $actor !== '') {
                if (preg_match(self::NOTE_START, $actor) === 1) {
                    $notes[] = '(' . $actor . ')';
                    $issues[] = $this->issue(
                        $line, 'actor_is_note', 'note',
                        '"(' . $actor . ')" looks like a note, not a person or role, so it is kept as a note on the step. Choose who does this step in the editor.'
                    );
                } else {
                    $config['actor_hint'] = $actor;
                    [$assigneeType, $assigneeValue] = $this->roleFor($actor, $scopeType);
                }
            }

            if (($read['workflow_key'] ?? null) !== null) {
                $config['workflow_key'] = $read['workflow_key'];
            }
            if ($read['business_rules'] !== []) {
                $config['business_rules'] = $read['business_rules'];
            }

            $linkedRule = null;
            foreach ($read['business_rules'] as $code) {
                if (isset($spec['business_rules'][$code]['rule_id'])) {
                    $linkedRule = (int) $spec['business_rules'][$code]['rule_id'];
                    break;
                }
            }

            $step = GraphShape::step([
                'node_key' => GraphShape::newKey(), 'step_type' => $type, 'title' => $title,
                'description' => $notes === [] ? null : PlainText::block(implode("\n", $notes)),
                'assignee_type' => $assigneeType, 'assignee_value' => $assigneeValue,
                'sla_value' => $defaults[$type] ?? null, 'sla_unit' => isset($defaults[$type]) ? 'days' : null,
                'linked_rule_id' => $linkedRule,
                'config' => $config === [] ? null : $config,
            ]);
            $step['_line'] = $line;
            $step['_actor'] = $read['actor'];
            // The five-column form names its actor in a cell of its own, so a bracket elsewhere in it is not a role in the wrong place.
            $step['_simple'] = $read['user_action'] === null && $read['decision'] === null && $read['result'] === null;
            $out[] = $step;
        }

        // A role in the middle of a line: the parser read no actor, but the text has a bracket in it that looks like one.
        foreach ($out as $step) {
            if ($step['_line'] === null || $step['_actor'] !== null || ! $step['_simple']) {
                continue;
            }
            if (preg_match('/\(([^()]{1,60})\)/u', (string) $step['title'], $m) === 1 && preg_match('/^BR-\d/i', $m[1]) !== 1) {
                $issues[] = $this->issue(
                    $step['_line'], 'actor_not_last', 'note',
                    '"(' . trim($m[1]) . ')" is not at the end of the line, so it is not taken as who does the step. Put it last, like "… (' . trim($m[1]) . ')", or choose who in the editor.'
                );
            }
        }

        return array_map(function (array $step) {
            unset($step['_line'], $step['_actor'], $step['_simple']);

            return $step;
        }, $out);
    }

    /**
     * A role is matched only on the exact words of its name. "Department Head" inside a department is the head of THAT department; anywhere else it is anyone with that role.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function roleFor(string $actor, string $scopeType): array
    {
        $key = self::ROLE_WORDS[strtolower(preg_replace('/\s+/', ' ', trim($actor)) ?? '')] ?? null;
        if ($key === null) {
            return [null, null];
        }
        if ($key === 'department_head' && $scopeType === 'department') {
            return ['department_head', null];
        }

        return ['role', $key];
    }

    /**
     * Start, each step in the order written, End: a straight line. The Start step takes its name from `Trigger:` and the End step from `Completion:`.
     *
     * @param  array<string, mixed>  $spec
     * @param  list<array<string, mixed>>  $steps
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function graph(array $spec, array $steps): array
    {
        $start = GraphShape::step(['node_key' => GraphShape::newKey(), 'step_type' => 'start', 'title' => PlainText::line($spec['trigger'] ?? '', 191) ?: 'Start']);
        $end = GraphShape::step(['node_key' => GraphShape::newKey(), 'step_type' => 'end', 'title' => PlainText::line($spec['completion'] ?? '', 191) ?: 'Done']);
        $all = GraphShape::stacked(array_merge([$start], $steps, [$end]));

        return [$all, GraphShape::chain($all)];
    }

    /** @return array{line: ?int, code: string, severity: string, message: string, text: ?string} */
    private function issue(?int $line, string $code, string $severity, string $message, ?string $text = null, bool $prefixed = true): array
    {
        $excerpt = $text === null ? null : (mb_strlen($text) > 60 ? mb_substr($text, 0, 60) . '…' : $text);

        return [
            'line' => $line, 'code' => $code, 'severity' => $severity,
            'message' => ($line !== null && $prefixed ? 'Line ' . $line . ': ' : '') . $message,
            'text' => $excerpt,
        ];
    }
}
