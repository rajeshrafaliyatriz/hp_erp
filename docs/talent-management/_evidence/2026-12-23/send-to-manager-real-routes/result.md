# "Send to my manager" on the REAL routes of the local clone (23 Dec 2026, evening) [verified]

Script `docs/talent-management/_evidence/e2e/send_to_manager_real_routes.py` (and `seed_self_review.php` for the two reviews), the real HTTP stack of the local clone (MariaDB 10.4), as the Employee (user 63) and the Admin (user 28). Events as the Audit log held them: `events-written.txt`.

| Step | Answer |
|---|---|
| send a review with NOTHING saved | 422 "Write your rating or your comments first, then send them to your manager." |
| save a rating and words on it (the existing PUT) | 200 |
| send it | 200 "Your self-review has been sent to your manager."; stage `manager_review`, `can_self_review` false |
| press it again | 200 "Your self-review had already been sent to your manager." with `already_sent`; nothing written |
| change the words after it was sent | 403 "Your self-review is closed: your manager has your review now." |
| a review that already had words saved: send it | 200, stage `manager_review` |
| a review that does not exist | 404 "Review not found" |
| the Admin (HR) sends somebody else's review | 403 "Only the person a review is about can send it to their manager." |

**The Audit log wrote exactly three events** (the PUT's `performance.review_updated`, and `performance.self_review_sent` twice, in the words "<name> sent their self-review to their manager", with the stage Self review to Manager review, the status Pending to In progress and the time it was sent). Nothing was written for the 422, the repeat press, the 403s and the 404. **0 generic `http.change` lines, 0 leaks.** The overall rating is deliberately not tracked in the event (it is held back from the person and their own activity list would show it).

The clone was put back afterwards (the two seeded reviews and the rows that pointed at them removed, the local tokens deleted); the Audit rows stay as the evidence.
