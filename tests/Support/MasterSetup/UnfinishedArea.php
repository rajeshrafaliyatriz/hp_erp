<?php

namespace Tests\Support\MasterSetup;

use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;

/** An area whose reader does not exist yet. The registry must hide it from everyone: "whole or absent". */
final class UnfinishedArea extends Area
{
    public function key(): string
    {
        return 'test.unfinished';
    }

    public function module(): string
    {
        return 'hrms';
    }

    public function title(): string
    {
        return 'Unfinished';
    }

    public function purpose(): string
    {
        return 'Nothing reads this yet.';
    }

    public function settings(): array
    {
        return [
            new SettingDef('stored_never_read', 'A setting', 'whole', ['Nowhere\\Nothing::reads']),
            new SettingDef('no_reader_declared', 'Another', 'whole', []),
        ];
    }

    public function normalise(int $tenant, array $payload): array
    {
        return $payload;
    }

    public function sentences(int $tenant, array $payload): array
    {
        return [];
    }

    public function preview(int $tenant, array $payload, array $subject): array
    {
        return [];
    }
}
