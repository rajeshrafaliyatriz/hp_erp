"""Valid mutants of "Send to my manager" (23 Dec 2026): sendToManager() and the step it shares with advance(). Oracle: the new test file and the file that pins advance()'s own rules.
The controller is restored from a byte copy and compared by sha256; a text that is not found exactly once is an error."""
import hashlib
import subprocess

ROOT = 'C:/Users/MILAN/Downloads/hp_erp/'
P = ROOT + 'app/Http/Controllers/Api/Performance/PerformanceReviewController.php'
TESTS = ['tests/Feature/Performance/SendSelfReviewToManagerTest.php', 'tests/Feature/Performance/AdvanceDoesNotWriteTheEmployeesRatingTest.php', 'tests/Feature/Performance/ManagerCannotRateOwnReviewTest.php']

orig = open(P, 'rb').read()
sha = hashlib.sha256(orig).hexdigest()
text = orig.decode('utf-8')

M = [
    ('anybody may send anybody\'s review',
     "if ((int) $review->user_id !== (int) ($context['user_id'] ?? 0)) {\n                return $this->performanceError('Only the person a review is about can send it to their manager.', 403);",
     "if (false) {\n                return $this->performanceError('Only the person a review is about can send it to their manager.', 403);"),
    ('another organisation\'s review can be found',
     "$review = PerformanceReview::where('sub_institute_id', $tenant)->lockForUpdate()->find($id);",
     "$review = PerformanceReview::lockForUpdate()->find($id);"),
    ('a second press moves the review again',
     "if ($review->stage !== self::SELF_REVIEW_STAGE) {\n                return $present('Your self-review had already been sent to your manager.', ['already_sent' => true]);",
     "if (false) {\n                return $present('Your self-review had already been sent to your manager.', ['already_sent' => true]);"),
    ('the "already sent" answer forgets to say so',
     "return $present('Your self-review had already been sent to your manager.', ['already_sent' => true]);",
     "return $present('Your self-review had already been sent to your manager.');"),
    ('an empty self-review can be sent',
     "if ($review->self_rating === null && trim((string) $review->self_comments) === '') {",
     "if (false) {"),
    ('a rating alone is refused (and comments alone)',
     "if ($review->self_rating === null && trim((string) $review->self_comments) === '') {",
     "if ($review->self_rating === null || trim((string) $review->self_comments) === '') {"),
    ('spaces count as comments',
     "trim((string) $review->self_comments) === '') {\n                return $this->performanceError('Write your rating",
     "(string) $review->self_comments === '') {\n                return $this->performanceError('Write your rating"),
    ('the review jumps further than one step',
     "$this->moveReviewTo($context, $review, 'manager_review', null, $scale, 'sent their self-review to their manager');",
     "$this->moveReviewTo($context, $review, 'calibration', null, $scale, 'sent their self-review to their manager');"),
    ('the request can type a rating',
     "$this->moveReviewTo($context, $review, 'manager_review', null, $scale, 'sent their self-review to their manager');",
     "$this->moveReviewTo($context, $review, 'manager_review', $request->input('rating'), $scale, 'sent their self-review to their manager');"),
    ('the feed says the default sentence',
     "$said ?? ('moved stage from '", "('moved stage from '"),
    ('the answer is not the person\'s own row (no flags)',
     "$this->presentRowFor($row, $context) + $this->selfReviewFieldsOf($row, $context, $this->ratingScalesOf([$row->cycle_id])),\n                    $message,",
     "$this->presentRowFor($row, $context),\n                    $message,"),
    ('the success message is the old advance one',
     "return $present('Your self-review has been sent to your manager.');",
     "return $present('Review moved to Manager review');"),
    ('the self-review is not stamped as submitted',
     "            $review->self_submitted_at = $now;\n            // The rating of this stage is the PERSON'S OWN.",
     "            // mutant: not stamped\n            // The rating of this stage is the PERSON'S OWN."),
    ('the working rating is not taken from the self rating',
     "        // The rating shown in the table: calibrated wins, else manager, else self.\n        $effective = $review->calibrated_rating ?? $review->manager_rating ?? $review->self_rating;",
     "        // The rating shown in the table: calibrated wins, else manager, else self.\n        $effective = $review->calibrated_rating ?? $review->manager_rating;"),
    ('the status stays pending',
     "        } else {\n            $review->status = 'in_progress';\n        }\n\n        $review->updated_by = $context['user_id'];",
     "        } else {\n            // mutant: status untouched\n        }\n\n        $review->updated_by = $context['user_id'];"),
]

import sys
START = int(sys.argv[1]) if len(sys.argv) > 1 else 0
bad = 0
try:
    for index, (name, old, new) in enumerate(M):
        if index < START:
            continue
        count = text.count(old)
        assert count == 1, (index, name, count)
        open(P, 'wb').write(text.replace(old, new).encode('utf-8'))
        lint = subprocess.run(['php', '-l', P], capture_output=True, text=True)
        if lint.returncode != 0:
            print('NOT COMPILABLE', index, name, lint.stdout.strip()[:100], flush=True)
            bad += 1
            continue
        r = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', '-c', 'phpunit.xml'] + TESTS, capture_output=True, text=True, cwd=ROOT[:-1])
        killed = 'OK (' not in r.stdout
        print(('KILLED   ' if killed else 'SURVIVED '), f'{index:2d}', name, flush=True)
        bad += 0 if killed else 1
finally:
    open(P, 'wb').write(orig)
    assert hashlib.sha256(open(P, 'rb').read()).hexdigest() == sha, 'NOT RESTORED'
print('survivors or uncompilable:', bad, '| file restored byte for byte')
