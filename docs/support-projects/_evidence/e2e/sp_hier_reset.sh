#!/usr/bin/env bash
# Resets the shape-D world (tenants 99604 / 99605 / 99606) on DEV in the right order:
#   cleanup -> seed -> (rights, only if the Support Projects menu row exists) -> (Support Projects world, only if the migrations ran) -> verify.
# Tokens go to the scratchpad session file c2_session.json (3 hours; the delegates' 8). Usage:  bash Docs/support-projects/_evidence/e2e/sp_hier_reset.sh
# Run it again after the lead's sp_reset.sh: the lead's cleanup sweeps 99604 as well (its ORGS list), which removes the parent of this group.
set -u
cd /c/Users/MILAN/Downloads/hp_erp || exit 1
export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
SESSION="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/c2_session.json"
E=Docs/support-projects/_evidence/e2e
echo "== cleanup";       php $E/sp_hier_cleanup.php | tail -12
echo "== seed";          php $E/sp_hier_seed.php "$SESSION" | cut -c1-240
echo "== grant";         php $E/sp_hier_grant.php 2>&1 | tail -2
echo "== support world"; php $E/sp_hier_support_world.php 2>&1 | cut -c1-240 | tail -2
echo "== verify";        php $E/sp_hier_verify.php | grep -E '"(failed|checks)"' | tr -d ' \n'; echo
echo "== done (session file: $SESSION)"
