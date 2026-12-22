<?php
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
echo "tenant_readiness_gate rows per tenant (all tenants with rows): ", json_encode(DB::table('tenant_readiness_gate')->groupBy('sub_institute_id')->selectRaw('sub_institute_id t, count(*) n, sum(state="blocked") blocked')->get()->all()), "\n";
echo "tenants with active people: ", DB::table('tbluser')->where('status',1)->whereNull('deleted_at')->distinct()->count('sub_institute_id'), "\n";
foreach ([1,3,6,14,19,20,21,99703] as $t) {
  echo "tenant $t gates=", DB::table('tenant_readiness_gate')->where('sub_institute_id',$t)->count(), " ratings=", DB::table('competency_kasba_rating')->where('sub_institute_id',$t)->count(), " competencies=", DB::table('competency')->where('sub_institute_id',$t)->whereNull('deleted_at')->count(), " items=", DB::table('competency_kasba_item')->where('sub_institute_id',$t)->count(), "\n";
}
