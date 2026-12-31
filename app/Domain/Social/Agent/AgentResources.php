<?php

namespace App\Domain\Social\Agent;

use App\Domain\Social\SocialPost;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The JSON both ends use (docs/agentic-crm/briefs/SOCIAL-AGENT-CONTRACT.md): Run, RunSummary and Agent. The field names here ARE the contract; change them nowhere else.
 */
final class AgentResources
{
    /** @return array<string, mixed> the Run */
    public static function run(SocialAgentRun $run): array
    {
        $media = (array) $run->option('media_picture', []);
        $clip = (array) $run->option('media_video', []);
        $want = (bool) $run->option('want_video', false);
        $post = $run->post_id ? SocialPost::query()->whereKey($run->post_id)->first(['id', 'status']) : null;
        $label = (string) ($run->option('product_label') ?: (((array) $run->draft)['product'] ?? ''));

        return [
            'id' => (int) $run->id,
            'status' => (string) $run->status,
            'source' => (string) $run->source,
            'agent_id' => $run->agent_id ? (int) $run->agent_id : null,
            'product' => $run->product_ref ? ['key' => (string) $run->product_ref, 'label' => $label !== '' ? $label : (string) $run->product_ref] : null,
            'brief' => (string) $run->brief,
            'draft' => $run->draft ? self::draft((array) $run->draft) : null,
            'steps' => $run->stepList(),
            'picture' => ($media['media_url'] ?? null) ? [
                'url' => (string) $media['media_url'],
                'provider' => (string) ($run->image_provider ?: 'card'),
                'note' => $run->image_note !== null && $run->image_note !== '' ? (string) $run->image_note : null,
            ] : null,
            'video' => [
                'state' => $want ? (string) $run->option('video_state', 'working') : 'off',
                'url' => ($clip['media_url'] ?? null) ? (string) $clip['media_url'] : null,
                'duration_ms' => isset($clip['media_duration_ms']) ? (int) $clip['media_duration_ms'] : null,
                'note' => $want && $run->option('video_note') ? (string) $run->option('video_note') : null,
            ],
            'schedule' => [
                'when' => $run->option('schedule_when') ? (string) $run->option('schedule_when') : null,
                'from' => in_array($run->option('schedule_from'), ['words', 'picker'], true) ? (string) $run->option('schedule_from') : null,
            ],
            'review' => [
                'asked' => $run->option('review_asked') === 'auto' ? 'auto' : 'review',
                'effective' => $run->option('review_effective') === 'auto' ? 'auto' : 'review',
                'note' => $run->option('review_note') ? (string) $run->option('review_note') : null,
            ],
            'llm' => in_array($run->llm_provider, ['deepseek', 'gemini'], true) ? (string) $run->llm_provider : null,
            'connector_ids' => array_values(array_map('intval', (array) $run->option('connector_ids', []))),
            'picture_mode' => in_array($run->option('picture_mode'), ['auto', 'photo', 'card'], true) ? (string) $run->option('picture_mode') : 'auto',
            'want_video' => $want,
            'post' => $post ? ['id' => (int) $post->id, 'status' => (string) $post->status] : null,
            'error' => self::error($run),
            'created_at' => $run->created_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    /** @param  array<string, mixed>  $d  @return array<string, mixed> the Draft */
    public static function draft(array $d): array
    {
        $draft = AgentDraft::fromArray($d);

        return $draft->toArray();
    }

    /**
     * @param  Collection<int, SocialAgentRun>  $runs
     * @return list<array<string, mixed>> the RunSummary list (the posts' states are read in one query)
     */
    public static function summaries(Collection $runs): array
    {
        $ids = $runs->pluck('post_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $states = $ids === [] ? [] : SocialPost::query()->whereIn('id', $ids)->pluck('status', 'id')->all();

        return $runs->map(fn (SocialAgentRun $run) => self::summary($run, $states))->values()->all();
    }

    /** @param  array<int, string>|null  $postStates  post id => status; null reads the post */
    public static function summary(SocialAgentRun $run, ?array $postStates = null): array
    {
        $status = null;
        if ($run->post_id) {
            $status = $postStates !== null ? ($postStates[(int) $run->post_id] ?? null) : SocialPost::query()->whereKey($run->post_id)->value('status');
        }
        $draft = (array) $run->draft;

        return [
            'id' => (int) $run->id,
            'status' => (string) $run->status,
            'source' => (string) $run->source,
            'agent_id' => $run->agent_id ? (int) $run->agent_id : null,
            'product_label' => (string) ($run->option('product_label') ?: ($draft['product'] ?? $run->product_ref ?? '')),
            'headline' => (string) ($draft['headline'] ?? ''),
            'image_provider' => $run->image_provider ? (string) $run->image_provider : null,
            'post' => $run->post_id && $status !== null ? ['id' => (int) $run->post_id, 'status' => (string) $status] : null,
            'error' => self::error($run),
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }

    /** @return array{code: string, message: string}|null */
    private static function error(SocialAgentRun $run): ?array
    {
        if ($run->status !== 'failed' && ! $run->error_code && ! $run->error) {
            return null;
        }

        return ['code' => (string) ($run->error_code ?: 'failed'), 'message' => (string) ($run->error ?: 'The agent could not finish this post.')];
    }

    /** @return array<string, mixed> the Agent */
    public static function agent(SocialAgent $agent, ?SocialAgentRun $last = null, ?string $creatorName = null): array
    {
        return [
            'id' => (int) $agent->id,
            'name' => (string) $agent->name,
            'status' => $agent->status === 'paused' ? 'paused' : 'active',
            'product_keys' => $agent->productKeys(),
            'connector_ids' => $agent->connectorIds(),
            'run_time' => (string) $agent->run_time,
            'timezone' => (string) $agent->timezone,
            'weekdays' => (string) $agent->weekdays,
            'approval' => $agent->approval === 'auto' ? 'auto' : 'review',
            'picture_mode' => in_array($agent->picture_mode, ['auto', 'photo', 'card'], true) ? (string) $agent->picture_mode : 'auto',
            'video' => (bool) $agent->video,
            'brief' => (string) $agent->brief,
            'last_run' => $last ? self::summary($last) : null,
            'next_run_at' => self::nextRunAt($agent)?->toIso8601String(),
            'created_by_name' => $creatorName,
        ];
    }

    /**
     * The next time this agent's post goes out: its run time on the next allowed weekday, in its own time zone. A paused agent has none; today counts only while its time has not
     * passed and it has not run today.
     */
    public static function nextRunAt(SocialAgent $agent, ?Carbon $now = null): ?Carbon
    {
        if ($agent->status === 'paused' || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string) $agent->run_time, $m) !== 1 || preg_match('/^[01]{7}$/', (string) $agent->weekdays) !== 1 || ! str_contains((string) $agent->weekdays, '1')) {
            return null;
        }
        try {
            $tz = (string) ($agent->timezone ?: 'UTC');
            $local = ($now ?? now())->copy()->setTimezone($tz);
            $lastRun = $agent->last_run_on ? substr((string) $agent->last_run_on, 0, 10) : null;
            for ($i = 0; $i <= 8; $i++) {
                $day = $local->copy()->startOfDay()->addDays($i);
                if ($agent->weekdays[((int) $day->format('N')) - 1] !== '1') {
                    continue;
                }
                $at = $day->copy()->setTime((int) $m[1], (int) $m[2]);
                if ($at->lte($local) || ($i === 0 && $lastRun === $day->toDateString())) {
                    continue;
                }

                return $at;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /** @param  list<int|null>  $userIds  @return array<int, string> user id => name */
    public static function names(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($ids === []) {
            return [];
        }

        return DB::table('tbluser')->whereIn('id', $ids)->get()->mapWithKeys(function ($u) {
            $name = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));

            return [(int) $u->id => $name !== '' ? $name : (string) ($u->user_name ?? "User {$u->id}")];
        })->all();
    }
}
