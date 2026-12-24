#!/usr/bin/env bash
# Private-index commit of EXACT paths (pattern of docs/support-projects/_evidence/e2e/sp_commit_private_index.sh).
#   lead_commit.sh <repo dir> <mode> <base> <message file> <paths file>
#   mode "remote": the commit sits on <base> (e.g. origin/Milan-2), prints its sha, moves NO local ref and writes NO shared index.
#   mode "local" : the commit sits on the local branch <base> (e.g. Milan-2); the ref moves by compare-and-swap; then the shared index is made to agree for OUR paths only.
# The paths file has one path per line (files or folders). Nothing else is ever staged: the private index must differ from the base in those paths only.
set -u
REPO="$1"; MODE="$2"; BASE="$3"; MSG="$4"; PATHS_FILE="$5"
cd "$REPO" || exit 1
S="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/ceaa92b9-aba9-48bf-a5cc-639e24d7fc29/scratchpad"
IDX="$S/lead_private_index_$(basename "$REPO")_$MODE"
TAB=$(printf '\t')
mapfile -t PATHS < <(grep -v '^\s*$' "$PATHS_FILE")
[ "${#PATHS[@]}" -gt 0 ] || { echo "no paths"; exit 2; }
for attempt in 1 2 3; do
  if [ "$MODE" = "local" ]; then OLD=$(git rev-parse "refs/heads/$BASE"); else OLD=$(git rev-parse "$BASE"); fi
  rm -f "$IDX"
  GIT_INDEX_FILE="$IDX" git read-tree "$OLD" || { echo "read-tree failed"; exit 3; }
  # one add per path: a folder spelled docs/ next to other pathspecs is not matched on this case-insensitive checkout (found 22 Dec)
  for p in "${PATHS[@]}"; do GIT_INDEX_FILE="$IDX" git add -A -- "$p" 2>&1 | grep -v "^warning: in the working copy"; done
  # this repository tracks its documents as docs/ (lower case); a NEW folder added here is named by the disk (Docs/): re-spell those entries
  while IFS="$TAB" read -r meta name; do
    [ -n "${name:-}" ] || continue
    low="docs/${name#Docs/}"
    set -- $meta
    GIT_INDEX_FILE="$IDX" git update-index --force-remove -- "$name"
    GIT_INDEX_FILE="$IDX" git update-index --add --cacheinfo "$1,$2,$low"
  done < <(GIT_INDEX_FILE="$IDX" git ls-files -s | grep -F "${TAB}Docs/project-management-merge/" || true)
  # every path that differs from the base must lie under one of our paths
  OUTSIDE=0
  while IFS= read -r f; do
    ok=0
    for p in "${PATHS[@]}"; do
      case "$f" in "$p"|"$p"/*) ok=1; break;; esac
    done
    [ "$ok" = 1 ] || { echo "OUTSIDE OUR PATHS: $f"; OUTSIDE=$((OUTSIDE+1)); }
  done < <(GIT_INDEX_FILE="$IDX" git diff --cached --name-only "$OLD")
  [ "$OUTSIDE" = 0 ] || { echo "stop: $OUTSIDE path(s) outside the list"; exit 5; }
  N=$(GIT_INDEX_FILE="$IDX" git diff --cached --name-only "$OLD" | wc -l)
  [ "$N" -gt 0 ] || { echo "nothing to commit"; exit 6; }
  TREE=$(GIT_INDEX_FILE="$IDX" git write-tree) || { echo "write-tree failed"; exit 7; }
  NEW=$(git commit-tree "$TREE" -p "$OLD" -F "$MSG") || { echo "commit-tree failed"; exit 8; }
  if [ "$MODE" = "remote" ]; then
    echo "REMOTE-BASED COMMIT $NEW ($N files, parent $OLD)"; exit 0
  fi
  if git update-ref "refs/heads/$BASE" "$NEW" "$OLD"; then
    # the shared index agrees with the new commit for our paths only: added/changed entries, then removed ones
    GIT_INDEX_FILE="$IDX" git ls-files -s -- "${PATHS[@]}" | git update-index --index-info || { echo "SHARED INDEX UPDATE FAILED (added/changed)"; exit 9; }
    while IFS= read -r gone; do git update-index --force-remove -- "$gone"; done < <(git diff --no-renames --name-only --diff-filter=D "$OLD" "$NEW")
    echo "LOCAL COMMIT $NEW ($N files, parent $OLD, attempt $attempt)"; exit 0
  fi
  echo "local ref moved during attempt $attempt; retrying"
done
echo "gave up: nothing committed"; exit 10
