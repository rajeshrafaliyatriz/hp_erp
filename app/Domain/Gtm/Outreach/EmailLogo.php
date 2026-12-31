<?php

namespace App\Domain\Gtm\Outreach;

use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The organisation's logo as a picture attached to the outreach e-mail itself (31 Dec 2026), not a web address the reader's mail program has to fetch.
 *
 * Why: a logo that is only an address can fail without anyone seeing why (the file is private, the address changed, the program holds back pictures from a sender it does not know yet,
 * a proxy cannot fetch a name with spaces), and the reader then sees a broken-picture icon and the organisation's name in plain letters. A picture attached to the mail and used by the
 * layout as `cid:org-logo` travels with it and is shown by Gmail, Outlook and Apple Mail without a "show images" click. It is read through the storage disk with the application's own
 * credentials, so it also works when the file is not public.
 *
 * Never throws: no file, an unreadable one, a picture that is too large or not a PNG, JPEG or GIF (an SVG or WebP is not drawn by every mail program) gives null, and the mail then uses the
 * web address as before.
 */
final class EmailLogo
{
    /** The Content-ID the layout points at: `<img src="cid:org-logo">`. */
    public const CID = 'org-logo';

    /** A logo is small; a large file would make every mail heavy, and would be drawn at 40 px high anyway. */
    private const MAX_BYTES = 262144;

    private const TYPES = ['image/png', 'image/jpeg', 'image/gif'];

    /**
     * @param  array{logo_path?: ?string}  $brand  what OrganisationBranding::for returns
     * @return array{bytes: string, mime: string}|null
     */
    public static function load(array $brand): ?array
    {
        $path = trim((string) ($brand['logo_path'] ?? ''));
        if ($path === '') {
            return null;
        }
        try {
            $bytes = Storage::disk('digitalocean')->get($path);
        } catch (Throwable) {
            return null;
        }
        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return in_array($mime, self::TYPES, true) ? ['bytes' => $bytes, 'mime' => $mime] : null;
    }

    /**
     * The logo as a `data:` picture for a web page (the public "Book a call" page): the page then shows the organisation's own logo even when the file is not public or its address is not one a
     * browser can fetch. Only for a small file (a page loads it on every visit); null otherwise, and the page uses the logo's web address.
     *
     * @param  array{logo_path?: ?string}  $brand  what OrganisationBranding::for returns
     */
    public static function dataUri(array $brand, int $maxBytes = 150000): ?string
    {
        $logo = self::load($brand);

        return $logo !== null && strlen($logo['bytes']) <= $maxBytes ? 'data:'.$logo['mime'].';base64,'.base64_encode($logo['bytes']) : null;
    }
}
