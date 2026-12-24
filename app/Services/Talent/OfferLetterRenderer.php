<?php

namespace App\Services\Talent;

use App\Models\talent\TalentOffer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Builds the offer letter's HTML (22 Dec 2026, Offer templates). TalentOfferController::sendOfferLetter() hands the result to dompdf; the Templates screen's live
 * preview calls preview(). Both go through the same view (`offer_letter2`), so what an author sees is the letter a candidate receives.
 *
 * Kept out of the controller so that it can be tested without dompdf, mail or storage: html() takes the offer and the same `$data` array the controller already builds.
 *
 * WHICH LETTER. An offer that carries a template_id gets the organisation's template: its stored text is sanitised, its {details} are merged in (escaped, one pass) and
 * the result fills the view's `$bodyHtml` slot, in place of the built-in greeting, details table and signature. An offer with no template_id gets the standard letter.
 * A template that cannot be used (gone, belonging to another organisation, or empty once sanitised) also gets the standard letter and a log warning: the offer must
 * still go out, and sending the wrong organisation's wording would be worse than sending the standard one. An ARCHIVED template is still used by the offers that already
 * chose it: archiving only hides a template from the picker.
 */
final class OfferLetterRenderer
{
    /** What a letter says for a detail the offer does not have, instead of a made-up one. */
    public const PENDING = 'To be confirmed';

    /**
     * The letter of one offer, as HTML.
     *
     * @param array<string, mixed> $data what TalentOfferController::sendOfferLetter() builds: candidate_name, position, start_date, salary, deadline, company_name,
     *                                   company_address, cin, signer_name, mobile_no, country_code, email, website
     */
    public static function html(TalentOffer $offer, array $data): string
    {
        $values = self::valuesFor($offer, $data);

        // The view reads these three without a guard.
        $vars = $data + ['mobile_no' => null, 'country_code' => '+91', 'email' => null, 'website' => null];

        // A letter must not print a date or a salary nobody set. Without this the view's own sample fallbacks ("March 01, 2026", "$85,000 USD") are shown.
        $vars['salary'] = $values['salary'];
        $vars['start_date'] = $values['start_date'];
        $vars['reference'] = $values['reference'];
        $vars['bodyHtml'] = self::bodyHtmlFor($offer, $values);

        return view('offer_letter2', $vars)->render();
    }

    /**
     * The letter an author's text would produce, with the sample values (POST .../preview). Never touches an offer or the database.
     *
     * @return array{html: string, unknown_placeholders: list<string>}
     */
    public static function preview(string $body): array
    {
        $samples = array_map(fn (array $p): string => $p['sample'], OfferLetterMarkup::PLACEHOLDERS);

        $bodyHtml = OfferLetterMarkup::sanitize(OfferLetterMarkup::merge(OfferLetterMarkup::sanitize(OfferLetterMarkup::toHtml($body)), $samples));

        $html = view('offer_letter2', [
            'candidate_name'  => $samples['candidate_name'],
            'position'        => $samples['position'],
            'salary'          => $samples['salary'],
            'start_date'      => $samples['start_date'],
            'deadline'        => $samples['deadline'],
            'company_name'    => $samples['company_name'],
            'company_address' => $samples['company_address'],
            'cin'             => $samples['company_cin'],
            'signer_name'     => $samples['signer_name'],
            'mobile_no'       => $samples['company_phone'],
            'country_code'    => '',
            'email'           => $samples['company_email'],
            'website'         => $samples['company_website'],
            'reference'       => $samples['reference'],
            'bodyHtml'        => $bodyHtml,
        ])->render();

        return ['html' => $html, 'unknown_placeholders' => OfferLetterMarkup::unknownPlaceholders($body)];
    }

    /**
     * The value of every detail a template can use, for this offer.
     *
     * @param  array<string, mixed> $data
     * @return array<string, string>
     */
    private static function valuesFor(TalentOffer $offer, array $data): array
    {
        $pending = fn ($value): string => filled($value) ? (string) $value : self::PENDING;
        $text = fn ($value): string => filled($value) ? (string) $value : '';

        $phone = filled($data['mobile_no'] ?? null) ? trim((string) ($data['country_code'] ?? '') . ' ' . $data['mobile_no']) : '';
        $deadline = $text($data['deadline'] ?? null);

        return [
            'candidate_name'  => $text($data['candidate_name'] ?? null),
            'position'        => $text($data['position'] ?? $offer->position),
            'salary'          => $pending($data['salary'] ?? $offer->salary),
            'start_date'      => $pending($data['start_date'] ?? null),
            'deadline'        => $deadline,
            // talent_offers.expires_at is not written by anything yet; until it is, the offer is open until the reply-by date.
            'offer_expires'   => filled($offer->expires_at) ? self::longDate($offer->expires_at) : $deadline,
            'manager_name'    => $pending(self::managerName($offer)),
            'company_name'    => $text($data['company_name'] ?? null),
            'company_address' => $text($data['company_address'] ?? null),
            'company_phone'   => $phone,
            'company_email'   => $text($data['email'] ?? null),
            'company_website' => $text($data['website'] ?? null),
            'company_cin'     => $text($data['cin'] ?? null),
            'signer_name'     => $text($data['signer_name'] ?? null),
            'today'           => now()->format('F j, Y'),
            'reference'       => self::reference($offer),
        ];
    }

    /** OFF-<year>-<offer id padded>: the year the offer was made, so the reference never changes when a letter is made again later. */
    private static function reference(TalentOffer $offer): string
    {
        $year = $offer->created_at ? $offer->created_at->format('Y') : now()->format('Y');

        return 'OFF-' . $year . '-' . str_pad((string) $offer->id, 5, '0', STR_PAD_LEFT);
    }

    private static function longDate($date): string
    {
        try {
            return \Carbon\Carbon::parse($date)->format('F j, Y');
        } catch (\Throwable $e) {
            return self::PENDING;
        }
    }

    /** The offer's reporting manager, looked up inside the offer's own organisation. */
    private static function managerName(TalentOffer $offer): ?string
    {
        if (!$offer->reportmanager || !$offer->sub_institute_id) {
            return null;
        }

        $person = DB::table('tbluser')
            ->where('id', $offer->reportmanager)
            ->where('sub_institute_id', $offer->sub_institute_id)
            ->first(['first_name', 'last_name']);

        $name = $person ? trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? '')) : '';

        return $name === '' ? null : $name;
    }

    /**
     * The merged, sanitised HTML of the offer's template; null when the standard letter applies.
     *
     * @param array<string, string> $values
     */
    private static function bodyHtmlFor(TalentOffer $offer, array $values): ?string
    {
        $templateId = trim((string) $offer->template_id);
        if ($templateId === '') {
            return null;
        }

        // `where('sub_institute_id', null)` would read "IS NULL" and match templates that belong to nobody.
        $row = ctype_digit($templateId) && $offer->sub_institute_id
            ? DB::table('talent_offer_templates')
                ->where('id', (int) $templateId)
                ->where('sub_institute_id', $offer->sub_institute_id)
                ->first(['id', 'html_content'])
            : null;

        if (!$row) {
            Log::warning('Offer letter: template ' . $templateId . ' of offer ' . $offer->id . ' was not found in organisation ' . $offer->sub_institute_id . '; the standard letter is used.');

            return null;
        }

        $html = OfferLetterMarkup::sanitize(OfferLetterMarkup::merge(OfferLetterMarkup::sanitize((string) $row->html_content), $values));

        if (trim(str_replace("\u{A0}", ' ', strip_tags($html))) === '') {
            Log::warning('Offer letter: template ' . $templateId . ' of offer ' . $offer->id . ' has no text; the standard letter is used.');

            return null;
        }

        return $html;
    }
}
