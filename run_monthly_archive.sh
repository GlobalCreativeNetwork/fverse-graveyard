#!/usr/bin/env bash
# Monthly Fverse open-dataset archive + live graveyard retention.
# Run on Anubis:  ~/fverse-graveyard-work/run_monthly_archive.sh            (export, audit, push, then prune)
#                 ~/fverse-graveyard-work/run_monthly_archive.sh --no-prune (export, audit, push only)
#                 ~/fverse-graveyard-work/run_monthly_archive.sh --dry-run  (export, audit; no push, no prune)
# Requires: ssh alias "vimexx" -> fverseun, gh logged in as GlobalCreativeNetwork.
set -euo pipefail

REPO_DIR="$HOME/fverse-graveyard-work"
SCRIPTS="$REPO_DIR/scripts"
REMOTE_TMP="mw_tmp/fve18_monthly"
PRUNE=1; PUSH=1
for a in "$@"; do
  case "$a" in
    --no-prune) PRUNE=0 ;;
    --dry-run) PUSH=0; PRUNE=0 ;;
    *) echo "unknown option: $a" >&2; exit 2 ;;
  esac
done

log() { printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S %Z')" "$*"; }

WHO=$(ssh -o BatchMode=yes vimexx 'whoami')
[ "$WHO" = "fverseun" ] || { echo "ABORT: ssh fverseun is '$WHO', expected fverseun" >&2; exit 1; }

cd "$REPO_DIR"
git fetch -q origin
git checkout -q main
git pull -q --ff-only origin main

WORK=$(mktemp -d /tmp/fve18-monthly.XXXXXX)
trap 'rm -rf "$WORK"; ssh -o BatchMode=yes vimexx "rm -rf ~/$REMOTE_TMP" >/dev/null 2>&1 || true' EXIT

log "1/4 export (read-only) from fverseun"
ssh -o BatchMode=yes vimexx "rm -rf ~/$REMOTE_TMP && mkdir -p ~/$REMOTE_TMP/out && chmod 700 ~/$REMOTE_TMP"
scp -q "$SCRIPTS/export_readonly.php" "fverseun:$REMOTE_TMP/export_readonly.php"
ssh -o BatchMode=yes vimexx "php ~/$REMOTE_TMP/export_readonly.php /home/fverseun/$REMOTE_TMP/out"
ssh -o BatchMode=yes vimexx "cd ~/$REMOTE_TMP/out && tar cf - ." | tar xf - -C "$WORK"

log "merge into repo (graveyard history is cumulative)"
python3 "$SCRIPTS/export_and_prune.py" merge "$WORK" "$REPO_DIR"
python3 "$SCRIPTS/build_manifest.py" "$REPO_DIR"

log "2/4 PII & secret audit"
if ! python3 "$SCRIPTS/pii_audit.py"; then
  echo "ABORT: PII audit failed; nothing committed, nothing pruned" >&2
  git checkout -q -- . ; git clean -fdq datasets
  exit 1
fi

if [ "$PUSH" = 1 ]; then
  log "3/4 commit + push"
  git add -A
  if ! git diff --cached --quiet; then
    git -c user.name='GlobalCreativeNetwork' -c user.email='GlobalCreativeNetwork@users.noreply.github.com' \
      commit -q -m "Monthly open-dataset update $(date '+%Y-%m-%d')"
    git push -q origin main
  else
    log "no dataset changes to commit"
  fi
  LOCAL=$(git rev-parse HEAD)
  REMOTE=$(git ls-remote origin refs/heads/main | cut -f1)
  [ "$LOCAL" = "$REMOTE" ] || { echo "ABORT: push not verified (local $LOCAL vs remote $REMOTE); not pruning" >&2; exit 1; }
  log "push verified: $LOCAL"
else
  log "dry-run: skipping push"
  git status --short
fi

if [ "$PRUNE" = 1 ]; then
  log "4/4 prune live graveyard to 500 (after verified push)"
  BK="mw_backups_offweb/graveyard-monthly-$(date '+%Y%m%d-%H%M%S')"
  scp -q "$SCRIPTS/prune_graveyard.php" "fverseun:$REMOTE_TMP/prune_graveyard.php"
  ssh -o BatchMode=yes vimexx "php ~/$REMOTE_TMP/prune_graveyard.php"          # dry run report
  ssh -o BatchMode=yes vimexx "mkdir -p ~/$BK && php -r '
    require \"/home/fverseun/domains/fverseunleashed.com/includes/db.php\";
    if (!isset(\$pdo)) { foreach (get_defined_vars() as \$k=>\$v) if (\$v instanceof PDO) { \$pdo=\$v; break; } }
    \$gz = gzopen(\"/home/fverseun/$BK/fverse_memorials_before_prune.jsonl.gz\", \"wb9\");
    foreach (\$pdo->query(\"SELECT * FROM fverse_memorials\", PDO::FETCH_ASSOC) as \$r) gzwrite(\$gz, json_encode(\$r, JSON_UNESCAPED_UNICODE) . \"\n\");
    gzclose(\$gz); echo \"backup ~/$BK\n\";'"
  ssh -o BatchMode=yes vimexx "php ~/$REMOTE_TMP/prune_graveyard.php --apply"
else
  log "prune skipped"
fi
log "done"
