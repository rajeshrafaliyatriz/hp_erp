#!/usr/bin/env bash
# Negative controls of the shape-D verifier: tamper with MY sentinel rows (99604-99606 only), require sp_hier_verify.php to FAIL on the expected checks, restore, require green. Usage: bash Docs/support-projects/_evidence/e2e/sp_hier_negative_controls.sh
cd /c/Users/MILAN/Downloads/hp_erp || exit 1
export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
V=Docs/support-projects/_evidence/e2e/sp_hier_verify.php
T=Docs/support-projects/_evidence/e2e/sp_hier_tamper.php
failed() { php $V | python -c "import sys,json; d=json.load(sys.stdin); print(sorted(k.split(' ')[0] for k,v in d['checks'].items() if v['result']!='PASS'), 'failed=%d of %d' % (d['summary']['failed'], d['summary']['checks']))"; }
echo "baseline:                      $(failed)"
for m in unlink_branch2 revoke_grant same_department_names cross_tenant_filing; do
  php $T $m apply >/dev/null
  echo "tamper $m: $(failed)"
  php $T $m restore >/dev/null
done
echo "after restoring everything:    $(failed)"
