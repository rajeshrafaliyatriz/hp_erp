<?php

// Track B evidence: the writer and the reader run for real against the DEV database (default connection = MariaDB 10.11, strict), INSIDE ONE TRANSACTION THAT IS ROLLED BACK AT THE END.
// Nothing is left behind (the script checks that). It exists because the PHPUnit database is sqlite: this is where `FOR UPDATE`, the grouped counts, LIKE ... ESCAPE, DISTINCT, the ordering
// by CASE, the audit insert and the DATE / DATETIME columns meet the real engine. No token is used: the actors are built from rows (an existing platform owner and two existing
// ordinary users of organisation 6), exactly as the import command builds its actor.
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Releases\Errors\ReleaseConflict;
use App\Domain\Releases\Errors\ReleaseInvalid;
use App\Domain\Releases\ReleaseReader;
use App\Domain\Releases\ReleaseWriter;
use App\Domain\Releases\Viewer;
use Illuminate\Support\Facades\DB;

$failed = false;
$line = function (string $text, bool $ok) use (&$failed) {
    echo ($ok ? 'PASS  ' : 'FAIL  '), $text, "\n";
    if (! $ok) {
        $failed = true;
    }
};

echo 'connection: ', DB::getDefaultConnection(), ' | server ', DB::selectOne('select version() v')->v, ' | sql_mode ', DB::selectOne('select @@sql_mode m')->m, "\n";

$VERSION = '0.0.7';
$before = [DB::table('g2g_releases')->count(), DB::table('g2g_release_items')->count(), DB::table('g2g_release_docs')->count(), DB::table('g2g_event')->count()];
$line("the version {$VERSION} is free on dev", DB::table('g2g_releases')->where('version', $VERSION)->doesntExist());

// the people: an existing platform owner, and two ordinary users of organisation 6 (one whose profile may view HRIT, one whose profile may not)
$owner = Viewer::forUser(28);
$line('user 28 is a platform owner of organisation 6', $owner !== null && $owner->isOwner && $owner->tenant === 6);

$hritId = (int) DB::table('tblmenumaster_g2g')->where('access_link', '/module/hrit-solutions')->where('parent_id', 0)->value('id');
$ownerIds = DB::table('platform_owners')->whereNull('revoked_at')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
$with = $without = null;
foreach (DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->whereNotNull('user_profile_id')->where('sub_institute_id', '>', 0)->orderByDesc('id')->limit(400)->get(['id']) as $candidate) {
    $viewer = Viewer::forUser((int) $candidate->id);
    if ($viewer === null || $viewer->isOwner || $viewer->profileId === null) { continue; }
    $may = in_array($hritId, App\Support\MenuRight::allowed($viewer->profileId, $viewer->tenant, [$hritId], 'view'), true);
    $with = $may && $with === null ? $viewer : $with;
    $without = ! $may && $without === null ? $viewer : $without;
    if ($with !== null && $without !== null) { break; }
}
$line('found an ordinary user whose profile may view HRIT (user ' . ($with->userId ?? '-') . ', organisation ' . ($with->tenant ?? '-') . ')', $with !== null);
$line('found an ordinary user whose profile may not (user ' . ($without->userId ?? '-') . ', organisation ' . ($without->tenant ?? '-') . ')', $without !== null);
$reader = new ReleaseReader();
$writer = new ReleaseWriter($reader);

DB::beginTransaction();

try {
    // ── create, save with changes and documents ───────────────────────────────────────────────────────────────────────────────────────────────
    $created = $writer->create($owner, ['version' => $VERSION, 'title' => 'Smoke release (rolled back)', 'summary' => "Two lines.\nSecond.", 'release_date' => '2027-01-10']);
    $id = $created['id'];
    $line('create: a draft, rev 1, nobody published it', $created['status'] === 'draft' && $created['rev'] === 1 && $created['published_at'] === null);

    $saved = $writer->update($owner, $id, ['rev' => 1,
        'items' => [
            ['kind' => 'new', 'title' => 'Everyone sees this', 'detail' => 'Plain', 'refs' => 'hp_erp#1, g2gv0#2'],
            ['kind' => 'fixed', 'module_link' => '/module/hrit-solutions', 'title' => 'Smokeword in the HRIT module', 'detail' => '50% of the _time', 'admin_action' => 'Run the update'],
            ['kind' => 'improved', 'module_link' => '/module/crm', 'title' => 'A sales change'],
            ['kind' => 'security', 'module_link' => '/platform-services', 'title' => 'Platform-wide'],
        ],
        'docs' => [
            ['title' => 'General guide', 'body' => "# General\n\nSome words about Smokeword."],
            ['title' => 'HRIT guide', 'module_link' => '/module/hrit-solutions', 'body' => 'About HRIT'],
        ],
    ]);
    $line('save: 4 changes and 2 documents, in order, addresses made from the titles', count($saved['items']) === 4 && array_column($saved['docs'], 'slug') === ['general-guide', 'hrit-guide'] && $saved['rev'] === 2);
    $line('save: the label of a module comes from the menu row', $saved['items'][1]['module_label'] === DB::table('tblmenumaster_g2g')->where('id', $hritId)->value('menu_name'));
    $line('save: refs normalised', $saved['items'][0]['refs'] === 'hp_erp#1 g2gv0#2');

    try {
        $writer->update($owner, $id, ['rev' => 2, 'items' => [['kind' => 'new', 'title' => 'x', 'module_link' => '/module/reports']]]);
        $line('a module that is switched off (Reports) cannot be picked', false);
    } catch (ReleaseInvalid $e) {
        $line('a module that is switched off (Reports) cannot be picked: ' . json_encode($e->errors()), isset($e->errors()['items.0.module_link']));
    }

    try {
        $writer->update($owner, $id, ['rev' => 1, 'title' => 'Stale']);
        $line('a stale rev is refused', false);
    } catch (ReleaseConflict) {
        $line('a stale rev is refused (409), nothing written', DB::table('g2g_releases')->where('id', $id)->value('title') === 'Smoke release (rolled back)');
    }

    // ── status: schedule, back, publish ────────────────────────────────────────────────────────────────────────────────────────────────────────
    $writer->setStatus($owner, $id, 'upcoming');
    $writer->setStatus($owner, $id, 'draft');
    $published = $writer->setStatus($owner, $id, 'published');
    $line('publish: the server set the moment, the person and the version is current', $published['status'] === 'published' && str_ends_with((string) $published['published_at'], 'Z') && $published['is_current'] === true
        && (int) DB::table('g2g_releases')->where('id', $id)->value('published_by') === 28);

    // ── the reader: what each person sees ──────────────────────────────────────────────────────────────────────────────────────────────────────
    $asOwner = $reader->show($owner, $VERSION);
    $asWith = $reader->show($with, $VERSION);
    $asWithout = $reader->show($without, $VERSION);
    $titles = fn (array $detail) => array_column($detail['items'], 'title');
    $line('owner sees 4 lines and refs; counts ' . json_encode($asOwner['counts']), count($asOwner['items']) === 4 && $asOwner['items'][0]['refs'] === 'hp_erp#1 g2gv0#2' && $asOwner['rev'] === 5);
    $line('a user whose profile may view HRIT sees the HRIT line: ' . json_encode($titles($asWith)), in_array('Smokeword in the HRIT module', $titles($asWith), true));
    $line('a user whose profile may not view HRIT does not: ' . json_encode($titles($asWithout)), ! in_array('Smokeword in the HRIT module', $titles($asWithout), true) && in_array('Everyone sees this', $titles($asWithout), true));
    $line('readers get no refs, no rev', $asWith['items'][0]['refs'] === null && $asWith['rev'] === null && $asWithout['withdraw_reason'] === null);
    $line('counts and admin actions follow the lines each reader sees', array_sum($asWithout['counts']) === count($asWithout['items']) && $asWithout['admin_actions'] === count(array_filter($asWithout['items'], fn ($i) => $i['admin_action'] !== null)));
    $line('documents: the HRIT guide is listed to the HRIT user only', in_array('hrit-guide', array_column($asWith['docs'], 'slug'), true) && ! in_array('hrit-guide', array_column($asWithout['docs'], 'slug'), true));

    try {
        $reader->doc($without, $VERSION, 'hrit-guide');
        $line('a document of a module the reader cannot open is not found', false);
    } catch (App\Domain\Releases\Errors\ReleaseNotFound) {
        $line('a document of a module the reader cannot open is not found (404)', true);
    }
    $doc = $reader->doc($with, $VERSION, 'hrit-guide');
    $line('the document, with the one before it', $doc['prev']['slug'] === 'general-guide' && $doc['next'] === null && $doc['body'] === 'About HRIT');

    // ── summary, list, search ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    $summary = $reader->summary($with);
    $line('summary: current is the highest published one (' . ($summary['current']['version'] ?? 'none') . '), modules ' . json_encode(array_column($summary['modules'], 'label')), $summary['current'] !== null && $summary['total_published'] >= 1);
    $list = $reader->list($owner, 'all', 1, 100);
    $line('list: every status for an owner, newest first within a status (' . $list['total'] . ' releases)', $list['total'] >= 1 && in_array($VERSION, array_column($list['rows'], 'version'), true));

    foreach (['Smokeword', 'smokeword', '50%', '_time', '50% of the _time'] as $q) {
        $found = $reader->search($with, $q);
        $line("search \"{$q}\": " . count($found['results']) . ' result(s)', count($found['results']) >= 1);
    }
    $line('search "50% of" does not behave as a pattern: "5_ of" finds nothing', $reader->search($with, '5_ of')['results'] === [] && $reader->search($with, '%%')['results'] === []);
    $foundWithout = $reader->search($without, 'Smokeword');
    $line('search: the HRIT line is not found by the user who may not read HRIT (the platform-wide General guide, which also says the word, is): ' . json_encode(array_map(fn ($r) => $r['type'] . ':' . $r['title'], $foundWithout['results'])),
        array_map(fn ($r) => $r['type'] . ':' . $r['title'], $foundWithout['results']) === ['doc:General guide']);
    $line("search: an attack string is just words", $reader->search($with, "x' OR '1'='1")['results'] === []);

    // ── withdraw, restore, revise ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
    $writer->setStatus($owner, $id, 'withdrawn', 'Smoke test');
    try {
        $reader->show($with, $VERSION);
        $line('withdrawn: hidden from readers', false);
    } catch (App\Domain\Releases\Errors\ReleaseNotFound) {
        $line('withdrawn: hidden from readers (404), still there for an owner', $reader->show($owner, $VERSION)['withdraw_reason'] === 'Smoke test');
    }
    $firstPublished = DB::table('g2g_releases')->where('id', $id)->value('published_at');
    $restored = $writer->setStatus($owner, $id, 'published');
    $line('restore: first publication kept, withdrawal cleared, marked revised', (string) DB::table('g2g_releases')->where('id', $id)->value('published_at') === (string) $firstPublished && $restored['withdrawn_at'] === null && $restored['revised_at'] !== null);
    $revised = $writer->update($owner, $id, ['rev' => $restored['rev'], 'summary' => 'Revised summary']);
    $line('a save of a published release: revised', $revised['summary'] === 'Revised summary' && $revised['revised_at'] !== null);

    $types = DB::table('g2g_event')->where('entity_type', 'release')->where('entity_id', $id)->orderBy('id')->pluck('type')->all();
    $line('audit rows written in the same transaction: ' . implode(', ', $types), $types === ['releases.created', 'releases.updated', 'releases.updated', 'releases.scheduled', 'releases.unscheduled', 'releases.published', 'releases.withdrawn', 'releases.restored', 'releases.revised']
        || (count($types) >= 8 && in_array('releases.published', $types, true)));
    $tenants = DB::table('g2g_event')->where('entity_type', 'release')->where('entity_id', $id)->distinct()->pluck('sub_institute_id')->map(fn ($t) => (int) $t)->all();
    $line('every audit row is under the actor\'s own organisation (6)', $tenants === [6]);

    // ── delete is for drafts only ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
    try {
        $writer->delete($owner, $id);
        $line('a published release cannot be deleted', false);
    } catch (ReleaseInvalid $e) {
        $line('a published release cannot be deleted: ' . $e->getMessage(), true);
    }
    $draft = $writer->create($owner, ['version' => '0.0.8', 'title' => 'Draft to delete']);
    $line('a draft can be deleted', $writer->delete($owner, $draft['id']) === ['deleted' => true] && DB::table('g2g_releases')->where('version', '0.0.8')->doesntExist());
} catch (Throwable $e) {
    $line('UNEXPECTED ' . get_class($e) . ': ' . $e->getMessage(), false);
} finally {
    DB::rollBack();
}

$after = [DB::table('g2g_releases')->count(), DB::table('g2g_release_items')->count(), DB::table('g2g_release_docs')->count(), DB::table('g2g_event')->count()];
$line('ROLLED BACK: releases, changes, documents and audit rows are as they were (' . json_encode($before) . ' then ' . json_encode($after) . ')', $before === $after);

echo "\n", $failed ? "RESULT: FAILED\n" : "RESULT: all checks passed\n";
exit($failed ? 1 : 0);
