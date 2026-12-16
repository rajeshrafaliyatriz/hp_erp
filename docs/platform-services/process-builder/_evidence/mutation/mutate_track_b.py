"""
The lead's OWN mutation proof of Track B (the API, the rights, the library and the legacy migration), 15 Dec 2026. These mutants were chosen by the lead after reading the final
code; none of them is one of the agent's own.

For each: break ONE protecting thing, run Track B's tests, require that at least one FAILS (and record which), restore the file. The shared PHPUnit lock
(D:/g2g-wpa1-work/phpunit.lock) is taken ONCE for the whole run and released at the end; the lock directory is touched before every mutant so the 20 minute stale-lock rule of
phpunit-lock.sh can never fire on a long sweep; the originals are written back in a `finally`, and a byte-for-byte comparison is part of the result. Nothing is ever stopped from
outside (a TaskStop on a process that holds the lock makes every session wait 20 minutes).

    python -I mutate_track_b.py        (about 6 minutes; set PB_SUFFIX to keep an earlier result file, PB_ONLY=15,17 to run only some)

A mutant that no test catches is a finding about the tests, not about this script: it is listed as MISSED with the snippet, and the summary says so.
"""
import json
import os
import re
import subprocess
import sys
import time

ROOT = "C:/Users/MILAN/Downloads/hp_erp"
LOCK = "D:/g2g-wpa1-work/phpunit.lock"
DOM = f"{ROOT}/app/Domain/Process"
CTL = f"{ROOT}/app/Http/Controllers/Platform/ProcessBuilder"
USERCTL = f"{ROOT}/app/Http/Controllers/user"
# Track B's own test classes. OldDoorsTest / OldRoutesTest belong to Track D and are being written while this runs, so they are left out: a half-written test must not
# decide whether a mutant of B's code is caught.
FILTER = "/(ApiAuthorityTest|ApiDefinitionTest|ApiEngineTest|ApiRunTest|CatalogTest|GroupsTemplatesTest|GroupsTest|ImportTest|LegacyMigrationTest|RouteGateTest|TenantTest|TemplateParityTest|AccessFlagTest)/"

MUTANTS = [
    ("a person of ANOTHER organisation passes 'is an active member' when a step is given to somebody (tenant filter removed from the people check of Publish and validation)",
     f"{DOM}/Library/ProcessQuery.php",
     "$members = $wanted === [] ? [] : DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')",
     "$members = $wanted === [] ? [] : DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')"),
    ("a role that does not exist in the organisation is accepted for a step (PB-13 returns: a step nobody can take)",
     f"{DOM}/Library/ProcessQuery.php",
     "if (! isset($roles[(string) $step['assignee_value']])) {", "if (false) {"),
    ("anybody may start a process that only builders may start (start policy never asked in the start route)",
     f"{CTL}/RunController.php",
     "if (($refusal = $this->authority->startRefusal($actor, $process)) !== null) {", "if (false) {"),
    ("completing a step for somebody else needs no reason",
     f"{CTL}/RunController.php",
     "if ($who === 'override' && $reason === '') {", "if (false) {"),
    ("a step can be handed to a person of ANOTHER organisation (tenant filter removed from the reassign check)",
     f"{CTL}/RunController.php",
     "DB::table('tbluser')->where('id', $user)->where('sub_institute_id', $actor->tenantId)->where('status', 1)->whereNull('deleted_at')->exists();",
     "DB::table('tbluser')->where('id', $user)->where('status', 1)->whereNull('deleted_at')->exists();"),
    ("a holder of View on any module row may add, change and remove ORGANISATION-wide processes (the verb test on the organisation place is dropped)",
     f"{DOM}/Authority/ProcessScopeAuthority.php",
     "'organization' => $verb === 'view' && $this->anyView($actor),", "'organization' => $this->anyView($actor),"),
    ("a person without the role a step names can take it (role test dropped from claim)",
     f"{DOM}/Authority/ProcessScopeAuthority.php",
     "if ($required !== '' && $actor->role !== $required) {", "if (false) {"),
    ("anybody who can open a run may cancel it and hand its steps over (managesRun is always true)",
     f"{DOM}/Authority/ProcessScopeAuthority.php",
     "return (int) $run->started_by === $actor->userId || $this->overrides($actor, $run);", "return true;"),
    ("a holder of a module row only sees DEPARTMENT processes too (the department clause is always on)",
     f"{DOM}/Authority/ProcessVisibility.php",
     "if ($departments) {", "if (true) {"),
    ("another organisation's processes are visible (tenant filter removed from the definition visibility rule)",
     f"{DOM}/Authority/ProcessVisibility.php",
     "        $q->where(\"$alias.sub_institute_id\", $actor->tenantId);\n        if ($notDeleted) {", "        if ($notDeleted) {"),
    ("'my runs' lists every run that has ANY assigned step, not only the ones that are the person's",
     f"{DOM}/Authority/ProcessVisibility.php",
     "->whereColumn('mine_rs.run_id', \"$alias.id\")->where('mine_rs.assignee_user_id', $actor->userId);", "->whereColumn('mine_rs.run_id', \"$alias.id\")->whereNotNull('mine_rs.assignee_user_id');"),
    ("a group made by an organisation can collide with a system group key (the u_ prefix is dropped)",
     f"{DOM}/Library/GroupRepository.php",
     "$key = 'u_' . $slug . ($n > 1 ? '_' . $n : '');", "$key = $slug . ($n > 1 ? '_' . $n : '');"),
    ("a module's sub-modules are read with the OLD wrong tenant rule (NULL or my id): Support and half of CRM lose their children (PB-31 returns)",
     f"{DOM}/Scope/ScopeCatalog.php",
     "$children = tblmenumaster_g2gModel::visibleToTenant($tenant)\n            ->whereIn('parent_id',",
     "$children = tblmenumaster_g2gModel::query()->where(fn ($q) => $q->whereNull('sub_institute_id')->orWhere('sub_institute_id', (string) $tenant))\n            ->whereIn('parent_id',"),
    ("rolling the legacy migration back deletes EVERY process-step link of the organisation, including links of runs people started themselves",
     f"{DOM}/Legacy/LegacyMigrator.php",
     "$removed['task_links'] = DB::table('task_links')->where('sub_institute_id', $tenant)->where('source_type', self::SOURCE_TYPE)->where('created_by', self::LINK_MARKER)->delete();",
     "$removed['task_links'] = DB::table('task_links')->where('sub_institute_id', $tenant)->where('source_type', self::SOURCE_TYPE)->delete();"),
    ("an unknown 'who may start it' value is stored (validation dropped)",
     f"{DOM}/Library/ProcessStore.php",
     "if (! in_array($in['start_policy'], ['everyone', 'builders'], true)) {", "if (false) {"),
    ("'Department Head' written in a module or organisation process becomes 'the head of that department' (which does not exist there)",
     f"{DOM}/Import/ListImporter.php",
     "if ($key === 'department_head' && $scopeType === 'department') {", "if ($key === 'department_head') {"),
    # ---- added after the first sweep, for what the lead added to Track B's code (a rollback guard, the facts every definition event carries) and for the test gap mutant 15 showed
    ("a rollback removes the processes under a run somebody started from them after the migration (the guard never fires)",
     f"{DOM}/Legacy/LegacyMigrator.php",
     "if ($started > 0) {", "if (false) {"),
    ("an event about a process no longer says which process or what it was called (facts dropped from the definition events)",
     f"{DOM}/Library/ProcessStore.php",
     "            $payload += ['process_id' => $processId, 'process_name' => (string) ($payload['name'] ?? DB::table('department_processes')->where('id', $processId)->value('name'))];\n", ""),
    ("an event about a migrated process no longer says which process or what it was called (facts dropped from the migration's events)",
     f"{DOM}/Legacy/LegacyMigrator.php",
     "            $payload += ['process_id' => $processId, 'process_name' => (string) ($payload['name'] ?? '')];\n", ""),
    # ---- round 3: PB-34 (the launcher's access answer carries the Process builder's own row)
    ("the launcher's access answer never says that a person holds the Process builder's own row (PB-34 back: a holder of that row alone never finds the tile)",
     f"{USERCTL}/tblmenumasterG2gController.php",
     "'process_builder' => $this->linkGranted('/platform-services/add-process', $profileId, $tenant),", "'process_builder' => false,"),
]


def foreign_mutants():
    """Another sweep's marker in the shared tree: while one is there, the results of this sweep are contaminated and must not be trusted."""
    hits = []
    for base in ("app", "routes", "config"):
        for root, _dirs, files in os.walk(f"{ROOT}/{base}"):
            for name in files:
                if name.endswith(".php"):
                    try:
                        if "MUTANT" in open(os.path.join(root, name), encoding="utf-8", errors="replace").read():
                            hits.append(os.path.join(root, name).replace(ROOT + "/", ""))
                    except OSError:
                        pass
    return hits


def acquire():
    for _ in range(720):
        try:
            os.mkdir(LOCK)
            return
        except FileExistsError:
            try:
                if time.time() - os.path.getmtime(LOCK) > 20 * 60:
                    os.rmdir(LOCK)
            except OSError:
                pass
            time.sleep(5)
    raise SystemExit("could not get the PHPUnit lock")


def touch_lock():
    try:
        os.utime(LOCK, None)
    except OSError:
        pass


def run(stop_early):
    args = ["C:/xampp/php/php", "vendor/phpunit/phpunit/phpunit", "--colors=never", "--no-progress", "--filter", FILTER]
    if stop_early:
        args.append("--stop-on-defect")
    args.append("tests/Feature/ProcessBuilder")
    p = subprocess.run(args, cwd=ROOT, capture_output=True, text=True, timeout=1500)
    out = (p.stdout or "") + (p.stderr or "")
    ok = re.search(r"OK \((\d+) tests?, (\d+) assertions?\)", out)
    summary = re.search(r"Tests: (\d+), Assertions: (\d+)(?:, Errors: (\d+))?(?:, Failures: (\d+))?", out)
    failing = [m.group(1).strip() for m in re.finditer(r"^\d+\) (\S+)", out, re.M)][:4]
    return p.returncode, (ok.group(0) if ok else (summary.group(0) if summary else out.strip().splitlines()[-1][:160] if out.strip() else "")), failing


def main():
    files = sorted({m[1] for m in MUTANTS})
    results = []
    originals = {}
    acquire()
    try:
        for _ in range(40):                      # up to ~7 minutes for somebody else's mutants to be restored
            if not foreign_mutants():
                break
            touch_lock()
            time.sleep(10)
        else:
            raise SystemExit("another sweep's MUTANT markers are still in the tree: " + str(foreign_mutants()))
        originals = {f: open(f, "rb").read() for f in files}      # read only once the lock is ours: nobody else is running against these files
        started = time.time()
        rc, tail, failing = run(False)
        results.append({"mutant": "BASELINE (no mutation)", "rc": rc, "output": tail, "seconds": round(time.time() - started)})
        print("BASELINE", rc, tail, f"({results[-1]['seconds']} s)", flush=True)
        if rc != 0:
            raise SystemExit("baseline is not green: " + tail + " " + str(failing))
        only = {int(n) for n in os.environ.get("PB_ONLY", "").split(",") if n.strip()}   # e.g. PB_ONLY=15,17 to re-run just those
        for number, (name, path, old, new) in enumerate(MUTANTS, start=1):
            if only and number not in only:
                continue
            touch_lock()
            text = originals[path].decode("utf-8")
            if text.count(old) != 1:
                results.append({"number": number, "mutant": name, "error": f"the snippet to break was found {text.count(old)} times, not once"})
                print("ERROR  - snippet not found exactly once:", name, flush=True)
                continue
            started = time.time()
            try:
                open(path, "wb").write(text.replace(old, new).encode("utf-8"))
                rc, tail, failing = run(True)
                clean = not foreign_mutants()
                results.append({"number": number, "mutant": name, "file": os.path.basename(path), "caught": rc != 0, "tree_clean_of_other_mutants": clean, "output": tail,
                                "first_failing": failing, "seconds": round(time.time() - started)})
            finally:
                open(path, "wb").write(originals[path])
            print(("CAUGHT " if results[-1].get("caught") else "MISSED ") + ("" if results[-1].get("tree_clean_of_other_mutants", True) else "(CONTAMINATED by another sweep) ") + f"{number}/{len(MUTANTS)} -",
                  name[:90], results[-1].get("first_failing"), f"({results[-1]['seconds']} s)", flush=True)
    finally:
        for f, data in originals.items():
            open(f, "wb").write(data)
        try:
            os.rmdir(LOCK)
        except OSError:
            pass
    restored = bool(originals) and all(open(f, "rb").read() == data for f, data in originals.items())
    mutants = [r for r in results if "caught" in r]
    summary = {"mutants": len(mutants), "caught": sum(1 for r in mutants if r["caught"]), "errors": sum(1 for r in results if "error" in r), "files_restored_byte_for_byte": restored, "results": results}
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "track-b-lead-mutation-result" + os.environ.get("PB_SUFFIX", "") + ".json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "caught", "errors", "files_restored_byte_for_byte")}))
    sys.exit(0 if summary["mutants"] == summary["caught"] and summary["errors"] == 0 and restored else 1)


main()
