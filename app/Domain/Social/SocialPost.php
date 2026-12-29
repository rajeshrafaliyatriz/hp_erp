<?php

namespace App\Domain\Social;

use Illuminate\Database\Eloquent\Model;

class SocialPost extends Model
{
    use \App\Models\Concerns\SkipsGuardableColumnCheck;

    protected $table = 'g2g_social_posts';

    protected $guarded = ['id'];

    protected $casts = ['submitted_at' => 'datetime', 'approved_at' => 'datetime', 'scheduled_for' => 'datetime', 'made_for_kids' => 'boolean'];

    public function targets()
    {
        return $this->hasMany(SocialPostTarget::class, 'post_id')->orderBy('id');
    }

    /** What an approval covers: the words, the link, the image or video, its title and audience, and the accounts. Any change to one of them needs a new approval. */
    public function contentHash(): string
    {
        $accounts = $this->targets()->get()->map(fn (SocialPostTarget $t) => $t->platform . ':' . $t->external_account_id)->sort()->values()->all();

        $parts = [(string) $this->message, (string) $this->link_url, (string) $this->media_hash, $accounts];
        // Added only when set, so that approvals given before video posts existed stay valid.
        if ((string) $this->title !== '' || $this->made_for_kids) {
            $parts[] = [(string) $this->title, (bool) $this->made_for_kids];
        }

        return hash('sha256', (string) json_encode($parts));
    }

    public function isVideo(): bool
    {
        return str_starts_with((string) $this->media_mime, 'video/');
    }

    public function record(string $action, ?int $userId, ?string $detail = null, ?int $targetId = null): void
    {
        \Illuminate\Support\Facades\DB::table('g2g_social_post_events')->insert([
            'sub_institute_id' => $this->sub_institute_id, 'post_id' => $this->id, 'target_id' => $targetId, 'action' => $action,
            'user_id' => $userId, 'detail' => $detail === null ? null : mb_substr($detail, 0, 1000), 'created_at' => now(),
        ]);
    }
}
