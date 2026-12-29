# Track M1 (back-end merge of origin/main's LinkedIn + YouTube work into ours), evidence

Where the code is: the clone `C:\Users\MILAN\Downloads\hp_erp-merge` (merge in progress, nothing committed). Nothing here ever reached Meta, LinkedIn or Google: every test uses `Http::fake()` + `Http::preventStrayRequests()`.

Files in this folder (verified = produced by the run itself):
- `run1-*.txt`: the first run of each social PHPUnit file after the merge (before my test updates). Failures there were my own tests that still expected the old LinkedIn hashtag / read-token rules, plus two files that are the main session's (mid-edit at the time).
- `run2-*.txt`: the runs after the updates (all green; see the counts below).
- `php-l-and-markers.txt`: `php -l` on every file I touched and the conflict-marker grep (clean).

Counts (verified, last run of each file):
- tests/Unit/Social: OK 35 tests, 54 assertions
- SocialPublishingTest (his 36 incl. all his YouTube tests, re-pointed): OK 36 tests, 252 assertions
- SocialLinkedInPublishingTest: OK 34 tests, 193 assertions
- SocialVideoPublishingTest: OK 27 tests, 105 assertions
- SocialYouTubePublishingTest (new, mine): OK 10 tests, 53 assertions
- SocialCalendarApiTest (main session's): OK 19 tests, 222 assertions (run 2; run 1 had 2 failures while the controller was mid-merge)
- SocialYouTubeApiTest (main session's): OK 7 tests, 81 assertions (run 2; run 1 had 1 failure)
- SocialMediaStoreTest 9/106, SocialMenuMoveTest 5/22, SocialConnectorsExtraTest 30/335, SocialSyncPipelineTest 19/108, FactsSocialUrlTest 13/41: all OK (run 1)

Not done on purpose (the owner asked for it shipped now): the new mutation proofs for the YouTube path, and the extra YouTube tests beyond the error words (YouTube + Facebook video post, `upload_url` reset through the retry endpoint). Mutation proofs of the Job 1 safeguards (25/25) are in `..\a\mutations.txt`.
