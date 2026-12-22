#!/usr/bin/env python3
"""
Independent oracle for App\\Domain\\Automation\\Time\\ScheduleCalculator (Workflows and Schedules, track T1). See README.md.

It makes thousands of random valid schedule rules, works out what each one should produce with python-dateutil's rrule and the IANA data in zoneinfo
(nothing from the PHP code is reused), asks the real PHP classes through oracle_php.php, and compares instant by instant.

    python run_oracle.py [--rules N] [--seed S] [--jobs J] [--php PATH] [--php-timezone ZONE] [--workdir DIR] [--no-save] [--no-mutants]

Read-only: it touches no database and no network. Exit code 0 only when there are no disagreements (LOGIC or TZDATA-DRIFT), the simulated year matches, the two
time-zone databases agree on the zones the rules use, and the oracle catches every deliberately broken copy of the calculator (the mutation check).
"""
from __future__ import annotations

import argparse
import bisect
import datetime as dt
import functools
import importlib.metadata as md
import itertools
import json
import os
import platform
import random
import shutil
import subprocess
import sys
import tempfile
import time
from collections import Counter
from concurrent.futures import ProcessPoolExecutor
from zoneinfo import ZoneInfo

from dateutil.relativedelta import relativedelta
from dateutil.rrule import DAILY, FR, HOURLY, MO, MONTHLY, SA, SU, TH, TU, WE, WEEKLY, YEARLY, rrule

UTC = dt.timezone.utc
HERE = os.path.dirname(os.path.abspath(__file__))
ORACLE_PHP = os.path.join(HERE, "oracle_php.php")

# The zones the contract names, plus UTC. Three have daylight saving (one of them with a 30-minute shift), three do not (one at +05:45).
ZONES = ["Asia/Kolkata", "America/New_York", "Europe/London", "Australia/Lord_Howe", "Asia/Kathmandu", "UTC"]
DST_ZONES = ["America/New_York", "Europe/London", "Australia/Lord_Howe"]
# Zones whose rules changed after the tz database PHP carries (2023.3): where the two databases are EXPECTED to disagree. Informational only.
DRIFT_ZONES = ["America/Asuncion", "Asia/Almaty", "Asia/Qostanay", "America/Scoresbysund", "Antarctica/Vostok", "Asia/Gaza", "Asia/Hebron", "America/Coyhaique"]

WEEKDAYS = ["MO", "TU", "WE", "TH", "FR", "SA", "SU"]
RRULE_DAY = dict(zip(WEEKDAYS, [MO, TU, WE, TH, FR, SA, SU]))
FREQS = ["once", "hourly", "daily", "weekly", "monthly", "yearly"]
LIMITS = {"hourly": 168, "daily": 365, "weekly": 52, "monthly": 120, "yearly": 10}

START_MIN = dt.date(2025, 6, 1)
START_MAX = dt.date(2027, 6, 1)
UNTIL_MAX = dt.date(2028, 12, 31)
DST_LOCAL_TIMES = ["01:30"] * 4 + ["02:00"] * 4 + ["02:30"] * 4 + ["03:00"] * 4 + ["01:00", "01:15", "01:45", "02:15", "02:45", "03:30", "00:30", "23:30", "00:00"]
CRITICAL_TIMES = {"01:30", "02:00", "02:30", "03:00"}


def epoch(y, m, d, hh=0, mm=0, ss=0):
    return int(dt.datetime(y, m, d, hh, mm, ss, tzinfo=UTC).timestamp())


WINDOW_AFTER = epoch(2025, 12, 31, 23, 59, 59)  # exclusive, so 2026-01-01T00:00:00Z is inside the window
WINDOW_TO = epoch(2028, 12, 31, 23, 59, 59)  # inclusive
CAP = 400  # occurrences compared per rule
AFTERS_PER_RULE = 20


def iso(ts):
    return dt.datetime.fromtimestamp(ts, UTC).strftime("%Y-%m-%dT%H:%M:%SZ")


def parse_date(text):
    return dt.date.fromisoformat(text)


# ---------------------------------------------------------------------------------------------------------------------------------------------------
# The independent answer: dateutil.rrule on naive local wall time, converted with zoneinfo using fold=0 (PEP 495)
# ---------------------------------------------------------------------------------------------------------------------------------------------------


def iter_occurrences(rule):
    """Yield (utc_epoch, in_gap, in_overlap) for every occurrence of the rule, ascending, as dateutil + zoneinfo see it."""
    freq = rule["freq"]
    tz = ZoneInfo(rule["tz"])
    sy, sm, sd = map(int, rule["start"].split("-"))
    hh, mm = map(int, rule["time"].split(":"))

    if freq == "once":
        wall = dt.datetime(sy, sm, sd, hh, mm)
        yield from _wall_to_utc(wall, tz)
        return

    if freq == "hourly":
        # Elapsed hours: the anchor is the local start date and time (fold=0), and rrule counts in UTC. `until` is the LOCAL date of each occurrence.
        anchor = dt.datetime(sy, sm, sd, hh, mm, tzinfo=tz, fold=0).astimezone(UTC)
        kw = {"interval": rule["interval"], "dtstart": anchor}
        if rule["count"]:
            kw["count"] = rule["count"]
        until = parse_date(rule["until"]) if rule["until"] else None
        until_bound = int(dt.datetime.combine(until + dt.timedelta(days=2), dt.time(0), tzinfo=UTC).timestamp()) if until else None
        for x in rrule(HOURLY, **kw):
            stamp = int(x.timestamp())
            if until is not None and x.astimezone(tz).date() > until:
                if stamp > until_bound:
                    return
                continue
            yield stamp, False, False
        return

    kw = {"dtstart": dt.datetime(sy, sm, sd, hh, mm), "interval": rule["interval"], "wkst": MO}
    if rule["until"]:
        u = parse_date(rule["until"])
        kw["until"] = dt.datetime(u.year, u.month, u.day, 23, 59, 59)
    if rule["count"]:
        kw["count"] = rule["count"]
    if freq == "daily":
        series = rrule(DAILY, **kw)
    elif freq == "weekly":
        series = rrule(WEEKLY, byweekday=[RRULE_DAY[c] for c in rule["byweekday"]], **kw)
    elif freq == "monthly":
        if rule["bysetpos"] is not None:
            series = rrule(MONTHLY, byweekday=RRULE_DAY[rule["byweekday"][0]], bysetpos=rule["bysetpos"], **kw)
        else:
            series = rrule(MONTHLY, bymonthday=rule["bymonthday"], **kw)
    elif freq == "yearly":
        series = rrule(YEARLY, bymonth=rule["month"], bymonthday=rule["bymonthday"][0], **kw)
    else:
        raise ValueError(freq)
    for wall in series:
        yield from _wall_to_utc(wall, tz)


def _wall_to_utc(wall, tz):
    first = wall.replace(tzinfo=tz, fold=0)
    second = wall.replace(tzinfo=tz, fold=1)
    off_first, off_second = first.utcoffset(), second.utcoffset()
    # fold=0 is the offset BEFORE a gap and the FIRST of a repeated time; the two offsets differ only in a gap (first < second) or an overlap (first > second)
    yield int(first.astimezone(UTC).timestamp()), off_first < off_second, off_first > off_second


TAIL = 5  # occurrences read past the end of the window, so that a rule that repeats every ten years still has the five that upcoming() chains


class Expected:
    """What dateutil says for one rule inside the window, and a little past it."""

    __slots__ = ("occ", "capped", "tail", "exhausted", "gap", "overlap")

    def __init__(self, occ, capped, tail, exhausted, gap, overlap):
        self.occ = occ  # occurrences with WINDOW_AFTER < t <= WINDOW_TO, at most CAP
        self.capped = capped  # the list stopped at CAP, so nothing after its last element is known
        self.tail = tail  # the first TAIL occurrences after WINDOW_TO (only known when not capped)
        self.exhausted = exhausted  # the rule has no occurrence after the tail (it is finished, or never matches); False when the oracle simply stopped reading
        self.gap = gap  # how many of occ have a local time that did not exist
        self.overlap = overlap  # how many have a local time that happened twice

    @property
    def beyond(self):
        """The first occurrence after WINDOW_TO; None = there is none (or it is not known because the list was capped)."""
        return self.tail[0] if self.tail else None


def expected(rule):
    occ, tail, capped, exhausted, gap, overlap = [], [], False, True, 0, 0
    for stamp, in_gap, in_overlap in iter_occurrences(rule):
        if stamp <= WINDOW_AFTER:
            continue
        if stamp > WINDOW_TO:
            tail.append(stamp)
            if len(tail) >= TAIL:
                exhausted = False
                break
            continue
        occ.append(stamp)
        gap += in_gap
        overlap += in_overlap
        if len(occ) >= CAP:
            capped, exhausted = True, False
            break
    return Expected(occ, capped, tail, exhausted, gap, overlap)


def horizon(after):
    """20 years after an instant, as the contract words it (29 February becomes 28 February where the later year has none)."""
    return int((dt.datetime.fromtimestamp(after, UTC) + relativedelta(years=20)).timestamp())


def expected_next(exp, after):
    i = bisect.bisect_right(exp.occ, after)
    candidate = exp.occ[i] if i < len(exp.occ) else exp.beyond
    if candidate is None:
        return None
    return candidate if candidate <= horizon(after) else None


def expected_upcoming(exp, after, n=5):
    """The next n occurrences after an instant, each found the way next() finds it from the one before (nothing more than 20 years on from its predecessor),
    as far as the oracle knows them. Returns (list, complete): when `complete` is False the oracle only knows the first part of PHP's answer."""
    i = bisect.bisect_right(exp.occ, after)
    pool = exp.occ[i:] + exp.tail
    found, previous = [], after
    for candidate in pool:
        if len(found) >= n:
            break
        if candidate > horizon(previous):
            return found, True  # nothing within 20 years of the last one: the chain ends
        found.append(candidate)
        previous = candidate
    if len(found) >= n:
        return found, True
    # the list ran out first: it is the whole answer only when the oracle read to the end of the rule (finished, or never matches) and was not cut short by the cap
    return found, (not exp.capped) and exp.exhausted


def pick_afters(rng, exp):
    """Instants to ask next() about: a mix of random ones and ones hugging occurrences (just before, exactly on, just after), all of which the list can answer."""
    low = WINDOW_AFTER + 1
    high = exp.occ[-1] - 1 if exp.capped else WINDOW_TO  # when capped, only instants before the last known occurrence have a known answer
    if high < low:
        return []
    out = []
    for _ in range(AFTERS_PER_RULE):
        if exp.occ and rng.random() < 0.6:
            t = rng.choice(exp.occ) + rng.choice([-1, 0, 1])
        else:
            t = rng.randint(low, high)
        out.append(min(max(t, low), high))
    return out


# ---------------------------------------------------------------------------------------------------------------------------------------------------
# Rules: random, aimed at the daylight-saving changes, and hand-built edges
# ---------------------------------------------------------------------------------------------------------------------------------------------------


def make_rule(freq, tz, start, time_s, interval=1, byweekday=(), bymonthday=(), bysetpos=None, month=None, until=None, count=None):
    """A rule dictionary in exactly the shape (and order) ScheduleRule::toArray() writes."""
    if freq == "once":
        interval, byweekday, bymonthday, bysetpos, month, until, count = 1, (), (), None, None, None, None
    days = set(bymonthday)
    return {
        "freq": freq,
        "interval": interval,
        "byweekday": [c for c in WEEKDAYS if c in set(byweekday)],
        "bymonthday": sorted(d for d in days if d > 0) + ([-1] if -1 in days else []),
        "bysetpos": bysetpos,
        "month": month,
        "time": time_s,
        "tz": tz,
        "start": start.isoformat(),
        "until": until.isoformat() if until else None,
        "count": count,
    }


def days_in_month(y, m):
    return (dt.date(y + (m == 12), m % 12 + 1, 1) - dt.date(y, m, 1)).days


def random_time(rng):
    if rng.random() < 0.55:
        return f"{rng.randint(0, 23):02d}:{rng.choice([0, 0, 15, 30, 45]):02d}"
    return f"{rng.randint(0, 23):02d}:{rng.randint(0, 59):02d}"


def random_interval(rng, freq):
    high = LIMITS[freq]
    r = rng.random()
    if r < 0.45:
        return rng.randint(1, min(3, high))
    if r < 0.75:
        return rng.randint(1, min(12, high))
    if r < 0.93:
        return rng.randint(1, high)
    return high  # the limit itself


def random_start(rng):
    return START_MIN + dt.timedelta(days=rng.randint(0, (START_MAX - START_MIN).days))


def add_limits(rng, rule, near=None, p_until=0.35, p_count=0.3):
    """Give a rule an `until` and/or a `count` (counted from the first occurrence), as often as the caller wants."""
    if rule["freq"] == "once":
        return rule
    start = parse_date(rule["start"])
    if rng.random() < p_until:
        if near is not None and rng.random() < 0.7:
            until = near + dt.timedelta(days=rng.randint(0, 25))
        else:
            until = start + dt.timedelta(days=rng.choice([rng.randint(0, 60), rng.randint(0, 900)]))
        until = max(start, min(until, UNTIL_MAX))
        rule["until"] = until.isoformat()
    if rng.random() < p_count:
        r = rng.random()
        rule["count"] = rng.randint(1, 30) if r < 0.7 else rng.randint(31, 400) if r < 0.95 else rng.randint(401, 3000)
    return rule


def random_shape(rng, freq, tz, start, time_s):
    """A fully random valid rule of one frequency."""
    interval = 1 if freq == "once" else random_interval(rng, freq)
    if freq in ("once", "hourly", "daily"):
        return make_rule(freq, tz, start, time_s, interval)
    if freq == "weekly":
        return make_rule(freq, tz, start, time_s, interval, byweekday=rng.sample(WEEKDAYS, rng.choice([1, 1, 2, 2, 3, 4, 5, 7])))
    if freq == "monthly":
        if rng.random() < 0.35:
            return make_rule(freq, tz, start, time_s, interval, byweekday=[rng.choice(WEEKDAYS)], bysetpos=rng.choice([1, 2, 3, 4, -1]))
        pool = [1, 2, 3, 5, 10, 15, 20, 25, 28, 29, 30, 31, -1]
        return make_rule(freq, tz, start, time_s, interval, bymonthday=rng.sample(pool, rng.choice([1, 1, 2, 3, 4])))
    month = rng.randint(1, 12)
    day = rng.choice([rng.randint(1, 28)] * 8 + [29, 30, 31, -1])
    return make_rule(freq, tz, start, time_s, interval, month=month, bymonthday=[day])


@functools.lru_cache(maxsize=None)
def dst_change_dates(zone, first=2026, last=2027):
    """Local calendar dates (years first to last) on which the zone's clocks change, found by scanning zoneinfo, never from the PHP side."""
    info = ZoneInfo(zone)
    found = set()
    lo, hi = epoch(first, 1, 1), epoch(last + 1, 1, 1)
    previous = dt.datetime.fromtimestamp(lo, info).utcoffset()
    for t in range(lo + 1800, hi, 1800):
        local = dt.datetime.fromtimestamp(t, info)
        if local.utcoffset() != previous:
            found.add(dt.datetime.fromtimestamp(t - 1800, info).date())  # the wall date just before the change (it differs only for a change at midnight)
            found.add(local.date())  # and just after
            previous = local.utcoffset()
    return sorted(found)


@functools.lru_cache(maxsize=None)
def problem_times(zone, date):
    """'HH:MM' times on a date that do not exist or happen twice in the zone (zoneinfo says so: the two folds give different offsets)."""
    info = ZoneInfo(zone)
    out = []
    for minute in range(24 * 60):
        wall = dt.datetime(date.year, date.month, date.day, minute // 60, minute % 60)
        if wall.replace(tzinfo=info, fold=0).utcoffset() != wall.replace(tzinfo=info, fold=1).utcoffset():
            out.append(f"{minute // 60:02d}:{minute % 60:02d}")
    return out


def aligned_start(rng, target, interval, unit):
    """A start date in [START_MIN, START_MAX] whose period (day, week, month or year) is a multiple of `interval` periods from the target's, or None."""
    for _ in range(80):
        k = rng.randint(0, 400)
        if unit == "day":
            start = target - dt.timedelta(days=k * interval)
        elif unit == "week":
            start = target - dt.timedelta(days=target.weekday() + 7 * interval * k) + dt.timedelta(days=rng.randint(0, 6))
        elif unit == "month":
            start = (target.replace(day=1) - relativedelta(months=k * interval)).replace(day=rng.randint(1, 28))
        else:
            start = dt.date(target.year - k * interval, rng.randint(1, 12), rng.randint(1, 28)) if target.year - k * interval > 1970 else None
        if start is not None and START_MIN <= start <= START_MAX:
            return start
    return None


def dst_rule(rng, zone, targets):
    """A rule whose occurrences are meant to land on one of the zone's clock-change dates, at a time that is missing or repeated that day."""
    freq = rng.choices(FREQS, weights=[8, 12, 22, 22, 22, 14])[0]
    # A once rule and an hourly rule start at (or just before) the change, so they can only aim at changes up to the last allowed start date; the rules that repeat
    # start earlier, keep their pattern, and reach the later changes by themselves.
    target = rng.choice([d for d in targets if d <= START_MAX] if freq in ("once", "hourly") else targets)
    # The local time: often one of the four the brief names, often a minute that is missing or doubled on this very date, otherwise a time near the change.
    problem = problem_times(zone, target)
    pick = rng.random()
    if pick < 0.4:
        time_s = rng.choice(sorted(CRITICAL_TIMES))
    elif pick < 0.8 and problem:
        time_s = rng.choice(problem)
    else:
        time_s = rng.choice(DST_LOCAL_TIMES)
    if freq == "hourly" and rng.random() < 0.4:
        time_s = random_time(rng)
    if freq == "once":
        rule = make_rule("once", zone, target, time_s)
    elif freq == "hourly":
        rule = make_rule("hourly", zone, target - dt.timedelta(days=rng.randint(0, 3)), time_s, rng.choice([1, 1, 2, 3, 4, 6, 8, 12, 24, 36, 48, 72, 168]))
    elif freq == "daily":
        interval = rng.choice([1, 1, 1, 2, 3, 4, 5, 7, 10, 14, 30])
        rule = make_rule("daily", zone, aligned_start(rng, target, interval, "day") or random_start(rng), time_s, interval)
    elif freq == "weekly":
        interval = rng.choice([1, 1, 1, 2, 2, 3, 4, 6])
        days = {WEEKDAYS[target.weekday()]} | set(rng.sample(WEEKDAYS, rng.choice([0, 0, 1, 2])))
        rule = make_rule("weekly", zone, aligned_start(rng, target, interval, "week") or random_start(rng), time_s, interval, byweekday=days)
    elif freq == "monthly":
        interval = rng.choice([1, 1, 1, 2, 3, 4, 6, 12])
        start = aligned_start(rng, target, interval, "month") or random_start(rng)
        nth = (target.day - 1) // 7 + 1
        is_last = target.day + 7 > days_in_month(target.year, target.month)
        positions = ([nth] if nth <= 4 else []) + ([-1] if is_last else [])
        if positions and rng.random() < 0.5:
            rule = make_rule("monthly", zone, start, time_s, interval, byweekday=[WEEKDAYS[target.weekday()]], bysetpos=rng.choice(positions))
        else:
            extra = rng.sample([1, 5, 15, 28, 29, 30, 31, -1], rng.choice([0, 0, 1, 2]))
            rule = make_rule("monthly", zone, start, time_s, interval, bymonthday=set([target.day]) | set(extra))
    else:
        interval = rng.choice([1, 1, 2, 3])
        start = aligned_start(rng, target, interval, "year") or random_start(rng)
        last = target.day == days_in_month(target.year, target.month)
        rule = make_rule("yearly", zone, start, time_s, interval, month=target.month, bymonthday=[-1 if last and rng.random() < 0.3 else target.day])
    return add_limits(rng, rule, near=target, p_until=0.2, p_count=0.12)


def edge_rules():
    """Hand-built (rule, kind) pairs at the corners: limits of every kind, the odd days of the month, a leap day, one-off and one-run rules, and rules that
    match nothing at all."""
    D = dt.date
    edges = []
    for zone in ZONES:
        edges += [
            make_rule("yearly", zone, D(2026, 1, 1), "09:00", month=2, bymonthday=[29]),
            make_rule("yearly", zone, D(2026, 1, 1), "09:00", interval=2, month=2, bymonthday=[29]),
            make_rule("yearly", zone, D(2025, 12, 31), "23:59", month=12, bymonthday=[-1]),
            make_rule("yearly", zone, D(2026, 1, 1), "02:30", interval=10, month=3, bymonthday=[8]),
            make_rule("monthly", zone, D(2026, 1, 31), "09:00", bymonthday=[-1], count=14),
            make_rule("monthly", zone, D(2026, 1, 1), "09:00", bymonthday=[29, 30, 31]),
            make_rule("monthly", zone, D(2026, 1, 1), "09:00", bymonthday=[31, -1]),
            make_rule("monthly", zone, D(2026, 1, 1), "09:00", bymonthday=[31]),
            make_rule("monthly", zone, D(2026, 1, 1), "09:00", interval=2, bymonthday=[1, 15, -1], until=D(2027, 6, 30)),
            make_rule("monthly", zone, D(2026, 1, 1), "01:30", interval=120, bymonthday=[1]),
            make_rule("weekly", zone, D(2026, 12, 23), "09:00", byweekday=WEEKDAYS),
            make_rule("weekly", zone, D(2026, 12, 20), "09:00", interval=2, byweekday=["MO"]),  # a Sunday: the last day of week 0
            make_rule("weekly", zone, D(2026, 3, 1), "02:30", interval=52, byweekday=["SU"]),
            make_rule("weekly", zone, D(2026, 3, 2), "09:00", byweekday=["MO"], until=D(2026, 3, 2)),  # until == the only day
            make_rule("daily", zone, D(2026, 12, 31), "23:59", count=1),
            make_rule("daily", zone, D(2026, 6, 1), "00:00", until=D(2026, 6, 1)),
            make_rule("daily", zone, D(2025, 6, 1), "02:30", interval=365),
            make_rule("hourly", zone, D(2026, 1, 1), "00:00", interval=168, until=D(2026, 12, 31)),
            make_rule("hourly", zone, D(2025, 6, 1), "23:59", interval=1, count=1),
            make_rule("hourly", zone, D(2026, 12, 31), "20:00", interval=1, until=D(2026, 12, 31)),
            make_rule("once", zone, D(2026, 1, 1), "00:00"),
            make_rule("once", zone, D(2028, 12, 31), "23:59"),
            make_rule("once", zone, D(2026, 6, 15), "12:00"),
        ]
    edges = [(rule, "edge") for rule in edges]
    for zone in ("UTC", "America/New_York"):  # rules that match nothing, ever; dateutil needs a couple of hundred ms to be sure, so only two zones
        edges += [(rule, "never-matches") for rule in (
            make_rule("yearly", zone, D(2026, 1, 1), "09:00", month=2, bymonthday=[30]),
            make_rule("yearly", zone, D(2026, 1, 1), "09:00", month=4, bymonthday=[31]),
            make_rule("monthly", zone, D(2026, 2, 15), "09:00", interval=12, bymonthday=[31]),
            make_rule("yearly", zone, D(2026, 1, 1), "09:00", interval=4, month=2, bymonthday=[29]),
        )]
    return edges


def build_rules(rng, total):
    """(rule, kind) pairs: `total` random rules, 45% of them aimed at clock changes, plus the hand-built edges. Every random rule starts in [2025-06-01, 2027-06-01]."""
    control = sorted({d for z in DST_ZONES for d in dst_change_dates(z)})
    targets = {zone: dst_change_dates(zone) if zone in DST_ZONES else control for zone in ZONES}
    rules = []
    for _ in range(total):
        if rng.random() < 0.45:  # aimed at a clock change: three zones in four are ones that have them, the rest are the control group
            zone = rng.choice(DST_ZONES) if rng.random() < 0.75 else rng.choice(ZONES)
            rules.append((dst_rule(rng, zone, targets[zone]), "dst"))
        else:
            zone = rng.choice(ZONES)
            freq = rng.choices(FREQS, weights=[5, 15, 20, 25, 25, 10])[0]
            rule = random_shape(rng, freq, zone, random_start(rng), random_time(rng))
            rules.append((add_limits(rng, rule), "random"))
    return rules + edge_rules()


# ---------------------------------------------------------------------------------------------------------------------------------------------------
# Talking to PHP
# ---------------------------------------------------------------------------------------------------------------------------------------------------


class Php:
    def __init__(self, binary, timezone, workdir):
        self.binary, self.timezone, self.workdir = binary, timezone, workdir
        self.calls = 0

    def run(self, payload, env=None):
        fd, path = tempfile.mkstemp(prefix="wf_t1_cases_", suffix=".json", dir=self.workdir)
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as handle:
                json.dump(payload, handle)
            cmd = [self.binary, "-d", "memory_limit=2G", "-d", f"date.timezone={self.timezone}", ORACLE_PHP, path]
            done = subprocess.run(cmd, capture_output=True, text=True, encoding="utf-8", timeout=3600, env={**os.environ, **env} if env else None)
        finally:
            os.unlink(path)
        self.calls += 1
        if done.returncode != 0:
            raise RuntimeError(f"php exited {done.returncode}:\n{done.stderr[-3000:]}\n{done.stdout[-1000:]}")
        return json.loads(done.stdout)


def py_offset(info, stamp):
    return int(dt.datetime.fromtimestamp(stamp, info).utcoffset().total_seconds())


def php_offsets(php, pairs):
    """PHP's own UTC offset for each (zone, instant) pair, in one call: {(zone, instant): offset or None when PHP has no such zone}."""
    unique = sorted(set(pairs))
    if not unique:
        return {}
    answer = php.run({"mode": "offsets", "queries": [[z, t] for z, t in unique]})["rows"]
    return dict(zip(unique, answer))


# ---------------------------------------------------------------------------------------------------------------------------------------------------
# Comparing, classifying, reporting
# ---------------------------------------------------------------------------------------------------------------------------------------------------


def first_difference(python_list, php_list):
    """(index, python instant or None, php instant or None) of the first place two lists differ, or None when they are equal."""
    for i in range(max(len(python_list), len(php_list))):
        a = python_list[i] if i < len(python_list) else None
        b = php_list[i] if i < len(php_list) else None
        if a != b:
            return i, a, b
    return None


def classify(offsets, zone_pairs):
    """TZDATA-DRIFT when, at a differing instant, PHP's and Python's time-zone databases give the zone different UTC offsets (the two sides differ only
    because the databases do); otherwise LOGIC. zone_pairs: list of (zone, instant); offsets: what php_offsets() returned for them."""
    if not zone_pairs:
        return "LOGIC"
    for pair in zone_pairs:
        if offsets.get(pair) is None or offsets[pair] != py_offset(ZoneInfo(pair[0]), pair[1]):
            return "TZDATA-DRIFT"
    return "LOGIC"


def tz_agreement(php, zones, lo, hi):
    """Compare each zone's offset changes (PHP's getTransitions vs a 15-minute scan of zoneinfo) over [lo, hi). Returns {zone: (changes, probes, mismatched, note)}."""
    answer = php.run({"mode": "transitions", "zones": zones, "begin": lo, "end": hi})["rows"]
    result = {}
    for row in answer:
        zone = row["zone"]
        if "error" in row:
            result[zone] = (None, 0, None, "(PHP cannot open this zone: " + row["error"] + ")")
            continue
        starts = [t[0] for t in row["transitions"]]
        offsets = [t[1] for t in row["transitions"]]
        info = ZoneInfo(zone)
        mismatched, probes, first = 0, 0, None
        for stamp in range(lo, hi, 900):
            probes += 1
            if offsets[max(bisect.bisect_right(starts, stamp) - 1, 0)] != py_offset(info, stamp):
                mismatched += 1
                first = first or stamp
        result[zone] = (len(starts) - 1, probes, mismatched, f"(first differing probe {iso(first)})" if first else "")
    return result


def local_ts(date_s, time_s, tz):
    """The independent answer for localToUtc: zoneinfo with fold=0 (PEP 495)."""
    y, m, d = map(int, date_s.split("-"))
    hh, mm = map(int, time_s.split(":"))
    return int(dt.datetime(y, m, d, hh, mm, tzinfo=ZoneInfo(tz), fold=0).astimezone(UTC).timestamp())


def local_cases(rng, count):
    """(zone, date, time) triples for localToUtc on its own, with no rule around it: about two in three on a day the zone's clocks change (2026 to 2028 and a dozen
    years up to 2099, at a minute that is missing or doubled that day when there is one, otherwise in the small hours); the rest anywhere from 2000 to 2100."""
    far = sorted(rng.sample(range(2029, 2100), 12))
    days = {zone: list(dst_change_dates(zone, 2026, 2028)) + [day for year in far for day in dst_change_dates(zone, year, year)] for zone in DST_ZONES}
    cases = []
    for _ in range(count):
        zone = rng.choice(ZONES)
        if zone in DST_ZONES and rng.random() < 0.65:
            day = rng.choice(days[zone])
            problem = problem_times(zone, day)
            time_s = rng.choice(problem) if problem and rng.random() < 0.75 else f"{rng.randint(0, 4):02d}:{rng.randint(0, 59):02d}"
        else:
            day = dt.date(2000, 1, 1) + dt.timedelta(days=rng.randint(0, 36524))
            time_s = random_time(rng)
        cases.append((zone, day.isoformat(), time_s))
    return cases


def local_check(php, rng, count):
    """localToUtc on its own against zoneinfo. Returns (compared, disagreements, how many local times did not exist, how many happened twice)."""
    cases = local_cases(rng, count)
    answers = php.run({"mode": "local", "queries": [[date_s, time_s, zone] for zone, date_s, time_s in cases]})["rows"]
    disagreements, gaps, overlaps = [], 0, 0
    for (zone, date_s, time_s), got in zip(cases, answers):
        want = local_ts(date_s, time_s, zone)
        y, m, d = map(int, date_s.split("-"))
        hh, mm = map(int, time_s.split(":"))
        wall = dt.datetime(y, m, d, hh, mm)
        first, second = wall.replace(tzinfo=ZoneInfo(zone), fold=0).utcoffset(), wall.replace(tzinfo=ZoneInfo(zone), fold=1).utcoffset()
        gaps += first < second
        overlaps += first > second
        if got != want:
            said = "" if isinstance(got, int) else f" (php said: {got})"
            disagreements.append({"rule": {"zone": zone, "date": date_s, "time": time_s}, "kind": "local", "detail": f"{zone} {date_s} {time_s}{said}",
                                  "python": want, "php": got if isinstance(got, int) else None, "pairs": [(zone, t) for t in (want, got) if isinstance(t, int)]})
    return len(cases), disagreements, gaps, overlaps


def ask_php(php, rules, afters, batch, env=None):
    """Put every rule to PHP (between over the window, and next at each of its instants), in batches. Returns ({rule index: row}, where PHP loaded the classes from)."""
    results, loaded_from = {}, None
    for lo in range(0, len(rules), batch):
        cases = [
            {"id": i, "rule": rules[i][0], "after": WINDOW_AFTER, "to": WINDOW_TO, "limit": CAP, "afters": afters[i], "upcoming_after": afters[i][0] if afters[i] else None}
            for i in range(lo, min(lo + batch, len(rules)))
        ]
        answer = php.run({"mode": "between", "cases": cases}, env)
        loaded_from = answer["classes_from"]
        for row in answer["rows"]:
            results[row["id"]] = row
    return results, loaded_from


def compare(rules, exps, afters, results):
    """Set PHP's rows against the dateutil expectations. Returns (counters, disagreements); each disagreement is a dict with the rule and the first difference."""
    count = Counter()
    disagreements = []
    for i, (rule, _kind) in enumerate(rules):
        row, exp = results[i], exps[i]
        if "error" in row:
            disagreements.append({"rule": rule, "kind": "php-error", "detail": row["error"], "pairs": []})
            continue
        count["answered"] += 1
        count["unchanged"] += bool(row["normalised_unchanged"])
        count["round_trip"] += bool(row["round_trip"])
        count["shape"] += bool(row["shape_ok"])
        if not (row["normalised_unchanged"] and row["round_trip"] and row["shape_ok"]):
            disagreements.append({"rule": rule, "kind": "shape", "detail": {k: row[k] for k in ("normalised_unchanged", "round_trip", "shape_ok")}, "pairs": []})
        count["occurrences"] += len(exp.occ)
        count["gap"] += exp.gap
        count["overlap"] += exp.overlap
        diff = first_difference(exp.occ, row["between"])
        if diff:
            index, py_t, php_t = diff
            disagreements.append({"rule": rule, "kind": "between", "index": index, "python": py_t, "php": php_t, "count": (len(exp.occ), len(row["between"])),
                                  "pairs": [(rule["tz"], t) for t in (py_t, php_t) if t is not None]})
        for after, got in zip(afters[i], row["next"]):
            count["next"] += 1
            want = expected_next(exp, after)
            if want != got:
                disagreements.append({"rule": rule, "kind": "next", "after": after, "python": want, "php": got,
                                      "pairs": [(rule["tz"], t) for t in (want, got) if t is not None]})
        if afters[i]:
            count["upcoming"] += 1
            want, complete = expected_upcoming(exp, afters[i][0])
            got = row["upcoming"]
            diff = first_difference(want, got if complete else got[:len(want)])
            if diff:
                index, py_t, php_t = diff
                disagreements.append({"rule": rule, "kind": "upcoming", "after": afters[i][0], "index": index, "python": py_t, "php": php_t, "count": (len(want), len(got)),
                                      "pairs": [(rule["tz"], t) for t in (py_t, php_t) if t is not None]})
    return count, disagreements


def describe(item):
    """The first difference of a disagreement, in words."""
    show = lambda t: iso(t) if t else "none"  # noqa: E731
    if item["kind"] == "between":
        return f"first difference at index {item['index']} (python has {item['count'][0]}, php has {item['count'][1]}): python {show(item['python'])}, php {show(item['php'])}"
    if item["kind"] == "next":
        return f"next after {iso(item['after'])}: python {show(item['python'])}, php {show(item['php'])}"
    if item["kind"] == "upcoming":
        return f"the next five after {iso(item['after'])}: first difference at index {item['index']} (python knows {item['count'][0]}, php gave {item['count'][1]}): python {show(item['python'])}, php {show(item['php'])}"
    if item["kind"] == "local":
        return f"{item['detail']}: python {show(item['python'])}, php {show(item['php'])}"
    return str(item["detail"])


# One deliberate bug each, as exact text replacements in a COPY of ScheduleCalculator.php (the real file is never touched). Every replaced text must occur
# exactly once, so a refactor of the calculator makes this fail loudly instead of quietly testing nothing.
MUTANTS = [
    ("a time that happens twice resolves to the SECOND occurrence",
     [("($first === null || $candidate < $first)", "($first === null || $candidate > $first)")]),
    ("a time that does not exist uses the offset AFTER the gap",
     [("return $wall - $offsets[$i - 1];", "return $wall - $offsets[$i];")]),
    ("weeks start on Sunday instead of Monday",
     [("$week0 = $startDay - self::weekdayIndex($startDay); // the Monday of week 0", "$week0 = $startDay - self::floorMod(self::weekdayIndex($startDay) + 1, 7);"),
      ("self::WEEKDAY_INDEX[$code], $rule->byweekday", "(self::WEEKDAY_INDEX[$code] + 1) % 7, $rule->byweekday")]),
    ("a day the month does not have (31 in April) is moved to the last day instead of skipped",
     [("            if ($dayOfMonth > $daysInMonth) {\n                continue;\n            }", "            if ($dayOfMonth > $daysInMonth) {\n                $dayOfMonth = $daysInMonth;\n            }")]),
    ("29 February in a year that is not a leap year is moved to 28 February instead of skipped",
     [("continue; // 29 February in a year that is not a leap year, 30 February always: skipped, not moved", "$dayOfMonth = $daysInMonth;")]),
    ("until is exclusive instead of inclusive", [("$maxDay = $untilDay;", "$maxDay = $untilDay - 1;")]),
    ("count is counted from the instant asked about, not from the first occurrence", [("$count === null ? $minDay : $startDay", "$minDay")]),
    ("hourly counts wall-clock hours instead of elapsed hours",
     [("$instant = $anchor + $k * $step;", "$instant = self::resolve($anchor + self::offsetAt($tz, $anchor) + $k * $step, $tz);")]),
    ("next() may return an occurrence AT the instant asked about, not strictly after it",
     [("if ($instant <= $after) {", "if ($instant < $after) {"), ("intdiv($after - $anchor, $step) + 1", "intdiv($after - $anchor + $step - 1, $step)")]),
    ("the last weekday of the month is always counted from the 28th", [("$last = $first + $daysInMonth - 1;", "$last = $first + 27;")]),
    ("until on an hourly rule is read as the UTC date, not the local date",
     [("self::floorDiv($instant + self::offsetAt($tz, $instant), self::DAY) > $untilDay", "self::floorDiv($instant, self::DAY) > $untilDay")]),
    ("the month a monthly rule starts in is month 1 instead of month 0", [("$month0 = $startYear * 12 + $startMonth - 1;", "$month0 = $startYear * 12 + $startMonth;")]),
    ("the last day of the month (-1) is read as the 30th", [("$dayOfMonth = $dayOfMonth === -1 ? $daysInMonth : $dayOfMonth;", "$dayOfMonth = $dayOfMonth === -1 ? 30 : $dayOfMonth;")]),
    ("upcoming() looks only 20 years past the instant it is given instead of chaining next() (a rule that repeats every ten years gives three dates, not five)",
     [("$next = self::occurrences($rule, $cursor, self::horizon($cursor), 1);", "$next = self::occurrences($rule, $cursor, self::horizon($afterUtc->getTimestamp()), 1);")]),
]
CLASS_DIR = os.path.normpath(os.path.join(HERE, "..", "..", "..", "..", "..", "app", "Domain", "Automation", "Time"))


def make_mutant(workdir, number, edits):
    """A folder with a copy of the classes in which the given text replacements have been made; returns its path."""
    folder = tempfile.mkdtemp(prefix=f"wf_t1_mutant{number}_", dir=workdir)
    for name in os.listdir(CLASS_DIR):
        if name.endswith(".php"):
            shutil.copy(os.path.join(CLASS_DIR, name), folder)
    path = os.path.join(folder, "ScheduleCalculator.php")
    with open(path, encoding="utf-8", newline="") as handle:
        text = handle.read()
    for old, new in edits:
        if text.count(old) != 1:
            raise RuntimeError(f"mutant {number}: the text to replace occurs {text.count(old)} times (it must be exactly once): {old!r}")
        text = text.replace(old, new)
    with open(path, "w", encoding="utf-8", newline="") as handle:
        handle.write(text)
    return folder


def mutation_check(php, rules, exps, afters, args, out):
    """Prove the oracle can fail: every deliberately broken copy of the calculator must draw disagreements."""
    out("== mutation check of the oracle itself: each copy of the calculator has ONE deliberate bug; the oracle must disagree with every one")
    caught = 0
    for number, (label, edits) in enumerate(MUTANTS, 1):
        folder = make_mutant(args.workdir, number, edits)
        try:
            results, loaded_from = ask_php(php, rules, afters, args.batch, env={"ORACLE_CLASS_DIR": folder})
        finally:
            shutil.rmtree(folder, ignore_errors=True)
        if "wf_t1_mutant" not in loaded_from:
            raise RuntimeError(f"mutant {number} was not the code PHP ran: {loaded_from}")
        _, found = compare(rules, exps, afters, results)
        caught += bool(found)
        kinds = Counter(item["kind"] for item in found)
        out(f"  {'caught' if found else 'MISSED':6s} #{number:02d} {label}: {len(found)} disagreements ({', '.join(f'{k} {v}' for k, v in sorted(kinds.items())) or 'none'})")
        if found:
            out(f"           e.g. {json.dumps(found[0]['rule'])}: {describe(found[0])}")
    out(f"mutation check: {caught} of {len(MUTANTS)} deliberate bugs caught")
    out()
    return caught == len(MUTANTS)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--rules", type=int, default=6400, help="random rules to generate (the hand-built edge rules are added on top)")
    parser.add_argument("--seed", type=int, default=20261214)
    parser.add_argument("--jobs", type=int, default=min(4, os.cpu_count() or 1), help="processes for the dateutil half")
    parser.add_argument("--batch", type=int, default=500, help="rules per PHP call")
    parser.add_argument("--local", type=int, default=30000, help="local times to put to localToUtc on its own")
    parser.add_argument("--php", default=shutil.which("php") or "php")
    parser.add_argument("--php-timezone", default="Pacific/Kiritimati", help="PHP's default zone for this run; deliberately odd (+14:00), the code must not depend on it")
    parser.add_argument("--workdir", default=tempfile.gettempdir(), help="where the temporary case files go")
    parser.add_argument("--no-save", action="store_true", help="do not write results-YYYYMMDD.txt")
    parser.add_argument("--no-mutants", action="store_true", help="skip the mutation check of the oracle itself (faster; for development runs)")
    args = parser.parse_args()

    lines = []

    def out(text=""):
        print(text, flush=True)
        lines.append(text)

    started = time.time()
    rng = random.Random(args.seed)
    php = Php(args.php, args.php_timezone, args.workdir)

    out("SCHEDULE ORACLE - App\\Domain\\Automation\\Time (Workflows and Schedules, track T1)")
    out(f"run: {dt.datetime.now(UTC).strftime('%Y-%m-%dT%H:%M:%SZ')}   seed: {args.seed}   random rules requested: {args.rules} (+ hand-built edge rules)")
    out(f"window compared: {iso(WINDOW_AFTER + 1)} .. {iso(WINDOW_TO)}   cap per rule: {CAP} occurrences   next() instants per rule: {AFTERS_PER_RULE}")
    probe = php.run({"mode": "offsets", "queries": []})
    out(f"PHP {probe['php']}: time-zone database (timezone_version_get) {probe['tzdb']}; default zone for this run: {probe['default_timezone']} (the code must not depend on it)")
    out(f"Python {platform.python_version()}: tzdata {md.version('tzdata')}, python-dateutil {md.version('python-dateutil')}; oracle = dateutil.rrule (wkst=MO) + zoneinfo fold=0")
    out()

    # --- rules -------------------------------------------------------------------------------------------------------------------------------------
    rules = build_rules(rng, args.rules)
    kinds = Counter(kind for _, kind in rules)
    out("== rules")
    out(f"generated {len(rules)} valid rules: " + ", ".join(f"{k} {v}" for k, v in sorted(kinds.items())))
    out("by frequency: " + ", ".join(f"{f} {sum(1 for r, _ in rules if r['freq'] == f)}" for f in FREQS))
    out("by zone: " + ", ".join(f"{z} {sum(1 for r, _ in rules if r['tz'] == z)}" for z in ZONES))
    critical = sum(1 for r, _ in rules if r["time"] in CRITICAL_TIMES)
    out(f"rules whose local time is 01:30, 02:00, 02:30 or 03:00: {critical} ({100 * critical / len(rules):.0f}%)")
    out(f"with until: {sum(1 for r, _ in rules if r['until'])}, with count: {sum(1 for r, _ in rules if r['count'])}, with both: {sum(1 for r, _ in rules if r['until'] and r['count'])}")
    out("daylight-saving change dates aimed at (2026 and 2027, local, found by scanning zoneinfo): " + "; ".join(f"{z}: {', '.join(d.isoformat() for d in dst_change_dates(z))}" for z in DST_ZONES))
    out()

    # --- the independent answers -------------------------------------------------------------------------------------------------------------------
    t0 = time.time()
    if args.jobs > 1:
        with ProcessPoolExecutor(max_workers=args.jobs) as pool:
            exps = list(pool.map(expected, [r for r, _ in rules], chunksize=25))
    else:
        exps = [expected(r) for r, _ in rules]
    afters = [pick_afters(rng, e) for e in exps]
    out(f"dateutil + zoneinfo expectations computed for {len(rules)} rules in {time.time() - t0:.0f} s")

    # --- ask PHP, compare --------------------------------------------------------------------------------------------------------------------------
    t0 = time.time()
    results, loaded_from = ask_php(php, rules, afters, args.batch)
    out(f"PHP answered {len(results)} rules in {php.calls - 1} calls, {time.time() - t0:.0f} s (classes loaded from {os.path.relpath(loaded_from, os.path.join(HERE, '..', '..', '..', '..', '..')).replace(os.sep, '/')})")
    out()

    count, disagreements = compare(rules, exps, afters, results)
    local_total, local_found, local_gaps, local_overlaps = local_check(php, rng, args.local)
    disagreements += local_found
    out("== comparison, instant by instant")
    out(f"rules compared: {count['answered']} of {len(rules)}")
    out(f"occurrences compared: {count['occurrences']}   (of which the local time did not exist: {count['gap']}; the local time happened twice: {count['overlap']})")
    out(f"next() queries compared: {count['next']}")
    out(f"upcoming() lists compared (the next five from one instant per rule, each found the way next() finds it from the one before): {count['upcoming']}")
    out(f"localToUtc compared on its own (no rule around it): {local_total} local times in {len(ZONES)} zones, 2000 to 2100, {local_gaps} of them missing and {local_overlaps} doubled on their day")
    out(f"checks on each rule: written as ScheduleRule::toArray() writes it, it came back unchanged {count['unchanged']}/{count['answered']}; it survives its own JSON {count['round_trip']}/{count['answered']}; "
        f"every result is a UTC CarbonImmutable {count['shape']}/{count['answered']}")

    offsets = php_offsets(php, [pair for item in disagreements for pair in item["pairs"]])
    for item in disagreements:
        item["class"] = "LOGIC" if item["kind"] in ("php-error", "shape") else classify(offsets, item["pairs"])
    logic = sum(1 for d in disagreements if d["class"] == "LOGIC")
    drift = sum(1 for d in disagreements if d["class"] == "TZDATA-DRIFT")
    out(f"DISAGREEMENTS: {len(disagreements)}   (LOGIC {logic}, TZDATA-DRIFT {drift})   <- must be 0")
    for item in disagreements[:25]:
        out(f"  [{item['class']}] {item['kind']}: rule {json.dumps(item['rule'])}")
        out(f"      {describe(item)}")
    if len(disagreements) > 25:
        out(f"  ... and {len(disagreements) - 25} more")
    out()
    compared_occ, compared_next = count["occurrences"], count["next"]

    # --- do the two time-zone databases agree on the zones the rules use? ----------------------------------------------------------------------------
    out("== time-zone databases on the zones the rules use (2025-01-01 .. 2029-01-01, probed every 15 minutes)")
    out(f"PHP's database {probe['tzdb']} against Python's tzdata {md.version('tzdata')}: PHP's offset changes (getTransitions) vs zoneinfo's offset at each probe")
    agree = tz_agreement(php, ZONES, epoch(2025, 1, 1), epoch(2029, 1, 1))
    tz_ok = True
    for zone in ZONES:
        changes, probes, mismatched, note = agree[zone]
        tz_ok &= mismatched == 0
        out(f"  {zone:22s} {changes} offset changes, {probes} probes, {mismatched} probes where the two databases give different offsets {note}".rstrip())
    out("  (a disagreement above would be reported as TZDATA-DRIFT, not LOGIC, when a rule met it)")
    out()

    # --- drift probe (informational) ---------------------------------------------------------------------------------------------------------------
    out("== drift probe (informational; not counted in the disagreements above)")
    out("zones whose rules changed after tz database 2023.3. A daily 09:00 rule from 2026-01-01, 730 runs, PHP against dateutil + zoneinfo:")
    drift_agree = tz_agreement(php, [z for z in DRIFT_ZONES], epoch(2025, 1, 1), epoch(2029, 1, 1))
    probe_cases = []
    for n, zone in enumerate(DRIFT_ZONES):
        rule = make_rule("daily", zone, dt.date(2026, 1, 1), "09:00", count=730)
        probe_cases.append({"id": n, "rule": rule, "after": WINDOW_AFTER, "to": WINDOW_TO, "limit": 730, "afters": []})
    probe_rows = {r["id"]: r for r in php.run({"mode": "between", "cases": probe_cases})["rows"]}
    drift_rows = []  # (zone, row, python list, differing runs, first differing pair)
    for n, zone in enumerate(DRIFT_ZONES):
        row = probe_rows[n]
        if "error" in row:
            drift_rows.append((zone, row, [], 0, None))
            continue
        py_list = [t for t, _, _ in iter_occurrences(probe_cases[n]["rule"])]
        differing = sum(1 for a, b in zip(py_list, row["between"]) if a != b) + abs(len(py_list) - len(row["between"]))
        drift_rows.append((zone, row, py_list, differing, next(((a, b) for a, b in zip(py_list, row["between"]) if a != b), None)))
    drift_offsets = php_offsets(php, [(zone, t) for zone, _, _, _, first in drift_rows if first for t in first])
    for zone, row, py_list, differing, first in drift_rows:
        changes, probes, mismatched, note = drift_agree[zone]
        if "error" in row:
            out(f"  {zone:22s} PHP refuses the rule: {row['error'][1]}")
            continue
        label = classify(drift_offsets, [(zone, t) for t in first]) if first else "no difference"
        out(f"  {zone:22s} {differing:3d} of {len(py_list)} runs differ ({label}); offsets differ at {mismatched} of {probes} 15-minute probes"
            + (f"; first: python {iso(first[0])}, php {iso(first[1])}" if first else ""))
    out()

    # --- a simulated year of minute ticks -----------------------------------------------------------------------------------------------------------
    out("== simulated year: a clock stepped minute by minute through 2026, next() called once per fire to chain the occurrences (what the engine will do)")
    activated = epoch(2025, 12, 31, 23, 59, 0)
    first_tick, last_tick = epoch(2026, 1, 1), epoch(2026, 12, 31, 23, 59, 0)
    D = dt.date
    named = [
        ("daily 09:00 Kolkata", make_rule("daily", "Asia/Kolkata", D(2025, 6, 1), "09:00")),
        ("daily 02:30 New York (does not exist on 8 Mar)", make_rule("daily", "America/New_York", D(2025, 6, 1), "02:30")),
        ("daily 01:30 New York (happens twice on 1 Nov)", make_rule("daily", "America/New_York", D(2025, 6, 1), "01:30")),
        ("weekly Sunday 01:30 London (both changes are Sundays)", make_rule("weekly", "Europe/London", D(2025, 6, 1), "01:30", byweekday=["SU"])),
        ("daily 02:15 Lord Howe (30-minute gap on 4 Oct)", make_rule("daily", "Australia/Lord_Howe", D(2025, 6, 1), "02:15")),
        ("daily 01:45 Lord Howe (30-minute overlap on 5 Apr)", make_rule("daily", "Australia/Lord_Howe", D(2025, 6, 1), "01:45")),
        ("monthly 31st UTC (short months skipped)", make_rule("monthly", "UTC", D(2025, 12, 1), "09:00", bymonthday=[31])),
        ("monthly last day 23:59 Kathmandu (+05:45)", make_rule("monthly", "Asia/Kathmandu", D(2025, 12, 1), "23:59", bymonthday=[-1])),
        ("monthly first Monday 03:00 New York", make_rule("monthly", "America/New_York", D(2025, 12, 1), "03:00", byweekday=["MO"], bysetpos=1)),
        ("monthly last Friday 18:00 London", make_rule("monthly", "Europe/London", D(2025, 12, 1), "18:00", byweekday=["FR"], bysetpos=-1)),
        ("yearly 8 March 02:30 New York (the gap day)", make_rule("yearly", "America/New_York", D(2025, 6, 1), "02:30", month=3, bymonthday=[8])),
        ("hourly elapsed hours from 00:30 New York", make_rule("hourly", "America/New_York", D(2025, 12, 31), "00:30")),
    ]
    cases = [{"id": n, "rule": rule, "activated_at": activated, "first_tick": first_tick, "last_tick": last_tick} for n, (_, rule) in enumerate(named)]
    rows = {r["id"]: r for r in php.run({"mode": "simulate", "cases": cases})["rows"]}
    sim_ok = True
    total_fires = 0
    for n, (label, rule) in enumerate(named):
        want = [t for t, _, _ in itertools.takewhile(lambda item: item[0] < epoch(2027, 1, 1), iter_occurrences(rule)) if t >= first_tick]
        got = rows[n]["fires"]
        same = want == got
        sim_ok &= same
        total_fires += len(got)
        extra = ""
        if not same:
            d = first_difference(want, got)
            extra = f"  FIRST DIFFERENCE at {d[0]}: oracle {iso(d[1]) if d[1] else None}, php {iso(d[2]) if d[2] else None}"
        out(f"  {'equal' if same else 'DIFFERENT':9s} {label}: {len(got)} fires, {rows[n]['next_calls']} next() calls, {rows[n]['ticks']} minute ticks{extra}")
    out(f"simulated year: {len(named)} rules, {total_fires} fires, chains {'all equal the oracle' if sim_ok else 'DO NOT all equal the oracle'}")
    out()

    mutants_ok = True if args.no_mutants else mutation_check(php, rules, exps, afters, args, out)

    passed = not disagreements and sim_ok and tz_ok and mutants_ok
    out(f"RESULT: {'PASS' if passed else 'FAIL'}   ({len(rules)} rules, {compared_occ} occurrences, {compared_next} next() queries, {count['upcoming']} upcoming() lists, {local_total} localToUtc, {len(disagreements)} disagreements, "
        f"simulated year {'equal' if sim_ok else 'DIFFERENT'}, {'mutation check skipped' if args.no_mutants else 'every deliberate bug caught' if mutants_ok else 'A DELIBERATE BUG WAS MISSED'}; elapsed {time.time() - started:.0f} s)")

    if not args.no_save:
        name = os.path.join(HERE, f"results-{dt.date.today().strftime('%Y%m%d')}.txt")
        with open(name, "w", encoding="utf-8", newline="\n") as handle:
            handle.write("\n".join(lines) + "\n")
        print(f"saved {name}")
    return 0 if passed else 1


if __name__ == "__main__":
    sys.exit(main())
