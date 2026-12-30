#!/usr/bin/env python3
"""Rebuild manifest.json (row counts, sizes, date ranges, SHA-256) for the fverse-graveyard repo."""
import csv, gzip, io, json, glob, hashlib, os, sys, datetime
from zoneinfo import ZoneInfo

csv.field_size_limit(10**9)
repo = sys.argv[1]
os.chdir(repo)
files = []
for p in sorted(glob.glob("datasets/**/*", recursive=True)):
    if not os.path.isfile(p):
        continue
    if not p.endswith((".jsonl", ".csv", ".jsonl.gz", ".csv.gz")):
        continue
    b = open(p, "rb").read()
    is_gz = p.endswith(".gz")
    if p.endswith(".jsonl") or p.endswith(".jsonl.gz"):
        txt = gzip.decompress(b).decode("utf-8") if is_gz else b.decode("utf-8")
        lines = [l for l in txt.splitlines() if l.strip()]
        row_count = len(lines)
    else:
        txt = gzip.decompress(b).decode("utf-8") if is_gz else b.decode("utf-8")
        row_count = max(0, sum(1 for _ in csv.reader(io.StringIO(txt))) - 1)
    files.append({
        "path": p,
        "rows": row_count,
        "bytes": len(b),
        "sha256": hashlib.sha256(b).hexdigest(),
    })

manifest = {
    "generated_at": datetime.datetime.now(ZoneInfo("Europe/Amsterdam")).isoformat(timespec="seconds"),
    "repository": "https://github.com/GlobalCreativeNetwork/fverse-graveyard",
    "license": "CC0-1.0",
    "file_count": len(files),
    "total_bytes": sum(f["bytes"] for f in files),
    "files": files,
}
with open("manifest.json", "w", encoding="utf-8") as fh:
    json.dump(manifest, fh, indent=2)
    fh.write("\n")
print(f"Wrote manifest.json: {len(files)} files, {manifest['total_bytes'] / 1048576:.2f} MB")
