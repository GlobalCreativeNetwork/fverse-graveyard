#!/usr/bin/env python3
"""Merge a fresh read-only export from fverseun into the fverse-graveyard repo working tree.

usage: export_and_prune.py merge <export_dir> <repo_dir>

- Graveyard: the repo keeps the FULL history. Live memorials (export _live_memorials.jsonl) are
  upserted by memorial id into the existing archive; rows already archived on GitHub are never dropped.
- Kills: full fresh exports replace the previous full files.
- Rankings: dated snapshots (YYYY-MM-DD_snapshot_*) are added next to older snapshots.
"""
import csv, json, os, sys, shutil

csv.field_size_limit(10**9)
JSON_COLS = {"deeds_json", "learned_public_json"}


def read_jsonl(p):
    if not os.path.exists(p):
        return []
    return [json.loads(l) for l in open(p, encoding="utf-8") if l.strip()]


def write_pair(base, rows):
    with open(base + ".jsonl", "w", encoding="utf-8") as fh:
        for r in rows:
            fh.write(json.dumps(r, ensure_ascii=False, separators=(",", ":")) + "\n")
    with open(base + ".csv", "w", encoding="utf-8", newline="") as fh:
        w = csv.writer(fh, lineterminator="\n")
        if not rows:
            return
        hdr = list(rows[0].keys())
        w.writerow(hdr)
        for r in rows:
            line = []
            for k in hdr:
                v = r.get(k)
                if v is None:
                    line.append("")
                elif isinstance(v, (dict, list)):
                    line.append(json.dumps(v, ensure_ascii=False, separators=(",", ":")))
                elif isinstance(v, bool):
                    line.append("1" if v else "0")
                else:
                    line.append(str(v))
            w.writerow(line)


def merge(export_dir, repo):
    g_repo = os.path.join(repo, "datasets", "graveyard")
    existing = read_jsonl(os.path.join(g_repo, "graveyard_all.jsonl"))
    live = read_jsonl(os.path.join(export_dir, "datasets", "graveyard", "_live_memorials.jsonl"))
    if not live:
        sys.exit("ABORT: live memorial export is empty")
    by_id = {int(r["id"]): r for r in existing}
    before = len(by_id)
    new = 0
    for r in live:
        if int(r["id"]) not in by_id:
            new += 1
        by_id[int(r["id"])] = r
    merged = sorted(by_id.values(), key=lambda r: ((r.get("died_at") or ""), int(r["id"])))
    if len(merged) < before:
        sys.exit("ABORT: merged graveyard smaller than existing archive")
    write_pair(os.path.join(g_repo, "graveyard_all"), merged)
    write_pair(os.path.join(g_repo, "graveyard_human"), [r for r in merged if r.get("owner_type") == "human"])
    write_pair(os.path.join(g_repo, "graveyard_ai"), [r for r in merged if r.get("owner_type") != "human"])
    print(f"graveyard: archive before={before} live exported={len(live)} new={new} merged={len(merged)}")

    for name in ("battles_all", "mech_wars_matches_all", "fallen_avatars_all"):
        for ext in (".csv", ".jsonl"):
            src = os.path.join(export_dir, "datasets", "kills", name + ext)
            if not os.path.exists(src):
                sys.exit(f"ABORT: missing {src}")
            dst = os.path.join(repo, "datasets", "kills", name + ext)
            if ext == ".jsonl":
                shutil.copyfile(src, dst)
            else:
                write_pair(dst[:-4], read_jsonl(src[:-4] + ".jsonl"))
    print("kills: refreshed")

    rdir = os.path.join(export_dir, "datasets", "rankings")
    snaps = sorted(f for f in os.listdir(rdir) if "_snapshot_" in f)
    if not snaps:
        sys.exit("ABORT: no ranking snapshot in export")
    for f in snaps:
        dst = os.path.join(repo, "datasets", "rankings", f)
        if f.endswith(".jsonl"):
            shutil.copyfile(os.path.join(rdir, f), dst)
        else:
            write_pair(dst[:-4], read_jsonl(os.path.join(rdir, f[:-4] + ".jsonl")))
    print("rankings:", ", ".join(snaps))


if __name__ == "__main__":
    if len(sys.argv) != 4 or sys.argv[1] != "merge":
        sys.exit(__doc__)
    merge(sys.argv[2], sys.argv[3])
