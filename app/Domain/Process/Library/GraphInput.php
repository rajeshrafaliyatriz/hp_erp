<?php

namespace App\Domain\Process\Library;

/**
 * A graph somebody sent (a saved step list, an import they edited, a copy) made safe to store, or refused with the step it is wrong in.
 *
 * What is refused here is what CANNOT BE STORED OR CANNOT BE MEANT: a step with no name or a name the column cannot hold, a type nobody knows, two steps with one key, a
 * connection to a step that is not there. What is NOT refused is anything a person may simply not have finished: a step with nobody chosen, no End, an unreachable island.
 * Those are the validator's `Problem`s, returned with the save and checked again at Publish ("accepts a save with problems"). Refusing the first kind never loses a step
 * the person could have kept: nothing is written until the whole list is understood.
 *
 * Titles are refused when too long, never cut: a name shortened behind the person's back is a different name from the one they typed (on live a too-long title used to be
 * cut silently, PB-28).
 */
final class GraphInput
{
    public const MAX_STEPS = 500;

    public const MAX_EDGES = 2000;

    public const TITLE_MAX = 191;

    private const NODE_KEY = '/^[A-Za-z0-9_.:\-]{1,36}$/';

    /**
     * @param  array<int, mixed>  $steps
     * @param  array<int, mixed>  $edges
     * @return array{steps: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    public static function normalise(array $steps, array $edges): array
    {
        $errors = [];

        if (count($steps) > self::MAX_STEPS) {
            throw new ProcessInvalid('A process can have at most ' . self::MAX_STEPS . ' steps.', ['steps' => ['Too many steps.']]);
        }
        if (count($edges) > self::MAX_EDGES) {
            throw new ProcessInvalid('A process can have at most ' . self::MAX_EDGES . ' connections.', ['edges' => ['Too many connections.']]);
        }

        $out = [];
        $keys = [];
        foreach (array_values($steps) as $i => $raw) {
            $n = $i + 1;
            if (! is_array($raw)) {
                $errors['steps'][] = 'Step ' . $n . ' could not be read.';

                continue;
            }
            $step = self::step($raw, $n, $errors);
            if ($step === null) {
                continue;
            }
            if (isset($keys[$step['node_key']])) {
                $errors['steps'][] = 'Steps ' . $keys[$step['node_key']] . ' and ' . $n . ' have the same key. Every step needs its own.';

                continue;
            }
            $keys[$step['node_key']] = $n;
            $out[] = $step;
        }

        $outEdges = [];
        $seen = [];
        foreach (array_values($edges) as $i => $raw) {
            $n = $i + 1;
            if (! is_array($raw)) {
                $errors['edges'][] = 'Connection ' . $n . ' could not be read.';

                continue;
            }
            $from = (string) ($raw['source_node_key'] ?? '');
            $to = (string) ($raw['target_node_key'] ?? '');
            if (! isset($keys[$from]) || ! isset($keys[$to])) {
                $errors['edges'][] = 'Connection ' . $n . ' joins a step that is not in the list.';

                continue;
            }
            $label = PlainText::line($raw['label'] ?? null, 300);
            if (mb_strlen($label) > 100) {
                $errors['edges'][] = 'Connection ' . $n . ': the label is longer than 100 characters.';

                continue;
            }
            $signature = $from . "\0" . $to . "\0" . $label;
            if (isset($seen[$signature])) {
                $errors['edges'][] = 'Connection ' . $n . ' repeats an earlier one.';

                continue;
            }
            $seen[$signature] = true;
            $condition = $raw['condition'] ?? null;
            $outEdges[] = [
                'source_node_key' => $from, 'target_node_key' => $to, 'label' => $label === '' ? null : $label,
                'order' => isset($raw['order']) && is_numeric($raw['order']) ? max(0, min(65535, (int) $raw['order'])) : count($outEdges),
                'condition' => is_array($condition) && strlen((string) json_encode($condition)) <= 4000 ? $condition : null,
            ];
        }

        if ($errors !== []) {
            $first = $errors['steps'][0] ?? $errors['edges'][0];

            throw new ProcessInvalid($first, $errors);
        }

        return ['steps' => $out, 'edges' => $outEdges];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, list<string>>  $errors
     * @return array<string, mixed>|null
     */
    private static function step(array $raw, int $n, array &$errors): ?array
    {
        $before = count($errors['steps'] ?? []);

        $key = (string) ($raw['node_key'] ?? '');
        if (preg_match(self::NODE_KEY, $key) !== 1) {
            $errors['steps'][] = 'Step ' . $n . ' needs a key of up to 36 letters, numbers or dashes.';
        }

        $type = (string) ($raw['step_type'] ?? '');
        if (! in_array($type, GraphShape::ALL_TYPES, true)) {
            $errors['steps'][] = 'Step ' . $n . ' has a type that is not known.';
        }

        $title = PlainText::line($raw['title'] ?? '', 100000);
        if ($title === '') {
            $errors['steps'][] = 'Step ' . $n . ' needs a name.';
        } elseif (mb_strlen($title) > self::TITLE_MAX) {
            $errors['steps'][] = 'Step ' . $n . ': the name is longer than ' . self::TITLE_MAX . ' characters.';
        }

        [$assigneeType, $assigneeValue] = self::assignee($raw, $n, $errors);

        $slaValue = $raw['sla_value'] ?? null;
        $slaUnit = $raw['sla_unit'] ?? null;
        if ($slaValue !== null && $slaValue !== '') {
            if (! is_numeric($slaValue) || (int) $slaValue < 0 || (int) $slaValue > 99999) {
                $errors['steps'][] = 'Step ' . $n . ': the time to do it must be a whole number of hours or days.';
            }
            if ($slaUnit !== null && $slaUnit !== '' && ! in_array($slaUnit, ['hours', 'days'], true)) {
                $errors['steps'][] = 'Step ' . $n . ': the time to do it is in hours or days.';
            }
        }
        $hasSla = $slaValue !== null && $slaValue !== '' && is_numeric($slaValue);

        $links = [];
        foreach (['linked_sop_id', 'linked_policy_id', 'linked_rule_id'] as $column) {
            $value = $raw[$column] ?? null;
            if ($value !== null && $value !== '' && (! is_numeric($value) || (int) $value < 1)) {
                $errors['steps'][] = 'Step ' . $n . ': the linked document is not valid.';
            }
            $links[$column] = $value !== null && $value !== '' && is_numeric($value) && (int) $value >= 1 ? (int) $value : null;
        }

        $config = self::config($raw['config'] ?? null, $n, $errors);

        if (count($errors['steps'] ?? []) > $before) {
            return null;
        }

        return GraphShape::step([
            'node_key' => $key, 'step_type' => $type, 'title' => $title,
            'description' => ($d = PlainText::block($raw['description'] ?? null)) === '' ? null : $d,
            'assignee_type' => $assigneeType, 'assignee_value' => $assigneeValue,
            'sla_value' => $hasSla ? (int) $slaValue : null, 'sla_unit' => $hasSla ? (($slaUnit === 'hours') ? 'hours' : 'days') : null,
            'is_required' => array_key_exists('is_required', $raw) ? filter_var($raw['is_required'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true : true,
            'config' => $config,
            'position_x' => self::position($raw['position_x'] ?? 0), 'position_y' => self::position($raw['position_y'] ?? 0),
        ] + $links);
    }

    /**
     * Who does the step. A kind that needs a value (a person, a role, a field) with none given is "nobody yet", exactly as if no kind were chosen: half an assignment is not
     * stored. A kind that needs none carries none.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, list<string>>  $errors
     * @return array{0: ?string, 1: ?string}
     */
    private static function assignee(array $raw, int $n, array &$errors): array
    {
        $type = $raw['assignee_type'] ?? null;
        if ($type === null || $type === '') {
            return [null, null];
        }
        if (! is_string($type) || ! in_array($type, GraphShape::ASSIGNEE_TYPES, true)) {
            $errors['steps'][] = 'Step ' . $n . ': who does it is not one of the choices.';

            return [null, null];
        }

        $needs = Wording::ASSIGNEE_TYPES[$type]['needs'];
        if ($needs === null) {
            return [$type, null];
        }

        $value = trim((string) ($raw['assignee_value'] ?? ''));
        if ($value === '') {
            return [null, null];
        }
        $ok = match ($needs) {
            'user' => ctype_digit($value) && (int) $value > 0,
            'role' => preg_match('/^[a-z][a-z0-9_]{1,40}$/', $value) === 1,
            'field' => preg_match('/^[a-z][a-z0-9_]{0,39}$/', $value) === 1,
        };
        if (! $ok) {
            $errors['steps'][] = 'Step ' . $n . ': ' . match ($needs) {
                'user' => 'choose a person from the list.',
                'role' => 'choose a role from the list.',
                'field' => 'the name of the field is not valid.',
            };

            return [null, null];
        }

        return [$type, $needs === 'user' ? (string) (int) $value : $value];
    }

    /**
     * Free-form step settings (a suggested doer, an evidence note, the words of the old text) kept as plain data: strings are cleaned, nesting is shallow, the whole is small.
     *
     * @param  array<string, list<string>>  $errors
     * @return array<string, mixed>|null
     */
    private static function config(mixed $config, int $n, array &$errors): ?array
    {
        if ($config === null || $config === [] || $config === '') {
            return null;
        }
        if (! is_array($config)) {
            $errors['steps'][] = 'Step ' . $n . ': its settings could not be read.';

            return null;
        }

        $clean = self::cleanConfig($config, 0);
        if (isset($clean['actor_hint']) && ! is_string($clean['actor_hint'])) {
            unset($clean['actor_hint']);
        }
        if (isset($clean['evidence']['kind']) && ! in_array($clean['evidence']['kind'], ['none', 'note', 'file'], true)) {
            unset($clean['evidence']);
        }
        if (strlen((string) json_encode($clean)) > 8000) {
            $errors['steps'][] = 'Step ' . $n . ': its settings are too large.';

            return null;
        }

        return $clean === [] ? null : $clean;
    }

    /** @return array<string, mixed> */
    private static function cleanConfig(array $value, int $depth): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            if (! is_string($k) && ! is_int($k)) {
                continue;
            }
            if (is_string($v)) {
                $out[$k] = PlainText::line($v, 300);
            } elseif (is_int($v) || is_float($v) || is_bool($v)) {
                $out[$k] = $v;
            } elseif (is_array($v) && $depth < 3) {
                $out[$k] = self::cleanConfig($v, $depth + 1);
            }
        }

        return $out;
    }

    private static function position(mixed $value): float
    {
        return is_numeric($value) ? max(-99999.0, min(99999.0, round((float) $value, 2))) : 0.0;
    }
}
