<?php

namespace App\Domain\AI\ModuleAutomation;

use RuntimeException;

/**
 * Where G2G keeps its generated automations: one JSON file per automation under `storage/app/ai/g2g_automations/{institute}/`.
 * No database table is added or touched (the platform's rule is code-level only), and a file outlives the cache.
 *
 * Life of an automation:  proposed -> (tested) -> approved -> active <-> paused -> removed.
 *   - `activate` needs the blueprint to be valid, a successful preview, and an administrator's approval, in that order;
 *   - one automation is active per module per institute;
 *   - `destroy` moves the file to `_removed/` rather than deleting it.
 * Everything is keyed by the institute, so one institute can never read or change another's.
 */
final class G2gAutomationStore
{
    public const STATES = ['proposed', 'approved', 'active', 'paused'];

    public function __construct(private readonly ?string $root = null)
    {
    }

    private function dir(int $inst): string
    {
        $root = $this->root ?? (string) (config('ai.orchestration.automation_path') ?: storage_path('app/ai/g2g_automations'));
        $dir = rtrim($root, '/\\') . '/' . $inst;
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('The automation folder could not be created.');
        }

        return $dir;
    }

    private function file(int $inst, string $id): string
    {
        if (preg_match('/^[a-z0-9_\-]{3,80}$/i', $id) !== 1) {
            throw new RuntimeException('That is not an automation id.');
        }

        return $this->dir($inst) . '/' . $id . '.json';
    }

    /** @return array<string, mixed>|null */
    public function find(int $inst, string $id): ?array
    {
        $f = $this->file($inst, $id);

        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: null) : null;
    }

    /** @return array<int, array<string, mixed>> newest first */
    public function all(int $inst): array
    {
        $out = [];
        foreach (glob($this->dir($inst) . '/*.json') ?: [] as $f) {
            $a = json_decode((string) file_get_contents($f), true);
            if (is_array($a)) {
                $out[] = $a;
            }
        }
        usort($out, static fn ($x, $y) => strcmp((string) ($y['created_at'] ?? ''), (string) ($x['created_at'] ?? '')));

        return $out;
    }

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $validation @return array<string,mixed> */
    public function propose(int $inst, int $userId, array $blueprint, array $validation): array
    {
        $id = (string) $blueprint['module'] . '-' . bin2hex(random_bytes(4));
        $a = [
            'id' => $id,
            'module' => (string) $blueprint['module'],
            'institute' => $inst,
            'status' => 'proposed',
            'blueprint' => $blueprint,
            'validation' => $validation,
            'preview' => null,
            'created_by' => $userId,
            'created_at' => now()->toIso8601String(),
            'history' => [['at' => now()->toIso8601String(), 'by' => $userId, 'event' => 'proposed']],
        ];

        return $this->save($inst, $a);
    }

    /**
     * The data change the person asked for, kept with the proposal. It is only a wish here: G2gChangeService checks it again,
     * previews the rows and needs its own approval.
     *
     * @param  array<string,mixed>  $change
     * @return array<string,mixed>
     */
    public function requestChange(int $inst, string $id, array $change): array
    {
        $a = $this->need($inst, $id, ['proposed']);
        $a['requested_change'] = $change;

        return $this->save($inst, $a);
    }

    /** @param array<string,mixed> $preview @return array<string,mixed> */
    public function recordPreview(int $inst, string $id, array $preview, int $userId): array
    {
        $a = $this->need($inst, $id, ['proposed', 'approved']);
        $a['preview'] = $preview;
        $a['status'] = 'proposed';           // a new preview means the approval, if any, was for something else
        $a['history'][] = ['at' => now()->toIso8601String(), 'by' => $userId, 'event' => 'previewed'];

        return $this->save($inst, $a);
    }

    /** @return array<string,mixed> */
    public function approve(int $inst, string $id, int $userId): array
    {
        $a = $this->need($inst, $id, ['proposed']);
        if (empty($a['validation']['valid'])) {
            throw new RuntimeException('This proposal did not pass validation, so it cannot be approved.');
        }
        if (empty($a['preview']['ok'])) {
            throw new RuntimeException('Run the preview first: an automation is approved only after it has been shown to work on this institute\'s real data.');
        }
        $a['status'] = 'approved';
        $a['approved_by'] = $userId;
        $a['history'][] = ['at' => now()->toIso8601String(), 'by' => $userId, 'event' => 'approved'];

        return $this->save($inst, $a);
    }

    /** @return array<string,mixed> */
    public function activate(int $inst, string $id, int $userId): array
    {
        $a = $this->need($inst, $id, ['approved']);
        foreach ($this->all($inst) as $other) {
            if ($other['id'] !== $id && $other['module'] === $a['module'] && in_array($other['status'], ['active', 'paused'], true)) {
                throw new RuntimeException("This module already has an automation ({$other['id']}). Pause and remove it first.");
            }
        }
        $a['status'] = 'active';
        $a['history'][] = ['at' => now()->toIso8601String(), 'by' => $userId, 'event' => 'activated'];

        return $this->save($inst, $a);
    }

    /** @return array<string,mixed> */
    public function pause(int $inst, string $id, int $userId): array
    {
        $a = $this->need($inst, $id, ['active']);
        $a['status'] = 'paused';
        $a['history'][] = ['at' => now()->toIso8601String(), 'by' => $userId, 'event' => 'paused'];

        return $this->save($inst, $a);
    }

    /** @return array<string,mixed> */
    public function resume(int $inst, string $id, int $userId): array
    {
        $a = $this->need($inst, $id, ['paused']);
        $a['status'] = 'active';
        $a['history'][] = ['at' => now()->toIso8601String(), 'by' => $userId, 'event' => 'resumed'];

        return $this->save($inst, $a);
    }

    /** Moves the file aside (never deletes). */
    public function destroy(int $inst, string $id, int $userId): void
    {
        $a = $this->need($inst, $id, self::STATES);
        $a['history'][] = ['at' => now()->toIso8601String(), 'by' => $userId, 'event' => 'removed'];
        $this->save($inst, $a);
        $trash = $this->dir($inst) . '/_removed';
        if (! is_dir($trash) && ! @mkdir($trash, 0775, true) && ! is_dir($trash)) {
            throw new RuntimeException('The archive folder could not be created, so nothing was removed.');
        }
        rename($this->file($inst, $id), $trash . '/' . $id . '-' . now()->format('Ymd_His') . '.json');
    }

    /** @return array<string,mixed>|null the blueprint of this module's ACTIVE automation */
    public function activeBlueprint(int $inst, string $module): ?array
    {
        foreach ($this->all($inst) as $a) {
            if ($a['module'] === $module && $a['status'] === 'active') {
                return $a['blueprint'] + ['proposal' => $a['id']];
            }
        }

        return null;
    }

    /** @return array<int, array<string,mixed>> */
    public function active(int $inst): array
    {
        return array_values(array_filter($this->all($inst), static fn ($a) => $a['status'] === 'active'));
    }

    /** @param array<int,string> $allowed @return array<string,mixed> */
    private function need(int $inst, string $id, array $allowed): array
    {
        $a = $this->find($inst, $id);
        if ($a === null) {
            throw new RuntimeException('No such automation in this institute.');
        }
        if ((int) ($a['institute'] ?? 0) !== $inst) {
            throw new RuntimeException('No such automation in this institute.');
        }
        if (! in_array($a['status'], $allowed, true)) {
            throw new RuntimeException("This automation is {$a['status']}; that step needs it to be " . implode(' or ', $allowed) . '.');
        }

        return $a;
    }

    /**
     * Keeps the "changes" of an ACTIVE automation (see G2gChangeService). Only the changes list and a history line are written.
     *
     * @param  array<int,array<string,mixed>>  $changes
     * @return array<string,mixed>
     */
    public function saveChanges(int $inst, string $id, array $changes, int $userId, string $event): array
    {
        $a = $this->need($inst, $id, ['active']);
        $a['changes'] = array_values($changes);
        $a['history'][] = ['at' => now()->toIso8601String(), 'by' => $userId, 'event' => $event];

        return $this->save($inst, $a);
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private function save(int $inst, array $a): array
    {
        $a['updated_at'] = now()->toIso8601String();
        if (file_put_contents($this->file($inst, $a['id']), json_encode($a, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
            throw new RuntimeException('The automation could not be saved.');
        }

        return $a;
    }
}
