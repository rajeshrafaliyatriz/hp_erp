# Tools kept from the 15 Dec 2026 session (the scratchpad of that session is not durable)

## commit_private2.py: commit ONLY the files you name, through a private index

The checkout is shared with other Claude sessions that share one git identity and one index. A plain `git commit` once swept another session's staged line into a
commit of mine (see `00-PROGRESS.md` 14.10 point 7). This script builds the commit from HEAD plus the named files in a temporary index, updates the branch with
`update-ref`, then points the shared index at the same blobs. It never pushes.

    COMMIT_ROOT=C:\Users\MILAN\Downloads\hp_erp python commit_private2.py <message file> [--override path=<file>] [--allow-delete <path>] <file-or-folder> [...]

- `COMMIT_ROOT` picks the repository (`hp_erp` or `g2gv0`; the branches are `Milan-2` and `milan1`).
- It refuses to commit a deletion unless `--allow-delete` names it, and refuses a path outside the named files and folders.
- `--override path=file` commits that file's content for `path` (used to commit "HEAD plus my hunks" of a file other sessions also edit).
- **Before first use edit the line `TMP_INDEX = ...`** to a writable scratch path of the new session; it is the only session-specific value.
- Write the message file with the Write tool (a bash heredoc can collapse backslashes), and end it with the attribution line the harness asks for.
- **Never commit while a mutation run of yours is going on in the background.** The mutation scripts break a file, run the tests and put the file back byte for byte; a commit that reads
  the file in between commits the broken file (this happened once: mutant QR-101, commit `695dec63`, which reached main; `00-PROGRESS.md` 14.15). After every commit run `leak_check.py`.

## leak_check.py: did a mutant leak into a commit?

Read only. For every file the mutation scripts can touch, and everything under the automation folders, it compares the committed blob (`HEAD` and `origin/main`) with the working copy,
which a finished mutation run has restored byte for byte. A `DIFF` is either a later edit (yours or another session's) or a leaked mutant: look at each one with
`git diff --ignore-cr-at-eol -- <file>`. Run it with no mutation run active and after `git fetch` of both repositories (a stale `origin/main` shows false differences).

    python -I leak_check.py

## run_against_head.py: run the safety net against the ORIGINAL code

Used for Stage B step S2: puts the `HEAD` bytes of the old launcher and its factory in place for the length of one PHPUnit run (under the PHPUnit lock), runs the characterisation tests, and
puts your bytes back (SHA-256 checked, in a `finally` and again at exit). It reads `HEAD`, so run it BEFORE the commit of the refactor; afterwards `HEAD` is the new code.

    python run_against_head.py
