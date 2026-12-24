<?php
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
$map = ['organization.profile','organization.roles','organization.centers','organization.departments','organization.people','organization.reporting_line','competency.good_looks_like','competency.measure','competency.readiness','talent.open_role','competency.my_ratings','lms.finish_course'];
foreach ($map as $k) {
  $s = CatalogueRegistry::current()->step($k);
  $rows = DB::table('tblmenumaster_g2g')->where('access_link', $s->gate->link)->get(['id','status','sub_institute_id','deleted_at']);
  echo str_pad($k, 30), $s->gate->right, ' ', $s->gate->link, ' => ', json_encode($rows->all()), ' actionLink==gate: ', var_export($s->actionLink === $s->gate->link, true), "\n";
}
