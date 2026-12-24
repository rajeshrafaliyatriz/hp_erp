<?php

namespace Tests\Feature\OrgProfile;

use App\Domain\OrgProfile\AddressPlaces;
use App\Domain\OrgProfile\RegisteredAddressParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * THE OLD REGISTERED ADDRESS READ BACK INTO ITS PARTS, with a plain-array stand-in for the geo master (no database, no files: the parser is pure).
 *
 * The first case is the screenshot that started this: an address with no second line was split by position, so "Adajan Patiya" became the City, "Surat" the State and "Gujarat" the
 * Postal code. Here the same text must come out as City Surat, State Gujarat, and nothing in the Postal code.
 */
class RegisteredAddressParserTest extends TestCase
{
    private function places(bool $ready = true): AddressPlaces
    {
        return new class($ready) implements AddressPlaces
        {
            /** @var array<string, string> */
            private array $countries = ['india' => 'IN', 'in' => 'IN', 'united kingdom' => 'GB', 'uk' => 'GB'];

            /** @var array<string, array<string, string>> */
            private array $states = [
                'IN' => ['gujarat' => 'Gujarat', 'gj' => 'Gujarat', 'maharashtra' => 'Maharashtra', 'delhi' => 'Delhi', 'odisha' => 'Odisha', 'orissa' => 'Odisha'],
                'GB' => ['england' => 'England'],
            ];

            /** @var array<string, array<string, array<string, string>>> */
            private array $cities = [
                'IN' => [
                    'Gujarat' => ['surat' => 'Surat', 'ahmedabad' => 'Ahmedabad', 'vadodara' => 'Vadodara'],
                    'Maharashtra' => ['mumbai' => 'Mumbai', 'pune' => 'Pune'],
                    'Delhi' => ['delhi' => 'Delhi'],
                ],
                'GB' => ['England' => ['london' => 'London']],
            ];

            public function __construct(private readonly bool $ready) {}

            public function ready(): bool
            {
                return $this->ready;
            }

            public function country(string $text): ?string
            {
                return $this->countries[mb_strtolower(trim($text))] ?? null;
            }

            public function state(string $text, string $country): ?string
            {
                return $this->states[$country][mb_strtolower(trim($text))] ?? null;
            }

            public function city(string $text, string $state, string $country): ?string
            {
                return $this->cities[$country][$state][mb_strtolower(trim($text))] ?? null;
            }
        };
    }

    /** @return array{line1: ?string, line2: ?string, city: ?string, state: ?string, postal_code: ?string, country_code: ?string} */
    private function parse(?string $address, bool $ready = true): array
    {
        $parts = (new RegisteredAddressParser($this->places($ready)))->parse($address);
        unset($parts['confident']);

        return $parts;
    }

    /** @return array<string, array{0: string, 1: array<string, ?string>}> */
    public static function addresses(): array
    {
        return [
            // The screenshot: no second line, locality "Adajan Patiya", city Surat, state Gujarat. By position this was City / State / Postal code.
            'the screenshot: Adajan Patiya, Surat, Gujarat' => [
                'Shop 4, Sunrise Complex, Adajan Patiya, Surat, Gujarat',
                ['line1' => 'Shop 4, Sunrise Complex', 'line2' => 'Adajan Patiya', 'city' => 'Surat', 'state' => 'Gujarat', 'postal_code' => null, 'country_code' => 'IN'],
            ],
            // What the old screen wrote when every box was filled.
            'every box filled' => [
                'Plot 12, Ring Road, Surat, Gujarat, 395009, India',
                ['line1' => 'Plot 12', 'line2' => 'Ring Road', 'city' => 'Surat', 'state' => 'Gujarat', 'postal_code' => '395009', 'country_code' => 'IN'],
            ],
            // No second line and no country.
            'no line 2, no country' => [
                '12 Ring Road, Ahmedabad, Gujarat, 380009',
                ['line1' => '12 Ring Road', 'line2' => null, 'city' => 'Ahmedabad', 'state' => 'Gujarat', 'postal_code' => '380009', 'country_code' => 'IN'],
            ],
            // The postal code at the end of the state's own piece.
            'postal code glued to the state' => [
                'Navrangpura, Ahmedabad, Gujarat 380009',
                ['line1' => 'Navrangpura', 'line2' => null, 'city' => 'Ahmedabad', 'state' => 'Gujarat', 'postal_code' => '380009', 'country_code' => 'IN'],
            ],
            // The city was left empty: the piece before the state is not a city the master knows, so it stays in the address and nothing is invented.
            'city left empty' => [
                'Plot 12, Ring Road, Gujarat, 395009, India',
                ['line1' => 'Plot 12', 'line2' => 'Ring Road', 'city' => null, 'state' => 'Gujarat', 'postal_code' => '395009', 'country_code' => 'IN'],
            ],
            'case, spacing and short state code' => [
                '  12 ring road ,  SURAT ,gj ,395009 ',
                ['line1' => '12 ring road', 'line2' => null, 'city' => 'Surat', 'state' => 'Gujarat', 'postal_code' => '395009', 'country_code' => 'IN'],
            ],
            'another spelling of a state' => [
                'Plot 5, Orissa',
                ['line1' => 'Plot 5', 'line2' => null, 'city' => null, 'state' => 'Odisha', 'postal_code' => null, 'country_code' => 'IN'],
            ],
            'line breaks as separators' => [
                "Plot 12\nAdajan\nSurat\nGujarat",
                ['line1' => 'Plot 12', 'line2' => 'Adajan', 'city' => 'Surat', 'state' => 'Gujarat', 'postal_code' => null, 'country_code' => 'IN'],
            ],
            'a dash between the city and its postal code' => [
                'Adajan, Surat - 395009, Gujarat',
                ['line1' => 'Adajan', 'line2' => null, 'city' => 'Surat', 'state' => 'Gujarat', 'postal_code' => '395009', 'country_code' => 'IN'],
            ],
            'a city and a state with the same name' => [
                'Connaught Place, Delhi, Delhi, 110001',
                ['line1' => 'Connaught Place', 'line2' => null, 'city' => 'Delhi', 'state' => 'Delhi', 'postal_code' => '110001', 'country_code' => 'IN'],
            ],
            'a state name inside an address line is not the state' => [
                'Opp. Gujarat Gas, Adajan, Surat, Gujarat, 395009',
                ['line1' => 'Opp. Gujarat Gas', 'line2' => 'Adajan', 'city' => 'Surat', 'state' => 'Gujarat', 'postal_code' => '395009', 'country_code' => 'IN'],
            ],
            'only a state' => [
                'Gujarat',
                ['line1' => null, 'line2' => null, 'city' => null, 'state' => 'Gujarat', 'postal_code' => null, 'country_code' => 'IN'],
            ],
            'another country whose places the master knows' => [
                '10 High Street, London, England, SW1A 2AA, United Kingdom',
                ['line1' => '10 High Street', 'line2' => null, 'city' => 'London', 'state' => 'England', 'postal_code' => 'SW1A 2AA', 'country_code' => 'GB'],
            ],
        ];
    }

    /** @param  array<string, ?string>  $expected */
    #[DataProvider('addresses')]
    public function test_an_old_address_is_read_into_its_parts(string $address, array $expected): void
    {
        $this->assertSame($expected, $this->parse($address));
    }

    /** @return array<string, array{0: string}> */
    public static function notSure(): array
    {
        return [
            'no state at all' => ['Near Station Road, Somewhere'],
            'a place the master does not know' => ['12 Ring Road, Surat, Atlantis'],
            'something after the state that is not a country or a postal code' => ['Surat, Gujarat, Near the post office'],
            'one run of words, no commas' => ['Plot 5 Adajan Surat Gujarat 395009'],
            'a city but no state' => ['Navrangpura, Ahmedabad - 380009'],
            'a country but no state' => ['Dubai Silicon Oasis, India'],
            'the country of the state does not match' => ['Surat, Gujarat, 395009, United Kingdom'],
        ];
    }

    #[DataProvider('notSure')]
    public function test_when_it_is_not_sure_the_whole_text_is_line_one_and_nothing_else_is_filled(string $address): void
    {
        $this->assertSame(
            ['line1' => $address, 'line2' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'country_code' => null],
            $this->parse($address)
        );
    }

    public function test_without_a_geo_master_nothing_can_be_confirmed_so_nothing_is_split(): void
    {
        $this->assertSame(
            ['line1' => 'Plot 12, Ring Road, Surat, Gujarat, 395009, India', 'line2' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'country_code' => null],
            $this->parse('Plot 12, Ring Road, Surat, Gujarat, 395009, India', ready: false)
        );
    }

    public function test_an_empty_address_is_six_nulls(): void
    {
        $empty = ['line1' => null, 'line2' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'country_code' => null];

        foreach ([null, '', '   ', "\n"] as $address) {
            $this->assertSame($empty, $this->parse($address));
        }
    }

    public function test_the_confidence_flag_says_which_answer_this_was(): void
    {
        $parser = new RegisteredAddressParser($this->places());

        $this->assertTrue($parser->parse('Plot 12, Surat, Gujarat')['confident']);
        $this->assertFalse($parser->parse('Plot 12, Somewhere')['confident']);
    }

    public function test_the_parts_always_hold_every_word_of_the_text(): void
    {
        // Nothing is lost: the words of the parts, in order, are the words of the text (only the separators and the country's code differ).
        foreach (array_column(self::addresses(), 0) as $address) {
            $parts = $this->parse($address);
            $kept = implode(' ', array_filter([$parts['line1'], $parts['line2'], $parts['city'], $parts['state'], $parts['postal_code']]));
            $original = implode(' ', array_filter(array_map('trim', preg_split('/[,\n]+|\s-\s/', $address))));

            foreach (preg_split('/\s+/', preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $original)) as $word) {
                if ($word === '' || in_array(mb_strtolower($word), ['india', 'united', 'kingdom', 'gj', 'orissa'], true)) {
                    continue;   // the country is kept as a code, and a short code or old spelling of a state is kept as the state's name
                }
                $this->assertStringContainsStringIgnoringCase($word, $kept, "'{$word}' of '{$address}' went missing");
            }
        }
    }
}
