<?php

namespace Tests\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * A stand-in for the resume store (the `digitalocean` disk) that REMEMBERS the visibility of every object (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026).
 *
 * The faked local disk cannot be asked for visibility on every machine (on Windows the permission bits of a file do not hold `public` or `private`), and a hand-run command that makes files
 * private has to be proved on all of them. This is the faked disk, folder and all (so `exists`, `get`, `delete` and the signed address are the real ones), plus:
 *   - the visibility an upload was given (`putFileAs`) or a command set (`setVisibility`), read back by `getVisibility`; an object put in some other way reads as `public`, like every file
 *     uploaded before this slice;
 *   - `refuse`: the objects a call is made to FAIL on (`['delete' => ['public/hp_resume/x.pdf'], 'setVisibility' => ['*']]`), as a store that says no does;
 *   - `calls`: what was asked, in order (`['setVisibility', 'public/hp_resume/x.pdf', 'private']`), so a test can prove a dry run asked for nothing that writes.
 *
 * Nothing here reaches a network or a real bucket.
 */
final class RecordingResumeDisk extends FilesystemAdapter
{
    public const URL = 'https://store.example.test';

    /** @var array<string, string> object => `public` | `private` */
    public array $visibilities = [];

    /** @var array<string, list<string>> call => the objects it fails on (`*` = every object) */
    public array $refuse = [];

    /** @var list<array<int, string>> */
    public array $calls = [];

    /** Replace the `digitalocean` disk with one that remembers visibility, and answer it. */
    public static function install(string $disk = 'digitalocean'): self
    {
        $fake = Storage::fake($disk, ['url' => self::URL]);

        $recording = new self($fake->getDriver(), $fake->getAdapter(), $fake->getConfig());
        $recording->buildTemporaryUrlsUsing(fn ($path, $expiration) => URL::to($path . '?expiration=' . $expiration->getTimestamp()));

        Storage::set($disk, $recording);

        return $recording;
    }

    /** The address a stored object has on this store (what `url()` answers, so what `resume_path` holds). */
    public static function addressOf(string $key): string
    {
        return self::URL . '/' . ltrim($key, '/');
    }

    public function putFileAs($path, $file, $name = null, $options = [])
    {
        $stored = parent::putFileAs($path, $file, $name, $options);

        if ($stored !== false) {
            $this->visibilities[$stored] = is_string($options) ? $options : (string) ($options['visibility'] ?? 'public');
        }

        return $stored;
    }

    public function delete($paths)
    {
        foreach ((array) $paths as $path) {
            $this->calls[] = ['delete', (string) $path];
            $this->maybeRefuse('delete', (string) $path);
            unset($this->visibilities[(string) $path]);
        }

        return parent::delete($paths);
    }

    public function setVisibility($path, $visibility)
    {
        $this->calls[] = ['setVisibility', (string) $path, (string) $visibility];
        $this->maybeRefuse('setVisibility', (string) $path);
        $this->visibilities[(string) $path] = (string) $visibility;

        return true;
    }

    public function getVisibility($path)
    {
        $this->calls[] = ['getVisibility', (string) $path];

        return $this->visibilities[(string) $path] ?? 'public';
    }

    /** @return list<array<int, string>> the calls that WRITE (delete, set visibility) */
    public function writes(): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => in_array($call[0], ['delete', 'setVisibility'], true)));
    }

    private function maybeRefuse(string $call, string $path): void
    {
        $list = $this->refuse[$call] ?? [];

        if (in_array('*', $list, true) || in_array($path, $list, true)) {
            throw new \RuntimeException('The store said no.');
        }
    }
}
