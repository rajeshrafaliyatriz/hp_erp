<?php

namespace Tests\Feature;

use App\Domain\Portfolio\ProductOffer;
use App\Domain\Signals\Products\ProductCatalog;
use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\AgentRunner;
use App\Domain\Social\Agent\Picture\PictureFailed;
use App\Domain\Social\Agent\Picture\PictureMaker;
use App\Domain\Social\Agent\Picture\PictureResult;
use App\Domain\Social\Agent\PostWriter;
use App\Domain\Social\Agent\ProductFacts;
use App\Domain\Social\Agent\SocialAgent;
use App\Domain\Social\Agent\SocialAgentRun;
use App\Domain\Social\Agent\Video\VideoFailed;
use App\Domain\Social\Agent\Video\VideoMaker;
use App\Domain\Social\Agent\Video\VideoResult;
use App\Domain\Social\SocialPost;
use App\Exceptions\DeepSeekBudgetException;
use App\Services\DeepSeekService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\BuildsSocialWorld;
use Tests\TestCase;

/**
 * The social agent: the model, the picture and the video are always faked, nothing reaches a network, and the real Product Portfolio code reads real (in-memory) rows.
 */
class SocialAgentApiTest extends TestCase
{
    use BuildsSocialWorld;

    private const NOTES = 'PLANTED-INTERNAL-NOTE-do-not-publish';

    private const PROOF = 'PLANTED-PROOF-POINT-do-not-publish';

    private const BAND = 'PLANTED-BAND-9Cr';

    private \ArrayObject $prompts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSocialWorld();
        config([
            'social_agent.enabled' => true, 'social_agent.daily_enabled' => true, 'social_agent.spawn' => false, 'social_agent.max_runs_per_tenant_day' => 12,
            'product_isolation.builtin_owner_tenants' => [1], 'social_publishing.display_timezone' => 'Asia/Kolkata',
            'ai.provider.gemini.api_key' => 'test-gemini-key-not-real',
        ]);
        ProductCatalog::forgetCustom();
        foreach (['2026_09_30_220000_create_g2g_portfolio_and_partners_tables', '2026_10_27_200000_add_icp_config_to_g2g_product_offers_table'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        $this->offer('SC-01', 'Scholar K-12', 'Scholar School Office', 'Runs the daily work of a school office in one place.', 'Live – with client', ['N12'], ['UNIV']);
        $this->offer('G2-01', 'G2G', 'G2G Capability', 'Maps the skills of every role in an organisation.', 'Built – no production client', ['N01'], ['PSU']);
        $this->prompts = new \ArrayObject();
        $this->app->instance(PictureMaker::class, $this->picture());
        $this->app->instance(VideoMaker::class, new class implements VideoMaker {
            public function status(): array
            {
                return ['available' => false, 'reason' => 'ffmpeg was not found.'];
            }

            public function make(PictureResult $picture, AgentDraft $draft, int $tenant): VideoResult
            {
                throw new VideoFailed('No video is made in this test.');
            }
        });
    }

    // ── the options ──

    public function test_options_lists_the_real_products_the_limits_and_three_examples(): void
    {
        $data = $this->as($this->writer)->getJson('/api/social/agent/options')->assertOk()->json('data');

        $this->assertTrue($data['enabled']);
        // The organisation owns the built-in products (config product_isolation), so those without a part in the portfolio are listed too.
        $this->assertEqualsCanonicalizing(['enterprise_brain', 'fiber_valley', 'g2g', 'scholarclone'], array_column($data['products'], 'key'));
        $byKey = array_column($data['products'], null, 'key');
        $this->assertSame('ScholarClone', $byKey['scholarclone']['label']);
        $this->assertTrue($byKey['scholarclone']['live'], 'a part with readiness Live makes the product live');
        $this->assertFalse($byKey['g2g']['live'], '"Built – no production client" is not live');
        $this->assertSame(['available' => false, 'reason' => 'ffmpeg was not found.'], $data['video'], 'the video maker of this test says it is not set up');
        $this->assertTrue($data['picture']['card']);
        $this->assertSame(['huggingface', 'cloudflare', 'pollinations'], array_column($data['picture']['providers'], 'key'));
        $this->assertFalse($data['can_publish_without_review'], 'an employee cannot');
        $this->assertSame(12, $data['runs_left_today']);
        $this->assertCount(3, $data['examples']);
        $this->assertStringContainsString('ScholarClone', $data['examples'][0]);
        $this->assertTrue($this->as($this->admin)->getJson('/api/social/agent/options')->json('data.can_publish_without_review'));
    }

    // ── phase A ──

    public function test_a_run_writes_a_draft_and_the_prompt_has_the_facts_but_never_the_notes(): void
    {
        $this->fakeDeepSeek([$this->answer()]);

        $run = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone', 'brief' => 'A post for school owners', 'picture_mode' => 'card'])
            ->assertCreated()->json('data');

        $this->assertSame('picture', $run['status']);
        $this->assertSame('deepseek', $run['llm']);
        $this->assertSame(['key' => 'scholarclone', 'label' => 'ScholarClone'], $run['product']);
        $this->assertSame(['write', 'picture', 'video', 'ready'], array_column($run['steps'], 'key'));
        $this->assertSame('done', $run['steps'][0]['state']);
        $this->assertSame('One screen for the whole school office', $run['draft']['headline']);
        $this->assertNull($run['picture'], 'the picture is made in phase B');
        $this->assertSame(['state' => 'off', 'url' => null, 'duration_ms' => null, 'note' => null], $run['video']);
        $this->assertSame(['asked' => 'review', 'effective' => 'review', 'note' => null], $run['review']);
        $this->assertNull($run['error']);

        $sent = json_encode($this->prompts[0]['messages']);
        $this->assertStringContainsString('Runs the daily work of a school office in one place.', $sent, 'what it does goes in');
        $this->assertStringContainsString('School administration ERP', $sent, 'a need code is turned into words');
        $this->assertStringContainsString('Live – with client', json_encode($this->prompts[0]['messages'], JSON_UNESCAPED_UNICODE));
        foreach ([self::NOTES, self::PROOF, self::BAND, 'PLANTED-PRICE'] as $planted) {
            $this->assertStringNotContainsString($planted, $sent, "{$planted} must never reach the prompt");
        }
        $this->assertSame('social_agent', $this->prompts[0]['options']['meter']['module']);
    }

    public function test_an_answer_that_is_not_usable_is_asked_for_again_once_and_then_the_run_says_so(): void
    {
        $this->fakeDeepSeek([['headline' => ''], $this->answer()]);
        $fixed = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertCreated()->json('data');
        $this->assertSame('picture', $fixed['status']);
        $this->assertCount(2, $this->prompts, 'one repair attempt');
        $this->assertStringContainsString('could not be used', json_encode($this->prompts[1]['messages']));

        $this->prompts->exchangeArray([]);
        $this->fakeDeepSeek([['headline' => ''], ['caption' => 'x']]);
        $failed = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertCreated()->json('data');
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('llm_bad_json', $failed['error']['code']);
        $this->assertDoesNotMatchRegularExpression('/Exception|#\d|\.php/', $failed['error']['message'], 'a plain sentence, never a trace');
    }

    public function test_when_deepseek_has_no_credit_left_gemini_writes_the_post(): void
    {
        $this->fakeDeepSeek([new DeepSeekBudgetException(0.1, 1.0)]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->answer())]]], 'finishReason' => 'STOP']]], 200)]);

        $run = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'g2g'])->assertCreated()->json('data');

        $this->assertSame('picture', $run['status']);
        $this->assertSame('gemini', $run['llm']);
        Http::assertSentCount(1);
    }

    public function test_the_words_and_the_picker_both_apply_and_the_picker_wins_for_the_time(): void
    {
        $words = now('Asia/Kolkata')->addDay()->setTime(10, 0)->toIso8601String();
        $brief = 'Post it tomorrow at 10 am and publish without review';
        $this->fakeDeepSeek([$this->answer(['schedule_when' => $words, 'publish_without_review' => true])]);
        $byAdmin = $this->as($this->admin)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone', 'brief' => $brief])->assertCreated()->json('data');
        $this->assertSame(['when' => $words, 'from' => 'words'], $byAdmin['schedule']);
        $this->assertSame(['asked' => 'auto', 'effective' => 'auto', 'note' => null], $byAdmin['review']);

        $this->fakeDeepSeek([$this->answer(['schedule_when' => $words, 'publish_without_review' => true])]);
        $picker = now('Asia/Kolkata')->addDays(3)->setTime(16, 30)->toIso8601String();
        $byEmployee = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone', 'brief' => $brief, 'when' => $picker])->assertCreated()->json('data');
        $this->assertSame('picker', $byEmployee['schedule']['from']);
        $this->assertTrue(Carbon::parse($byEmployee['schedule']['when'])->equalTo(Carbon::parse($picker)), 'the time chosen in the picker wins');
        $this->assertSame('auto', $byEmployee['review']['asked']);
        $this->assertSame('review', $byEmployee['review']['effective'], 'an employee cannot publish without review');
        $this->assertStringContainsString('administrator', $byEmployee['review']['note']);

        // The model alone is not enough: the person's own words must ask for it.
        $this->fakeDeepSeek([$this->answer(['schedule_when' => $words, 'publish_without_review' => true])]);
        $quiet = $this->as($this->admin)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone', 'brief' => 'A friendly post for principals'])->assertCreated()->json('data');
        $this->assertSame('review', $quiet['review']['asked']);
        $this->assertNull($quiet['schedule']['when'], 'no date or time in the words, so no schedule');
    }

    public function test_the_answer_of_the_model_is_never_trusted(): void
    {
        $writer = app(PostWriter::class);
        $facts = new ProductFacts('scholarclone', 'ScholarClone', true, 'facts');
        $now = Carbon::parse('2027-01-04 09:00:00', 'Asia/Kolkata');
        $draft = $writer->validate([
            'headline' => '“One two three four five six seven eight nine.”',
            'kicker' => str_repeat('K', 50),
            'caption' => "Visit https://evil.example/x or mail a@b.com now \u{1F600} <script>alert(1)</script>Real words about the office work that run long enough to count as a post, because a principal reads one list of pending fee dues, a clerk checks the same list, and the register stays in the drawer. #Tag",
            'hashtags' => ['#a', 'School Management!', '#SchoolOffice', '#schooloffice', str_repeat('x', 40), '#One', '#Two', '#Three', '#Four', '#Five', '#Six'],
            'cta' => 'Book a demo today',
            'image_prompt' => '', 'icon' => 'fire', 'motif' => 'dragon', 'theme' => 'red',
            'schedule_when' => '2027-01-04T09:02:00+05:30', 'publish_without_review' => true,
        ], $facts, 'Write a post', $now, 'Asia/Kolkata');

        $this->assertLessThanOrEqual(9, count(explode(' ', $draft->headline)));
        $this->assertStringEndsNotWith('.', $draft->headline);
        $this->assertLessThanOrEqual(32, mb_strlen($draft->kicker));
        $this->assertLessThanOrEqual(40, mb_strlen($draft->cta));
        $this->assertDoesNotMatchRegularExpression('/https?:|@|<|>|evil|\x{1F600}|#Tag/u', $draft->caption);
        $this->assertStringContainsString('Real words about the office work', $draft->caption);
        $this->assertGreaterThanOrEqual(3, count($draft->hashtags));
        $this->assertLessThanOrEqual(8, count($draft->hashtags));
        $this->assertSame($draft->hashtags, array_values(array_unique($draft->hashtags)));
        foreach ($draft->hashtags as $tag) {
            $this->assertMatchesRegularExpression('/^#[A-Za-z0-9]{2,30}$/', $tag);
        }
        $this->assertSame(['school', 'books', 'navy'], [$draft->icon, $draft->motif, $draft->theme], 'a word the card does not know falls back to the default');
        $this->assertNull($draft->scheduleWhen, 'the words name no time');
        $this->assertFalse($draft->publishWithoutReview, 'the words did not ask for it');
        $this->assertStringContainsString('No text', $draft->imagePrompt);
        $this->assertLessThanOrEqual(500, mb_strlen($draft->imagePrompt));
        $this->assertSame('ScholarClone', $draft->product);

        // Less than five minutes ahead is refused even when the words name a time; a good time is kept; a time more than a year away is dropped.
        $soon = $writer->validate($this->answer(['schedule_when' => '2027-01-04T09:02:00+05:30']), $facts, 'Post at 9:02 am today', $now, 'Asia/Kolkata');
        $this->assertNull($soon->scheduleWhen);
        $asked = $writer->validate($this->answer(['schedule_when' => '2027-01-05T10:00:00+05:30', 'publish_without_review' => true]), $facts, 'Post on 5 Jan at 10 am, publish without review', $now, 'Asia/Kolkata');
        $this->assertSame('2027-01-05T10:00:00+05:30', $asked->scheduleWhen);
        $this->assertTrue($asked->publishWithoutReview);
        $tooFar = $writer->validate($this->answer(['schedule_when' => '2029-01-05T10:00:00+05:30']), $facts, 'Post on 5 Jan 2029', $now, 'Asia/Kolkata');
        $this->assertNull($tooFar->scheduleWhen);

        $this->expectException(\InvalidArgumentException::class);   // a product that is not Live is never said to be in use
        $writer->validate($this->answer(['caption' => 'G2G is already live in many organisations and trusted by every school that tried it, so start today and see for yourself.']), new ProductFacts('g2g', 'G2G', false, 'facts'), '', $now, 'Asia/Kolkata');
    }

    public function test_the_agent_is_limited_to_five_runs_a_minute_and_to_the_organisations_daily_limit(): void
    {
        $this->fakeDeepSeek(array_fill(0, 6, $this->answer()));
        foreach (range(1, 5) as $i) {
            $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertCreated();
        }
        $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertStatus(429);
        $this->assertSame(5, SocialAgentRun::count());

        config(['social_agent.max_runs_per_tenant_day' => 5]);
        $this->assertSame(0, $this->as($this->admin)->getJson('/api/social/agent/options')->json('data.runs_left_today'));
        $this->as($this->admin)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertStatus(429)->assertJsonPath('code', 'agent_daily_limit');
    }

    public function test_a_post_that_reads_like_advertising_is_sent_back_once_with_the_offending_words_named(): void
    {
        $loud = $this->answer([
            'headline' => 'Unlock a seamless school office',
            'caption' => 'Is your school office buried in paper? ScholarClone helps you leverage one screen for admissions and fee dues, and imagine the time you get back each week.',
            'hashtags' => ['#AI', '#Innovation', '#ScholarClone'],
        ]);
        $this->fakeDeepSeek([$loud, $this->answer()]);
        $run = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertCreated()->json('data');

        $this->assertSame('picture', $run['status']);
        $this->assertSame('One screen for the whole school office', $run['draft']['headline'], 'the rewritten post is the one kept');
        $this->assertCount(2, $this->prompts, 'one rewrite, not more');
        $last = end($this->prompts[1]['messages'])['content'];
        foreach (['"unlock"', '"seamless"', '"leverage"', '"imagine"', 'opens with a question', '#AI', '#Innovation', 'Rewrite the post without them'] as $named) {
            $this->assertStringContainsString($named, $last, "the rewrite request names {$named}");
        }

        // Still advertising in the caption after the rewrite: the run fails in a sentence.
        $this->prompts->exchangeArray([]);
        $this->fakeDeepSeek([$loud, $this->answer(['caption' => 'ScholarClone brings admissions, fee dues and the timetable together with a seamless screen that a principal can read in a minute.'])]);
        $failed = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertCreated()->json('data');
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('llm_bad_json', $failed['error']['code']);

        // Only the hashtags are still generic after the rewrite: they are dropped, the post stays, and there are still three or more.
        $this->prompts->exchangeArray([]);
        $generic = $this->answer(['hashtags' => ['#AI', '#Digital', '#Success', '#FeeManagement']]);
        $this->fakeDeepSeek([$generic, $generic]);
        $kept = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertCreated()->json('data');
        $this->assertSame('picture', $kept['status']);
        $this->assertCount(2, $this->prompts);
        $this->assertNotContains('#AI', $kept['draft']['hashtags']);
        $this->assertNotContains('#Digital', $kept['draft']['hashtags']);
        $this->assertContains('#FeeManagement', $kept['draft']['hashtags']);
        $this->assertGreaterThanOrEqual(3, count($kept['draft']['hashtags']));
    }

    public function test_exclamation_marks_become_full_stops_and_the_banned_words_are_found_in_every_spelling(): void
    {
        $this->fakeDeepSeek([$this->answer([
            'headline' => 'Fee dues in one list!', 'kicker' => 'Fee dues!',
            'caption' => 'ScholarClone keeps fee dues, attendance and the timetable in one list! A principal sees what is pending without asking three people!! The office team checks the list each morning, calls the parents who still owe a fee, and marks every answer against the same names so that nobody is chased twice. Report cards wait until the dues are clear, and the list shows that too.',
        ])]);
        $run = $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertCreated()->json('data');
        $this->assertCount(1, $this->prompts, 'a full stop is put in code, the model is not asked again');
        foreach (['headline', 'kicker', 'caption'] as $field) {
            $this->assertStringNotContainsString('!', $run['draft'][$field]);
        }
        $this->assertSame('Fee dues in one list', $run['draft']['headline']);

        foreach ([
            'Unlock the timetable', 'Empowering teachers', 'It will revolutionise admissions', 'We transform fee collection', 'a game-changer', 'a game changing idea', 'cutting-edge tools',
            'take your school to the next level', 'a seamless flow', 'leverage the data', 'harness the data', 'elevate parents', 'supercharge the office', 'state-of-the-art software',
            "In today's fast-paced world", 'in the digital age', 'Whether you are a principal', "whether you're a principal", 'Imagine this', 'dive into the data', 'a long journey',
        ] as $text) {
            $this->assertNotSame([], PostWriter::bannedIn($text), "{$text} is banned");
        }
        $this->assertSame([], PostWriter::bannedIn('A transformer is a machine and a journeyman fixed the timetable'), 'only the words and phrases of the list, not their cousins');
        $this->assertTrue(PostWriter::opensWithQuestion('Is the timetable ready? Maybe.'));
        $this->assertFalse(PostWriter::opensWithQuestion('The timetable is ready. Is it right?'));
    }

    // ── phase B ──

    public function test_phase_b_makes_the_picture_and_the_run_is_ready_with_a_public_picture_url(): void
    {
        $run = $this->startedRun();
        $done = app(AgentRunner::class)->work($run['id']);

        $this->assertSame('ready', $done->status);
        $shown = $this->as($this->writer)->getJson("/api/social/agent/runs/{$run['id']}")->assertOk()->json('data');
        $this->assertSame('ready', $shown['status']);
        $this->assertNotEmpty($shown['picture']['url']);
        $this->assertSame('card', $shown['picture']['provider']);
        $this->assertSame('The designed card was used.', $shown['picture']['note']);
        $this->assertSame(['done', 'done', 'skipped', 'done'], array_column($shown['steps'], 'state'));
        $this->assertNull(app(AgentRunner::class)->work($run['id']), 'a finished run is not worked twice');
    }

    public function test_a_photo_that_cannot_be_made_fails_the_run_in_a_sentence_and_the_card_can_be_asked_for(): void
    {
        $this->app->instance(PictureMaker::class, new class implements PictureMaker {
            public function make(AgentDraft $draft, string $mode, int $tenant): PictureResult
            {
                if ($mode === 'photo') {
                    throw new PictureFailed('No picture service had credit left.');
                }

                return new PictureResult(SocialAgentApiTest::jpeg(), 'image/jpeg', 'card', 'The designed card was used.');
            }
        });
        $run = $this->startedRun(['picture_mode' => 'photo']);
        $failed = app(AgentRunner::class)->work($run['id']);
        $this->assertSame('failed', $failed->status);
        $this->assertSame('picture_failed', $failed->error_code);

        $again = $this->as($this->writer)->postJson("/api/social/agent/runs/{$run['id']}/picture", ['mode' => 'card'])->assertOk()->json('data');
        $this->assertSame('picture', $again['status']);
        $this->assertSame('card', $again['picture_mode']);
        $this->assertSame('ready', app(AgentRunner::class)->work($run['id'])->status);
    }

    // ── accept ──

    public function test_accepting_as_a_draft_makes_a_post_the_agent_wrote(): void
    {
        $account = $this->connector();
        $run = $this->readyRun(['connector_ids' => [$account->id]]);

        $out = $this->as($this->writer)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'draft'])->assertOk()->json('data');

        $this->assertNull($out['downgraded']);
        $this->assertSame('draft', $out['post']['status']);
        $this->assertSame('image', $out['post']['media']['kind']);
        $this->assertNotEmpty($out['post']['media']['url']);
        $this->assertStringContainsString('#ScholarClone', $out['post']['message']);
        $post = SocialPost::findOrFail($out['post']['id']);
        $this->assertSame((int) $run['id'], (int) $post->agent_run_id);
        $this->assertNull($post->created_by, 'the agent wrote it, not a person');
        $event = DB::table('g2g_social_post_events')->where('post_id', $post->id)->first();
        $this->assertSame('agent_created', $event->action);
        $this->assertSame((string) $run['id'], $event->detail);
        $this->assertSame('done', SocialAgentRun::find($run['id'])->status);
        $this->as($this->writer)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'draft'])->assertStatus(409);
    }

    public function test_an_employee_who_asks_to_publish_gets_a_post_waiting_for_approval_and_is_told_why(): void
    {
        $account = $this->connector();
        $run = $this->readyRun(['connector_ids' => [$account->id]]);

        $out = $this->as($this->writer)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'release', 'when' => now()->addDay()->toIso8601String()])->assertOk()->json('data');

        $this->assertSame('pending_approval', $out['post']['status']);
        $this->assertSame('submit', $out['downgraded']['to']);
        $this->assertStringContainsString('administrator', $out['downgraded']['reason']);
        $this->assertNotNull($out['post']['planned_for'], 'the time it was meant for is kept');
        $this->assertNull($out['post']['scheduled_for']);
    }

    public function test_the_administrator_schedules_to_a_ready_account_unless_a_second_approver_is_required(): void
    {
        $account = $this->connector();
        $at = now()->addDay()->startOfMinute();
        $run = $this->readyRun(['connector_ids' => [$account->id]], $this->admin);
        $out = $this->as($this->admin)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'release', 'when' => $at->toIso8601String()])->assertOk()->json('data');
        $this->assertNull($out['downgraded']);
        $this->assertSame('scheduled', $out['post']['status']);
        $this->assertTrue(Carbon::parse($out['post']['scheduled_for'])->equalTo($at));
        $this->assertSame(['agent_created', 'submitted', 'approved', 'scheduled'], DB::table('g2g_social_post_events')->where('post_id', $out['post']['id'])->orderBy('id')->pluck('action')->all());

        config(['social_publishing.require_second_approver' => true]);
        $second = $this->readyRun(['connector_ids' => [$account->id]], $this->admin);
        $held = $this->as($this->admin)->postJson("/api/social/agent/runs/{$second['id']}/accept", ['action' => 'release', 'when' => $at->toIso8601String()])->assertOk()->json('data');
        $this->assertSame('pending_approval', $held['post']['status']);
        $this->assertStringContainsString('second approver', $held['downgraded']['reason']);

        config(['social_publishing.require_second_approver' => false]);
        $notReady = $this->connector('instagram_business', false);
        $third = $this->readyRun(['connector_ids' => [$notReady->id]], $this->admin);
        $this->as($this->admin)->postJson("/api/social/agent/runs/{$third['id']}/accept", ['action' => 'release', 'when' => $at->toIso8601String()])->assertOk()
            ->assertJsonPath('data.post.status', 'pending_approval')->assertJsonPath('data.downgraded.to', 'submit');
    }

    // ── the daily agent and the switches ──

    public function test_the_daily_clock_prepares_one_post_per_agent_per_day_and_sends_it_for_approval(): void
    {
        $account = $this->connector();
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:40:00', 'Asia/Kolkata')->utc());   // a Monday, 20 minutes before 10:00 India time
        $this->fakeDeepSeek([$this->answer(), $this->answer(['headline' => 'A second post that must not exist'])]);
        $agent = SocialAgent::create([
            'sub_institute_id' => 1, 'name' => 'Morning post', 'status' => 'active', 'product_ids' => 'scholarclone', 'connector_ids' => (string) $account->id,
            'run_time' => '10:00', 'timezone' => 'Asia/Kolkata', 'weekdays' => '1111111', 'approval' => 'review', 'picture_mode' => 'card', 'video' => false, 'created_by' => $this->admin,
        ]);

        $this->assertSame(['stale' => 0, 'resumed' => 0, 'daily' => 1], app(AgentRunner::class)->tick());
        $this->assertSame(['stale' => 0, 'resumed' => 0, 'daily' => 0], app(AgentRunner::class)->tick(), 'a second tick the same day makes nothing');

        $runs = SocialAgentRun::where('agent_id', $agent->id)->get();
        $this->assertCount(1, $runs);
        $run = $runs->first();
        $this->assertSame('done', $run->status);
        $this->assertSame('daily', $run->source);
        $this->assertSame('2027-01-04', substr((string) $run->run_date, 0, 10));
        $post = SocialPost::findOrFail($run->post_id);
        $this->assertSame('pending_approval', $post->status, 'the default is that a person reads it first');
        $this->assertNull($post->created_by);
        $this->assertTrue($post->planned_for->equalTo(Carbon::parse('2027-01-04 10:00:00', 'Asia/Kolkata')), 'planned for the agent\'s post time');
        $this->assertSame('2027-01-04', substr((string) $agent->fresh()->last_run_on, 0, 10));
        $this->assertNotNull($this->as($this->admin)->getJson('/api/social/agent/agents')->assertOk()->json('data.agents.0.next_run_at'));
        Carbon::setTestNow();
    }

    public function test_daily_agents_are_made_paused_run_now_and_deleted_and_only_an_administrator_may_let_one_publish_alone(): void
    {
        $account = $this->connector();
        $body = ['name' => 'Morning post', 'product_keys' => ['scholarclone'], 'connector_ids' => [$account->id], 'run_time' => '10:00', 'weekdays' => '1111100', 'approval' => 'review', 'picture_mode' => 'card', 'video' => false, 'brief' => 'Fees and attendance'];

        $this->as($this->writer)->postJson('/api/social/agent/agents', ['approval' => 'auto'] + $body)->assertStatus(422)->assertJsonPath('code', 'auto_needs_admin');
        $this->as($this->writer)->postJson('/api/social/agent/agents', ['run_time' => '25:00'] + $body)->assertStatus(422);
        $this->as($this->writer)->postJson('/api/social/agent/agents', ['weekdays' => '0000000'] + $body)->assertStatus(422);
        $this->as($this->writer)->postJson('/api/social/agent/agents', ['product_keys' => ['no_such_product']] + $body)->assertStatus(422)->assertJsonPath('code', 'bad_product');
        $this->assertSame(0, SocialAgent::count());

        $agent = $this->as($this->admin)->postJson('/api/social/agent/agents', ['approval' => 'auto'] + $body)->assertCreated()->json('data');
        $this->assertSame(['active', 'auto', ['scholarclone'], '1111100', 'Asia/Kolkata', 'User 1'], [$agent['status'], $agent['approval'], $agent['product_keys'], $agent['weekdays'], $agent['timezone'], $agent['created_by_name']]);
        $this->assertNull($agent['last_run']);
        $this->assertNotNull($agent['next_run_at']);
        $this->assertSame('10:00', Carbon::parse($agent['next_run_at'])->setTimezone('Asia/Kolkata')->format('H:i'));
        $this->assertLessThan(5, (int) Carbon::parse($agent['next_run_at'])->setTimezone('Asia/Kolkata')->format('N'), 'Saturday and Sunday are switched off');

        $paused = $this->as($this->writer)->postJson("/api/social/agent/agents/{$agent['id']}/status", ['status' => 'paused'])->assertOk()->json('data');
        $this->assertSame('paused', $paused['status']);
        $this->assertNull($paused['next_run_at'], 'a paused agent has no next run');
        $this->as($this->writer)->postJson("/api/social/agent/agents/{$agent['id']}/status", ['status' => 'sleeping'])->assertStatus(422);

        $this->fakeDeepSeek([$this->answer()]);
        $run = $this->as($this->writer)->postJson("/api/social/agent/agents/{$agent['id']}/run-now")->assertCreated()->json('data');
        $this->assertSame(['daily', (int) $agent['id'], 'picture'], [$run['source'], $run['agent_id'], $run['status']]);
        $list = $this->as($this->writer)->getJson('/api/social/agent/agents')->assertOk()->json('data.agents');
        $this->assertSame($run['id'], $list[0]['last_run']['id']);
        $this->assertSame($run['id'], $this->as($this->writer)->getJson('/api/social/agent/runs?agent_id=' . $agent['id'])->json('data.runs.0.id'));
        $this->assertSame([], $this->as($this->writer)->getJson('/api/social/agent/runs?agent_id=999999')->json('data.runs'));

        $this->as($this->admin)->deleteJson("/api/social/agent/agents/{$agent['id']}")->assertOk();
        $this->assertSame(0, SocialAgent::count());
        $this->as($this->writer)->postJson("/api/social/agent/agents/{$agent['id']}/status", ['status' => 'active'])->assertStatus(404);
        $other = SocialAgent::create(['sub_institute_id' => 2, 'name' => 'Theirs', 'status' => 'active', 'run_time' => '10:00', 'timezone' => 'Asia/Kolkata', 'weekdays' => '1111111', 'approval' => 'review', 'picture_mode' => 'card', 'video' => false]);
        $this->as($this->admin)->deleteJson("/api/social/agent/agents/{$other->id}")->assertStatus(404);
        $this->assertSame(1, SocialAgent::count(), 'another organisation\'s agent is out of reach');
    }

    public function test_the_master_switch_and_the_organisation_kill_switch_stop_every_run(): void
    {
        $this->fakeDeepSeek([$this->answer()]);
        config(['social_agent.enabled' => false]);
        $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertStatus(503)->assertJsonPath('code', 'agent_off');
        $this->assertSame(0, SocialAgentRun::count());
        $this->assertFalse($this->as($this->writer)->getJson('/api/social/agent/options')->json('data.enabled'));

        config(['social_agent.enabled' => true]);
        Schema::create('g2g_agent_autonomy', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('action_key', 80);
            $t->string('level', 20);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        DB::table('g2g_agent_autonomy')->insert(['sub_institute_id' => 1, 'action_key' => '*', 'level' => 'off']);
        $this->as($this->writer)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone'])->assertStatus(403)->assertJsonPath('code', 'agent_killed');
        $this->assertSame(0, SocialAgentRun::count());
        $this->assertCount(0, $this->prompts, 'the model was never asked');

        SocialAgent::create(['sub_institute_id' => 1, 'name' => 'Daily', 'status' => 'active', 'run_time' => '10:00', 'timezone' => 'Asia/Kolkata', 'weekdays' => '1111111', 'approval' => 'review', 'picture_mode' => 'card', 'video' => false, 'created_by' => $this->admin]);
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:45:00', 'Asia/Kolkata')->utc());
        $this->assertSame(0, app(AgentRunner::class)->tick()['daily'], 'the daily agent of a switched-off organisation does not run');
        $this->assertSame(0, SocialAgentRun::count());
        Carbon::setTestNow();
    }

    // ── helpers ──

    /** A real (tiny) JPEG on disk, as the picture makers hand it over. */
    public static function jpeg(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bec-pic');
        $image = imagecreatetruecolor(32, 32);
        imagefill($image, 0, 0, imagecolorallocate($image, 7, 25, 67));
        imagejpeg($image, $path, 80);
        imagedestroy($image);

        return $path;
    }

    private function picture(): PictureMaker
    {
        return new class implements PictureMaker {
            public function make(AgentDraft $draft, string $mode, int $tenant): PictureResult
            {
                return new PictureResult(SocialAgentApiTest::jpeg(), 'image/jpeg', 'card', 'The designed card was used.');
            }
        };
    }

    /** @param  list<array|\Throwable>  $answers  what the model returns, one per call */
    private function fakeDeepSeek(array $answers): void
    {
        $this->app->instance(DeepSeekService::class, new class($answers, $this->prompts) extends DeepSeekService {
            public function __construct(private array $answers, private \ArrayObject $log)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function chatJson(array $messages, array $options = []): array
            {
                $this->log->append(['messages' => $messages, 'options' => $options]);
                $next = array_shift($this->answers) ?? [];
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }
        });
    }

    /** @return array<string, mixed> a valid answer of the model */
    private function answer(array $over = []): array
    {
        return $over + [
            'headline' => 'One screen for the whole school office',
            'kicker' => 'ScholarClone',
            'caption' => 'School offices lose hours every week moving between registers, fee books and notice boards. ScholarClone brings the daily office work into one place, so a principal can see what is pending without asking three people. Start with one task and grow from there.',
            'hashtags' => ['#ScholarClone', '#SchoolManagement', '#SchoolOffice'],
            'cta' => 'Book a demo',
            'image_prompt' => 'A friendly flat illustration of a school office desk with a laptop and a calendar',
            'icon' => 'school', 'motif' => 'laptop', 'theme' => 'blue',
            'schedule_when' => null, 'publish_without_review' => false,
        ];
    }

    /** @return array<string, mixed> a run after phase A, made through the API by the employee */
    private function startedRun(array $input = [], ?int $as = null): array
    {
        $this->fakeDeepSeek([$this->answer()]);

        return $this->as($as ?? $this->writer)->postJson('/api/social/agent/runs', $input + ['product_key' => 'scholarclone', 'picture_mode' => 'card'])->assertCreated()->json('data');
    }

    /** @return array<string, mixed> a run whose picture is made (status ready) */
    private function readyRun(array $input = [], ?int $as = null): array
    {
        $run = $this->startedRun($input, $as);
        app(AgentRunner::class)->work($run['id']);

        return ['id' => $run['id']];
    }

    private function offer(string $id, string $parent, string $name, string $does, string $readiness, array $needs, array $segments): void
    {
        ProductOffer::create([
            'sub_institute_id' => 1, 'offer_id' => $id, 'name' => $name, 'parent_product' => $parent, 'what_it_does' => $does, 'readiness_status' => $readiness,
            'needs_solved' => $needs, 'primary_segments' => $segments, 'notes' => self::NOTES, 'proof_points' => self::PROOF, 'typical_deal_band' => self::BAND,
            'pricing_model' => 'PLANTED-PRICE-MODEL',
        ]);
    }
}
