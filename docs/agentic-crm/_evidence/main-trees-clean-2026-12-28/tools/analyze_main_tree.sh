#!/bin/bash
# READ-ONLY analysis of a MAIN working tree: "if I merged this whole tree (every commit and every uncommitted / untracked file) into origin/main, would anything change?"
# It snapshots the working tree into a DANGLING commit through a TEMPORARY index (the shared index and the working files are never written), then asks git merge-tree to merge that snapshot with origin/main
# and lists every path where the merge result differs from origin/main. Nothing is checked out, staged, committed on a branch, stashed or deleted.
# usage: bash analyze_main_tree.sh <repo> <out-dir>
REPO="$1"
OUT="$2"
mkdir -p "$OUT"
cd "$REPO" || exit 1
TMPIDX="$OUT/tmp-index"
rm -f "$TMPIDX"
export GIT_INDEX_FILE="$TMPIDX"
git read-tree HEAD || exit 1
git add -A -- . 2>"$OUT/add-warnings.txt"
TREE=$(git write-tree)
unset GIT_INDEX_FILE
SNAP=$(git commit-tree "$TREE" -p HEAD -m "temporary snapshot of the main working tree (dangling, read-only analysis)")
echo "repo: $REPO"
echo "branch: $(git branch --show-current)   HEAD: $(git rev-parse --short HEAD)   origin/main: $(git rev-parse --short origin/main)"
echo "snapshot commit (dangling): $SNAP   tree: $TREE"
echo "$SNAP" > "$OUT/snapshot-commit.txt"
# 1) uncommitted part only: paths where the snapshot differs from HEAD
git diff --name-status HEAD "$SNAP" > "$OUT/uncommitted-vs-head.txt"
echo "uncommitted paths (snapshot vs HEAD): $(wc -l < "$OUT/uncommitted-vs-head.txt")"
# 2) the merge with origin/main
git merge-tree --write-tree --name-only origin/main "$SNAP" > "$OUT/merge-tree-output.txt" 2>"$OUT/merge-tree-errors.txt"
CODE=$?
MERGED=$(head -1 "$OUT/merge-tree-output.txt")
echo "merge-tree exit code: $CODE (0 = clean merge, 1 = conflicts)   merged tree: $MERGED"
sed -n '2,$p' "$OUT/merge-tree-output.txt" | head -40 > "$OUT/merge-conflicts-head.txt"
echo "conflict / info lines after the tree id: $(sed -n '2,$p' "$OUT/merge-tree-output.txt" | wc -l)"
# 3) what would the merge ADD to origin/main?
git diff --name-status origin/main "$MERGED" > "$OUT/merge-result-vs-origin-main.txt" 2>>"$OUT/merge-tree-errors.txt"
echo "paths where merge result != origin/main: $(wc -l < "$OUT/merge-result-vs-origin-main.txt")"
