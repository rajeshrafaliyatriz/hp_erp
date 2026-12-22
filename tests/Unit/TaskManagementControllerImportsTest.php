<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every `use` line in the task-management controllers and services names a class that exists, and every helper the linked-tasks work
 * introduced is imported wherever it is used.
 *
 * Why this exists: `php -l` cannot see a missing or malformed import, and the first browser pass after the time-zone work found the
 * Projects list answering 500 ("Class ...\TaskManagement\ApiTime not found") because a scripted edit had written
 * `use AppSupportTaskManagementApiTime;`. A syntax check passed; every screen that lists projects broke.
 */
class TaskManagementControllerImportsTest extends TestCase
{
    /** Short names introduced by the linked-tasks work: where one is used, it must be imported (or live in the file's own namespace). */
    private const HELPERS = [
        'ApiTime' => 'App\\Support\\TaskManagement\\ApiTime',
        'LinkedTaskService' => 'App\\Services\\TaskManagement\\LinkedTaskService',
        'ProjectTaskLinker' => 'App\\Services\\TaskManagement\\ProjectTaskLinker',
        'ProjectLinkRefused' => 'App\\Services\\TaskManagement\\ProjectLinkRefused',
        'TicketStatusLedger' => 'App\\Domain\\Crm\\Support\\TicketStatusLedger',
    ];

    /** Data providers run before the application exists, so the repository root comes from this file, not from base_path(). */
    private static function root(string $relative = ''): string
    {
        return rtrim(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative), DIRECTORY_SEPARATOR);
    }

    /** @return array<string, array{string}> */
    public static function files(): array
    {
        $roots = [
            self::root('app/Http/Controllers/Api/TaskManagement'),
            self::root('app/Services/TaskManagement'),
            self::root('app/Domain/Crm/Support'),
            self::root('app/Http/Controllers/Api/Crm/CrmTicketController.php'),
        ];
        $out = [];
        foreach ($roots as $root) {
            $paths = is_file($root) ? [$root] : (glob($root . '/*.php') ?: []);
            foreach ($paths as $path) {
                $out[str_replace(self::root() . DIRECTORY_SEPARATOR, '', $path)] = [$path];
            }
        }

        return $out;
    }

    #[DataProvider('files')]
    public function test_every_import_resolves_and_every_helper_in_use_is_imported(string $path): void
    {
        $source = (string) file_get_contents($path);
        $this->assertNotSame('', $source, "{$path} could not be read");
        preg_match('/^namespace\s+([^;]+);/m', $source, $ns);
        $namespace = $ns[1] ?? '';

        preg_match_all('/^use\s+([^;{]+?)(?:\s+as\s+\w+)?;/m', $source, $uses);
        foreach ($uses[1] as $imported) {
            if (str_starts_with($imported, 'function ') || str_starts_with($imported, 'const ')) {
                continue;
            }
            $this->assertTrue(
                class_exists($imported) || interface_exists($imported) || trait_exists($imported) || enum_exists($imported),
                "{$path}: `use {$imported};` names nothing that exists"
            );
        }

        foreach (self::HELPERS as $short => $full) {
            $used = (bool) preg_match('/(?<![\\\\\w])' . $short . '(?:::|\s*\()|new\s+' . $short . '\b/', $source);
            if (! $used) {
                continue;
            }
            $imported = in_array($full, $uses[1], true);
            $sameNamespace = $namespace !== '' && $namespace . '\\' . $short === $full;
            $this->assertTrue($imported || $sameNamespace, "{$path}: uses {$short} without importing {$full}");
        }
    }
}
