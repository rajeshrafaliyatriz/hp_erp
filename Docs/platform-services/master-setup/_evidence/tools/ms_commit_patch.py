#!/usr/bin/env python
"""Commit whole files AND chosen parts of shared files through a PRIVATE index (patch based; the sibling of ms_commit_hunks.py, which works by text replacement).

Why: the real index and working tree are shared by every session, and one of MY files can also hold another session's uncommitted lines (a dashboard controller with two hunks of theirs),
or hold the one-line additions of three of my own areas that must land one area at a time (config/master_setup.php, MasterSetupWiringCommand::FLIP_TESTS). A plain `git add <file>` would
commit lines that are not mine or not yet ready. This builds the commit from the COMMITTED text plus only the parts named here; the working tree is never touched.

    python -I ms_commit_patch.py <spec.json> [--dry-run]

spec.json:
{
  "repo": "C:/Users/MILAN/Downloads/hp_erp",
  "branch": "Milan-2",
  "message_file": "C:/.../msg.txt",
  "paths": ["app/New.php", "tests/NewTest.php"],                  # added whole from the working tree (new files, and files that are entirely mine)
  "patches": [
    {"path": "app/Http/Controllers/Api/TalentDashboardController.php", "hunks": [1, 2, 3, 4]},   # keep only these hunks (1-based) of `git diff -U3 -- path`
    {"path": "config/master_setup.php", "keep_lines": ["HiringStagesArea"]}                      # keep only the ADDED lines that contain one of these strings
  ]
}

Docs/ paths are added BY BLOB (hash-object + update-index --cacheinfo): with core.ignorecase=true `git add Docs/...` is rewritten to the `docs/...` spelling of the other folder.
Nothing is pushed. The branch moves with a compare-and-swap, retried up to 3 times if another session commits meanwhile. After the commit the real index entries of exactly the
committed paths are refreshed (a partly committed file then shows as modified, which is true).
"""
import json
import os
import subprocess
import sys
import tempfile


def run(repo, args, env=None, data=None):
    proc = subprocess.run(["git", "-C", repo, *args], capture_output=True, env=env, input=data)
    return proc.returncode, proc.stdout, proc.stderr.decode("utf-8", "replace")


def split_diff(raw):
    """(header bytes, [hunk bytes ...]); every hunk starts with the line `@@`."""
    lines = raw.splitlines(keepends=True)
    first = next((i for i, l in enumerate(lines) if l.startswith(b"@@")), None)
    if first is None:
        return b"".join(lines), []
    header = b"".join(lines[:first])
    hunks, cur = [], []
    for l in lines[first:]:
        if l.startswith(b"@@") and cur:
            hunks.append(b"".join(cur))
            cur = []
        cur.append(l)
    hunks.append(b"".join(cur))
    return header, hunks


def keep_only_lines(hunk, needles):
    """Keep only the ADDED lines that have one of the needles; None when nothing is left to add.

    A REMOVED line is never taken (it is another session's edit or a move): it becomes plain context, so the committed text keeps it. Without that, a changelog row another session
    had moved or edited would be deleted by my commit."""
    out, changed = [], False
    for l in hunk.splitlines(keepends=True):
        if l.startswith(b"+") and not l.startswith(b"+++"):
            if any(n.encode() in l for n in needles):
                out.append(l)
                changed = True
            continue
        if l.startswith(b"-") and not l.startswith(b"---"):
            out.append(b" " + l[1:])
            continue
        out.append(l)
    return b"".join(out) if changed else None


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return 2
    spec = json.load(open(sys.argv[1], encoding="utf-8"))
    dry = "--dry-run" in sys.argv
    repo, branch, message = spec["repo"], spec["branch"], spec["message_file"]
    if not os.path.isfile(message) or os.path.getsize(message) == 0:
        print("message file missing or empty:", message)
        return 2
    code, out, err = run(repo, ["rev-parse", "--abbrev-ref", "HEAD"])
    if out.decode().strip() != branch:
        print("not on", branch, "(on %s): stop" % out.decode().strip())
        return 2

    touched = list(spec.get("paths", [])) + [p["path"] for p in spec.get("patches", [])]

    for attempt in range(1, 4):
        code, out, err = run(repo, ["rev-parse", "refs/heads/" + branch])
        old = out.decode().strip()
        idx = os.path.join(tempfile.gettempdir(), "ms_patch_index_%d" % os.getpid())
        if os.path.exists(idx):
            os.remove(idx)
        env = dict(os.environ, GIT_INDEX_FILE=idx)

        code, _, err = run(repo, ["read-tree", old], env)
        if code:
            print("read-tree failed", err)
            return 3

        for p in spec.get("paths", []):
            if p.startswith("Docs/"):
                code, sha, err = run(repo, ["hash-object", "-w", "--", p])
                if code:
                    print("hash-object failed", p, err)
                    return 4
                code, _, err = run(repo, ["update-index", "--add", "--cacheinfo", "100644,%s,%s" % (sha.decode().strip(), p)], env)
            else:
                code, _, err = run(repo, ["add", "--", p], env)
            if code:
                print("add failed:", p, err)
                return 4

        for item in spec.get("patches", []):
            path = item["path"]
            code, raw, err = run(repo, ["diff", "--no-color", "--no-ext-diff", "-U3", "--", path])
            if code or not raw:
                print("no working-tree change to commit in", path, err)
                return 5
            header, hunks = split_diff(raw)
            chosen = []
            if "hunks" in item:
                for n in item["hunks"]:
                    if n < 1 or n > len(hunks):
                        print("%s has %d hunks, not %d" % (path, len(hunks), n))
                        return 5
                    chosen.append(hunks[n - 1])
            else:
                for h in hunks:
                    kept = keep_only_lines(h, item["keep_lines"])
                    if kept is not None:
                        chosen.append(kept)
            if not chosen:
                print("nothing selected in", path)
                return 5
            code, _, err = run(repo, ["apply", "--cached", "--recount", "--whitespace=nowarn", "-"], env, header + b"".join(chosen))
            if code:
                print("apply failed for", path, err)
                return 5

        code, names, _ = run(repo, ["diff", "--cached", "--name-status", old], env)
        print(names.decode())
        if dry:
            code, stat, _ = run(repo, ["diff", "--cached", "--stat", old], env)
            print(stat.decode())
            print("DRY RUN: nothing committed")
            return 0
        code, tree, err = run(repo, ["write-tree"], env)
        if code:
            print("write-tree failed", err)
            return 6
        code, new, err = run(repo, ["commit-tree", tree.decode().strip(), "-p", old, "-F", message], env)
        if code:
            print("commit-tree failed", err)
            return 7
        new = new.decode().strip()
        code, _, err = run(repo, ["update-ref", "refs/heads/" + branch, new, old])
        if code == 0:
            code, ls, _ = run(repo, ["ls-files", "-s", "--", *touched], env)
            run(repo, ["update-index", "--index-info"], None, ls)
            print("committed", new, "parent", old)
            return 0
        print("HEAD moved, retry", err)
    return 9


if __name__ == "__main__":
    sys.exit(main())
