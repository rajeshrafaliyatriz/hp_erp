<?php

namespace App\Domain\Gtm\Outreach;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Which e-mail template an organisation uses for its outreach mail (31 Dec 2026). One plain setting in `tenant_setting` (no new table): `outreach_email.template_id`, the id of an
 * e-mail template on Template Management, either one of the organisation's own or a ready-made sample. Nothing chosen, a template that is gone, or anything unreadable means the
 * default design in blue: reading never throws, and a mail is never held back for want of a template.
 */
final class EmailLayoutSettings
{
    public const TEMPLATE_KEY = 'outreach_email.template_id';

    /** The template the organisation has chosen for Outreach, or null. It is not checked here; `for` does that. */
    public static function templateId(int $tenant): ?int
    {
        if ($tenant <= 0) {
            return null;
        }
        try {
            $value = DB::table('tenant_setting')->where('sub_institute_id', $tenant)->where('setting_key', self::TEMPLATE_KEY)->value('setting_value');
        } catch (Throwable) {
            return null;
        }

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * The look of this organisation's outreach mail, and the template it comes from (null: the default look).
     *
     * @return array{design: string, accent: string, footer_note: string, template_id: ?int}
     */
    public static function for(int $tenant): array
    {
        $id = self::templateId($tenant);
        if ($id !== null) {
            try {
                $content = DB::table('document_templates')->where('id', $id)->where('category', EmailTemplates::CATEGORY)
                    ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhere(fn ($s) => $s->where('sub_institute_id', 0)->where('status', 'published')))
                    ->value('content');
                if (is_string($content)) {
                    return EmailTemplates::parse($content) + ['template_id' => $id];
                }
            } catch (Throwable) {
                // not readable: the default look
            }
        }

        return EmailTemplates::defaults() + ['template_id' => null];
    }

    /** Chooses (or, with null, clears) the template the organisation's outreach mail uses. The caller has checked that the template is one the organisation may use. */
    public static function setTemplate(int $tenant, ?int $templateId): void
    {
        $where = ['sub_institute_id' => $tenant, 'setting_key' => self::TEMPLATE_KEY];
        if ($templateId === null) {
            DB::table('tenant_setting')->where($where)->delete();

            return;
        }
        if (DB::table('tenant_setting')->where($where)->exists()) {
            DB::table('tenant_setting')->where($where)->update(['setting_value' => (string) $templateId, 'updated_at' => now()]);
        } else {
            DB::table('tenant_setting')->insert($where + ['setting_value' => (string) $templateId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
