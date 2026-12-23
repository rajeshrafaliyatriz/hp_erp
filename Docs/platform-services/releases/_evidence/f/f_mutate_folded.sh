#!/usr/bin/env bash
# Mutation proofs for the folded rows, the revision and the focus rules. Each mutation is applied to a copy-backed file, the screen tests that guard it are run, the file is restored and its hash checked.
cd /c/Users/MILAN/Downloads/g2gv0 || exit 1
EV=/c/Users/MILAN/Downloads/hp_erp/Docs/platform-services/releases/_evidence/f
FILES="lib/releases/editor.ts components/domain/releases/editor-changes.tsx components/domain/releases/release-editor.tsx components/domain/releases/editor-docs.tsx services/releases/api.ts"
for f in $FILES; do cp $f $EV/f_bak_$(basename $f); done
sha256sum $FILES > $EV/f_hashes_before2.txt
run() { timeout 200 node --import tsx --test --test-force-exit --test-name-pattern="$1" lib/releases/releases-screen.test.tsx 2>&1 | grep -E "^# (pass|fail)" | tr '\n' ' '; echo; }
mutate() { python -I -c "
import sys
p, old, new = sys.argv[1], sys.argv[2], sys.argv[3]
s = open(p, encoding='utf-8', newline='').read()
assert old in s, 'anchor missing: ' + old
open(p, 'w', encoding='utf-8', newline='').write(s.replace(old, new, 1))
" "$@"; }
restore() { cp $EV/f_bak_$(basename $1) $1; }
log() { tee -a $EV/f_mutation-log.txt; }
{
echo "== M6: a change is saved without its detail (the folded text is dropped)"
mutate lib/releases/editor.ts "detail: orNull(line.detail)," "detail: null,"; run "one line each"; restore lib/releases/editor.ts
echo "== M7: a row with an error in its folded part does not open"
mutate components/domain/releases/editor-changes.tsx "if (folded.length > 0) setOpened((now) => new Set([...now, ...folded]))" "void folded"; run "one line each"; restore components/domain/releases/editor-changes.tsx
echo "== M8: a refused save does not move the keyboard to the field that is wrong"
mutate components/domain/releases/release-editor.tsx "    focus('[aria-invalid=\"true\"]')" "    void focus"; run "one line each"; restore components/domain/releases/release-editor.tsx
echo "== M9: a new change is added folded"
mutate components/domain/releases/editor-changes.tsx "    setOpened((now) => new Set(now).add(row.key))
    scope.focus(\`[data-change-key" "    scope.focus(\`[data-change-key"; run "one line each"; restore components/domain/releases/editor-changes.tsx
echo "== M10: a folded row does not say what it holds"
mutate lib/releases/editor.ts "return held.length > 0 ?" "return false && held.length > 0 ?"; run "one line each"; restore lib/releases/editor.ts
echo "== M11: a folded doc is saved without its text"
mutate lib/releases/editor.ts "    body: doc.body," "    body: '',"; run "one line each"; restore lib/releases/editor.ts
echo "== M12: a status change is sent without the revision"
mutate services/releases/api.ts "...(typeof rev === 'number' ? { rev } : {})" "...({})"; run "a status change and the revision|asks before publishing|asks for a reason"; restore services/releases/api.ts
echo "== M13: the editor keeps sending the revision it read, not the one a save was answered with"
mutate components/domain/releases/release-editor.tsx "if (typeof saved.rev === 'number') setAnswered({ id: saved.id, rev: saved.rev })" "void saved"
mutate components/domain/releases/release-editor.tsx "const heldRev = readRev === null ? answeredRev : answeredRev === null ? readRev : Math.max(readRev, answeredRev)" "const heldRev = readRev"; run "a status change and the revision"; restore components/domain/releases/release-editor.tsx
echo "== M14: a 409 on a status change is shown inside the question and the form is reloaded"
mutate components/domain/releases/release-editor.tsx "      if (isConflict(error)) {
        // Somebody else changed" "      if (false) {
        // Somebody else changed"; run "a status change and the revision"; restore components/domain/releases/release-editor.tsx
echo "== M15: a status change throws away what was typed and not saved"
mutate components/domain/releases/release-editor.tsx "    if (isDirty(opened, baseline)) setDraft(opened)" "    setDraft(opened)"; run "a status change and the revision"; restore components/domain/releases/release-editor.tsx
} 2>&1 | log
sha256sum $FILES > $EV/f_hashes_after2.txt
diff $EV/f_hashes_before2.txt $EV/f_hashes_after2.txt && echo "RESTORED: the five files are byte-identical to before the mutations" | log
rm -f $EV/f_bak_* $EV/f_hashes_before2.txt $EV/f_hashes_after2.txt
echo FINISHED | log
