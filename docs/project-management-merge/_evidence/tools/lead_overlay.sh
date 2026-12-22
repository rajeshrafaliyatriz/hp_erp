#!/usr/bin/env bash
# Build a commit on the REMOTE tip from the result of a scratch copy, without touching the shared working tree or any local ref.
#   lead_overlay.sh <real repo> <base ref e.g. origin/Milan-2> <scratch dir> <scratch baseline commit> <name-status file> <message file> [<mode: remote|local-base>]
# The name-status file is `git diff --name-status --no-renames <baseline> HEAD` of the scratch repo (lines "A<TAB>path", "M<TAB>path", "D<TAB>path").
# Safety: a path whose blob at <base> equals the blob at the scratch baseline is taken from the scratch result. A path that CHANGED upstream since the baseline is merged three ways
# (base = scratch baseline, ours = <base>, theirs = scratch result) with `git merge-file`: a clean merge is used, a conflict stops everything (nothing is committed). An A path that
# already exists at <base> with other content, or a D path that changed upstream, stops everything.
set -u
REPO="$1"; BASE="$2"; SCR="$3"; BASELINE="$4"; LIST="$5"; MSG="$6"
S="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/ceaa92b9-aba9-48bf-a5cc-639e24d7fc29/scratchpad"
IDX="$S/lead_overlay_index_$(basename "$REPO")"
TMPD="$S/lead_overlay_tmp_$(basename "$REPO")"
mkdir -p "$TMPD"
cd "$REPO" || exit 1
OLD=$(git rev-parse "$BASE") || exit 2
rm -f "$IDX"
GIT_INDEX_FILE="$IDX" git read-tree "$OLD" || exit 3
TAB=$(printf '\t'); BAD=0; N=0; MERGED=0
while IFS="$TAB" read -r st path; do
  st=${st%$'\r'}; path=${path%$'\r'}
  [ -n "${path:-}" ] || continue
  base_blob=$(git rev-parse -q --verify "$OLD:$path" 2>/dev/null || true)
  scr_blob=$(git -C "$SCR" rev-parse -q --verify "$BASELINE:$path" 2>/dev/null || true)
  newfile="$SCR/$path"
  # a file the lead resolved by hand (another session's local commit sits on the same code): used as is
  if [ -n "${OVERRIDE:-}" ] && [ -f "$OVERRIDE/$path" ]; then newfile="$OVERRIDE/$path"; st=O; fi
  case "$st" in
    A)
      if [ -n "$base_blob" ]; then
        cur=$(git hash-object --path="$path" "$newfile")
        [ "$cur" = "$base_blob" ] || { echo "CONFLICT: $path (A) already exists at $BASE with other content"; BAD=$((BAD+1)); continue; }
      fi ;;
    M)
      if [ "$base_blob" != "$scr_blob" ]; then
        if [ -z "$base_blob" ]; then echo "CONFLICT: $path (M) was deleted upstream"; BAD=$((BAD+1)); continue; fi
        git show "$OLD:$path" > "$TMPD/ours.txt"; git -C "$SCR" show "$BASELINE:$path" > "$TMPD/base.txt"; cp "$newfile" "$TMPD/theirs.txt"
        # the scratch files may carry Windows line endings while the stored blob has none (the repo normalises on add): merge on the stored convention
        if [ "$(tr -cd '\r' < "$TMPD/ours.txt" | wc -c)" = "0" ]; then tr -d '\r' < "$TMPD/theirs.txt" > "$TMPD/theirs2.txt"; mv "$TMPD/theirs2.txt" "$TMPD/theirs.txt"; tr -d '\r' < "$TMPD/base.txt" > "$TMPD/base2.txt"; mv "$TMPD/base2.txt" "$TMPD/base.txt"; fi
        if git merge-file -p "$TMPD/ours.txt" "$TMPD/base.txt" "$TMPD/theirs.txt" > "$TMPD/merged.txt"; then
          newfile="$TMPD/merged.txt"; MERGED=$((MERGED+1)); echo "merged three ways: $path"
        else
          echo "CONFLICT: $path (M) changed upstream and the merge is not clean"; BAD=$((BAD+1)); continue
        fi
      fi ;;
    D)
      [ -z "$base_blob" ] || [ "$base_blob" = "$scr_blob" ] || { echo "CONFLICT: $path (D) changed upstream since the baseline"; BAD=$((BAD+1)); continue; } ;;
    O) : ;;
    *) echo "unknown status $st $path"; BAD=$((BAD+1)); continue ;;
  esac
  if [ "$st" = "D" ]; then
    GIT_INDEX_FILE="$IDX" git update-index --force-remove -- "$path"
  else
    blob=$(git hash-object -w --path="$path" "$newfile") || { echo "hash-object failed: $path"; BAD=$((BAD+1)); continue; }
    mode=$(git -C "$SCR" ls-files -s -- "$path" | cut -d' ' -f1); [ -n "$mode" ] || mode=100644
    GIT_INDEX_FILE="$IDX" git update-index --add --cacheinfo "$mode,$blob,$path"
  fi
  N=$((N+1))
done < "$LIST"
[ "$BAD" = 0 ] || { echo "stop: $BAD problem(s); nothing committed"; exit 5; }
TREE=$(GIT_INDEX_FILE="$IDX" git write-tree) || exit 7
NEW=$(git commit-tree "$TREE" -p "$OLD" -F "$MSG") || exit 8
echo "OVERLAY COMMIT $NEW ($N paths, $MERGED merged three ways, parent $OLD)"
