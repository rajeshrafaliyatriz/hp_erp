<?php

namespace Tests\Feature\ProcessBuilder;

use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * PB-34: the endpoint the Platform Services launcher asks ("what can this person open?") now says whether the person holds the Process builder's OWN row.
 *
 * Until it did, the launcher showed the Process builder tile only to a holder of one of the module rows, so an administrator who gave a role the new row and nothing else gave
 * that role a screen it could open by address and never find. The same answer is what the launcher's tile rule reads (`process_builder`), so this is the contract between them.
 */
class AccessFlagTest extends TestCase
{
    use BuildsProcessApiWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> the `data` of the launcher's access answer for this person */
    private function access(array $as): array
    {
        return $this->withHeaders($as['h'])->getJson('/user/ajax_platform_services_rights_g2g')->assertOk()->json('data');
    }

    public function test_a_person_who_holds_only_the_process_builders_own_row_is_told_so_and_a_module_holder_is_not(): void
    {
        $only = $this->makePerson('Only', 'employee', [self::ADD_PROCESS => ['view']]);
        $module = $this->makePerson('Module', 'employee', [self::HRMS => ['view']]);
        $nobody = $this->makePerson('Nobody', 'employee');

        $own = $this->access($only);
        $this->assertTrue($own['process_builder']);
        $this->assertSame([], array_keys(array_filter($own['modules'])), 'and no module row at all: the old rule (any module row) showed this person nothing');

        $held = $this->access($module);
        $this->assertFalse($held['process_builder'], 'a module row is not the Process builder\'s row');
        $this->assertTrue($held['modules']['hrms']);

        $this->assertFalse($this->access($nobody)['process_builder']);
    }

    public function test_a_right_that_is_not_view_does_not_count_and_the_flag_is_there_for_everybody(): void
    {
        $addOnly = $this->makePerson('Adder', 'employee', [self::ADD_PROCESS => ['add']]);

        $this->assertFalse($this->access($addOnly)['process_builder'], 'the tile leads to a screen that needs View');
        $this->assertArrayHasKey('process_builder', $this->access($this->makeAdmin()), 'the key is always in the answer, true or false');
    }
}
