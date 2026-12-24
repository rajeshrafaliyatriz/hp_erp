"""Extract the final assistant text of each sub-agent transcript (JSONL) into the repo evidence folder.

Reads the transcripts, never prints their content; prints only name, size and a 80-char head so the
caller can see each file was written. Run with: python -I extract_reports.py
"""
import json
import os
import sys

TASKS = r"C:\Users\MILAN\.claude\projects\c--Users-MILAN-Downloads-hp-erp\ebe81a53-7056-496a-846d-d1b2202fe0f2\subagents"
OUT = r"C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\master-setup\_evidence\explorers"

NAMES = {
    "a1ee0c6433c8b159e": "01-k12-master-setup-reference",
    "ab56a770bbf0e2c38": "02-platform-shell-and-config-systems",
    "a6acb3dbb33810f35": "03-hrms-leave-attendance-payroll",
    "a366f7213c9bb49a7": "04-talent-onboarding-task-support",
    "a7c160c0e2aaaeafb": "05-capability-lms-documents-reports-org",
    "a10c4a83b673510e9": "06-crm-gtm-money-numbering",
    "a90f99666eec8e446": "07-cold-review-architecture",
    "a779cad554ca7c741": "08-cold-review-ux-coverage",
}


def texts_of(entry):
    msg = entry.get("message") if isinstance(entry, dict) else None
    if not isinstance(msg, dict):
        return []
    if msg.get("role") != "assistant":
        return []
    content = msg.get("content")
    if isinstance(content, str):
        return [content]
    out = []
    if isinstance(content, list):
        for block in content:
            if isinstance(block, dict) and block.get("type") == "text":
                out.append(block.get("text", ""))
    return out


def main():
    os.makedirs(OUT, exist_ok=True)
    for agent_id, name in NAMES.items():
        path = os.path.join(TASKS, "agent-" + agent_id + ".jsonl")
        last = ""
        with open(path, "r", encoding="utf-8", errors="replace") as fh:
            for line in fh:
                line = line.strip()
                if not line:
                    continue
                try:
                    entry = json.loads(line)
                except ValueError:
                    continue
                parts = [t for t in texts_of(entry) if t and t.strip()]
                if parts:
                    joined = "\n\n".join(parts)
                    if len(joined) >= len(last):
                        last = joined
        if not last:
            print(name, "NO TEXT FOUND")
            continue
        target = os.path.join(OUT, name + ".md")
        header = (
            "<!-- verbatim final report of a read-only sub-agent, saved 2026-12-21 by the Master Setup session; "
            "agent-read until re-checked -->\n\n"
        )
        with open(target, "w", encoding="utf-8", newline="\n") as out:
            out.write(header + last + "\n")
        print(name, len(last), repr(last[:80]))


if __name__ == "__main__":
    sys.exit(main())
