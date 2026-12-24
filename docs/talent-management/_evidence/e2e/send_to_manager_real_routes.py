"""The new route "send to my manager", called for real against the LOCAL clone (127.0.0.1:8000, database on 127.0.0.1:3307), 23 Dec 2026, as the Employee (user 63) and the Admin (user 28).

    python send_to_manager_real_routes.py <review-id-with-nothing-saved> <review-id-with-words-saved>

The two reviews come from seed_self_review.php (the 10-point one has nothing saved, the 3-point one has a rating and words). One line per step: status and the app's own message; never a token.
What the Audit log did is read afterwards with audit_events_since.php.
"""
import json
import sys

sys.path.insert(0, 'C:/Users/MILAN/Downloads/hp_erp/Docs/talent-management/_evidence/e2e')
from api import call  # noqa: E402

empty_id, saved_id = int(sys.argv[1]), int(sys.argv[2])


def step(label, who, method, path, body=None):
    code, text = call(who, method, 'api/' + path, body)
    try:
        answer = json.loads(text)
    except ValueError:
        answer = {}
    row = answer.get('data') if isinstance(answer, dict) and isinstance(answer.get('data'), dict) else {}
    extra = f" | stage {row.get('stage')}, can_self_review {row.get('can_self_review')}" if row else ''
    already = ' | already_sent' if isinstance(answer, dict) and answer.get('already_sent') else ''
    print(f"{label:<74} {code} {str(answer.get('message', ''))[:90]}{extra}{already}", flush=True)
    return code, answer


print('== the Employee (user 63)')
step('send a review with NOTHING saved (refused)', 'employee', 'POST', f'performance/reviews/{empty_id}/send-to-manager')
step('save a rating and words on it first (the existing PUT)', 'employee', 'PUT', f'performance/reviews/{empty_id}', {'self_rating': 7, 'self_comments': 'Real-route check of sending to my manager.'})
step('send it', 'employee', 'POST', f'performance/reviews/{empty_id}/send-to-manager')
step('press it again (nothing changes: no event)', 'employee', 'POST', f'performance/reviews/{empty_id}/send-to-manager')
step('try to change the words after it was sent (closed)', 'employee', 'PUT', f'performance/reviews/{empty_id}', {'self_comments': 'Too late.'})
step('a review with words already saved: send it', 'employee', 'POST', f'performance/reviews/{saved_id}/send-to-manager')
step('a review that does not exist', 'employee', 'POST', 'performance/reviews/99999999/send-to-manager')
print('== the Admin (user 28), who is HR and not the person the review is about')
step('send somebody else\'s review (refused)', 'admin', 'POST', f'performance/reviews/{saved_id}/send-to-manager')
