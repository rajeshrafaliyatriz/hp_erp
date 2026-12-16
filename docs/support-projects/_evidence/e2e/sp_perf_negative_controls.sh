#!/usr/bin/env bash
# Negative controls of the performance reader: tamper with tenant 99610 rows only, require sp_perf_counts.php to FAIL on the expected checks, restore, require green. Usage: bash Docs/support-projects/_evidence/e2e/sp_perf_negative_controls.sh
cd /c/Users/MILAN/Downloads/hp_erp || exit 1
export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
R=Docs/support-projects/_evidence/e2e/sp_perf_counts.php
T=Docs/support-projects/_evidence/e2e/sp_perf_tamper.php
failed() { php $R | python -c "import sys,json; d=json.load(sys.stdin); print([r['check'][:58] for r in d['rows'] if r['result']=='FAIL'], 'failed=%d' % d['summary']['failed'])"; }
echo "baseline:               $(failed)"
for m in start_after_due reverse_edge second_home extra_overdue; do
  php $T $m apply >/dev/null
  echo "tamper $m: $(failed)"
  php $T $m restore >/dev/null
done
echo "after restoring all:    $(failed)"
