#!/usr/bin/env python3
"""Rebuild manifest.json (row counts, sizes, date ranges, SHA-256) for the fverse-graveyard repo."""
import csv, json, glob, hashlib, os, sys, datetime
from zoneinfo import ZoneInfo

csv.field_size_limit(10**9)
repo = sys.argv[1]
os.chdir(repo)
files = []
for p in sorted(glob.glob("datasets/*/*")):
    b = open(p, "rb").read()
    if p.endswith(".jsonl"):
        rows = [json.loads(l) for l in b.decode().splitlines() if l.strip()]
    elif p.endswith(".csv"):
        rows = list(csv.DictReader(open(p, encoding="utf-8", newline="")))
    else:
        continue
    name = os.path.basename(p)
    dc = "died_at" if "/graveyard/" in p else "battle_time" if "battles" in name else "created_at" if "mech_wars" in name else "killed_at" if "fallen" in name else None
    e = {"path": p, "bytes": len(b), "rows": len(rows), "sha256": hashlib.sha256(b).hexdigest()}
    if dc and rows:
        ds = sorted(r[dc] for r in rows if r.get(dc))
        e["date_column"] = dc
        e["date_min_utc"] = ds[0] if ds else None
        e["date_max_utc"] = ds[-1] if ds else None
    if "/graveyard/" in p and rows:
        e["human_rows"] = sum(1 for r in rows if r.get("owner_type") == "human")
        e["ai_rows"] = sum(1 for r in rows if r.get("owner_type") == "ai")
    elif rows and "owner_kind" in rows[0]:
        bd = {}
        for r in rows:
            k = r["owner_kind"] + ("/guest" if str(r.get("is_guest")) == "1" else "")
            bd[k] = bd.get(k, 0) + 1
        e["breakdown"] = bd
    if rows and ("battles" in name or "mech_wars" in name):
        rc = {}
        for r in rows:
            rc[r["result"]] = rc.get(r["result"], 0) + 1
        e["result_counts"] = rc
    if rows and "fallen" in name:
        sc = {}
        for r in rows:
            sc[r["status"]] = sc.get(r["status"], 0) + 1
        e["status_counts"] = sc
    files.append(e)
now = datetime.datetime.now(datetime.timezone.utc).replace(microsecond=0)
snaps = sorted({os.path.basename(f["path"])[:10] for f in files if "_snapshot_" in f["path"]})
m = {
    "dataset": "Fverse Unleashed open datasets",
    "source": "https://fverseunleashed.com/",
    "repository": "https://github.com/GlobalCreativeNetwork/fverse-graveyard",
    "generated_at_utc": now.isoformat().replace("+00:00", "Z"),
    "generated_at_europe_amsterdam": now.astimezone(ZoneInfo("Europe/Amsterdam")).isoformat(),
    "ranking_snapshots": snaps,
    "timestamps": "All timestamps are UTC as stored by the game database",
    "license": "CC0-1.0",
    "sanitization": {
        "excluded_columns": ["user_id", "learned_archive_json", "email", "guest_ip", "password", "tokens"],
        "private_memory_prefixes_removed": ["AGENT_DM", "SOCIAL_REPLY", "HUMAN_REPLY", "DIRECT_MESSAGE"],
    },
    "files": files,
}
json.dump(m, open("manifest.json", "w", encoding="utf-8"), indent=2, ensure_ascii=False)
print(f"manifest: {len(files)} files, snapshots={snaps}")
