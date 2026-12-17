<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\Presets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The ready-made formats, asked directly (the validator vectors ask them through a field). */
final class PresetsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function values(): array
    {
        return [
            'phone: plain digits' => [Presets::PHONE, '9876543210', true],
            'phone: leading plus and spaces' => [Presets::PHONE, '+91 98765 43210', true],
            'phone: brackets and dash' => [Presets::PHONE, '(022) 2345-6789', true],
            'phone: seven characters' => [Presets::PHONE, '1234567', true],
            'phone: fifteen digits is the maximum' => [Presets::PHONE, '+111111111111111', true],
            'phone: six digits' => [Presets::PHONE, '123456', false],
            'phone: sixteen digits' => [Presets::PHONE, '+1111111111111111', false],
            'phone: punctuation without a digit' => [Presets::PHONE, '---------', false],
            'phone: a letter' => [Presets::PHONE, '98765x3210', false],
            'phone: plus not at the front' => [Presets::PHONE, '9876+543210', false],
            'phone: two pluses' => [Presets::PHONE, '++9876543210', false],
            'phone: a dot' => [Presets::PHONE, '98765.43210', false],
            'phone: a tab' => [Presets::PHONE, "98765\t43210", false],
            'phone: a line break at the end' => [Presets::PHONE, "9876543210\n", false],
            'email: plain' => [Presets::EMAIL, 'a@b.co', true],
            'email: no at' => [Presets::EMAIL, 'ab.co', false],
            'email: no domain dot' => [Presets::EMAIL, 'a@b', false],
            'pincode: six digits' => [Presets::PINCODE, '380001', true],
            'pincode: starts with a zero is still six digits' => [Presets::PINCODE, '012345', true],
            'pincode: five digits' => [Presets::PINCODE, '38000', false],
            'pincode: seven digits' => [Presets::PINCODE, '3800012', false],
            'pincode: a line break at the end' => [Presets::PINCODE, "380001\n", false],
            'pan: ten characters' => [Presets::PAN, 'ABCDE1234F', true],
            'pan: lower case' => [Presets::PAN, 'abcde1234f', false],
            'pan: a line break at the end' => [Presets::PAN, "ABCDE1234F\n", false],
            'pan: eleven characters' => [Presets::PAN, 'ABCDE1234FG', false],
        ];
    }

    #[DataProvider('values')]
    public function test_a_value_follows_the_preset_or_it_does_not(string $preset, string $value, bool $expected): void
    {
        $this->assertSame($expected, Presets::matches($preset, $value));
    }

    public function test_the_four_presets_are_exactly_these(): void
    {
        $this->assertSame(['phone', 'email', 'pincode', 'pan'], Presets::all());
    }

    public function test_an_unknown_preset_matches_nothing_and_says_something_plain(): void
    {
        $this->assertFalse(Presets::matches('aadhaar', '123456789012'));
        $this->assertFalse(Presets::matches('', 'anything'));
        $this->assertSame('Does not match the required format.', Presets::message('aadhaar'));
    }

    public function test_a_preset_name_is_read_without_case_or_stray_spaces(): void
    {
        $this->assertSame('pincode', Presets::clean('  PinCode '));
        $this->assertNull(Presets::clean('   '));
        $this->assertNull(Presets::clean(null));
        $this->assertTrue(Presets::isKnown(' PAN '));
        $this->assertFalse(Presets::isKnown(null));
        $this->assertFalse(Presets::isKnown(''));
        $this->assertTrue(Presets::matches(' PAN ', 'ABCDE1234F'));
    }

    public function test_every_preset_has_its_own_message_ending_in_a_full_stop(): void
    {
        $messages = [];

        foreach (Presets::all() as $preset) {
            $messages[$preset] = Presets::message($preset);
            $this->assertStringEndsWith('.', $messages[$preset]);
            $this->assertNotSame('Does not match the required format.', $messages[$preset], "{$preset} deserves its own words");
        }

        $this->assertCount(4, array_unique($messages));
    }
}
