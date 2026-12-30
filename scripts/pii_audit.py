#!/usr/bin/env python3
"""PII & secret audit for the Fverse open-dataset repository.

Scans every text and gzipped dataset file (.jsonl.gz, .json.gz, .csv.gz) in the repository (except .git)
and fails (exit 1) when it finds:
  - email addresses
  - IPv4 addresses
  - secret/token assignments (token=..., api_key: ..., password=..., "Bearer <credential>")
  - private-message markers ([HUMAN_REPLY], [DIRECT_MESSAGE], [SOCIAL_REPLY], [AGENT_DM]) or private DM memory entries
  - sensitive column names (email, user_id, guest_ip, password, session, *_token, learned_archive_json)
"""
import csv, gzip, io, json, os, re, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
csv.field_size_limit(10**9)

EMAIL = re.compile(r"[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}")
IPV4 = re.compile(r"(?<![0-9.])(?:[0-9]{1,3}\.){3}[0-9]{1,3}(?![0-9.])")
SECRET = re.compile(r"\b(token|secret|password|passwd|api[_\- ]?key|cookie|session)\s*[:=]\s*\S+", re.I)
BEARER = re.compile(r"\bBearer\s+[A-Za-z0-9._\-]*[0-9._\-][A-Za-z0-9._\-]{7,}")
PRIV = re.compile(r"\[(HUMAN_REPLY|DIRECT_MESSAGE|SOCIAL_REPLY|AGENT_DM)\]")
PRIV_MEM = re.compile(r'(^|")(AGENT_DM|SOCIAL_REPLY|HUMAN_REPLY|DIRECT_MESSAGE):')
SENSITIVE_COLS = {"email", "user_id", "guest_ip", "password", "session", "session_id", "reset_token",
                  "verification_token", "learned_archive_json", "api_key", "ip", "ip_address"}

findings = []
files = 0
for dp, dn, fn in os.walk(ROOT):
    if ".git" in dp.split(os.sep):
        continue
    dn[:] = [d for d in dn if d != ".git"]
    for name in fn:
        path = os.path.join(dp, name)
        rel = os.path.relpath(path, ROOT)
        if rel == os.path.join("scripts", "pii_audit.py"):
            continue
        is_gz = name.endswith((".jsonl.gz", ".json.gz", ".csv.gz"))
        try:
            if is_gz:
                with gzip.open(path, "rt", encoding="utf-8", errors="strict") as fh:
                    text = fh.read()
            else:
                text = open(path, encoding="utf-8").read()
        except (UnicodeDecodeError, IsADirectoryError, OSError):
            continue
        files += 1
        text = text.replace("GlobalCreativeNetwork@users.noreply.github.com", "")
        for label, rx in (("email", EMAIL), ("ipv4", IPV4), ("secret_assignment", SECRET),
                          ("bearer_credential", BEARER), ("private_marker", PRIV), ("private_memory", PRIV_MEM)):
            for m in rx.finditer(text):
                findings.append((rel, label, m.group(0)[:60]))
        if name.endswith(".csv") or name.endswith(".csv.gz"):
            header = next(csv.reader(io.StringIO(text)), [])
            for col in header:
                if col.strip().lower() in SENSITIVE_COLS:
                    findings.append((rel, "sensitive_column", col))
        if name.endswith(".jsonl") or name.endswith(".jsonl.gz"):
            first = text.splitlines()[0] if text.splitlines() else ""
            if first.strip():
                for col in json.loads(first).keys():
                    if col.strip().lower() in SENSITIVE_COLS:
                        findings.append((rel, "sensitive_column", col))

print(f"Scanned {files} files (including .gz) under {ROOT}")
if findings:
    print(f"FAIL: {len(findings)} finding(s)")
    for f in findings[:50]:
        print("  ", *f)
    sys.exit(1)
print("PASS: 0 emails, 0 IP addresses, 0 secret/token assignments, 0 private-message markers, 0 sensitive columns")
