<?php
// Independent read-only proof for the gtm:retire-gtm-screens rehearsal on the DEFAULT connection (dev). SELECT only. Prints counts and a content hash, never a secret.
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? null;
$db = DB::connection($conn);
$links = ['/gtm/customers', '/gtm/monitoring'];
$menuIds = [466, 469];

$menu = $db->table('tblmenumaster_g2g')->whereIn('access_link', $links)->orderBy('id')->get();
$menuById = $db->table('tblmenumaster_g2g')->whereIn('id', $menuIds)->orderBy('id')->get();
$rights = $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $menuIds)->orderBy('id')->get();
$agents = $db->table('agentic_agents')->whereNull('sub_institute_id')->where('slug', 'gtm-customer-success')->orderBy('id')->get();
$agentIds = $agents->pluck('id')->all();
$runs = $agentIds ? $db->table('agentic_agent_runs')->whereIn('agent_id', $agentIds)->orderBy('id')->get() : collect();

echo json_encode([
    'connection_host' => $db->getConfig('host'),
    'menu_by_link' => $menu->count(),
    'menu_by_id_466_469' => $menuById->count(),
    'rights_on_466_469' => $rights->count(),
    'agent_rows' => $agents->count(),
    'runs' => $runs->count(),
    'hash' => md5(json_encode([$menu, $rights, $agents, $runs])),
], JSON_PRETTY_PRINT), PHP_EOL;
