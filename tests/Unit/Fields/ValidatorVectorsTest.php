<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\AnswerValidator;
use App\Domain\Fields\FieldDefinition;
use App\Domain\Fields\FieldType;
use App\Domain\Fields\Presets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the answer validator against the hand-written truth table `validation-vectors.json` (the TypeScript validator runs the same file). Each case is its own
 * data-provider row. Besides the cases, a few tests pin what the file must cover, so deleting the hard cases cannot turn this suite green.
 */
final class ValidatorVectorsTest extends TestCase
{
    private const FILE = 'docs/platform-services/field-settings/_evidence/vectors/validation-vectors.json';

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function cases(): array
    {
        $rows = [];

        foreach (self::vectors()['cases'] as $case) {
            $rows[$case['id']] = [$case];
        }

        return $rows;
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function test_the_validator_gives_the_vectors_answer(array $case): void
    {
        $definition = self::definition($case['def']);
        $input = self::expand($case['input']);

        $started = hrtime(true);
        $message = AnswerValidator::validate($definition, $input);
        $millis = (hrtime(true) - $started) / 1_000_000;

        if ($case['valid']) {
            $this->assertNull($message, "case {$case['id']} is valid but was refused");
            $this->assertSame(self::expand($case['normalised']), AnswerValidator::normalise($definition, $input), "case {$case['id']}: stored text");
        } else {
            $this->assertSame($case['message'], $message, "case {$case['id']}: the words of the refusal");
        }

        if (isset($case['maxMillis'])) {
            $this->assertLessThan($case['maxMillis'], $millis, "case {$case['id']} took too long");
        }
    }

    public function test_the_file_has_at_least_sixty_cases_with_unique_ids(): void
    {
        $cases = self::vectors()['cases'];
        $ids = array_column($cases, 'id');

        $this->assertGreaterThanOrEqual(60, count($cases));
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    public function test_every_case_says_what_it_expects(): void
    {
        foreach (self::vectors()['cases'] as $case) {
            if ($case['valid']) {
                $this->assertArrayHasKey('normalised', $case, "case {$case['id']} is valid, so it must say what is stored");
            } else {
                $this->assertIsString($case['message'] ?? null, "case {$case['id']} is refused, so it must say the words");
            }
        }
    }

    public function test_every_field_type_has_a_valid_and_a_refused_case(): void
    {
        $seen = [];

        foreach (self::vectors()['cases'] as $case) {
            $seen[$case['def']['type']][$case['valid'] ? 'valid' : 'refused'] = true;
        }

        foreach (FieldType::all() as $type) {
            $this->assertArrayHasKey('valid', $seen[$type] ?? [], "no valid case for {$type}");
            $this->assertArrayHasKey('refused', $seen[$type] ?? [], "no refused case for {$type}");
        }
    }

    public function test_every_preset_has_a_valid_and_a_refused_case(): void
    {
        $seen = [];

        foreach (self::vectors()['cases'] as $case) {
            $preset = Presets::clean($case['def']['preset'] ?? null);

            // The phone and email TYPES are the same presets without a name.
            $preset ??= in_array($case['def']['type'], [FieldType::PHONE, FieldType::EMAIL], true) ? $case['def']['type'] : null;

            if ($preset !== null) {
                $seen[$preset][$case['valid'] ? 'valid' : 'refused'] = true;
            }
        }

        foreach (Presets::all() as $preset) {
            $this->assertArrayHasKey('valid', $seen[$preset] ?? [], "no valid case for the {$preset} preset");
            $this->assertArrayHasKey('refused', $seen[$preset] ?? [], "no refused case for the {$preset} preset");
        }
    }

    public function test_the_file_covers_active_and_inactive_choices_and_string_bounds(): void
    {
        $active = false;
        $inactive = false;
        $minimum = false;
        $maximum = false;

        foreach (self::vectors()['cases'] as $case) {
            foreach ($case['def']['options'] ?? [] as $option) {
                if (($option['active'] ?? true) === false) {
                    $inactive = true;
                } else {
                    $active = true;
                }
            }

            $minimum = $minimum || isset($case['def']['numberMin']);
            $maximum = $maximum || isset($case['def']['numberMax']);
        }

        $this->assertTrue($active && $inactive, 'choices that are on offer and choices that were taken away');
        $this->assertTrue($minimum && $maximum, 'both number bounds');
    }

    public function test_the_file_has_a_catastrophic_pattern_that_must_come_back_within_a_second(): void
    {
        $found = array_filter(
            self::vectors()['cases'],
            static fn (array $case): bool => ($case['def']['pattern'] ?? null) === '^(a+)+$' && ($case['maxMillis'] ?? null) === 1000 && $case['valid'] === false,
        );

        $this->assertNotSame([], $found);
    }

    /** @param array<string, mixed> $def */
    private static function definition(array $def): FieldDefinition
    {
        $options = [];

        foreach ($def['options'] ?? [] as $option) {
            $options[] = [
                'value' => (string) $option['value'],
                'label' => $option['label'] ?? (string) $option['value'],
                'active' => $option['active'] ?? true,
            ];
        }

        return FieldBuilder::definition([
            'type' => $def['type'],
            'options' => $options,
            'numberMin' => $def['numberMin'] ?? null,
            'numberMax' => $def['numberMax'] ?? null,
            'preset' => $def['preset'] ?? null,
            'pattern' => $def['pattern'] ?? null,
        ]);
    }

    /** An expansion object { prefix?, repeat, times, suffix? } becomes the long string it stands for; anything else is returned as it is. */
    private static function expand(mixed $value): mixed
    {
        if (is_array($value) && array_key_exists('repeat', $value)) {
            return ($value['prefix'] ?? '') . str_repeat($value['repeat'], $value['times']) . ($value['suffix'] ?? '');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/' . self::FILE), true, 512, JSON_THROW_ON_ERROR);
    }
}
