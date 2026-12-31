<?php

namespace App\Domain\Social\Agent;

use Illuminate\Database\Eloquent\Model;

/**
 * One run of the agent: the brief, what it wrote (`draft`), the four steps, the picture and the video it made (kept in `options` as the media fields the media store returned), and
 * the post it became. The screen polls this row. JSON is stored as LONGTEXT (the live database has no JSON type).
 */
class SocialAgentRun extends Model
{
    use \App\Models\Concerns\SkipsGuardableColumnCheck;

    public const STEPS = ['write', 'picture', 'video', 'ready'];

    protected $table = 'g2g_social_agent_runs';

    protected $guarded = ['id'];

    protected $hidden = ['claim_token'];

    protected $casts = ['options' => 'array', 'steps' => 'array', 'draft' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    /** The four steps in their fixed order, filled in with `waiting` where the row has nothing yet. @return list<array{key: string, state: string, note: ?string}> */
    public function stepList(): array
    {
        $have = [];
        foreach ((array) $this->steps as $step) {
            if (is_array($step) && isset($step['key'])) {
                $have[(string) $step['key']] = $step;
            }
        }
        $out = [];
        foreach (self::STEPS as $key) {
            $out[] = [
                'key' => $key,
                'state' => (string) ($have[$key]['state'] ?? 'waiting'),
                'note' => isset($have[$key]['note']) && $have[$key]['note'] !== '' ? (string) $have[$key]['note'] : null,
            ];
        }

        return $out;
    }

    /** Sets one step (state and note) in the in-memory row; the caller saves. */
    public function setStep(string $key, string $state, ?string $note = null): void
    {
        $steps = $this->stepList();
        foreach ($steps as $i => $step) {
            if ($step['key'] === $key) {
                $steps[$i] = ['key' => $key, 'state' => $state, 'note' => $note !== null ? mb_substr($note, 0, 300) : null];
            }
        }
        $this->steps = $steps;
    }

    /** One value of `options`. */
    public function option(string $key, mixed $default = null): mixed
    {
        return ((array) $this->options)[$key] ?? $default;
    }

    /** Sets one value of `options` in the in-memory row; the caller saves. */
    public function setOption(string $key, mixed $value): void
    {
        $options = (array) $this->options;
        if ($value === null) {
            unset($options[$key]);
        } else {
            $options[$key] = $value;
        }
        $this->options = $options;
    }
}
