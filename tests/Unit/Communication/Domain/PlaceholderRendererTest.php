<?php

namespace Tests\Unit\Communication\Domain;

use App\Domain\Communication\Template\PlaceholderRenderer;
use App\Services\Notifications\NotificationComposer;
use App\Services\Notifications\TerminologyService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The renderer is a copy of what NotificationComposer does, so the strongest test is the original: every row of the golden table is rendered by the new class AND by the
 * real TerminologyService::apply() followed by the real NotificationComposer::substitutePayload() (both pure; the composer's database read is never reached), and the
 * two must agree. The expected text in each row is also written out by hand, so the table says what the words are even if both classes were wrong the same way.
 */
class PlaceholderRendererTest extends TestCase
{
    /** In the shape TerminologyService::map() returns, which the renderer takes as it is. */
    private const TERMS = [
        'employee' => ['singular' => 'Teacher', 'plural' => 'Teachers'],
        'department' => ['singular' => 'Faculty', 'plural' => 'Faculties'],
    ];

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> text, payload, expected */
    public static function golden(): array
    {
        $dash = "\u{2014}";

        return [
            'a term, singular and plural' => ['{term:employee} list for {term:department|plural}', [], 'Teacher list for Faculties'],
            'a term nobody defined renders as its key' => ['Ask the {term:registrar}', [], 'Ask the registrar'],
            'a term is case-insensitive in its key and its plural marker' => ['{TERM:Employee|PLURAL}', [], 'Teachers'],
            'payload values' => ['Hi {payload.name}, {payload.days} days', ['name' => 'Asha', 'days' => 3], 'Hi Asha, 3 days'],
            'a missing key is an em dash' => ['Reason given: {payload.approve_remarks}', [], "Reason given: {$dash}"],
            'empty text, null and a list are dashes' => ['{payload.a}|{payload.b}|{payload.c}', ['a' => '', 'b' => null, 'c' => ['x']], "{$dash}|{$dash}|{$dash}"],
            'zero is a value and false is nothing, as the composer casts them' => ['[{payload.n}][{payload.f}]', ['n' => 0, 'f' => false], '[0][]'],
            'a payload value that looks like a term is not expanded: data goes in last' => ['{payload.title}', ['title' => '{term:employee}'], '{term:employee}'],
            'a payload value that looks like a payload placeholder is not expanded either' => ['{payload.title}', ['title' => '{payload.name}', 'name' => 'X'], '{payload.name}'],
            'nested braces fill the inner one once and stop' => ['{payload.{payload.k}}', ['k' => 'name', 'name' => 'Asha'], '{payload.name}'],
            'an action path' => ['/capability/gap?employee={payload.entity_id}&by={payload.actor_id}', ['entity_id' => 42, 'actor_id' => 7], '/capability/gap?employee=42&by=7'],
            'payload keys are case-sensitive' => ['{payload.Name}', ['name' => 'Asha'], $dash],
            'a key with a dash is not a placeholder' => ['{payload.first-name}', ['first-name' => 'x'], '{payload.first-name}'],
            'ordinary braces are left alone' => ['Use {braces} freely', [], 'Use {braces} freely'],
            'both passes in one text' => ['{term:employee} {payload.name} left {term:department}', ['name' => 'Asha'], 'Teacher Asha left Faculty'],
        ];
    }

    #[DataProvider('golden')]
    public function test_it_renders_the_golden_table(string $text, array $payload, string $expected): void
    {
        $this->assertSame($expected, (new PlaceholderRenderer(self::TERMS))->render($text, $payload));
    }

    #[DataProvider('golden')]
    public function test_it_renders_exactly_what_the_notification_composer_renders(string $text, array $payload, string $expected): void
    {
        $service = new TerminologyService();
        $composer = new NotificationComposer($service);
        $fill = new ReflectionMethod($composer, 'substitutePayload');

        $original = $fill->invoke($composer, $service->apply($text, self::TERMS), $payload);

        $this->assertSame($original, (new PlaceholderRenderer(self::TERMS))->render($text, $payload));
    }

    public function test_terms_may_also_be_plain_text_or_one_and_other(): void
    {
        $renderer = new PlaceholderRenderer(['employee' => ['one' => 'Pupil', 'other' => 'Pupils'], 'school' => 'Academy']);

        // a plain text has one form only: asking for its plural gives the key, the composer's "wrong in a way a person notices"
        $this->assertSame('Pupil Pupils Academy school', $renderer->render('{term:employee} {term:employee|plural} {term:school} {term:school|plural}', []));
    }

    public function test_variablesIn_lists_each_payload_key_once_in_order_of_first_use(): void
    {
        $renderer = new PlaceholderRenderer(self::TERMS);

        $this->assertSame(['name', 'days'], $renderer->variablesIn('Hi {payload.name}, {payload.days} days, {payload.name} again, {term:employee}'));
        $this->assertSame([], $renderer->variablesIn('Nothing to fill in {term:employee} {braces}'));
    }

    public function test_validate_accepts_a_clean_template(): void
    {
        $renderer = new PlaceholderRenderer();

        $this->assertSame([], $renderer->validate('Hi {payload.name}, {TERM:employee|plural} {payload.name}', ['name']));
        $this->assertSame([], $renderer->validate('Plain words, no blanks.', []));
    }

    public function test_validate_names_a_variable_the_message_does_not_have(): void
    {
        $renderer = new PlaceholderRenderer();

        $problems = $renderer->validate('{payload.nope} and {payload.nope}', ['name', 'days']);
        $this->assertCount(1, $problems, 'the same blank is reported once');
        $this->assertStringContainsString("'{payload.nope}'", $problems[0]);
        $this->assertStringContainsString('name, days', $problems[0]);

        $this->assertStringContainsString('has no variables', $renderer->validate('{payload.x}', [])[0]);
    }

    public function test_validate_refuses_other_placeholders_stray_braces_and_anything_that_could_run(): void
    {
        $renderer = new PlaceholderRenderer();

        $other = $renderer->validate('Hi {name}', ['name']);
        $this->assertCount(1, $other);
        $this->assertStringContainsString("'{name}'", $other[0]);

        $stray = $renderer->validate('Hi {payload.name', ['name']);
        $this->assertCount(1, $stray);
        $this->assertStringContainsString('on its own', $stray[0]);

        // each of these is ONE problem naming the sequence (the inner braces of {{1}} and {% %} are not reported a second time)
        foreach (['<?php echo 1; ?>' => '<?php', '<?= $x ?>' => '<?=', 'Hello {{1}}' => '{{', '{% if x %}' => '{%'] as $text => $sequence) {
            $problems = $renderer->validate($text, ['name']);
            $this->assertCount(1, $problems, $text);
            $this->assertStringContainsString("'{$sequence}'", $problems[0]);
        }
    }
}
