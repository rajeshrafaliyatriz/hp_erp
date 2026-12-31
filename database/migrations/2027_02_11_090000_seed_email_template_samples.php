<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sample e-mail templates (31 Dec 2026): the four ready-made looks of the outreach e-mail, offered in Template Management beside the certificates and ID cards.
 *
 * Ordinary `document_templates` rows with `sub_institute_id = 0` ("the platform, not an organisation"), category `email`: every organisation sees them read-only, and "Customize"
 * saves a private copy under its own id. Their content is a small JSON text (the shape `App\Domain\Gtm\Outreach\EmailTemplates` reads), never the organisation's logo or name: those come from its profile
 * when a mail is built. The migration writes that text itself and uses no application class, so it stays runnable whatever happens to the code later.
 * Purely additive and idempotent: a sample that already exists by name is left alone, so re-running never duplicates and never overwrites an edited platform sample.
 */
return new class extends Migration
{
    private const CATEGORY = 'email';

    /** @return list<array{name: string, design: string, accent: string, description: string}> */
    private function samples(): array
    {
        return [
            ['name' => 'Editorial email', 'design' => 'editorial', 'accent' => '#2563eb', 'description' => 'Warm and confident: a large headline with its last word in your colour, numbered lists, a pull quote, a black button and a dark footer.'],
            ['name' => 'Spotlight email', 'design' => 'spotlight', 'accent' => '#16a34a', 'description' => 'A bold colour band with your logo, the headline and your button, then numbered step cards.'],
            ['name' => 'Minimal email', 'design' => 'minimal', 'accent' => '#6d28d9', 'description' => 'A soft grey page with rounded cards, a centred headline, a feature grid and your name as a quiet watermark.'],
            ['name' => 'Plain email', 'design' => 'plain', 'accent' => '#0f766e', 'description' => 'One white card with a thin colour line. The simplest choice.'],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('document_templates')) {
            return;
        }

        $now = now();
        foreach ($this->samples() as $sample) {
            $exists = DB::table('document_templates')->where('sub_institute_id', 0)->where('name', $sample['name'])->exists();
            if ($exists) {
                continue;
            }
            DB::table('document_templates')->insert([
                'sub_institute_id' => 0,
                'name' => $sample['name'],
                'category' => self::CATEGORY,
                'description' => $sample['description'],
                'content' => (string) json_encode(['v' => 1, 'kind' => self::CATEGORY, 'design' => $sample['design'], 'accent' => $sample['accent'], 'footer_note' => ''], JSON_UNESCAPED_SLASHES),
                'version' => 1,
                'status' => 'published',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('document_templates')) {
            return;
        }

        DB::table('document_templates')->where('sub_institute_id', 0)->where('category', self::CATEGORY)
            ->whereIn('name', array_column($this->samples(), 'name'))->delete();
    }
};
