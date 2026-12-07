<?php

namespace Tests\Feature;

use App\Domain\Crm\Geo\CrmPlace;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsCrmGeoWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsGeoWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * Merging duplicates fills the survivor's blank fields from each duplicate, field by field. A place is not a bag of fields: a state id from one record beside a city id from another can
 * name a city that is not in that state, which is worse than no place. So the place columns (the two ids, the country code and the source) move as ONE unit and only into a survivor that
 * records no place at all, neither in ids nor in words; a survivor that has a place keeps exactly its own. The words already followed the older rule (a blank word is filled).
 */
class CrmGeoMergeTest extends TestCase
{
    use BuildsCrmGeoWorld;
    use BuildsFactsWorld;
    use BuildsGeoWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    /** @var array{id: int, h: array<string, string>} */
    private array $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCrmGeoWorld();
        $this->user = $this->crmUser();
    }

    private function merge(int $survivor, int $duplicate)
    {
        return $this->postJson('/api/crm/leads/merge', ['survivorId' => $survivor, 'duplicateIds' => [$duplicate]], $this->user['h'])->assertOk();
    }

    public function test_a_survivor_with_no_place_takes_its_duplicates_whole_place_and_never_half_of_it(): void
    {
        $survivor = $this->makeLead(self::T, ['last_name' => 'Survivor']);
        $duplicate = $this->makeLead(self::T, ['last_name' => 'Dup'] + $this->placeOf('lead', 'MH', 'Pune') + ['country_code' => 'IN', 'geo_source' => 'selected', 'city' => 'Pune', 'state' => 'Maharashtra']);

        $this->merge($survivor, $duplicate);

        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH')], array_values($this->idsOf('lead', $survivor)));
        $row = DB::table('crm_leads')->find($survivor);
        $this->assertSame(['IN', 'selected', 'Pune', 'Maharashtra'], [$row->country_code, $row->geo_source, $row->city, $row->state]);
    }

    public function test_a_survivor_with_a_state_only_does_not_borrow_a_city_of_another_state(): void
    {
        $survivor = $this->makeLead(self::T, ['last_name' => 'Survivor', 'state' => 'Gujarat'] + ['state_id' => $this->stateId('GJ')]);
        $duplicate = $this->makeLead(self::T, ['last_name' => 'Dup'] + $this->placeOf('lead', 'MH', 'Pune') + ['country_code' => 'IN']);

        $this->merge($survivor, $duplicate);

        $this->assertSame([$this->stateId('GJ'), null], array_values($this->idsOf('lead', $survivor)), 'Pune is not a city of Gujarat: the survivor\'s place stays as it was');
        $this->assertNull(DB::table('crm_leads')->where('id', $survivor)->value('geo_source'));
    }

    public function test_a_survivor_that_names_its_place_in_words_is_given_no_ids(): void
    {
        $survivor = $this->makeLead(self::T, ['last_name' => 'Survivor', 'city' => 'Mysuru', 'state' => 'Karnataka']);   // an old row: words, no ids
        $duplicate = $this->makeLead(self::T, ['last_name' => 'Dup'] + $this->placeOf('lead', 'MH', 'Pune'));

        $this->merge($survivor, $duplicate);

        $this->assertSame([null, null], array_values($this->idsOf('lead', $survivor)), 'the words say Mysuru; the duplicate\'s Pune ids are not put beside them');
    }

    public function test_the_unit_rule_for_every_kind_of_record(): void
    {
        $dup = (object) ($this->placeOf('organization', 'GJ', 'Surat') + ['geo_source' => 'selected']);
        $bare = (object) ['billing_state_id' => null, 'billing_city_id' => null, 'billing_state' => null, 'billing_city' => null, 'geo_source' => null];
        $placed = (object) ['billing_state_id' => $this->stateId('MH'), 'billing_city_id' => null, 'billing_state' => 'Maharashtra', 'billing_city' => null, 'geo_source' => null];
        $fill = ['billing_city_id' => $dup->billing_city_id, 'billing_state_id' => $dup->billing_state_id, 'geo_source' => 'selected', 'phone' => '123'];

        $this->assertSame(['phone' => '123', 'billing_state_id' => $dup->billing_state_id, 'billing_city_id' => $dup->billing_city_id, 'geo_source' => 'selected'],
            CrmPlace::mergeFill('crm_organizations', $bare, $dup, $fill), 'an organisation with no place takes the whole of it');
        $this->assertSame(['phone' => '123'], CrmPlace::mergeFill('crm_organizations', $placed, $dup, $fill), 'one that has a place takes none of it, and every other column still fills');
        $this->assertSame($fill, CrmPlace::mergeFill('crm_products', $bare, $dup, $fill), 'a table that carries no place is not touched');
    }
}
