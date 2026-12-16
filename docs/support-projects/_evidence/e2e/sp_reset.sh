#!/usr/bin/env bash
# Resets the sentinel world on DEV in the right order: cleanup -> seed -> CRM records -> (rights, only if the menu row exists).
# Tokens go to the scratchpad session file (3 hours). Usage:  bash Docs/support-projects/_evidence/e2e/sp_reset.sh
set -u
cd /c/Users/MILAN/Downloads/hp_erp || exit 1
export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
SESSION="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/sp_session.json"
E=Docs/support-projects/_evidence/e2e
echo "== cleanup";  php $E/sp_sentinel_cleanup.php | tail -3
echo "== seed";     php $E/sp_sentinel_seed.php "$SESSION" | cut -c1-200
echo "== crm";      php $E/sp_sentinel_crm.php | cut -c1-300
echo "== grant";    php $E/sp_sentinel_grant.php 2>&1 | tail -2
echo "== done (session file: $SESSION)"
