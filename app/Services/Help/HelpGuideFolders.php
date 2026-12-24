<?php

namespace App\Services\Help;

use Illuminate\Support\Facades\DB;

/**
 * Where a guide sits in the Document Library tree, per organisation (contract 5.1 and 6), modelled on App\Domain\ProductMaster\Kit\KitFolders:
 *
 *   Help Guides            the root folder (no parent)
 *     <module name>        one folder per module, made by the seed command
 *
 * The folders are organisation-wide: `owner_id` is NULL (a folder of the whole organisation belongs to nobody), `visibility` is `organization`, so every person of the organisation sees
 * them in the library tree. A guide uploaded with a placement and no folder of its own goes into the root; the seed command files each platform guide under its module's folder.
 *
 * Found before it is made, so a second upload and a second run never make a duplicate: the root is (organisation, no parent, the name, not deleted); a module folder is (organisation,
 * the root as parent, the module name). A folder of the same name anywhere else in the tree is never reused, and another organisation's folder is never seen.
 */
final class HelpGuideFolders
{
    /** The id of the organisation's "Help Guides" folder, made when it does not exist yet. */
    public static function root(int $tenant, ?int $userId): int
    {
        $name = HelpGuides::folderName();
        $found = DB::table('document_folders')->where('sub_institute_id', $tenant)->whereNull('parent_id')->where('name', $name)->whereNull('deleted_at')->orderBy('id')->value('id');

        return $found !== null ? (int) $found : self::create($tenant, $userId, null, $name);
    }

    /** The id of the folder of one module under the root, made when it does not exist yet. */
    public static function forModule(int $tenant, ?int $userId, string $moduleName): int
    {
        $root = self::root($tenant, $userId);
        $name = trim(mb_substr(trim($moduleName), 0, 191));
        $name = $name !== '' ? $name : 'Module';

        $found = DB::table('document_folders')->where('sub_institute_id', $tenant)->where('parent_id', $root)->where('name', $name)->whereNull('deleted_at')->orderBy('id')->value('id');

        return $found !== null ? (int) $found : self::create($tenant, $userId, $root, $name);
    }

    private static function create(int $tenant, ?int $userId, ?int $parentId, string $name): int
    {
        return (int) DB::table('document_folders')->insertGetId([
            'sub_institute_id' => $tenant,
            'owner_id' => null,
            'parent_id' => $parentId,
            'name' => $name,
            'visibility' => 'organization',
            'sort_order' => 0,
            'created_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
