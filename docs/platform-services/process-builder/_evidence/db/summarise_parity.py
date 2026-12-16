"""
Counts-only summary of a `process:migrate-legacy` report (the parity report), for the evidence folder: the full report holds the organisation's real process names, step titles and
task ids, which are the organisation's own and stay OUTSIDE the repository; what goes into the evidence is the shape and the numbers that must match.

    python -I summarise_parity.py <report.json> <summary.json>
"""
import json
import sys

report = json.load(open(sys.argv[1], encoding="utf-8"))
out = {"mode": report.get("mode"), "database": report.get("database"), "generated_at": report.get("generated_at"), "tenant_filter": report.get("tenant_filter"), "totals": report.get("totals"), "tenants": []}
for entry in report.get("tenants", []):
    item = {"tenant": entry.get("tenant"), "error": entry.get("error"), "processes": []}
    for p in entry.get("processes", []) or []:
        item["processes"].append({
            "legacy_ref": p.get("legacy_ref"), "old_status": p.get("old_status"), "action": p.get("action"),
            "becomes": p.get("becomes"), "steps": len(p.get("steps", [])), "has_run": p.get("run") is not None,
            "run_steps": len((p.get("run") or {}).get("steps", [])), "version_1": p.get("version_1"), "parity": p.get("parity"), "issues": len(p.get("issues", [])),
        })
    item["native_links"] = len(entry.get("native_links", []) or [])
    item["orphans_reported_not_touched"] = len(entry.get("orphans_reported_not_touched", []) or [])
    item["school_year_mismatch_reported_not_restamped"] = len(entry.get("school_year_mismatch_reported_not_restamped", []) or [])
    item["written"] = entry.get("written")
    item["removed"] = entry.get("removed")
    item["note"] = entry.get("note")
    out["tenants"].append(item)
json.dump(out, open(sys.argv[2], "w", encoding="utf-8"), indent=2)
print(json.dumps({"totals": out["totals"]}, indent=1))
