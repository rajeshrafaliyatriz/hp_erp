<?php

namespace App\Domain\AI\Improvement;

use InvalidArgumentException;
use RuntimeException;

/**
 * One JSON file per product, organisation and agent: cases, every version ever made, cached results and the history of
 * what was made active. No database, so no migration. The files live on the server that wrote them.
 */
final class ImprovementStore
{
    public function __construct(private readonly string $directory)
    {
    }

    /** @return array<string, mixed>|null */
    public function read(string $product, int $institute, string $key): ?array
    {
        $file = $this->file($product, $institute, $key);
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data)) {
            throw new RuntimeException("The improvement record of '{$key}' cannot be read.");
        }

        return $data;
    }

    /**
     * Read, change and write under one lock, so two people cannot overwrite each other.
     *
     * @param  callable(array<string, mixed>|null): array<string, mixed>  $change
     * @return array<string, mixed>
     */
    public function update(string $product, int $institute, string $key, callable $change): array
    {
        $file = $this->file($product, $institute, $key);
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        $lock = fopen($file . '.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $data = $change($this->read($product, $institute, $key));
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            file_put_contents($file . '.tmp', $json);
            rename($file . '.tmp', $file);

            return $data;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return list<array<string, mixed>> */
    public function all(string $product, int $institute): array
    {
        $out = [];
        foreach (glob($this->directory . '/' . self::safe($product) . '/' . $institute . '/*.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                $out[] = $data;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> this organisation's records in every product, for sharing what worked */
    public function acrossProducts(int $institute): array
    {
        $out = [];
        foreach (glob($this->directory . '/[a-z0-9]*/' . $institute . '/*.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                $out[] = $data;
            }
        }

        return $out;
    }

    /** @return list<int> organisations that have records for a product */
    public function institutes(string $product): array
    {
        return array_values(array_map(
            static fn (string $dir): int => (int) basename($dir),
            glob($this->directory . '/' . self::safe($product) . '/[0-9]*', GLOB_ONLYDIR) ?: [],
        ));
    }

    public function directory(): string
    {
        return $this->directory;
    }

    private function file(string $product, int $institute, string $key): string
    {
        return $this->directory . '/' . self::safe($product) . '/' . $institute . '/' . self::safe($key) . '.json';
    }

    private static function safe(string $name): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9_.\-]{0,80}$/', $name) !== 1 || str_contains($name, '..')) {
            throw new InvalidArgumentException("'{$name}' is not a valid name.");
        }

        return $name;
    }
}
