<?php
/*
 * Contrôle du pointage (lecture seule) et réparation, enseignante par enseignante, des séances pointées
 * déplacées par l'outil provisoire de remise à plat du planning (2026.11.14.6).
 * Règle : une séance pointée ne change jamais de date. Toute séance dont l'heure de début est postérieure
 * à son pointage a donc été déplacée après coup.
 */
const POINTED = [ST_FAITE, ST_ABSENT, ST_JUSTIF];
/** Copie protégée de la sauvegarde faite juste avant l'outil provisoire (le ménage des 30 jours ne la supprime pas). */
const REALIGN_BACKUP_KEEP = 'avant-outil-provisoire.sql.gz';

function marked_by_label(?string $by): string
{
    return match ($by) {
        'enseignante' => "par l'enseignante", 'administration' => "par l'administration", 'famille' => 'par la famille',
        'automatique' => 'automatiquement', default => 'auteur non enregistré',
    };
}
/** Horodatage local du début d'une séance. */
function session_start_ts(array $s): int { return strtotime(sprintf('%s %02d:%02d:00', $s['date'], intdiv((int) $s['start_min'], 60), (int) $s['start_min'] % 60)); }

/** Séances pointées dont le début est après le pointage (impossible normalement : déplacées après coup). */
function pointage_anomalies(?int $tid = null): array
{
    $w = 's.status IN (?, ?, ?) AND s.marked_at IS NOT NULL'; $a = POINTED;
    if ($tid) { $w .= ' AND s.teacher_id = ?'; $a[] = $tid; }
    $out = [];
    foreach (rows("SELECT s.*, st.name sname, t.name tname FROM sessions s JOIN students st ON st.id = s.student_id JOIN teachers t ON t.id = s.teacher_id WHERE $w ORDER BY s.date, s.start_min", $a) as $s)
        if (session_start_ts($s) > strtotime($s['marked_at'] . ' UTC')) { $s['future'] = session_start_ts($s) > time(); $out[] = $s; }
    return $out;
}
/** Par enseignante : séances pointées déplacées, dont datées dans le futur, et pointages sans auteur. */
function pointage_summary(): array
{
    $by = [];
    foreach (rows('SELECT id, name FROM teachers ORDER BY name') as $t) $by[(int) $t['id']] = ['id' => (int) $t['id'], 'name' => $t['name'], 'moved' => 0, 'future' => 0, 'noauthor' => 0, 'restore' => 0];
    foreach (pointage_anomalies() as $s) { if (!isset($by[(int) $s['teacher_id']])) continue; $by[(int) $s['teacher_id']]['moved']++; if ($s['future']) $by[(int) $s['teacher_id']]['future']++; }
    foreach (rows('SELECT teacher_id, COUNT(*) n FROM sessions WHERE status IN (?, ?, ?) AND marked_by IS NULL GROUP BY teacher_id', POINTED) as $r)
        if (isset($by[(int) $r['teacher_id']])) $by[(int) $r['teacher_id']]['noauthor'] = (int) $r['n'];
    $rb = realign_backup();
    if ($rb) foreach (realign_moved_sessions(null, $rb) as $m) if (isset($by[(int) $m['teacher_id']])) $by[(int) $m['teacher_id']]['restore']++;
    return array_values($by);
}

/** L'outil provisoire : quand il a tourné (UTC) et la sauvegarde faite juste avant (copie protégée). null s'il n'a jamais tourné. */
function realign_backup(): ?array
{
    $l = row("SELECT * FROM audit_log WHERE action = 'outil_realignement' ORDER BY id LIMIT 1");
    if (!$l) return null;
    $keep = STORAGE . '/backups/' . REALIGN_BACKUP_KEEP;
    // la copie protégée doit venir de la sauvegarde notée dans le journal (sinon elle est refaite)
    if (preg_match('/sauvegarde (yasmo-[\d-]+\.sql\.gz)/', (string) $l['detail'], $m) && (!is_file($keep) || setting('realign_backup_src', '') !== $m[1]) && is_file(STORAGE . '/backups/' . $m[1])) {
        if (@copy(STORAGE . '/backups/' . $m[1], $keep)) set_setting('realign_backup_src', $m[1]);
    }
    return ['at' => $l['at'], 'path' => is_file($keep) ? $keep : null];
}
/**
 * Séances pointées avant l'outil et dont la date ou l'heure a changé depuis : [id, teacher_id, date, start_min, orig_date, orig_start, …].
 * Lit la sauvegarde d'avant l'outil (lecture seule).
 */
function realign_moved_sessions(?int $tid, ?array $rb = null): array
{
    $rb = $rb ?? realign_backup();
    if (!$rb || !$rb['path']) return [];
    static $cache = [];
    if (!isset($cache[$rb['path']])) { require_once APP . '/backup_compare.php'; $cache[$rb['path']] = backup_read($rb['path'], ['sessions'])['sessions']; }
    $orig = $cache[$rb['path']];
    // pointées avant l'outil (ou importées sans date de pointage)
    $w = 's.status IN (?, ?, ?) AND (s.marked_at IS NULL OR s.marked_at < ?)'; $a = array_merge(POINTED, [$rb['at']]);
    if ($tid) { $w .= ' AND s.teacher_id = ?'; $a[] = $tid; }
    $out = [];
    foreach (rows("SELECT s.*, st.name sname FROM sessions s JOIN students st ON st.id = s.student_id WHERE $w ORDER BY s.date, s.start_min", $a) as $s) {
        $o = $orig[(int) $s['id']] ?? null;
        if (!$o || !in_array($o['status'], POINTED, true) || ($o['date'] === $s['date'] && (int) $o['start_min'] === (int) $s['start_min'])) continue;
        $s['orig_date'] = $o['date']; $s['orig_start'] = (int) $o['start_min'];
        // la vraie date doit précéder le pointage (ou l'outil, pour une séance importée) : sinon, à voir à la main
        if (session_start_ts(['date' => $o['date'], 'start_min' => $o['start_min']]) > strtotime(($s['marked_at'] ?: $rb['at']) . ' UTC')) continue;
        $out[] = $s;
    }
    return $out;
}

/** Ce que ferait la réparation pour une enseignante, sans rien modifier. */
function pointage_repair_plan(int $tid): array
{
    $rb = realign_backup();
    $plan = ['restore' => [], 'manual' => [], 'replace' => [], 'blocked' => [], 'backup' => (bool) ($rb['path'] ?? null), 'realign_at' => $rb['at'] ?? null];
    $moved = realign_moved_sessions($tid, $rb);
    $ids = array_column($moved, 'id');
    foreach (pointage_anomalies($tid) as $s) if (!in_array($s['id'], $ids)) $plan['manual'][] = $s;   // déplacées sans trace dans la sauvegarde : à voir à la main
    if (!$moved) return $plan;
    $plan['restore'] = $moved;
    foreach ($moved as $s) foreach ([$s['date'], $s['orig_date']] as $d)
        if (payroll_closed(substr($d, 0, 7), $tid)) $plan['blocked'][substr($d, 0, 7)] = month_label(substr($d, 0, 7));
    // Séances prévues replacées, forfait par forfait, sur les créneaux libérés à partir du jour où l'outil a tourné
    $from = date('Y-m-d', strtotime($rb['at'] . ' UTC'));
    foreach (array_unique(array_map(fn($s) => (int) $s['package_id'], $moved)) as $pid) {
        $r = package_replan($pid, $from, $moved, false);
        if ($r) $plan['replace'][$pid] = $r;
    }
    return $plan;
}
/**
 * Replace les séances prévues d'un forfait (non issues d'un report) sur les créneaux de sa programmation à partir de $from,
 * dans l'ordre, en sautant les créneaux déjà pris par une autre séance de l'inscription et les jours bloqués.
 * $moved : séances pointées qui retrouvent leur date d'origine (leur place actuelle se libère).
 * Renvoie [élève, [id => [ancienne date, ancien début, nouvelle date, nouveau début]]] ou null si rien ne bouge.
 */
function package_replan(int $pid, string $from, array $moved, bool $apply): ?array
{
    $p = row('SELECT * FROM packages WHERE id = ?', [$pid]);
    if (!$p || ($p['kind'] ?? '') === 'regularisation') return null;
    $sch = row('SELECT * FROM schedules WHERE package_id = ? ORDER BY id DESC LIMIT 1', [$pid]);
    $slots = $sch ? (json_decode((string) $sch['slots'], true) ?: []) : [];
    if (!$slots) return null;
    $by = [];
    foreach ($slots as $sl) $by[(int) $sl['jour']][] = (int) $sl['debut'];
    foreach ($by as &$hs) sort($hs);
    unset($hs);
    $toMove = rows('SELECT * FROM sessions WHERE package_id = ? AND status = ? AND date >= ? AND rescheduled_from IS NULL ORDER BY date, start_min, id', [$pid, ST_PREVUE, $from]);
    if (!$toMove) return null;
    $moveIds = array_map('intval', array_column($toMove, 'id'));
    // créneaux occupés après réparation : toutes les autres séances de l'inscription, aux dates d'origine pour celles qui sont restaurées
    $orig = [];
    foreach ($moved as $m) $orig[(int) $m['id']] = [$m['orig_date'], (int) $m['orig_start']];
    $taken = [];
    foreach (rows('SELECT id, date, start_min, status FROM sessions WHERE enrollment_id = ? AND date >= ?', [(int) $p['enrollment_id'], add_days($from, -60)]) as $x) {
        if (in_array((int) $x['id'], $moveIds, true)) continue;
        [$d, $st] = $orig[(int) $x['id']] ?? [$x['date'], (int) $x['start_min']];
        $taken["$d|$st"] = true;
    }
    $tid = (int) $sch['teacher_id'];
    $changes = [];
    $i = 0;
    for ($d = $from, $g = 0; $i < count($toMove) && $g < 4000; $d = add_days($d, 1), $g++) {
        if (!isset($by[wd($d)]) || date_blocked($tid, (int) $p['enrollment_id'], $d)) continue;
        foreach ($by[wd($d)] as $st) {
            if ($i >= count($toMove)) break;
            if (isset($taken["$d|$st"])) continue;
            $x = $toMove[$i++];
            if ($x['date'] !== $d || (int) $x['start_min'] !== $st) $changes[(int) $x['id']] = [$x['date'], (int) $x['start_min'], $d, $st];
        }
    }
    if (!$changes) return null;
    if ($apply) foreach ($changes as $id => $c) q('UPDATE sessions SET date = ?, start_min = ? WHERE id = ?', [$c[2], $c[3], $id]);
    return ['student' => (string) val('SELECT st.name FROM students st JOIN enrollments e ON e.student_id = st.id WHERE e.id = ?', [(int) $p['enrollment_id']]), 'changes' => $changes];
}
/** Répare le pointage d'une enseignante : sauvegarde, séances pointées remises à leur date d'origine, séances prévues replacées. */
function pointage_repair(int $tid): array
{
    $plan = pointage_repair_plan($tid);
    if (!$plan['restore']) throw new RuntimeException('Rien à réparer pour cette enseignante.');
    if ($plan['blocked']) throw new RuntimeException('Mois de salaires clôturé (' . implode(', ', $plan['blocked']) . ') : rouvrez-le dans Salaires avant de réparer.');
    require_once APP . '/backup.php';
    $backup = basename(backup_now());
    $rb = realign_backup();
    $from = date('Y-m-d', strtotime($rb['at'] . ' UTC'));
    $nPrev = 0;
    tx(function () use ($plan, $from, &$nPrev) {
        foreach ($plan['restore'] as $s) q('UPDATE sessions SET date = ?, start_min = ? WHERE id = ?', [$s['orig_date'], $s['orig_start'], $s['id']]);
        foreach (array_unique(array_map(fn($s) => (int) $s['package_id'], $plan['restore'])) as $pid) {
            $r = package_replan($pid, $from, $plan['restore'], true);
            $nPrev += $r ? count($r['changes']) : 0;
        }
    });
    $name = (string) val('SELECT name FROM teachers WHERE id = ?', [$tid]);
    audit('pointage_repare', "$name : " . count($plan['restore']) . " séance(s) pointée(s) remise(s) à leur date, $nPrev séance(s) prévue(s) replacée(s) · sauvegarde $backup");
    return [count($plan['restore']) . ' séance(s) pointée(s) remise(s) à leur vraie date', $nPrev . ' séance(s) prévue(s) replacée(s) sur les créneaux libérés', "Sauvegarde faite avant : $backup"];
}

/* ---------- groupes et binômes : séances à venir qui ne tombent plus au même moment ---------- */
/** Groupes dont les séances prévues à venir ne coïncident plus d'un élève à l'autre (fenêtre de 6 semaines, jusqu'à la fin du forfait le plus court). */
function groups_desync(): array
{
    $out = [];
    $to0 = add_days(today(), 42);
    foreach (rows("SELECT g.id, g.code, t.name tname FROM class_groups g LEFT JOIN teachers t ON t.id = g.teacher_id ORDER BY g.code") as $g) {
        $mem = rows("SELECT e.id eid, st.name FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.group_id = ? AND e.status = 'Active' ORDER BY st.name", [$g['id']]);
        if (count($mem) < 2) continue;
        $sets = []; $to = $to0;
        foreach ($mem as $m) {
            $ks = array_map(fn($x) => $x['date'] . '|' . $x['start_min'], rows('SELECT date, start_min FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? ORDER BY date, start_min', [$m['eid'], ST_PREVUE, today()]));
            $sets[$m['eid']] = $ks;
            $last = $ks ? explode('|', end($ks))[0] : today();
            if ($last < $to) $to = $last;
        }
        $in = fn($k) => explode('|', $k)[0] <= $to;
        $diff = [];
        foreach ($mem as $m) {
            $mine = array_filter($sets[$m['eid']], $in);
            $others = array_merge(...array_values(array_diff_key($sets, [$m['eid'] => 1])));
            $only = array_values(array_diff($mine, $others));
            if ($only) $diff[] = ['eid' => (int) $m['eid'], 'name' => $m['name'], 'only' => $only];
        }
        if ($diff) $out[] = ['id' => (int) $g['id'], 'code' => $g['code'], 'tname' => (string) $g['tname'], 'members' => $diff];
    }
    return $out;
}
/** Inscriptions Binôme ou Collectif actives rattachées à aucun groupe : chaque élève y est traité comme seul. */
function group_type_without_group(): array
{
    return rows("SELECT e.id, e.code, e.type, st.name FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status = 'Active' AND e.type IN ('Binôme', 'Collectif') AND (e.group_id IS NULL OR e.group_id = 0) ORDER BY st.name");
}
/** Ce que ferait le réalignement d'un groupe : les séances prévues à venir de chaque élève replacées dans l'ordre sur les créneaux du groupe. */
function group_resync_plan(int $gid, bool $apply = false): array
{
    $plan = [];
    foreach (rows("SELECT DISTINCT s.package_id FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.group_id = ? AND e.status = 'Active' AND s.status = ? AND s.date >= ?", [$gid, ST_PREVUE, today()]) as $r) {
        $x = package_replan((int) $r['package_id'], today(), [], $apply);
        if ($x) $plan[(int) $r['package_id']] = $x;
    }
    return $plan;
}
function group_resync(int $gid): string
{
    $g = row('SELECT * FROM class_groups WHERE id = ?', [$gid]);
    if (!$g) throw new RuntimeException('Groupe introuvable.');
    if (!group_resync_plan($gid)) throw new RuntimeException('Rien à réaligner pour ce groupe.');
    require_once APP . '/backup.php';
    $backup = basename(backup_now());
    $plan = tx(fn() => group_resync_plan($gid, true));
    $n = array_sum(array_map(fn($x) => count($x['changes']), $plan));
    audit('groupe_realigne', $g['code'] . " : $n séance(s) prévue(s) replacée(s) · sauvegarde $backup");
    return 'Groupe ' . $g['code'] . " réaligné : $n séance(s) prévue(s) replacée(s) sur les créneaux du groupe. Sauvegarde faite avant : $backup.";
}

/* ---------- deux séances au même moment pour un élève ---------- */
/**
 * Séances prévues en double : au même moment qu'une autre séance du même élève (pointée, absence justifiée, reportée,
 * ou prévue d'un forfait antérieur). Causes : l'outil provisoire (forfaits d'un même élève tous replacés au 1/11)
 * et le recalcul après changement de date de début de la version 2026.11.17.6 (créneau d'une séance reportée recréé).
 */
function recreated_duplicates(): array
{
    return rows('SELECT s.*, st.name sname, t.name tname, (SELECT r.status FROM sessions r WHERE r.enrollment_id = s.enrollment_id AND r.date = s.date AND r.start_min = s.start_min AND r.id <> s.id
            AND r.status IN (?, ?, ?, ?, ?) AND (r.status <> ? OR r.package_id < s.package_id OR (r.package_id = s.package_id AND r.id < s.id)) LIMIT 1) other
        FROM sessions s JOIN students st ON st.id = s.student_id JOIN teachers t ON t.id = s.teacher_id
        WHERE s.status = ? AND EXISTS (SELECT 1 FROM sessions r WHERE r.enrollment_id = s.enrollment_id AND r.date = s.date AND r.start_min = s.start_min AND r.id <> s.id
            AND r.status IN (?, ?, ?, ?, ?) AND (r.status <> ? OR r.package_id < s.package_id OR (r.package_id = s.package_id AND r.id < s.id)))
        ORDER BY t.name, st.name, s.date', [ST_PREVUE, ST_FAITE, ST_ABSENT, ST_JUSTIF, ST_REPORTEE, ST_PREVUE, ST_PREVUE, ST_PREVUE, ST_FAITE, ST_ABSENT, ST_JUSTIF, ST_REPORTEE, ST_PREVUE]);
}
/** Retire ces doublons (sauvegarde avant) ; les forfaits concernés retrouvent leurs séances en fin de forfait. */
function remove_recreated_duplicates(): string
{
    $dups = recreated_duplicates();
    if (!$dups) throw new RuntimeException('Aucune séance en double.');
    require_once APP . '/backup.php';
    $backup = basename(backup_now());
    tx(function () use ($dups) {
        foreach ($dups as $d) q('DELETE FROM sessions WHERE id = ? AND status = ?', [$d['id'], ST_PREVUE]);
        foreach (array_unique(array_map(fn($d) => (int) $d['package_id'], $dups)) as $pid) rebalance_package($pid);
    });
    audit('doublons_retires', count($dups) . " séance(s) prévue(s) en double retirée(s) · sauvegarde $backup");
    return count($dups) . ' séance(s) en double retirée(s) ; les forfaits concernés retrouvent leurs séances en fin de forfait. Sauvegarde faite avant : ' . $backup . '.';
}

/* ---------- essais en binôme : le même élève deux fois ---------- */
/** Paires d'essais d'une même séance commune pour le même élève (même demande, ou même nom et même numéro), hors annulés. */
function trial_duplicate_members(): array
{
    return rows("SELECT a.id a_id, a.code a_code, a.date a_date, a.start_min a_start, a.status a_status, a.paid a_paid, b.id b_id, b.code b_code, b.date b_date, b.start_min b_start, b.status b_status, b.paid b_paid, a.name
        FROM trials a JOIN trials b ON b.id > a.id AND COALESCE(b.joint_of, b.id) = COALESCE(a.joint_of, a.id)
        WHERE a.status <> ? AND b.status <> ? AND ((a.request_id IS NOT NULL AND a.request_id = b.request_id) OR (LOWER(TRIM(a.name)) = LOWER(TRIM(b.name)) AND a.phone = b.phone))
        ORDER BY a.date DESC", [ST_ANNULEE, ST_ANNULEE]);
}

/* ---------- réparation du statut « Absence non justifiée » coupé par la base (v39) ---------- */
const ST_ABSENT_CUT = 'Absence non justifié';
/** Rétablit le statut exact et garde un rapport : mois de salaire déjà clôturés concernés, forfaits devenus trop remplis. */
function absent_status_repair(): array
{
    $rows = rows('SELECT s.id, s.code, s.date, s.teacher_id, s.package_id, s.minutes, st.name sn, t.name tn FROM sessions s LEFT JOIN students st ON st.id = s.student_id LEFT JOIN teachers t ON t.id = s.teacher_id WHERE s.status = ? ORDER BY s.date', [ST_ABSENT_CUT]);
    if (!$rows) return ['n' => 0];
    q('UPDATE sessions SET status = ? WHERE status = ?', [ST_ABSENT, ST_ABSENT_CUT]);
    $closed = []; $over = [];
    foreach ($rows as $r) {
        $m = substr((string) $r['date'], 0, 7);
        if ($r['teacher_id'] && val('SELECT 1 FROM payroll_runs WHERE month = ? AND teacher_id = ?', [$m, $r['teacher_id']])) $closed[] = ['id' => (int) $r['id'], 'date' => $r['date'], 'sn' => $r['sn'], 'tn' => $r['tn'], 'min' => (int) $r['minutes'], 'month' => $m];
    }
    foreach (array_unique(array_filter(array_column($rows, 'package_id'))) as $pid) {
        $cap = package_capacity_min((int) $pid) / 60; $plan = package_planned((int) $pid);
        if ($plan - $cap > 0.01) $over[] = ['pid' => (int) $pid, 'code' => (string) val('SELECT code FROM packages WHERE id = ?', [$pid]), 'cap' => $cap, 'plan' => $plan];
    }
    $rep = ['n' => count($rows), 'at' => now_utc(), 'closed' => $closed, 'over' => $over];
    set_setting('reparation_absences', json_encode($rep, JSON_UNESCAPED_UNICODE));
    audit('reparation_absences', count($rows) . ' séance(s) « Absence non justifiée » rétablie(s)');
    if (function_exists('notify_admins')) notify_admins('Absences non justifiées rétablies', count($rows) . ' séance(s) sont maintenant décomptées des forfaits et payées. Voir Paramètres → Contrôle du pointage.', url('admin/parametres', ['t' => 'controle']), 'reparation-absences');
    return $rep;
}
