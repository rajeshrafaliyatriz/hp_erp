#!/usr/bin/env bash
# Commit EXPLICIT paths through a PRIVATE index, then move the branch with a compare-and-swap (all sessions share one working tree and one index, so a plain `git commit`
# can sweep in another session's staged lines). Same method as docs/support-projects/_evidence/e2e/sp_commit_private_index.sh, made generic.
#
#   bash fs_commit_private_index.sh <repo-dir> <branch> <message-file> <path> [<path> ...]
#
#   repo-dir  /c/Users/MILAN/Downloads/hp_erp  (branch Milan-2)   or   /c/Users/MILAN/Downloads/g2gv0  (branch milan1)
#   paths     relative to the repo; in hp_erp write the tracked lower-case docs/... (the folder on disk is Docs/)
#   message   a file written with the Write tool (first line = the subject; end with your own attribution line)
#
# Nothing is pushed. If HEAD moves while the script runs (another session committed) it retries up to 3 times.
set -u
[ "$#" -ge 4 ] || { echo "usage: $0 <repo-dir> <branch> <message-file> <path> [<path> ...]"; exit 1; }
REPO="$1"; BR="$2"; MSG="$3"; shift 3
cd "$REPO" || { echo "cannot cd to $REPO"; exit 1; }
[ "$(git rev-parse --abbrev-ref HEAD)" = "$BR" ] || { echo "not on $BR (on $(git rev-parse --abbrev-ref HEAD)): stop"; exit 2; }
[ -s "$MSG" ] || { echo "message file missing or empty: $MSG"; exit 2; }
IDX="${TMPDIR:-/tmp}/fs_private_index_$$"
trap 'rm -f "$IDX"' EXIT

for attempt in 1 2 3; do
  OLD=$(git rev-parse "refs/heads/$BR")
  rm -f "$IDX"
  GIT_INDEX_FILE="$IDX" git read-tree "$OLD" || { echo "read-tree failed"; exit 3; }
  GIT_INDEX_FILE="$IDX" git add -- "$@" || { echo "add failed (a path does not exist, or the case of docs/ is wrong)"; exit 4; }
  CHANGED=$(GIT_INDEX_FILE="$IDX" git diff --cached --name-only "$OLD")
  [ -n "$CHANGED" ] || { echo "nothing to commit for those paths"; exit 5; }
  echo "$CHANGED"
  [ "${DRY:-0}" = "1" ] && { echo "DRY RUN: nothing committed"; exit 0; }
  TREE=$(GIT_INDEX_FILE="$IDX" git write-tree) || { echo "write-tree failed"; exit 6; }
  NEW=$(git commit-tree "$TREE" -p "$OLD" -F "$MSG") || { echo "commit-tree failed"; exit 7; }
  if git update-ref "refs/heads/$BR" "$NEW" "$OLD"; then
    # keep the shared index in step for OUR paths only, in one atomic call
    GIT_INDEX_FILE="$IDX" git ls-files -s -- "$@" | git update-index --index-info || echo "SHARED INDEX UPDATE FAILED: run the same ls-files | update-index --index-info by hand"
    echo "committed $NEW ($(echo "$CHANGED" | wc -l) files, parent $OLD, attempt $attempt)"
    exit 0
  fi
  echo "HEAD moved during attempt $attempt; retrying"
done
echo "gave up after 3 attempts: nothing committed"
exit 9
