<?php

namespace App\Domain\Releases;

use App\Domain\Audit\Audit;
use App\Domain\Releases\Errors\ReleaseConflict;
use App\Domain\Releases\Errors\ReleaseForbidden;
use App\Domain\Releases\Errors\ReleaseInvalid;
use App\Domain\Releases\Errors\ReleaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * EVERY WRITE TO A RELEASE (CONTRACT.md sections 3, 6 and 7): create, save, change status, delete, and the import.
 *
 * WHO. Only a platform owner. The route refuses everybody else first (404); this class refuses again, so no other caller (a command, a future route) can skip it.
 *
 * WHAT A WRITE IS. One transaction that changes the release and writes its audit event, so a change that did not save leaves no event and an event is never written for a change that
 * did not save. The audit row is written under the actor's OWN organisation (`tbluser.sub_institute_id`): an audit event needs an organisation, and a platform owner may have selected
 * another one in the request. An owner who has none cannot make a change that could not be recorded.
 *
 * WHAT IS NEVER TRUSTED. The status, the published and withdrawn moments, the source and who created what are set here, never read from the request: a save with `status: published`
 * in its body changes nothing about the status. The only way to publish is the status route, and the moment is the server's.
 *
 * `rev` IS THE GUARD AGAINST A SILENT OVERWRITE. A save carries the `rev` it read; the release row is locked, the number compared, and a different one answers "someone else changed
 * this release" (409) with nothing written. Every write bumps it. A save that changes nothing is not a write: it bumps nothing and records nothing (so pressing Save twice does not mark a
 * published release as revised twice). A change of status may carry the `rev` too (optional): the same guard, so a tab that is behind cannot publish or withdraw text it never saw.
 *
 * WHAT THE AUDIT LOG IS TOLD. The version, the move between statuses and counts: never a title, a line, a document or the reason for withdrawing (see audit()).
 *
 * WHAT A SAVE CARRIES. `items` and `docs` ABSENT mean unchanged; PRESENT mean the full new list, in the order sent (`sort_order` is the position, from 0): a row whose `id` is not in the
 * list is deleted, a row without an `id` is new, an `id` that is not this release's is refused.
 *
 * Every answer is what the reader would now say (`ReleaseReader::showById`), so what the editor shows after saving is what is stored.
 */
final class ReleaseWriter
{
    /** The only moves a status may make (CONTRACT.md section 3). */
    private const TRANSITIONS = [
        'draft' => ['upcoming', 'published'],
        'upcoming' => ['draft', 'published'],
        'published' => ['withdrawn'],
        'withdrawn' => ['published'],
    ];

    private const STATUSES = ['draft', 'upcoming', 'published', 'withdrawn'];

    private const IMPORT_STATUSES = ['draft', 'upcoming', 'published'];

    private const SOURCES = ['manual', 'github'];

    private const NOT_POSSIBLE = 'That change is not possible from here';

    private const LINE_COLUMNS = ['kind', 'module_link', 'module_label', 'title', 'detail', 'admin_action', 'refs'];

    private const DOC_COLUMNS = ['slug', 'title', 'module_link', 'module_label', 'body'];

    public function __construct(private readonly ?ReleaseReader $reader = null)
    {
    }

    // ─── create ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A new release, always a draft written by hand. `copy_docs_from` copies the documents (not the changes) of another release.
     *
     * @param  array<string, mixed>  $input  `{version, title, summary?, release_date?, copy_docs_from?}`
     * @return array<string, mixed>
     */
    public function create(Viewer $actor, array $input): array
    {
        $this->requireOwner($actor);
        $tenant = $this->auditTenant($actor);

        $problems = new ReleaseProblems();
        $plan = [
            'version' => ReleaseInput::version($input['version'] ?? null, 'version', $problems),
            'title' => ReleaseInput::text($input['title'] ?? null, 'title', 'title', ReleaseInput::MAX_TITLE, true, false, $problems),
            'summary' => ReleaseInput::text($input['summary'] ?? null, 'summary', 'summary', ReleaseInput::MAX_SUMMARY, false, true, $problems),
            'release_date' => ReleaseInput::date($input['release_date'] ?? null, 'release_date', $problems),
            'status' => 'draft',
            'source' => 'manual',
            'items' => [],
            'docs' => [],
        ];

        $copyFrom = null;
        if (array_key_exists('copy_docs_from', $input) && $input['copy_docs_from'] !== null && $input['copy_docs_from'] !== '') {
            $copyFrom = ReleaseInput::version($input['copy_docs_from'], 'copy_docs_from', $problems);
        }

        $problems->throwIfAny();

        $id = $this->translatingDuplicate(function () use ($actor, $tenant, $plan, $copyFrom): int {
            return DB::transaction(function () use ($actor, $tenant, $plan, $copyFrom): int {
                $source = null;

                if ($copyFrom !== null) {
                    $source = DB::table('g2g_releases')->where('version', $copyFrom)->first();

                    if ($source === null) {
                        throw ReleaseInvalid::field('copy_docs_from', 'That version does not exist');
                    }
                }

                $id = $this->insertRelease($actor, $plan, $now = $this->now());
                $copied = $source === null ? 0 : $this->copyDocs($actor, (int) $source->id, $id, $now);

                $this->audit('created', $tenant, $actor, $id, (string) $plan['version'], $now, 1, [
                    'status' => 'draft', 'source' => 'manual', 'documents' => $copied, 'copied_from' => $source === null ? null : (string) $source->version,
                ]);

                return $id;
            });
        });

        return $this->reader()->showById($actor, $id, true);
    }

    // ─── save ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Save the details, the changes and the documents of a draft, upcoming or published release.
     *
     * @param  array<string, mixed>  $input  `{rev, version?, title?, summary?, release_date?, items?, docs?}`
     * @return array<string, mixed>
     */
    public function update(Viewer $actor, int $id, array $input): array
    {
        $this->requireOwner($actor);
        $tenant = $this->auditTenant($actor);
        $rev = $this->revOf($input);

        // The version is the one unique thing a release has: a platform owner who takes it between this save's check ("is it free?") and its write is a plain refusal, as in create().
        $this->translatingDuplicate(fn () => DB::transaction(function () use ($actor, $tenant, $id, $rev, $input): void {
            $release = $this->lock($id);

            if ((int) $release->rev !== $rev) {
                throw new ReleaseConflict();
            }

            if ($release->status === 'withdrawn') {
                throw ReleaseInvalid::field('release', 'A withdrawn release cannot be edited. Restore it first');
            }

            $problems = new ReleaseProblems();
            $details = $this->detailChanges($release, $input, $problems);
            $catalogue = ModuleCatalogue::byKey();

            $items = null;
            $existingItems = [];
            if (array_key_exists('items', $input)) {
                $existingItems = $this->rowsById('g2g_release_items', $id);
                $items = $this->linesOf($input['items'], $existingItems, $catalogue, $problems);
            }

            $docs = null;
            $existingDocs = [];
            if (array_key_exists('docs', $input)) {
                $existingDocs = $this->rowsById('g2g_release_docs', $id);
                $docs = $this->docsOf($input['docs'], $existingDocs, $catalogue, $problems);
            }

            $problems->throwIfAny();

            $lineDiff = $items === null ? null : $this->diffLines($existingItems, $items);
            $docDiff = $docs === null ? null : $this->diffDocs($existingDocs, $docs);

            if ($details === [] && ! ($lineDiff['any'] ?? false) && ! ($docDiff['any'] ?? false)) {
                return;     // nothing differs: not a write, no new rev, no event
            }

            $now = $this->now();

            if ($lineDiff !== null && $lineDiff['any']) {
                $this->applyLines($id, $lineDiff, $now);
            }

            if ($docDiff !== null && $docDiff['any']) {
                $this->applyDocs($actor, $id, $docDiff, $now);
            }

            $set = $details + ['rev' => $rev + 1, 'updated_at' => $now, 'updated_by' => $actor->userId];
            $published = $release->status === 'published';

            if ($published) {
                $set += ['revised_at' => $now, 'revised_by' => $actor->userId];
            }

            $this->saveRelease($id, $rev, $set);

            $this->audit($published ? 'revised' : 'updated', $tenant, $actor, $id, (string) ($details['version'] ?? $release->version), (string) $release->created_at, $rev + 1, [
                'status' => (string) $release->status,
                'changed' => $this->describe($details, $lineDiff, $docDiff),
            ]);
        }));

        return $this->reader()->showById($actor, $id, true);
    }

    // ─── status ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Move a release along the one path a status may take. The server sets the moments.
     *
     * @return array<string, mixed>
     */
    public function setStatus(Viewer $actor, int $id, mixed $to, mixed $reason = null, mixed $rev = null): array
    {
        $this->requireOwner($actor);
        $tenant = $this->auditTenant($actor);

        $target = is_string($to) ? strtolower(trim($to)) : '';

        if (! in_array($target, self::STATUSES, true)) {
            throw ReleaseInvalid::field('to', 'Choose draft, upcoming, published or withdrawn');
        }

        // `rev` is optional here. A screen that sends the one it read is refused (409) when the release has changed since, so a second platform owner holding an old tab cannot publish or
        // withdraw text they never saw; a call that sends none (or null) makes the move as it always did. A `rev` that cannot be one is refused as it is on a save.
        $seen = $rev === null ? null : $this->usableRev($rev);

        DB::transaction(function () use ($actor, $tenant, $id, $target, $reason, $seen): void {
            $release = $this->lock($id);

            if ($seen !== null && (int) $release->rev !== $seen) {
                throw new ReleaseConflict();
            }

            $from = (string) $release->status;

            if (! in_array($target, self::TRANSITIONS[$from] ?? [], true)) {
                throw ReleaseInvalid::field('to', self::NOT_POSSIBLE);
            }

            $now = $this->now();
            $rev = (int) $release->rev;
            $date = $release->release_date === null || $release->release_date === '' ? null : substr((string) $release->release_date, 0, 10);
            $set = ['status' => $target, 'rev' => $rev + 1, 'updated_at' => $now, 'updated_by' => $actor->userId];
            $with = ['from' => $from, 'to' => $target];

            if ($from === 'draft' && $target === 'upcoming') {
                if ($date === null) {
                    throw ReleaseInvalid::field('release_date', 'Add a release date before scheduling this release');
                }

                $type = 'scheduled';
                $with['release_date'] = $date;
            } elseif ($target === 'draft') {
                $type = 'unscheduled';
            } elseif ($target === 'published' && $from !== 'withdrawn') {
                $type = 'published';
                $set += ['published_at' => $now, 'published_by' => $actor->userId, 'release_date' => $date ?? $this->today()];
            } elseif ($target === 'published') {
                // restored: the first publication stays as it was; the withdrawal is cleared and the restoration is a revision
                $type = 'restored';
                $set += [
                    'withdrawn_at' => null, 'withdrawn_by' => null, 'withdraw_reason' => null, 'revised_at' => $now, 'revised_by' => $actor->userId,
                ];

                if ($release->published_at === null) {
                    $set += ['published_at' => $now, 'published_by' => $actor->userId];
                }
            } else {
                $problems = new ReleaseProblems();
                $why = ReleaseInput::text($reason, 'reason', 'reason for withdrawing it', ReleaseInput::MAX_REASON, true, false, $problems);
                $problems->throwIfAny();

                // The reason is kept on the release, where platform owners read it. It is not in the audit event: the Audit Log is read by the administrators and auditors of an organisation.
                $type = 'withdrawn';
                $set += ['withdrawn_at' => $now, 'withdrawn_by' => $actor->userId, 'withdraw_reason' => $why];
            }

            $this->saveRelease($id, $rev, $set);
            $this->audit($type, $tenant, $actor, $id, (string) $release->version, (string) $release->created_at, $rev + 1, $with);
        });

        return $this->reader()->showById($actor, $id, true);
    }

    // ─── delete ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Delete a draft, its changes and its documents. A draft was never public; anything else is withdrawn, not deleted.
     *
     * @return array{deleted: bool}
     */
    public function delete(Viewer $actor, int $id): array
    {
        $this->requireOwner($actor);
        $tenant = $this->auditTenant($actor);

        DB::transaction(function () use ($actor, $tenant, $id): void {
            $release = $this->lock($id);

            if ($release->status !== 'draft') {
                throw ReleaseInvalid::field('release', 'Only a draft can be deleted. Withdraw a published release instead');
            }

            $lines = (int) DB::table('g2g_release_items')->where('release_id', $id)->count();
            $documents = (int) DB::table('g2g_release_docs')->where('release_id', $id)->count();

            DB::table('g2g_release_items')->where('release_id', $id)->delete();
            DB::table('g2g_release_docs')->where('release_id', $id)->delete();
            DB::table('g2g_releases')->where('id', $id)->delete();

            $this->audit('deleted', $tenant, $actor, $id, (string) $release->version, (string) $release->created_at, (int) $release->rev, [
                'changes' => $lines, 'documents' => $documents,
            ]);
        });

        return ['deleted' => true];
    }

    // ─── import ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Check one release of an import file with the SAME rules the editor uses, and say what it would become. Writes nothing (it reads the menu to name the modules), so a dry run and a
     * real run judge the same way.
     *
     * @param  array<string, mixed>  $release  `{version, title, summary?, release_date?, status?, source?, items?, docs?}`
     * @return array<string, mixed>  the plan `import()` writes
     *
     * @throws ReleaseInvalid with the field paths of the file's own release
     */
    public function prepareImport(array $release): array
    {
        $problems = new ReleaseProblems();

        $version = ReleaseInput::version($release['version'] ?? null, 'version', $problems);
        $title = ReleaseInput::text($release['title'] ?? null, 'title', 'title', ReleaseInput::MAX_TITLE, true, false, $problems);
        $summary = ReleaseInput::text($release['summary'] ?? null, 'summary', 'summary', ReleaseInput::MAX_SUMMARY, false, true, $problems);
        $date = ReleaseInput::date($release['release_date'] ?? null, 'release_date', $problems);

        $status = $release['status'] ?? 'draft';
        $source = $release['source'] ?? 'manual';

        if (! is_string($status) || ! in_array($status, self::IMPORT_STATUSES, true)) {
            $problems->add('status', 'Use draft, upcoming or published');
            $status = 'draft';
        }

        if (! is_string($source) || ! in_array($source, self::SOURCES, true)) {
            $problems->add('source', 'Use manual or github');
            $source = 'manual';
        }

        if ($status === 'upcoming' && $date === null) {
            $problems->add('release_date', 'An upcoming release needs a release date');
        }

        $catalogue = ModuleCatalogue::byKey();
        $items = array_key_exists('items', $release) ? $this->linesOf($release['items'], [], $catalogue, $problems) : [];
        $docs = array_key_exists('docs', $release) ? $this->docsOf($release['docs'], [], $catalogue, $problems) : [];

        $problems->throwIfAny();

        return [
            'version' => $version,
            'title' => $title,
            'summary' => $summary,
            'release_date' => $date,
            'status' => $status,
            'source' => $source,
            'items' => $items,
            'docs' => $docs,
        ];
    }

    /** Is there already a release with this version? (The import leaves an existing one exactly as it is.) */
    public function versionExists(string $version): bool
    {
        return DB::table('g2g_releases')->where('version', $version)->exists();
    }

    /**
     * Write a release the plan describes, with its changes and documents, in ONE transaction, and the audit events. The caller has checked that the version is free; a race that
     * takes it first is refused as a plain "already exists", never overwritten.
     *
     * @param  array<string, mixed>  $plan  from prepareImport()
     * @return int the new release's id
     */
    public function import(Viewer $actor, array $plan): int
    {
        $this->requireOwner($actor);
        $tenant = $this->auditTenant($actor);

        return $this->translatingDuplicate(function () use ($actor, $tenant, $plan): int {
            return DB::transaction(function () use ($actor, $tenant, $plan): int {
                $id = $this->insertRelease($actor, $plan, $now = $this->now());

                $lines = $this->diffLines([], $plan['items']);
                $docs = $this->diffDocs([], $plan['docs']);
                $this->applyLines($id, $lines, $now);
                $this->applyDocs($actor, $id, $docs, $now);

                $with = ['status' => $plan['status'], 'source' => $plan['source'], 'changes' => count($plan['items']), 'documents' => count($plan['docs']), 'imported' => 'yes'];
                $this->audit('created', $tenant, $actor, $id, (string) $plan['version'], $now, 1, $with);

                if ($plan['status'] === 'published') {
                    $this->audit('published', $tenant, $actor, $id, (string) $plan['version'], $now, 1, ['from' => 'draft', 'to' => 'published', 'imported' => 'yes']);
                } elseif ($plan['status'] === 'upcoming') {
                    $this->audit('scheduled', $tenant, $actor, $id, (string) $plan['version'], $now, 1, ['from' => 'draft', 'to' => 'upcoming', 'release_date' => (string) $plan['release_date'], 'imported' => 'yes']);
                }

                return $id;
            });
        });
    }

    // ─── details ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The release columns a save changes: only the keys the request carried, and only when the value differs from the stored one.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>  column => new value
     */
    private function detailChanges(object $release, array $input, ReleaseProblems $problems): array
    {
        $set = [];

        if (array_key_exists('version', $input)) {
            $version = ReleaseInput::version($input['version'], 'version', $problems);

            if ($version !== null && $version !== (string) $release->version) {
                if (! in_array((string) $release->status, ['draft', 'upcoming'], true)) {
                    $problems->add('version', 'The version of a published release cannot be changed');
                } elseif (DB::table('g2g_releases')->where('version', $version)->where('id', '<>', $release->id)->exists()) {
                    $problems->add('version', 'That version already exists');
                } else {
                    $parts = ReleaseVersion::parse($version);
                    $set += ['version' => $version, 'ver_major' => $parts['major'], 'ver_minor' => $parts['minor'], 'ver_patch' => $parts['patch']];
                }
            }
        }

        if (array_key_exists('title', $input)) {
            $title = ReleaseInput::text($input['title'], 'title', 'title', ReleaseInput::MAX_TITLE, true, false, $problems);

            if ($title !== null && $title !== (string) $release->title) {
                $set['title'] = $title;
            }
        }

        if (array_key_exists('summary', $input)) {
            $summary = ReleaseInput::text($input['summary'], 'summary', 'summary', ReleaseInput::MAX_SUMMARY, false, true, $problems);
            $stored = $release->summary === null || $release->summary === '' ? null : (string) $release->summary;

            if ($summary !== $stored) {
                $set['summary'] = $summary;
            }
        }

        $storedDate = $release->release_date === null || $release->release_date === '' ? null : substr((string) $release->release_date, 0, 10);
        $date = $storedDate;

        if (array_key_exists('release_date', $input)) {
            $date = ReleaseInput::date($input['release_date'], 'release_date', $problems);

            if ($date !== $storedDate) {
                $set['release_date'] = $date;
            }
        }

        if ($date === null && in_array((string) $release->status, ['upcoming', 'published'], true)) {
            $problems->add('release_date', $release->status === 'upcoming' ? 'An upcoming release needs a release date' : 'A published release needs a release date');
        }

        return $set;
    }

    // ─── changes and documents ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<int, object>  $existing
     * @param  array<string, array{link: string, label: string}>  $catalogue
     * @return list<array<string, mixed>>
     */
    private function linesOf(mixed $raw, array $existing, array $catalogue, ReleaseProblems $problems): array
    {
        $list = ReleaseInput::list($raw, 'items', ReleaseInput::MAX_ITEMS, 'changes', $problems);
        $lines = [];
        $seen = [];

        foreach ($list ?? [] as $position => $entry) {
            $line = ReleaseInput::line($entry, "items.{$position}", $existing, $catalogue, $problems);

            if ($line === null) {
                continue;
            }

            if ($line['id'] !== null) {
                if (isset($seen[$line['id']])) {
                    $problems->add("items.{$position}.id", 'That change is in the list twice');
                }
                $seen[$line['id']] = true;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param  array<int, object>  $existing
     * @param  array<string, array{link: string, label: string}>  $catalogue
     * @return list<array<string, mixed>>
     */
    private function docsOf(mixed $raw, array $existing, array $catalogue, ReleaseProblems $problems): array
    {
        $list = ReleaseInput::list($raw, 'docs', ReleaseInput::MAX_DOCS, 'documents', $problems);
        $docs = [];
        $seen = [];

        foreach ($list ?? [] as $position => $entry) {
            $doc = ReleaseInput::doc($entry, "docs.{$position}", $existing, $catalogue, $problems);

            if ($doc === null) {
                continue;
            }

            if ($doc['id'] !== null) {
                if (isset($seen[$doc['id']])) {
                    $problems->add("docs.{$position}.id", 'That document is in the list twice');
                }
                $seen[$doc['id']] = true;
            }

            $docs[] = $doc;
        }

        return ReleaseInput::assignSlugs($docs, $existing, $problems);
    }

    /**
     * What a new list of changes does to the stored ones.
     *
     * @param  array<int, object>  $existing
     * @param  list<array<string, mixed>>  $plan
     * @return array{any: bool, removed: list<int>, added: list<array<string, mixed>>, changed: array<int, array<string, mixed>>}
     */
    private function diffLines(array $existing, array $plan): array
    {
        $kept = [];
        $added = [];
        $changed = [];

        foreach ($plan as $position => $line) {
            $row = ['sort_order' => $position] + array_intersect_key($line, array_flip(self::LINE_COLUMNS));

            if ($line['id'] === null) {
                $added[] = $row;

                continue;
            }

            $kept[] = $line['id'];

            if (! $this->same($existing[$line['id']], $row, self::LINE_COLUMNS)) {
                $changed[$line['id']] = $row;
            }
        }

        $removed = array_values(array_diff(array_keys($existing), $kept));

        return ['any' => $removed !== [] || $added !== [] || $changed !== [], 'removed' => $removed, 'added' => $added, 'changed' => $changed];
    }

    /**
     * @param  array<int, object>  $existing
     * @param  list<array<string, mixed>>  $plan
     * @return array{any: bool, removed: list<int>, added: list<array<string, mixed>>, changed: array<int, array<string, mixed>>, moved: list<int>}
     */
    private function diffDocs(array $existing, array $plan): array
    {
        $kept = [];
        $added = [];
        $changed = [];
        $moved = [];

        foreach ($plan as $position => $doc) {
            $row = ['sort_order' => $position] + array_intersect_key($doc, array_flip(self::DOC_COLUMNS));

            if ($doc['id'] === null) {
                $added[] = $row;

                continue;
            }

            $kept[] = $doc['id'];

            if (! $this->same($existing[$doc['id']], $row, self::DOC_COLUMNS)) {
                $changed[$doc['id']] = $row;

                if ((string) $existing[$doc['id']]->slug !== $row['slug']) {
                    $moved[] = $doc['id'];
                }
            }
        }

        $removed = array_values(array_diff(array_keys($existing), $kept));

        return ['any' => $removed !== [] || $added !== [] || $changed !== [], 'removed' => $removed, 'added' => $added, 'changed' => $changed, 'moved' => $moved];
    }

    /** @param array<string, mixed> $diff */
    private function applyLines(int $releaseId, array $diff, string $now): void
    {
        if ($diff['removed'] !== []) {
            DB::table('g2g_release_items')->where('release_id', $releaseId)->whereIn('id', $diff['removed'])->delete();
        }

        foreach ($diff['changed'] as $id => $row) {
            DB::table('g2g_release_items')->where('release_id', $releaseId)->where('id', $id)->update($row + ['updated_at' => $now]);
        }

        foreach (array_chunk($diff['added'], 100) as $chunk) {
            DB::table('g2g_release_items')->insert(array_map(fn (array $row) => $row + ['release_id' => $releaseId, 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
    }

    /** @param array<string, mixed> $diff */
    private function applyDocs(Viewer $actor, int $releaseId, array $diff, string $now): void
    {
        if ($diff['removed'] !== []) {
            DB::table('g2g_release_docs')->where('release_id', $releaseId)->whereIn('id', $diff['removed'])->delete();
        }

        // Two documents may swap addresses in one save. The address is unique inside a release, so the ones that move first step aside to a name no real address can have.
        foreach ($diff['moved'] as $id) {
            DB::table('g2g_release_docs')->where('release_id', $releaseId)->where('id', $id)->update(['slug' => '~' . $id]);
        }

        foreach ($diff['changed'] as $id => $row) {
            DB::table('g2g_release_docs')->where('release_id', $releaseId)->where('id', $id)->update($row + ['updated_by' => $actor->userId, 'updated_at' => $now]);
        }

        // One statement per document: a body may be 200,000 characters, and several together could pass the server's packet limit (live is MariaDB 10.1).
        foreach ($diff['added'] as $row) {
            DB::table('g2g_release_docs')->insert($row + ['release_id' => $releaseId, 'created_by' => $actor->userId, 'updated_by' => $actor->userId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /** The documents (not the changes) of one release, copied into another. @return int how many */
    private function copyDocs(Viewer $actor, int $fromId, int $toId, string $now): int
    {
        $docs = DB::table('g2g_release_docs')->where('release_id', $fromId)->orderBy('sort_order')->orderBy('id')->get();

        // One statement per document, for the packet limit (see applyDocs).
        foreach ($docs as $doc) {
            DB::table('g2g_release_docs')->insert([
                'release_id' => $toId, 'slug' => $doc->slug, 'title' => $doc->title, 'module_link' => $doc->module_link, 'module_label' => $doc->module_label, 'body' => $doc->body,
                'sort_order' => (int) $doc->sort_order, 'created_by' => $actor->userId, 'updated_by' => $actor->userId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $docs->count();
    }

    /**
     * Does a stored row already say what the new one says? Text is compared as text (an empty string and null are the same "nothing"), the position as a number.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $columns
     */
    private function same(object $stored, array $row, array $columns): bool
    {
        if ((int) $stored->sort_order !== (int) $row['sort_order']) {
            return false;
        }

        foreach ($columns as $column) {
            $old = $stored->{$column} ?? null;
            $new = $row[$column] ?? null;

            if (($old === '' ? null : $old) !== ($new === '' ? null : $new)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<int, object> a release's rows of one table by id */
    private function rowsById(string $table, int $releaseId): array
    {
        $rows = [];

        foreach (DB::table($table)->where('release_id', $releaseId)->get() as $row) {
            $rows[(int) $row->id] = $row;
        }

        return $rows;
    }

    // ─── the release row ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $plan
     */
    private function insertRelease(Viewer $actor, array $plan, string $now): int
    {
        $parts = ReleaseVersion::parse((string) $plan['version']);
        $published = $plan['status'] === 'published';

        return (int) DB::table('g2g_releases')->insertGetId([
            'version' => $plan['version'],
            'ver_major' => $parts['major'],
            'ver_minor' => $parts['minor'],
            'ver_patch' => $parts['patch'],
            'title' => $plan['title'],
            'summary' => $plan['summary'],
            'status' => $plan['status'],
            'release_date' => $plan['release_date'] ?? ($published ? $this->today() : null),
            'published_at' => $published ? $now : null,
            'published_by' => $published ? $actor->userId : null,
            'rev' => 1,
            'source' => $plan['source'],
            'created_by' => $actor->userId,
            'updated_by' => $actor->userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Save the release row under the `rev` that was read. The row is locked, so a different one here means the code is wrong, not that somebody was quick: it still refuses to write.
     *
     * @param  array<string, mixed>  $set
     */
    private function saveRelease(int $id, int $rev, array $set): void
    {
        if (DB::table('g2g_releases')->where('id', $id)->where('rev', $rev)->update($set) !== 1) {
            throw new ReleaseConflict();
        }
    }

    private function lock(int $id): object
    {
        $row = DB::table('g2g_releases')->where('id', $id)->lockForUpdate()->first();

        if ($row === null) {
            throw new ReleaseNotFound();
        }

        return $row;
    }

    /** @param array<string, mixed> $input */
    private function revOf(array $input): int
    {
        return $this->usableRev($input['rev'] ?? null);
    }

    /** A `rev` as a screen sends it: a whole number from 1 (one typed into a form may arrive as text). Anything else is "reload and try again". */
    private function usableRev(mixed $rev): int
    {
        if (is_string($rev) && $rev !== '' && strlen($rev) <= 9 && ctype_digit($rev)) {
            $rev = (int) $rev;
        }

        if (! is_int($rev) || $rev < 1) {
            throw ReleaseInvalid::field('rev', 'Reload the release and try again');
        }

        return $rev;
    }

    // ─── who, when, audit ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function requireOwner(Viewer $actor): void
    {
        if (! $actor->isOwner) {
            throw new ReleaseForbidden();
        }
    }

    /**
     * The organisation an audit row is written under: the actor's OWN (`tbluser.sub_institute_id`), never the one the request selected. An audit event needs an organisation greater
     * than zero; a person who has none cannot make a change that could not be recorded, and is told so before anything is written.
     */
    private function auditTenant(Viewer $actor): int
    {
        $tenant = (int) DB::table('tbluser')->where('id', $actor->userId)->value('sub_institute_id');

        if ($tenant <= 0) {
            throw ReleaseInvalid::field('release', 'Your account is not part of an organisation, so this change cannot be recorded');
        }

        return $tenant;
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    /** Today, as the people who publish read it (the audit log's display zone), not the server's: a release published at 2 a.m. in India is dated that day. */
    private function today(): string
    {
        return now((string) config('audit.display_timezone', 'UTC'))->toDateString();
    }

    /**
     * One audit event, written inside the transaction of the change it records. The key is one real action: the release's id, the moment it was created (an id can be handed out
     * again on the older MariaDB) and the `rev` the action produced, so the same action twice is one event and two real actions are two.
     *
     * WHAT AN EVENT CARRIES is the version, the move from one status to another and counts, and nothing a person typed: never the title, the summary, a change, a document or the reason
     * for withdrawing. The Audit Log of an organisation is read by its administrators and auditors, and a draft, like the reason a release was withdrawn, is for platform owners (the
     * reason is on the release, in `withdraw_reason`). The subject is "Release 1.2.0". So a caller passes a version and facts that are numbers and plain words, never text.
     *
     * @param  array<string, mixed>  $with
     */
    private function audit(string $type, int $tenant, Viewer $actor, int $id, string $version, string $createdAt, int $rev, array $with): void
    {
        Audit::event('releases.' . $type)
            ->tenant($tenant)->actor($actor->userId)
            ->subject('release', $id, 'Release ' . $version)
            ->with(['version' => $version, 'rev' => $rev] + $with)
            ->idempotency('releases.' . $type . ':' . $id . ':' . $createdAt . ':' . $rev)
            ->write();
    }

    /**
     * What a save changed, in plain words, for the audit sentence ("title, 2 changes added, 1 document edited").
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>|null  $lines
     * @param  array<string, mixed>|null  $docs
     */
    private function describe(array $details, ?array $lines, ?array $docs): string
    {
        $words = [];

        foreach (['version' => 'version', 'title' => 'title', 'summary' => 'summary', 'release_date' => 'release date'] as $column => $name) {
            if (array_key_exists($column, $details)) {
                $words[] = $name;
            }
        }

        foreach ([['change', $lines], ['document', $docs]] as [$noun, $diff]) {
            if ($diff === null) {
                continue;
            }

            foreach ([['added', count($diff['added'])], ['edited', count($diff['changed'])], ['removed', count($diff['removed'])]] as [$what, $count]) {
                if ($count > 0) {
                    $words[] = $count . ' ' . $noun . ($count === 1 ? '' : 's') . ' ' . $what;
                }
            }
        }

        return implode(', ', $words);
    }

    /** The version is the only unique thing a release has: a race for the same version is a plain refusal, not a server error. Any other failure goes on as it was. */
    private function translatingDuplicate(callable $work): mixed
    {
        try {
            return $work();
        } catch (QueryException $e) {
            $message = $e->getMessage();

            if ((string) $e->getCode() === '23000' && (str_contains($message, 'g2g_rel_version_uq') || str_contains($message, 'g2g_releases.version'))) {
                throw ReleaseInvalid::field('version', 'That version already exists');
            }

            throw $e;
        }
    }

    private function reader(): ReleaseReader
    {
        return $this->reader ?? new ReleaseReader();
    }
}
