<?php

namespace App\Models\Help;

use Illuminate\Database\Eloquent\Model;

/**
 * What a reader did (Docs/platform-services/help-guide/02-CONTRACT.md 2.2): opened a guide, answered "Was this useful?", or searched and found nothing. Append-only, so no
 * `updated_at`; the search text is stored as typed, trimmed to 191 characters, and nothing else about the person is kept.
 */
class HelpGuideEvent extends Model
{
    public const OPEN = 'open';

    public const HELPFUL_YES = 'helpful_yes';

    public const HELPFUL_NO = 'helpful_no';

    public const SEARCH_ZERO = 'search_zero';

    public const KINDS = [self::OPEN, self::HELPFUL_YES, self::HELPFUL_NO, self::SEARCH_ZERO];

    public const UPDATED_AT = null;

    protected $table = 'help_guide_events';

    protected $guarded = [];

    protected $casts = [
        'entry_id' => 'integer',
        'sub_institute_id' => 'integer',
        'user_id' => 'integer',
    ];
}
