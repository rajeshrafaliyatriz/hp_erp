<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoPlace;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * GeoResolver: text (or ids) in, a place out - on the hand-made catalogue of tests/Fixtures/geo. Every rule of the class docblock has a case here; each was also checked by mutation
 * (a guess for an ambiguous city, an id overwritten, the alias table ignored, a city looked up outside its state): the test goes red.
 */
class GeoResolverTest extends TestCase
{
    use BuildsGeoWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGeoWorld();
    }

    private function r(array $hints, ?string $default = null): GeoPlace
    {
        return $this->geoResolver()->resolve($hints, $default);
    }

    public function test_a_state_box_resolves_the_state_by_name_and_leaves_the_city_empty(): void
    {
        $p = $this->r(['state' => 'Gujarat']);

        $this->assertSame($this->stateId('GJ'), $p->stateId);
        $this->assertNull($p->cityId);
        $this->assertSame('IN', $p->countryCode);
        $this->assertSame('text', $p->source);
        $this->assertSame('Gujarat', $p->label());
    }

    public function test_a_location_with_city_and_state_resolves_both_and_the_city_belongs_to_the_state(): void
    {
        $p = $this->r(['location' => 'Ahmedabad, Gujarat']);

        $this->assertSame($this->stateId('GJ'), $p->stateId);
        $this->assertSame($this->cityId('Ahmedabad', 'GJ'), $p->cityId);
        $this->assertSame('Ahmedabad, Gujarat', $p->label());
    }

    public function test_a_pin_code_is_kept_as_the_postal_code_and_never_decides_the_state(): void
    {
        $p = $this->r(['location' => 'Gujarat - 380060']);
        $this->assertSame($this->stateId('GJ'), $p->stateId);
        $this->assertSame('380060', $p->postalCode);

        $onlyPin = $this->r(['location' => '380060']);
        $this->assertTrue($onlyPin->isEmpty());
        $this->assertSame('380060', $onlyPin->postalCode);

        $dash = $this->r(['state' => 'Gujarat – 380060']);   // an en dash, as it arrives from the web
        $this->assertSame($this->stateId('GJ'), $dash->stateId);
        $this->assertSame('380060', $dash->postalCode);
    }

    public function test_other_spellings_resolve_through_the_alias_table_and_say_so(): void
    {
        $odisha = $this->r(['state' => 'Orissa']);
        $this->assertSame($this->stateId('OR'), $odisha->stateId);
        $this->assertSame('alias', $odisha->source);

        $bangalore = $this->r(['city' => 'Bangalore'], 'IN');
        $this->assertSame($this->cityId('Bengaluru', 'KA'), $bangalore->cityId);
        $this->assertSame($this->stateId('KA'), $bangalore->stateId);
        $this->assertSame('alias', $bangalore->source);

        $kashmir = $this->r(['state' => 'Jammu & Kashmir']);   // "&" is read as "and"
        $this->assertSame($this->stateId('JK'), $kashmir->stateId);
    }

    public function test_a_city_name_two_states_share_is_never_guessed(): void
    {
        $alone = $this->r(['location' => 'Aurangabad'], 'IN');
        $this->assertTrue($alone->isEmpty(), 'Aurangabad is in Bihar and in Maharashtra: no guess');
        $this->assertSame('IN', $alone->countryCode);

        $mh = $this->r(['location' => 'Aurangabad, Maharashtra']);
        $this->assertSame($this->cityId('Aurangabad', 'MH'), $mh->cityId);
        $this->assertSame($this->stateId('MH'), $mh->stateId);

        $br = $this->r(['city' => 'Aurangabad', 'state' => 'Bihar']);
        $this->assertSame($this->cityId('Aurangabad', 'BR'), $br->cityId);
    }

    public function test_a_lone_city_is_read_only_against_a_country_the_caller_or_the_text_named(): void
    {
        $this->assertTrue($this->r(['location' => 'Ahmedabad'])->isEmpty(), 'no country anywhere: it could be any Ahmedabad');
        $this->assertSame($this->cityId('Ahmedabad', 'GJ'), $this->r(['location' => 'Ahmedabad'], 'IN')->cityId, 'the signals flow names India as its default');
        $this->assertSame($this->cityId('Ahmedabad', 'GJ'), $this->r(['location' => 'Ahmedabad', 'country' => 'India'])->cityId, 'a country box that says India');
        $this->assertSame($this->cityId('Ahmedabad', 'GJ'), $this->r(['location' => 'Ahmedabad, India'])->cityId, 'a country among the location words');
    }

    public function test_a_foreign_country_in_the_words_keeps_an_indian_city_name_out(): void
    {
        $p = $this->r(['location' => 'Salem, Oregon, USA'], 'IN');

        $this->assertSame('US', $p->countryCode);
        $this->assertSame($this->stateId('OR', 'US'), $p->stateId);
        $this->assertSame($this->cityId('Salem', 'OR', 'US'), $p->cityId, 'the Salem of Oregon, not one of the two Indian Salems');
    }

    public function test_a_state_must_be_named_for_a_city_to_be_looked_up_inside_it(): void
    {
        $both = $this->r(['state' => 'Gujarat', 'location' => 'Pune, Maharashtra']);   // the state box wins; Pune is not in Gujarat

        $this->assertSame($this->stateId('GJ'), $both->stateId);
        $this->assertNull($both->cityId);

        $two = $this->r(['location' => 'Pune, Mumbai, Maharashtra']);   // two different cities named: no guess
        $this->assertSame($this->stateId('MH'), $two->stateId);
        $this->assertNull($two->cityId);

        $same = $this->r(['location' => 'Delhi, Delhi']);
        $this->assertSame($this->cityId('Delhi', 'DL'), $same->cityId);
    }

    public function test_a_two_letter_state_code_counts_only_in_the_state_box(): void
    {
        $this->assertSame($this->stateId('GJ'), $this->r(['state' => 'GJ'])->stateId);
        $this->assertSame($this->stateId('OR'), $this->r(['state' => 'OR'])->stateId, 'Odisha, in a state box');
        $this->assertTrue($this->r(['location' => 'GJ'])->isEmpty(), 'two letters in free words are not a state');
        $this->assertTrue($this->r(['location' => 'this or that'])->isEmpty());
    }

    public function test_a_state_named_inside_free_words_is_found_only_when_exactly_one_is_there(): void
    {
        $one = $this->r(['location' => 'Sector 62 Noida Uttar Pradesh']);
        $this->assertSame($this->stateId('UP'), $one->stateId);

        $two = $this->r(['location' => 'between Gujarat and Maharashtra']);
        $this->assertTrue($two->isEmpty());
    }

    public function test_ids_that_are_passed_win_are_checked_and_say_selected(): void
    {
        $ok = $this->r(['state_id' => $this->stateId('GJ'), 'city_id' => $this->cityId('Surat', 'GJ'), 'state' => 'Maharashtra']);
        $this->assertSame($this->cityId('Surat', 'GJ'), $ok->cityId);
        $this->assertSame($this->stateId('GJ'), $ok->stateId);
        $this->assertSame('selected', $ok->source);

        $mismatch = $this->r(['state_id' => $this->stateId('MH'), 'city_id' => $this->cityId('Surat', 'GJ')]);
        $this->assertTrue($mismatch->isEmpty(), 'a city that is not in the state it came with is refused, not repaired');

        $cityOnly = $this->r(['city_id' => $this->cityId('Pune', 'MH')]);
        $this->assertSame($this->stateId('MH'), $cityOnly->stateId, 'the state follows from the city');

        $this->assertTrue($this->r(['state_id' => 999999])->isEmpty());
        $this->assertSame('evidence', $this->r(['state' => 'Gujarat', 'source' => 'evidence'])->source, 'the caller may say how it knows');
    }

    public function test_nothing_is_invented(): void
    {
        $none = $this->r([]);
        $this->assertTrue($none->isEmpty());
        $this->assertNull($none->countryCode, 'no default unless the caller asks for one');
        $this->assertSame('IN', $this->r([], 'IN')->countryCode);

        $unknown = $this->r(['state' => 'Atlantis', 'city' => 'Narnia'], 'IN');
        $this->assertTrue($unknown->isEmpty());
        $this->assertSame('IN', $unknown->countryCode);
    }

    public function test_the_same_input_gives_the_same_place_every_time(): void
    {
        $a = $this->r(['location' => 'Ahmedabad, Gujarat 380009'], 'IN');
        $b = $this->r(['location' => 'Ahmedabad, Gujarat 380009'], 'IN');

        $this->assertEquals($a, $b);
    }

    public function test_it_answers_with_an_empty_place_when_the_tables_are_not_there(): void
    {
        \Illuminate\Support\Facades\Schema::drop('geo_aliases');
        \Illuminate\Support\Facades\Schema::drop('geo_cities');
        \Illuminate\Support\Facades\Schema::drop('geo_states');
        \Illuminate\Support\Facades\Schema::drop('geo_zones');
        \App\Domain\Geo\GeoCatalog::flush();

        $p = $this->geoResolver()->resolve(['state' => 'Gujarat'], 'IN');

        $this->assertTrue($p->isEmpty());
        $this->assertNull($p->countryCode);
    }
}
