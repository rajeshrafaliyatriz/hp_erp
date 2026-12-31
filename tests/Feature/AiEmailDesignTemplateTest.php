<?php

namespace Tests\Feature;

use App\Domain\Gtm\Outreach\EmailLayoutSettings;
use App\Domain\Gtm\Outreach\EmailTemplates;
use App\Http\Middleware\RequirePlatformRight;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * E-mail templates are a category of Template Management (31 Dec 2026), stored and listed like certificates: per organisation, copied from ready-made samples, validated on save.
 * Through the real AI route stack (token, rate limit, scope); only the platform-right check is switched off, because it reads menu tables that have nothing to do with what is tested.
 * Nothing here can send mail.
 */
class AiEmailDesignTemplateTest extends TestCase
{
    private const T = 6;

    private const T2 = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutMiddleware(RequirePlatformRight::class);
        Cache::flush();

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('is_admin')->default(1);
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('organization_name')->nullable();
        });
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->string('SchoolName')->nullable();
            $t->string('Logo')->nullable();
        });
        Schema::create('document_templates', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('category', 60)->default('general');
            $t->string('description', 500)->nullable();
            $t->longText('content');
            $t->unsignedInteger('version')->default(1);
            $t->string('status')->default('draft');
            $t->string('syear', 20)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('document_template_versions', function ($t) {
            $t->id();
            $t->unsignedBigInteger('document_template_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->longText('content');
            $t->unsignedInteger('version');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        DB::table('school_setup')->insert(['id' => self::T, 'SchoolName' => 'Scholar Clone', 'Logo' => null]);
    }

    /** @return array<string, string> */
    private function h(int $tenant = self::T, int $admin = 1): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u'.uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => 1, 'is_admin' => $admin]);

        return ['Authorization' => 'Bearer '.tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    private function template(int $tenant, string $design = 'editorial', string $accent = '#2563eb', string $status = 'draft', string $category = 'email', string $name = ''): int
    {
        return (int) DB::table('document_templates')->insertGetId([
            'sub_institute_id' => $tenant, 'name' => $name !== '' ? $name : 'Email '.$design, 'category' => $category,
            'content' => $category === 'email' ? EmailTemplates::encode($design, $accent) : '{"ROOT":{}}', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_email_is_a_category_and_the_ready_made_samples_are_listed_with_the_organisations_own(): void
    {
        $sample = $this->template(0, 'plain', '#0f766e', 'published');
        $own = $this->template(self::T, 'spotlight', '#16a34a');
        $this->template(self::T2, 'minimal');

        $r = $this->getJson('/api/ai/design-templates?category=email', $this->h())->assertOk();

        $this->assertSame('Email templates', $r->json('data.categories.email'));
        $byId = collect($r->json('data.templates'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$sample, $own], $byId->keys()->all(), "its own and the samples, never another organisation's");
        $this->assertTrue($byId[$sample]['is_sample']);
        $this->assertFalse($byId[$own]['is_sample']);
    }

    public function test_an_email_template_is_saved_and_a_content_that_is_not_one_is_refused_in_words(): void
    {
        $good = EmailTemplates::encode('minimal', '#7c3aed', 'Our address');
        $r = $this->postJson('/api/ai/design-templates', ['name' => 'Admissions', 'category' => 'email', 'content' => $good, 'status' => 'draft'], $this->h())->assertCreated();
        $this->assertSame(self::T, (int) DB::table('document_templates')->where('id', $r->json('data.template.id'))->value('sub_institute_id'));

        foreach ([
            'not json' => 'hello',
            'a drawing, not an e-mail' => '{"ROOT":{"type":"x"}}',
            'an unknown design' => '{"kind":"email","design":"neon","accent":"#2563eb"}',
            'a colour name' => '{"kind":"email","design":"plain","accent":"red"}',
            'a three-digit colour' => '{"kind":"email","design":"plain","accent":"#fff"}',
            'a footer line that is too long' => json_encode(['kind' => 'email', 'design' => 'plain', 'accent' => '#2563eb', 'footer_note' => str_repeat('a', 301)]),
        ] as $why => $content) {
            $this->postJson('/api/ai/design-templates', ['name' => 'Bad', 'category' => 'email', 'content' => $content], $this->h())
                ->assertStatus(422)->assertJsonStructure(['errors' => ['content']]);
            $this->assertSame(1, DB::table('document_templates')->where('category', 'email')->count(), $why.': nothing was saved');
        }
    }

    public function test_an_update_keeps_the_same_rule_and_a_good_one_makes_a_new_version(): void
    {
        $id = $this->template(self::T, 'editorial');
        $h = $this->h();

        $this->putJson("/api/ai/design-templates/{$id}", ['content' => '{"kind":"email","design":"neon","accent":"#2563eb"}'], $h)->assertStatus(422);
        $this->putJson("/api/ai/design-templates/{$id}", ['name' => 'Renamed only'], $h)->assertOk()->assertJsonPath('data.template.version', 1);
        $this->putJson("/api/ai/design-templates/{$id}", ['content' => EmailTemplates::encode('spotlight', '#16a34a', 'A line')], $h)->assertOk()->assertJsonPath('data.template.version', 2);

        $this->assertSame(['design' => 'spotlight', 'accent' => '#16a34a', 'footer_note' => 'A line'], EmailTemplates::parse(DB::table('document_templates')->where('id', $id)->value('content')));
        $this->assertSame(2, DB::table('document_template_versions')->where('document_template_id', $id)->count(), 'each content-or-name save keeps the one it replaced');

        $certificate = $this->template(self::T, category: 'certificate');
        $this->putJson("/api/ai/design-templates/{$certificate}", ['category' => 'email'], $h)->assertStatus(422, 'a drawing cannot be moved into the e-mail category');
    }

    public function test_a_sample_is_copied_into_the_organisation_and_the_copy_is_its_own(): void
    {
        $sample = $this->template(0, 'minimal', '#6d28d9', 'published', name: 'Minimal email');

        $r = $this->postJson("/api/ai/design-templates/{$sample}/duplicate", [], $this->h())->assertCreated();

        $this->assertSame('Minimal email', $r->json('data.template.name'));
        $this->assertSame('email', $r->json('data.template.category'));
        $this->assertFalse($r->json('data.template.is_sample'));
        $copy = DB::table('document_templates')->where('id', $r->json('data.template.id'))->first();
        $this->assertSame(self::T, (int) $copy->sub_institute_id);
        $this->assertSame(EmailTemplates::parse(DB::table('document_templates')->where('id', $sample)->value('content')), EmailTemplates::parse($copy->content));
    }

    public function test_every_template_is_shown_as_the_email_itself_with_the_organisations_own_name(): void
    {
        $sample = $this->template(0, 'plain', '#0f766e', 'published');
        $own = $this->template(self::T, 'spotlight', '#16a34a');
        $other = $this->template(self::T2, 'minimal');

        $r = $this->getJson('/api/ai/design-templates/email/previews', $this->h())->assertOk();

        $previews = $r->json('data.previews');
        $this->assertEqualsCanonicalizing([(string) $sample, (string) $own], array_keys($previews));
        $this->assertArrayNotHasKey((string) $other, $previews);
        foreach ($previews as $html) {
            $this->assertStringContainsString('Scholar Clone', $html);
            $this->assertStringContainsString('Unsubscribe</a>', $html);
        }
        $this->assertStringContainsString('#16a34a', $previews[(string) $own]);
        $this->assertNull($r->json('data.in_use_template_id'));
        $this->assertSame(['editorial', 'spotlight', 'minimal', 'plain'], array_column($r->json('data.designs'), 'key'));
        $this->assertSame('Scholar Clone', $r->json('data.branding.name'));
    }

    public function test_an_organisation_with_no_email_templates_gets_an_empty_set_not_an_error(): void
    {
        $r = $this->getJson('/api/ai/design-templates/email/previews', $this->h())->assertOk();

        $this->assertSame([], $r->json('data.previews'));
    }

    public function test_the_editor_gets_all_four_designs_in_its_colour_and_footer_line_and_nothing_is_saved(): void
    {
        $r = $this->postJson('/api/ai/design-templates/email/preview', ['accent' => '#16a34a', 'footer_note' => '12 MG Road <b>x</b>'], $this->h())->assertOk();

        $this->assertSame(['editorial', 'spotlight', 'minimal', 'plain'], array_keys($r->json('data.designs')));
        foreach ($r->json('data.designs') as $key => $html) {
            $this->assertStringContainsString('#16a34a', $html, $key);
            $this->assertStringContainsString('12 MG Road &lt;b&gt;x&lt;/b&gt;', $html, $key.': the footer line is text, never markup');
            $this->assertStringNotContainsString('<b>x</b>', $html, $key);
            $this->assertStringContainsString('Book a 15-minute call', $html, $key);
        }
        $this->assertSame(0, DB::table('document_templates')->count());
        $this->assertSame(0, DB::table('tenant_setting')->count());

        $this->postJson('/api/ai/design-templates/email/preview', ['accent' => 'red'], $this->h())->assertOk()->assertJsonPath('data.designs.plain', fn ($html) => str_contains($html, '#2563eb'));
        $this->postJson('/api/ai/design-templates/email/preview', ['footer_note' => str_repeat('a', 301)], $this->h())->assertStatus(422);
    }

    public function test_an_administrator_chooses_the_template_outreach_uses_and_the_mailer_reads_it(): void
    {
        $own = $this->template(self::T, 'spotlight', '#16a34a');
        $h = $this->h();

        $this->putJson('/api/ai/design-templates/email/default', ['template_id' => $own], $h)->assertOk()->assertJsonPath('data.in_use_template_id', $own);

        $this->assertSame($own, EmailLayoutSettings::templateId(self::T));
        $this->assertSame(['design' => 'spotlight', 'accent' => '#16a34a', 'footer_note' => '', 'template_id' => $own], EmailLayoutSettings::for(self::T));
        $this->getJson('/api/ai/design-templates/email/previews', $h)->assertJsonPath('data.in_use_template_id', $own);
        $this->assertSame(['design' => 'editorial', 'accent' => '#2563eb', 'footer_note' => '', 'template_id' => null], EmailLayoutSettings::for(self::T2), 'another organisation keeps the default');

        $this->putJson('/api/ai/design-templates/email/default', ['template_id' => null], $h)->assertOk();
        $this->assertNull(EmailLayoutSettings::templateId(self::T));
    }

    public function test_a_published_sample_can_be_chosen_but_not_another_organisations_template_a_draft_sample_or_a_certificate(): void
    {
        $h = $this->h();
        $sample = $this->template(0, 'plain', '#0f766e', 'published');
        $this->putJson('/api/ai/design-templates/email/default', ['template_id' => $sample], $h)->assertOk();
        $this->assertSame($sample, EmailLayoutSettings::templateId(self::T));

        foreach ([$this->template(self::T2, 'minimal'), $this->template(0, 'minimal', '#2563eb', 'draft'), $this->template(self::T, category: 'certificate'), 99999] as $id) {
            $this->putJson('/api/ai/design-templates/email/default', ['template_id' => $id], $h)->assertStatus(404);
        }
        $this->assertSame($sample, EmailLayoutSettings::templateId(self::T), 'a refused choice changes nothing');
        $this->putJson('/api/ai/design-templates/email/default', ['template_id' => 'abc'], $h)->assertStatus(422);
    }

    public function test_only_an_administrator_can_change_what_every_contact_receives(): void
    {
        $own = $this->template(self::T, 'spotlight', '#16a34a');

        $this->putJson('/api/ai/design-templates/email/default', ['template_id' => $own], $this->h(self::T, 0))->assertStatus(403);

        $this->assertNull(EmailLayoutSettings::templateId(self::T));
    }

    public function test_deleting_the_template_outreach_uses_puts_outreach_back_on_the_default_look(): void
    {
        $own = $this->template(self::T, 'spotlight', '#16a34a');
        $h = $this->h();
        $this->putJson('/api/ai/design-templates/email/default', ['template_id' => $own], $h)->assertOk();

        $this->deleteJson("/api/ai/design-templates/{$own}", [], $h)->assertOk();

        $this->assertNull(EmailLayoutSettings::templateId(self::T));
        $this->assertSame('editorial', EmailLayoutSettings::for(self::T)['design']);
    }

    public function test_the_samples_migration_adds_the_four_looks_once_and_leaves_an_organisations_own_alone(): void
    {
        $own = $this->template(self::T, 'plain', '#111111', name: 'Plain email');
        $migration = require base_path('database/migrations/2027_02_11_090000_seed_email_template_samples.php');

        $migration->up();
        $migration->up();

        $samples = DB::table('document_templates')->where('sub_institute_id', 0)->where('category', 'email')->get();
        $this->assertCount(4, $samples, 'twice is the same as once');
        $this->assertSame(['editorial', 'minimal', 'plain', 'spotlight'], collect($samples)->map(fn ($r) => EmailTemplates::parse($r->content)['design'])->sort()->values()->all());
        foreach ($samples as $row) {
            $this->assertSame('published', $row->status);
            $this->assertNull(EmailTemplates::problem($row->content), $row->name.' is a valid e-mail template');
        }
        $this->assertSame('#111111', EmailTemplates::parse(DB::table('document_templates')->where('id', $own)->value('content'))['accent'], "an organisation's own template of the same name is untouched");

        $migration->down();

        $this->assertSame(0, DB::table('document_templates')->where('sub_institute_id', 0)->count());
        $this->assertSame(1, DB::table('document_templates')->where('sub_institute_id', self::T)->count());
    }

    public function test_a_stranger_gets_401(): void
    {
        $this->getJson('/api/ai/design-templates/email/previews')->assertStatus(401);
        $this->postJson('/api/ai/design-templates/email/preview', [])->assertStatus(401);
        $this->putJson('/api/ai/design-templates/email/default', ['template_id' => 1])->assertStatus(401);
    }
}
