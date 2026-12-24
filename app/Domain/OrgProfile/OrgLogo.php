<?php

namespace App\Domain\OrgProfile;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Where an organisation's or a sister company's logo goes: the same disk and the same folder `OrganizationProfileController::storeLogo` has always used (`digitalocean`,
 * `public/hp_logo/`), under the same kind of name - the time, an underscore, the file's own name.
 *
 * One difference, on purpose: the file's own name is cleaned to letters, digits, dot, dash and underscore before it becomes part of a stored path (a name the client chose is not
 * trusted as a path), and capped in length. The stored value is the bare file name, as before, so `logoUrl()` reads it unchanged.
 *
 * A file that is replaced or removed stays on the disk: other rows may still point at the same name (three organisations once shared one file).
 */
final class OrgLogo
{
    public const DISK = 'digitalocean';

    public const FOLDER = 'public/hp_logo/';

    /** Put the file on the disk and return the name to store. */
    public static function store(UploadedFile $file): string
    {
        $original = (string) $file->getClientOriginalName();
        $extension = (string) preg_replace('/[^a-z0-9]+/', '', strtolower((string) pathinfo($original, PATHINFO_EXTENSION)));
        $base = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) pathinfo($original, PATHINFO_FILENAME));
        $base = trim(substr($base, 0, 80), '._-');

        $name = time().'_'.($base === '' ? 'logo' : $base).($extension === '' ? '' : '.'.$extension);

        Storage::disk(self::DISK)->putFileAs(self::FOLDER, $file, $name, 'public');

        return $name;
    }

    /**
     * A servable address for a stored logo name, or null: the table keeps only the bare file name, and a screen cannot draw a picture from that. A disk that cannot make an address
     * (misconfigured, or not there in a test) gives null, never an error: a logo is cosmetic, and the screen falls back to the company's initials.
     */
    public static function url(?string $filename): ?string
    {
        $filename = trim((string) $filename);

        if ($filename === '') {
            return null;
        }

        try {
            return Storage::disk(self::DISK)->url(self::FOLDER.$filename);
        } catch (\Throwable) {
            return null;
        }
    }
}
