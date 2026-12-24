<?php

namespace App\Models\Help;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One placement of a guide (Docs/platform-services/help-guide/02-CONTRACT.md 2.1). The guide itself is a `document_library` row; this says where it shows and who may read it.
 *
 * Nothing in the application reads a placement through this model's relations: the read rules live in App\Services\Help\HelpGuideAccess, and they need the document in the same
 * query, so the readers use the query builder. The model is for writing a placement (casts, soft delete, timestamps) and for the tests.
 *
 * @property int $id
 * @property int $document_id
 * @property string $scope platform|tenant
 * @property int $sub_institute_id the organisation that owns the document
 */
class HelpGuideEntry extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const SCOPE_PLATFORM = 'platform';

    public const SCOPE_TENANT = 'tenant';

    protected $table = 'help_guide_entries';

    protected $guarded = [];

    protected $casts = [
        'document_id' => 'integer',
        'sub_institute_id' => 'integer',
        'sort_order' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
        'verified_at' => 'datetime',
    ];
}
