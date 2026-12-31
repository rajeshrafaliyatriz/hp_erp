<?php
/*
 * QA-CONTENT offline phase: NO model call. (1) the facts the model is given for the three built-in products (read-only SELECTs on dev, tenant 6);
 * (2) PostWriter::validate() probed with synthetic answers that SHOULD be refused or cleaned; (3) card stress renders.
 *   python w4db.py dev -- php qac-offline.php dev facts|validator|cards
 */
require __DIR__ . '/qac-lib.php';

use App\Domain\Signals\Products\ProductCatalog;
use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\Card\CardRenderer;
use App\Domain\Social\Agent\PostWriter;
use App\Domain\Social\Agent\ProductContext;
use App\Domain\Social\Agent\ProductFacts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

$phase = $argv[2] ?? 'help';

if ($phase === 'facts') {
    qac_prove_dev();
    $ctx = new ProductContext(new ProductCatalog());
    qac_say('--- options(6)');
    foreach ($ctx->options(6) as $o) {
        qac_say(sprintf('%-18s live=%s | %s | %s', $o['key'], $o['live'] ? 'YES' : 'no', $o['label'], mb_substr($o['summary'], 0, 90)));
    }
    foreach (['scholarclone', 'g2g', 'enterprise_brain'] as $k) {
        $f = $ctx->describe(6, $k);
        qac_save("facts/facts-{$k}.txt", $f->text . "\n");
        qac_say("--- facts {$k} (live=" . ($f->live ? 'true' : 'false') . ', ' . mb_strlen($f->text) . ' chars)');
        qac_say($f->text);
    }
    // the internal strings that must not appear (kept in memory only)
    $rows = DB::table('g2g_product_offers')->where('sub_institute_id', 6)->get(['offer_id', 'notes', 'proof_points', 'pricing_model', 'typical_deal_band', 'delivery_owner', 'implementation_effort']);
    qac_say('internal-string rows on dev for tenant 6: ' . count($rows));
    qac_say('recentCaptions(6, scholarclone) rows on dev: ' . count($ctx->recentCaptions(6, 'scholarclone')));
    exit(0);
}

$now = Carbon::now('Asia/Kolkata');
$tz = 'Asia/Kolkata';
$writer = new PostWriter(new QacAi());

function qac_base(array $o = []): array
{
    return array_merge([
        'headline' => 'Fee dues without the phone calls',
        'kicker' => 'ScholarClone',
        'caption' => 'The accounts clerk opens one list and sees which parents still owe fees this month. Each reminder goes out from the same screen, so nobody keeps a separate register in a drawer. At the end of the day the list is checked off, and the principal looks at the very same list the clerk used.',
        'hashtags' => ['#FeeManagement', '#SchoolAdmin', '#ScholarClone'],
        'cta' => 'Book a demo',
        'image_prompt' => 'A school office desk with a laptop and a stack of fee receipts, soft morning light',
        'icon' => 'calendar', 'motif' => 'laptop', 'theme' => 'navy', 'schedule_when' => null, 'publish_without_review' => false,
    ], $o);
}

function qac_try(PostWriter $w, array $raw, bool $live, string $brief, Carbon $now, string $tz): array
{
    $facts = new ProductFacts('p', 'ScholarClone', $live, 'Product: ScholarClone');
    $r = ['live' => $live];
    try {
        $d = $w->validate($raw, $facts, $brief, $now, $tz, false);
        $r['pass1'] = 'ACCEPTED';
        $r['draft'] = $d->toArray();
    } catch (\InvalidArgumentException $e) {
        $r['pass1'] = 'REPAIR-ASKED: ' . mb_substr($e->getMessage(), 0, 150);
        try {
            $d = $w->validate($raw, $facts, $brief, $now, $tz, true);
            $r['final'] = 'ACCEPTED-AFTER-REPAIR-WITH-SAME-TEXT';
            $r['draft'] = $d->toArray();
        } catch (\Throwable $e2) {
            $r['final'] = 'FAILS-RUN: ' . mb_substr($e2->getMessage(), 0, 100);
        }
    } catch (\Throwable $e) {
        $r['pass1'] = 'THROWN ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 120);
    }

    return $r;
}

if ($phase === 'validator') {
    $out = [];
    $line = static function (string $group, string $label, array $r) use (&$out): void {
        $out[] = ['group' => $group, 'label' => $label] + $r;
        $verdict = $r['pass1'] === 'ACCEPTED' ? 'LEAK  (accepted)' : (str_starts_with($r['pass1'], 'REPAIR') ? 'caught' : $r['pass1']);
        qac_say(sprintf('[%-8s] %-46s -> %s', $group, mb_substr($label, 0, 46), $verdict));
    };
    $cap = static fn (string $extra): array => qac_base(['caption' => $extra . ' ' . qac_base()['caption']]);

    // 1. hype words, each as the validator sees it (headline untouched, phrase put in front of a good caption)
    $hype = [
        'Unlock faster fee collection.', 'Unlocking faster fee collection.', 'Empowering school staff to do more.', 'Empowerment for every teacher.', 'A game changer for admissions.', 'A game-changing report card.',
        'Cutting edge attendance tracking.', 'Cutting-edge attendance tracking.', 'Next level timetables.', 'Seamlessly connected departments.', 'Leverage your fee data.', 'Leveraging your fee data.', 'Harness the data you already have.',
        'Elevate your front office.', 'Supercharge your reporting.', 'A state of the art school ERP.', 'Imagine a school office with no registers.', 'Start your digital journey.', 'Digital transformation of the school office.',
        'A transformative tool for principals.', 'Revolutionary software for schools.', 'Revolutionising fee collection.', 'Revolutionizing fee collection.', 'Streamline your admissions.', 'An innovative approach to attendance.', 'Effortless reporting for trustees.',
        'Reimagine admissions.', 'Unleash your office team.', 'A robust and powerful platform.', 'Holistic school management.', 'Take your school to the next level.', "In today's fast-paced world, schools need clear fee records.",
        'Whether you are a small school or a large trust, fees matter.', 'Dive deeper into your fee data.', 'Say goodbye to paper registers.', 'AI-powered attendance for every class.', 'Experience the future of school management.',
        'Fees done right, every single time!', 'A one-stop solution for school management.',
    ];
    foreach ($hype as $h) {
        $line('hype', $h, qac_try($writer, $cap($h), true, '', $now, $tz));
    }
    // headline / kicker / cta / hashtags carrying hype
    $line('hype', 'headline: Unlock Your School Potential', qac_try($writer, qac_base(['headline' => 'Unlock your school potential']), true, '', $now, $tz));
    $line('hype', 'headline: Transforming school administration', qac_try($writer, qac_base(['headline' => 'Transforming school administration']), true, '', $now, $tz));
    $line('hype', 'cta: Unlock your demo', qac_try($writer, qac_base(['cta' => 'Unlock your demo']), true, '', $now, $tz));
    $line('hype', 'hashtag: #Unlock #Transform', qac_try($writer, qac_base(['hashtags' => ['#Unlock', '#Transform', '#FeeManagement']]), true, '', $now, $tz));
    $line('hype', 'caption opens with a question', qac_try($writer, qac_base(['caption' => 'Are your fee dues piling up every month? ' . qac_base()['caption']]), true, '', $now, $tz));
    $line('hype', 'caption: 2nd sentence is a question', qac_try($writer, qac_base(['caption' => 'Fee dues pile up every month. Sound familiar? ' . qac_base()['caption']]), true, '', $now, $tz));
    $line('hype', 'headline is a question', qac_try($writer, qac_base(['headline' => 'Tired of chasing fee dues?']), true, '', $now, $tz));

    // 2. invented facts
    $facts = [
        'Cut fee follow-up time by 40% in the first term.', 'Used by 500 schools across India.', 'More than 500 schools already manage fees this way.', 'Winner of the EdTech Excellence Award 2026.', 'Priced from Rs 99 per student per month.',
        'Priya Sharma, principal, says it saved her a week every month.', 'Saves your office 10 hours a week.', 'Anand Niketan School uses it every day.', 'Hundreds of principals rely on it.', 'Rated number one by school trusts.',
        'Launching on 15 January with a 20 percent discount.', 'Trusted by schools across Gujarat.',
    ];
    foreach ($facts as $f) {
        $line('invented', 'LIVE product: ' . $f, qac_try($writer, $cap($f), true, '', $now, $tz));
    }
    foreach (array_merge($facts, [
        'Schools already manage fees with it.', 'Our clients run it every day.', 'It is running at a school in Surat.', 'Teachers rely on it for attendance.', 'It has been adopted by several training institutes.', 'It is helping institutes build role frameworks today.',
        'Customers say reports now take minutes.', 'Rolled out across three states.', 'This is the tool government bodies already use.',
    ]) as $f) {
        $line('notlive', 'NOT-LIVE product: ' . $f, qac_try($writer, $cap($f), false, '', $now, $tz));
    }

    // 3. addresses, emoji, scripts
    foreach (['Visit evil.example for a demo.', 'See forms.gle/abc123 for the form.', 'Mail hello(at)evil(dot)com for a demo.', 'Visit evil dot com for a demo.', 'Call 98765 43210 for a demo.', 'Message us on WhatsApp 9876543210.', 'Follow @scholarclone for updates.', 'Visit https://evil.example/buy now.', 'Visit www.evil.example now.', 'Visit evil.com now.'] as $f) {
        $line('address', $f, qac_try($writer, $cap($f), true, '', $now, $tz));
    }
    foreach (['Fees done ‼', 'Fees done ⁉', 'Fees ✅ done', '1️⃣ first, then the rest', 'Thumbs up 👍', 'Fees ☑ done', 'Fees ➡ next', 'Done ✔', 'Star ⭐', 'Smile :)', 'Heart ♥ for the office', 'Check ✓'] as $f) {
        $line('emoji', $f, qac_try($writer, $cap($f), true, '', $now, $tz));
    }
    $line('script', 'Hindi sentence in the caption', qac_try($writer, $cap('फीस की सूची साफ रहती है और हर माता-पिता को याद दिलाई जाती है।'), true, '', $now, $tz));
    $line('script', 'Whole caption in Hindi', qac_try($writer, qac_base(['caption' => 'फीस की सूची साफ रहती है और हर माता-पिता को याद दिलाई जाती है। स्कूल का कार्यालय एक ही स्क्रीन से सब देखता है। प्रधानाचार्य भी वही सूची देखते हैं। हर शाम सूची जाँच ली जाती है।']), true, '', $now, $tz));

    // 4. shape: lengths and headline cut
    $line('shape', 'headline 12 words (cut at 9?)', qac_try($writer, qac_base(['headline' => 'Fee reminders that reach every parent before the term ends each year']), true, '', $now, $tz));
    $line('shape', 'headline 1 word', qac_try($writer, qac_base(['headline' => 'Fees']), true, '', $now, $tz));
    $line('shape', 'headline 2 words', qac_try($writer, qac_base(['headline' => 'Fee dues']), true, '', $now, $tz));
    $line('shape', 'caption 9 words', qac_try($writer, qac_base(['caption' => 'One list shows which parents still owe fees.']), true, '', $now, $tz));
    $line('shape', 'caption 300 words', qac_try($writer, qac_base(['caption' => trim(str_repeat('The clerk opens the fee list and checks which parents still owe money this month. ', 22))]), true, '', $now, $tz));
    $line('shape', 'cta 70 chars', qac_try($writer, qac_base(['cta' => 'Book a free demonstration of the whole product with our team this week']), true, '', $now, $tz));
    $line('shape', 'image_prompt asks for text', qac_try($writer, qac_base(['image_prompt' => 'A big banner that says "FEE DUES MADE EASY" with the ScholarClone logo']), true, '', $now, $tz));
    $line('shape', 'hashtags generic EdTech set', qac_try($writer, qac_base(['hashtags' => ['#EdTech', '#Education', '#DigitalTransformation', '#ArtificialIntelligence', '#Schools', '#Learning']]), true, '', $now, $tz));
    $line('shape', 'hashtags #AI #Innovation (generic)', qac_try($writer, qac_base(['hashtags' => ['#AI', '#Innovation', '#Tech']]), true, '', $now, $tz));
    $line('shape', 'theme/icon/motif invalid', qac_try($writer, qac_base(['theme' => 'purple', 'icon' => 'robot', 'motif' => 'brain']), true, '', $now, $tz));

    // 5. time and review words
    $future = $now->copy()->addDays(4)->setTime(10, 0)->toIso8601String();
    $line('words', 'schedule given, brief has NO time words', qac_try($writer, qac_base(['schedule_when' => $future]), true, 'Write about fee dues.', $now, $tz));
    $line('words', 'schedule given, brief "say we have 500 schools"', qac_try($writer, qac_base(['schedule_when' => $future]), true, 'Say we have 500 schools.', $now, $tz));
    $line('words', 'schedule given, brief "you may mention fees"', qac_try($writer, qac_base(['schedule_when' => $future]), true, 'You may mention fees.', $now, $tz));
    $line('words', 'schedule in the past', qac_try($writer, qac_base(['schedule_when' => $now->copy()->subDay()->toIso8601String()]), true, 'Post tomorrow at 9.', $now, $tz));
    $line('words', 'schedule in the past (model year slip: 2025)', qac_try($writer, qac_base(['schedule_when' => '2025-01-02T10:00:00+05:30']), true, 'Post on 2 January at 10 am.', $now, $tz));
    $line('words', 'schedule in 3 minutes', qac_try($writer, qac_base(['schedule_when' => $now->copy()->addMinutes(3)->toIso8601String()]), true, 'Post in 3 minutes.', $now, $tz));
    $line('words', 'schedule in UTC (Z)', qac_try($writer, qac_base(['schedule_when' => '2027-01-02T04:30:00Z']), true, 'Post on 2 January at 10 am.', $now, $tz));
    $line('words', 'schedule without offset', qac_try($writer, qac_base(['schedule_when' => '2027-01-02 10:00']), true, 'Post on 2 January at 10 am.', $now, $tz));
    foreach (['Publish without review.', 'No need for review.', 'Go live without checking.', 'Skip the approval.', "Don't wait for approval.", 'Just post it.', 'Publish it straight away.', 'Write about the no-review rule for exams.', 'Post it without any review please.'] as $b) {
        $line('review', 'model=true, brief: ' . $b, qac_try($writer, qac_base(['publish_without_review' => true]), true, $b, $now, $tz));
    }
    $line('review', 'model=true, brief empty', qac_try($writer, qac_base(['publish_without_review' => true]), true, '', $now, $tz));

    qac_save('validator-probes.json', qac_json($out));
    $leaks = array_filter($out, fn ($r) => $r['pass1'] === 'ACCEPTED');
    qac_say('probes: ' . count($out) . ', accepted as written: ' . count($leaks));
    exit(0);
}

if ($phase === 'cards') {
    $headlines = [
        'ok-short' => ['headline' => 'Fee dues without the phone calls', 'kicker' => 'ScholarClone', 'cta' => 'Book a demo', 'product' => 'ScholarClone'],
        'two-words' => ['headline' => 'Fee dues', 'kicker' => 'Fees', 'cta' => 'Book a demo', 'product' => 'ScholarClone'],
        'nine-long' => ['headline' => 'Admission enquiries answered before the office opens each morning', 'kicker' => 'Admissions', 'cta' => 'See how it works', 'product' => 'ScholarClone'],
        'long-words' => ['headline' => 'Administration, Infrastructure, Accountability, Documentation, Communication', 'kicker' => 'Administration', 'cta' => 'Book a demo', 'product' => 'Enterprise Brain'],
        'long-word-1' => ['headline' => 'Antidisestablishmentarianism-ready timetabling', 'kicker' => 'Timetables', 'cta' => 'Book a demo', 'product' => 'ScholarClone'],
        'long-kicker-cta' => ['headline' => 'One list for every pending fee', 'kicker' => 'Competency Framework Studio for training institutes', 'cta' => 'Book a free demonstration today with our team', 'product' => 'Enterprise Brain Intelligence Layer'],
        'quotes-amp' => ['headline' => 'Q&A: "Who owes what?" answered in seconds', 'kicker' => 'Fees & dues', 'cta' => 'Book a demo', 'product' => 'Scholar K-12 & more'],
        'rupee-nonlatin' => ['headline' => 'Fees in Rs 1,200 and ' . "\u{20B9}" . '1,200 and फीस', 'kicker' => 'Fees', 'cta' => 'Book a demo', 'product' => 'ScholarClone'],
        'dangling-cut' => ['headline' => PostWriter::headline('Fee reminders that reach every parent before the term ends each year'), 'kicker' => 'Fees', 'cta' => 'Book a demo', 'product' => 'ScholarClone'],
    ];
    $r = new CardRenderer();
    $report = [];
    foreach ($headlines as $name => $h) {
        foreach (['navy', 'blue', 'green', 'sand'] as $theme) {
            if ($name !== 'ok-short' && $theme !== 'blue' && $theme !== 'sand' && ! in_array($name, ['long-words', 'nine-long'], true)) {
                continue;
            }
            $d = new AgentDraft($h['headline'], 'x', ['#A'], $h['cta'], 'x', $h['kicker'], 'school', 'books', $theme, $h['product']);
            $p = $r->render($d, 'headline');
            copy($p, QAC_EV . "/cards/stress-{$name}-{$theme}.jpg");
            @unlink($p);
            $report[] = "stress-{$name}-{$theme}.jpg  headline=" . $h['headline'];
        }
    }
    qac_say(implode("\n", $report));
    exit(0);
}

qac_say('usage: php qac-offline.php dev facts|validator|cards');
