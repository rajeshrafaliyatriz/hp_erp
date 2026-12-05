<?php
// READ-ONLY aggregate probe: SELECT / SHOW only. No writes, no PII.
use Illuminate\Support\Facades\DB;

$q = function ($label, $sql) {
    try {
        echo "== $label\n";
        foreach (DB::select($sql) as $r) {
            echo json_encode($r) . "\n";
        }
    } catch (\Throwable $e) {
        echo "ERR: " . substr($e->getMessage(), 0, 160) . "\n";
    }
};

echo "host=" . config('database.connections.mysql.host') . "\n";
$q('server version', "SELECT VERSION() v");
$q('tblclient: multischool distribution', "SELECT multischool, COUNT(*) n FROM tblclient GROUP BY multischool");
$q('school_setup total (not deleted)', "SELECT COUNT(*) n FROM school_setup WHERE deleted_at IS NULL");
$q('clients that own >1 school', "SELECT client_id, COUNT(*) schools FROM school_setup WHERE deleted_at IS NULL GROUP BY client_id HAVING COUNT(*)>1 ORDER BY schools DESC LIMIT 15");
$q('schools with NULL client_id', "SELECT COUNT(*) n FROM school_setup WHERE client_id IS NULL AND deleted_at IS NULL");
$q('tbluser is_admin distribution (status=1)', "SELECT is_admin, COUNT(*) n FROM tbluser WHERE status=1 GROUP BY is_admin");
$q('tbluser.client_id set (status=1)', "SELECT SUM(client_id IS NOT NULL) with_client, SUM(client_id IS NULL) without_client FROM tbluser WHERE status=1");
$q('tbluser sub_institute_id null/0', "SELECT COUNT(*) n FROM tbluser WHERE sub_institute_id IS NULL OR sub_institute_id=0");
$q('platform_owners active', "SELECT COUNT(*) n FROM platform_owners WHERE revoked_at IS NULL");
$q('personal_access_tokens columns', "SHOW COLUMNS FROM personal_access_tokens");
$q('tbluser key columns', "SHOW COLUMNS FROM tbluser WHERE Field IN ('is_admin','client_id','sub_institute_id','email')");
$q('tbluser email index', "SHOW INDEX FROM tbluser WHERE Column_name='email'");
$q('live tokens (not expired)', "SELECT COUNT(*) n FROM personal_access_tokens WHERE expires_at IS NULL OR expires_at > NOW()");
