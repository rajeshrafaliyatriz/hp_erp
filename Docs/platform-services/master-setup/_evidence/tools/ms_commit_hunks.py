#!/usr/bin/env python
"""Commit ONLY MY hunks of files that other sessions also have uncommitted edits in, plus whole new files, through a PRIVATE index.

Why: the real index and working tree are shared by every session. A plain `git add <file>` of a shared file (registry.ts, icons.tsx, the launcher, TenantProvisioner ...) would commit
another session's half-finished lines under my name. This builds, for each shared file, the COMMITTED text with only my replacements applied, stores that as a blob, and commits it;
the working tree is never touched, and the other session's lines stay uncommitted in the working copy for them to commit.

    python -I ms_commit_hunks.py <spec.json> [--dry-run]

spec.json:
{
  "repo": "C:/Users/MILAN/Downloads/g2gv0",
  "branch": "milan1",
  "message_file": "C:/.../msg.txt",              # first line = subject; end with the attribution line
  "paths": ["new/file.ts", "new/dir"],            # added whole from the working tree (new files and folders that are entirely mine)
  "edits": [ { "path": "lib/platform/icons.tsx",
               "replacements": [ { "old": "<text exactly as COMMITTED, occurs once>", "new": "<text with my change>" } ] } ]
}

Each `old` must occur EXACTLY ONCE in the committed file or nothing is committed. If the committed file uses CRLF, `old` / `new` are converted to CRLF automatically.
Nothing is pushed. The branch moves with a compare-and-swap, retried up to 3 times if another session commits meanwhile.
"""
import json
import os
import subprocess
import sys
import tempfile


def run(repo, args, env=None, data=None):
    proc = subprocess.run(["git", "-C", repo, *args], capture_output=True, env=env, input=data)
    return proc.returncode, proc.stdout, proc.stderr.decode("utf-8", "replace")


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return 2
    spec = json.load(open(sys.argv[1], encoding="utf-8"))
    dry = "--dry-run" in sys.argv
    repo, branch = spec["repo"], spec["branch"]
    message = spec["message_file"]
    if not os.path.isfile(message) or os.path.getsize(message) == 0:
        print("message file missing or empty:", message)
        return 2

    code, out, err = run(repo, ["rev-parse", "--abbrev-ref", "HEAD"])
    if out.decode().strip() != branch:
        print("not on", branch, "(on %s): stop" % out.decode().strip())
        return 2

    for attempt in range(1, 4):
        code, out, err = run(repo, ["rev-parse", "refs/heads/" + branch])
        old = out.decode().strip()
        idx = os.path.join(tempfile.gettempdir(), "ms_hunks_index_%d" % os.getpid())
        if os.path.exists(idx):
            os.remove(idx)
        env = dict(os.environ, GIT_INDEX_FILE=idx)

        code, _, err = run(repo, ["read-tree", old], env)
        if code:
            print("read-tree failed", err)
            return 3

        if spec.get("paths"):
            code, _, err = run(repo, ["add", "--", *spec["paths"]], env)
            if code:
                print("add failed:", err)
                return 4

        for edit in spec.get("edits", []):
            path = edit["path"]
            code, blob, err = run(repo, ["show", "%s:%s" % (old, path)])
            if code:
                print("cannot read committed", path, err)
                return 5
            text = blob.decode("utf-8")
            crlf = "\r\n" in text
            for rep in edit["replacements"]:
                o, n = rep["old"], rep["new"]
                if crlf:
                    o, n = o.replace("\r\n", "\n").replace("\n", "\r\n"), n.replace("\r\n", "\n").replace("\n", "\r\n")
                count = text.count(o)
                if count != 1:
                    print("REFUSED: the 'old' text occurs %d times (must be exactly 1) in committed %s:\n%s" % (count, path, o[:200]))
                    return 6
                text = text.replace(o, n)
            code, sha, err = run(repo, ["hash-object", "-w", "--stdin"], data=text.encode("utf-8"))
            if code:
                print("hash-object failed", err)
                return 7
            code, tree, _ = run(repo, ["ls-tree", old, "--", path])
            mode = tree.decode().split()[0] if tree else "100644"
            code, _, err = run(repo, ["update-index", "--cacheinfo", "%s,%s,%s" % (mode, sha.decode().strip(), path)], env)
            if code:
                print("update-index failed", err)
                return 8

        code, changed, _ = run(repo, ["diff", "--cached", "--name-only", old], env)
        names = changed.decode().split()
        if not names:
            print("nothing to commit")
            return 9
        print("\n".join(names))
        if dry:
            print("DRY RUN: nothing committed")
            return 0

        code, tree, err = run(repo, ["write-tree"], env)
        tree = tree.decode().strip()
        code, new, err = run(repo, ["commit-tree", tree, "-p", old, "-F", message])
        new = new.decode().strip()
        if code or not new:
            print("commit-tree failed", err)
            return 10
        code, _, err = run(repo, ["update-ref", "refs/heads/" + branch, new, old])
        if code == 0:
            # keep the shared index in step for exactly the paths I changed, in one call
            code, entries, _ = run(repo, ["ls-files", "-s", "--", *names], env)
            run(repo, ["update-index", "--index-info"], data=entries)
            print("committed %s (%d files, parent %s, attempt %d)" % (new, len(names), old, attempt))
            return 0
        print("HEAD moved during attempt %d; retrying" % attempt)

    print("gave up after 3 attempts: nothing committed")
    return 11


if __name__ == "__main__":
    sys.exit(main())
