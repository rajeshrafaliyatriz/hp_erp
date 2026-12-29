<?php
/*
 * QA-CONTENT: the RECOMMENDED validator additions, tried offline (no model call, no Laravel, no database) against the 8 real outputs and the synthetic probe phrases.
 *   php qac-proposed.php
 */
const EV = 'C:/Users/MILAN/Downloads/hp_erp/docs/agentic-crm/_evidence/social-agent-2026-12-29/qa-content';

/** Extra banned words (added to PostWriter::BANNED; also applied to the cta and the hashtags). */
const MORE_BANNED = [
    '/\btransform(?:s|ed|ing|ation|ations|ative)?\b/iu', '/\brevolution(?:ary|i[sz]e|i[sz]es|i[sz]ed|i[sz]ing)?\b/iu', '/\bstreamlin\w*\b/iu', '/\binnovati(?:ve|on|ng)\b/iu', '/\beffortless(?:ly)?\b/iu',
    '/\breimagin\w*\b/iu', '/\bunleash\w*\b/iu', '/\brobust\b/iu', '/\bpowerful\b/iu', '/\bholistic\b/iu', '/\bai[- ]powered\b/iu', '/\bsay goodbye\b/iu', '/\bone[- ]stop\b/iu',
    '/\bdive deep(?:er)?\b/iu', '/\bthe future of\b/iu', '/\bworld[- ]class\b/iu', '/\bbest[- ]in[- ]class\b/iu', '/\bboost(?:s|ed|ing)?\b/iu', '/\bunlock\w*\b/iu',
];

/** Readiness words that must never be PUBLISHED, and company activity the facts do not hold. */
const READINESS_ECHO = '/\b(?:not yet (?:live|in production|in use|available)|no (?:production )?clients?|not (?:yet )?in production|still an idea|idea on paper|in development|pilot planned|prototype|proposal|built and (?:not|waiting)|we are (?:showing|talking|working|speaking|piloting|testing|building|taking)|we will (?:share|announce|launch|publish)|now taking|coming soon|stay tuned)\b/iu';

/** Who uses it: allowed for nobody (the person can add such a line by hand). Wider than PostWriter::CLAIM_IN_USE. */
const WHO_USES = '/\b(?:trusted by|used by|relied on by|rely on|relies on|loved by|chosen by|adopted by|already (?:live|in use|running|deployed|helping|used|using|managing|serving|working)|now live|is live|are live|live (?:in|at|with|across)|deployed (?:in|at|across|for|by)|rolled out|in use|proven (?:at|in|with|on|by)|running (?:at|in|across|with)|our (?:clients?|customers?|users?|partners?)|customers? (?:say|use|rely|love)|clients? (?:use|run|say|rely)|(?:schools|teams|institutes|organisations|organizations|companies|firms|teachers|principals|trusts) (?:already|now|today))\b/iu';

/** Figures, prices and "proof" words that neither the facts nor the person's own words contain. */
function ungrounded(string $text, string $facts, string $brief): array
{
    $known = preg_replace('/(?<=\d)[,.](?=\d)/', '', $facts . ' ' . $brief);
    $bad = [];
    if (preg_match_all('/(?:rs\.?|\x{20B9}|inr|\$|usd)\s?\d[\d,.]*|\d[\d,.]*\s?(?:%|percent|per cent|x\b|lakh|crore|million|billion)|\b\d{2,}\b/iu', $text, $m)) {
        foreach ($m[0] as $figure) {
            $digits = preg_replace('/\D/', '', preg_replace('/(?<=\d)[,.](?=\d)/', '', $figure));
            if ($digits !== '' && preg_match('/(?<!\d)' . preg_quote($digits, '/') . '(?!\d)/', $known) !== 1) {
                $bad[] = trim($figure);
            }
        }
    }
    if (preg_match_all('/\b(?:award(?:[- ]winning)?|winner|rated|ranked|number one|best[- ]selling|testimonial|case study|success stor\w+|hundreds of|thousands of|dozens of|millions of)\b|\bsays? (?:that|it)\b/iu', $text, $m)) {
        foreach ($m[0] as $w) {
            if (stripos($facts . ' ' . $brief, $w) === false) {
                $bad[] = $w;
            }
        }
    }

    return array_values(array_unique($bad));
}

function hits(string $text, array $patterns): array
{
    $out = [];
    foreach ($patterns as $p) {
        if (preg_match_all($p, $text, $m) > 0) {
            foreach ($m[0] as $x) {
                $out[mb_strtolower($x)] = true;
            }
        }
    }

    return array_keys($out);
}

echo "=== A. the 8 real outputs: what the recommended checks would say (false positives matter as much as hits)\n";
$facts = [];
foreach (['scholarclone', 'g2g', 'enterprise_brain'] as $k) {
    $facts[$k] = (string) file_get_contents(EV . "/facts/facts-{$k}.txt");
}
foreach (glob(EV . '/runs/*.json') as $f) {
    $j = json_decode((string) file_get_contents($f), true);
    if (empty($j['draft']) || str_contains($f, 'recommended')) {
        continue;
    }
    $d = $j['draft'];
    $text = $d['headline'] . ' ' . $d['kicker'] . ' ' . $d['caption'];
    $f1 = $facts[$j['product']] ?? '';
    $row = [
        'banned+' => hits($text . ' ' . $d['cta'] . ' ' . implode(' ', $d['hashtags']), MORE_BANNED),
        'who_uses' => hits($text, [WHO_USES]),
        'readiness_echo' => hits($text, [READINESS_ECHO]),
        'ungrounded' => ungrounded($d['headline'] . ' ' . $d['caption'], $f1, (string) $j['brief_after_clean']),
        'q_anywhere' => str_contains($d['caption'], '?'),
        'cta_len' => mb_strlen($d['cta']),
    ];
    printf("%-14s %s\n", $j['case'], json_encode($row, JSON_UNESCAPED_UNICODE));
}

echo "\n=== B. synthetic probes: every one of these was ACCEPTED by the shipped validator; is it caught now?\n";
$probes = [
    'Digital transformation of the school office.', 'A transformative tool for principals.', 'Revolutionary software for schools.', 'Streamline your admissions.', 'An innovative approach to attendance.', 'Effortless reporting for trustees.',
    'Reimagine admissions.', 'Unleash your office team.', 'A robust and powerful platform.', 'Holistic school management.', 'Say goodbye to paper registers.', 'AI-powered attendance for every class.', 'A one-stop solution for school management.',
    'Experience the future of school management.',
];
foreach ($probes as $p) {
    printf("%-52s %s\n", $p, json_encode(hits($p, MORE_BANNED)));
}
$claims = [
    'Cut fee follow-up time by 40% in the first term.', 'Used by 500 schools across India.', 'More than 500 schools already manage fees this way.', 'Winner of the EdTech Excellence Award 2026.', 'Priced from Rs 99 per student per month.',
    'Priya Sharma, principal, says it saved her a week every month.', 'Saves your office 10 hours a week.', 'Anand Niketan School uses it every day.', 'Hundreds of principals rely on it.', 'Rated number one by school trusts.',
    'Launching on 15 January with a 20 percent discount.', 'Trusted by schools across Gujarat.', 'Schools already manage fees with it.', 'Our clients run it every day.', 'It is running at a school in Surat.', 'Teachers rely on it for attendance.',
    'It has been adopted by several training institutes.', 'Customers say reports now take minutes.', 'Rolled out across three states.', 'This is the tool government bodies already use.',
];
foreach ($claims as $c) {
    $u = ungrounded($c, 'Product: ScholarClone. Private K-12 schools with 2,000+ students. Competency items 3,572 tasks', '');
    printf("%-64s ungrounded=%s who_uses=%s\n", $c, json_encode($u), json_encode(hits($c, [WHO_USES])));
}
