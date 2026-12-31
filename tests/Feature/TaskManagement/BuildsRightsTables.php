<?php

namespace Tests\Feature\TaskManagement;

use App\Services\TaskManagement\TaskCreateRight;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The two tables Role and Permissions keeps its rows in, built in the shape of the real ones, for the tests of the task-create right (GET /api/task-management/finding-tasks and
 * GET /api/task-management/create-right answer `can_create`, which is read from them). Not a test itself.
 */
trait BuildsRightsTables
{
    protected function buildRightsTables(): void
    {
        $this->dropRightsTables();

        Schema::create('tblmenumaster_g2g', function (Blueprint $t) {
            $t->id();
            $t->string('menu_name')->nullable();
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        // `sub_institute_id` is `text` on the real table: an id, NULL, or a CSV string. The four right_* columns are the individual allow / deny.
        Schema::create('tblgroupwise_rights_g2g', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->string('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
            $t->string('right_dashboard')->nullable();
        });

        $this->forgetRowIds();
    }

    protected function dropRightsTables(): void
    {
        $this->forgetRowIds();

        foreach (['tblgroupwise_rights_g2g', 'tblmenumaster_g2g'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** The product remembers which rows carry an address for five minutes (MenuRightsEnforcement::menuIdsFor): a test that changes the rows forgets it. */
    protected function forgetRowIds(): void
    {
        Cache::forget('menu_ids_for_rule_link:' . TaskCreateRight::ACCESS_LINK);
    }
}
