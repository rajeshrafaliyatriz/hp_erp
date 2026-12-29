<?php

namespace Tests\Feature;

use App\Domain\Social\Agent\AgentRunner;
use App\Domain\Social\Agent\SocialAgent;
use App\Domain\Social\Agent\SocialAgentRun;
use App\Domain\Social\SocialPost;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsAgentWorld;
use Tests\Feature\Concerns\BuildsSocialWorld;
use Tests\TestCase;

/** Who may publish without review, and how many posts a run makes: the findings of the independent review. The model, the picture and the video are faked; nothing reaches a network. */
class SocialAgentRightsTest extends TestCase
{
    use BuildsAgentWorld;
    use BuildsSocialWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSocialWorld();
        $this->buildAgentWorld();
    }

    public function test_with_a_second_approver_required_the_person_who_accepted_the_agents_post_cannot_release_it_but_another_administrator_can(): void
    {
        config(['social_publishing.require_second_approver' => true]);
        $account = $this->connector();
        $run = $this->readyRun(['connector_ids' => [$account->id]], $this->admin);
        $post = $this->as($this->admin)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'draft'])->assertOk()->json('data.post');
        $when = now()->addDay()->toIso8601String();

        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => $when])->assertStatus(403)->assertJsonPath('code', 'second_approver_required');
        $this->assertSame('draft', SocialPost::find($post['id'])->status);
        $this->assertSame((int) $this->admin, (int) DB::table('g2g_social_post_events')->where('post_id', $post['id'])->where('action', 'agent_created')->value('user_id'), 'the history says who accepted it');

        $second = $this->socialUser(1);
        $this->as($second)->postJson("/api/social/posts/{$post['id']}/release", ['when' => $when])->assertOk()->assertJsonPath('data.status', 'scheduled');
    }

    public function test_a_disabled_administrator_and_one_of_another_organisation_are_not_administrators_for_the_agent(): void
    {
        $runner = app(AgentRunner::class);
        $this->assertTrue($runner->isAdmin($this->admin, 1));
        $this->assertFalse($runner->isAdmin($this->writer, 1), 'an employee');
        $this->assertFalse($runner->isAdmin($this->otherTenantAdmin, 1), 'an administrator of another organisation');
        $this->assertTrue($runner->isAdmin($this->otherTenantAdmin, 2));
        $this->assertFalse($runner->isAdmin(null, 1));
        DB::table('tbluser')->where('id', $this->admin)->update(['status' => 0]);
        $this->assertFalse($runner->isAdmin($this->admin, 1), 'tbluser.status is 1 or 0: a person who is switched off is not an administrator');
    }

    public function test_an_agent_set_to_publish_on_its_own_is_paused_with_a_note_when_its_owner_is_no_longer_an_active_administrator(): void
    {
        $account = $this->connector();
        $agent = SocialAgent::create([
            'sub_institute_id' => 1, 'name' => 'Morning post', 'status' => 'active', 'product_ids' => 'scholarclone', 'connector_ids' => (string) $account->id, 'run_time' => '10:00',
            'timezone' => 'Asia/Kolkata', 'weekdays' => '1111111', 'approval' => 'auto', 'picture_mode' => 'card', 'video' => false, 'created_by' => $this->admin,
        ]);
        DB::table('tbluser')->where('id', $this->admin)->update(['status' => 0]);
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:45:00', 'Asia/Kolkata')->utc());
        $this->fakeDeepSeek([$this->answer()]);

        $this->assertSame(0, app(AgentRunner::class)->tick()['daily']);
        $this->assertSame('paused', $agent->fresh()->status);
        $note = SocialAgentRun::where('agent_id', $agent->id)->firstOrFail();
        $this->assertSame(['failed', 'agent_paused'], [$note->status, $note->error_code]);
        $this->assertStringContainsString('no longer an active administrator', (string) $note->error);
        $this->assertCount(0, $this->prompts, 'nothing was written, nothing was spent');
        $this->assertSame(0, SocialPost::count());
        $this->assertSame(0, app(AgentRunner::class)->tick()['daily'], 'a paused agent is left alone the next minute');
        Carbon::setTestNow();
    }

    public function test_run_now_by_a_person_who_is_not_an_administrator_never_publishes_under_the_owners_rights(): void
    {
        $account = $this->connector();
        $agent = SocialAgent::create([
            'sub_institute_id' => 1, 'name' => 'Morning post', 'status' => 'active', 'product_ids' => 'scholarclone', 'connector_ids' => (string) $account->id, 'run_time' => '10:00',
            'timezone' => 'Asia/Kolkata', 'weekdays' => '1111111', 'approval' => 'auto', 'picture_mode' => 'card', 'video' => false, 'created_by' => $this->admin,
            'brief' => 'Post it tomorrow at 10 am',
        ]);
        $tomorrow = now('Asia/Kolkata')->addDay()->setTime(10, 0)->toIso8601String();

        $this->fakeDeepSeek([$this->answer(['schedule_when' => $tomorrow])]);
        $byEmployee = $this->as($this->writer)->postJson("/api/social/agent/agents/{$agent->id}/run-now")->assertCreated()->json('data');
        app(AgentRunner::class)->work($byEmployee['id']);
        $row = SocialAgentRun::findOrFail($byEmployee['id']);
        $this->assertSame((int) $this->writer, (int) $row->user_id, 'the run is the employee\'s');
        $this->assertSame('done', $row->status);
        $post = SocialPost::findOrFail($row->post_id);
        $this->assertSame('pending_approval', $post->status, 'an employee cannot make an agent publish on its own');
        $this->assertNull($post->scheduled_for);
        $this->assertStringContainsString('Only an administrator can publish without review', (string) $row->option('review_note'));
        $shown = $this->as($this->writer)->getJson("/api/social/agent/runs/{$byEmployee['id']}")->assertOk()->json('data');
        $this->assertSame('review', $shown['review']['effective'], 'the run says what really happened, not what was asked');
        $this->assertStringContainsString('administrator', (string) $shown['review']['note']);
        $this->assertNull(DB::table('g2g_social_post_events')->where('post_id', $post->id)->whereIn('action', ['approved', 'scheduled'])->value('id'));

        $this->fakeDeepSeek([$this->answer(['schedule_when' => $tomorrow])]);
        $byAdmin = $this->as($this->admin)->postJson("/api/social/agent/agents/{$agent->id}/run-now")->assertCreated()->json('data');
        app(AgentRunner::class)->work($byAdmin['id']);
        $scheduled = SocialPost::findOrFail(SocialAgentRun::findOrFail($byAdmin['id'])->post_id);
        $this->assertSame('scheduled', $scheduled->status, 'an administrator\'s own "Run now" may');
        $approved = DB::table('g2g_social_post_events')->where('post_id', $scheduled->id)->where('action', 'approved')->first();
        $this->assertStringContainsString('Approved by the daily agent Morning post for User 1', (string) $approved->detail);
    }

    public function test_a_daily_agent_with_video_on_still_makes_its_post_when_the_video_is_not_there(): void
    {
        $account = $this->connector();
        $agent = SocialAgent::create([
            'sub_institute_id' => 1, 'name' => 'Morning post', 'status' => 'active', 'product_ids' => 'scholarclone', 'connector_ids' => (string) $account->id, 'run_time' => '10:00',
            'timezone' => 'Asia/Kolkata', 'weekdays' => '1111111', 'approval' => 'review', 'picture_mode' => 'card', 'video' => true, 'created_by' => $this->admin,
        ]);
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:45:00', 'Asia/Kolkata')->utc());
        $this->fakeDeepSeek([$this->answer()]);

        $this->assertSame(1, app(AgentRunner::class)->tick()['daily']);
        $run = SocialAgentRun::where('agent_id', $agent->id)->firstOrFail();
        $this->assertSame(['done', 'unavailable'], [$run->status, $run->option('video_state')]);
        $post = SocialPost::findOrFail($run->post_id);
        $this->assertSame('pending_approval', $post->status);
        $this->assertSame('image', $post->mediaKind(), 'the picture goes when there is no video');
        Carbon::setTestNow();
    }

    public function test_one_run_makes_one_post_however_many_times_it_is_accepted(): void
    {
        $account = $this->connector();
        $run = $this->readyRun(['connector_ids' => [$account->id]]);
        $first = $this->as($this->writer)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'draft'])->assertOk()->json('data.post');
        $this->as($this->writer)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'draft'])->assertStatus(409)->assertJsonPath('code', 'already_accepted');
        $this->assertSame(1, SocialPost::count());

        // A call that arrives while the first is still working finds the post the first one made (the run row is locked meanwhile) and does not make another.
        SocialAgentRun::whereKey($run['id'])->update(['status' => 'ready']);
        $again = $this->as($this->writer)->postJson("/api/social/agent/runs/{$run['id']}/accept", ['action' => 'draft'])->assertOk()->json('data.post');
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame(1, SocialPost::count());
        $this->assertSame(1, DB::table('g2g_social_post_events')->where('action', 'agent_created')->count());
    }

    public function test_the_worker_and_the_clock_skip_quietly_when_the_tables_are_not_there(): void
    {
        \Illuminate\Support\Facades\Schema::dropIfExists('g2g_social_agent_runs');
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('social:agent-work', ['run' => 1]));
        $this->assertStringContainsString('not migrated', \Illuminate\Support\Facades\Artisan::output());
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('social:agent-tick'));
        $this->assertStringContainsString('not migrated', \Illuminate\Support\Facades\Artisan::output());
    }

    public function test_a_run_whose_worker_died_is_picked_up_again_and_a_live_one_is_left_alone(): void
    {
        $run = $this->startedRun();
        DB::table('g2g_social_agent_runs')->where('id', $run['id'])->update(['claim_token' => 'dead-worker', 'updated_at' => now()->subMinutes(10)->toDateTimeString()]);

        $this->assertSame(1, app(AgentRunner::class)->tick()['resumed']);
        $row = SocialAgentRun::findOrFail($run['id']);
        $this->assertSame('ready', $row->status, 'the clock let go of the dead claim and finished the picture');
        $this->assertNotSame('dead-worker', DB::table('g2g_social_agent_runs')->where('id', $run['id'])->value('claim_token'));

        $live = $this->startedRun();
        DB::table('g2g_social_agent_runs')->where('id', $live['id'])->update(['claim_token' => 'working', 'updated_at' => now()->subSeconds(30)->toDateTimeString()]);
        $this->assertSame(0, app(AgentRunner::class)->tick()['resumed']);
        $this->assertSame('picture', SocialAgentRun::findOrFail($live['id'])->status);
    }
}
