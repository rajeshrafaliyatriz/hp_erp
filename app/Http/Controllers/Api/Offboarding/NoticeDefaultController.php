<?php

namespace App\Http\Controllers\Api\Offboarding;

use App\Http\Controllers\Api\Offboarding\Concerns\ResolvesOffboardingContext;
use App\Http\Controllers\Controller;
use App\Services\People\ProbationNoticePolicy;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;

/**
 * GET /api/offboarding/notice-default?user_id=<id>&notice_date=<Y-m-d>
 *
 * What an organisation's own Master Setup > Probation and notice says about the notice period of ONE person who gives notice on ONE day: how many days, the last working day that
 * follows, and which level of the organisation it came from (`organisation`, `department`, `grade`, `category`, `employee`, or `default` when nothing has been saved, 30 days). The Offboarding
 * centre offers this as the last working day of a new exit case; HR may still type any other day.
 *
 * It lives in `routes/master_setup.php` (not in the shared `routes/api.php`) with the same gate as the other offboarding READS (`subject:hr_elevated`), and it asks the same questions:
 * the caller and their organisation come from the token only, and a person of another organisation is "not found", never "forbidden", so ids cannot be probed. The policy in force
 * is the one on the NOTICE DATE: the terms that applied on the day notice was given.
 */
final class NoticeDefaultController extends Controller
{
    use ResolvesOffboardingContext;

    public function show(Request $request)
    {
        $context = $this->offboardingContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $asked = trim((string) $request->query('user_id', ''));
        if ($asked === '' || ! ctype_digit($asked) || (int) $asked <= 0) {
            return $this->offboardingError('Choose the employee.', 422, ['errors' => ['user_id' => 'Choose the employee.']]);
        }

        $noticeDate = trim((string) $request->query('notice_date', ''));
        if (! self::isDay($noticeDate)) {
            return $this->offboardingError('Choose the notice date.', 422, ['errors' => ['notice_date' => 'Choose the notice date.']]);
        }

        // 404 for a person who is not in the caller's organisation (the same tier as the route gate, so the gate and this guard cannot disagree).
        $userId = $this->offboardingSubject($context, (int) $asked, SubjectAuthority::HR_ELEVATED);
        if (! is_int($userId)) {
            return $userId;
        }

        $policy = app(ProbationNoticePolicy::class)->forPerson((int) $context['sub_institute_id'], $userId, $noticeDate);

        return $this->offboardingResponse([
            'notice_days' => $policy['notice_days'],
            'last_working_day' => ProbationNoticePolicy::lastWorkingDay($noticeDate, $policy['notice_days']),
            'source' => $policy['source'],
        ], 'Notice period.');
    }

    /** A real day written year-month-day, within the years a calendar of a business could mean. */
    private static function isDay(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1) {
            return false;
        }

        return (int) $m[1] >= 1900 && (int) $m[1] <= 2200 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
