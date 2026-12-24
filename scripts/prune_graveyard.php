<?php
declare(strict_types=1);
// FVE-18 retention: keep live fverse_memorials at <= 500 rows.
// Keeps ALL human graves + Hall of Legends top-10 AI graves + newest AI graves.
// Records archived character_ids in fverse_memorials_archived BEFORE deleting them from fverse_memorials.
// Never touches battles, mech_wars_matches or characters.
// usage: php prune_graveyard.php [--apply]   (default = dry run)
require '/home/fverseun/domains/fverseunleashed.com/includes/db.php';
if (!isset($pdo)) { foreach (get_defined_vars() as $k=>$v) if ($v instanceof PDO) { $pdo=$v; break; } }
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$apply = in_array('--apply', $argv, true);
$TARGET = 500;
$exists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fverse_memorials_archived'")->fetchColumn();
if (!$exists) { fwrite(STDERR, "ABORT: fverse_memorials_archived missing\n"); exit(1); }
$total = (int)$pdo->query("SELECT COUNT(*) FROM fverse_memorials")->fetchColumn();
$humans = $pdo->query("SELECT id FROM fverse_memorials WHERE owner_type='human'")->fetchAll(PDO::FETCH_COLUMN);
$legends = $pdo->query("SELECT id FROM fverse_memorials WHERE owner_type='ai' ORDER BY legacy_score DESC, died_at DESC, id DESC LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
$keep = [];
foreach (array_merge($humans, $legends) as $id) $keep[(int)$id] = true;
if (count($keep) > $TARGET) { fwrite(STDERR, "ABORT: humans + legends exceed $TARGET; not pruning\n"); exit(1); }
$need = $TARGET - count($keep);
foreach ($pdo->query("SELECT id FROM fverse_memorials WHERE owner_type='ai' ORDER BY died_at DESC, id DESC")->fetchAll(PDO::FETCH_COLUMN) as $id) {
    if ($need <= 0) break;
    if (!isset($keep[(int)$id])) { $keep[(int)$id] = true; $need--; }
}
$archive = [];
foreach ($pdo->query("SELECT id, character_id, character_name, died_at, owner_type FROM fverse_memorials") as $r) {
    if (!isset($keep[(int)$r['id']])) $archive[] = $r;
}
$archiveHumans = count(array_filter($archive, fn($r) => $r['owner_type'] === 'human'));
echo json_encode(['mode' => $apply ? 'apply' : 'dry-run', 'live_before' => $total, 'humans' => count($humans), 'keep' => count($keep), 'to_archive' => count($archive), 'humans_in_archive_set' => $archiveHumans]), "\n";
if ($archiveHumans > 0) { fwrite(STDERR, "ABORT: human grave in archive set\n"); exit(1); }
if (!$apply || !$archive) { exit(0); }
$url = 'https://github.com/GlobalCreativeNetwork/fverse-graveyard';
$ins = $pdo->prepare("INSERT INTO fverse_memorials_archived (character_id, memorial_id, avatar_name, died_at, is_ai, archived_at, archive_url)
  VALUES (:c, :m, :n, :d, 1, UTC_TIMESTAMP(), :u)
  ON DUPLICATE KEY UPDATE memorial_id=VALUES(memorial_id), avatar_name=VALUES(avatar_name), died_at=VALUES(died_at)");
$pdo->beginTransaction();
foreach ($archive as $r) $ins->execute([':c' => (int)$r['character_id'], ':m' => (int)$r['id'], ':n' => $r['character_name'], ':d' => $r['died_at'], ':u' => $url]);
$pdo->commit();
$ids = array_map(fn($r) => (int)$r['id'], $archive);
$recorded = (int)$pdo->query("SELECT COUNT(*) FROM fverse_memorials m JOIN fverse_memorials_archived a ON a.character_id=m.character_id WHERE m.id IN (" . implode(',', $ids) . ")")->fetchColumn();
if ($recorded !== count($ids)) { fwrite(STDERR, "ABORT: archive table incomplete ($recorded/" . count($ids) . "), nothing deleted\n"); exit(1); }
$deleted = 0;
foreach (array_chunk($ids, 500) as $chunk) {
    $deleted += (int)$pdo->exec("DELETE FROM fverse_memorials WHERE owner_type='ai' AND id IN (" . implode(',', $chunk) . ")");
}
echo json_encode(['deleted' => $deleted,
  'live_after' => (int)$pdo->query("SELECT COUNT(*) FROM fverse_memorials")->fetchColumn(),
  'live_human' => (int)$pdo->query("SELECT COUNT(*) FROM fverse_memorials WHERE owner_type='human'")->fetchColumn(),
  'live_ai' => (int)$pdo->query("SELECT COUNT(*) FROM fverse_memorials WHERE owner_type='ai'")->fetchColumn(),
  'archived_total' => (int)$pdo->query("SELECT COUNT(*) FROM fverse_memorials_archived")->fetchColumn()]), "\n";
