<?php

namespace App\Domain\Social\Agent;

use Illuminate\Database\Eloquent\Model;

/** A daily agent: it prepares one post for one of the organisation's products every day it is set to run (see AgentRunner::runDaily). */
class SocialAgent extends Model
{
    use \App\Models\Concerns\SkipsGuardableColumnCheck;

    protected $table = 'g2g_social_agents';

    protected $guarded = ['id'];

    protected $casts = ['video' => 'boolean'];

    /** @return list<string> */
    public function productKeys(): array
    {
        return self::csv((string) $this->product_ids);
    }

    /** @return list<int> */
    public function connectorIds(): array
    {
        return array_map('intval', self::csv((string) $this->connector_ids));
    }

    /** @return list<string> */
    public static function csv(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn (string $v) => $v !== '')));
    }
}
