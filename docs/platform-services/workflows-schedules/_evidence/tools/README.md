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
