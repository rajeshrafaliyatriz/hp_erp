<?php
/**
 * DB helper of the QA-STACK rehearsal (tenant 99502 only). One JSON document on stdout.
 *   run <id>                     the run row (options / steps / draft decoded; claim_token is shown only as set / null)
 *   runs                         ids + statuses of the tenant's runs
 *   agent <id> | agents          daily agents
 *   post <id>                    the post + targets + events (+ agent_run_id, created_by, planned_for, scheduled_for, media fields)
 *   posts                        ids + statuses of the tenant's posts
 *   counts                       rows of the tenant in the social / agent tables
 *   usage                        ai_usage_events of the tenant (module, provider, outcome)
 *   tmp                          files in the agent's temp folder        media   files below the media root of the tenant
 *   patch-run <id> <json>        update columns of a run of the tenant: {"status":"picture","claim_token":null,"updated_at":"-5 minutes", "options_remove":["media_picture"], "options_set":{"k":"v"}}
 *   patch-agent <id> <json>      update columns of an agent of the tenant: {"last_run_on":null,"run_time":"HH:MM","timezone":"..."}  ("run_time_in_minutes": N sets run_time to now(agent tz)+N minutes)
 *   delete-runs-of-agent <id>    removes the runs of one agent (to run the "once per day" test again)
 *   connector <id>               one connector (no credentials)
 *   user-role <id>               role key of a user
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__ . '/qas_lib.php';
qas_boot();
$facts = qas_guard('dbh');
qas_graph_off();

$cmd = $argv[1] ?? '';
$a1 = $argv[2] ?? null;
$a2 = $argv[3] ?? null;
$T = QAS_TENANT;

$decode = function ($v) {
    if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
        $d = json_decode($v, true);

        return $d === null ? $v : $d;
    }

    return $v;
};
$row = function ($r) use ($decode) {
    $o = [];
    foreach ((array) $r as $k => $v) {
        $o[$k] = $k === 'claim_token' ? ($v === null ? null : 'set') : $decode($v);
    }

    return $o;
};

switch ($cmd) {
    case 'run':
        $r = DB::table('g2g_social_agent_runs')->where('sub_institute_id', $T)->where('id', (int) $a1)->first();
        qas_out(['run' => $r ? $row($r) : null]);
        break;
    case 'runs':
        qas_out(['runs' => DB::table('g2g_social_agent_runs')->where('sub_institute_id', $T)->orderBy('id')->get(['id', 'agent_id', 'source', 'status', 'run_date', 'post_id', 'image_provider', 'llm_provider', 'error_code', 'created_at'])->map(fn ($r) => (array) $r)->all()]);
        break;
    case 'agent':
        $r = DB::table('g2g_social_agents')->where('sub_institute_id', $T)->where('id', (int) $a1)->first();
        qas_out(['agent' => $r ? $row($r) : null]);
        break;
    case 'agents':
        qas_out(['agents' => DB::table('g2g_social_agents')->where('sub_institute_id', $T)->orderBy('id')->get()->map(fn ($r) => $row($r))->all()]);
        break;
    case 'post':
        $p = DB::table('g2g_social_posts')->where('sub_institute_id', $T)->where('id', (int) $a1)->first();
        if (! $p) {
            qas_out(['post' => null]);
            break;
        }
        $targets = DB::table('g2g_social_post_targets')->where('post_id', $p->id)->get()->map(fn ($r) => $row($r))->all();
        $events = DB::table('g2g_social_post_events')->where('post_id', $p->id)->orderBy('id')->get()->map(fn ($r) => $row($r))->all();
        qas_out(['post' => $row($p), 'targets' => $targets, 'events' => $events]);
        break;
    case 'posts':
        qas_out(['posts' => DB::table('g2g_social_posts')->where('sub_institute_id', $T)->orderBy('id')->get(['id', 'status', 'agent_run_id', 'created_by', 'planned_for', 'scheduled_for', 'created_at'])->map(fn ($r) => (array) $r)->all()]);
        break;
    case 'counts':
        $out = [];
        foreach (['g2g_social_posts', 'g2g_social_post_targets', 'g2g_social_post_events', 'g2g_social_agents', 'g2g_social_agent_runs', 'g2g_data_connectors', 'g2g_signal_products', 'g2g_product_offers', 'ai_usage_events'] as $t) {
            $out[$t] = Schema::hasTable($t) && Schema::hasColumn($t, 'sub_institute_id') ? (int) DB::table($t)->where('sub_institute_id', $T)->count() : null;
        }
        $out['agent_temp_files'] = qas_count_files(QAS_TMP_DIR);
        $out['media_files'] = qas_count_media();
        qas_out($out);
        break;
    case 'usage':
        qas_out(['usage' => DB::table('ai_usage_events')->where('sub_institute_id', $T)->orderBy('id')->get(['id', 'ai_module', 'provider', 'model', 'outcome', 'error', 'finish_reason', 'created_at'])->map(fn ($r) => (array) $r)->all()]);
        break;
    case 'tmp':
        qas_out(['files' => array_map('basename', array_values(array_filter(glob(QAS_TMP_DIR . DIRECTORY_SEPARATOR . '*') ?: [], 'is_file')))]);
        break;
    case 'media':
        $files = [];
        $d = QAS_MEDIA_ROOT . '\\public\\g2g_social\\' . $T;
        if (is_dir($d)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS)) as $f) {
                $f->isFile() && $files[] = ['name' => $f->getFilename(), 'size' => $f->getSize(), 'type' => (function ($p) {
                    $i = @getimagesize($p);

                    return $i ? ($i['mime'] . ' ' . $i[0] . 'x' . $i[1]) : 'not an image';
                })($f->getPathname())];
            }
        }
        qas_out(['files' => $files]);
        break;
    case 'patch-run':
        $patch = json_decode((string) $a2, true) ?: [];
        $r = DB::table('g2g_social_agent_runs')->where('sub_institute_id', $T)->where('id', (int) $a1)->first();
        if (! $r) {
            fwrite(STDERR, "no such run\n");
            exit(3);
        }
        $set = [];
        foreach (['status', 'claim_token', 'error_code', 'error', 'finished_at', 'image_provider', 'image_note', 'post_id'] as $c) {
            if (array_key_exists($c, $patch)) {
                $set[$c] = $patch[$c];
            }
        }
        if (array_key_exists('updated_at', $patch)) {
            $set['updated_at'] = now()->modify((string) $patch['updated_at'])->toDateTimeString();
        }
        $opts = json_decode((string) $r->options, true) ?: [];
        foreach ((array) ($patch['options_remove'] ?? []) as $k) {
            unset($opts[$k]);
        }
        foreach ((array) ($patch['options_set'] ?? []) as $k => $v) {
            $opts[$k] = $v;
        }
        if (isset($patch['options_remove']) || isset($patch['options_set'])) {
            $set['options'] = json_encode($opts);
        }
        if (isset($patch['steps'])) {
            $set['steps'] = json_encode($patch['steps']);
        }
        DB::table('g2g_social_agent_runs')->where('id', $r->id)->update($set);
        qas_out(['patched' => $r->id, 'columns' => array_keys($set)]);
        break;
    case 'patch-agent':
        $patch = json_decode((string) $a2, true) ?: [];
        $ag = DB::table('g2g_social_agents')->where('sub_institute_id', $T)->where('id', (int) $a1)->first();
        if (! $ag) {
            fwrite(STDERR, "no such agent\n");
            exit(3);
        }
        $set = [];
        foreach (['last_run_on', 'run_time', 'timezone', 'weekdays', 'status', 'approval', 'created_by'] as $c) {
            if (array_key_exists($c, $patch)) {
                $set[$c] = $patch[$c];
            }
        }
        if (isset($patch['run_time_in_minutes'])) {
            $tz = (string) ($set['timezone'] ?? $ag->timezone);
            $set['run_time'] = now()->setTimezone($tz)->addMinutes((int) $patch['run_time_in_minutes'])->format('H:i');
        }
        DB::table('g2g_social_agents')->where('id', $ag->id)->update($set);
        qas_out(['patched' => $ag->id, 'set' => $set]);
        break;
    case 'delete-runs-of-agent':
        $n = DB::table('g2g_social_agent_runs')->where('sub_institute_id', $T)->where('agent_id', (int) $a1)->delete();
        qas_out(['deleted_runs' => $n]);
        break;
    case 'unpark':
        foreach (['huggingface', 'cloudflare', 'pollinations'] as $src) {
            \Illuminate\Support\Facades\Cache::forget('social_agent:park:' . $src);
        }
        qas_out(['unparked' => true]);
        break;
    case 'parked':
        $o = [];
        foreach (['huggingface', 'cloudflare', 'pollinations'] as $src) {
            $o[$src] = \Illuminate\Support\Facades\Cache::get('social_agent:park:' . $src);
        }
        qas_out(['parked' => $o]);
        break;
    case 'media-refs':
        $refs = [];
        foreach (DB::table('g2g_social_agent_runs')->where('sub_institute_id', $T)->get(['id', 'options']) as $r) {
            $o = json_decode((string) $r->options, true) ?: [];
            foreach (['media_picture', 'media_video'] as $k) {
                if (! empty($o[$k]['media_path'])) {
                    $refs[basename($o[$k]['media_path'])] = 'run ' . $r->id . ' ' . $k;
                }
            }
        }
        foreach (DB::table('g2g_social_posts')->where('sub_institute_id', $T)->get() as $p) {
            if (! empty($p->media_path)) {
                $refs[basename($p->media_path)] = ($refs[basename($p->media_path)] ?? '') . ' post ' . $p->id;
            }
        }
        qas_out(['refs' => $refs]);
        break;
    case 'clear-agent-cache-and-runs-today':
        qas_out(['ok' => true]);
        break;
    case 'foreign-active':
        $n = DB::table('g2g_social_agent_runs')->whereNotIn('sub_institute_id', QAS_TENANTS)->whereIn('status', ['writing', 'picture', 'video'])->count();
        $a = DB::table('g2g_social_agents')->whereNotIn('sub_institute_id', QAS_TENANTS)->where('status', 'active')->count();
        qas_out(['foreign_active_runs' => $n, 'foreign_active_agents' => $a]);
        break;
    case 'connector':
        $c = DB::table('g2g_data_connectors')->where('id', (int) $a1)->whereIn('sub_institute_id', QAS_TENANTS)->first(['id', 'sub_institute_id', 'type', 'name', 'connection_status', 'publish_status']);
        qas_out(['connector' => $c ? (array) $c : null]);
        break;
    case 'user-role':
        qas_out(['user' => $a1, 'role_key' => \App\Support\RoleKey::forUserId((int) $a1)]);
        break;
    default:
        fwrite(STDERR, "unknown command\n");
        exit(1);
}
