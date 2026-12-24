#!/usr/bin/env bash
# Commit explicit paths through a PRIVATE index with a compare-and-swap on the branch (the real index is shared by every session).
# Paths that start with "Docs/" are added BY BLOB (hash-object + update-index --cacheinfo), because with core.ignorecase=true `git add Docs/...` is silently rewritten to the
# lower-case `docs/...` spelling of the other folder, which would split the Master Setup docs over two spellings of one folder.
#
#   bash ms_commit_paths.sh <message-file> <path> [<path> ...]      (hp_erp, branch Milan-2; DRY=1 to only list)
set -u
cd /c/Users/MILAN/Downloads/hp_erp || exit 1
BR=Milan-2
MSG="$1"; shift
[ -s "$MSG" ] || { echo "message file missing or empty"; exit 2; }
[ "$(git rev-parse --abbrev-ref HEAD)" = "$BR" ] || { echo "not on $BR: stop"; exit 2; }
IDX="$(mktemp -u)_ms_idx"
trap 'rm -f "$IDX"' EXIT
for attempt in 1 2 3; do
  OLD=$(git rev-parse refs/heads/$BR)
  rm -f "$IDX"
  GIT_INDEX_FILE="$IDX" git read-tree "$OLD" || exit 3
  ALL=""
  for p in "$@"; do
    case "$p" in
      Docs/*)
        SHA=$(git hash-object -w -- "$p") || { echo "hash failed $p"; exit 4; }
        GIT_INDEX_FILE="$IDX" git update-index --add --cacheinfo "100644,$SHA,$p" || { echo "cacheinfo failed $p"; exit 4; } ;;
      *)
        GIT_INDEX_FILE="$IDX" git add -- "$p" || { echo "add failed $p"; exit 4; } ;;
    esac
    ALL="$ALL $p"
  done
  GIT_INDEX_FILE="$IDX" git diff --cached --name-status "$OLD"
  [ "${DRY:-0}" = "1" ] && { echo DRY; exit 0; }
  TREE=$(GIT_INDEX_FILE="$IDX" git write-tree) || exit 6
  NEW=$(git commit-tree "$TREE" -p "$OLD" -F "$MSG") || exit 7
  if git update-ref "refs/heads/$BR" "$NEW" "$OLD"; then
    GIT_INDEX_FILE="$IDX" git ls-files -s -- $ALL | git update-index --index-info || echo "SHARED INDEX UPDATE FAILED"
    echo "committed $NEW parent $OLD"; exit 0
  fi
  echo "HEAD moved, retry"
done
exit 9
