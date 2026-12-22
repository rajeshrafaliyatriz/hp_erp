#!/usr/bin/env bash
# Commit an EXPLICIT manifest through a PRIVATE index, then move the branch with a compare-and-swap.
# All sessions share one working tree and one index, so a plain `git commit` can sweep in another session's lines.
# Based on docs/platform-services/field-settings/_evidence/tools/fs_commit_private_index.sh; adds blob entries.
#
#   bash ss_commit_private_index.sh <repo-dir> <branch> <message-file> <manifest-file>
#
# manifest lines (blank lines and # comments ignored):
#   A <path>                 add the working-copy file at <path> (modified, new, or deleted); path relative to the repo
#   B <repo-path>=<abs-file> put the CONTENT of <abs-file> at <repo-path> (used for lower-case docs/ and for hunk-only files)
#   D <path>                 remove <path> from the tree
#
# DRY=1 prints what would be committed and stops. Nothing is pushed.
set -u
[ "$#" -eq 4 ] || { echo "usage: $0 <repo-dir> <branch> <message-file> <manifest-file>"; exit 1; }
REPO="$1"; BR="$2"; MSG="$3"; MAN="$4"
cd "$REPO" || { echo "cannot cd to $REPO"; exit 1; }
[ "$(git rev-parse --abbrev-ref HEAD)" = "$BR" ] || { echo "not on $BR (on $(git rev-parse --abbrev-ref HEAD)): stop"; exit 2; }
[ -s "$MSG" ] || { echo "message file missing or empty: $MSG"; exit 2; }
[ -s "$MAN" ] || { echo "manifest missing or empty: $MAN"; exit 2; }
IDX="${TMPDIR:-/tmp}/ss_private_index_$$"
trap 'rm -f "$IDX"' EXIT

for attempt in 1 2 3; do
  OLD=$(git rev-parse "refs/heads/$BR")
  rm -f "$IDX"
  GIT_INDEX_FILE="$IDX" git read-tree "$OLD" || { echo "read-tree failed"; exit 3; }
  while IFS= read -r line || [ -n "$line" ]; do
    line="${line%$'\r'}"
    case "$line" in ''|'#'*) continue ;; esac
    kind="${line%% *}"; rest="${line#* }"
    case "$kind" in
      A) GIT_INDEX_FILE="$IDX" git add -A -- "$rest" || { echo "add failed: $rest"; exit 4; } ;;
      D) GIT_INDEX_FILE="$IDX" git rm -q --cached --ignore-unmatch -- "$rest" || { echo "rm failed: $rest"; exit 4; } ;;
      B) rp="${rest%%=*}"; af="${rest#*=}"
         [ -f "$af" ] || { echo "blob source missing: $af"; exit 4; }
         sha=$(git hash-object -w -- "$af") || { echo "hash-object failed: $af"; exit 4; }
         GIT_INDEX_FILE="$IDX" git update-index --add --cacheinfo "100644,$sha,$rp" || { echo "update-index failed: $rp"; exit 4; } ;;
      *) echo "bad manifest line: $line"; exit 4 ;;
    esac
  done < "$MAN"
  CHANGED=$(GIT_INDEX_FILE="$IDX" git diff --cached --name-status "$OLD")
  [ -n "$CHANGED" ] || { echo "nothing to commit for that manifest"; exit 5; }
  echo "$CHANGED"
  echo "files: $(echo "$CHANGED" | wc -l)"
  [ "${DRY:-0}" = "1" ] && { echo "DRY RUN: nothing committed"; exit 0; }
  TREE=$(GIT_INDEX_FILE="$IDX" git write-tree) || { echo "write-tree failed"; exit 6; }
  NEW=$(git commit-tree "$TREE" -p "$OLD" -F "$MSG") || { echo "commit-tree failed"; exit 7; }
  if git update-ref "refs/heads/$BR" "$NEW" "$OLD"; then
    # keep the shared index in step for the committed paths only
    GIT_INDEX_FILE="$IDX" git diff --cached --name-only "$OLD" | while IFS= read -r p; do
      GIT_INDEX_FILE="$IDX" git ls-files -s -- "$p" | git update-index --index-info 2>/dev/null || true
    done
    echo "committed $NEW (parent $OLD, attempt $attempt)"
    exit 0
  fi
  echo "HEAD moved during attempt $attempt; retrying"
done
echo "gave up after 3 attempts: nothing committed"
exit 9
