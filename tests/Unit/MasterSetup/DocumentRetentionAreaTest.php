<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\DocumentRetentionArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Services\Documents\DocumentRetention;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Keeping time of documents": what it is, how a payload is cleaned and checked (`{keep_days: 30..36500}` or nothing, no other key), how it is said in plain sentences, and the
 * preview, whose example is worked out by hand here.
 */
class DocumentRetentionAreaTest extends TestCase
{
    private const T = 10;

    private DocumentRetentionArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new DocumentRetentionArea();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, string> the messages by field, for a payload that must be refused */
    private function refused(array $payload): array
    {
        try {
            $this->area->normalise(self::T, $payload);
        } catch (PolicyException $e) {
            $this->assertSame('invalid', $e->reason);
            $this->assertSame(422, $e->status);
            $this->assertSame('Some of these settings need attention.', $e->getMessage());

            return $e->fields;
        }
        $this->fail('the payload was accepted: ' . json_encode($payload));
    }

    // ── what the area is ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_documents_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('documents.retention', $this->area->key());
        $this->assertSame('documents', $this->area->module());
        $this->assertSame('Keeping time of documents', $this->area->title());
        $this->assertSame('How many days a document is kept before it is marked for a person to look at. Nothing is deleted and nobody is told.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'one number for the whole organisation: not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets());
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_one_setting_with_readers_that_exist_so_the_area_is_whole_and_shown(): void
    {
        $settings = $this->area->settings();

        $this->assertCount(1, $settings);
        $setting = $settings[0];
        $this->assertSame('keep_days', $setting->key);
        $this->assertSame('Mark a document for review this many days after it was added', $setting->label);
        $this->assertSame('whole', $setting->type);
        $this->assertSame([30, 36500, 'days', null], [$setting->min, $setting->max, $setting->unit, $setting->default], 'no default: an empty box is no keeping time');
        $this->assertNotSame([], $setting->readers);
        $this->assertSame([], $this->area->missingReaders(), 'every reader the setting names exists');

        $registry = app(AreaRegistry::class);
        $this->assertArrayHasKey('documents.retention', $registry->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('documents', $registry->find('documents.retention')?->module());
    }

    public function test_the_readers_it_names_are_the_lookup_the_rows_and_every_list_that_returns_a_document(): void
    {
        $readers = $this->area->settings()[0]->readers;

        foreach ([
            'App\Services\Documents\DocumentRetention::keepDaysFor',
            'App\Services\Documents\DocumentRetention::marked',
            'App\Services\Documents\DocumentRetention::overBeforeFor',
            'App\Http\Controllers\Documents\DocumentLibraryController::mine',
            'App\Http\Controllers\Documents\DocumentLibraryController::forEmployee',
            'App\Http\Controllers\Documents\DocumentLibraryController::show',
            'App\Http\Controllers\Documents\DocumentLibraryController::recent',
            'App\Http\Controllers\Documents\DocumentLibraryController::search',
            'App\Services\Documents\Search\DocumentSearchService::search',
            'App\Http\Controllers\Documents\MyDepartmentDocumentsController::index',
            'App\Http\Controllers\Documents\MyDepartmentDocumentsController::folderIndex',
            'App\Http\Controllers\Documents\DocumentStarController::starred',
            'App\Http\Controllers\Documents\DocumentFolderController::index',
        ] as $reader) {
            $this->assertContains($reader, $readers);
        }
        $this->assertCount(13, $readers);
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_number_is_stored_as_a_whole_number(): void
    {
        $this->assertSame(['keep_days' => 365], $this->area->normalise(self::T, ['keep_days' => 365]));
        $this->assertSame(['keep_days' => 365], $this->area->normalise(self::T, ['keep_days' => '365']));
        $this->assertSame(['keep_days' => 365], $this->area->normalise(self::T, ['keep_days' => ' 365 ']));
        $this->assertSame(['keep_days' => 365], $this->area->normalise(self::T, ['keep_days' => 365.0]));
    }

    /** @return array<string, array{0: mixed, 1: bool}> given, accepted */
    public static function boundaries(): array
    {
        return [
            '29 is refused' => [29, false],
            '30 is the fewest and is accepted' => [30, true],
            '31 is accepted' => [31, true],
            '36499 is accepted' => [36499, true],
            '36500 is the most and is accepted' => [36500, true],
            '36501 is refused' => [36501, false],
            'zero is refused (an empty box is how to say no keeping time)' => [0, false],
            'a negative number is refused' => [-30, false],
            'a fraction is refused' => [365.5, false],
            'text with a unit is refused' => ['365 days', false],
            'a word is refused' => ['a year', false],
            'a yes is refused' => [true, false],
            'a no is refused' => [false, false],
            'a list is refused' => [[365], false],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_the_number_is_a_whole_number_of_days_from_30_to_36500(mixed $given, bool $accepted): void
    {
        if ($accepted) {
            $this->assertSame(['keep_days' => (int) $given], $this->area->normalise(self::T, ['keep_days' => $given]));

            return;
        }

        $fields = $this->refused(['keep_days' => $given]);
        $this->assertSame(['keep_days'], array_keys($fields), 'the sentence is next to the box');
        $this->assertSame('Enter a whole number of days from 30 to 36500, or leave the box empty for no keeping time.', $fields['keep_days']);
    }

    public function test_an_empty_box_is_no_keeping_time_and_nothing_is_stored_for_it(): void
    {
        $this->assertSame([], $this->area->normalise(self::T, ['keep_days' => null]), 'a null is accepted and not stored');
        $this->assertSame([], $this->area->normalise(self::T, []), 'a missing key is the same');
        $this->assertSame([], $this->area->normalise(self::T, ['keep_days' => '']), 'an empty box typed in is the same');
        $this->assertSame([], $this->area->normalise(self::T, ['keep_days' => '   ']));
        $this->assertSame('[]', json_encode($this->area->normalise(self::T, ['keep_days' => null])), 'what is stored holds no key at all');
    }

    public function test_another_key_is_refused_next_to_its_own_name_and_does_not_hide_a_wrong_number(): void
    {
        $fields = $this->refused(['keep_days' => 10, 'delete_after' => 30, 'notify' => true]);

        $names = array_keys($fields);
        sort($names);
        $this->assertSame(['delete_after', 'keep_days', 'notify'], $names, 'each wrong thing is named once, next to its own name');
        $this->assertSame('This is not a setting of the keeping time of documents.', $fields['delete_after']);
        $this->assertSame('This is not a setting of the keeping time of documents.', $fields['notify']);
        $this->assertSame('Enter a whole number of days from 30 to 36500, or leave the box empty for no keeping time.', $fields['keep_days']);

        $alone = $this->refused(['keep_days' => 365, 'purge' => 1]);
        $this->assertSame(['purge'], array_keys($alone), 'a good number next to a bad key is only one mistake');
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_number_is_said_in_one_plain_sentence(): void
    {
        $this->assertSame(
            [[
                'key' => 'keep',
                'label' => 'Keeping time',
                'sentence' => 'A document is marked for review 365 days after it was added to the library. Nothing is deleted and nobody is told.',
                'short' => 'Marked after 365 days',
            ]],
            $this->area->sentences(self::T, ['keep_days' => 365]),
        );
    }

    public function test_no_number_is_said_as_no_keeping_time(): void
    {
        $expected = [['key' => 'keep', 'label' => 'Keeping time', 'sentence' => 'No keeping time is set, so no document is marked.', 'short' => 'No keeping time']];

        $this->assertSame($expected, $this->area->sentences(self::T, []));
        $this->assertSame($expected, $this->area->sentences(self::T, ['keep_days' => null]));
        $this->assertSame($expected, $this->area->sentences(self::T, ['keep_days' => 5]), 'a stored number that is not a keeping time says nothing is marked');
    }

    public function test_no_sentence_or_message_uses_a_word_a_person_does_not_say(): void
    {
        $text = [$this->area->title(), $this->area->purpose(), $this->area->settings()[0]->label, (string) $this->area->settings()[0]->help];
        foreach ([['keep_days' => 365], []] as $payload) {
            foreach ($this->area->sentences(self::T, $payload) as $sentence) {
                $text[] = $sentence['label'] . ' ' . $sentence['sentence'] . ' ' . $sentence['short'];
            }
        }
        $text[] = $this->area->preview(self::T, ['keep_days' => 365], ['as_of' => '2027-01-01'])['examples'][0]['sentence'];
        $text[] = $this->refused(['keep_days' => 3])['keep_days'];

        foreach ($text as $words) {
            $this->assertDoesNotMatchRegularExpression('/\b(payload|json|null|tenant|scope|version|endpoint|column|migration|resolver)\b/i', $words);
        }
    }

    // ── the preview: the same arithmetic the library uses ────────────────────────────────────────────────────────────────────────

    public function test_the_example_is_a_document_added_on_the_day_asked_about(): void
    {
        $preview = $this->area->preview(self::T, ['keep_days' => 365], ['as_of' => '2027-01-01']);

        $this->assertSame('2027-01-01', $preview['as_of']);
        $this->assertTrue($preview['typical']);
        $this->assertNull($preview['person']);
        $this->assertSame(365, $preview['keep_days']);
        $this->assertSame([[
            'added' => '2027-01-01',
            'keep_until' => '2028-01-01',
            'marked_from' => '2028-01-02',
            'sentence' => 'A document added on 1 Jan 2027 is kept until 1 Jan 2028 and marked from 2 Jan 2028.',
        ]], $preview['examples']);
    }

    public function test_the_example_is_worked_out_by_the_reader_the_library_uses(): void
    {
        foreach ([[30, '2027-01-31'], [365, '2028-01-01'], [366, '2028-01-02'], [36500, '2126-12-08']] as [$days, $due]) {
            $example = $this->area->preview(self::T, ['keep_days' => $days], ['as_of' => '2027-01-01'])['examples'][0];

            $this->assertSame($due, $example['keep_until']);
            $this->assertSame(DocumentRetention::dueOn('2027-01-01', $days), $example['keep_until']);
            $this->assertFalse(DocumentRetention::isOver('2027-01-01', $days, $example['keep_until']), 'the last day it is kept is not marked');
            $this->assertTrue(DocumentRetention::isOver('2027-01-01', $days, $example['marked_from']), 'the day it is marked from is over');
        }
    }

    public function test_the_example_goes_across_a_leap_day_and_a_month_end(): void
    {
        $this->assertSame(
            'A document added on 31 Jan 2027 is kept until 2 Mar 2027 and marked from 3 Mar 2027.',
            $this->area->preview(self::T, ['keep_days' => 30], ['as_of' => '2027-01-31'])['examples'][0]['sentence'],
        );
        $this->assertSame(
            'A document added on 1 Mar 2023 is kept until 29 Feb 2024 and marked from 1 Mar 2024.',
            $this->area->preview(self::T, ['keep_days' => 365], ['as_of' => '2023-03-01'])['examples'][0]['sentence'],
        );
    }

    public function test_without_a_number_there_is_no_example(): void
    {
        $preview = $this->area->preview(self::T, [], ['as_of' => '2027-01-01']);

        $this->assertNull($preview['keep_days']);
        $this->assertSame([], $preview['examples']);
        $this->assertSame('2027-01-01', $preview['as_of']);
    }

    public function test_the_day_asked_about_is_today_on_the_organisations_calendar_unless_it_is_a_real_day(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-06-30 22:00:00', 'UTC'));   // already 1 July in Kolkata

        $this->assertSame('2027-07-01', $this->area->preview(self::T, ['keep_days' => 365], [])['as_of']);
        $this->assertSame('2027-07-01', $this->area->preview(self::T, ['keep_days' => 365], ['as_of' => 'tomorrow'])['as_of']);
        $this->assertSame('2027-07-01', $this->area->preview(self::T, ['keep_days' => 365], ['as_of' => '2027-02-30'])['as_of']);
        $this->assertSame('2027-07-01', $this->area->preview(self::T, ['keep_days' => 365], ['as_of' => ['2027-01-01']])['as_of']);
    }

    public function test_a_day_beyond_any_calendar_a_person_works_in_gives_no_example_and_no_error(): void
    {
        $preview = $this->area->preview(self::T, ['keep_days' => 36500], ['as_of' => '9999-12-31']);

        $this->assertSame([], $preview['examples']);
        $this->assertSame(36500, $preview['keep_days']);
    }
}
