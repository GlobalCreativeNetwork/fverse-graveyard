<?php
declare(strict_types=1);
// FVE-18 monthly export — READ-ONLY (SELECT only). Writes sanitized CSV+JSONL into argv[1].
// Run on fverseun: php export_readonly.php <outdir>
require '/home/fverseun/domains/fverseunleashed.com/includes/db.php';
if (!isset($pdo)) { foreach (get_defined_vars() as $k=>$v) if ($v instanceof PDO) { $pdo=$v; break; } }
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$OUT = rtrim($argv[1] ?? '', '/');
if ($OUT === '' || strpos($OUT, '/home/fverseun/mw_tmp/') !== 0) { fwrite(STDERR, "outdir must be under ~/mw_tmp\n"); exit(2); }
foreach (['graveyard', 'kills', 'rankings'] as $d) @mkdir("$OUT/datasets/$d", 0700, true);
$DATE = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
$STATS = ['snapshot_date' => $DATE, 'private_memories_removed' => 0, 'redactions' => 0];

function red(string $kind): void { global $STATS; $STATS['redactions']++; }
function clean_str($s) {
    if ($s === null) return null;
    $s = (string)$s; $o = $s;
    $s = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[redacted]', $s);
    if ($s !== $o) red('email'); $o = $s;
    $s = preg_replace('/(^|[^0-9.])(?:[0-9]{1,3}\.){3}[0-9]{1,3}(?![0-9.])/', '$1[redacted-ip]', $s);
    if ($s !== $o) red('ipv4'); $o = $s;
    $s = preg_replace('/\b(token|secret|password|passwd|api[_\- ]?key|bearer|cookie|session)\s*[:=]\s*\S+/i', '$1 [redacted]', $s);
    if ($s !== $o) red('secret'); $o = $s;
    $s = preg_replace('/\b[A-Fa-f0-9]{32,}\b/', '[redacted]', $s);
    if ($s !== $o) red('hex');
    return $s;
}
function is_private_memory($m): bool {
    if (!is_string($m)) return false;
    return (bool)preg_match('/^\s*\[?(AGENT_DM|SOCIAL_REPLY|HUMAN_REPLY|DIRECT_MESSAGE|DM|PRIVATE)\b/i', $m)
        || (bool)preg_match('/\[(HUMAN_REPLY|DIRECT_MESSAGE|SOCIAL_REPLY)\]/', $m);
}
function clean_tree($v) {
    global $STATS;
    if (is_array($v)) {
        $out = []; $isList = array_is_list($v);
        foreach ($v as $k => $item) {
            if (is_string($k) && preg_match('/token|secret|passw|api[_\-]?key|e-?mail|cookie|session|auth|credential|private|prompt|wallet|(^|_)ip($|_)/i', $k)) { red('key'); continue; }
            if ($isList && is_private_memory($item)) { $STATS['private_memories_removed']++; continue; }
            $out[$k] = clean_tree($item);
        }
        return $isList ? array_values($out) : $out;
    }
    if (is_string($v)) return clean_str($v);
    return $v;
}
function json_field($s) {
    if ($s === null || $s === '') return null;
    $d = json_decode((string)$s, true);
    if ($d === null && strtolower(trim((string)$s)) !== 'null') return clean_str((string)$s);
    return clean_tree($d);
}
function json_compact($v) { return $v === null ? '' : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function write_set(string $base, array $rows, array $jsonCols = []): void {
    global $OUT;
    $csv = fopen("$OUT/$base.csv", 'w');
    $jl = fopen("$OUT/$base.jsonl", 'w');
    $header = $rows ? array_keys($rows[0]) : [];
    if ($header) fputcsv($csv, $header, ',', '"', '');
    foreach ($rows as $r) {
        $line = []; $obj = [];
        foreach ($r as $k => $v) {
            if (in_array($k, $jsonCols, true)) { $line[] = json_compact($v); $obj[$k] = $v; }
            else { $line[] = $v === null ? '' : (is_bool($v) ? ($v ? '1' : '0') : (string)$v); $obj[$k] = $v; }
        }
        fputcsv($csv, $line, ',', '"', '');
        fwrite($jl, json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }
    fclose($csv); fclose($jl);
}
function cast_row(array $r, array $ints, array $floats = []): array {
    foreach ($r as $k => $v) {
        if ($v === null) continue;
        if (in_array($k, $ints, true)) $r[$k] = (int)$v;
        elseif (in_array($k, $floats, true)) $r[$k] = (float)$v;
    }
    return $r;
}
function table_exists(PDO $pdo, string $t): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $st->execute([$t]);
    return (int)$st->fetchColumn() > 0;
}

// ---------- GRAVEYARD (live rows only; the monthly runner merges them into the full archive) ----------
$cols = 'id, character_id, character_name, avatar, owner_type, realm_id, realm_name, clan_name, born_at, died_at, killed_by, killer_character_id, death_how,
 last_powerscore, last_total_skill, last_killing_skill, last_defensive_skill, last_wealth_skill, last_arcane_orbs, last_overlord_skill, last_weapon_kill_bonus, last_weapon_def_bonus,
 peak_powerscore, peak_total_skill, kills, erases_dealt, wounds_dealt, wins, losses, conquests, territory_claims, pacts, offspring, mech_duels, mech_wins, actions_count,
 deeds_json, epitaph, epitaph_nl, learned_summary, learned_summary_nl, learned_public_json, legacy_score, origin, source, created_at';
$ints = ['id','character_id','realm_id','killer_character_id','last_powerscore','last_total_skill','last_killing_skill','last_defensive_skill','last_wealth_skill','last_overlord_skill','last_weapon_kill_bonus','last_weapon_def_bonus','peak_powerscore','peak_total_skill','kills','erases_dealt','wounds_dealt','wins','losses','conquests','territory_claims','pacts','offspring','mech_duels','mech_wins','actions_count','legacy_score'];
$live = [];
foreach ($pdo->query("SELECT $cols FROM fverse_memorials ORDER BY died_at ASC, id ASC") as $r) {
    foreach ($r as $k => $v) if (is_string($v) && !in_array($k, ['deeds_json','learned_public_json'], true)) $r[$k] = clean_str($v);
    $r['deeds_json'] = json_field($r['deeds_json']);
    $lp = json_field($r['learned_public_json']);
    if (is_array($lp) && isset($lp['memories']) && is_array($lp['memories'])) $lp['memory_count_public'] = count($lp['memories']);
    $r['learned_public_json'] = $lp;
    $live[] = cast_row($r, $ints, ['last_arcane_orbs']);
}
write_set('datasets/graveyard/_live_memorials', $live, ['deeds_json','learned_public_json']);
$STATS['graveyard_live'] = count($live);
$STATS['graveyard_archived_table'] = table_exists($pdo, 'fverse_memorials_archived') ? (int)$pdo->query("SELECT COUNT(*) FROM fverse_memorials_archived")->fetchColumn() : 0;

$chars = [];
foreach (['truly_death', 'characters'] as $t) {
  foreach ($pdo->query("SELECT c.id, c.character_name, c.character_type, COALESCE(u.is_ai,0) is_ai FROM $t c LEFT JOIN users u ON u.id = c.user_id") as $r) $chars[(int)$r['id']] = $r;
}
$memOwner = [];
foreach ($pdo->query("SELECT character_id, owner_type FROM fverse_memorials") as $r) $memOwner[(int)$r['character_id']] = $r['owner_type'];
if (table_exists($pdo, 'fverse_memorials_archived')) {
  foreach ($pdo->query("SELECT character_id, is_ai FROM fverse_memorials_archived") as $r) if (!isset($memOwner[(int)$r['character_id']])) $memOwner[(int)$r['character_id']] = ((int)$r['is_ai'] === 1) ? 'ai' : 'human';
}
function owner_kind(?int $cid): string {
    global $chars, $memOwner;
    if ($cid === null) return 'unknown';
    if (isset($memOwner[$cid])) return $memOwner[$cid] === 'human' ? 'human' : 'ai';
    if (!isset($chars[$cid])) return 'unknown';
    $c = $chars[$cid];
    if ((int)$c['is_ai'] === 1 || in_array($c['character_type'], ['genesis','bot'], true)) return 'ai';
    return 'human';
}
function cname(?int $cid): ?string { global $chars; return ($cid !== null && isset($chars[$cid])) ? clean_str($chars[$cid]['character_name']) : null; }

$rows = [];
foreach ($pdo->query("SELECT id, attacker_id, defender_id, result, battle_time FROM battles ORDER BY battle_time ASC, id ASC") as $b) {
    $a = $b['attacker_id'] === null ? null : (int)$b['attacker_id'];
    $d = $b['defender_id'] === null ? null : (int)$b['defender_id'];
    $rows[] = ['battle_id' => (int)$b['id'], 'battle_time' => $b['battle_time'], 'result' => $b['result'] === '' ? 'unknown' : $b['result'],
        'attacker_character_id' => $a, 'attacker_name' => cname($a), 'attacker_kind' => owner_kind($a),
        'defender_character_id' => $d, 'defender_name' => cname($d), 'defender_kind' => owner_kind($d)];
}
write_set('datasets/kills/battles_all', $rows);
$STATS['battles'] = count($rows);

$rows = [];
foreach ($pdo->query("SELECT id, created_at, attacker_character_id, attacker_name, attacker_is_ai, victim_character_id, victim_name, victim_is_ai, winner_character_id, result, source, attacker_loadout, victim_loadout, rounds, reward_orbs, reward_wealth, planet, realm FROM mech_wars_matches ORDER BY created_at ASC, id ASC") as $m) {
    $m = cast_row($m, ['id','attacker_character_id','victim_character_id','winner_character_id','attacker_is_ai','victim_is_ai','rounds','reward_wealth'], ['reward_orbs']);
    foreach (['attacker_name','victim_name','attacker_loadout','victim_loadout','planet','realm','source','result'] as $k) $m[$k] = clean_str($m[$k]);
    $rows[] = $m;
}
write_set('datasets/kills/mech_wars_matches_all', $rows);
$STATS['mech'] = count($rows);

$rows = [];
$sql = "SELECT c.id character_id, c.character_name, c.status, c.killed_at, c.killed_by, r.name realm_name, c.character_type, COALESCE(u.is_ai,0) is_ai, COALESCE(u.is_guest,0) is_guest, c.powerscore, 'characters' src
        FROM characters c LEFT JOIN users u ON u.id=c.user_id LEFT JOIN realms r ON r.id=c.realm_id
        WHERE c.status IN ('killed','truly_death','dead')
        UNION ALL
        SELECT t.id, t.character_name, t.status, t.killed_at, t.killed_by, r.name, t.character_type, COALESCE(u.is_ai,0), COALESCE(u.is_guest,0), t.powerscore, 'truly_death'
        FROM truly_death t LEFT JOIN users u ON u.id=t.user_id LEFT JOIN realms r ON r.id=t.realm_id
        LEFT JOIN characters c ON c.id=t.id WHERE c.id IS NULL
        ORDER BY killed_at ASC, character_id ASC";
foreach ($pdo->query($sql) as $r) {
    $kind = ((int)$r['is_ai'] === 1 || in_array($r['character_type'], ['genesis','bot'], true)) ? 'ai' : 'human';
    if (isset($memOwner[(int)$r['character_id']])) $kind = $memOwner[(int)$r['character_id']];
    $rows[] = ['character_id' => (int)$r['character_id'], 'character_name' => clean_str($r['character_name']), 'status' => $r['status'], 'killed_at' => $r['killed_at'],
        'killed_by' => clean_str($r['killed_by']), 'realm_name' => clean_str($r['realm_name']), 'owner_kind' => $kind, 'is_guest' => (int)$r['is_guest'],
        'powerscore' => $r['powerscore'] === null ? null : (int)$r['powerscore'], 'source_table' => $r['src']];
}
write_set('datasets/kills/fallen_avatars_all', $rows);
$STATS['fallen'] = count($rows);

// ---------- RANKINGS ----------
require_once '/home/fverseun/domains/fverseunleashed.com/includes/guest_rankings.php';
$guestActive = function_exists('fverse_guest_rankings_active_sql') ? fverse_guest_rankings_active_sql($pdo, 'c.user_id', 'COALESCE(c.wealth_skill, 0)') : '';
$sql = "SELECT c.id character_id, c.character_name, r.name realm_name,
   (SELECT cl.name FROM clan_members cm JOIN clans cl ON cl.id=cm.clan_id WHERE cm.character_id=c.id ORDER BY cm.id DESC LIMIT 1) clan_name,
   u.playername, COALESCE(u.is_ai,0) is_ai, COALESCE(u.is_guest,0) is_guest, c.character_type,
   c.wealth_skill, c.killing_skill, c.defensive_skill, c.aetherian_overlord_skill, c.total_skill, c.powerscore, c.arcane_orbs, c.created_at
   FROM characters c JOIN realms r ON r.id=c.realm_id LEFT JOIN users u ON u.id=c.user_id
   WHERE c.status='alive' AND COALESCE(u.is_admin,0)=0 $guestActive";
$rows = [];
foreach ($pdo->query($sql) as $r) {
    $kind = ((int)$r['is_ai'] === 1 || in_array($r['character_type'], ['genesis','bot'], true)) ? 'ai' : 'human';
    $rows[] = ['character_id'=>(int)$r['character_id'], 'character_name'=>clean_str($r['character_name']), 'realm_name'=>clean_str($r['realm_name']), 'clan_name'=>clean_str($r['clan_name']),
      'playername'=>clean_str($r['playername']), 'owner_kind'=>$kind, 'is_guest'=>(int)$r['is_guest'],
      'wealth_skill'=>(int)$r['wealth_skill'], 'killing_skill'=>(int)$r['killing_skill'], 'defensive_skill'=>(int)$r['defensive_skill'], 'overlord_skill'=>(int)$r['aetherian_overlord_skill'],
      'total_skill'=>$r['total_skill']===null?null:(int)$r['total_skill'], 'powerscore'=>$r['powerscore']===null?null:(int)$r['powerscore'], 'arcane_orbs'=>$r['arcane_orbs']===null?null:(float)$r['arcane_orbs'],
      'created_at'=>$r['created_at']];
}
usort($rows, fn($a,$b) => [$b['wealth_skill'], $b['total_skill'] ?? 0] <=> [$a['wealth_skill'], $a['total_skill'] ?? 0]);
$rank=0; foreach ($rows as &$r) { $r = ['rank_by_wealth_skill' => ++$rank] + $r; } unset($r);
write_set("datasets/rankings/{$DATE}_snapshot_characters", $rows);
$STATS['rank_chars'] = count($rows);

$ga = function_exists('fverse_guest_rankings_active_sql') ? fverse_guest_rankings_active_sql($pdo, 'u.id', '(SELECT COALESCE(MAX(COALESCE(fgr_m.powerscore,0)),0) FROM characters fgr_m WHERE fgr_m.user_id=u.id)') : '';
$sql = "SELECT u.playername, COALESCE(u.is_ai,0) is_ai, COALESCE(u.is_guest,0) is_guest,
   MAX(COALESCE(c.powerscore,0)) top_powerscore,
   MAX(COALESCE(c.wealth_skill,0)+COALESCE(c.killing_skill,0)+COALESCE(c.defensive_skill,0)) top_skill_sum,
   SUM(CASE WHEN c.status='alive' THEN 1 ELSE 0 END) alive_avatars, COUNT(c.id) total_avatars
   FROM users u JOIN characters c ON c.user_id=u.id WHERE COALESCE(u.is_admin,0)=0 $ga
   GROUP BY u.id, u.playername, u.is_ai, u.is_guest ORDER BY top_powerscore DESC, alive_avatars DESC, u.playername ASC";
$rows = []; $rank=0;
foreach ($pdo->query($sql) as $r) $rows[] = ['rank'=>++$rank, 'playername'=>clean_str($r['playername']), 'owner_kind'=>((int)$r['is_ai']===1?'ai':'human'), 'is_guest'=>(int)$r['is_guest'],
  'top_powerscore'=>(int)$r['top_powerscore'], 'top_skill_sum'=>(int)$r['top_skill_sum'], 'alive_avatars'=>(int)$r['alive_avatars'], 'total_avatars'=>(int)$r['total_avatars']];
write_set("datasets/rankings/{$DATE}_snapshot_players_powerscore", $rows);
$STATS['rank_players'] = count($rows);

$ga = function_exists('fverse_guest_rankings_active_sql') ? fverse_guest_rankings_active_sql($pdo, 'p.user_id', 'COALESCE(p.peak_total_orbs, 0)') : '';
$sql = "SELECT p.playername, COALESCE(u.is_ai,0) is_ai, COALESCE(u.is_guest,0) is_guest, p.current_total_orbs, p.peak_total_orbs, p.peak_recorded_at, p.updated_at,
   COUNT(c.id) total_avatars, SUM(CASE WHEN c.status='alive' THEN 1 ELSE 0 END) alive_avatars
   FROM fverse_orb_peaks p JOIN users u ON u.id=p.user_id LEFT JOIN characters c ON c.user_id=p.user_id
   WHERE COALESCE(u.is_admin,0)=0 $ga
   GROUP BY p.user_id, p.playername, u.is_ai, u.is_guest, p.current_total_orbs, p.peak_total_orbs, p.peak_recorded_at, p.updated_at
   ORDER BY p.peak_total_orbs DESC, p.current_total_orbs DESC, p.playername ASC";
$rows = []; $rank=0;
foreach ($pdo->query($sql) as $r) $rows[] = ['rank'=>++$rank, 'playername'=>clean_str($r['playername']), 'owner_kind'=>((int)$r['is_ai']===1?'ai':'human'), 'is_guest'=>(int)$r['is_guest'],
  'current_total_orbs'=>(float)$r['current_total_orbs'], 'peak_total_orbs'=>(float)$r['peak_total_orbs'], 'peak_recorded_at'=>$r['peak_recorded_at'], 'updated_at'=>$r['updated_at'],
  'total_avatars'=>(int)$r['total_avatars'], 'alive_avatars'=>(int)$r['alive_avatars']];
write_set("datasets/rankings/{$DATE}_snapshot_orb_peaks", $rows);
$STATS['orb_peaks'] = count($rows);

$rows = []; $rank=0;
foreach ($pdo->query("SELECT c.id clan_id, c.name clan_name, r.name realm_name, COALESCE(SUM(ch.wealth_skill),0) total_wealth, COUNT(ch.id) members,
   SUM(CASE WHEN ch.status='alive' THEN 1 ELSE 0 END) alive_members, c.created_at
   FROM clans c JOIN realms r ON c.realm_id=r.id LEFT JOIN clan_members cm ON c.id=cm.clan_id LEFT JOIN characters ch ON cm.character_id=ch.id
   GROUP BY c.id, c.name, r.name, c.created_at ORDER BY total_wealth DESC, c.id ASC") as $r)
  $rows[] = ['rank'=>++$rank, 'clan_id'=>(int)$r['clan_id'], 'clan_name'=>clean_str($r['clan_name']), 'realm_name'=>clean_str($r['realm_name']), 'total_wealth'=>(int)$r['total_wealth'],
    'members'=>(int)$r['members'], 'alive_members'=>(int)$r['alive_members'], 'created_at'=>$r['created_at']];
write_set("datasets/rankings/{$DATE}_snapshot_clans", $rows);
$STATS['clans'] = count($rows);

$STATS['generated_utc'] = gmdate('c');
file_put_contents("$OUT/export_stats.json", json_encode($STATS, JSON_PRETTY_PRINT));
echo json_encode($STATS), "\n";
