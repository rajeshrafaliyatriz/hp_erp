<?php

namespace Tests\Feature;

use App\Domain\Gtm\Outreach\EmailLayoutSettings;
use App\Http\Middleware\RequirePlatformRight;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Email templates on Template Management (31 Dec 2026): the design and accent colour of an organisation's outreach e-mail. Through the real AI route stack (token, rate limit, scope);
 * only the platform-right check is switched off, because it reads menu tables that have nothing to do with what is tested. Nothing here can send mail.
 */
class AiEmailTemplateApiTest extends TestCase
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
        DB::table('school_setup')->insert(['id' => self::T, 'SchoolName' => 'Scholar Clone', 'Logo' => null]);
    }

    /** @return array<string, string> */
    private function h(int $tenant = self::T, int $admin = 1): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u'.uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => 1, 'is_admin' => $admin]);

        return ['Authorization' => 'Bearer '.tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    public function test_the_designs_the_current_choice_and_the_branding_are_listed(): void
    {
        $r = $this->getJson('/api/ai/email-templates', $this->h())->assertOk();

        $this->assertTrue($r->json('success'));
        $this->assertSame(['editorial', 'spotlight', 'minimal', 'plain'], array_column($r->json('data.designs'), 'key'));
        $this->assertSame(['design' => 'editorial', 'accent' => '#2563eb'], $r->json('data.current'));
        $this->assertSame('#2563eb', $r->json('data.default_accent'));
        $this->assertArrayHasKey('logo_url', $r->json('data.branding'));
        $this->assertNull($r->json('data.branding.logo_url'), 'no logo set: none is made up');
    }

    public function test_a_preview_is_the_real_mail_in_the_chosen_design_and_saves_nothing(): void
    {
        $r = $this->postJson('/api/ai/email-templates/preview', ['design' => 'spotlight', 'accent' => '#16a34a'], $this->h())->assertOk();

        $html = (string) $r->json('data.html');
        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('background-color:#16a34a', $html);
        $this->assertStringContainsString('Unsubscribe</a>', $html);
        $this->assertSame(0, DB::table('tenant_setting')->count(), 'a preview writes nothing');
    }

    public function test_an_administrator_saves_the_design_and_only_that_organisation_changes(): void
    {
        $this->putJson('/api/ai/email-templates/outreach', ['design' => 'spotlight', 'accent' => '#F59E0B'], $this->h())->assertOk()->assertJsonPath('data.current.design', 'spotlight');

        $this->assertSame(['design' => 'spotlight', 'accent' => '#f59e0b'], EmailLayoutSettings::for(self::T));
        $this->assertSame(['design' => 'editorial', 'accent' => '#2563eb'], EmailLayoutSettings::for(self::T2), 'another organisation keeps the defaults');
        $this->getJson('/api/ai/email-templates', $this->h())->assertJsonPath('data.current.accent', '#f59e0b');
    }

    public function test_someone_who_is_not_an_administrator_cannot_save(): void
    {
        $r = $this->putJson('/api/ai/email-templates/outreach', ['design' => 'spotlight', 'accent' => '#16a34a'], $this->h(self::T, 0))->assertStatus(403);

        $this->assertStringContainsString('administrator', (string) $r->json('message'));
        $this->assertSame(0, DB::table('tenant_setting')->count());
    }

    public function test_a_design_or_colour_that_does_not_exist_is_refused_and_nothing_changes(): void
    {
        $this->putJson('/api/ai/email-templates/outreach', ['design' => 'neon', 'accent' => '#16a34a'], $this->h())->assertStatus(422);
        $this->putJson('/api/ai/email-templates/outreach', ['design' => 'spotlight', 'accent' => 'green'], $this->h())->assertStatus(422);
        $this->putJson('/api/ai/email-templates/outreach', ['design' => 'spotlight'], $this->h())->assertStatus(422);

        $this->assertSame(0, DB::table('tenant_setting')->count());
    }

    public function test_every_design_is_built_at_once_in_the_chosen_colour(): void
    {
        $r = $this->postJson('/api/ai/email-templates/previews', ['accent' => '#16a34a'], $this->h())->assertOk();

        $this->assertSame(['editorial', 'spotlight', 'minimal', 'plain'], array_keys($r->json('data.designs')));
        foreach ($r->json('data.designs') as $key => $html) {
            $this->assertStringContainsString('#16a34a', $html, $key);
            $this->assertStringContainsString('Unsubscribe</a>', $html, $key);
            $this->assertStringContainsString('Book a 15-minute call', $html, $key);
        }
        $this->assertSame(0, DB::table('tenant_setting')->count());
    }

    public function test_a_stranger_gets_401(): void
    {
        $this->getJson('/api/ai/email-templates')->assertStatus(401);
        $this->putJson('/api/ai/email-templates/outreach', ['design' => 'spotlight', 'accent' => '#16a34a'])->assertStatus(401);
    }
}
