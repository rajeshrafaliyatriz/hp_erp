<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * The options every HAND-RUN command of the Talent interviewer programme shares (wave 4, slice S8b, 26 Dec 2026): `talent:resumes-private`, `talent:candidate-erase`,
 * `talent:candidate-retention`. Their safety rules are the same, so the code that reads them is one:
 *
 *   --tenant=<id>   REQUIRED, one organisation's number; "all" and a blank are refused (nothing is written for an organisation nobody named);
 *   --apply         the ONLY way to write. Without it the command is a dry run and writes, deletes and changes nothing; `--dry-run` says so out loud and is accepted with no other meaning;
 *   --limit=<n>     caps what one run does, within a stated range;
 *   output          counts and numbers only. Never a name, an e-mail address, a mobile number or a file name.
 *
 * Each method prints ONE plain error line and answers null when the option is wrong, so the command can stop with `self::INVALID` before it touches anything.
 */
trait ParsesHandRunOptions
{
    protected function handRunTenant(): ?int
    {
        $raw = trim((string) $this->option('tenant'));

        if ($raw === '') {
            $this->error('Name the organisation: --tenant=<its id>. This command never runs on every organisation at once.');

            return null;
        }

        if (! ctype_digit($raw) || (int) $raw <= 0) {
            $this->error('--tenant must be one organisation\'s id (a whole number above 0). "all" is not accepted.');

            return null;
        }

        return (int) $raw;
    }

    /** True to write (`--apply`), false for a dry run (the default); null when `--apply` and `--dry-run` were both given. */
    protected function handRunApply(): ?bool
    {
        $apply = (bool) $this->option('apply');

        if ($apply && (bool) $this->option('dry-run')) {
            $this->error('Choose --dry-run or --apply, not both. Without --apply nothing is written.');

            return null;
        }

        return $apply;
    }

    /** A whole-number option inside `[$min, $max]`; `$default` when it was not given; null (after an error line) when it is not a number in range. */
    protected function handRunNumber(string $option, int $default, int $min, int $max): ?int
    {
        $text = trim((string) ($this->option($option) ?? ''));

        if ($text === '') {
            return $default;
        }

        if (! ctype_digit($text) || (int) $text < $min || (int) $text > $max) {
            $this->error('--' . $option . ' must be a whole number from ' . $min . ' to ' . $max . '.');

            return null;
        }

        return (int) $text;
    }

    /** The first line of a run: which database it is on and whether it writes. */
    protected function handRunHeader(bool $apply): void
    {
        $this->line(($apply ? 'WRITING to ' : 'DRY RUN on ') . DB::connection()->getName() . ' / ' . DB::connection()->getDatabaseName() . ($apply ? '.' : ': nothing is written, deleted or changed.'));
    }
}
