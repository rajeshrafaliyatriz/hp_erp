<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Access\ProvisionRights;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** A new organisation's Administrator gets the right to open Master Setup; nobody else does, and a host without the row grants nothing. */
class ProvisionRightsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
        });
    }

    public function test_the_administrator_of_a_new_organisation_gets_all_four_rights_on_the_hidden_row_stamped_with_that_organisation(): void
    {
        $menuId = DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Master setup', 'access_link' => '/platform-services/master-setup', 'status' => 0]);

        $rows = ProvisionRights::rows(77, 12);

        $this->assertCount(1, $rows);
        $this->assertSame($menuId, $rows[0]['menu_id']);
        $this->assertSame(12, $rows[0]['profile_id']);
        $this->assertSame(77, $rows[0]['sub_institute_id'], 'always stamped with the new organisation');
        $this->assertSame([1, 1, 1, 1], [$rows[0]['can_view'], $rows[0]['can_add'], $rows[0]['can_edit'], $rows[0]['can_delete']]);
    }

    public function test_nothing_is_granted_without_an_administrator_an_organisation_or_the_row(): void
    {
        $this->assertSame([], ProvisionRights::rows(77, 12), 'the row does not exist on this host');

        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'Master setup', 'access_link' => '/platform-services/master-setup', 'status' => 0]);
        $this->assertSame([], ProvisionRights::rows(77, null), 'no administrator profile');
        $this->assertSame([], ProvisionRights::rows(77, 0));
        $this->assertSame([], ProvisionRights::rows(0, 12), 'no organisation');
    }

    public function test_an_unrelated_menu_row_is_never_granted(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'Field settings', 'access_link' => '/platform-services/fields-configuration', 'status' => 0]);

        $this->assertSame([], ProvisionRights::rows(77, 12));
    }
}
