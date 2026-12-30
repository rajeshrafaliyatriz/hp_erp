<?php

namespace App\Console\Commands;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\MasterSetupAudit;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives the organisations the owner names the product's own starter ladder (Master Setup > Designations and grades, the one-click example "G1 to G5": G1 Trainee, G2 Executive, G3 Senior
 * Executive, G4 Manager, G5 Senior Manager), so the Grade box on Add / Edit Employee shows for them. A DRY RUN BY DEFAULT. S1, 30 Dec 2026, at the owner's order ("db3 live kr ane ladder add kri de").
 *
 *   php artisan master-setup:seed-grade-ladder --org=2 --org=6                                          what would happen on the dev host; writes nothing
 *   php artisan master-setup:seed-grade-ladder --org=2 --org=6 --connection=live                         the same on live (db3); still writes nothing
 *   php artisan master-setup:seed-grade-ladder --org=2 --org=6 --connection=live --apply --confirm-live  saves the ladder, one transaction per organisation
 *   php artisan master-setup:seed-grade-ladder --org=2 --org=6 --connection=live --undo --apply --confirm-live   takes it back (saves an empty list)
 *
 * It goes through the SAME path as the Master Setup screen (`DesignationGradesArea::normalise` for the words and the codes the server makes, `PolicyStore::append` for the version,
 * `MasterSetupAudit::version` for the audit entry, all inside one transaction), so the saved version, its history and its audit entry are exactly what HR saving the example by hand would leave.
 * The one difference is the writer: nobody is signed in, so the version has no `created_by` and the audit entry says "The system"; the note on the version says why.
 *
 * What it does NOT do. It never replaces a list: an organisation that has ANY saved version of the ladder (even an empty one, which is how HR goes back to "no list") is left alone, so nothing is
 * ever made behind HR's back and a second run changes nothing. It never touches a person: a ladder alone moves no grade, no probation and no notice (a grade rule in Probation and notice is HR's
 * to write). It saves nothing for an organisation the owner did not name: there is no "all".
 *
 * `--undo` saves an empty list, which is "no list" (the store is append-only: nothing is ever deleted), and only where the newest version is the one this command saved, so a ladder HR has edited since
 * is never taken away. Without --connection only the dev host is used; --apply on any other host also needs --confirm-live.
 */
class MasterSetupSeedGradeLadderCommand extends Command
{
    /** The note this command writes on the version it saves: `--undo` finds its own version by it. */
    public const NOTE = 'Starter ladder G1 to G5, added at the owner\'s request (S1, 30 Dec 2026).';

    /** The note on the empty version `--undo` saves. */
    public const UNDO_NOTE = 'Starter ladder taken back at the owner\'s request (no list again).';

    protected $signature = 'master-setup:seed-grade-ladder
        {--org=* : an organisation to give the starter ladder (a whole number above 0); name every one, there is no "all"}
        {--undo : take the starter ladder back instead (an empty list), where it is still the newest version}
        {--apply : write (default: a dry run that only says what would happen)}
        {--connection= : the database connection to use; without it only the dev host is allowed}
        {--confirm-live : needed with --apply on any host other than the dev host}';

    protected $description = 'Give the named organisations the starter grade ladder (G1 to G5) the way the Master Setup screen would. Dry run by default.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));

        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $name = $explicit ?? (string) config('database.default');
        $config = (array) config('database.connections.' . $name);
        $host = (string) ($config['host'] ?? $name);
        $onDev = in_array((string) ($config['driver'] ?? ''), ['mysql', 'mariadb'], true) ? $host === ProductMasterCheckCommand::DEV_HOST : true;
        $apply = (bool) $this->option('apply');
        $undo = (bool) $this->option('undo');

        if ($apply && ! $onDev && ! $this->option('confirm-live')) {
            $this->error("--apply on host '{$host}' needs --confirm-live (the dev host does not).");

            return self::INVALID;
        }

        $orgs = [];
        foreach ((array) $this->option('org') as $given) {
            if (! ctype_digit((string) $given) || (int) $given <= 0) {
                $this->error("--org must be an organisation id (a whole number above 0), not '{$given}'.");

                return self::INVALID;
            }
            $orgs[(int) $given] = true;
        }
        $orgs = array_keys($orgs);
        if ($orgs === []) {
            $this->error('Name the organisations with --org=<id> (one or more). There is no "all".');

            return self::INVALID;
        }

        // The Master Setup classes ask the default connection: point it at the host named, for this process only.
        DB::setDefaultConnection($name);
        config(['database.default' => $name]);

        $this->line(($apply ? 'APPLY' : 'DRY RUN') . ($undo ? ' (undo)' : '') . " on '{$name}' (host {$host})");

        $failed = false;
        foreach ($orgs as $org) {
            try {
                $failed = ! $this->one($org, $apply, $undo) || $failed;
            } catch (PolicyException $e) {
                $this->error("  organisation {$org}: refused: " . $e->getMessage() . ' ' . json_encode($e->fields, JSON_UNESCAPED_UNICODE));
                $failed = true;
            }
        }

        if (! $apply) {
            $this->line('Nothing was written.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return bool false when the organisation does not exist */
    private function one(int $org, bool $apply, bool $undo): bool
    {
        $name = DB::table('school_setup')->where('id', $org)->whereNull('deleted_at')->value('SchoolName');
        if ($name === null) {
            $this->error("  organisation {$org}: there is no such organisation here.");

            return false;
        }

        $store = app(PolicyStore::class);
        $area = new DesignationGradesArea();
        $history = $store->history($org, DesignationGrades::AREA, Scope::ORGANISATION, '', 200);
        $newest = $history[0] ?? null;
        $label = "  organisation {$org} ({$name}):";
        $today = TenantClock::today($org);

        if ($undo) {
            if ($newest === null || $newest->note !== self::NOTE) {
                $this->line("{$label} the newest version of the ladder is not the starter this command saved: left alone.");

                return true;
            }
            $this->line("{$label} " . ($apply ? 'takes back' : 'would take back') . " the starter ladder (version {$newest->versionNo}); the organisation goes back to no list.");
            if ($apply) {
                $this->save($area, $store, $org, ['grades' => []], $today, self::UNDO_NOTE);
                $this->line('    saved: no list again. The list HR sees: ' . $this->words($org));
            }

            return true;
        }

        if ($newest !== null) {
            $this->line("{$label} already has a saved ladder (version {$newest->versionNo}, from {$newest->effectiveFrom}): left alone.");

            return true;
        }

        $payload = $area->normalise($org, ['grades' => $area->presets()[0]['rules']['grades']]);
        $steps = DesignationGrades::resolved($payload);
        $this->line("{$label} " . ($apply ? 'saves' : 'would save') . ' the ladder, from ' . $today . ': ' . implode(', ', array_map(static fn (array $s): string => $s['code'] . ' = ' . $s['grade'] . ($s['designation'] !== null ? ' ' . $s['designation'] : ''), $steps)));

        $holding = $this->peopleHoldingAStepWord($org, $steps);
        $this->line('    people whose recorded level already reads as one of these grades: ' . $holding . ($holding > 0 ? ' (they would have that grade from now on)' : ' (nobody: the ladder changes nobody\'s grade)'));

        if ($apply) {
            $version = $this->save($area, $store, $org, $payload, $today, self::NOTE);
            $this->line("    saved: version {$version->versionNo}. The list HR sees: " . $this->words($org));
            $this->line("    undo: php artisan master-setup:seed-grade-ladder --org={$org} --undo --apply (with the same --connection / --confirm-live)");
        }

        return true;
    }

    /** One version, its audit entry, in one transaction (what the screen does). @param array<string, mixed> $payload */
    private function save(DesignationGradesArea $area, PolicyStore $store, int $org, array $payload, string $today, string $note): Version
    {
        return DB::transaction(function () use ($area, $store, $org, $payload, $today, $note): Version {
            $before = $store->inForce($org, DesignationGrades::AREA, Scope::ORGANISATION, '', $today);
            $version = $store->append($org, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $today, $today, $note, null);

            (new MasterSetupAudit())->version(
                $org, null, $area, $version, 'the whole organisation',
                $before?->payload ? $area->sentences($org, $before->payload) : [],
                $area->sentences($org, $payload),
            );

            return $version;
        });
    }

    /** The ladder the readers see now (the same reader the screens use), as words. */
    private function words(int $org): string
    {
        $steps = (new DesignationGrades())->steps($org);

        return $steps === [] ? 'no list' : implode(', ', array_map(static fn (array $s): string => $s['grade'], $steps));
    }

    /**
     * How many people already hold, in the `level` of their first live `org_designation` row, the code or the words of a step of this ladder: they would have that grade the moment the ladder exists.
     * Zero when the host has no such table.
     *
     * @param  list<array{code: string, grade: string, designation: ?string}>  $steps
     */
    private function peopleHoldingAStepWord(int $org, array $steps): int
    {
        try {
            $rows = DB::table('org_designation')->where('sub_institute_id', $org)->whereNull('deleted_at')->orderBy('id')->get(['user_id', 'level']);
        } catch (\Illuminate\Database\QueryException) {
            return 0;
        }

        $seen = [];
        $n = 0;
        foreach ($rows as $row) {
            if (isset($seen[$row->user_id])) {
                continue;
            }
            $seen[$row->user_id] = true;
            $n += DesignationGrades::codeOf($steps, $row->level) !== null ? 1 : 0;
        }

        return $n;
    }
}
