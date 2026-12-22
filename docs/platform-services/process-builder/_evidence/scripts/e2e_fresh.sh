#!/bin/bash
# Fresh sentinels, then the extended end-to-end (links OFF :8050, links ON :8051). One shell, one run at a time.
SP="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad"
cd /c/Users/MILAN/Downloads/hp_erp || exit 2
E=docs/platform-services/process-builder/_evidence/e2e
rm -f $E/pb-e2e-api-links*-20261216.*
C:/xampp/php/php $E/sentinel_cleanup.php 2>&1 | tail -1
C:/xampp/php/php $E/sentinel_seed.php "$SP/pb_session.json" 2>&1 | cut -c1-80
bash /c/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad/final_e2e_16dec.sh
