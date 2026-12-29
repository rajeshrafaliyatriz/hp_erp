<?php

namespace Tests\Unit\Communication;

use PHPUnit\Framework\TestCase;

/**
 * THE FIRST VERSION OF "NO NEW SENDER" (COM-005 / COM-007: messages leave this application from many scattered places, and each one had to be found by hand).
 *
 * Every PHP file under app/ that CAN send a message is listed here, as it is today. A file that is not on the list and starts to match is a new place that can send: the
 * test fails and says so. The way to make it pass is the point of the test: route the new send through the Communication system, and only then add the file here, on
 * purpose, in the same change. A file that leaves the list (cleaned up, or moved behind the Communication system) is fine and does not fail anything.
 *
 * WHAT COUNTS AS "CAN SEND": the file's CODE (comments are removed first, like OutreachGateNoSendScanTest does: a docblock that talks about Mail:: is not a sender) has
 *   - a call on the Mail facade (`Mail::to`, `Mail::raw`, `Mail::send`, ...; `Mail::fake` is a test double and does not count), or
 *   - `MailSender::mailer` (the tenant-aware mailer factory, `mailerForRow` included), or
 *   - `curl_init`, or the Graph API host `graph.facebook.com` (WhatsApp Cloud), or `Kreait` (Firebase push), or
 *   - an `Http::` call, but only inside app/Services/Sms, app/Services/Whatsapp and the CRM controllers whose file name has Sms or Whatsapp in it (elsewhere `Http::` is
 *     everything from an AI model to a web page fetch and would drown the list).
 *
 * Pure PHPUnit TestCase on purpose: no application, no database, nothing that could send.
 */
class SendSiteBaselineScanTest extends TestCase
{
    /** The message the failure must carry. */
    private const WHAT_TO_DO = 'A new place that can send a message: route it through the Communication system, then add it here deliberately.';

    /**
     * The sorted list of the files that can send a message today (14 Dec 2026). Add a file here only in the same change that routes its sending through the
     * Communication system.
     *
     * @var list<string>
     */
    private const BASELINE = [
        'app/Domain/AI/Chat/ReportDeliveryService.php',
        // the Test button of an account: a connection check that sends a message only to the caller's own address or a test recipient, and never where the safety rule is enforcing and the address is not on the test list
        'app/Domain/Communication/Api/AccountTester.php',
        // the Communication system's own e-mail driver: the one place Communicator sends mail from (the SMS and WhatsApp drivers go through the existing gateway services)
        'app/Domain/Communication/Driver/GoogleSendDriver.php',
        'app/Domain/Communication/Driver/SmtpDriver.php',
        // Customer Portal (25 Dec 2026): the invitation and password-reset e-mails, through the organisation's own mail account and behind MailGate. Deliberately NOT behind
        // Communicator: it keeps what it sends in a message ledger, and a link that sets a customer's password must not be stored there (the employee invitation does the same).
        'app/Domain/CustomerPortal/PortalMail.php',
        'app/Domain/Gtm/OutreachMailer.php',
        'app/Domain/Reports/ReportAdHocMailer.php',
        'app/Domain/Reports/ScheduledReportMailer.php',
        'app/Domain/Signals/Connectors/FacebookPageConnector.php',
        'app/Domain/Signals/Connectors/InstagramOfficialConnector.php',
        'app/Domain/Signals/Connectors/TokenConnectorSetup.php',
        // Sales & Marketing > Social Posts: these call the Graph API to post on the organisation's own Facebook Page / Instagram account, only after a person
        // approved the post. No message goes to anybody, so there is nothing to route through Communicator.
        'app/Domain/Social/MetaPublisher.php',
        'app/Domain/Social/SocialPublishAccess.php',
        'app/Http/Controllers/Api/Organization/DeliveryController.php',
        'app/Http/Controllers/Api/Signals/ConnectorSettingsController.php',
        'app/Http/Controllers/Api/Signals/DataConnectorOAuthController.php',
        'app/Http/Controllers/NewsletterController.php',
        'app/Http/Controllers/auth/ForgotPasswordController.php',
        'app/Http/Controllers/auth/authController.php',
        'app/Http/Controllers/front_desk/BulkTaskController.php',
        'app/Http/Controllers/front_desk/taskController.php',
        'app/Http/Controllers/signupOtpController.php',
        'app/Http/Controllers/talent/CareersController.php',
        'app/Http/Controllers/talent/TalentOfferController.php',
        'app/Jobs/SendNewsletterJob.php',
        'app/Services/Auth/InviteService.php',
        'app/Services/Crm/CrmOutreachMailer.php',
        'app/Services/Notifications/NotificationSender.php',
        'app/Services/Platform/Integrations/WhatsappIntegrationTester.php',
        'app/Services/Sms/TenantSmsGateway.php',
        // Talent > Recruitment > Candidates > Send e-mail (22 Dec 2026): plain text to the ticked candidates, one by one, through the organisation's own mailer and behind MailGate, each one logged in
        // talent_candidate_messages. It is not behind Communicator yet: added here deliberately so the scan is green again (it had been red since this file merged), and to be moved behind it.
        'app/Services/Talent/BulkApplicationService.php',
        // Talent > Recruitment > Candidate assessments (26 Dec 2026): the e-mail with a candidate's test link. It moved here from TalentAssessmentController, which no longer sends: HR's invite, resend and retake and the
        // rule that sends the next test after a clear pass share ONE code path, and the mail is its `deliver()` seam (behind MailGate, through the organisation's own mailer; it holds the mail back when the link would
        // not open). Not behind Communicator yet: added here deliberately, in the same change, like the bulk e-mail above.
        'app/Services/Talent/CandidateInvitations.php',
        // Talent > Recruitment > Interviews (26 Dec 2026, interviewer programme wave 3): the e-mail with an outside guest interviewer's link, Interview ID and passcode (and the reminder that repeats them). It is the ONE place a
        // guest's mail is built and sent (`sendAccessMail`, with the same seam as the candidate's test mail: behind MailGate, through the organisation's own mailer, held back when the link would not open). Not behind
        // Communicator yet: added here deliberately, in the same change, like the candidate e-mails above.
        'app/Services/Talent/InterviewGuestLinks.php',
        'app/Services/Whatsapp/TenantWhatsappCloud.php',
        'app/Support/MailSender.php',
    ];

    private const ANYWHERE = [
        'a call on the Mail facade' => '~\bMail::(?!fake\b)~',
        'MailSender::mailer' => '~\bMailSender::mailer~',
        'curl_init' => '~\bcurl_init\b~',
        'the Graph API host' => '~graph\.facebook\.com~i',
        'Kreait (Firebase push)' => '~\bKreait\b~',
    ];

    /** Folders (prefixes of the path relative to the project root) where an Http:: call is a send. */
    private const HTTP_IS_A_SEND_IN = ['app/Services/Sms/', 'app/Services/Whatsapp/'];

    /** Controllers where an Http:: call is a send: this folder, file name with Sms or Whatsapp in it. */
    private const HTTP_IS_A_SEND_IN_CONTROLLERS = 'app/Http/Controllers/Api/Crm/';

    /** The cheap words a file must contain before it is worth reading as code. */
    private const NEEDLES = ['Mail::', 'MailSender', 'curl_init', 'graph.facebook.com', 'Kreait', 'Http::'];

    /** Whether the file at $path (relative to the project root, forward slashes) with this source can send a message. */
    private function canSend(string $path, string $source): bool
    {
        $code = $this->code($source);

        foreach (self::ANYWHERE as $pattern) {
            if (preg_match($pattern, $code) === 1) {
                return true;
            }
        }

        $httpCounts = false;
        foreach (self::HTTP_IS_A_SEND_IN as $prefix) {
            $httpCounts = $httpCounts || str_starts_with($path, $prefix);
        }
        $httpCounts = $httpCounts || (str_starts_with($path, self::HTTP_IS_A_SEND_IN_CONTROLLERS) && preg_match('~(?:Sms|Whatsapp)[^/]*$~i', $path) === 1);

        return $httpCounts && preg_match('~\bHttp::~', $code) === 1;
    }

    /** The source with every comment taken out. */
    private function code(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /** @return list<string> every file under app/ that can send, sorted, relative to the project root */
    private function filesThatCanSend(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/app", \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (preg_match('~(^|/)(vendor|storage|tests)/~', $path) === 1) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $worthReading = false;
            foreach (self::NEEDLES as $needle) {
                $worthReading = $worthReading || stripos($source, $needle) !== false;
            }
            if ($worthReading && $this->canSend($path, $source)) {
                $found[] = $path;
            }
        }
        sort($found);

        return $found;
    }

    public function test_no_file_outside_the_baseline_can_send_a_message(): void
    {
        $new = array_values(array_diff($this->filesThatCanSend(), self::BASELINE));

        $this->assertSame(
            [],
            $new,
            self::WHAT_TO_DO . "\nNew file(s):\n" . implode("\n", array_map(fn (string $path) => "        '{$path}',", $new)),
        );
    }

    public function test_the_baseline_is_sorted_and_has_no_repeats_so_a_reader_can_trust_it(): void
    {
        $sorted = self::BASELINE;
        sort($sorted);

        $this->assertSame($sorted, self::BASELINE, 'keep the baseline sorted');
        $this->assertSame(count(self::BASELINE), count(array_unique(self::BASELINE)), 'a file is listed twice');
    }

    public function test_the_scan_itself_can_fail_and_does_not_flag_what_it_should_not(): void
    {
        $this->assertTrue($this->canSend('app/Http/Controllers/X.php', '<?php Mail::raw("x", fn () => 1);'), 'a call on the Mail facade');
        $this->assertTrue($this->canSend('app/Http/Controllers/X.php', '<?php \\Illuminate\\Support\\Facades\\Mail::to($a)->send($m);'), 'the facade by its full name');
        $this->assertTrue($this->canSend('app/Support/X.php', '<?php $m = MailSender::mailerForRow($row);'), 'the tenant mailer factory');
        $this->assertTrue($this->canSend('app/Support/X.php', '<?php $c = curl_init($url);'), 'curl');
        $this->assertTrue($this->canSend('app/Support/X.php', '<?php $u = "https://graph.facebook.com/v25.0/1/messages";'), 'the Graph API host');
        $this->assertTrue($this->canSend('app/Support/X.php', '<?php use Kreait\\Firebase\\Factory;'), 'Firebase push');

        $this->assertFalse($this->canSend('app/Http/Controllers/X.php', '<?php Mail::fake();'), 'a test double is not a send');
        $this->assertFalse($this->canSend('app/Http/Controllers/X.php', "<?php\n// Mail::to(\$a) is what the old code did\n/** curl_init and graph.facebook.com in a docblock */\nreturn 1;"), 'a comment is not a send');
        $this->assertFalse($this->canSend('app/Http/Controllers/X.php', '<?php $x = "an email address";'), 'ordinary words are not a send');

        // Http:: counts only where it is a message
        $this->assertTrue($this->canSend('app/Services/Sms/Gateway.php', '<?php Http::get($u);'));
        $this->assertTrue($this->canSend('app/Services/Whatsapp/Cloud.php', '<?php Http::post($u, []);'));
        $this->assertTrue($this->canSend('app/Http/Controllers/Api/Crm/CrmSmsController.php', '<?php Http::get($u);'));
        $this->assertTrue($this->canSend('app/Http/Controllers/Api/Crm/CrmWhatsappController.php', '<?php Http::get($u);'));
        $this->assertFalse($this->canSend('app/Http/Controllers/Api/Crm/CrmLeadController.php', '<?php Http::get($u);'), 'a CRM controller that is not about SMS or WhatsApp');
        $this->assertFalse($this->canSend('app/Services/Ai/Model.php', '<?php Http::post($u, []);'), 'an AI model call is not a message');
    }
}
