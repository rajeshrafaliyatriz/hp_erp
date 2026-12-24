<?php

namespace App\Console\Commands;

use App\Domain\Releases\Errors\ReleaseInvalid;
use App\Domain\Releases\ReleaseVersion;
use App\Domain\Releases\ReleaseWriter;
use App\Domain\Releases\Viewer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use Throwable;

/**
 * Puts the releases of a file into the release tables, with the SAME rules the editor uses (Docs/platform-services/releases/CONTRACT.md section 7; DB-RULES.md item 8).
 *
 *   php artisan releases:import <file.json>                                     DRY RUN (the default): prints, per release, what it would create or leave and why. Reads only.
 *   php artisan releases:import <file.json> --apply --as=<user id>              writes, ONE TRANSACTION PER RELEASE, with its audit events, as that platform owner
 *   --connection=<name>                                                         mysql (the dev database, the default), live or db3
 *   --i-confirm-db3                                                             required, as well as --apply, to WRITE on live / db3 (the shared production database); the lead passes it only after the owner's go
 *
 * IDEMPOTENT BY VERSION. A version that is already in the table is left exactly as it is, never overwritten, and reported as "kept": run it twice and the second run creates nothing.
 * Every release is judged by `ReleaseWriter::prepareImport()` and written by `ReleaseWriter::import()`: the importer has no rules of its own. What a file may not decide is the moment
 * of publishing (`published_at` is the server's clock at the time of the import) and who published (`--as`, who must be a platform owner on that database).
 *
 * The file is `{"releases": [{"version", "title", "summary"?, "release_date"?, "status"?, "source"?, "items"?: [...], "docs"?: [...]}]}`. `status` is draft, upcoming or published
 * (draft when absent), `source` is manual or github.
 *
 * A write appends one line to storage/app/releases-import/summary.log (when, connection, who, counts, the file's name). A dry run writes nothing at all.
 *
 * Exit code: 0 done or nothing to do, 1 something was refused or could not be written, 2 the command could not start (bad option, unreadable file, refused host, missing tables).
 */
class ReleasesImport extends Command
{
    /** The connections this command works on. `sqlite` is the test database. */
    private const CONNECTIONS = ['mysql', 'sqlite', 'live', 'db3'];

    /** The shared production database, by name. A connection with the same host and database is the same server and is treated the same. */
    private const DB3 = ['live', 'db3'];

    private const MAX_BYTES = 5242880;

    private const MAX_RELEASES = 100;

    protected $signature = 'releases:import
        {file : The JSON file of releases}
        {--connection=mysql : mysql, live or db3}
        {--apply : Write (default: show what would be written)}
        {--as= : The user id of the platform owner the import is made as (required with --apply)}
        {--i-confirm-db3 : Needed with --apply to write on live / db3}';

    protected $description = 'Dry run by default: put the releases of a JSON file into the release tables with the editor\'s own rules. --apply --as=<platform owner> writes; an existing version is kept.';

    public function handle(): int
    {
        $name = (string) $this->option('connection');
        $apply = (bool) $this->option('apply');

        $refusal = $this->refusal($name, $apply);

        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $releases = $this->read((string) $this->argument('file'));

        if ($releases === null) {
            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($name);

        try {
            return $this->process($releases, $name, $apply);
        } catch (Throwable $failure) {
            report($failure);
            $this->error('Stopped by an error: ' . $failure->getMessage());

            return self::FAILURE;
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    /** Why this run may not start, or null. */
    private function refusal(string $name, bool $apply): ?string
    {
        if (! in_array($name, self::CONNECTIONS, true) || ! is_array(config("database.connections.{$name}"))) {
            return "The connection \"{$name}\" is not one this command works on (" . implode(', ', self::CONNECTIONS) . '). Nothing was done.';
        }

        $as = $this->option('as');

        if ($apply && ($as === null || $as === '' || ! ctype_digit((string) $as) || (int) $as < 1)) {
            return 'Writing needs --as=<the user id of a platform owner>. Nothing was done.';
        }

        if ($apply && $this->isDb3($name) && ! $this->option('i-confirm-db3')) {
            return "\"{$name}\" is the shared live database (db3). Writing there needs --i-confirm-db3 as well as --apply, and the owner's go. Nothing was done.";
        }

        return null;
    }

    /** db3 by name, or by being the same host and database as one of them: a second name for the same server is still that server. */
    private function isDb3(string $name): bool
    {
        if (in_array($name, self::DB3, true)) {
            return true;
        }

        $mine = (array) config("database.connections.{$name}");

        foreach (self::DB3 as $db3) {
            $theirs = (array) config("database.connections.{$db3}");

            if (($mine['host'] ?? '') !== '' && ($mine['host'] ?? null) === ($theirs['host'] ?? null) && ($mine['database'] ?? null) === ($theirs['database'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<mixed>|null the releases of the file, or null with the reason printed */
    private function read(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("There is no readable file at {$path}. Nothing was done.");

            return null;
        }

        if (filesize($path) > self::MAX_BYTES) {
            $this->error('The file is larger than ' . (self::MAX_BYTES / 1048576) . ' MB. Nothing was done.');

            return null;
        }

        $text = (string) file_get_contents($path);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;

        try {
            $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error('The file is not valid JSON: ' . $e->getMessage() . '. Nothing was done.');

            return null;
        }

        if (! is_array($data) || ! isset($data['releases']) || ! is_array($data['releases']) || ! array_is_list($data['releases'])) {
            $this->error('The file must be {"releases": [ ... ]}. Nothing was done.');

            return null;
        }

        if (count($data['releases']) > self::MAX_RELEASES) {
            $this->error('The file has more than ' . self::MAX_RELEASES . ' releases. Nothing was done.');

            return null;
        }

        return $data['releases'];
    }

    /** @param list<mixed> $releases */
    private function process(array $releases, string $name, bool $apply): int
    {
        if (! $this->tablesExist()) {
            $this->error("The release tables are not on connection {$name}: run database/migrations/2027_01_26_090000_create_release_tables.php there first. Nothing was done.");

            return self::INVALID;
        }

        $actor = null;
        $as = $this->option('as');

        if ($as !== null && $as !== '') {
            $actor = ctype_digit((string) $as) ? Viewer::forUser((int) $as) : null;

            if ($actor === null || ! $actor->isOwner) {
                $this->error("User {$as} is not a platform owner on connection {$name}. Nothing was done.");

                return self::INVALID;
            }

            // an audit row needs the organisation of the person who acted (Viewer::forUser() reads it from the user's own row)
            if ($actor->tenant <= 0) {
                $this->error("User {$as} belongs to no organisation on connection {$name}, so what they do could not be recorded in the audit log. Nothing was done.");

                return self::INVALID;
            }
        }

        $this->line('releases:import - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . " on connection {$name}" . ($actor !== null ? ", as user {$actor->userId}" : '') . ', ' . count($releases) . ' release(s) in the file');

        $writer = new ReleaseWriter();
        $created = 0;
        $kept = 0;
        $refused = 0;
        $failed = 0;
        $seen = [];

        foreach ($releases as $position => $release) {
            $label = is_array($release) && is_string($release['version'] ?? null) && trim($release['version']) !== '' ? trim($release['version']) : '#' . ($position + 1);

            if (! is_array($release) || array_is_list($release) && $release !== []) {
                $this->line("  REFUSED   {$label}: a release must be an object");
                $refused++;

                continue;
            }

            if (isset($seen[$label])) {
                $this->line("  REFUSED   {$label}: the file lists this version twice");
                $refused++;

                continue;
            }
            $seen[$label] = true;

            $version = is_string($release['version'] ?? null) ? trim($release['version']) : null;

            if (ReleaseVersion::isValid($version) && $writer->versionExists($version)) {
                $this->line("  kept      {$label}: already there, left exactly as it is");
                $kept++;

                continue;
            }

            try {
                $plan = $writer->prepareImport($release);
            } catch (ReleaseInvalid $invalid) {
                $this->line("  REFUSED   {$label}");

                foreach ($invalid->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $this->line("              {$field}: {$message}");
                    }
                }

                $refused++;

                continue;
            }

            $what = $plan['status'] . ', ' . count($plan['items']) . ' change(s), ' . count($plan['docs']) . ' document(s)';

            if (! $apply) {
                $this->line("  would create  {$label}: {$what}");
                $created++;

                continue;
            }

            try {
                $id = $writer->import($actor, $plan);
                $this->line("  CREATED   {$label} (id {$id}): {$what}");
                $created++;
            } catch (ReleaseInvalid $invalid) {
                if (array_keys($invalid->errors()) === ['version'] && $writer->versionExists($plan['version'])) {
                    // somebody took the version between the check and the write: the existing one stays as it is
                    $this->line("  kept      {$label}: already there, left exactly as it is");
                    $kept++;
                } else {
                    $this->line("  REFUSED   {$label}");

                    foreach ($invalid->errors() as $field => $messages) {
                        foreach ($messages as $message) {
                            $this->line("              {$field}: {$message}");
                        }
                    }

                    $refused++;
                }
            } catch (Throwable $failure) {
                // the release is one transaction, so nothing of it was written; the ones after it are left alone until somebody has looked at why
                report($failure);
                $this->line("  FAILED    {$label}: nothing of it was written (" . mb_substr($failure->getMessage(), 0, 300) . '). Stopping here.');
                $failed++;

                break;
            }
        }

        $this->line(sprintf('%d %s, %d kept as they are, %d refused%s.', $created, $apply ? 'created' : 'would be created', $kept, $refused, $failed > 0 ? ", {$failed} failed" : ''));

        if ($apply) {
            $this->line('Summary saved: ' . $this->saveSummary($name, (int) $actor?->userId, $created, $kept, $refused, $failed));
        } else {
            $this->line('Nothing was written. Add --apply --as=<platform owner\'s user id> to write.');
        }

        return $refused + $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** One line per applied run, so there is a record that survives the screen. @return string where it went */
    private function saveSummary(string $connection, int $userId, int $created, int $kept, int $refused, int $failed): string
    {
        $directory = storage_path('app/releases-import');

        if (! is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        $file = $directory . DIRECTORY_SEPARATOR . 'summary.log';
        $line = now()->utc()->format('Y-m-d\TH:i:s\Z') . " connection={$connection} as={$userId} created={$created} kept={$kept} refused={$refused} failed={$failed} file=" . basename((string) $this->argument('file')) . "\n";

        return @file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false ? '(the summary line could not be saved)' : $file;
    }

    /** information_schema, not Schema::hasTable(): that throws on live's MariaDB 10.1. sqlite (the test database) has no information_schema. */
    private function tablesExist(): bool
    {
        foreach (['g2g_releases', 'g2g_release_items', 'g2g_release_docs'] as $table) {
            $exists = DB::getDriverName() === 'sqlite'
                ? Schema::hasTable($table)
                : DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];

            if (! $exists) {
                return false;
            }
        }

        return true;
    }
}
