<?php

namespace App\Support\Agents;

/** Agents a user has made, one JSON file each user on this server's own disk (no table, so no change to the database). */
final class UserAgents
{
    private static function path(int $userId): string
    {
        return storage_path("app/hyper-agents/{$userId}.json");
    }

    /** @return array<string,array> keyed by agent id, newest change first */
    public static function of(int $userId): array
    {
        $file = self::path($userId);

        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }

    /** Read and write under one lock, so two saves at once cannot lose one. */
    public static function change(int $userId, callable $edit): void
    {
        $file = self::path($userId);
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        $handle = fopen($file, 'c+');
        flock($handle, LOCK_EX);
        $agents = $edit(json_decode((string) stream_get_contents($handle), true) ?: []);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($agents, JSON_UNESCAPED_UNICODE));
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
