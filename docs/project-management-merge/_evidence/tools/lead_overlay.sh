#!/usr/bin/env bash
# Build a commit on the REMOTE tip from the result of a scratch copy, without touching the shared working tree or any local ref.
#   lead_overlay.sh <real repo> <base ref e.g. origin/Milan-2> <scratch dir> <scratch baseline commit> <name-status file> <message file>
# The name-status file is `git diff --name-status --no-renames <baseline> HEAD` of the scratch repo (lines "A<TAB>path", "M<TAB>path", "D<TAB>path").
# Safety: for every M and D path the blob at <base> must equal the blob at the scratch baseline (nobody changed it upstream meanwhile); for every A path nothing may exist at <base>.
set -u
REPO="$1"; BASE="$2"; SCR="$3"; BASELINE="$4"; LIST="$5"; MSG="$6"
S="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/ceaa92b9-aba9-48bf-a5cc-639e24d7fc29/scratchpad"
IDX="$S/lead_overlay_index_$(basename "$REPO")"
cd "$REPO" || exit 1
OLD=$(git rev-parse "$BASE") || exit 2
rm -f "$IDX"
GIT_INDEX_FILE="$IDX" git read-tree "$OLD" || exit 3
TAB=$(printf '\t'); BAD=0; N=0
while IFS="$TAB" read -r st path; do
  [ -n "${path:-}" ] || continue
  base_blob=$(git rev-parse -q --verify "$OLD:$path" 2>/dev/null || true)
  scr_blob=$(git -C "$SCR" rev-parse -q --verify "$BASELINE:$path" 2>/dev/null || true)
  case "$st" in
    A) [ -z "$base_blob" ] || { echo "CONFLICT: $path (A) already exists at $BASE"; BAD=$((BAD+1)); continue; } ;;
    M|D) [ "$base_blob" = "$scr_blob" ] || { echo "CONFLICT: $path ($st) changed upstream since the scratch baseline"; BAD=$((BAD+1)); continue; } ;;
    *) echo "unknown status $st $path"; BAD=$((BAD+1)); continue ;;
  esac
  if [ "$st" = "D" ]; then
    GIT_INDEX_FILE="$IDX" git update-index --force-remove -- "$path"
  else
    blob=$(git hash-object -w --path="$path" "$SCR/$path") || { echo "hash-object failed: $path"; BAD=$((BAD+1)); continue; }
    mode=$(git -C "$SCR" ls-files -s -- "$path" | cut -d' ' -f1); [ -n "$mode" ] || mode=100644
    GIT_INDEX_FILE="$IDX" git update-index --add --cacheinfo "$mode,$blob,$path"
  fi
  N=$((N+1))
done < "$LIST"
[ "$BAD" = 0 ] || { echo "stop: $BAD problem(s); nothing committed"; exit 5; }
TREE=$(GIT_INDEX_FILE="$IDX" git write-tree) || exit 7
NEW=$(git commit-tree "$TREE" -p "$OLD" -F "$MSG") || exit 8
echo "OVERLAY COMMIT $NEW ($N paths, parent $OLD)"
