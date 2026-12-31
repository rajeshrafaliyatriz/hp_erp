<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Templates\OrganisationBranding;
use App\Domain\Gtm\Outreach\EmailLayout;
use App\Domain\Gtm\Outreach\EmailLayoutSettings;
use Illuminate\Http\Request;
use Throwable;

/**
 * Email templates on Template Management (31 Dec 2026): the look of the organisation's outreach e-mail. The organisation picks one of the designs and an accent colour; the
 * mailer (OutreachMailer) dresses every outreach e-mail in it, with the organisation's own logo and name, and an Unsubscribe button.
 *
 * Nothing here names an organisation in the request: it comes from the AiContextHydrator scope, like every other route of this API. Reading and previewing need the
 * Template Management view right; saving needs an administrator as well, because it changes what every contact of the organisation receives.
 */
class AiEmailTemplateController extends AiController
{
    public function __construct(private readonly OrganisationBranding $branding)
    {
    }

    /** The designs on offer, what the organisation uses now, and the name and logo its mails will carry. */
    public function index(Request $request)
    {
        try {
            $tenant = $this->scope($request)->selectedInstituteId;
            $brand = $this->branding->for($tenant);

            return $this->success('Email templates resolved.', [
                'designs' => collect(EmailLayout::DESIGNS)->map(fn (array $d, string $key) => ['key' => $key] + $d)->values()->all(),
                'current' => EmailLayoutSettings::for($tenant),
                'branding' => ['name' => $brand['institute_name'], 'logo_url' => $brand['logo_url']],
                'default_accent' => EmailLayout::DEFAULT_ACCENT,
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** A design as the contacts of this organisation would see it: its real logo and name, an example message, an unsubscribe button that goes nowhere. Saves nothing. */
    public function preview(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $data = $request->validate(['design' => 'required|string|max:20', 'accent' => 'nullable|string|max:7']);
            $brand = $this->branding->for($scope->selectedInstituteId);

            return $this->success('Preview built.', ['html' => $this->sample($brand, $data['design'], (string) ($data['accent'] ?? ''))]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** Every design at once, in one accent colour: the small pictures on the design cards and the large preview come from the same answer. Saves nothing. */
    public function previews(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $data = $request->validate(['accent' => 'nullable|string|max:7']);
            $brand = $this->branding->for($scope->selectedInstituteId);
            $out = [];
            foreach (array_keys(EmailLayout::DESIGNS) as $key) {
                $out[$key] = $this->sample($brand, $key, (string) ($data['accent'] ?? ''));
            }

            return $this->success('Previews built.', ['designs' => $out]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** An example message that uses everything a message can use (a list, steps, a quote, bold, a highlight, a button), so each design shows what it does with it. */
    private function sample(array $brand, string $design, string $accent): string
    {
        $org = $brand['institute_name'] ?: 'our team';
        $body = "Hello Asha,\n\nI am writing from {$org}. We help teams like yours spend less time on **day-to-day paperwork**, and I thought a ==short conversation== might be useful.\n\n"
            ."- One place: every form and approval in a single dashboard\n- Fewer reminders: the right person is asked at the right time\n- A clear record: who approved what, and when\n- Works with your tools: no new login for your team\n\n"
            ."How a first conversation works:\n\n1. Pick a time: choose a 15-minute slot that suits you.\n2. Tell us what slows you down: we listen first, and only then show what might help.\n3. Decide: if it is not a fit, we say so.\n\n"
            ."> \"We went from chasing signatures to one dashboard in a week.\" \u{2014} Principal, a partner school\n\n"
            ."Book a 15-minute call | https://example.com/book\n\nWarm regards,\n{$org}";

        return EmailLayout::render($brand, $design, $accent, 'A quick idea for your team', $body, 'https://example.com/unsubscribe-preview');
    }

    /** Saves the design and the accent colour for this organisation. Administrators only. */
    public function update(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin && ! $scope->isPlatformOwner) {
                return $this->failure('Only an administrator can change the e-mail design.', 403);
            }
            $data = $request->validate(['design' => 'required|string|in:'.implode(',', array_keys(EmailLayout::DESIGNS)), 'accent' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/']]);
            EmailLayoutSettings::save($scope->selectedInstituteId, $data['design'], $data['accent']);

            return $this->success('The e-mail design was saved.', ['current' => EmailLayoutSettings::for($scope->selectedInstituteId)]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
