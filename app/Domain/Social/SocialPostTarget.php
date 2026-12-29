<?php

namespace App\Domain\Social;

use Illuminate\Database\Eloquent\Model;

class SocialPostTarget extends Model
{
    use \App\Models\Concerns\SkipsGuardableColumnCheck;

    protected $table = 'g2g_social_post_targets';

    protected $guarded = ['id'];

    protected $hidden = ['claim_token', 'upload_url'];

    protected $casts = [
        'claimed_at' => 'datetime', 'publish_started_at' => 'datetime', 'next_attempt_at' => 'datetime', 'published_at' => 'datetime', 'attempts' => 'integer',
    ];
}
