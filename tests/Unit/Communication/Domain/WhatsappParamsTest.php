<?php

namespace Tests\Unit\Communication\Domain;

use App\Domain\Communication\Template\WhatsappParams;
use PHPUnit\Framework\TestCase;

class WhatsappParamsTest extends TestCase
{
    private const BODY = 'Hi {{1}}, your {{2}} is ready on {{3}}';

    public function test_values_come_back_in_the_order_of_the_listed_keys_not_of_the_payload(): void
    {
        $payload = ['date' => '15 Dec', 'extra' => 'unused', 'name' => 'Asha', 'item' => 'report'];

        $this->assertSame(
            ['params' => ['Asha', 'report', '15 Dec'], 'missing' => []],
            WhatsappParams::map(self::BODY, 'name, item ,date', $payload)
        );
    }

    public function test_a_missing_or_empty_value_is_an_empty_param_and_its_key_is_named(): void
    {
        $this->assertSame(
            ['params' => ['Asha', '', ''], 'missing' => ['item', 'date']],
            WhatsappParams::map(self::BODY, 'name,item,date', ['name' => 'Asha', 'date' => null])
        );

        // a list, an empty text and a text of only spaces are all "nothing"; the number 0 is a value
        $this->assertSame(
            ['params' => ['', '', '', '0'], 'missing' => ['a', 'b', 'c']],
            WhatsappParams::map('{{1}}{{2}}{{3}}{{4}}', 'a,b,c,d', ['a' => ['x'], 'b' => '', 'c' => "  \n ", 'd' => 0])
        );
    }

    public function test_a_value_is_cut_down_to_one_line(): void
    {
        $this->assertSame(
            ['params' => ['first second third'], 'missing' => []],
            WhatsappParams::map('{{1}}', 'v', ['v' => "first\nsecond\t\tthird  "])
        );
    }

    public function test_the_highest_numbered_blank_is_the_count(): void
    {
        $this->assertSame(3, WhatsappParams::positionalCount(self::BODY));
        $this->assertSame(3, WhatsappParams::positionalCount('{{3}} then {{1}}'));
        $this->assertSame(0, WhatsappParams::positionalCount('No blanks, only {payload.name} and {single} braces'));
    }

    public function test_a_list_that_does_not_fit_the_blanks_is_reported_and_never_sent_short_or_long(): void
    {
        // check(): what the template screen tells a person
        $this->assertSame([], WhatsappParams::check(self::BODY, 'name,item,date'));
        $this->assertSame([], WhatsappParams::check('No blanks at all', ''));

        $tooFew = WhatsappParams::check('Hi {{1}} {{2}}', 'name');
        $this->assertCount(1, $tooFew);
        $this->assertStringContainsString('2 numbered blanks but 1 variable name is listed', $tooFew[0]);

        $tooMany = WhatsappParams::check('Hi {{1}}', 'a,b');
        $this->assertCount(1, $tooMany);
        $this->assertStringContainsString('1 numbered blank but 2 variable names are listed', $tooMany[0]);

        $skipped = WhatsappParams::check('{{1}} and {{3}}', 'a,b,c');
        $this->assertCount(1, $skipped);
        $this->assertStringContainsString('{{1}}, {{3}}', $skipped[0]);

        // map(): always exactly one value per blank, so WhatsApp never receives too few or too many
        $this->assertSame(
            ['params' => ['Asha', ''], 'missing' => ['{{2}}']],
            WhatsappParams::map('Hi {{1}} {{2}}', 'name', ['name' => 'Asha'])
        );
        $this->assertSame(
            ['params' => ['1'], 'missing' => []],
            WhatsappParams::map('Hi {{1}}', 'a,b', ['a' => '1', 'b' => '2'])
        );
    }
}
