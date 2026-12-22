<?php
/**
 * TRACK A mutation helper. usage: php a_mutate.php apply <id> | restore | list
 * It backs the file up (once, with sha256), plants ONE defect by exact string replacement (the search text must occur exactly once), and `restore` puts the backup back and checks the hash.
 */
$root = realpath(__DIR__ . '/../../../../..');
$file = $root . '/app/Services/Onboarding/NextStepsService.php';
$backup = __DIR__ . '/backup/NextStepsService.ADAPTER.php';
$hashFile = __DIR__ . '/backup/sha256-adapter.txt';

$mutations = [
    'M1-leak-when-engine-says-nothing' => [
        'a step the person cannot see is returned anyway: when the engine finds nothing visible in a journey, the catalogue is shown instead',
        "            } catch (OnboardingNotFound) {\n                continue;\n            }",
        "            } catch (OnboardingNotFound) {\n                foreach (\$catalogue->journey((string) \$module)?->steps ?? [] as \$s) {\n                    \$todo[\$s->key] = ['key' => \$s->key, 'title' => \$s->title, 'why' => \$s->why, 'detail' => null, 'status' => 'todo', 'action' => ['label' => \$s->actionLabel, 'link' => \$s->actionLink]];\n                }\n\n                continue;\n            }",
    ],
    'M1b-leak-by-role' => [
        'the person is treated as an administrator whatever they are: steps meant for other roles are returned',
        'new Viewer($tenant, $userId, $profileId, $roleKey)',
        "new Viewer(\$tenant, \$userId, \$profileId, 'administrator')",
    ],
    'M1c-wrong-profile' => [
        'the rights are read for the wrong profile (the user id instead of the profile id)',
        'new Viewer($tenant, $userId, $profileId, $roleKey)',
        'new Viewer($tenant, $userId, $userId, $roleKey)',
    ],
    'M2-dismissal-ignored' => [
        'a dismissed step is shown again',
        "            if (\$dismissed->has(\$old['key'])) {\n                continue;\n            }\n\n            if (\$old['step'] === null) {",
        "            if (false) {\n                continue;\n            }\n\n            if (\$old['step'] === null) {",
    ],
    'M3a-enable-modules-for-anyone-with-screens' => [
        'enable_modules fires even when the administrator can open screens',
        '$this->openableScreens($profileId, $tenant) === 0',
        '$this->openableScreens($profileId, $tenant) >= 0',
    ],
    'M3b-enable-modules-for-any-role' => [
        'enable_modules fires for any role that can open nothing, not only the administrator',
        "\$roleKey === 'administrator' && \$this->openableScreens",
        '$this->openableScreens',
    ],
    'M3c-enable-modules-counts-refusals' => [
        'a rights row that refuses a screen counts as a screen (can_view = 0 is not a refusal any more)',
        'return count(array_filter($collapsed));',
        'return count($collapsed);',
    ],
    'M4-waiting-and-done-are-shown' => [
        'steps that are done or waiting are returned as well as the ones still to do',
        "if (\$step['status'] === 'todo') {",
        "if (\$step['status'] !== 'skipped') {",
    ],
    'M5-legacy-row-beats-stamped-row' => [
        'the first rights row wins instead of the organisation\'s own row',
        'if (!array_key_exists($menuId, $carry) || $isExact) {',
        'if (!array_key_exists($menuId, $carry)) {',
    ],
];

$cmd = $argv[1] ?? 'list';
if ($cmd === 'list') {
    foreach ($mutations as $id => [$what]) {
        echo "$id: $what\n";
    }
    exit(0);
}
if ($cmd === 'restore') {
    copy($backup, $file);
    $want = trim(explode(' ', trim(file($hashFile)[0]))[0]);
    $got = hash_file('sha256', $file);
    echo $got === $want ? "restored, sha256 verified $got\n" : "HASH MISMATCH want $want got $got\n";
    exit($got === $want ? 0 : 1);
}
if ($cmd === 'apply') {
    $id = $argv[2] ?? '';
    if (!isset($mutations[$id])) {
        fwrite(STDERR, "unknown mutation\n");
        exit(2);
    }
    [$what, $search, $replace] = $mutations[$id];
    $src = file_get_contents($backup);
    $count = substr_count($src, $search);
    if ($count !== 1) {
        fwrite(STDERR, "search text occurs $count times, need exactly 1\n");
        exit(3);
    }
    file_put_contents($file, str_replace($search, $replace, $src));
    echo "planted $id: $what\n";
    exit(0);
}
