Q1 REHEARSAL STACK: how to start it, use it and stop it   (Social Media Publishing round 2, 29 Dec 2026)
================================================================================================

What it is
  Three servers and a throw-away organisation on the DEV database, so that the whole publishing path runs for real without ever touching a real account:
    127.0.0.1:8100  the real Laravel app (php -S from hp_erp/public, framework router), the real scheduler command and the real dev database (tenant 99502 only)
    127.0.0.1:8200  stand-in.mjs: plays Facebook, Instagram and LinkedIn. It answers Host 127.0.0.1:8200 ONLY: any other Host is refused with HTTP 500 and counted
    127.0.0.1:8300  media-server.mjs: serves D:\dev\e2e-social\media (what the app saves) so a post's picture or video can be fetched / shown, with Range support for <video>
  Everything is controlled by python scripts in this folder.  Work from here:   cd hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\q1

Commands (none prints a secret)
  python stack.py start      starts the three servers detached (logs D:\dev\e2e-social\logs, pids D:\dev\e2e-social\run); makes the throw-away key app-key.secret
  python stack.py proof      prints + saves config-proof.txt: publish bases, media disk, database host, the dead `live` connection, what an HTTPS request does
  python stack.py seed       tenant 99502: writer profile + user, 4 connectors with FAKE tokens, 3 Sanctum tokens (token-admin.secret, token-writer.secret, token-outsider.secret; 8 hours)
  python stack.py session    session-admin.secret, session-writer.secret: what a real sign-in gives the front end ({"userData", "gtgSession"}) for a browser (track Q2)
  python run-scenarios.py [A B C ...]      the back-end rehearsal (no letters = all, A..K, J last); writes run-output-*.txt, stand-in-log-*.json, api-calls-*.log
  python post-run-invariants.py            whole-run checks from two independent records (the stand-in's log, the database): run it after the scenarios, BEFORE cleanup
  python bulk-posts.py N [--account A] [--status S] [--start T]     many posts through the real API (paging, "+n more", counts), paced under the rate limits
  python stack.py cleanup    removes every row the run wrote, prints before / after counts (cleanup-output.txt), deletes every *.secret except the key. RUN IT EVEN WHEN A SCENARIO FAILED
  python stack.py stop       stops the three servers, deletes app-key.secret
  python stack.py status | env | restart | run-due | artisan <cmd...> | php <helper.php> [args]
  python stack.py php dbh.php posts      the posts of the tenant (dbh.php: post, counts, events-all, connector, set-post, set-target, set-connector, snapshot)
Order of a run:  start -> proof -> seed -> [session] -> run-scenarios.py -> post-run-invariants.py -> cleanup -> stop.
The key is made by `start` and deleted by `stop`: after a stop the old seed cannot be read, so always cleanup BEFORE stop. Never edit dbh.php / lib.php / q1*.py while a run is going.

For the browser (track Q2)
  * Tokens: the three token-*.secret files (git-ignored, expire after 8 hours, deleted by cleanup). admin = user 843 (profile "Admin", every right), writer = "E2E Writer" (view / add / edit / delete on
    Social Media Publishing; may NOT approve, schedule, release or retry), outsider = an administrator of ANOTHER organisation (tenant 99512): only for API checks, it has no organisation row.
  * `python stack.py session` writes the injected session for admin and writer (build it with the app's own LoginContextBuilder, so it is the real sign-in shape; token inside). Set it BEFORE the first
    navigation (memory note g2gv0-browser-test-auth.md): localStorage.userData, localStorage['gtg-session'], cookie gtg-session=1; open http://localhost:3110 (not 127.0.0.1: Next blocks it).
  * tenant (sub_institute_id) 99502, syear 2026. Connector ids: seed-manifest.json (facebook, instagram, linkedin, facebook_off = "not enabled"). The LinkedIn account "expires in 5 days": warning on purpose.
  * CORS is open for any http://localhost:<port> and http://127.0.0.1:<port> (config/cors.php pattern): browser-readiness.txt (preflight 204 for :3110, query-string token accepted, the screen's own
    multipart form accepted, no token in the server log). The front end puts `token=<token>` in the QUERY STRING of every call (services/social/index.ts qs()): the framework router logs only the PATH
    (checked), and everything the Laravel server writes still goes through logscrub.mjs, which turns `token=...` and `Bearer ...` into `[redacted]`. Never log a URL with its query string yourself.
  * A post's picture or video is saved under D:\dev\e2e-social\media and shown at http://127.0.0.1:8300/public/g2g_social/99502/<name> (the address is in the post JSON: media.url).
  * Nothing is posted anywhere real. What the "platforms" received:  GET http://127.0.0.1:8200/__log  (counters: /__stats).  To make them misbehave for the next calls:
    POST /__fail {"match": "<regex on 'METHOD /path'>", "times": 1, "preset": "fb_token_expired"}   presets: fb_token_expired, fb_permission, fb_media_rejected, fb_policy, fb_duplicate, fb_rate_limit,
    fb_http500, ig_daily_limit, li_token_expired, li_permission, li_media_rejected, li_duplicate, li_rate_limit, li_http500, li_conflict; or {"mode": "drop" | "timeout" | "slow" | "processing" | "error" | "status"}.
    stand-in.mjs lists them all in its header. POST /__reset forgets everything; POST /__scenario {"name": "Q2-4"} labels the calls that follow (the log keeps the label).
    Paths: Facebook page feed = ^POST /v[\d.]+/9990000000001/feed$ (photos, videos alike), Instagram = .../9990000000002/media and /media_publish, LinkedIn = ^POST /rest/posts$.
  * Video posts are not sent inside the request: "Publish now" on a video leaves it scheduled for this moment and the clock sends it. One scheduler minute:  python stack.py run-due  (never schedule:run).
    A post that waits (processing, rate limit) comes back after its wait:  python stack.py php dbh.php set-target <target id> next_attempt_at=now-1m   then run-due.
  * The servers are single-threaded (php -S): one browser tab, one request at a time; the first request after a start is slow.
  * The write routes allow 30 requests a minute and the decision routes 30 a minute, SHARED by every user behind one address (probe-throttle-key.txt): a bulk script and a browser at the same time can get 429.
  * Every ordinary refusal (a 404, 409 or 422 from the module) is written to the Laravel log as an ERROR with a ~65-line stack trace: expect a noisy log (repro-refusal-logged-as-error.txt).
  * The Next dev server on :3110 and the g2gv0 folder are not touched by this stack.

What the stack changes against a normal install (environment variables of the child processes only; no product file is edited)
  SOCIAL_META_GRAPH_BASE / SOCIAL_LINKEDIN_API_BASE = http://127.0.0.1:8200     DO_SPACES_DRIVER=local, DO_SPACES_LOCAL_ROOT=D:\dev\e2e-social\media, DO_PATH=http://127.0.0.1:8300
  QUEUE_CONNECTION=sync, CACHE_STORE=file, LOG_CHANNEL=stderr, LOG_LEVEL=info, MAIL_MAILER=array, APP_DEBUG=false, a throw-away APP_KEY (the fake connector tokens are encrypted with it: no other
  installation can read them, so another environment's scheduler that finds these rows on the shared dev database fails to decrypt and calls nothing)
  HTTPS_PROXY=http://127.0.0.1:9 (every HTTPS call goes to a dead proxy: a second lock beside the platform bases), NO_PROXY=127.0.0.1,localhost
  DB2_* .. DB5_* (including `live`) = 127.0.0.1:9: no process of the stack can reach the live database; DB_* = the dev host from the main .env (credentials stay in the child process)
  MENU_RIGHTS_MODE=off, AUDIT_FLOOR=off: two global middlewares write rows that cannot be taken away again (a rights-shadow log, an audit row per change); not part of the module under test
  SOCIAL_MAX_ATTEMPTS=3, SOCIAL_VIDEO_MAX_ATTEMPTS=4, SOCIAL_CONTAINER_POLLS=3, SOCIAL_CONTAINER_POLL_SECONDS=1, SOCIAL_MAX_VIDEO_KB=30720 (product defaults 5 / 20 / 5 / 2 / 204800)
  php -S is started with opcache, upload_max_filesize=64M, post_max_size=64M, memory_limit=1024M.

Safety built in
  * cleanup.php works from seed-manifest.json AND from the two sentinel tenants; it deletes only rows it can name (ids, fixed user names, tenant 99502 / 99512) and prints a table that must show
    before == after for every tenant-scoped table; exit code 0 only then. Running it twice is safe (the second run removes nothing).
  * dbh.php refuses anything that is not a post, target or connector of tenant 99502.
  * The knowledge-graph triggers are switched off for the helpers' own session (SET @g2g_graph_sync_off = 1), so inserting and deleting people queues nothing in g2g_graph_outbox.
  * Tenant 99512 holds ONE user and ONE token (for the "another organisation" check) and nothing else; both go with cleanup.

Evidence in this folder (the run of 29 Dec 2026)
  config-proof.txt, smoke-guards.txt, stand-in-selftest.txt (32 checks: each wrong request is refused), media-server-selftest.txt, browser-readiness.txt
  run-output-<stamp>.txt (scenario table), stand-in-log-<stamp>.json (every platform call), api-calls-<stamp>.log, api-timings-<stamp>.json, post-run-invariants.txt, posts-at-end-of-run.json
  cleanup-output.txt, snapshot-before.json, snapshot-after.json, seed-manifest.cleaned.json, code-under-test-before-second-run.txt / -after-second-run.txt (SHA-256 of the product files)
  probe-throttle-key.txt, repro-refusal-logged-as-error.txt
