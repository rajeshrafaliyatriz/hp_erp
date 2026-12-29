<?php

namespace App\Services\Talent;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * THE ONE PLACE A CANDIDATE'S RESUME FILE IS NAMED, STORED, FOUND AGAIN AND SIGNED (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026).
 *
 * WHY. Three places stored a resume, each with its own idea of the name, all public-read: the careers page (`resume_<organisation>_<posting>_<time>`), HR's "add application" form
 * (`resume_<organisation>_<first>_<middle>_<last>`) and HR's "edit application" form (`resume_<first>_<middle>_<last>`, with no organisation, and `resume___` when the names were not sent).
 * A name made only of the candidate's name means two candidates with the same name OVERWRITE each other's file, and a name that anybody can guess means anybody can open the file. Two places
 * read the address back (the interviewer's signed link, and the copy made when a candidate is hired). They all come here now.
 *
 *   put()         stores an upload under a name that cannot collide, with the visibility the setting says (`config('talent_retention.resumes_private')`, FALSE until the owner decides), and
 *                 returns the SAME full address the three places stored before (`Storage::disk('digitalocean')->url(...)`), so nothing that reads `resume_path` changes;
 *   fileNameFor() `resume_<organisation>_<part>_<part>..._<8 random letters and digits>.<pdf|doc|docx>`. The readable parts are cleaned (letters, digits and one dash: no space, slash,
 *                 `?`, `#` or `%` that would break the address) and the suffix comes from `random_bytes`, never from the clock;
 *   keyOf()       the storage key of a stored address, or null when it is not a file this server wrote. Only `public/hp_resume/<one file name>` is ever a key. THE rule: the interviewer's brief
 *                 and HR's link both ask here;
 *   signedUrl()   a short-lived signed address (5 minutes) for a stored address, or null when none can be handed out.
 *
 * A PRIVATE OBJECT STILL WORKS FOR THE SERVER. `ResumeFiler` (the copy made when a candidate is hired) reads the object through the disk with the server's own credentials, which a private
 * object allows; only an anonymous visitor following the stored address is refused. That is the whole point of making the files private.
 */
final class ResumeStore
{
    /** The disk resumes are uploaded to (an S3-compatible space; a local folder in a test run) and the folder every writer of a resume uses. */
    public const DISK = 'digitalocean';

    public const FOLDER = 'public/hp_resume/';

    /** How long a signed address works, in minutes. */
    public const LINK_MINUTES = 5;

    /** The file types the upload forms accept (`mimes:pdf,doc,docx`). A stored name never ends in anything else. */
    public const EXTENSIONS = ['pdf', 'doc', 'docx'];

    /** The random end of a name: 8 characters of 36 (about 41 bits), so two files can never share a name. */
    public const SUFFIX_LENGTH = 8;

    /** The longest cleaned readable part of a name. */
    private const PART_LIMIT = 40;

    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /** How many times a name is drawn again when the store already holds one of that name (it is about 1 in 2.8 million million). */
    private const NAME_TRIES = 5;

    // ---- the setting ------------------------------------------------------------------------------------------------------------------------------------------------

    /** Are resumes uploaded from now on stored private? FALSE unless the owner switched it on. */
    public static function privateByDefault(): bool
    {
        return config('talent_retention.resumes_private', false) === true;
    }

    // ---- naming -----------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * A file name that has never been used: the readable prefix, a random suffix, a safe extension.
     *
     * @param  int|string  $tenantId  the organisation
     * @param  list<mixed>  $parts  what makes the name readable (the candidate's names, or the posting and the day), each cleaned; an empty part stays empty, as it always did
     */
    public function fileNameFor(int|string $tenantId, array $parts, ?string $extension): string
    {
        $name = 'resume_' . self::clean($tenantId);

        foreach ($parts as $part) {
            $name .= '_' . self::clean($part);
        }

        return $name . '_' . self::suffix() . '.' . self::safeExtension($extension);
    }

    /** One readable part: ASCII letters and digits, anything else a single dash, at most 40 characters. */
    private static function clean(mixed $part): string
    {
        $text = is_scalar($part) ? (string) $part : '';
        $text = (string) preg_replace('/[^A-Za-z0-9]+/', '-', Str::ascii($text));

        return mb_substr(trim($text, '-'), 0, self::PART_LIMIT);
    }

    /** 8 lower-case letters and digits from `random_bytes`; a byte that would make some characters likelier than others is thrown away. */
    private static function suffix(): string
    {
        $out = '';
        $length = strlen(self::ALPHABET);
        $fair = intdiv(256, $length) * $length;

        while (strlen($out) < self::SUFFIX_LENGTH) {
            foreach (str_split(random_bytes(16)) as $byte) {
                $n = ord($byte);

                if ($n < $fair) {
                    $out .= self::ALPHABET[$n % $length];

                    if (strlen($out) === self::SUFFIX_LENGTH) {
                        break;
                    }
                }
            }
        }

        return $out;
    }

    /** `pdf`, `doc` or `docx`: what the client called the file if that is one of them, else what the bytes are, else `pdf`. Never a name a browser would run (`.html`, `.svg`). */
    private static function safeExtension(?string $extension): string
    {
        $extension = strtolower(trim((string) $extension));

        return in_array($extension, self::EXTENSIONS, true) ? $extension : 'pdf';
    }

    private static function extensionOf(UploadedFile $file): string
    {
        foreach ([$file->getClientOriginalExtension(), $file->guessExtension()] as $candidate) {
            $candidate = strtolower(trim((string) $candidate));

            if (in_array($candidate, self::EXTENSIONS, true)) {
                return $candidate;
            }
        }

        return 'pdf';
    }

    // ---- storing ----------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Store an upload and answer the address to keep in `resume_path`.
     *
     * Throws when the file could not be stored: the careers page needs a resume to save an application and says so (503), and HR's forms answer their own error. A write never replaces
     * an object that is already there: the name is drawn again if the store holds one of that name.
     *
     * @param  list<mixed>  $parts  see fileNameFor()
     */
    public function put(UploadedFile $file, int|string $tenantId, array $parts = []): string
    {
        $disk = Storage::disk(self::DISK);
        $extension = self::extensionOf($file);
        $name = $this->fileNameFor($tenantId, $parts, $extension);

        for ($try = 1; $try < self::NAME_TRIES; $try++) {
            try {
                if (! $disk->exists(self::FOLDER . $name)) {
                    break;
                }
            } catch (\Throwable) {
                break;   // the store could not be asked: the random suffix is the guard
            }

            $name = $this->fileNameFor($tenantId, $parts, $extension);
        }

        $stored = $disk->putFileAs(rtrim(self::FOLDER, '/'), $file, $name, self::privateByDefault() ? 'private' : 'public');

        if ($stored === false) {
            throw new \RuntimeException('The resume could not be stored.');
        }

        return $disk->url(self::FOLDER . $name);
    }

    // ---- reading it back --------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The storage key of a resume, from the address an application row holds (a full public address: CareersController and HR's form store `Storage::url()`), or null when it is not one
     * this server wrote: only `public/hp_resume/<one file name>` is ever a key. The host and anything before the folder are ignored, so a stored address cannot point the signer anywhere else.
     */
    public static function keyOf(mixed $stored): ?string
    {
        $stored = trim((string) $stored);

        if ($stored === '') {
            return null;
        }

        $path = parse_url($stored, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return null;
        }

        if (preg_match('#(?:^|/)public/hp_resume/([^/\\\\]+)$#', rawurldecode($path), $match) !== 1) {
            return null;
        }

        $name = $match[1];

        if ($name === '.' || $name === '..' || preg_match('/[\x00-\x1F]/', $name) === 1) {
            return null;
        }

        return self::FOLDER . $name;
    }

    /**
     * A short-lived signed address of a stored resume, or null when none can be handed out: nothing on file, not a file this server wrote, not on the store, or a store that cannot sign.
     *
     * @return array{url: string, expires_at: string}|null
     */
    public function signedUrl(?string $stored): ?array
    {
        $key = self::keyOf($stored);

        if ($key === null) {
            return null;
        }

        try {
            $disk = Storage::disk(self::DISK);

            try {
                if (! $disk->exists($key)) {
                    return null;
                }
            } catch (\Throwable) {
                // the store could not be asked: signing is arithmetic on the key and needs no answer from it, so the link is still made
            }

            $expires = now()->addMinutes(self::LINK_MINUTES);

            return ['url' => $disk->temporaryUrl($key, $expires), 'expires_at' => $expires->toIso8601String()];
        } catch (\Throwable $e) {
            // a store that cannot sign (a local test disk) or is not configured: the person is told the resume cannot be opened, not shown an error page
            report($e);

            return null;
        }
    }

    // ---- what the hand-run commands do to an object ------------------------------------------------------------------------------------------------------------------

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    public function exists(string $key): bool
    {
        return $this->disk()->exists($key);
    }

    /** `public`, `private`, or null when the store cannot say. */
    public function visibility(string $key): ?string
    {
        try {
            $visibility = $this->disk()->getVisibility($key);
        } catch (\Throwable) {
            return null;
        }

        return in_array($visibility, ['public', 'private'], true) ? $visibility : null;
    }

    public function makePrivate(string $key): void
    {
        if ($this->disk()->setVisibility($key, 'private') === false) {
            throw new \RuntimeException('The store did not make the file private.');
        }
    }

    /** Remove an object. Not an error when it is already gone. Throws when the store refuses. */
    public function delete(string $key): void
    {
        if ($this->disk()->delete($key) === false && $this->disk()->exists($key)) {
            throw new \RuntimeException('The store did not delete the file.');
        }
    }
}
