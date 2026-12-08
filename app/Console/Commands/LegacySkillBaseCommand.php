<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * What the three `legacy-skills:*` commands (L1, 7 Dec 2026) have in common: the connection guard of `capability:approve-existing` (without --connection only the dev host is used; any other host must be
 * NAMED), the connection set for the run and put back after it, and the small output and file helpers. Abstract: Laravel does not register it as a command.
 */
abstract class LegacySkillBaseCommand extends Command
{
    /**
     * Run $work on the connection named (or the default one), after the guard has said yes. The default connection is put back afterwards.
     *
     * @param  callable(string): int  $work  gets the connection's name
     */
    protected function onConnection(callable $work): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        if ($explicit !== null) {
            DB::setDefaultConnection($explicit);
        }

        try {
            return $work($explicit ?? $previous);
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    /**
     * Organisation ids from --tenant (whole numbers above 0, comma separated). Returns the list, or the refusal.
     *
     * @return list<int>|string
     */
    protected function tenantIds(?string $given): array|string
    {
        $ids = [];
        foreach (explode(',', (string) $given) as $part) {
            $part = trim($part);
            if (! ctype_digit($part) || (int) $part <= 0) {
                return '--tenant must be whole numbers above 0 (organisation ids), comma separated.';
            }
            $ids[] = (int) $part;
        }

        return array_values(array_unique($ids));
    }

    /** "label ........ 1,234": the label, dots to the width, the number. A label longer than the width is followed by one space only. */
    protected function dots(string $label, int|string $value, int $width = 28): string
    {
        return $label . ' ' . str_repeat('.', max($width - strlen($label) - 1, 0)) . ' ' . (is_int($value) ? number_format($value) : $value);
    }

    protected function folder(): string
    {
        $given = $this->option('image-dir');

        return rtrim(is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/legacy-skills'), '/\\');
    }

    /** Save JSON (or any text) and read it back; false when it could not be saved. */
    protected function save(string $path, array|string $data): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }
        if (is_string($data)) {
            return @file_put_contents($path, $data, LOCK_EX) !== false;
        }

        return @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false
            && json_decode((string) file_get_contents($path), true) === json_decode(json_encode($data), true);
    }
}
