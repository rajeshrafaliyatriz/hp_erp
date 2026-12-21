<?php

namespace Tests\Support\MasterSetup;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use Illuminate\Support\Facades\DB;

/**
 * A FINISHED area made only for the spine's tests: one number, every level allowed, readers that exist. It proves that a second area is one class and one config line, and keeps the
 * spine's tests independent of the leave engine.
 */
final class TestPolicyArea extends Area
{
    public function key(): string
    {
        return 'test.policy';
    }

    public function module(): string
    {
        return 'hrms';
    }

    public function title(): string
    {
        return 'Test policy';
    }

    public function purpose(): string
    {
        return 'A policy used by the tests.';
    }

    public function scopes(): array
    {
        return [Scope::ORGANISATION, Scope::DEPARTMENT, Scope::EMPLOYEE, Scope::CATEGORY];
    }

    public function settings(): array
    {
        return [new SettingDef('amount', 'Days', 'number', [PolicyStore::class . '::append'], 'days', 1, 100, 10)];
    }

    public function normalise(int $tenant, array $payload): array
    {
        $amount = $payload['amount'] ?? null;
        if (! is_numeric($amount) || $amount < 1 || $amount > 100) {
            throw PolicyException::invalid('Some of these settings need attention.', ['amount' => 'Enter 1 to 100 days.']);
        }
        if (array_diff(array_keys($payload), ['amount']) !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', ['extra' => 'Not a setting.']);
        }

        return ['amount' => (float) $amount];
    }

    public function sentences(int $tenant, array $payload): array
    {
        $text = 'Everyone gets ' . (float) $payload['amount'] . ' days.';

        return [['key' => 'all', 'label' => 'Test policy', 'sentence' => $text, 'short' => $text]];
    }

    public function preview(int $tenant, array $payload, array $subject): array
    {
        return ['amount' => (float) $payload['amount'], 'user_id' => $subject['user_id'] ?? null];
    }

    // A real on / off, kept in the settings table, so the controller's turn-on path is tested without the leave engine.

    public function liveState(int $tenant, string $today): ?array
    {
        $from = DB::table('tenant_setting')->where('sub_institute_id', $tenant)->where('setting_key', 'ms.test.on')->value('setting_value');

        return ['live' => $from !== null && $from !== '' && $from <= $today, 'from' => $from !== null && $from !== '' ? (string) $from : null];
    }

    public function turnOnPreview(int $tenant, string $today): ?array
    {
        $hasPolicy = DB::table('g2g_ms_policy_version')->where('sub_institute_id', $tenant)->where('area_key', 'test.policy')->exists();

        return [
            'ready' => $hasPolicy, 'blockers' => $hasPolicy ? [] : ['Save a policy first.'], 'people' => DB::table('tbluser')->where('sub_institute_id', $tenant)->count(),
            'modes' => [['id' => 'legacy', 'label' => 'The days people have left now'], ['id' => 'policy', 'label' => 'The new rules, as if they had applied since the leave year began']],
            'default_mode' => 'legacy', 'opening' => [], 'differences' => [],
        ];
    }

    /** The way people start is kept next to the on / off, so a test can see which mode the controller handed on. */
    public function turnOn(int $tenant, string $from, int $actorId, string $today, array $options = []): void
    {
        DB::table('tenant_setting')->updateOrInsert(['sub_institute_id' => $tenant, 'setting_key' => 'ms.test.on'], ['setting_value' => $from]);
        DB::table('tenant_setting')->updateOrInsert(['sub_institute_id' => $tenant, 'setting_key' => 'ms.test.mode'], ['setting_value' => (string) ($options['mode'] ?? '')]);
    }

    public function turnOff(int $tenant, string $from, int $actorId, string $today): void
    {
        DB::table('tenant_setting')->updateOrInsert(['sub_institute_id' => $tenant, 'setting_key' => 'ms.test.on'], ['setting_value' => '']);
    }
}
