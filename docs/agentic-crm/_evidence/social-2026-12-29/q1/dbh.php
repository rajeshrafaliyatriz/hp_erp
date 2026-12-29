<?php
/**
 * Q1 database helper for the scenario driver (and for track Q2). Reads the throw-away tenant's social rows and makes a handful of controlled, tenant-checked changes that real time
 * would otherwise make (moving a due time into the past, ageing a claim).  Prints ONE JSON document.  Never prints a token, a credential or a claim token.
 *
 *   php dbh.php posts                                  every post of tenant 99502 with its targets (compact)
 *   php dbh.php post <id>                              one post: targets and events
 *   php dbh.php counts                                 posts per status
 *   php dbh.php connector <id>                         the non-secret columns of a connector
 *   php dbh.php set-post <id> key=value ...            keys: status scheduled_for planned_for approved_by approved_at approved_hash message
 *   php dbh.php set-target <id> key=value ...          keys: status claimed_at publish_started_at next_attempt_at claim_token container_id attempts error error_code
 *   php dbh.php set-connector <id> key=value ...       keys: publish_status publish_error publish_expires_at connection_status
 *   php dbh.php snapshot <file>                        the before / after picture (see lib.php)
 * A value is `null`, `now`, `now-2h`, `now+5m`, `now-30s`, `now+3d`, an integer, or plain text.  Times are written in UTC like the application does.
 */

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/lib.php';
q1_boot();
q1_guard('dbh');
q1_graph_off();

$cmd = $argv[1] ?? '';
$args = array_slice($argv, 2);

function dbh_value(string $v)
{
    if ($v === 'null') {
        return null;
    }
    if (preg_match('/^now(?:([+-])(\d+)([smhd]))?$/', $v, $m) === 1) {
        $t = Carbon::now('UTC');
        if (($m[1] ?? '') !== '') {
            $unit = ['s' => 'Seconds', 'm' => 'Minutes', 'h' => 'Hours', 'd' => 'Days'][$m[3]];
            $t = $m[1] === '+' ? $t->{'add' . $unit}((int) $m[2]) : $t->{'sub' . $unit}((int) $m[2]);
        }

        return $t->toDateTimeString();
    }
    if (preg_match('/^-?\d+$/', $v) === 1) {
        return (int) $v;
    }

    return $v;
}

function dbh_pairs(array $args, array $allowed): array
{
    $set = [];
    foreach ($args as $a) {
        [$k, $v] = array_pad(explode('=', $a, 2), 2, '');
        if (! in_array($k, $allowed, true)) {
            fwrite(STDERR, "key `$k` is not allowed here (allowed: " . implode(' ', $allowed) . ")\n");
            exit(2);
        }
        $set[$k] = dbh_value($v);
    }

    return $set;
}

function dbh_post(int $id): ?array
{
    $post = DB::table('g2g_social_posts')->where('id', $id)->whereIn('sub_institute_id', Q1_TENANTS)->first();
    if (! $post) {
        return null;
    }
    $targets = DB::table('g2g_social_post_targets')->where('post_id', $id)->orderBy('id')->get()->map(function ($t) {
        $t = (array) $t;
        unset($t['claim_token']);   // never printed

        return $t;
    })->all();
    $row = (array) $post;

    return $row + ['targets' => $targets];
}

switch ($cmd) {
    case 'posts':
        $out = [];
        foreach (DB::table('g2g_social_posts')->where('sub_institute_id', Q1_TENANT)->orderBy('id')->get() as $p) {
            $targets = DB::table('g2g_social_post_targets')->where('post_id', $p->id)->orderBy('id')->get(['id', 'connector_id', 'platform', 'status', 'error_code', 'attempts', 'next_attempt_at', 'external_post_id', 'permalink'])->map(fn ($t) => (array) $t)->all();
            $out[] = ['id' => (int) $p->id, 'status' => $p->status, 'message' => mb_substr((string) $p->message, 0, 60), 'scheduled_for' => $p->scheduled_for, 'planned_for' => $p->planned_for,
                'media_kind' => $p->media_kind, 'approved_by' => $p->approved_by, 'created_by' => $p->created_by, 'targets' => $targets];
        }
        q1_out(['posts' => $out]);
        break;

    case 'post':
        $post = dbh_post((int) ($args[0] ?? 0));
        if (! $post) {
            fwrite(STDERR, "no such post in the throw-away tenants\n");
            exit(2);
        }
        $post['events'] = DB::table('g2g_social_post_events')->where('post_id', $post['id'])->orderBy('id')->get(['id', 'action', 'detail', 'user_id', 'target_id', 'created_at'])->map(fn ($e) => (array) $e)->all();
        q1_out($post);
        break;

    case 'counts':
        q1_out(['counts' => DB::table('g2g_social_posts')->where('sub_institute_id', Q1_TENANT)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all(),
            'posts' => (int) DB::table('g2g_social_posts')->where('sub_institute_id', Q1_TENANT)->count(),
            'targets' => (int) DB::table('g2g_social_post_targets')->where('sub_institute_id', Q1_TENANT)->count(),
            'events' => (int) DB::table('g2g_social_post_events')->where('sub_institute_id', Q1_TENANT)->count(),
            'now_utc' => Carbon::now('UTC')->toDateTimeString()]);
        break;

    case 'events-all':
        q1_out(['events' => DB::table('g2g_social_post_events')->where('sub_institute_id', Q1_TENANT)->orderBy('id')->get(['id', 'post_id', 'target_id', 'action'])->map(fn ($e) => (array) $e)->all(),
            'targets' => DB::table('g2g_social_post_targets')->where('sub_institute_id', Q1_TENANT)->orderBy('id')->get(['id', 'post_id', 'platform', 'status', 'attempts', 'external_post_id', 'permalink', 'error_code', 'publish_started_at', 'next_attempt_at', 'claimed_at'])->map(fn ($t) => (array) $t)->all()]);
        break;

    case 'connector':
        $c = DB::table('g2g_data_connectors')->where('id', (int) ($args[0] ?? 0))->where('sub_institute_id', Q1_TENANT)->first(['id', 'type', 'name', 'external_account_id', 'connection_status', 'publish_status', 'publish_account_id', 'publish_error', 'publish_expires_at']);
        if (! $c) {
            fwrite(STDERR, "no such connector in the throw-away tenant\n");
            exit(2);
        }
        q1_out((array) $c);
        break;

    case 'set-post':
        $id = (int) ($args[0] ?? 0);
        $set = dbh_pairs(array_slice($args, 1), ['status', 'scheduled_for', 'planned_for', 'approved_by', 'approved_at', 'approved_hash', 'message']);
        $n = DB::table('g2g_social_posts')->where('id', $id)->where('sub_institute_id', Q1_TENANT)->update($set + ['updated_at' => now()]);
        q1_out(['updated' => $n, 'post' => dbh_post($id)]);
        break;

    case 'set-target':
        $id = (int) ($args[0] ?? 0);
        $set = dbh_pairs(array_slice($args, 1), ['status', 'claimed_at', 'publish_started_at', 'next_attempt_at', 'claim_token', 'container_id', 'attempts', 'error', 'error_code']);
        $n = DB::table('g2g_social_post_targets')->where('id', $id)->where('sub_institute_id', Q1_TENANT)->update($set + ['updated_at' => now()]);
        $t = DB::table('g2g_social_post_targets')->where('id', $id)->first();
        q1_out(['updated' => $n, 'post' => $t ? dbh_post((int) $t->post_id) : null]);
        break;

    case 'set-connector':
        $id = (int) ($args[0] ?? 0);
        $set = dbh_pairs(array_slice($args, 1), ['publish_status', 'publish_error', 'publish_expires_at', 'connection_status']);
        $n = DB::table('g2g_data_connectors')->where('id', $id)->where('sub_institute_id', Q1_TENANT)->update($set + ['updated_at' => now()]);
        q1_out(['updated' => $n, 'connector' => (array) DB::table('g2g_data_connectors')->where('id', $id)->first(['id', 'type', 'name', 'publish_status', 'publish_error', 'publish_expires_at', 'connection_status'])]);
        break;

    case 'snapshot':
        $file = (string) ($args[0] ?? '');
        $snap = q1_snapshot();
        if ($file !== '') {
            file_put_contents($file, json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
        q1_out($snap);
        break;

    default:
        fwrite(STDERR, "unknown command `$cmd` (see the header of dbh.php)\n");
        exit(2);
}
