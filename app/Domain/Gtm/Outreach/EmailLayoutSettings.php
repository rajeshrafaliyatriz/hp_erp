<?php

namespace App\Domain\Gtm\Outreach;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Which e-mail design an organisation uses for its outreach mail, and its accent colour (31 Dec 2026). Two plain settings in `tenant_setting` (no new table):
 * `outreach_email.design` and `outreach_email.accent`. Absent, unreadable or not one of the known values means the default design and blue: reading never throws.
 */
final class EmailLayoutSettings
{
    public const DESIGN_KEY = 'outreach_email.design';

    public const ACCENT_KEY = 'outreach_email.accent';

    /** @return array{design: string, accent: string} */
    public static function for(int $tenant): array
    {
        $design = null;
        $accent = null;
        if ($tenant > 0) {
            try {
                $rows = DB::table('tenant_setting')->where('sub_institute_id', $tenant)->whereIn('setting_key', [self::DESIGN_KEY, self::ACCENT_KEY])->pluck('setting_value', 'setting_key');
                $design = $rows[self::DESIGN_KEY] ?? null;
                $accent = $rows[self::ACCENT_KEY] ?? null;
            } catch (Throwable) {
                // not readable: the defaults
            }
        }

        return ['design' => EmailLayout::design($design), 'accent' => EmailLayout::accent($accent)];
    }

    public static function save(int $tenant, string $design, string $accent): void
    {
        foreach ([self::DESIGN_KEY => EmailLayout::design($design), self::ACCENT_KEY => EmailLayout::accent($accent)] as $key => $value) {
            $where = ['sub_institute_id' => $tenant, 'setting_key' => $key];
            if (DB::table('tenant_setting')->where($where)->exists()) {
                DB::table('tenant_setting')->where($where)->update(['setting_value' => $value, 'updated_at' => now()]);
            } else {
                DB::table('tenant_setting')->insert($where + ['setting_value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
