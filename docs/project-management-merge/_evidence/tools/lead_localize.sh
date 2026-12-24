#!/usr/bin/env bash
# Record a scratch result on the LOCAL branch and make the shared working tree + shared index agree for OUR paths only, keeping other sessions' uncommitted edits (three-way merge).
#   lead_localize.sh <repo> <local branch> <scratch dir> <scratch baseline> <name-status file> <message file>
set -u
REPO="$1"; BR="$2"; SCR="$3"; BASELINE="$4"; LIST="$5"; MSG="$6"
S="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/ceaa92b9-aba9-48bf-a5cc-639e24d7fc29/scratchpad"
TMPD="$S/lead_localize_tmp_$(basename "$REPO")"; mkdir -p "$TMPD"
cd "$REPO" || exit 1
[ "$(git rev-parse --abbrev-ref HEAD)" = "$BR" ] || { echo "not on $BR"; exit 2; }
OLD=$(git rev-parse "refs/heads/$BR")
OUT=$(bash "$S/lead_overlay.sh" "$REPO" "refs/heads/$BR" "$SCR" "$BASELINE" "$LIST" "$MSG" 2>&1); echo "$OUT" | tail -8
NEW=$(echo "$OUT" | grep -o "OVERLAY COMMIT [0-9a-f]*" | awk '{print $3}'); [ -n "$NEW" ] || { echo "no overlay commit: stop"; exit 3; }
TAB=$(printf '\t'); DIRTY=0; CONFLICT=0
while IFS="$TAB" read -r st path; do
  st=${st%$'\r'}; path=${path%$'\r'}; [ -n "${path:-}" ] || continue
  old_blob=$(git rev-parse -q --verify "$OLD:$path" 2>/dev/null || true)
  new_blob=$(git rev-parse -q --verify "$NEW:$path" 2>/dev/null || true)
  if [ "$st" = "D" ]; then
    if [ -e "$path" ]; then
      wt=$(git hash-object --path="$path" "$path")
      if [ "$wt" = "$old_blob" ]; then rm -f -- "$path"; else echo "LEFT (edited by someone else): $path"; DIRTY=$((DIRTY+1)); fi
    fi
    continue
  fi
  if [ ! -e "$path" ]; then
    mkdir -p "$(dirname "$path")"; git cat-file --filters "$NEW:$path" > "$path"
  else
    wt=$(git hash-object --path="$path" "$path")
    if [ "$wt" = "$old_blob" ]; then
      git cat-file --filters "$NEW:$path" > "$path"
    elif [ "$wt" = "$new_blob" ]; then
      :   # already the new content
    else
      git cat-file --filters "$OLD:$path" > "$TMPD/base.txt"; git cat-file --filters "$NEW:$path" > "$TMPD/theirs.txt"; cp "$path" "$TMPD/ours.txt"
      # line endings: the working file may be CRLF while git hands out LF: bring base and theirs to the working file convention before the merge
      CRC=$(printf '\r')
      if grep -q "$CRC" "$TMPD/ours.txt"; then sed -i "s/${CRC}\$//; s/\$/${CRC}/" "$TMPD/base.txt" "$TMPD/theirs.txt"; fi
      if git merge-file -p "$TMPD/ours.txt" "$TMPD/base.txt" "$TMPD/theirs.txt" > "$TMPD/merged.txt"; then
        cp "$TMPD/merged.txt" "$path"; echo "kept the other session's edits and merged: $path"; DIRTY=$((DIRTY+1))
      else
        echo "CONFLICT in working tree (left untouched): $path"; CONFLICT=$((CONFLICT+1)); continue
      fi
    fi
  fi
done < "$LIST"
[ "$CONFLICT" = 0 ] || { echo "stop: $CONFLICT conflict(s); the local branch is NOT moved"; exit 6; }
git update-ref "refs/heads/$BR" "$NEW" "$OLD" || { echo "local ref moved: working tree already synced, redo the commit by hand"; exit 7; }
while IFS="$TAB" read -r st path; do
  st=${st%$'\r'}; path=${path%$'\r'}; [ -n "${path:-}" ] || continue
  if [ "$st" = "D" ]; then git update-index --force-remove -- "$path"
  else
    mode=$(git ls-tree "$NEW" -- "$path" | cut -d' ' -f1); blob=$(git rev-parse "$NEW:$path")
    git update-index --add --cacheinfo "$mode,$blob,$path"
  fi
done < "$LIST"
echo "LOCALIZED $NEW on $BR (parent $OLD); $DIRTY file(s) had someone else's edits"
