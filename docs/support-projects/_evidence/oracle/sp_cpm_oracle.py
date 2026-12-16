"""
Independent date-arithmetic oracle for task dependencies (CONTRACT D6, PROMPT Step 4 "an independent calculator").

Written from the DEFINITIONS in CONTRACT D6 and the standard link semantics (finish-to-start, start-to-start, finish-to-finish, start-to-finish, with a lag in
calendar days), in a different language from the PHP and TypeScript it checks and without reading either. It is independent of that code, not of the rules themselves:
the +1 day of a finish-to-start link and the due-only rule are the documented convention (DependencyController::schedule() and CONTRACT D6).

Usage
    python -I sp_cpm_oracle.py --selftest
    python -I sp_cpm_oracle.py fixture.json            fixture = {"tasks": {"A": {"start": "2026-12-14", "due": "2026-12-17"}, ...},
                                                                  "edges": [{"pred": "A", "succ": "B", "type": "FS", "lag": 0}, ...]}
    prints one JSON object per edge: {"edge", "target", "implied", "current", "state", "reason", "proposed_move"}.

State of an edge (computed from the CURRENT dates, every time):
    FS  implied successor START = predecessor due + lag + 1 day        SS  successor START >= predecessor start + lag
    FF  implied successor DUE   = predecessor due + lag                SF  successor DUE   >= predecessor start + lag
    ok          the dates needed are all known and the successor is not earlier than implied
    violated    the successor's known date is earlier than implied; and, for a successor with NO start on an FS or SS link, its due date is before the predecessor's
                (the plain contradiction of CONTRACT D6: 19 of 22 real edges have equal due dates and no starts, and those are NOT violated)
    incomplete  a date the rule needs is missing and no plain contradiction exists (shown as "dates incomplete", never as a violation)
Move dependents (rule R-MD, what a "Move dependents" preview proposes; never applied silently):
    the successor moves LATER only, never earlier. If it has start and due, both shift by the same number of days (duration kept), so that its target field equals
    implied. If it has only a due date, the due date becomes implied (FS/SS: implied is a START, so due = max(due, implied); FF/SF: due = implied).
"""
import json
import sys
from datetime import date, timedelta


def d(s):
    return date.fromisoformat(s) if s else None


def iso(x):
    return x.isoformat() if x else None


def implied(edge, p, s):
    """(target_field, implied_date or None) for one edge, from the predecessor p."""
    t = edge["type"].upper()
    lag = int(edge.get("lag", 0))
    if t == "FS":
        base = d(p.get("due"))
        return "start", (base + timedelta(days=lag + 1)) if base else None
    if t == "SS":
        base = d(p.get("start"))
        return "start", (base + timedelta(days=lag)) if base else None
    if t == "FF":
        base = d(p.get("due"))
        return "due", (base + timedelta(days=lag)) if base else None
    if t == "SF":
        base = d(p.get("start"))
        return "due", (base + timedelta(days=lag)) if base else None
    raise ValueError("unknown link type " + t)


def evaluate(edge, tasks):
    p, s = tasks[edge["pred"]], tasks[edge["succ"]]
    target, imp = implied(edge, p, s)
    cur = d(s.get(target))
    out = {"edge": f'{edge["pred"]}-{edge["type"].upper()}{int(edge.get("lag", 0)):+d}->{edge["succ"]}', "target": target, "implied": iso(imp), "current": iso(cur),
           "state": None, "reason": None, "proposed_move": None}
    if imp is None:
        out.update(state="incomplete", reason="the predecessor lacks the date this link measures from")
        return out
    if cur is not None:
        if cur < imp:
            out.update(state="violated", reason=f"successor {target} {iso(cur)} is before {iso(imp)}")
        else:
            out.update(state="ok")
    else:
        # the successor has no date on the target field
        sdue, pdue = d(s.get("due")), d(p.get("due"))
        if target == "start" and sdue is not None and pdue is not None and sdue < pdue:
            out.update(state="violated", reason="successor is due before its predecessor is due")
        else:
            out.update(state="incomplete", reason=f"the successor has no {target} date yet")
    if out["state"] == "violated":
        out["proposed_move"] = propose(edge, tasks, imp, target)
    return out


def propose(edge, tasks, imp, target):
    s = tasks[edge["succ"]]
    start, due = d(s.get("start")), d(s.get("due"))
    if target == "start" and start is not None:
        delta = (imp - start).days
        return {"start": iso(start + timedelta(days=delta)), "due": iso(due + timedelta(days=delta)) if due else None}
    if target == "due" and due is not None:
        delta = (imp - due).days
        return {"start": iso(start + timedelta(days=delta)) if start else None, "due": iso(due + timedelta(days=delta))}
    # due-only successor on a start-measured link
    if due is not None:
        return {"start": None, "due": iso(max(due, imp))}
    return None


def run(fixture):
    return [evaluate(e, fixture["tasks"]) for e in fixture["edges"]]


def selftest():
    T = lambda **kw: kw
    cases = []

    def case(name, tasks, edge, state, implied_date=None, move=None):
        cases.append((name, {"tasks": tasks, "edges": [edge]}, state, implied_date, move))

    # finish-to-start: starts the day AFTER the predecessor finishes
    case("FS ok", {"A": T(start="2026-12-14", due="2026-12-17"), "B": T(start="2026-12-18", due="2026-12-22")}, dict(pred="A", succ="B", type="FS", lag=0), "ok", "2026-12-18")
    case("FS same day is out of order", {"A": T(start="2026-12-14", due="2026-12-17"), "B": T(start="2026-12-17", due="2026-12-22")}, dict(pred="A", succ="B", type="FS", lag=0), "violated", "2026-12-18",
         {"start": "2026-12-18", "due": "2026-12-23"})
    case("FS lag 2", {"A": T(start="2026-12-14", due="2026-12-17"), "B": T(start="2026-12-19", due="2026-12-22")}, dict(pred="A", succ="B", type="FS", lag=2), "violated", "2026-12-20",
         {"start": "2026-12-20", "due": "2026-12-23"})
    case("FS negative lag (lead)", {"A": T(start="2026-12-14", due="2026-12-17"), "B": T(start="2026-12-16", due="2026-12-20")}, dict(pred="A", succ="B", type="FS", lag=-2), "ok", "2026-12-16")
    # start-to-start, finish-to-finish, start-to-finish
    case("SS ok", {"A": T(start="2026-12-14", due="2026-12-17"), "B": T(start="2026-12-14", due="2026-12-20")}, dict(pred="A", succ="B", type="SS", lag=0), "ok", "2026-12-14")
    case("SS violated", {"A": T(start="2026-12-14", due="2026-12-17"), "B": T(start="2026-12-12", due="2026-12-20")}, dict(pred="A", succ="B", type="SS", lag=0), "violated", "2026-12-14",
         {"start": "2026-12-14", "due": "2026-12-22"})
    case("FF violated", {"A": T(start="2026-12-14", due="2026-12-17"), "B": T(start="2026-12-15", due="2026-12-16")}, dict(pred="A", succ="B", type="FF", lag=0), "violated", "2026-12-17",
         {"start": "2026-12-16", "due": "2026-12-17"})
    case("SF ok", {"A": T(start="2026-12-14", due="2026-12-17"), "B": T(start="2026-12-10", due="2026-12-15")}, dict(pred="A", succ="B", type="SF", lag=0), "ok", "2026-12-14")
    # the due-only world of the real data (19 of 22 live FS edges)
    case("due-only same day is incomplete, not violated", {"A": T(due="2026-08-27"), "B": T(due="2026-08-27")}, dict(pred="A", succ="B", type="FS", lag=0), "incomplete", "2026-08-28")
    case("due-only successor due before predecessor due is violated", {"A": T(due="2026-09-02"), "B": T(due="2026-08-27")}, dict(pred="A", succ="B", type="FS", lag=0), "violated", "2026-09-03",
         {"start": None, "due": "2026-09-03"})
    case("due-only successor later is incomplete", {"A": T(due="2026-08-27"), "B": T(due="2026-09-05")}, dict(pred="A", succ="B", type="FS", lag=0), "incomplete", "2026-08-28")
    case("predecessor undated is incomplete", {"A": T(), "B": T(start="2026-12-18", due="2026-12-20")}, dict(pred="A", succ="B", type="FS", lag=0), "incomplete", None)
    case("SS with only due dates is incomplete", {"A": T(due="2026-12-17"), "B": T(due="2026-12-20")}, dict(pred="A", succ="B", type="SS", lag=0), "incomplete", None)
    case("month and year boundary", {"A": T(start="2026-12-29", due="2026-12-31"), "B": T(start="2027-01-01", due="2027-01-04")}, dict(pred="A", succ="B", type="FS", lag=0), "ok", "2027-01-01")
    case("leap day", {"A": T(start="2028-02-27", due="2028-02-28"), "B": T(start="2028-02-28", due="2028-03-01")}, dict(pred="A", succ="B", type="FS", lag=0), "violated", "2028-02-29",
         {"start": "2028-02-29", "due": "2028-03-02"})
    failed = 0
    for name, fx, state, imp, move in cases:
        r = run(fx)[0]
        ok = r["state"] == state and r["implied"] == imp and (move is None or r["proposed_move"] == move)
        failed += 0 if ok else 1
        print(("PASS " if ok else "FAIL ") + name + ("" if ok else f"  got {r}"))
    print(f"{len(cases) - failed} of {len(cases)} self-tests pass")
    return failed


if __name__ == "__main__":
    if len(sys.argv) > 1 and sys.argv[1] == "--selftest":
        sys.exit(1 if selftest() else 0)
    if len(sys.argv) > 1:
        for row in run(json.load(open(sys.argv[1], encoding="utf-8"))):
            print(json.dumps(row))
    else:
        print(__doc__)
