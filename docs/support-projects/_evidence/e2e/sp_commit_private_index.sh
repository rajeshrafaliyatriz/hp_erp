#!/usr/bin/env bash
# EXAMPLE of the private-index commit of docs/support-projects (used 15-16 Dec 2026). To commit CODE instead: change `cd` to the repo, the branch name (Milan-2 / milan1), the explicit paths in the `git add` line and the message. Never push. See CODEX-HANDOVER.md section 5.
# Docs-only commit of Docs/support-projects through a PRIVATE index (memory note feedback-shared-index-private-commit): the shared index is never the source of the commit,
# so nothing another session staged can be swept in; afterwards the shared index gets the same blobs for OUR paths only, in ONE atomic update-index call.
set -u
cd /c/Users/MILAN/Downloads/hp_erp || exit 1
S="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad"
IDX="$S/lead_private_index"
BR=$(git rev-parse --abbrev-ref HEAD)
[ "$BR" = "Milan-2" ] || { echo "not on Milan-2 (on $BR): stop"; exit 2; }
MSG="$S/lead_commit_msg.txt"
cat > "$MSG" <<'EOF'
Support Projects and the Gantt: safe-stop handover of 15 Dec 2026, the contract, research and evidence of the three build tracks (docs and evidence only; their code is deliberately not committed)

The handover (state, files, tests, bugs, decisions, ordered remaining work, exact resume point), the resume prompt for 16 Dec, the progress log, CONTRACT D1-D15, the research reports, the approved design mock-up, the read-only database measurements, the lead's proof scripts and the reports and scripts of Track A (backend), Track B1 (Gantt core) and Track C (harness). No code is committed, nothing is pushed or deployed, and none of the three migrations has run on any database.

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
EOF
for attempt in 1 2 3; do
  OLD=$(git rev-parse refs/heads/Milan-2)
  rm -f "$IDX"
  GIT_INDEX_FILE="$IDX" git read-tree "$OLD" || { echo "read-tree failed"; exit 3; }
  GIT_INDEX_FILE="$IDX" git add -- docs/support-projects || { echo "add failed"; exit 4; }
  OUTSIDE=$(GIT_INDEX_FILE="$IDX" git diff --cached --name-only "$OLD" | grep -v -i '^docs/support-projects/' | wc -l)
  [ "$OUTSIDE" = "0" ] || { echo "private index differs from HEAD outside our folder ($OUTSIDE paths): stop"; exit 5; }
  N=$(GIT_INDEX_FILE="$IDX" git diff --cached --name-only "$OLD" | wc -l)
  TREE=$(GIT_INDEX_FILE="$IDX" git write-tree) || { echo "write-tree failed"; exit 6; }
  NEW=$(git commit-tree "$TREE" -p "$OLD" -F "$MSG") || { echo "commit-tree failed"; exit 7; }
  if git update-ref refs/heads/Milan-2 "$NEW" "$OLD"; then
    GIT_INDEX_FILE="$IDX" git ls-files -s -- docs/support-projects | git update-index --index-info || { echo "SHARED INDEX UPDATE FAILED: run the same ls-files | update-index --index-info by hand"; exit 8; }
    echo "committed $NEW ($N files, parent $OLD, attempt $attempt)"
    exit 0
  fi
  echo "HEAD moved during attempt $attempt; retrying"
done
echo "gave up after 3 attempts: nothing committed"; exit 9
