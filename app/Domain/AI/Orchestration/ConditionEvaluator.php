<?php

namespace App\Domain\AI\Orchestration;

/**
 * Safe, data-driven condition evaluator for conditional DAG branches.
 * Mirrors next_lms_erp's App\Domain\Workflow\ConditionEvaluator contract.
 */
final class ConditionEvaluator
{
    private const OPERATORS = [
        'eq', 'neq', 'gt', 'gte', 'lt', 'lte',
        'in', 'not_in', 'contains', 'exists', 'not_exists', 'between',
    ];

    public function passes(array $conditions, array $state): bool
    {
        foreach ($conditions as $condition) {
            if (! is_array($condition)) {
                return false;
            }
            if (isset($condition['any']) && is_array($condition['any'])) {
                if (! $this->anyPasses($condition['any'], $state)) {
                    return false;
                }
                continue;
            }
            if (! $this->evaluate($condition, $state)) {
                return false;
            }
        }

        return true;
    }

    public function anyPasses(array $conditions, array $state): bool
    {
        foreach ($conditions as $condition) {
            if (is_array($condition) && $this->evaluate($condition, $state)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    public function explainFailures(array $conditions, array $state): array
    {
        $failures = [];
        foreach ($conditions as $condition) {
            if (! is_array($condition)) {
                $failures[] = 'Malformed condition.';
                continue;
            }
            if (isset($condition['any'])) {
                if (! $this->anyPasses($condition['any'], $state)) {
                    $failures[] = 'None of the alternative conditions were met.';
                }
                continue;
            }
            if (! $this->evaluate($condition, $state)) {
                $failures[] = sprintf(
                    'Condition failed: %s %s %s.',
                    $condition['field'] ?? '(none)',
                    $condition['operator'] ?? '(none)',
                    json_encode($condition['value'] ?? null)
                );
            }
        }

        return $failures;
    }

    private function evaluate(array $condition, array $state): bool
    {
        $op = strtolower((string) ($condition['operator'] ?? ''));
        if (! in_array($op, self::OPERATORS, true)) {
            return false;
        }
        $actual = $this->resolve((string) ($condition['field'] ?? ''), $state);
        $expected = $condition['value'] ?? null;

        return match ($op) {
            'exists' => $actual !== null,
            'not_exists' => $actual === null,
            'eq' => $actual == $expected,
            'neq' => $actual != $expected,
            'gt' => is_numeric($actual) && is_numeric($expected) && (float) $actual > (float) $expected,
            'gte' => is_numeric($actual) && is_numeric($expected) && (float) $actual >= (float) $expected,
            'lt' => is_numeric($actual) && is_numeric($expected) && (float) $actual < (float) $expected,
            'lte' => is_numeric($actual) && is_numeric($expected) && (float) $actual <= (float) $expected,
            'in' => is_array($expected) && in_array($actual, $expected, false),
            'not_in' => is_array($expected) && ! in_array($actual, $expected, false),
            'contains' => is_string($actual) && is_string($expected) ? str_contains(mb_strtolower($actual), mb_strtolower($expected)) : (is_array($actual) && in_array($expected, $actual, false)),
            'between' => is_array($expected) && count($expected) === 2 && is_numeric($actual) && (float) $actual >= (float) $expected[0] && (float) $actual <= (float) $expected[1],
            default => false,
        };
    }

    private function resolve(string $field, array $state): mixed
    {
        if ($field === '') {
            return null;
        }
        $cursor = $state;
        foreach (explode('.', $field) as $seg) {
            if (is_array($cursor) && array_key_exists($seg, $cursor)) {
                $cursor = $cursor[$seg];
            } else {
                return null;
            }
        }

        return $cursor;
    }
}
