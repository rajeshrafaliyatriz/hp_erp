# Source this before ANY php/artisan/server command of the 26 Dec interviewer smoke.
# Every DB connection -> the LOCAL clone (port 3307) through the Talent E2E env file; mail -> log; uploads -> a local folder.
source /c/Users/MILAN/Downloads/hp_erp/docs/talent-management/_evidence/e2e/e2e_env.sh
SMOKE=/c/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke
# A throwaway application key, made once and reused for the whole smoke (the guest passcode is derived from it).
if [ ! -s "$SMOKE/app_key.txt" ]; then
  php -r 'echo "base64:" . base64_encode(random_bytes(32));' > "$SMOKE/app_key.txt"
fi
export APP_KEY="$(cat "$SMOKE/app_key.txt")"
export APP_ENV=local APP_DEBUG=true APP_URL=http://127.0.0.1:8000 FRONTEND_URL=https://smoke.example.test
export CACHE_STORE=file CACHE_DRIVER=file SESSION_DRIVER=array LOG_CHANNEL=single QUEUE_CONNECTION=sync MAIL_MAILER=log
# The Communication floor (COMM_FLOOR=enforce, from e2e_env.sh) lets only these through: the made-up .invalid domain of the smoke people. The profile is moved to the loopback sink BEFORE the gate opens.
export COMM_TEST_ALLOWLIST_EMAIL=@example.invalid
