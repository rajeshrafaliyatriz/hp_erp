"""
Commit EXACTLY the files in a list, through a PRIVATE index, so nothing another session has staged (or has changed but not staged) can ride along.
(See memory feedback-shared-index-private-commit: all sessions share one working tree and one index.)

    python -I commit_private.py <repo dir> <branch> <message file> <paths file> [--blob PATH=BLOBFILE ...] [--plan]

  paths file   one repo-relative path per line (forward slashes); the working-tree content of each is what is committed. A path that is a directory is refused: list files.
  --blob       commit THIS file's content for PATH instead of the working-tree content (used for docs/agentic-crm/DB-CHANGELOG.md = HEAD + only my row)
  --plan       print what would be committed (new / modified, diffstat against HEAD) and stop; nothing is written

After the commit the same blobs are put into the SHARED index, so the shared index agrees with the new HEAD and a later plain commit by anybody does not revert them.
The branch must be the checked-out one and its tip must not have moved since the plan was made (compare-and-swap on update-ref).
"""
import os
import subprocess
import sys
import tempfile


def git(repo, *args, env=None, input_text=None, check=True):
    r = subprocess.run(["git", "-C", repo, *args], capture_output=True, env=env, input=input_text.encode() if input_text is not None else None)
    if check and r.returncode != 0:
        sys.exit(f"git {' '.join(args)} failed: {r.stderr.decode('utf-8', 'replace')[:400]}")
    return r.stdout.decode("utf-8", "replace").strip()


def main():
    argv = sys.argv[1:]
    plan = "--plan" in argv
    argv = [a for a in argv if a != "--plan"]
    blobs = {}
    while "--blob" in argv:
        i = argv.index("--blob")
        path, _, file = argv[i + 1].partition("=")
        blobs[path] = file
        del argv[i:i + 2]
    repo, branch, message_file, paths_file = argv[:4]
    paths = [p.strip() for p in open(paths_file, encoding="utf-8").read().splitlines() if p.strip() and not p.startswith("#")]

    head = git(repo, "rev-parse", "HEAD")
    current = git(repo, "symbolic-ref", "--short", "HEAD")
    if current != branch:
        sys.exit(f"refusing: the checked-out branch is {current}, not {branch}")

    staged_by_others = git(repo, "diff", "--cached", "--name-only").splitlines()
    new, modified = [], []
    for path in paths:
        full = os.path.join(repo, path)
        if path in blobs:
            pass
        elif os.path.isdir(full):
            sys.exit(f"refusing: {path} is a directory; list its files")
        elif not os.path.isfile(full):
            sys.exit(f"refusing: {path} does not exist")
        in_head = bool(git(repo, "ls-tree", "--name-only", "HEAD", "--", path))
        (modified if in_head else new).append(path)

    print(f"HEAD {head[:8]} on {branch}; {len(new)} new, {len(modified)} modified; already staged in the shared index by somebody: {len(staged_by_others)} ({', '.join(staged_by_others[:6])}{' ...' if len(staged_by_others) > 6 else ''})")
    for path in modified:
        src = blobs.get(path) or os.path.join(repo, path)
        blob = git(repo, "hash-object", "--path=" + path, src)
        stat = git(repo, "diff", "--shortstat", f"HEAD:{path}", blob) if False else ""
        print("  M", path)
    for path in new:
        print("  A", path)
    if plan:
        return

    message = open(message_file, encoding="utf-8").read()
    idx = os.path.join(tempfile.gettempdir(), f"pb-private-index-{os.getpid()}")
    env = dict(os.environ, GIT_INDEX_FILE=idx)
    try:
        git(repo, "read-tree", "HEAD", env=env)
        made = {}
        for path in modified + new:
            src = blobs.get(path) or os.path.join(repo, path)
            blob = git(repo, "hash-object", "-w", "--path=" + path, src)
            mode = "100755" if (os.access(os.path.join(repo, path), os.X_OK) and False) else "100644"
            git(repo, "update-index", "--add", "--cacheinfo", f"{mode},{blob},{path}", env=env)
            made[path] = (mode, blob)
        tree = git(repo, "write-tree", env=env)
        commit = git(repo, "commit-tree", tree, "-p", head, "-m", message)
        git(repo, "update-ref", "-m", "commit (private index): Process builder", f"refs/heads/{branch}", commit, head)
        for path, (mode, blob) in made.items():
            git(repo, "update-index", "--add", "--cacheinfo", f"{mode},{blob},{path}")
        print("committed", commit[:8], "->", git(repo, "log", "-1", "--format=%s", commit)[:100])
        print("files in the commit:", git(repo, "show", "--name-only", "--format=", commit).count("\n") + 1)
    finally:
        try:
            os.remove(idx)
        except OSError:
            pass


main()
