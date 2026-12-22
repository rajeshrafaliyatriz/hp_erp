<?php

namespace App\Console\Commands\Concerns;

use App\Console\Commands\ProductMasterIsolateTenantsCommand;
use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoWriter;
use Illuminate\Support\Facades\DB;

/**
 * The host rule of the data commands (Docs/agentic-crm/DB-RULES.md): without --connection a command runs only on the dev host; any other host (live = db3) must be NAMED.
 * useConnection() applies it and makes the named connection the default for the rest of the run, so the domain classes (which use the default connection) read and write there.
 */
trait UsesNamedConnection
{
    /** @return string|null the refusal, or null when the run may go on (and the connection is now the default) */
    protected function useConnection(): ?string
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            return $refusal;
        }
        if ($explicit !== null) {
            config(['database.default' => $explicit]);
            DB::purge($explicit);
            DB::setDefaultConnection($explicit);
        }
        GeoCatalog::flush();
        GeoWriter::flush();

        return null;
    }
}
