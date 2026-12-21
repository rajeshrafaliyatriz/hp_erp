"""ms_oracle.py - independent reference calculator ("oracle") for leave accrual.

Written from the written SPEC only (Master Setup, Phase 1, 21 Dec 2026), in plain
Python 3 standard library. It deliberately shares NO code with the PHP application:
a future PHP implementation is checked against this file by feeding both the same
ms_oracle_cases.json and comparing outputs (a differential test).

Units
-----
* Every amount is an integer number of HUNDREDTHS of a day (21 days = 2100).
* Dates are calendar dates (datetime.date, or ISO 'YYYY-MM-DD' strings).
* The financial year ("cycle") starts on day 1 of month S (fy_start_month, default 4).

Model (one leave type, one employee record) - a day-by-day ledger
-----------------------------------------------------------------
The ledger is walked one calendar day at a time from the join date to as_of.
Inside one day, things happen in this fixed order:

  1. START OF DAY  a grant that falls due on that date (if any) is issued, subject
                   to: the employee has not exited (date < exit_date), the employee
                   has completed >= eligibility_after_months whole months of service
                   on that date (a skipped grant is never back-filled), and the
                   max_balance ceiling (only the part that fits is granted).
  2. DURING DAY    approved usage for that date is consumed, OLDEST FIRST: carried-in
                   days are used before this cycle's fresh days; whatever neither
                   bucket can cover becomes debt (negative balance).
  3. END OF DAY    (a) carried-in days still unused on their expiry date expire;
                   (b) on the last day of the cycle the cycle-end rule runs.

"As of D" therefore means close of business on D: grants, usage and end-of-day
events dated D are all included.

Grant dates
-----------
* yearly : the first day of every cycle (cycle_start), plus, for the cycle in which
           the employee joins after its first day, ONE prorated grant dated the join date.
* monthly: the 1st of every calendar month, plus, when the employee joins on a day
           other than the 1st, ONE first-month grant dated the join date
           (prorated by_day, or full when joiner_proration is 'none').
* Nothing is granted on or after exit_date. There is no pro-rata of exit.

Cycle-end rule (end of the last day of each cycle)
--------------------------------------------------
  balance  = carried + fresh - debt
  cap      = 0 for 'expire'; carry_cap_hundredths for 'carry_cap'; unlimited for 'keep_adding'
  carry    = balance                  if balance <= 0   (a debt is never forgiven)
           = min(balance, cap)        otherwise
  expired  = balance - carry          (an expire event 'cycle_end' when > 0)
The carry becomes the next cycle's carried_in (signed: negative = debt carried in).

Carry expiry: when carry_expiry_months = N and carried-in > 0, the unused carried-in
days expire at the end of the last day of the Nth calendar month counted from, and
including, the month in which the cycle starts: expiry_date = add_months(cycle_start, N) - 1 day
(FY April, N = 3 -> 30 June). An expire event 'carry_expiry' is recorded.

Months of service
-----------------
months_completed(join, d) = largest k >= 0 such that add_months(join, k) <= d, where
add_months CLAMPS the day to the last day of the target month (31 Jan + 1 month =
28/29 Feb), so a person who joined on the 31st completes a month at the end of a
shorter month. (It does NOT overflow into the next month.)
"""

import calendar
import datetime as _dt

__all__ = [
    "cycle_bounds", "add_months", "months_completed", "prorate_half_up",
    "validate_policy", "cycle_summary", "apply_request",
]

_ARRIVES = ("yearly", "monthly")
_PRORATION = ("none", "by_month", "by_day")
_UNUSED = ("expire", "carry_cap", "keep_adding")
_RUNS_OUT = ("block", "unpaid_extra", "allow_negative")


# --------------------------------------------------------------------------- dates
def _d(value):
    """Accept a date or an ISO 'YYYY-MM-DD' string; return a datetime.date."""
    if value is None:
        return None
    if isinstance(value, _dt.datetime):
        return value.date()
    if isinstance(value, _dt.date):
        return value
    return _dt.date.fromisoformat(str(value))


def _iso(value):
    return value.isoformat()


def _days_in_month(year, month):
    return calendar.monthrange(year, month)[1]


def add_months(d, n):
    """d + n calendar months; the day is CLAMPED to the target month's last day."""
    total = d.year * 12 + (d.month - 1) + n
    year, month = divmod(total, 12)
    month += 1
    return _dt.date(year, month, min(d.day, _days_in_month(year, month)))


def cycle_bounds(d, fy_start_month=4):
    """(first_day, last_day) of the financial year containing date d."""
    d = _d(d)
    s = fy_start_month
    if not 1 <= s <= 12:
        raise ValueError("fy_start_month must be 1..12")
    start_year = d.year if d.month >= s else d.year - 1
    start = _dt.date(start_year, s, 1)
    nxt = _dt.date(start_year + 1, s, 1)
    return start, nxt - _dt.timedelta(days=1)


def months_completed(join, d):
    """Whole months of service completed on date d (>= 0 for d >= join)."""
    join, d = _d(join), _d(d)
    if d < join:
        return 0
    k = (d.year - join.year) * 12 + (d.month - join.month)
    if add_months(join, k) > d:
        k -= 1
    return k


def prorate_half_up(amount, numerator, denominator):
    """round_half_up(amount * numerator / denominator) in pure integer arithmetic."""
    if denominator <= 0:
        raise ValueError("denominator must be positive")
    return (2 * amount * numerator + denominator) // (2 * denominator)


# ----------------------------------------------------------------------- validation
def _int(name, v, minimum=0):
    if isinstance(v, bool) or not isinstance(v, int) or v < minimum:
        raise ValueError("%s must be an integer >= %d, got %r" % (name, minimum, v))
    return v


def validate_policy(p):
    """Raise ValueError for a policy the spec does not define; return p."""
    if p.get("arrives") not in _ARRIVES:
        raise ValueError("arrives must be yearly|monthly")
    _int("amount_hundredths", p.get("amount_hundredths"))
    if p.get("yearly_grant_on", "cycle_start") != "cycle_start":
        raise ValueError("yearly_grant_on supports 'cycle_start' only")
    if p.get("monthly_grant_on", "first_of_month") != "first_of_month":
        raise ValueError("monthly_grant_on supports 'first_of_month' only")
    pr = p.get("joiner_proration", "none")
    if pr not in _PRORATION:
        raise ValueError("joiner_proration must be none|by_month|by_day")
    if p["arrives"] == "monthly" and pr == "by_month":
        raise ValueError("by_month proration is defined for yearly policies only")
    if p.get("unused") not in _UNUSED:
        raise ValueError("unused must be expire|carry_cap|keep_adding")
    if p["unused"] == "carry_cap":
        _int("carry_cap_hundredths", p.get("carry_cap_hundredths"))
    mb = p.get("max_balance_hundredths")
    if mb is not None:
        _int("max_balance_hundredths", mb)
    ce = p.get("carry_expiry_months")
    if ce is not None:
        _int("carry_expiry_months", ce, 1)
        if ce > 12:
            raise ValueError("carry_expiry_months must be 1..12")
    if p.get("runs_out") not in _RUNS_OUT:
        raise ValueError("runs_out must be block|unpaid_extra|allow_negative")
    _int("negative_limit_hundredths", p.get("negative_limit_hundredths", 0))
    _int("eligibility_after_months", p.get("eligibility_after_months", 0))
    if not isinstance(p.get("paid", True), bool):
        raise ValueError("paid must be a bool")
    return p


# ------------------------------------------------------------------------ ledger
class _Ledger:
    """Mutable balance buckets. carried, fresh >= 0; debt >= 0; never carried>0 and debt>0."""

    def __init__(self):
        self.carried = 0          # unused days brought in from earlier cycles
        self.carried_expiry = None  # last day the carried days may be used (or None)
        self.fresh = 0            # unused days granted in the current cycle
        self.debt = 0             # negative balance (days taken beyond the balance)

    @property
    def balance(self):
        return self.carried + self.fresh - self.debt

    def consume(self, amount):
        take = min(self.carried, amount)
        self.carried -= take
        amount -= take
        take = min(self.fresh, amount)
        self.fresh -= take
        amount -= take
        self.debt += amount

    def add(self, amount):
        net = self.fresh - self.debt + amount
        if net >= 0:
            self.fresh, self.debt = net, 0
        else:
            self.fresh, self.debt = 0, -net


def _first_period_grant(policy, join, cyc_start, cyc_end):
    """Amount of the grant dated the join date (joiner proration applied)."""
    amount = policy["amount_hundredths"]
    pr = policy.get("joiner_proration", "none")
    if policy["arrives"] == "yearly":
        if join == cyc_start or pr == "none":
            return amount
        if pr == "by_month":
            months = (cyc_end.year * 12 + cyc_end.month) - (join.year * 12 + join.month) + 1
            return prorate_half_up(amount, months, 12)
        days = (cyc_end - join).days + 1                  # join date .. cycle end, inclusive
        return prorate_half_up(amount, days, (cyc_end - cyc_start).days + 1)
    # monthly
    if join.day == 1 or pr == "none":
        return amount
    dim = _days_in_month(join.year, join.month)
    return prorate_half_up(amount, dim - join.day + 1, dim)  # join day .. month end, inclusive


def _grant_due(policy, join, d, s):
    """Amount due on date d before eligibility/exit/ceiling, or None when nothing is due."""
    cyc_start, cyc_end = cycle_bounds(d, s)
    if policy["arrives"] == "yearly":
        if d == join:
            return _first_period_grant(policy, join, cyc_start, cyc_end)
        if d == cyc_start:
            return policy["amount_hundredths"]
        return None
    if d == join:
        return _first_period_grant(policy, join, cyc_start, cyc_end)
    if d.day == 1:
        return policy["amount_hundredths"]
    return None


# ----------------------------------------------------------------------- public API
def cycle_summary(policy, employee, usage, as_of, fy_start_month=4):
    """Ledger of the cycle containing as_of, as of close of business on as_of.

    employee = {'join_date': date, 'exit_date': date|None}
    usage    = [{'date': date, 'hundredths': int}, ...]  (approved; one entry per day taken)

    Returns a dict:
      cycle_start, cycle_end          ISO dates of the cycle containing as_of
      entitlement_to_date             sum of grants dated in the cycle, <= as_of (after any clipping)
      carried_in                      signed carry into the cycle (negative = debt carried in)
      expired_so_far                  sum of expire events dated in the cycle, <= as_of
      used                            sum of usage dated in the cycle, <= as_of
      balance                         carried_in + entitlement_to_date - expired_so_far - used
      grant_events                    [{'date', 'hundredths'}]  chronological, only amounts > 0
      expire_events                   [{'date', 'hundredths', 'reason'}]  reason: carry_expiry|cycle_end
    """
    validate_policy(policy)
    s = fy_start_month
    as_of = _d(as_of)
    join = _d(employee["join_date"])
    exit_date = _d(employee.get("exit_date"))
    if exit_date is not None and exit_date <= join:
        raise ValueError("exit_date must be after join_date")

    by_date = {}
    for u in usage:
        ud = _d(u["date"])
        h = _int("usage hundredths", u["hundredths"])
        if ud < join:
            raise ValueError("usage dated before join_date: %s" % ud)
        by_date[ud] = by_date.get(ud, 0) + h

    cs, ce = cycle_bounds(as_of, s)
    if as_of < join:
        return {
            "cycle_start": _iso(cs), "cycle_end": _iso(ce),
            "entitlement_to_date": 0, "carried_in": 0, "expired_so_far": 0,
            "used": 0, "balance": 0, "grant_events": [], "expire_events": [],
        }

    elig = policy.get("eligibility_after_months", 0)
    max_bal = policy.get("max_balance_hundredths")
    carry_expiry_months = policy.get("carry_expiry_months")
    unused = policy["unused"]
    ledger = _Ledger()
    grants, expires = [], []          # (date, hundredths[, reason])
    carried_in_by_cycle = {cycle_bounds(join, s)[0]: 0}

    d = join
    one = _dt.timedelta(days=1)
    while d <= as_of:
        d_start, d_end = cycle_bounds(d, s)

        # 1. start of day: grant
        due = _grant_due(policy, join, d, s)
        if due is not None and (exit_date is None or d < exit_date) \
                and months_completed(join, d) >= elig:
            granted = due
            if max_bal is not None:
                granted = min(due, max(0, max_bal - ledger.balance))
            if granted > 0:
                ledger.add(granted)
                grants.append((d, granted))

        # 2. usage, oldest first
        if d in by_date:
            ledger.consume(by_date[d])

        # 3a. end of day: carried-in expiry
        if ledger.carried_expiry == d:
            if ledger.carried > 0:
                expires.append((d, ledger.carried, "carry_expiry"))
            ledger.carried = 0
            ledger.carried_expiry = None

        # 3b. end of day: cycle-end rule
        if d == d_end:
            total = ledger.balance
            if total <= 0:
                carry = total
            elif unused == "expire":
                carry = 0
            elif unused == "carry_cap":
                carry = min(total, policy["carry_cap_hundredths"])
            else:  # keep_adding
                carry = total
            if total - carry > 0:
                expires.append((d, total - carry, "cycle_end"))
            ledger.carried = max(carry, 0)
            ledger.debt = max(-carry, 0)
            ledger.fresh = 0
            ledger.carried_expiry = None
            nxt = d + one
            carried_in_by_cycle[nxt] = carry
            if ledger.carried > 0 and carry_expiry_months:
                ledger.carried_expiry = add_months(nxt, carry_expiry_months) - one
        d += one

    ent = sum(a for (gd, a) in grants if cs <= gd <= as_of)
    exp = sum(a for (ed, a, _r) in expires if cs <= ed <= as_of)
    used = sum(h for (ud, h) in by_date.items() if cs <= ud <= as_of)
    carried_in = carried_in_by_cycle.get(cs, 0)
    balance = ledger.balance
    assert balance == carried_in + ent - exp - used, "oracle ledger identity broken"
    return {
        "cycle_start": _iso(cs), "cycle_end": _iso(ce),
        "entitlement_to_date": ent, "carried_in": carried_in, "expired_so_far": exp,
        "used": used, "balance": balance,
        "grant_events": [{"date": _iso(gd), "hundredths": a}
                         for (gd, a) in grants if cs <= gd <= as_of],
        "expire_events": [{"date": _iso(ed), "hundredths": a, "reason": r}
                          for (ed, a, r) in expires if cs <= ed <= as_of],
    }


def apply_request(policy, state, request_days):
    """Decide how a leave request is paid. All numbers are hundredths of a day.

    state        = {'balance': int}  (cycle_summary()'s output can be passed directly)
    request_days = days requested, in hundredths (>= 0)

    Returns {'paid_days', 'lop_days', 'blocked'}:
      paid=False (an unpaid leave type)   -> everything is loss-of-pay, never blocked
      runs_out='block'                    -> request <= max(balance,0): all paid, else blocked (nothing paid)
      runs_out='unpaid_extra'             -> paid = min(request, max(balance,0)); the rest is LOP
      runs_out='allow_negative'           -> request <= max(balance + negative_limit, 0): all paid
                                             (balance may go negative); beyond that: blocked
    A blocked request pays nothing and creates no LOP.
    """
    validate_policy(policy)
    req = _int("request_days", request_days)
    balance = state["balance"]
    if not isinstance(balance, int) or isinstance(balance, bool):
        raise ValueError("state.balance must be an integer")
    if not policy.get("paid", True):
        return {"paid_days": 0, "lop_days": req, "blocked": False}
    mode = policy["runs_out"]
    avail = max(balance, 0)
    if mode == "block":
        if req <= avail:
            return {"paid_days": req, "lop_days": 0, "blocked": False}
        return {"paid_days": 0, "lop_days": 0, "blocked": True}
    if mode == "unpaid_extra":
        paid = min(req, avail)
        return {"paid_days": paid, "lop_days": req - paid, "blocked": False}
    room = max(balance + policy.get("negative_limit_hundredths", 0), 0)
    if req <= room:
        return {"paid_days": req, "lop_days": 0, "blocked": False}
    return {"paid_days": 0, "lop_days": 0, "blocked": True}
