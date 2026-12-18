#!/bin/bash
# The lead's own front-end verification of the Process builder: the screens' and logic's tests, the launcher/platform tests, eslint (the repo's own binary), tsc (baseline: 0 errors outside .next/ for MY files; other sessions' errors are listed apart).
cd /c/Users/MILAN/Downloads/g2gv0 || exit 2
echo "front-end verification, $(date +%H:%M:%S), HEAD $(git rev-parse --short HEAD)"
echo "=== node --test lib/process ==="
node --import tsx --test "lib/process/**/*.test.ts" "lib/process/**/*.test.tsx" 2>&1 | tail -14
echo "=== node --test lib/platform ==="
node --import tsx --test "lib/platform/**/*.test.ts" "lib/platform/**/*.test.tsx" 2>&1 | tail -10
echo "=== eslint (process + the files I touched) ==="
node node_modules/eslint/bin/eslint.js components/domain/process lib/process app/platform-services/add-process components/domain/organization/department-management/department-processes.tsx components/domain/organization/department-management/process-tab.tsx hooks/use-platform-services-access.ts services/platform/access.ts components/shell/gtg-platform-services-launcher.tsx packages/platform-services-core/src/registry.ts 2>&1 | tail -20
echo "eslint exit: $?"
echo "=== tsc --noEmit (errors outside .next/ , then those in my files) ==="
node node_modules/typescript/bin/tsc --noEmit 2>&1 | grep -v "^\.next/" > /c/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad/pb_tsc_all.txt || true
echo "all errors outside .next: $(grep -c 'error TS' /c/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad/pb_tsc_all.txt)"
echo "errors in Process builder files: $(grep -E 'components/domain/process|lib/process|add-process|department-processes|process-tab|use-platform-services-access|services/platform/access|gtg-platform-services-launcher|platform-services-core/src/registry' /c/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad/pb_tsc_all.txt | grep -c 'error TS')"
grep -E 'components/domain/process|lib/process|add-process|department-processes|process-tab|use-platform-services-access|services/platform/access|gtg-platform-services-launcher|platform-services-core/src/registry' /c/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad/pb_tsc_all.txt | head -10
echo "done $(date +%H:%M:%S)"
