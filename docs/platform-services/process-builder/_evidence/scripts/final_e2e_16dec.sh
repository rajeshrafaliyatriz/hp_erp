#!/bin/bash
# The independent real-stack end-to-end of 16 Dec 2026 (with J12), linked tasks OFF (:8050) then ON (:8051).
S="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad"
E="C:/Users/MILAN/Downloads/hp_erp/docs/platform-services/process-builder/_evidence/e2e"
cd "$E" || exit 2
echo "MUTANT markers before: $(grep -rln MUTANT /c/Users/MILAN/Downloads/hp_erp/app /c/Users/MILAN/Downloads/hp_erp/routes /c/Users/MILAN/Downloads/hp_erp/config 2>/dev/null | wc -l)"
echo "=== linked tasks OFF (:8050) $(date +%H:%M:%S)"
PB_BASE=http://127.0.0.1:8050 python -I pb_e2e_api.py "$S/pb_session.json" "$E/pb-e2e-api-linksOFF-20261216.json" > "$E/pb-e2e-api-linksOFF-20261216.log" 2>&1
grep -E "^FAIL" "$E/pb-e2e-api-linksOFF-20261216.log" | head -20
tail -n 2 "$E/pb-e2e-api-linksOFF-20261216.log"
echo "=== linked tasks ON (:8051) $(date +%H:%M:%S)"
PB_BASE=http://127.0.0.1:8051 PB_LINKS_ON=1 python -I pb_e2e_api.py "$S/pb_session.json" "$E/pb-e2e-api-linksON-20261216.json" > "$E/pb-e2e-api-linksON-20261216.log" 2>&1
grep -E "^FAIL" "$E/pb-e2e-api-linksON-20261216.log" | head -20
tail -n 2 "$E/pb-e2e-api-linksON-20261216.log"
echo "done $(date +%H:%M:%S)"
