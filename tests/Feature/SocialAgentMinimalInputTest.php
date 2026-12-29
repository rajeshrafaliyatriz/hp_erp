<?php

namespace Tests\Feature;

use App\Domain\Social\Agent\AgentFailure;
use App\Domain\Social\Agent\AgentRunner;
use App\Domain\Social\Agent\HashtagList;
use App\Domain\Social\Agent\PersonText;
use App\Domain\Social\Agent\SocialAgentAi;
use App\Domain\Social\Agent\SocialAgentRun;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsAgentWorld;
use Tests\Feature\Concerns\BuildsSocialWorld;
use Tests\TestCase;

/**
 * Minimal input ("minimal input, proper work"): nothing but the click is needed, the agent picks the product and the angle. The words and hashtags a person edits are kept as they typed them.
 * And the model fallback: DeepSeek failing in any way except a bad answer is answered by Gemini. Everything is faked; nothing reaches a network.
 */
class SocialAgentMinimalInputTest extends TestCase
{
    use BuildsAgentWorld;
    use BuildsSocialWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSocialWorld();
        $this->buildAgentWorld();
    }

    // ── minimal input ──

    public function test_a_run_with_no_brief_and_no_product_still_works_and_the_prompt_asks_the_agent_for_its_own_angle(): void
    {
        $this->fakeDeepSeek([$this->answer(), $this->answer(), $this->answer()]);

        $first = $this->as($this->writer)->postJson('/api/social/agent/runs', [])->assertCreated()->json('data');
        $second = $this->as($this->writer)->postJson('/api/social/agent/runs', ['brief' => '', 'product_key' => null])->assertCreated()->json('data');
        $third = $this->as($this->writer)->postJson('/api/social/agent/runs', ['brief' => '   '])->assertCreated()->json('data');

        foreach ([$first, $second, $third] as $run) {
            $this->assertSame('picture', $run['status']);
            $this->assertSame('', $run['brief']);
            $this->assertNotNull($run['product'], 'the agent picked a product');
            $this->assertNotNull($run['draft']);
            $this->assertNull($run['error']);
        }
        $options = $this->as($this->writer)->getJson('/api/social/agent/options')->json('data.products');
        $this->assertContains($first['product']['key'], array_column($options, 'key'));

        $prompt = $this->lastUser(0);
        foreach (['No instruction. Pick ONE weekly job from the facts that a named person does', '(a principal reading fee dues, an HR head matching job titles to roles, a finance manager closing the month)',
            'Do not copy a sentence of the facts.', 'Choose a job that none of the earlier posts covers.'] as $part) {
            $this->assertStringContainsString($part, $prompt);
        }

        // A person's own words still win.
        $this->fakeDeepSeek([$this->answer()]);
        $this->as($this->admin)->postJson('/api/social/agent/runs', ['product_key' => 'scholarclone', 'brief' => 'Post about fee dues'])->assertCreated();
        $this->assertStringNotContainsString('No instruction. Pick ONE weekly job', $this->lastUser(3));
        $this->assertStringContainsString('Post about fee dues', $this->lastUser(3));
    }

    public function test_a_daily_agent_needs_only_a_time_and_the_clock_and_run_now_pick_the_product_and_the_angle(): void
    {
        $made = $this->as($this->writer)->postJson('/api/social/agent/agents', ['run_time' => '10:00'])->assertCreated()->json('data');
        $this->assertSame(['Daily post', 'active', 'review', [], [], '', 'auto', false], [$made['name'], $made['status'], $made['approval'], $made['product_keys'], $made['connector_ids'], $made['brief'], $made['picture_mode'], $made['video']]);

        Carbon::setTestNow(Carbon::parse('2027-01-04 09:45:00', 'Asia/Kolkata')->utc());
        $this->fakeDeepSeek([$this->answer()]);
        $this->assertSame(1, app(AgentRunner::class)->tick()['daily']);
        $run = SocialAgentRun::where('agent_id', $made['id'])->firstOrFail();
        $this->assertNotNull($run->product_ref, 'the agent chose a product');
        $this->assertSame('', (string) $run->brief);
        $this->assertStringContainsString('No instruction. Pick ONE weekly job', $this->lastUser(0));
        $this->assertSame('ready', $run->status, 'with no account chosen the post is ready for a person, and the run says why it was not sent for approval');
        $this->assertStringContainsString('account', (string) $run->option('review_note'));
        Carbon::setTestNow();

        $this->fakeDeepSeek([$this->answer()]);
        $now = $this->as($this->writer)->postJson("/api/social/agent/agents/{$made['id']}/run-now")->assertCreated()->json('data');
        $this->assertSame('picture', $now['status']);
        $this->assertNotNull($now['product']);
    }

    // ── the person's own words and hashtags ──

    public function test_the_hashtags_a_person_chose_are_kept_exactly_and_the_agents_own_rules_do_not_apply_to_them(): void
    {
        $this->assertSame(['#AI', '#FeeManagement', '#SchoolFees'], HashtagList::sanitize(['#AI', 'Fee-Management', 'x', '#feemanagement', str_repeat('y', 40), '#SchoolFees']));
        $this->assertSame(['#Admissions'], HashtagList::sanitize(['#Admissions']), 'one tag stays one tag');
        $this->assertSame([], HashtagList::sanitize([]));
        $this->assertSame([], HashtagList::sanitize(['x', '!!', '#', '']), 'only unusable entries: nothing, not a refill');
        $this->assertSame(array_map(fn (int $n) => '#Tag' . $n, range(1, 8)), HashtagList::sanitize(array_map(fn (int $n) => '#Tag' . $n, range(1, 12))));
        $this->assertFalse(HashtagList::changed(['#Admissions', ' FeeDues '], ['#Admissions', '#FeeDues']), 'a leading # and spaces are not changes');
        $this->assertTrue(HashtagList::changed(['Fee-Management'], ['#FeeManagement']));

        $account = $this->connector();
        $accept = fn (array $body, ?int $as = null) => $this->as($as ?? $this->writer)->postJson('/api/social/agent/runs/' . $this->readyRun(['connector_ids' => [$account->id]], $as)['id'] . '/accept', ['action' => 'draft'] + $body)->assertOk()->json('data');
        $tail = fn (array $answer) => substr((string) $answer['post']['message'], (int) strrpos((string) $answer['post']['message'], "\n\n") + 2);

        $generic = $accept(['hashtags' => ['#AI', 'Fee-Management', '#Innovation']]);
        $this->assertSame('#AI #FeeManagement #Innovation', $tail($generic), 'generic tags are the person\'s choice, and nothing is added back');
        $this->assertCount(1, $generic['notes'], 'the server says it changed one tag');
        $this->assertStringContainsString('hashtag', $generic['notes'][0]);

        $none = $accept(['hashtags' => []], $this->admin);
        $this->assertStringNotContainsString('#', (string) $none['post']['message'], 'an empty list means no hashtags');
        $this->assertSame([], $none['notes']);

        $one = $accept(['hashtags' => ['#Admissions']], $this->admin);
        $this->assertSame('#Admissions', $tail($one));
        $this->assertSame(1, substr_count((string) $one['post']['message'], '#'));

        $kept = $accept([], $this->admin);
        $this->assertSame('#ScholarClone #SchoolManagement #SchoolOffice', $tail($kept), 'no hashtags key: the agent\'s own tags stay');
    }

    public function test_the_caption_a_person_typed_keeps_their_links_emails_emoji_and_tags_and_loses_only_markup_and_hidden_characters(): void
    {
        $account = $this->connector();
        $typed = "Fees are due on the 10th.\r\nPay at https://school.example/pay or mail office@school.example \u{1F389} #FeeDues <b>today</b>\u{200B} and I <3 you";
        $run = $this->readyRun(['connector_ids' => [$account->id]]);
        $out = $this->as($this->writer)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'draft', 'caption' => $typed, 'hashtags' => ['#Kept']])->assertOk()->json('data');

        $message = (string) $out['post']['message'];
        foreach (['https://school.example/pay', 'office@school.example', "\u{1F389}", '#FeeDues', 'I <3 you', "Fees are due on the 10th.\nPay at"] as $kept) {
            $this->assertStringContainsString($kept, $message, "{$kept} is the person's own and stays");
        }
        $this->assertStringNotContainsString('<b>', $message);
        $this->assertStringNotContainsString("\u{200B}", $message);
        $this->assertStringContainsString(' today ', ' ' . $message . ' ');
        $this->assertStringEndsWith("\n\n#Kept", $message);
        $this->assertEqualsCanonicalizing(['HTML tags were removed from your text.', 'Hidden characters were removed from your text.'], $out['notes']);

        // Too long: cut to what a post may hold, and said so.
        $run2 = $this->readyRun(['connector_ids' => [$account->id]]);
        $long = $this->as($this->writer)->postJson("/api/social/agent/runs/{$run2['id']}/accept", ['action' => 'draft', 'caption' => str_repeat('Fees are due. ', 400), 'hashtags' => []])->assertOk()->json('data');
        $this->assertLessThanOrEqual(3000, mb_strlen((string) $long['post']['message']));
        $this->assertStringContainsString('cut to', implode(' ', $long['notes']));

        $plain = PersonText::clean("  Hello\r\nworld  ");
        $this->assertSame(['text' => "Hello\nworld", 'notes' => []], $plain, 'trimming and line breaks are not worth a note');
    }

    // ── the model fallback ──

    public function test_any_deepseek_failure_except_a_bad_answer_is_answered_by_gemini(): void
    {
        config(['deepseek.api_key' => 'test-deepseek-key-not-real', 'ai.provider.gemini.api_key' => 'test-gemini-key-not-real']);
        // One fake whose DeepSeek answer is changed between the questions (a second Http::fake() would not replace the first one).
        $deepseek = null;
        Http::fake(function (HttpRequest $r) use (&$deepseek) {   // by reference: the answer of DeepSeek is changed below
            return match (true) {
                str_contains($r->url(), 'api.deepseek.com') => $deepseek,
                str_contains($r->url(), 'generativelanguage.googleapis.com') => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['ok' => true])]]], 'finishReason' => 'STOP']]], 200),
                default => Http::response('down', 503),
            };
        });
        $ask = fn () => app(SocialAgentAi::class)->json([['role' => 'user', 'content' => 'Write one post.']], 1, null);
        $geminiCalls = fn (): int => Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'generativelanguage.googleapis.com'))->count();

        // An internal server error, a refusal the old pattern never knew by its words, and a bad gateway: each is answered by Gemini.
        foreach ([
            Http::response(['error' => ['message' => 'Internal Server Error']], 500),
            Http::response(['error' => ['message' => 'Model Not Exist']], 400),
            Http::response('Bad Gateway', 502),
        ] as $n => $answerOfDeepSeek) {
            $deepseek = $answerOfDeepSeek;
            $answer = $ask();
            $this->assertSame('gemini', $answer['provider'], "failure {$n}");
            $this->assertSame(['ok' => true], $answer['data']);
            $this->assertSame($n + 1, $geminiCalls(), 'Gemini was asked once for each');
        }

        // A bad answer (not JSON) is not a provider problem: Gemini is not asked, and the writer is told the answer was no use.
        $deepseek = Http::response(['choices' => [['message' => ['content' => 'I would rather not say.'], 'finish_reason' => 'stop']], 'usage' => []], 200);
        try {
            $ask();
            $this->fail('a bad answer must not be passed off as a post');
        } catch (AgentFailure $e) {
            $this->assertSame('llm_bad_json', $e->errorCode);
        }
        $this->assertSame(3, $geminiCalls(), 'Gemini was not asked about a bad answer');

        // A good answer of DeepSeek is used, and Gemini is not asked.
        $deepseek = Http::response(['choices' => [['message' => ['content' => json_encode(['ok' => 'deepseek'])], 'finish_reason' => 'stop']], 'usage' => []], 200);
        $this->assertSame(['data' => ['ok' => 'deepseek'], 'provider' => 'deepseek'], $ask());
        $this->assertSame(3, $geminiCalls());

    }

    public function test_when_both_providers_are_down_the_run_fails_in_one_plain_sentence(): void
    {
        config(['deepseek.api_key' => 'test-deepseek-key-not-real', 'ai.provider.gemini.api_key' => 'test-gemini-key-not-real']);
        Http::fake(fn (HttpRequest $r) => Http::response('down', 503));
        try {
            app(SocialAgentAi::class)->json([['role' => 'user', 'content' => 'Write one post.']], 1, null);
            $this->fail('both providers are down');
        } catch (AgentFailure $e) {
            $this->assertSame('llm_unavailable', $e->errorCode);
            $this->assertDoesNotMatchRegularExpression('/Exception|#\d|\.php/', $e->getMessage());
        }
    }
}
