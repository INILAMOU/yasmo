<?php
/* Moteur métier : catalogue, recherche de créneaux, inscriptions, forfaits, séances, renouvellements, salaires. */

const ST_PREVUE = 'Prévue', ST_FAITE = 'Faite', ST_ABSENT = 'Absence non justifiée', ST_JUSTIF = 'Absence justifiée', ST_REPORTEE = 'Reportée', ST_ANNULEE = 'Annulée';
/** Séances qui ne comptent pas dans le forfait et sont remplacées par une autre séance. */
const ST_REMPLACEES = [ST_REPORTEE, ST_ANNULEE, ST_JUSTIF];
const TR_ABSENT = 'Élève absent';   // séance d'essai : l'élève ne s'est pas connecté
const DEM_NOUVELLE = 'Nouvelle', DEM_PROPOSE = 'Créneau proposé', DEM_VERIF = 'Paiement à vérifier', DEM_REFUS = 'Justificatif refusé',
    DEM_ATTENTE = "Liste d'attente", DEM_INSCRITE = 'Inscrite', DEM_CLASSEE = 'Classée';

/* ---------- référentiels ---------- */
function subjects(): array
{
    if (!isset($GLOBALS['__subjects'])) { $GLOBALS['__subjects'] = []; foreach (rows('SELECT * FROM subjects ORDER BY sort, name') as $s) $GLOBALS['__subjects'][(int) $s['id']] = $s; }
    return $GLOBALS['__subjects'];
}
function courses(): array
{
    if (!isset($GLOBALS['__courses'])) { $GLOBALS['__courses'] = []; foreach (rows('SELECT c.*, s.name AS subject FROM courses c JOIN subjects s ON s.id = c.subject_id ORDER BY s.sort, c.sort, c.name') as $r) $GLOBALS['__courses'][(int) $r['id']] = $r; }
    return $GLOBALS['__courses'];
}
function reset_static_caches(): void { unset($GLOBALS['__subjects'], $GLOBALS['__courses'], $GLOBALS['__settings']); }
function course_by_label(string $label): ?array
{
    $n = norm($label);
    foreach (courses() as $c) if (norm($c['name']) === $n) return $c;
    return null;
}
function price_for(int $subjectId, string $type): float
{
    $s = subjects()[$subjectId] ?? null;
    if (!$s) return 0;
    return (float) ($type === 'Binôme' ? $s['price_bin'] : ($type === 'Collectif' ? $s['price_col'] : $s['price_ind']));
}
function teacher_name(?int $id): string { return $id ? (string) val('SELECT name FROM teachers WHERE id = ?', [$id]) : ''; }

/** Enseignants avec formations, tarifs, disponibilités et nombre d'élèves actifs. */
function teachers_full(bool $activeOnly = false): array
{
    $list = [];
    foreach (rows('SELECT * FROM teachers' . ($activeOnly ? " WHERE status = 'Actif'" : '') . ' ORDER BY name') as $t) {
        $t['id'] = (int) $t['id'];
        $t['course_ids'] = [];
        $t['rates'] = [];
        $t['dispo'] = [];
        $t['levels_a'] = csv_list($t['levels']);
        $t['audiences_a'] = csv_list($t['audiences']);
        $t['types_a'] = csv_list($t['types']);
        $t['genders_a'] = csv_list($t['genders']);
        $list[$t['id']] = $t;
    }
    foreach (rows('SELECT * FROM teacher_courses') as $r) if (isset($list[$r['teacher_id']])) $list[$r['teacher_id']]['course_ids'][] = (int) $r['course_id'];
    foreach (rows('SELECT * FROM teacher_rates') as $r) if (isset($list[$r['teacher_id']])) $list[$r['teacher_id']]['rates'][(int) $r['subject_id'] . '|' . ($r['type'] ?: 'Individuel')] = (float) $r['rate'];
    foreach (rows('SELECT * FROM availabilities ORDER BY weekday, start_min') as $r) if (isset($list[$r['teacher_id']])) $list[$r['teacher_id']]['dispo'][(int) $r['weekday']][] = [(int) $r['start_min'], (int) $r['end_min']];
    $counts = rows("SELECT teacher_id, COUNT(DISTINCT student_id) n FROM enrollments WHERE status = 'Active' GROUP BY teacher_id");
    foreach ($list as &$t) $t['students'] = 0;
    unset($t);
    foreach ($counts as $c) if (isset($list[$c['teacher_id']])) $list[$c['teacher_id']]['students'] = (int) $c['n'];
    return $list;
}

/** Créneaux occupés : la programmation la plus récente de chaque inscription active (un groupe occupe son créneau une seule fois). */
function occupied_slots(bool $withHolds = false, int $exceptReq = 0): array
{
    $out = [];
    // créneaux réservés provisoirement pour des demandes (cours individuels ; une place de groupe se compte à part)
    if ($withHolds) foreach (request_holds($exceptReq) as $h) if (!$h['grp']) foreach ($h['slots'] as $sl)
        $out[$h['tid']][] = ['jour' => (int) $sl['jour'], 'debut' => (int) $sl['debut'], 'min' => slot_dur($sl, (int) $h['min']), 'enr' => 0, 'grp' => 0, 'req' => $h['req'], 'lbl' => $h['lbl']];
    $rs = rows("SELECT s.*, e.group_id FROM schedules s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.status = 'Active' ORDER BY s.id");
    $latest = [];
    foreach ($rs as $s) $latest[$s['enrollment_id']] = $s;
    foreach ($latest as $s) {
        $tid = (int) $s['teacher_id'];
        foreach (json_decode($s['slots'], true) ?: [] as $sl) $out[$tid][] = ['jour' => (int) $sl['jour'], 'debut' => (int) $sl['debut'], 'min' => slot_dur($sl, (int) $s['minutes']),
            'enr' => (int) $s['enrollment_id'], 'grp' => (int) ($s['group_id'] ?? 0)];
    }
    return $out;
}
function slot_busy(array $occ, int $tid, int $jour, int $start, int $min, ?int $exceptEnr = null, ?int $exceptGrp = null): bool
{
    foreach ($occ[$tid] ?? [] as $o) {
        if ($exceptEnr && $o['enr'] === $exceptEnr) continue;
        if ($exceptGrp && $o['grp'] === $exceptGrp) continue;
        if ($o['jour'] === $jour && $start < $o['debut'] + $o['min'] && $o['debut'] < $start + $min) return true;
    }
    return false;
}
/* ---------- réservation provisoire du créneau proposé ---------- */
/** Durée de la réservation d'un créneau proposé (jours ; 0 = pas de réservation). */
function hold_days(): int { return max(0, (int) setting('duree_reservation', '3')); }
function hold_until_from_now(): string { return gmdate('Y-m-d H:i:s', time() + 86400 * hold_days()); }
/** Réservations en cours : « Créneau proposé » ou « Justificatif refusé » jusqu'à held_until, « Paiement à vérifier » sans limite.
    [['req', 'code', 'name', 'tid', 'slots', 'min', 'grp', 'until', 'lbl']] */
function request_holds(int $exceptReq = 0): array
{
    if (hold_days() <= 0) return [];
    $out = [];
    foreach (rows("SELECT * FROM requests WHERE kind = 'nouvelle' AND id <> ? AND choice IS NOT NULL AND (status = ? OR (status IN (?, ?) AND held_until > ?))", [$exceptReq, DEM_VERIF, DEM_PROPOSE, DEM_REFUS, now_utc()]) as $r) {
        $o = (json_decode((string) $r['options'], true) ?: [])[(int) $r['choice']] ?? null;
        if (!$o || empty($o['tid'])) continue;
        $until = $r['status'] === DEM_VERIF ? null : $r['held_until'];
        $out[] = ['req' => (int) $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'tid' => (int) $o['tid'], 'slots' => $o['slots'] ?? [],
            'min' => (int) (!empty($o['groupe']) ? ($o['minutes'] ?? $r['minutes']) : $r['minutes']) ?: 60, 'grp' => (int) ($o['groupe'] ?? 0), 'until' => $until,
            'lbl' => 'réservé pour ' . $r['name'] . ' (' . $r['code'] . ($until ? ', jusqu\'au ' . hold_until_label($until) : ', paiement à vérifier') . ')'];
    }
    return $out;
}
/** « jeudi 13/11 à 18:00 » (heure d'Alger). */
function hold_until_label(string $utc): string
{
    $ts = strtotime($utc . ' UTC');
    return mb_strtolower(JOURS[((int) date('N', $ts)) - 1]) . ' ' . date('d/m', $ts) . ' à ' . date('H:i', $ts);
}
/** Places de groupe réservées par d'autres demandes. */
function group_held_seats(int $gid, int $exceptReq = 0): array
{
    return array_values(array_filter(request_holds($exceptReq), fn($h) => $h['grp'] === $gid));
}
/** Le créneau coché de cette demande est-il réservé pour une autre ? Libellé, ou null. */
function hold_conflict(array $r): ?string
{
    $o = (json_decode((string) $r['options'], true) ?: [])[(int) $r['choice']] ?? null;
    if (!$o) return null;
    if (!empty($o['groupe'])) {
        $g = group_row((int) $o['groupe']);
        $held = group_held_seats((int) $o['groupe'], (int) $r['id']);
        if ($g && $held && count(group_members((int) $o['groupe'])) + count($held) >= group_capacity($g['type'])) return 'la dernière place du groupe est ' . $held[0]['lbl'];
        return null;
    }
    $min = (int) $r['minutes'] ?: 60;
    foreach (request_holds((int) $r['id']) as $h) {
        if ($h['grp'] || $h['tid'] !== (int) $o['tid']) continue;
        foreach ($h['slots'] as $a) foreach ($o['slots'] as $b)
            if ((int) $a['jour'] === (int) $b['jour'] && (int) $b['debut'] < (int) $a['debut'] + $h['min'] && (int) $a['debut'] < (int) $b['debut'] + $min) return 'ce créneau est ' . $h['lbl'];
    }
    return null;
}
/** Réservation d'une demande : ['active' => bool, 'until' => ?string (UTC), 'unlimited' => bool]. */
function request_hold_state(array $r): array
{
    if ($r['kind'] !== 'nouvelle' || hold_days() <= 0) return ['active' => false, 'until' => null, 'unlimited' => false];
    if ($r['status'] === DEM_VERIF) return ['active' => true, 'until' => null, 'unlimited' => true];
    if (!in_array($r['status'], [DEM_PROPOSE, DEM_REFUS], true) || !$r['held_until']) return ['active' => false, 'until' => $r['held_until'] ?? null, 'unlimited' => false];
    return ['active' => $r['held_until'] > now_utc(), 'until' => $r['held_until'], 'unlimited' => false];
}
/** La proposition est envoyée : la demande passe « Créneau proposé » et le créneau est réservé. Les demandes pas encore proposées qui tombaient dessus sont recalculées. Renvoie le nombre de demandes recalculées. */
function hold_request(int $id): int
{
    $r = row('SELECT * FROM requests WHERE id = ?', [$id]);
    if ($c = hold_conflict($r)) throw new RuntimeException('Impossible de proposer ce créneau : ' . $c . '. Choisissez un autre créneau, ou libérez d\'abord l\'autre réservation.');
    update('requests', $id, ['status' => DEM_PROPOSE, 'held_until' => hold_days() > 0 ? hold_until_from_now() : null,
        'history' => trim($r['history'] . "\n" . date('d/m H:i') . ' créneau proposé' . (hold_days() > 0 ? ' et réservé ' . hold_days() . ' j' : ''))]);
    $n = 0;
    if (hold_days() > 0) foreach (rows("SELECT * FROM requests WHERE kind = 'nouvelle' AND status = ? AND id <> ? AND choice IS NOT NULL", [DEM_NOUVELLE, $id]) as $x)
        if (hold_conflict($x)) { refresh_request((int) $x['id']); $n++; }
    return $n;
}
/** Prolonger la réservation de N jours (à partir de maintenant si elle a expiré). */
function extend_hold(int $id): string
{
    $r = row('SELECT * FROM requests WHERE id = ?', [$id]);
    if (!$r || !in_array($r['status'], [DEM_PROPOSE, DEM_REFUS], true)) throw new RuntimeException('Seule une demande au créneau proposé peut être prolongée.');
    if (!request_hold_state($r)['active'] && ($c = hold_conflict($r))) throw new RuntimeException('Le créneau n\'est plus libre : ' . $c . '.');
    if (!request_hold_state($r)['active']) {
        $occ = occupied_slots();
        $o = (json_decode((string) $r['options'], true) ?: [])[(int) $r['choice']] ?? null;
        if ($o && empty($o['groupe'])) foreach ($o['slots'] as $sl) if (slot_busy($occ, (int) $o['tid'], (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, (int) $r['minutes']))) throw new RuntimeException('Le créneau a été pris par une autre inscription : revenez au choix du créneau.');
    }
    $base = max(time(), $r['held_until'] ? strtotime($r['held_until'] . ' UTC') : 0);
    $until = gmdate('Y-m-d H:i:s', $base + 86400 * max(1, hold_days()));
    update('requests', $id, ['held_until' => $until, 'history' => trim($r['history'] . "\n" . date('d/m H:i') . ' réservation prolongée')]);
    return $until;
}
/** Libérer tout de suite le créneau réservé (la demande reste « Créneau proposé »). */
function release_hold(int $id): void
{
    $r = row('SELECT * FROM requests WHERE id = ?', [$id]);
    if (!$r) throw new RuntimeException('Demande introuvable.');
    update('requests', $id, ['held_until' => now_utc(), 'history' => trim($r['history'] . "\n" . date('d/m H:i') . ' créneau libéré')]);
}
/** Réservations expirées des demandes encore « Créneau proposé » (pour le tableau de bord). */
function expired_holds(): array
{
    if (hold_days() <= 0) return [];
    return rows("SELECT * FROM requests WHERE kind = 'nouvelle' AND status IN (?, ?) AND held_until IS NOT NULL AND held_until <= ? ORDER BY held_until", [DEM_PROPOSE, DEM_REFUS, now_utc()]);
}

function in_dispo(array $t, int $jour, int $start, int $min): bool
{
    foreach ($t['dispo'][$jour] ?? [] as [$a, $b]) if ($start >= $a && $start + $min <= $b) return true;
    return false;
}

/* ---------- salle de cours : Zoom ou Google Meet ---------- */
const ROOM_PLATFORMS = ['zoom' => 'Zoom', 'meet' => 'Google Meet'];
/** Outil d'un lien : zoom, meet ou autre. */
function meeting_platform(string $url): string
{
    $h = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($h === 'meet.google.com') return 'meet';
    if ($h === 'zoom.us' || $h === 'zoom.com' || str_ends_with($h, '.zoom.us') || str_ends_with($h, '.zoom.com')) return 'zoom';
    return 'autre';
}
function platform_name(string $url): string { return ROOM_PLATFORMS[meeting_platform($url)] ?? 'le lien du cours'; }
/** Vérifie un lien de salle de cours (vide accepté). $expect : 'zoom' ou 'meet' pour exiger cet outil. */
function clean_meeting_link(?string $url, ?string $expect = null): string
{
    $url = trim((string) $url);
    if ($url === '') return '';
    if (!preg_match('#^https://[^\s"<>]+$#i', $url) || !parse_url($url, PHP_URL_HOST)) throw new RuntimeException('Le lien du cours doit commencer par https:// : copiez-le tel quel depuis Zoom ou Google Meet.');
    $p = meeting_platform($url);
    if ($expect === 'meet' && ($p !== 'meet' || !preg_match('#^https://meet\.google\.com/[a-z]{3}-[a-z]{4}-[a-z]{3}(\?.*)?$#i', $url)))
        throw new RuntimeException('Lien Google Meet attendu, de la forme https://meet.google.com/abc-defg-hij. Pour un lien permanent : Google Agenda → créer un événement récurrent → « Ajouter la visioconférence Google Meet » → copier le lien (il reste le même à chaque cours).');
    if ($expect === 'zoom' && $p !== 'zoom')
        throw new RuntimeException('Lien Zoom attendu (https://…zoom.us/j/…). Pour un lien permanent : Zoom → Réunions → Salle de réunion personnelle → Copier l\'invitation.');
    return mb_substr($url, 0, 500);
}
/** Test du lien enregistré d'une enseignante (Zoom ou Meet) : renvoie le lien et note le test au journal. */
function room_test_link(int $tid, string $k): string
{
    $col = ['zoom' => 'zoom_link', 'meet' => 'meet_link'][$k] ?? null;
    $t = $col ? row("SELECT name, $col AS link FROM teachers WHERE id = ?", [$tid]) : null;
    if (!$t || trim((string) $t['link']) === '') throw new RuntimeException('Aucun lien ' . ($k === 'meet' ? 'Google Meet' : 'Zoom') . ' enregistré : enregistrez-le d\'abord.');
    audit('test_salle', $t['name'] . ' · ' . ($k === 'meet' ? 'Google Meet' : 'Zoom'));
    return (string) $t['link'];
}
/** Bouton « Tester ce lien » : s'ouvre dans un nouvel onglet avec le lien enregistré. $href vient de la page appelante (enseignante ou administration). */
function room_test_button(string $href, string $link): string
{
    return trim($link) === '' ? '<span class="small muted">Enregistrez le lien pour pouvoir le tester.</span>'
        : '<a class="btn small" href="' . e($href) . '" target="_blank" rel="noopener">Tester ce lien</a> <span class="small muted">Ouvre le lien enregistré : entrez comme le ferait un élève.</span>';
}
/** Lien de la salle de l'enseignante pour un outil ('' = son outil par défaut), avec repli sur l'autre outil. */
function teacher_room(int $tid, string $pref = ''): string
{
    $t = row('SELECT zoom_link, meet_link, room_pref FROM teachers WHERE id = ?', [$tid]);
    if (!$t) return '';
    $links = ['zoom' => (string) $t['zoom_link'], 'meet' => (string) $t['meet_link']];
    $pref = isset($links[$pref]) ? $pref : ((string) $t['room_pref'] === 'meet' ? 'meet' : 'zoom');
    return $links[$pref] ?: ($links[$pref === 'zoom' ? 'meet' : 'zoom'] ?: setting('lien_cours', ''));
}
/**
 * Lien du cours d'une inscription. Ordre : lien propre à l'élève, outil choisi pour l'élève, lien du groupe,
 * outil choisi pour le groupe, outil par défaut de l'enseignante, lien général de l'institut.
 */
function zoom_link_for(int $eid): string
{
    $r = row('SELECT e.zoom_link ez, e.room_pref ep, e.teacher_id, g.zoom_link gz, g.room_pref gp FROM enrollments e LEFT JOIN class_groups g ON g.id = e.group_id WHERE e.id = ?', [$eid]);
    if (!$r) return '';
    if ($r['ez']) return (string) $r['ez'];
    if (isset(ROOM_PLATFORMS[(string) $r['ep']])) return teacher_room((int) $r['teacher_id'], (string) $r['ep']);
    if ($r['gz']) return (string) $r['gz'];
    return teacher_room((int) $r['teacher_id'], isset(ROOM_PLATFORMS[(string) $r['gp']]) ? (string) $r['gp'] : '');
}
/** Bouton « Rejoindre » : le nom de l'outil est déduit du lien (« Zoom » dans le libellé est remplacé). */
function zoom_button(string $link, string $label = 'Rejoindre sur Zoom', string $cls = 'btn small primary'): string
{
    if (!$link) return '';
    $p = meeting_platform($link);
    $label = $p === 'autre' ? ($label === 'Zoom' ? 'Cours' : trim(str_replace([' sur Zoom', 'Zoom'], ['', 'le cours'], $label))) : str_replace('Zoom', $p === 'meet' ? ($label === 'Zoom' ? 'Meet' : 'Google Meet') : 'Zoom', $label);
    return '<a class="' . $cls . '" href="' . e($link) . '" target="_blank" rel="noopener">' . e($label) . '</a>';
}
/** Ligne « 💻 Lien … » des messages WhatsApp, avec le nom de l'outil. */
function meeting_line(string $link): string
{
    return $link ? '💻 Lien ' . (meeting_platform($link) === 'autre' ? 'du cours' : platform_name($link)) . " : $link\n" : '';
}

/* ---------- groupes (binômes et collectifs) ---------- */
function is_group_type(?string $type): bool { return in_array($type, ['Binôme', 'Collectif'], true); }
function group_capacity(string $type): int { return max(1, (int) setting($type === 'Binôme' ? 'max_binome' : 'max_collectif', $type === 'Binôme' ? '2' : '6')); }
function group_members(int $gid): array
{
    return rows("SELECT e.*, st.name sn, st.audience FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.group_id = ? AND e.status = 'Active' ORDER BY st.name", [$gid]);
}
function group_row(int $gid): ?array
{
    return row('SELECT g.*, t.name tn, c.name cn FROM class_groups g JOIN teachers t ON t.id = g.teacher_id JOIN courses c ON c.id = g.course_id WHERE g.id = ?', [$gid]);
}
/** Groupes de la même formation, même type et même niveau, avec une place libre. */
function open_groups(int $courseId, string $type, ?string $level, ?string $audience = null, ?int $exceptEnr = null): array
{
    $out = [];
    foreach (rows("SELECT g.*, t.name tn FROM class_groups g JOIN teachers t ON t.id = g.teacher_id WHERE g.status = 'Actif' AND t.status = 'Actif' AND g.course_id = ? AND g.type = ?", [$courseId, $type]) as $g) {
        if ($level && $g['level'] && $g['level'] !== $level) continue;
        $m = array_values(array_filter(group_members((int) $g['id']), fn($x) => (int) $x['id'] !== $exceptEnr));
        if (count($m) >= group_capacity($type)) continue;
        if ($audience && $m && !in_array($audience, array_column($m, 'audience'), true)) continue;
        $g['members'] = $m;
        $out[] = $g;
    }
    return $out;
}
function create_group(int $tid, int $courseId, string $level, string $type, array $slots, int $minutes): int
{
    [$gid] = insert_coded('class_groups', 'GRP', ['teacher_id' => $tid, 'course_id' => $courseId, 'level' => $level, 'type' => $type, 'slots' => json_encode($slots),
        'minutes' => $minutes, 'status' => 'Actif', 'created_at' => now_utc()]);
    return $gid;
}

/* ---------- recherche de créneaux ---------- */
const NOGROUP_ALERT = 'Aucun groupe';
const MAX_OPTIONS = 15;   // propositions gardées par demande (3 affichées d'abord)
/** Autres demandes ouvertes de la même famille (même numéro), même formation et même type en binôme ou collectif : elles peuvent former le groupe ensemble. */
function group_partners(array $r): array
{
    if (!is_group_type($r['type']) || empty($r['phone'])) return [];
    $phones = function_exists('family_phones') ? family_phones((string) $r['phone']) : [(string) $r['phone']];
    $in = implode(',', array_fill(0, count($phones), '?'));
    return rows("SELECT id FROM requests WHERE kind = 'nouvelle' AND id <> ? AND phone IN ($in) AND course_id = ? AND type = ? AND name <> ? AND status IN (?, ?, ?, ?, ?)",
        [(int) ($r['id'] ?? 0), ...$phones, (int) $r['course_id'], $r['type'], (string) $r['name'], DEM_NOUVELLE, DEM_ATTENTE, DEM_PROPOSE, DEM_VERIF, DEM_REFUS]);
}
function compute_options(array $r): array
{
    $course = $r['course_id'] ? (courses()[(int) $r['course_id']] ?? null) : null;
    $res = ['options' => [], 'alert' => '', 'status' => DEM_NOUVELLE];
    $wait = function (string $why) use (&$res) { $res['alert'] = $why; $res['status'] = DEM_ATTENTE; return $res; };
    if (!$course) return $wait('Formation inconnue « ' . $r['course_label'] . ' » : ajoutez-la au catalogue ou corrigez la demande.');
    $min = max(15, (int) ($r['minutes'] ?: 60));
    $n = max(1, (int) ($r['sessions_week'] ?: 1));
    $wish = $r['wish_min'] !== null && $r['wish_min'] !== '' ? (int) $r['wish_min'] : 18 * 60;
    $days = $r['days'] !== null && $r['days'] !== '' ? array_map('intval', explode(',', $r['days'])) : [];
    $ranges = parse_ranges($r['wish_ranges'] ?? null);
    // Écart à ce que souhaite l'élève : 0 si la séance tient dans une de ses plages, sinon minutes jusqu'à la plage la plus proche.
    $hourPen = fn(int $j, int $m) => $ranges ? day_penalty($j, $m, $min, $ranges) : abs($m - $wish);

    $cands = array_filter(teachers_full(true), fn($t) => in_array((int) $course['id'], $t['course_ids'], true));
    if (!$cands) return $wait('Aucun enseignant ne propose la formation « ' . $course['name'] . ' ».');
    // Plusieurs parties d'une même formation (ex. Prière + Invocations) : l'enseignant doit les proposer toutes.
    $topics = request_topics($r);
    if (count($topics) > 1) {
        $cands = array_filter($cands, fn($t) => !array_diff($topics, $t['course_ids']));
        if (!$cands) return $wait('Aucun enseignant ne propose à la fois : ' . implode(', ', array_map(fn($id) => courses()[$id]['name'] ?? "#$id", $topics)) . '.');
    }
    foreach ([['audiences_a', $r['audience'], 'public'], ['levels_a', $r['level'], 'niveau'], ['types_a', $r['type'], 'type de cours'], ['genders_a', $r['gender'], 'genre']] as [$k, $v, $lbl]) {
        if (!$v) continue;
        $next = array_filter($cands, fn($t) => !$t[$k] || in_array($v, $t[$k], true));
        if (!$next) return $wait("Aucun enseignant ne passe le critère $lbl « $v ».");
        $cands = $next;
    }
    $occ = occupied_slots(true, (int) ($r['id'] ?? 0));
    // emploi du temps de l'élève : ses autres cours et ses autres demandes en cours ne doivent pas tomber au même moment
    $sb = !empty($r['phone']) || !empty($r['student_id']) ? student_week_busy(!empty($r['student_id']) ? (int) $r['student_id'] : null, (string) ($r['phone'] ?? ''), (string) ($r['name'] ?? ''), (int) ($r['id'] ?? 0)) : [];
    $clashOut = 0;
    $opts = [];
    $full = 0;
    // Binôme ou collectif : les groupes qui ont encore une place passent en premier.
    if (is_group_type($r['type'])) {
        foreach (open_groups((int) $course['id'], $r['type'], $r['level'], $r['audience']) as $g) {
            $t = $cands[(int) $g['teacher_id']] ?? null;
            if (!$t || ($t['max_students'] && $t['students'] >= (int) $t['max_students'])) continue;
            $heldSeats = count(group_held_seats((int) $g['id'], (int) ($r['id'] ?? 0)));
            if ($heldSeats && count($g['members']) + $heldSeats >= group_capacity($r['type'])) continue;   // dernière place réservée pour une autre demande
            $slots = json_decode($g['slots'], true) ?: [];
            if (!$slots) continue;
            if ($sb && array_filter($slots, fn($sl) => week_clash($sb, (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, (int) $g['minutes'])))) { $clashOut++; continue; }
            // même contenu : un groupe « Prière + Invocations » n'accueille pas une demande « Prière » seule, et inversement
            if ($g['members'] && (string) ($g['members'][0]['topics_label'] ?? '') !== topics_label($topics)) continue;
            $pen = array_sum(array_map(fn($sl) => $hourPen((int) $sl['jour'], (int) $sl['debut']) + (($days && !in_array((int) $sl['jour'], $days, true)) ? 240 : 0), $slots)) / count($slots);
            $opts[] = ['tid' => (int) $g['teacher_id'], 'nom' => $g['tn'], 'slots' => $slots, 'score' => max(0, (int) round(130 - $pen / 3)),
                'autre_jour' => $days ? (bool) array_filter($slots, fn($sl) => !in_array((int) $sl['jour'], $days, true)) : false,
                'groupe' => (int) $g['id'], 'groupe_code' => $g['code'], 'membres' => count($g['members']), 'places' => group_capacity($r['type']) - count($g['members']) - $heldSeats, 'minutes' => (int) $g['minutes']];
        }
    }
    // Binôme ou collectif : un nouveau groupe n'est proposé que si l'administration l'a choisi (« Créer un groupe »).
    $groupMode = is_group_type($r['type']) && empty($r['group_new']);
    if ($groupMode && !$opts && group_partners($r)) $groupMode = false;   // frère / sœur dans la même demande : ils formeront le groupe (« Traiter ensemble »)
    if ($groupMode && !$opts) return $wait(NOGROUP_ALERT . ' ' . mb_strtolower($r['type']) . ' existant pour cette formation, ce niveau et ces disponibilités. Créez un groupe ou proposez l\'individuel.');
    foreach ($groupMode ? [] : $cands as $t) {
        if ($t['max_students'] && $t['students'] >= (int) $t['max_students']) { $full++; continue; }
        // Tous les départs libres de chaque jour, du plus proche au plus éloigné des souhaits.
        $byDay = [];
        for ($j = 0; $j < 7; $j++) {
            foreach ($t['dispo'][$j] ?? [] as [$a, $b]) {
                for ($m = $a; $m + $min <= $b; $m += 30) {
                    if (slot_busy($occ, $t['id'], $j, $m, $min)) continue;
                    if ($sb && week_clash($sb, $j, $m, $min)) { $clashOut++; continue; }
                    $byDay[$j][] = ['jour' => $j, 'debut' => $m, 'pen' => $hourPen($j, $m) + (($days && !in_array($j, $days, true)) ? 240 : 0)];
                }
            }
            if (!empty($byDay[$j])) usort($byDay[$j], fn($x, $y) => $x['pen'] <=> $y['pen'] ?: $x['debut'] <=> $y['debut']);
        }
        if (count($byDay) < $n) continue;
        // Jours classés par leur meilleur départ.
        $dayRank = array_keys($byDay);
        usort($dayRank, fn($x, $y) => $byDay[$x][0]['pen'] <=> $byDay[$y][0]['pen']);
        // Variante k : pour chaque jour retenu, le k-ième départ (au moins une séance d'écart avec les précédents).
        $nth = function (int $j, int $k) use ($byDay, $min) {
            $kept = [];
            foreach ($byDay[$j] as $c) {
                if (array_filter($kept, fn($x) => abs($x['debut'] - $c['debut']) < $min)) continue;
                $kept[] = $c;
                if (count($kept) > $k) return $c;
            }
            return null;
        };
        $variants = [];                                                               // meilleurs jours, puis autres jours
        for ($c = 0; $c < 3 && ($c + 1) * $n <= count($dayRank); $c++) $variants[] = array_slice($dayRank, $c * $n, $n);
        if (count($dayRank) > $n && count($dayRank) < 2 * $n) $variants[] = array_merge(array_slice($dayRank, 0, $n - 1), [$dayRank[$n]]);
        $sets = [];
        foreach ($variants as $vd) foreach ([0, 1, 2, 3] as $k) {                     // meilleur horaire, puis 2e, 3e, 4e horaires
            $pick = [];
            foreach ($vd as $j) { $c = $nth($j, $k); if ($c) $pick[] = $c; }
            if (count($pick) < $n) continue;
            usort($pick, fn($x, $y) => $x['jour'] <=> $y['jour']);
            $key = json_encode(array_map(fn($p) => [$p['jour'], $p['debut']], $pick));
            if (isset($sets[$key])) continue;
            $sets[$key] = $pick;
        }
        foreach ($sets as $pick) {
            $pen = array_sum(array_column($pick, 'pen')) / count($pick);
            $opts[] = [
                'tid' => $t['id'], 'nom' => $t['name'],
                'slots' => array_map(fn($p) => ['jour' => $p['jour'], 'debut' => $p['debut']], $pick),
                'score' => max(0, (int) round(120 - $pen / 3 - 2 * $t['students'])),
                'autre_jour' => $days ? (bool) array_filter($pick, fn($p) => !in_array($p['jour'], $days, true)) : false,
            ] + (is_group_type($r['type']) ? ['nouveau_groupe' => true] : []);
        }
    }
    usort($opts, fn($a, $b) => $b['score'] <=> $a['score']);
    // Les 3 premières sont mises en avant ; les suivantes restent consultables (« Voir d'autres propositions »).
    // Au plus 2 variantes par enseignante dans les 3 premières, pour proposer des enseignantes différentes.
    $first = []; $rest = []; $perT = [];
    foreach ($opts as $o) {
        $k = ($o['groupe'] ?? 0) ? 'g' . $o['groupe'] : 't' . $o['tid'];
        if (count($first) < 3 && ($perT[$k] ?? 0) < 1) { $first[] = $o; $perT[$k] = ($perT[$k] ?? 0) + 1; } else $rest[] = $o;
    }
    $res['options'] = array_slice(array_merge($first, $rest), 0, MAX_OPTIONS);
    if (!$res['options']) return $wait($full === count($cands) ? 'Les enseignants compatibles ont atteint leur nombre maximum d\'élèves.' : 'Aucun créneau libre chez les enseignants compatibles' . ($clashOut ? " (en dehors des heures où l'élève a déjà cours)" : '') . '.');
    $notes = [];
    if ($res['options'][0]['autre_jour']) $notes[] = 'Jours souhaités indisponibles : jours alternatifs proposés.';
    if ($clashOut) $notes[] = "Heures où l'élève a déjà un autre cours écartées.";
    if (!$ranges && ($r['wish_min'] === null || $r['wish_min'] === '')) $notes[] = 'Heure souhaitée non comprise : 18:00 utilisée par défaut.';
    if ($ranges && array_filter($res['options'][0]['slots'], fn($sl) => day_penalty((int) $sl['jour'], (int) $sl['debut'], $min, $ranges) > 0)) $notes[] = 'Aucun créneau dans les plages souhaitées : horaire le plus proche proposé.';
    $res['alert'] = implode(' ', $notes);
    return $res;
}
/** "5:840-960,6:480-720" → [[5,840,960],[6,480,720]] ; sans jour ("480-720") : valable tous les jours (jour null). Minutes en heure d'Alger. */
function parse_ranges(?string $s): array
{
    $out = [];
    foreach (explode(',', (string) $s) as $p) if (preg_match('/^(?:([0-6]):)?(-?\d+)-(-?\d+)$/', trim($p), $m)) $out[] = [$m[1] === '' ? null : (int) $m[1], (int) $m[2], (int) $m[3]];
    return $out;
}
/** Minutes d'écart entre une séance [start, start+len] et la plage la plus proche ([[a,b],…]) ; 0 si elle tient dedans. */
function range_penalty(int $start, int $len, array $ranges): int
{
    $best = PHP_INT_MAX;
    foreach ($ranges as [$a, $b]) foreach ([-1440, 0, 1440] as $sh) {
        $a2 = $a + $sh; $b2 = $b + $sh;
        $d = $start < $a2 ? $a2 - $start : ($start + $len > $b2 ? $start + $len - $b2 : 0);
        $best = min($best, $d);
    }
    return $best;
}
/** Écart pour un jour donné : plages de ce jour, sinon plages valables tous les jours, sinon plages des autres jours (le jour lui-même est pénalisé à part). */
function day_penalty(int $day, int $start, int $len, array $ranges): int
{
    $pairs = fn(array $rs) => array_map(fn($r) => [$r[1], $r[2]], $rs);
    $forDay = array_filter($ranges, fn($r) => $r[0] === $day);
    if ($forDay) return range_penalty($start, $len, $pairs($forDay));
    $generic = array_filter($ranges, fn($r) => $r[0] === null);
    return range_penalty($start, $len, $pairs($generic ?: $ranges));
}
function ranges_label(?string $s, int $offset = 0): string
{
    $by = [];
    foreach (parse_ranges($s) as [$d, $a, $b]) {
        $a += $offset; $b += $offset;
        if ($d !== null) { while ($a < 0) { $a += 1440; $b += 1440; $d = ($d + 6) % 7; } while ($a >= 1440) { $a -= 1440; $b -= 1440; $d = ($d + 1) % 7; } }
        $by[$d === null ? 'x' : $d][] = hm($a) . '–' . hm($b);
    }
    ksort($by);
    $out = [];
    foreach ($by as $d => $l) $out[] = ($d === 'x' ? '' : J3[$d] . ' ') . implode(', ', $l);
    return implode(' · ', $out);
}
/** Parties de formation demandées (ids de formations), la principale en premier. */
function request_topics(array $r): array
{
    $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($r['topics'] ?? ''))), fn($id) => isset(courses()[$id])));
    return $ids ?: ($r['course_id'] ? [(int) $r['course_id']] : []);
}
function topics_label(array $ids): string
{
    if (count($ids) < 2) return '';
    return implode(', ', array_map(fn($id) => courses()[$id]['name'] ?? '', $ids));
}
/** Titre d'une inscription : la formation, ou ses parties si plusieurs ont été choisies. */
function enr_title(array $e): string
{
    return !empty($e['topics_label']) ? (subjects()[(int) (courses()[(int) $e['course_id']]['subject_id'] ?? 0)]['name'] ?? '') . ' : ' . $e['topics_label'] : (string) ($e['cn'] ?? courses()[(int) $e['course_id']]['name'] ?? '');
}
function refresh_request(int $id): array
{
    $r = row('SELECT * FROM requests WHERE id = ?', [$id]);
    if (!$r || $r['kind'] !== 'nouvelle' || !in_array($r['status'], [DEM_NOUVELLE, DEM_ATTENTE], true)) return $r ?? [];
    $o = compute_options($r);
    $alert = trim(implode(' ', array_filter([$r['alert'] && str_contains($r['alert'], 'Indicatif') ? 'Indicatif supposé.' : '', $o['alert']])));
    // le créneau déjà coché reste coché s'il fait toujours partie des propositions
    $old = (json_decode((string) $r['options'], true) ?: [])[(int) $r['choice']] ?? null;
    $choice = $o['options'] ? 0 : null;
    if ($old && $r['choice'] !== null) foreach ($o['options'] as $i => $x)
        if ((int) ($x['tid'] ?? 0) === (int) ($old['tid'] ?? 0) && (int) ($x['groupe'] ?? 0) === (int) ($old['groupe'] ?? 0) && $x['slots'] == $old['slots']) { $choice = $i; break; }
    update('requests', $id, ['options' => json_encode($o['options'], JSON_UNESCAPED_UNICODE), 'alert' => $alert, 'status' => $o['status'], 'choice' => $choice]);
    return row('SELECT * FROM requests WHERE id = ?', [$id]);
}
/** Recherche sans enregistrement : une liste de propositions par formation cochée. */
function search_slots(array $forms, array $p): array
{
    $tz = in_array($p['tz'] ?? '', timezone_identifiers_list(), true) ? $p['tz'] : 'Europe/Paris';
    $age = (int) ($p['age'] ?? 0) ?: null;
    $saved = $_POST; $_POST = $p; $dispos = posted_dispos(); $_POST = $saved;
    $base = ['name' => 'Recherche', 'phone' => '', 'tz' => $tz, 'age' => $age,
        'audience' => in_array($p['audience'] ?? '', publics(), true) ? $p['audience'] : audience_for_age($age),
        'gender' => in_array($p['gender'] ?? '', GENRES, true) ? $p['gender'] : null, 'wish_is_alger' => ($p['wish_tz'] ?? '') === 'alger'] + dispos_base($dispos);
    if (!$base['ranges']) $base['wish_min'] = 18 * 60;
    $out = [];
    foreach ($forms as $sid => $f) {
        $r = request_fields(['topics' => $f['topics'], 'course_id' => $f['topics'][0]] + $f + $base);
        $o = compute_options(['group_new' => 1] + $r);
        $out[$sid] = ['label' => $r['course_label'], 'type' => $r['type'], 'sessions' => $r['sessions_week'], 'minutes' => $r['minutes'],
            'offset' => (int) $r['offset_min'], 'options' => $o['options'], 'alert' => $o['alert']];
    }
    return $out;
}
/** Relance la recherche pour les demandes en attente ; renvoie le nombre qui ont désormais un créneau. */
function refresh_waiting(): int
{
    $n = 0;
    foreach (rows("SELECT id, status FROM requests WHERE kind = 'nouvelle' AND status IN (?, ?)", [DEM_NOUVELLE, DEM_ATTENTE]) as $r) {
        $after = refresh_request((int) $r['id']);
        if ($r['status'] === DEM_ATTENTE && ($after['status'] ?? '') === DEM_NOUVELLE) $n++;
    }
    return $n;
}
function option_label(array $o): string
{
    if (!empty($o['groupe'])) return 'Groupe ' . $o['groupe_code'] . ' : ' . $o['membres'] . ' élève(s), ' . $o['places'] . ' place(s) libre(s)';
    if (!empty($o['nouveau_groupe'])) return 'Nouveau groupe';
    return '';
}
function slots_text(array $slots, int $offset = 0): string
{
    return implode(' · ', array_map(fn($s) => J3[$s['jour']] . ' ' . hm((int) $s['debut']) . slot_note($s) . ($offset ? ' (' . hm((int) $s['debut'] + $offset) . ' chez l\'élève)' : ''), $slots));
}

/* ---------- forfaits ---------- */
function request_hours(array $r): float
{
    if ($r['hours'] !== null && $r['hours'] !== '') return (float) $r['hours'];
    return round(max(1, (int) $r['sessions_week']) * max(15, (int) ($r['minutes'] ?: 60)) / 60 * (int) setting('semaines_forfait', '4'), 2);
}
function request_amount(array $r): float
{
    $c = courses()[(int) $r['course_id']] ?? null;
    if (!$c) return 0;
    return round(price_for((int) $c['subject_id'], $r['type']) * request_hours($r) * (1 - (float) $r['discount'] / 100), 2);
}
/** Minutes qui comptent pour une séance : la durée réelle si elle est faite (elle peut être plus courte), sinon la durée prévue. */
const SESS_EFF = "CASE WHEN status = 'Faite' THEN COALESCE(actual_min, minutes) ELSE minutes END";
/** Capacité d'un forfait en minutes : ses heures, plus le reliquat reçu du forfait précédent, moins celui reporté au suivant. */
function package_capacity_min(array|int $p): int
{
    if (is_int($p)) $p = row('SELECT * FROM packages WHERE id = ?', [$p]) ?: [];
    return (int) round((float) ($p['hours'] ?? 0) * 60) + (int) ($p['carry_in_min'] ?? 0) - (int) ($p['carry_out_min'] ?? 0);
}
function package_consumed(int $pid): float
{
    return (float) val('SELECT COALESCE(SUM(' . SESS_EFF . '), 0) FROM sessions WHERE package_id = ? AND status IN (?, ?)', [$pid, ST_FAITE, ST_ABSENT]) / 60;
}
function package_paid(int $pid): float { return (float) val('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE package_id = ?', [$pid]); }
function package_planned(int $pid): float
{
    return (float) val('SELECT COALESCE(SUM(' . SESS_EFF . '), 0) FROM sessions WHERE package_id = ? AND status NOT IN (?, ?, ?)', [$pid, ...ST_REMPLACEES]) / 60;
}
function current_package(int $eid): ?array
{
    $ps = rows('SELECT * FROM packages WHERE enrollment_id = ? ORDER BY id', [$eid]);
    foreach ($ps as $p) if (package_consumed((int) $p['id']) < package_capacity_min($p) / 60 - 0.001) return $p;
    return $ps ? end($ps) : null;
}
function last_session_date(int $eid): ?string
{
    return val('SELECT MAX(date) FROM sessions WHERE enrollment_id = ? AND status NOT IN (?, ?)', [$eid, ST_ANNULEE, ST_JUSTIF]);
}
function remaining_hours(int $eid): float
{
    $t = 0;
    foreach (rows('SELECT * FROM packages WHERE enrollment_id = ?', [$eid]) as $p) $t += package_capacity_min($p) / 60 - package_consumed((int) $p['id']);
    return round($t, 2);
}

/* ---------- séances ---------- */
/** Ajoute les séances manquantes d'un forfait, jour après jour sur les créneaux de la programmation. Idempotent. */
function generate_sessions(int $scheduleId, ?string $from = null): int
{
    return schedule_plan($scheduleId, $from, true)['added'];
}
/**
 * Calcule (et, si $insert, ajoute) les séances manquantes d'une programmation. Chaque créneau peut avoir sa propre durée.
 * Renvoie ['added' => nombre de séances, 'left' => minutes restantes non programmables (reliquat reporté au forfait suivant)].
 */
function schedule_plan(int $scheduleId, ?string $from = null, bool $insert = true): array
{
    $s = row('SELECT * FROM schedules WHERE id = ?', [$scheduleId]);
    $p = row('SELECT * FROM packages WHERE id = ?', [$s['package_id']]);
    $e = row('SELECT e.*, c.subject_id FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$s['enrollment_id']]);
    $slots = json_decode($s['slots'], true) ?: [];
    if (!$slots) return ['added' => 0, 'left' => 0];
    // plusieurs séances possibles le même jour (dans l'ordre des heures), chacune avec sa durée
    $byDay = [];
    foreach ($slots as $sl) $byDay[(int) $sl['jour']][] = [(int) $sl['debut'], slot_dur($sl, (int) $s['minutes'])];
    foreach ($byDay as &$hs) usort($hs, fn($x, $y) => $x[0] <=> $y[0]);
    unset($hs);
    // Minutes encore à programmer : capacité du forfait moins les séances qui comptent (durée réelle des séances faites).
    // Une séance n'est ajoutée que si le reste couvre une séance entière ; un petit reliquat est reporté au forfait suivant.
    $smin = schedule_min_duration($s);
    $left = package_capacity_min($p) - (int) val('SELECT COALESCE(SUM(' . SESS_EFF . '), 0) FROM sessions WHERE package_id = ? AND status NOT IN (?, ?, ?)', [$p['id'], ...ST_REMPLACEES]);
    $cur = $from ?: $p['start_date'];
    if (!$from) {
        // on reprend après la dernière séance qui compte (pas après des séances annulées, par exemple pendant une pause)…
        $lastExisting = val('SELECT MAX(date) FROM sessions WHERE package_id = ? AND status NOT IN (?, ?, ?)', [$p['id'], ...ST_REMPLACEES]);
        if ($lastExisting && $lastExisting >= $cur) $cur = add_days($lastExisting, 1);
        // … et jamais dans le passé quand le forfait a déjà des séances
        if (val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$p['id']]) && $cur < today()) $cur = today();
    }
    $added = 0;
    for ($guard = 0; $left >= $smin - 0.5 && $guard < 800; $guard++, $cur = add_days($cur, 1)) {
        $j = wd($cur);
        if (!isset($byDay[$j])) continue;
        if (date_blocked((int) $s['teacher_id'], (int) $e['id'], $cur)) continue;   // enseignante absente, élève en congé ou institut fermé
        foreach ($byDay[$j] as [$start, $dur]) {
            if ($left < $dur - 0.5) continue;   // le reste ne couvre pas cette séance entière : un créneau plus court peut encore passer
            // créneau déjà tenu par une séance de l'élève (pointée, prévue, absence justifiée) ou libéré par un report (la séance a lieu ailleurs) : jamais recréé
            if ($insert && val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND date = ? AND start_min = ? AND status IN (?, ?, ?, ?, ?)', [$e['id'], $cur, $start, ST_PREVUE, ST_FAITE, ST_ABSENT, ST_JUSTIF, ST_REPORTEE])) continue;
            if ($insert) insert_coded('sessions', 'SE', ['schedule_id' => $s['id'], 'package_id' => $p['id'], 'enrollment_id' => $e['id'], 'student_id' => $e['student_id'],
                'teacher_id' => $s['teacher_id'], 'subject_id' => $e['subject_id'], 'date' => $cur, 'start_min' => $start, 'minutes' => $dur, 'status' => ST_PREVUE], 5);
            $left -= $dur;
            $added++;
        }
    }
    return ['added' => $added, 'left' => max(0, (int) round($left))];
}
function set_session_status(int $id, string $status, ?int $teacherId = null, ?int $actualMin = null, ?array $report = null): void
{
    $s = row('SELECT * FROM sessions WHERE id = ?', [$id]);
    if (!$s) throw new RuntimeException('Séance introuvable.');
    if ($teacherId && (int) $s['teacher_id'] !== $teacherId) throw new RuntimeException('Cette séance ne vous est pas attribuée.');
    if (!in_array($status, [ST_PREVUE, ST_FAITE, ST_ABSENT, ST_JUSTIF, ST_ANNULEE], true)) throw new RuntimeException('Statut invalide.');
    if (in_array($status, [ST_FAITE, ST_ABSENT, ST_JUSTIF], true) && !has_started($s['date'], (int) $s['start_min'])) throw new RuntimeException(not_started_msg($s['date'], (int) $s['start_min']));
    if ($s['status'] === ST_REPORTEE) throw new RuntimeException('Cette séance a déjà été reportée : pointez la nouvelle séance.');
    if ($teacherId && $s['status'] === ST_ANNULEE) throw new RuntimeException('Cette séance a été annulée par l\'administration : elle ne peut plus être pointée.');
    if (payroll_closed(substr($s['date'], 0, 7), (int) $s['teacher_id']) && $s['status'] !== $status) throw new RuntimeException('Le mois de cette séance est clôturé pour les salaires.');
    $data = ['status' => $status, 'marked_at' => now_utc(), 'marked_by' => $teacherId ? 'enseignante' : 'administration', 'actual_min' => null, 'makeup_min' => null, 'makeup_note' => null];
    if ($status === ST_FAITE) {
        $fields = $report !== null ? session_report_fields($report, $teacherId !== null) : [];
        $data['actual_min'] = session_actual_min($s, $actualMin, (int) ($fields['makeup_min'] ?? 0));
        $data = $fields + $data;
    }
    tx(function () use ($s, $data) {
        update('sessions', (int) $s['id'], $data);
        // Absence justifiée, annulation ou séance raccourcie : une séance est ajoutée en fin de forfait dès que le reste couvre une séance entière ;
        // retour en arrière : la séance devenue en trop est retirée.
        rebalance_package((int) $s['package_id']);
    });
    audit('seance_statut', $s['code'] . ' → ' . $status . ($data['actual_min'] !== null && (int) $data['actual_min'] !== (int) $s['minutes'] ? ' (' . (int) $data['actual_min'] . ' min sur ' . (int) $s['minutes'] . ')' : ''));
}
/** Délai (jours) pendant lequel l'enseignante peut changer le statut d'une séance déjà pointée ; ensuite, demande à l'administration. */
const AMEND_DAYS = 7;
/** Corrige une séance déjà pointée : rapport, durée réelle et statut (faite / absence justifiée / absence non justifiée).
 *  Le rapport se corrige à tout moment ; le statut seulement dans les AMEND_DAYS jours (enseignante) et tant que le mois de salaires n'est pas clôturé. */
function amend_session(int $id, string $status, ?int $actualMin, array $report, ?int $teacherId = null): string
{
    $s = row('SELECT * FROM sessions WHERE id = ?', [$id]);
    if (!$s) throw new RuntimeException('Séance introuvable.');
    if ($teacherId && (int) $s['teacher_id'] !== $teacherId) throw new RuntimeException('Cette séance ne vous est pas attribuée.');
    if (!in_array($s['status'], [ST_FAITE, ST_ABSENT, ST_JUSTIF], true)) throw new RuntimeException('Cette séance n\'est pas encore pointée.');
    if (!in_array($status, [ST_FAITE, ST_ABSENT, ST_JUSTIF], true)) throw new RuntimeException('Statut invalide.');
    if ($status === $s['status']) {
        if ($status !== ST_FAITE) return 'Aucun changement.';
        update_session_report($id, $actualMin, $report, $teacherId);
        return 'Rapport enregistré.';
    }
    if ($teacherId && $s['date'] < add_days(today(), -AMEND_DAYS)) throw new RuntimeException('Cette séance date de plus de ' . AMEND_DAYS . ' jours : demandez à l\'administration de changer son statut (le rapport reste modifiable).');
    $rep = null;
    if ($status === ST_FAITE) { $rep = $report; session_report_fields($report, $teacherId !== null); }
    if ($s['status'] === ST_FAITE && trim((string) $s['report_content'] . (string) $s['report_comment'] . (string) $s['report_homework']) !== '' && !payroll_closed(substr($s['date'], 0, 7), (int) $s['teacher_id']))
        insert('session_report_history', ['session_id' => $id, 'saved_at' => now_utc(), 'saved_by' => $teacherId ? 'enseignante' : 'administration',
            'report_content' => $s['report_content'], 'report_progress' => $s['report_progress'], 'report_comment' => $s['report_comment'], 'report_homework' => $s['report_homework'], 'actual_min' => $s['actual_min']]);
    set_session_status($id, $status, $teacherId, $status === ST_FAITE ? $actualMin : null, $rep);
    audit('seance_statut_corrige', $s['code'] . ' : ' . $s['status'] . ' → ' . $status);
    return 'Statut corrigé : ' . $status . '.' . ($status === ST_JUSTIF ? ' Une séance de remplacement est ajoutée en fin de forfait.' : ($s['status'] === ST_JUSTIF ? ' La séance de remplacement en trop est retirée.' : ''));
}
/** Annule le pointage d'une séance (administration) : elle redevient « Prévue », l'enseignante la retrouve dans « À pointer ». Le rapport existant est gardé dans l'historique. */
function unmark_session(int $id): string
{
    $s = row('SELECT * FROM sessions WHERE id = ?', [$id]);
    if (!$s) throw new RuntimeException('Séance introuvable.');
    if (!in_array($s['status'], [ST_FAITE, ST_ABSENT, ST_JUSTIF], true)) throw new RuntimeException('Cette séance n\'est pas pointée.');
    if (payroll_closed(substr($s['date'], 0, 7), (int) $s['teacher_id'])) throw new RuntimeException('Le mois de cette séance est clôturé pour les salaires : rouvrez-le dans Salaires avant d\'annuler le pointage.');
    $hadReport = trim((string) $s['report_content'] . (string) $s['report_comment'] . (string) $s['report_homework']) !== '';
    tx(function () use ($s, $hadReport) {
        if ($hadReport) insert('session_report_history', ['session_id' => (int) $s['id'], 'saved_at' => now_utc(), 'saved_by' => 'administration',
            'report_content' => $s['report_content'], 'report_progress' => $s['report_progress'], 'report_comment' => $s['report_comment'], 'report_homework' => $s['report_homework'], 'actual_min' => $s['actual_min']]);
        update('sessions', (int) $s['id'], ['status' => ST_PREVUE, 'actual_min' => null, 'makeup_min' => null, 'makeup_note' => null, 'marked_at' => null, 'marked_by' => null, 'report_content' => null, 'report_progress' => null, 'report_comment' => null, 'report_homework' => null]);
        rebalance_package((int) $s['package_id']);
    });
    audit('seance_pointage_annule', $s['code'] . ' : ' . $s['status'] . ' → ' . ST_PREVUE);
    return 'Pointage annulé : la séance du ' . fd($s['date']) . ' est de nouveau « Prévue »' . ($hadReport ? ' (ancien rapport conservé dans l\'historique)' : '') . '.';
}
/** Versions précédentes du rapport d'une séance (la plus récente d'abord). */
function report_history(int $sid): array { return rows('SELECT * FROM session_report_history WHERE session_id = ? ORDER BY id DESC', [$sid]); }
/** Pointe d'un coup les élèves d'une séance de groupe : une durée commune, un statut et un rapport propres à chaque élève. Tout est vérifié avant d'enregistrer quoi que ce soit. */
function group_mark(array $ids, int $teacherId, ?int $actualMin, array $status, array $collective, array $comment = []): string
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) throw new RuntimeException('Aucun élève à pointer.');
    // Le rapport collectif (contenu, avancement, devoirs) est rédigé une fois et copié sur chaque élève présent ; le commentaire reste individuel et facultatif.
    $collect = ['content' => (string) ($collective['content'] ?? ''), 'progress' => (string) ($collective['progress'] ?? ''), 'homework' => (string) ($collective['homework'] ?? '')];
    $plan = []; $present = 0;
    foreach ($ids as $id) {
        $s = row('SELECT s.*, st.name sname FROM sessions s JOIN students st ON st.id = s.student_id WHERE s.id = ?', [$id]);
        if (!$s || (int) $s['teacher_id'] !== $teacherId) throw new RuntimeException('Cette séance ne vous est pas attribuée.');
        if ($s['status'] !== ST_PREVUE) throw new RuntimeException($s['sname'] . ' est déjà pointé(e) : rechargez la page.');
        if (!has_started($s['date'], (int) $s['start_min'])) throw new RuntimeException(not_started_msg($s['date'], (int) $s['start_min']));
        $st = (string) ($status[$id] ?? ST_FAITE);
        if (!in_array($st, [ST_FAITE, ST_ABSENT, ST_JUSTIF], true)) throw new RuntimeException('Statut invalide.');
        $rep = null;
        if ($st === ST_FAITE) {
            $present++;
            $rep = $collect + ['comment' => (string) ($comment[$id] ?? '')];
        }
        $plan[] = [$id, $st, $rep];
    }
    if ($present && trim($collect['content']) === '') throw new RuntimeException('Le rapport du groupe est obligatoire : décrivez le contenu travaillé (même commun à tout le groupe).');
    foreach ($plan as [$id, $st, $rep]) {
        if ($rep !== null) { try { session_report_fields($rep, true); } catch (RuntimeException $ex) { throw new RuntimeException($ex->getMessage()); } }
    }
    foreach ($plan as [$id, $st, $rep]) set_session_status($id, $st, $teacherId, $st === ST_FAITE ? $actualMin : null, $rep);
    return count($plan) . ' élève(s) pointé(s) : ' . $present . ' présent(s) avec le rapport du groupe' . (count($plan) - $present ? ', ' . (count($plan) - $present) . ' absent(s)' : '') . '. Merci !';
}
/** Modifie le rapport du groupe déjà pointé : le rapport collectif est copié sur chaque élève présent, chacun garde son commentaire (ou le nouveau, s'il est fourni). L'ancienne version reste dans l'historique. */
function group_update_report(array $ids, int $teacherId, array $collective, array $comment = []): string
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $content = trim((string) ($collective['content'] ?? ''));
    if (!$ids) throw new RuntimeException('Aucun élève présent à mettre à jour.');
    if ($content === '') throw new RuntimeException('Le rapport du groupe est obligatoire : décrivez le contenu travaillé.');
    $n = 0;
    foreach ($ids as $id) {
        $s = row('SELECT * FROM sessions WHERE id = ?', [$id]);
        if (!$s || (int) $s['teacher_id'] !== $teacherId) throw new RuntimeException('Cette séance ne vous est pas attribuée.');
        if ($s['status'] !== ST_FAITE) continue;
        $mk = (int) ($s['makeup_min'] ?? 0);
        $cm = array_key_exists($id, $comment) ? (string) $comment[$id] : (string) ($s['report_comment'] ?? '');
        update_session_report($id, (int) ($s['actual_min'] ?? $s['minutes']) - $mk, [
            'content' => $content, 'progress' => (string) ($collective['progress'] ?? ''), 'homework' => (string) ($collective['homework'] ?? ''),
            'comment' => $cm, 'makeup' => $mk, 'makeup_note' => (string) ($s['makeup_note'] ?? '')], $teacherId);
        $n++;
    }
    if (!$n) throw new RuntimeException('Aucun élève présent dans cette sélection : rien à modifier.');
    return "Rapport du groupe mis à jour pour $n élève(s).";
}
const PROGRESSIONS = ['Acquis', 'En cours', 'À revoir'];
/** Durée réelle d'une séance faite : entre 5 minutes et la durée prévue (jamais plus). */
function session_actual_min(array $s, ?int $actual, int $makeup = 0): int
{
    $planned = (int) $s['minutes'];
    if ($makeup < 0 || $makeup > MAKEUP_MAX) throw new RuntimeException('Le rattrapage est limité à ' . MAKEUP_MAX . ' minutes par séance.');
    if ($actual === null || $actual <= 0) return $planned + $makeup;
    if ($actual > $planned) throw new RuntimeException('La séance ne peut pas durer plus que prévu (' . $planned . ' min), hors rattrapage.');
    if ($actual < 5) throw new RuntimeException('Durée réelle trop courte (5 minutes au minimum).');
    return $actual + $makeup;
}
/** Minutes de rattrapage au plus par séance (une séance ratée récupérée en plus de la séance du jour). */
const MAKEUP_MAX = 60;
/** Champs du rapport de cours ; le contenu est obligatoire quand c'est l'enseignante qui pointe. */
function session_report_fields(array $r, bool $required): array
{
    $content = mb_substr(trim((string) ($r['content'] ?? '')), 0, 2000);
    if ($required && $content === '') throw new RuntimeException('Le rapport de cours est obligatoire : indiquez au moins le contenu travaillé.');
    $prog = (string) ($r['progress'] ?? '');
    $mk = max(0, (int) ($r['makeup'] ?? 0)); $mkNote = mb_substr(trim((string) ($r['makeup_note'] ?? '')), 0, 250);
    if ($mk > 0 && $mkNote === '') throw new RuntimeException('Rattrapage : indiquez quelle séance ratée est rattrapée (date ou motif).');
    return ['makeup_min' => $mk ?: null, 'makeup_note' => $mk ? $mkNote : null, 'report_content' => $content ?: null, 'report_progress' => in_array($prog, PROGRESSIONS, true) ? $prog : null,
        'report_comment' => mb_substr(trim((string) ($r['comment'] ?? '')), 0, 1000) ?: null, 'report_homework' => mb_substr(trim((string) ($r['homework'] ?? '')), 0, 1000) ?: null];
}
/** Corrige la durée réelle et le rapport d'une séance déjà faite (enseignante : ses séances ; mois clôturé : rapport seulement). */
function update_session_report(int $id, ?int $actualMin, array $report, ?int $teacherId = null): void
{
    $s = row('SELECT * FROM sessions WHERE id = ?', [$id]);
    if (!$s) throw new RuntimeException('Séance introuvable.');
    if ($teacherId && (int) $s['teacher_id'] !== $teacherId) throw new RuntimeException('Cette séance ne vous est pas attribuée.');
    if ($s['status'] !== ST_FAITE) throw new RuntimeException('Le rapport se remplit sur une séance faite.');
    $data = session_report_fields($report, $teacherId !== null);
    $actual = session_actual_min($s, $actualMin, (int) ($data['makeup_min'] ?? 0));
    if ($actual !== (int) ($s['actual_min'] ?? $s['minutes'])) {
        if (payroll_closed(substr($s['date'], 0, 7), (int) $s['teacher_id'])) throw new RuntimeException('Le mois de cette séance est clôturé pour les salaires : la durée ne peut plus changer (le rapport, si).');
        $data['actual_min'] = $actual;
    }
    // ce qui change après coup est gardé : l'ancienne version du rapport reste consultable par l'administration
    $changed = isset($data['actual_min']);
    foreach (['report_content', 'report_progress', 'report_comment', 'report_homework'] as $k) if ((string) ($data[$k] ?? '') !== (string) ($s[$k] ?? '')) $changed = true;
    $hadReport = trim((string) $s['report_content'] . (string) $s['report_comment'] . (string) $s['report_homework']) !== '';
    tx(function () use ($s, $data, $changed, $hadReport, $teacherId) {
        if ($changed && $hadReport) insert('session_report_history', ['session_id' => (int) $s['id'], 'saved_at' => now_utc(), 'saved_by' => $teacherId ? 'enseignante' : 'administration',
            'report_content' => $s['report_content'], 'report_progress' => $s['report_progress'], 'report_comment' => $s['report_comment'], 'report_homework' => $s['report_homework'], 'actual_min' => $s['actual_min']]);
        update('sessions', (int) $s['id'], $data); rebalance_package((int) $s['package_id']);
    });
    audit('seance_rapport', $s['code'] . (isset($data['actual_min']) ? ' · durée ' . $data['actual_min'] . ' min' : ''));
}
/** Remet un forfait d'aplomb : ajoute une séance en fin de forfait si le reste couvre une séance entière, retire les séances à venir en trop. */
function rebalance_package(int $pid): void
{
    $p = row('SELECT * FROM packages WHERE id = ?', [$pid]);
    $sch = $p ? row('SELECT * FROM schedules WHERE package_id = ? ORDER BY id DESC LIMIT 1', [$pid]) : null;
    if (!$p || !$sch || ($p['kind'] ?? '') === 'regularisation') return;
    $left = package_capacity_min($p) - (int) round(package_planned($pid) * 60);
    if ($left >= schedule_min_duration($sch)) {
        $last = last_session_date((int) $p['enrollment_id']);
        generate_sessions((int) $sch['id'], add_days(max($last ?: today(), today()), 1));
    }
    for ($guard = 0; $left < 0 && $guard < 50; $guard++) {
        $extra = row('SELECT id, minutes FROM sessions WHERE package_id = ? AND status = ? AND date > ? ORDER BY date DESC, start_min DESC LIMIT 1', [$pid, ST_PREVUE, today()]);
        if (!$extra) break;
        q('DELETE FROM sessions WHERE id = ?', [$extra['id']]);
        $left += (int) $extra['minutes'];
    }
}
/** Séances prévues du même groupe, au même moment, que la séance donnée (elle comprise). */
/** Toutes les séances du même groupe au même créneau (quel que soit leur statut). */
function group_all_sessions(array $s): array
{
    $gid = (int) val('SELECT group_id FROM enrollments WHERE id = ?', [$s['enrollment_id']]);
    if (!$gid) return [$s];
    return rows('SELECT x.* FROM sessions x JOIN enrollments e ON e.id = x.enrollment_id WHERE e.group_id = ? AND x.date = ? AND x.start_min = ? AND x.teacher_id = ? ORDER BY x.id',
        [$gid, $s['date'], $s['start_min'], $s['teacher_id']]);
}
function group_session_ids(array $s): array
{
    $gid = (int) val('SELECT group_id FROM enrollments WHERE id = ?', [$s['enrollment_id']]);
    if (!$gid) return [(int) $s['id']];
    return array_map('intval', array_column(rows('SELECT x.id FROM sessions x JOIN enrollments e ON e.id = x.enrollment_id WHERE e.group_id = ? AND x.date = ? AND x.start_min = ? AND x.teacher_id = ? AND x.status = ?',
        [$gid, $s['date'], $s['start_min'], $s['teacher_id'], ST_PREVUE]), 'id')) ?: [(int) $s['id']];
}
/**
 * Annule un report : la séance d'origine redevient « Prévue » et la séance de remplacement est supprimée
 * (tout le binôme ou le groupe ensemble). Refusé si une séance de remplacement est déjà pointée ou reportée à son tour.
 */
function cancel_report(int $id): string
{
    $s = row('SELECT * FROM sessions WHERE id = ?', [$id]);
    if (!$s || $s['status'] !== ST_REPORTEE) throw new RuntimeException('Cette séance n\'est pas reportée.');
    $gid = (int) val('SELECT group_id FROM enrollments WHERE id = ?', [$s['enrollment_id']]);
    $ids = $gid ? array_map('intval', array_column(rows('SELECT x.id FROM sessions x JOIN enrollments e ON e.id = x.enrollment_id WHERE e.group_id = ? AND x.date = ? AND x.start_min = ? AND x.teacher_id = ? AND x.status = ?',
        [$gid, $s['date'], $s['start_min'], $s['teacher_id'], ST_REPORTEE]), 'id')) : [(int) $s['id']];
    $plan = [];
    foreach ($ids as $oid) {
        $o = row('SELECT s.*, st.name sn FROM sessions s JOIN students st ON st.id = s.student_id WHERE s.id = ?', [$oid]);
        $reps = rows('SELECT * FROM sessions WHERE rescheduled_from = ?', [$oid]);
        foreach ($reps as $r) {
            if ($r['status'] === ST_REPORTEE) throw new RuntimeException('La séance de remplacement de ' . $o['sn'] . ' (' . fd($r['date']) . ') a elle-même été reportée : annulez d\'abord ce report-là.');
            if ($r['status'] !== ST_PREVUE) throw new RuntimeException('La séance de remplacement de ' . $o['sn'] . ' (' . fd($r['date']) . ') est « ' . $r['status'] . ' » : annulez d\'abord son pointage.');
            if (payroll_closed(substr($r['date'], 0, 7), (int) $r['teacher_id'])) throw new RuntimeException('Le mois de la séance de remplacement est clôturé pour les salaires : rouvrez-le d\'abord.');
        }
        if (payroll_closed(substr($o['date'], 0, 7), (int) $o['teacher_id'])) throw new RuntimeException('Le mois de cette séance est clôturé pour les salaires : rouvrez-le dans Salaires d\'abord.');
        $plan[] = [$o, $reps];
    }
    tx(function () use ($plan) {
        foreach ($plan as [$o, $reps]) {
            foreach ($reps as $r) q('DELETE FROM sessions WHERE id = ?', [$r['id']]);
            update('sessions', (int) $o['id'], ['status' => ST_PREVUE, 'reason' => null]);
            if ($o['package_id']) rebalance_package((int) $o['package_id']);
            audit('seance_report_annule', $o['code'] . ' : remise au ' . $o['date'] . ' ' . hm((int) $o['start_min']) . ($reps ? ' · remplacement supprimé : ' . implode(', ', array_column($reps, 'code')) : ''));
        }
    });
    [$o, $reps] = $plan[0];
    $names = implode(', ', array_map(fn($p) => $p[0]['sn'], $plan));
    $what = 'Report annulé pour ' . $names . ' : la séance du ' . fd($o['date']) . ' à ' . hm((int) $o['start_min']) . ' est de nouveau prévue';
    notify('enseignant', (int) $o['teacher_id'], 'Report annulé : ' . $names, 'La séance du ' . fd($o['date']) . ' à ' . hm((int) $o['start_min']) . ' est rétablie' . ($reps ? ' ; celle du ' . fd($reps[0]['date']) . ' est retirée de votre planning' : '') . '.', url('prof'), 'rep-' . $o['id']);
    return $what . ($reps ? ' et celle du ' . fd($reps[0]['date']) . ' est supprimée.' : '.') . (has_started($o['date'], (int) $o['start_min']) ? ' Cette date est passée : pointez-la (Faite ou absence).' : '');
}
/** Élèves d'un groupe ou d'un binôme restés à l'ancienne date lors d'un report ou d'un déplacement (séance déjà pointée, annulée…). */
function left_behind_set(string $verb, array $rows): void
{
    $GLOBALS['left_behind'] = array_map(fn($x) => trim((string) ($x['sname'] ?? $x['name'] ?? '')) . ' n\'est pas ' . $verb . ' : sa séance du ' . fd($x['date']) . ' est « ' . $x['status'] . ' »', $rows);
}
/** Message d'avertissement à afficher après le report ou le déplacement, puis effacé. */
function left_behind_msg(): string
{
    $l = $GLOBALS['left_behind'] ?? []; $GLOBALS['left_behind'] = [];
    return $l ? 'Attention : ' . implode(' ; ', $l) . '. Corrigez sa séance si besoin, ou reportez sa séance suivante.' : '';
}
/** Reporte une séance ; pour un groupe, toute la séance du groupe est reportée. Renvoie le(s) code(s) créé(s). */
function reschedule_session(int $id, string $date, int $start, string $reason, ?int $teacherId = null): string
{
    $s = row('SELECT * FROM sessions WHERE id = ?', [$id]);
    if (!$s) throw new RuntimeException('Séance introuvable.');
    if ($teacherId && (int) $s['teacher_id'] !== $teacherId) throw new RuntimeException('Cette séance ne vous est pas attribuée.');
    if ($s['status'] !== ST_PREVUE) throw new RuntimeException('Seule une séance prévue peut être reportée.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new RuntimeException('Date invalide.');
    $ids = group_session_ids($s);
    $in = implode(',', $ids);
    $clash = val("SELECT code FROM sessions WHERE teacher_id = ? AND date = ? AND status = ? AND id NOT IN ($in) AND start_min < ? AND start_min + minutes > ?",
        [$s['teacher_id'], $date, ST_PREVUE, $start + (int) $s['minutes'], $start]);
    if ($clash) throw new RuntimeException("L'enseignant a déjà une séance sur ce créneau ($clash).");
    foreach ($ids as $sid) {
        $stu = (int) val('SELECT student_id FROM sessions WHERE id = ?', [$sid]);
        $st = row('SELECT s.name, f.phone FROM students s LEFT JOIN families f ON f.id = s.family_id WHERE s.id = ?', [$stu]);
        if ($st && ($busy = person_busy_on($stu, (string) $st['phone'], (string) $st['name'], $date, $start, (int) $s['minutes'], 0, $ids)))
            throw new RuntimeException($st['name'] . ' a déjà ' . $busy . ' ce jour-là.');
    }
    $left = array_values(array_filter(group_all_sessions($s), fn($x) => !in_array((int) $x['id'], $ids, true) && $x['status'] !== ST_REPORTEE));
    if ($left) foreach ($left as &$lx) $lx['sname'] = (string) val('SELECT name FROM students WHERE id = ?', [$lx['student_id']]);
    unset($lx);
    left_behind_set('reporté(e)', $left);
    return tx(function () use ($ids, $date, $start, $reason) {
        $codes = [];
        foreach ($ids as $sid) {
            $x = row('SELECT * FROM sessions WHERE id = ?', [$sid]);
            update('sessions', $sid, ['status' => ST_REPORTEE, 'reason' => mb_substr($reason, 0, 250)]);
            [, $code] = insert_coded('sessions', 'SE', ['schedule_id' => $x['schedule_id'], 'package_id' => $x['package_id'], 'enrollment_id' => $x['enrollment_id'],
                'student_id' => $x['student_id'], 'teacher_id' => $x['teacher_id'], 'subject_id' => $x['subject_id'], 'date' => $date, 'start_min' => $start,
                'minutes' => $x['minutes'], 'status' => ST_PREVUE, 'rescheduled_from' => $x['id']], 5);
            audit('seance_report', $x['code'] . " → $code $date " . hm($start));
            $codes[] = $code;
        }
        return implode(', ', $codes);
    });
}

/** Corrige la date ou l'heure d'une séance prévue (erreur de saisie) sans la marquer « Reportée » : la même séance est déplacée, pour tout le groupe s'il y en a un. */
function correct_session(int $id, string $date, int $start): string
{
    $s = row('SELECT * FROM sessions WHERE id = ?', [$id]);
    if (!$s) throw new RuntimeException('Séance introuvable.');
    if ($s['status'] !== ST_PREVUE) throw new RuntimeException('Seule une séance prévue peut être corrigée.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new RuntimeException('Date invalide.');
    if ($date === $s['date'] && $start === (int) $s['start_min']) throw new RuntimeException("La date et l'heure sont déjà celles de cette séance.");
    $ids = group_session_ids($s);
    $in = implode(',', $ids);
    $clash = val("SELECT code FROM sessions WHERE teacher_id = ? AND date = ? AND status = ? AND id NOT IN ($in) AND start_min < ? AND start_min + minutes > ?",
        [$s['teacher_id'], $date, ST_PREVUE, $start + (int) $s['minutes'], $start]);
    if ($clash) throw new RuntimeException("L'enseignant a déjà une séance sur ce créneau ($clash).");
    foreach ($ids as $sid) {
        $stu = (int) val('SELECT student_id FROM sessions WHERE id = ?', [$sid]);
        $st = row('SELECT s.name, f.phone FROM students s LEFT JOIN families f ON f.id = s.family_id WHERE s.id = ?', [$stu]);
        if ($st && ($busy = person_busy_on($stu, (string) $st['phone'], (string) $st['name'], $date, $start, (int) $s['minutes'], 0, $ids)))
            throw new RuntimeException($st['name'] . ' a déjà ' . $busy . ' ce jour-là.');
    }
    return tx(function () use ($ids, $date, $start, $s) {
        $codes = [];
        foreach ($ids as $sid) {
            $x = row('SELECT * FROM sessions WHERE id = ?', [$sid]);
            update('sessions', $sid, ['date' => $date, 'start_min' => $start]);
            audit('seance_corrigee', $x['code'] . ' ' . $x['date'] . ' ' . hm((int) $x['start_min']) . " → $date " . hm($start));
            $codes[] = $x['code'];
        }
        return implode(', ', $codes);
    });
}

/* ---------- élèves et familles ---------- */
function family_for_phone(string $phone, string $parent = '', string $email = ''): int
{
    $f = family_by_phone($phone);
    if ($f) {
        $upd = [];
        if (!$f['parent_name'] && $parent) $upd['parent_name'] = $parent;
        if (!$f['email'] && $email) $upd['email'] = $email;
        update('families', (int) $f['id'], $upd);
        return (int) $f['id'];
    }
    return insert('families', ['phone' => $phone, 'parent_name' => $parent, 'email' => $email, 'created_at' => now_utc()]);
}
/** La famille d'un numéro : son numéro principal ou son second numéro. */
function family_by_phone(string $phone): ?array
{
    return $phone === '' ? null : row('SELECT * FROM families WHERE phone = ? OR phone2 = ? ORDER BY id LIMIT 1', [$phone, $phone]);
}
/** Les numéros connus de la famille d'un numéro (le numéro lui-même s'il n'y a pas de famille). */
function family_phones(string $phone): array
{
    $f = family_by_phone($phone);
    return $f ? array_values(array_filter([$f['phone'], $f['phone2']])) : [$phone];
}
/** Numéros d'une famille : principal et second ; un numéro ne peut appartenir qu'à une seule famille. */
function set_family_phones(int $fid, string $phone, string $phone2 = ''): void
{
    $tel = norm_tel($phone); $tel2 = trim($phone2) !== '' ? norm_tel($phone2) : '';
    if ($tel === '') throw new RuntimeException('Le numéro WhatsApp est obligatoire.');
    if ($tel2 === $tel) $tel2 = '';
    foreach (array_filter([$tel, $tel2]) as $t) if (val('SELECT COUNT(*) FROM families WHERE (phone = ? OR phone2 = ?) AND id <> ?', [$t, $t, $fid])) throw new RuntimeException("Le numéro $t appartient déjà à une autre famille : utilisez « Fusionner avec une autre famille ».");
    update('families', $fid, ['phone' => $tel, 'phone2' => $tel2 ?: null]);
}
/** Réunit deux fiches famille (deux parents, numéro changé…) : élèves, demandes, absences et appareils passent dans $into ; l'autre numéro devient le second numéro si la place est libre. */
function merge_families(int $from, int $into): string
{
    if ($from === $into) throw new RuntimeException('Choisissez une autre famille.');
    $a = row('SELECT * FROM families WHERE id = ?', [$from]); $b = row('SELECT * FROM families WHERE id = ?', [$into]);
    if (!$a || !$b) throw new RuntimeException('Famille introuvable.');
    tx(function () use ($a, $b) {
        foreach (['students', 'requests', 'absence_requests'] as $t) q("UPDATE $t SET family_id = ? WHERE family_id = ?", [$b['id'], $a['id']]);
        q("UPDATE push_subs SET user_id = ? WHERE role = 'famille' AND user_id = ?", [$b['id'], $a['id']]);
        $upd = [];
        if (!$b['parent_name'] && $a['parent_name']) $upd['parent_name'] = $a['parent_name'];
        if (!$b['email'] && $a['email']) $upd['email'] = $a['email'];
        if (!$b['access_hash'] && $a['access_hash']) $upd['access_hash'] = $a['access_hash'];
        q('DELETE FROM families WHERE id = ?', [$a['id']]);
        if (!$b['phone2'] && $a['phone'] !== $b['phone']) $upd['phone2'] = $a['phone'];
        if ($upd) update('families', (int) $b['id'], $upd);
    });
    audit('familles_fusionnees', "famille #{$a['id']} ({$a['phone']}) → famille #{$b['id']} ({$b['phone']})");
    return 'Familles réunies : tous les élèves sont maintenant dans la famille de ' . ($b['parent_name'] ?: $b['phone']) . '.' . (!$b['phone2'] && $a['phone'] !== $b['phone'] ? ' Le numéro ' . $a['phone'] . ' devient son second numéro.' : '') . ($a['access_hash'] && $b['access_hash'] ? " L'ancien code d'accès de l'autre famille ne fonctionne plus." : '');
}
/** Déplace un élève vers une autre famille (inscrit par erreur sous le mauvais numéro…). */
function move_student(int $sid, int $toFamily): string
{
    $s = row('SELECT * FROM students WHERE id = ?', [$sid]);
    $f = row('SELECT * FROM families WHERE id = ?', [$toFamily]);
    if (!$s || !$f) throw new RuntimeException('Élève ou famille introuvable.');
    if ((int) $s['family_id'] === $toFamily) throw new RuntimeException('L\'élève est déjà dans cette famille.');
    update('students', $sid, ['family_id' => $toFamily]);
    audit('eleve_deplace', $s['code'] . " : famille #{$s['family_id']} → #$toFamily");
    return $s['name'] . ' rejoint la famille de ' . ($f['parent_name'] ?: $f['phone']) . '.';
}
/** Même téléphone ET même nom complet = même élève ; même téléphone, autre prénom = frère ou sœur. */
/**
 * Frais d'inscription dus pour cet élève ? Une seule fois par élève : jamais pour un élève qui les a payés,
 * ni pour un élève qui a déjà été inscrit à l'institut (y compris avant l'application, repris de l'ancien classeur).
 */
function fee_due(?array $student, int $exceptEnrollment = 0): bool
{
    if (frais() <= 0) return false;
    if (!$student) return true;
    if ((int) $student['fee_paid']) return false;
    return !val('SELECT 1 FROM enrollments WHERE student_id = ? AND id <> ? LIMIT 1', [$student['id'], $exceptEnrollment]);
}
/** Élève d'une demande : lié directement, sinon retrouvé par numéro et nom. */
function request_student(array $r): ?array
{
    if (!empty($r['student_id']) && ($s = row('SELECT * FROM students WHERE id = ?', [(int) $r['student_id']]))) return $s;
    return find_student((string) $r['phone'], (string) $r['name']);
}
function find_student(string $phone, string $name): ?array
{
    $n = norm($name);
    foreach (rows('SELECT s.* FROM students s JOIN families f ON f.id = s.family_id WHERE f.phone = ? OR f.phone2 = ?', [$phone, $phone]) as $s) if (norm($s['name']) === $n) return $s;
    return null;
}
function siblings(string $phone, string $name): array
{
    $n = norm($name);
    return array_values(array_filter(rows('SELECT s.* FROM students s JOIN families f ON f.id = s.family_id WHERE f.phone = ? OR f.phone2 = ?', [$phone, $phone]), fn($s) => norm($s['name']) !== $n));
}

/* ---------- validation d'une demande ---------- */
function validate_request(int $rid, float $amount, string $method, ?string $start, ?string $proofPath = null, ?string $proofMime = null, bool $chargeFee = true): array
{
    $r = row('SELECT * FROM requests WHERE id = ?', [$rid]);
    if (!$r) throw new RuntimeException('Demande introuvable.');
    if ($r['status'] === DEM_INSCRITE) throw new RuntimeException('Cette demande est déjà validée.');
    if ($r['kind'] === 'renouvellement') return renew((int) $r['enrollment_id'], request_hours($r), $amount, $method, $proofPath ?: $r['proof_path'], $proofMime ?: $r['proof_mime'], $rid);

    $opts = json_decode((string) $r['options'], true) ?: [];
    $o = $opts[(int) $r['choice']] ?? null;
    if (!$o) throw new RuntimeException('Choisissez d\'abord un créneau.');
    $course = courses()[(int) $r['course_id']];
    $gid = !empty($o['groupe']) ? (int) $o['groupe'] : null;
    $minutes = $gid ? (int) ($o['minutes'] ?? $r['minutes']) : (int) $r['minutes'];
    if ($gid) {
        $g = group_row($gid);
        if (!$g || $g['status'] !== 'Actif') throw new RuntimeException("Ce groupe n'existe plus. Relancez la recherche.");
        if (count(group_members($gid)) >= group_capacity($g['type'])) throw new RuntimeException('Ce groupe est complet depuis la proposition. Relancez la recherche.');
        if ($c = hold_conflict($r)) throw new RuntimeException('Impossible de valider : ' . $c . '. Libérez d\'abord cette réservation si elle a expiré côté famille.');
        $o['slots'] = json_decode($g['slots'], true) ?: $o['slots'];
        $o['tid'] = (int) $g['teacher_id'];
        $minutes = (int) $g['minutes'];
    } else {
        $occ = occupied_slots();
        foreach ($o['slots'] as $sl) if (slot_busy($occ, (int) $o['tid'], (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, $minutes)))
            throw new RuntimeException('Ce créneau vient d\'être pris par une autre inscription. Relancez la recherche.');
        if ($c = hold_conflict($r)) throw new RuntimeException('Impossible de valider : ' . $c . '. Libérez d\'abord cette réservation si la famille ne donne pas suite.');
    }

    return tx(function () use ($r, $o, $course, $amount, $method, $start, $proofPath, $proofMime, $gid, $minutes, $chargeFee) {
        $out = [];
        // Inscription directe d'un élève déjà connu : on le reprend tel quel (même sans téléphone).
        $st = !empty($r['student_id']) ? row('SELECT * FROM students WHERE id = ?', [(int) $r['student_id']]) : null;
        $fam = $st ? (int) $st['family_id'] : family_for_phone($r['phone'], (string) $r['parent_name'], (string) $r['email']);
        $st = $st ?: find_student($r['phone'], $r['name']);
        if ($st) {
            $sid = (int) $st['id'];
            $out[] = 'Élève existant ' . $st['code'] . ' réutilisé';
        } else {
            $tz = tz_from_tel($r['phone']);
            [$sfn, $sln] = ($r['first_name'] ?? null) !== null || ($r['last_name'] ?? null) !== null ? [(string) $r['first_name'], (string) $r['last_name']] : split_name((string) $r['name']);
            [$sid, $code] = insert_coded('students', 'EL', ['family_id' => $fam, 'name' => $r['name'], 'first_name' => $sfn, 'last_name' => $sln, 'email' => $r['email'], 'age' => $r['age'] ?: null, 'gender' => $r['gender'],
                'audience' => $r['audience'], 'country' => pays_from_tz($tz), 'tz' => $tz, 'fee_paid' => 0, 'status' => 'Actif', 'created_at' => now_utc()]);
            $out[] = "Élève $code créé" . (siblings($r['phone'], $r['name']) ? ' (fratrie reconnue, pas un doublon)' : '');
        }
        if (!$gid && is_group_type($r['type'])) {
            $gid = create_group((int) $o['tid'], (int) $course['id'], (string) $r['level'], $r['type'], $o['slots'], $minutes);
            $out[] = 'Nouveau groupe ' . val('SELECT code FROM class_groups WHERE id = ?', [$gid]) . ' créé (' . group_capacity($r['type']) . ' places)';
        } elseif ($gid) {
            $out[] = 'Ajouté(e) au groupe ' . val('SELECT code FROM class_groups WHERE id = ?', [$gid]);
        }
        $sbusy = student_week_busy($sid, (string) $r['phone'], (string) $r['name'], (int) $r['id']);
        foreach ($o['slots'] as $sl) if ($c = week_clash($sbusy, (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, $minutes))) $out[] = '⚠ ' . JOURS[(int) $sl['jour']] . ' ' . hm((int) $sl['debut']) . " : l'élève a déjà $c";
        [$eid, $ecode] = insert_coded('enrollments', 'INS', ['student_id' => $sid, 'course_id' => $course['id'], 'topics_label' => topics_label(request_topics($r)) ?: null, 'level' => $r['level'], 'type' => $r['type'],
            'teacher_id' => $o['tid'], 'group_id' => $gid, 'created_on' => today(), 'status' => 'Active']);
        $startDate = $start ?: add_days(today(), 1);
        $hours = request_hours($r);
        $price = request_amount($r);
        [$pid, $pcode] = insert_coded('packages', 'FOR', ['enrollment_id' => $eid, 'hours' => $hours, 'minutes' => $minutes, 'start_date' => $startDate,
            'discount' => (float) $r['discount'], 'price' => $price, 'status' => 'Actif', 'created_at' => now_utc()]);
        [$schId, $scode] = insert_coded('schedules', 'PRO', ['package_id' => $pid, 'enrollment_id' => $eid, 'teacher_id' => $o['tid'],
            'slots' => json_encode($o['slots']), 'minutes' => $minutes]);
        $n = generate_sessions($schId);
        $rest = $amount;
        $student = row('SELECT * FROM students WHERE id = ?', [$sid]);
        if (!$student['fee_paid'] && !fee_due($student, (int) $eid)) $chargeFee = false;   // déjà inscrit à l'institut : frais déjà réglés une fois
        if (!$student['fee_paid'] && !$chargeFee) {
            // Élève déjà inscrit à l'institut avant le démarrage de l'application : pas de frais, et plus jamais demandés.
            update('students', $sid, ['fee_paid' => 1]);
            $student['fee_paid'] = 1;
            $out[] = "Frais d'inscription non demandés (élève déjà inscrit à l'institut)";
        }
        if (!$student['fee_paid'] && frais() > 0 && $rest >= frais()) {
            insert_coded('payments', 'PAY', ['student_id' => $sid, 'package_id' => null, 'paid_on' => today(), 'amount' => frais(), 'method' => $method,
                'kind' => "Frais d'inscription", 'proof_path' => $proofPath, 'proof_mime' => $proofMime, 'created_at' => now_utc()]);
            update('students', $sid, ['fee_paid' => 1]);
            $rest -= frais();
            $out[] = "Frais d'inscription " . money(frais()) . ' encaissés (une seule fois)';
        } elseif (!$student['fee_paid'] && frais() > 0) {
            $out[] = "Frais d'inscription non encaissés : montant reçu insuffisant";
        }
        if ($rest > 0) insert_coded('payments', 'PAY', ['student_id' => $sid, 'package_id' => $pid, 'paid_on' => today(), 'amount' => round($rest, 2), 'method' => $method,
            'kind' => 'Forfait', 'proof_path' => $proofPath, 'proof_mime' => $proofMime, 'created_at' => now_utc()]);
        $out[] = "Inscription $ecode avec " . $o['nom'];
        $out[] = "Forfait $pcode — " . hrs($hours) . ' — ' . money($price);
        $out[] = "Programmation $scode : " . slots_text($o['slots']);
        $out[] = "$n séances générées au planning à partir du " . fd($startDate);
        $out = array_merge($out, resolve_trial_conflicts((int) $eid, $r));
        update('requests', (int) $r['id'], ['status' => DEM_INSCRITE, 'amount' => $amount, 'method' => $method, 'start_date' => $startDate, 'student_id' => $sid,
            'enrollment_id' => $eid, 'family_id' => $fam, 'result' => json_encode($out, JSON_UNESCAPED_UNICODE), 'history' => trim(($r['history'] ?? '') . "\n" . date('d/m H:i') . ' inscrite')]);
        audit('inscription', $ecode . ' ' . $r['name']);
        return $out;
    });
}

/** Renouvellement : nouveau forfait, mêmes enseignant et créneaux, séances à la suite des dernières. */
function renew(int $eid, float $hours, float $amount, string $method, ?string $proofPath = null, ?string $proofMime = null, ?int $requestId = null): array
{
    $e = row('SELECT e.*, c.subject_id FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    if (!$sch) throw new RuntimeException('Aucune programmation pour cette inscription.');
    if ($hours <= 0) throw new RuntimeException('Nombre d\'heures invalide.');
    check_renew_hours($eid, $hours);
    if ($e['group_id'] && ($g = group_row((int) $e['group_id']))) { $sch['slots'] = $g['slots']; $sch['minutes'] = $g['minutes']; }
    return tx(function () use ($e, $sch, $hours, $amount, $method, $proofPath, $proofMime, $requestId) {
        $last = last_session_date((int) $e['id']);
        $start = add_days(max($last ?: today(), today()), 1);
        $price = round(price_for((int) $e['subject_id'], $e['type']) * $hours, 2);
        $carry = carry_leftover((int) $e['id']);
        [$pid, $pcode] = insert_coded('packages', 'FOR', ['enrollment_id' => $e['id'], 'hours' => $hours, 'minutes' => $sch['minutes'], 'start_date' => $start,
            'discount' => 0, 'price' => $price, 'status' => 'Actif', 'created_at' => now_utc(), 'carry_in_min' => $carry ?: null]);
        [$sid2] = insert_coded('schedules', 'PRO', ['package_id' => $pid, 'enrollment_id' => $e['id'], 'teacher_id' => $e['teacher_id'], 'slots' => $sch['slots'], 'minutes' => $sch['minutes']]);
        $n = generate_sessions($sid2, $start);
        $alloc = $amount > 0 ? allocate_payment((int) $e['id'], $pid, $amount, $method, 'Renouvellement', $proofPath, $proofMime) : [];
        $out = ["Forfait $pcode — " . hrs($hours) . ' — ' . money($price) . ($carry ? ' + ' . $carry . ' min reportées des séances raccourcies' : ''), "$n séances ajoutées à partir du " . fd($start), $amount > 0 ? 'Paiement de ' . money($amount) . ' enregistré' . (count($alloc) > 1 ? ' (' . implode(' + ', array_map(fn($x) => $x[1] . ' ' . money($x[2]), array_filter($alloc, fn($x) => $x[2] > 0.004))) . ')' : '') : 'Aucun paiement reçu : le forfait a un solde dû de ' . money($price)];
        if (($dueAfter = enrollment_due_total((int) $e['id'])) > 0.004) $out[] = 'Reste dû : ' . money($dueAfter);
        $out = array_merge($out, resolve_trial_conflicts((int) $e['id']));
        if ($requestId) update('requests', $requestId, ['status' => DEM_INSCRITE, 'amount' => $amount, 'method' => $method, 'result' => json_encode($out, JSON_UNESCAPED_UNICODE)]);
        audit('renouvellement', $e['code'] . ' ' . $pcode);
        return $out;
    });
}

/* ---------- renouvellement : heures libres, forfait standard, solde dû réglé en premier ---------- */
/** Créneaux et durée de la programmation d'une inscription (ceux du groupe s'il y en a un). */
function enr_rhythm(int $eid): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    if ($e && $e['group_id'] && ($g = group_row((int) $e['group_id']))) $sch = ['slots' => $g['slots'], 'minutes' => $g['minutes']];
    $min = (int) ($sch['minutes'] ?? 60) ?: 60;
    $slots = json_decode($sch['slots'] ?? '[]', true) ?: [];
    $durs = array_map(fn($sl) => slot_dur($sl, $min), $slots) ?: [$min];
    return ['slots' => $slots, 'durs' => $durs, 'week_min' => array_sum($durs)];
}
/** Forfait standard : heures de cours par semaine × « Semaines d'un forfait standard » (Paramètres → Réglages). */
function standard_hours(int $eid): float
{
    $r = enr_rhythm($eid);
    return round($r['week_min'] * max(1, (int) setting('semaines_forfait', '4')) / 60, 2);
}
/** Pas d'achat en minutes : une séance (le plus grand diviseur commun des durées si elles diffèrent). */
function hours_step_min(int $eid): int
{
    $g = 0;
    foreach (enr_rhythm($eid)['durs'] as $d) { $a = $g; $b = (int) $d; while ($b) [$a, $b] = [$b, $a % $b]; $g = $a; }
    return max(15, $g ?: 60);
}
/** Garde-fous : au moins une séance, et un nombre entier de séances. */
function check_renew_hours(int $eid, float $hours): void
{
    $step = hours_step_min($eid);
    $m = (int) round($hours * 60);
    if ($m < $step) throw new RuntimeException('Il faut acheter au moins une séance, soit ' . hrs($step / 60) . '.');
    if ($m % $step) {
        $lo = intdiv($m, $step) * $step; $hi = $lo + $step;
        throw new RuntimeException('Les séances durent ' . hrs($step / 60) . ' : choisissez ' . ($lo >= $step ? hrs($lo / 60) . ' ou ' : '') . hrs($hi / 60) . ', pour un nombre entier de séances.');
    }
}
/** Forfaits encore dus d'une inscription, du plus ancien au plus récent. */
function unpaid_packages(int $eid, ?int $exceptPid = null): array
{
    $out = [];
    foreach (rows('SELECT * FROM packages WHERE enrollment_id = ? ORDER BY id', [$eid]) as $p) {
        if ((int) $p['id'] === $exceptPid || (float) $p['price'] <= 0) continue;
        $due = round((float) $p['price'] - package_paid((int) $p['id']), 2);
        if ($due > 0.004) $out[] = ['id' => (int) $p['id'], 'code' => (string) $p['code'], 'due' => $due];
    }
    return $out;
}
function enrollment_due_total(int $eid): float { return round(array_sum(array_column(unpaid_packages($eid), 'due')), 2); }
/**
 * Répartit un encaissement : d'abord les forfaits dus (le plus ancien d'abord), puis le forfait $pid ; le surplus reste sur $pid (avance).
 * Une ligne de paiement par forfait, même justificatif, mention « réglé ensemble ».
 */
function allocate_payment(int $eid, int $pid, float $amount, string $method, string $kind, ?string $proofPath, ?string $proofMime): array
{
    $sid = (int) val('SELECT student_id FROM enrollments WHERE id = ?', [$eid]);
    $parts = []; $left = round($amount, 2);
    foreach (unpaid_packages($eid, $pid) as $u) { if ($left <= 0.004) break; $x = min($left, $u['due']); $parts[] = [$u['id'], $u['code'], $x, 'Solde forfait']; $left = round($left - $x, 2); }
    if ($left > 0.004 || !$parts) $parts[] = [$pid, (string) val('SELECT code FROM packages WHERE id = ?', [$pid]), $left, $kind];
    $together = count($parts) > 1 ? 'Réglé ensemble : ' . implode(' + ', array_map(fn($x) => $x[1] . ' ' . money($x[2]), $parts)) : null;
    foreach ($parts as [$p, , $x, $k]) if ($x > 0.004) insert_coded('payments', 'PAY', ['student_id' => $sid, 'package_id' => $p, 'paid_on' => today(), 'amount' => $x, 'method' => $method,
        'kind' => $k, 'proof_path' => $proofPath, 'proof_mime' => $proofMime, 'note' => $together, 'created_at' => now_utc()]);
    return $parts;
}
/** Rééquilibrage : l'excédent payé sur un forfait passe aux forfaits plus anciens restés dus. $apply = false : simple aperçu. */
function rebalance_payments(int $eid, bool $apply = false): array
{
    $moves = [];
    $over = [];
    foreach (rows('SELECT * FROM packages WHERE enrollment_id = ? ORDER BY id', [$eid]) as $p) {
        $x = round(package_paid((int) $p['id']) - (float) $p['price'], 2);
        if ((float) $p['price'] > 0 && $x > 0.004) $over[] = ['id' => (int) $p['id'], 'code' => (string) $p['code'], 'extra' => $x];
    }
    $dues = unpaid_packages($eid);
    foreach ($over as $o) foreach ($dues as &$d) {
        if ($o['extra'] <= 0.004 || $d['due'] <= 0.004 || $d['id'] === $o['id']) continue;
        $x = round(min($o['extra'], $d['due']), 2);
        $moves[] = ['from' => $o['id'], 'from_code' => $o['code'], 'to' => $d['id'], 'to_code' => $d['code'], 'amount' => $x];
        $o['extra'] = round($o['extra'] - $x, 2); $d['due'] = round($d['due'] - $x, 2);
    }
    unset($d);
    if ($apply && $moves) tx(function () use ($moves, $eid) {
        foreach ($moves as $m) {
            $need = $m['amount'];
            foreach (rows('SELECT * FROM payments WHERE package_id = ? AND amount > 0 ORDER BY id DESC', [$m['from']]) as $pay) {
                if ($need <= 0.004) break;
                $x = round(min($need, (float) $pay['amount']), 2);
                q('UPDATE payments SET amount = ? WHERE id = ?', [round((float) $pay['amount'] - $x, 2), $pay['id']]);
                insert_coded('payments', 'PAY', ['student_id' => $pay['student_id'], 'package_id' => $m['to'], 'paid_on' => $pay['paid_on'], 'amount' => $x, 'method' => $pay['method'],
                    'kind' => 'Solde forfait', 'proof_path' => $pay['proof_path'], 'proof_mime' => $pay['proof_mime'], 'note' => 'Réaffecté depuis ' . $m['from_code'] . ' (' . $pay['code'] . ')', 'created_at' => now_utc()]);
                $need = round($need - $x, 2);
            }
        }
        q('DELETE FROM payments WHERE amount <= 0.004 AND package_id IN (SELECT id FROM packages WHERE enrollment_id = ?)', [$eid]);
        audit('paiements_reequilibres', (string) val('SELECT code FROM enrollments WHERE id = ?', [$eid]) . ' · ' . implode(', ', array_map(fn($m) => money($m['amount']) . ' ' . $m['from_code'] . ' → ' . $m['to_code'], $moves)));
    });
    return $moves;
}

/** Nouveau professeur pour une inscription active (tout le groupe s'il y en a un) : les forfaits sont gardés, seules les séances futures changent de main. */
function change_teacher(int $eid, int $newTid, ?string $from = null): int
{
    $from = $from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : today();   // les séances prévues à partir de cette date passent à la nouvelle enseignante
    if ($from < add_days(today(), -30) || $from > add_days(today(), 90)) throw new RuntimeException('La date de changement doit être comprise entre 30 jours en arrière et 90 jours en avant.');
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    if ((int) $e['teacher_id'] === $newTid) throw new RuntimeException('C\'est déjà l\'enseignant de cette inscription.');
    $ids = $e['group_id'] ? array_map(fn($m) => (int) $m['id'], group_members((int) $e['group_id'])) : [(int) $e['id']];
    return tx(function () use ($e, $newTid, $ids, $from) {
        $old = teacher_name((int) $e['teacher_id']);
        $n = 0;
        foreach ($ids as $id) {
            update('enrollments', $id, ['teacher_id' => $newTid]);
            q('UPDATE schedules SET teacher_id = ? WHERE enrollment_id = ?', [$newTid, $id]);
            $n += q('UPDATE sessions SET teacher_id = ? WHERE enrollment_id = ? AND status = ? AND date >= ?', [$newTid, $id, ST_PREVUE, $from])->rowCount();
        }
        if ($e['group_id']) update('class_groups', (int) $e['group_id'], ['teacher_id' => $newTid]);
        audit('changement_enseignant', $e['code'] . ($e['group_id'] ? ' (groupe)' : '') . " : $old → " . teacher_name($newTid) . ' dès le ' . fd($from));
        return $n;
    });
}

/* ---------- séances d'essai ---------- */
/** Après la création ou le déplacement de séances : séances d'essai prévues de la même enseignante au même moment.
 *  Essai du même élève (même demande ou même téléphone) : annulé, puisque le cours le remplace. Essai d'un autre élève : signalé. */
function resolve_trial_conflicts(int $eid, ?array $req = null): array
{
    $e = row('SELECT e.*, f.phone FROM enrollments e JOIN students s ON s.id = e.student_id JOIN families f ON f.id = s.family_id WHERE e.id = ?', [$eid]);
    if (!$e) return [];
    $out = [];
    $trials = rows('SELECT * FROM trials WHERE teacher_id = ? AND status = ? AND date >= ?', [(int) $e['teacher_id'], ST_PREVUE, today()]);
    foreach ($trials as $t) {
        $hit = row('SELECT date, start_min FROM sessions WHERE enrollment_id = ? AND status = ? AND date = ? AND start_min < ? AND start_min + minutes > ? LIMIT 1',
            [$eid, ST_PREVUE, $t['date'], (int) $t['start_min'] + (int) $t['minutes'], (int) $t['start_min']]);
        if (!$hit) continue;
        $same = ($req && (int) $t['request_id'] === (int) $req['id']) || ($t['phone'] && $t['phone'] === $e['phone']);
        if ($same) {
            update('trials', (int) $t['id'], ['status' => ST_ANNULEE, 'marked_at' => now_utc(), 'marked_by' => 'automatique', 'notes' => trim(($t['notes'] ? $t['notes'] . "\n" : '') . 'Annulée automatiquement : le premier cours a lieu au même moment.')]);
            audit('essai_annule_auto', $t['code'] . ' remplacé par le cours ' . $e['code']);
            $out[] = "Séance d'essai " . $t['code'] . ' annulée : le cours du ' . fd($t['date']) . ' à ' . hm((int) $t['start_min']) . ' la remplace (prévenez la famille)';
        } else {
            $out[] = '⚠ Conflit : le cours du ' . fd($t['date']) . ' à ' . hm((int) $hit['start_min']) . " tombe sur la séance d'essai " . $t['code'] . ' de ' . $t['name'] . ' : déplacez l\'essai (Séances d\'essai)';
        }
    }
    return $out;
}
function trial_minutes(): int { return max(15, (int) setting('duree_essai', '30') ?: 30); }
function trials_enabled(): bool { return setting('essai_actif', '1') === '1'; }
/** Les familles peuvent-elles demander un essai elles-mêmes (case du formulaire) ? */
function trials_on_form(): bool { return trials_enabled() && setting('essai_formulaire', '1') === '1'; }
/** Prochaine date (après aujourd'hui) qui tombe le jour $j (0 = lundi). */
function next_weekday(int $j, ?string $from = null): string
{
    $d = add_days($from ?? today(), 1);
    return add_days($d, ($j - wd($d) + 7) % 7);
}
/** Ce qui occupe l'enseignante ce jour-là, sur ce créneau : séance de cours ou autre essai. Renvoie un libellé, ou null si libre. */
function teacher_busy_on(int $tid, string $date, int $start, int $min, int $exceptTrial = 0): ?string
{
    if (date_blocked($tid, 0, $date)) return 'absente ou institut fermé ce jour-là';
    foreach (rows('SELECT s.start_min, s.minutes, st.name FROM sessions s JOIN students st ON st.id = s.student_id WHERE s.teacher_id = ? AND s.date = ? AND s.status IN (?, ?, ?)', [$tid, $date, ST_PREVUE, ST_FAITE, ST_ABSENT]) as $x)
        if ($start < (int) $x['start_min'] + (int) $x['minutes'] && (int) $x['start_min'] < $start + $min) return 'cours de ' . $x['name'] . ' à ' . hm((int) $x['start_min']);
    foreach (rows('SELECT id, start_min, minutes, name FROM trials WHERE teacher_id = ? AND date = ? AND status = ? AND id <> ? AND (joint_of IS NULL OR joint_of <> ?)', [$tid, $date, ST_PREVUE, $exceptTrial, $exceptTrial ?: -1]) as $x)
        if ($start < (int) $x['start_min'] + (int) $x['minutes'] && (int) $x['start_min'] < $start + $min) return 'essai de ' . $x['name'] . ' à ' . hm((int) $x['start_min']);
    return null;
}
/** Dans les disponibilités de l'enseignante ? */
function within_dispo(int $tid, string $date, int $start, int $min): bool
{
    foreach (rows('SELECT start_min, end_min FROM availabilities WHERE teacher_id = ? AND weekday = ?', [$tid, wd($date)]) as $a)
        if ($start >= (int) $a['start_min'] && $start + $min <= (int) $a['end_min']) return true;
    return false;
}
/** Dates d'essai suggérées à partir des créneaux proposés à une demande : [tid, nom, date, début]. */
function trial_suggestions(array $r, int $max = 8): array
{
    $out = []; $seen = [];
    $min = trial_minutes();
    foreach (json_decode((string) ($r['options'] ?? ''), true) ?: [] as $o) {
        if (!empty($o['groupe'])) continue;
        foreach ($o['slots'] as $sl) {
            // la semaine prochaine, ou la suivante si l'enseignante est déjà prise ce jour-là
            $date = next_weekday((int) $sl['jour']);
            for ($w = 0; $w < 3 && teacher_busy_on((int) $o['tid'], $date, (int) $sl['debut'], $min); $w++) $date = add_days($date, 7);
            $k = $o['tid'] . '|' . $date . '|' . $sl['debut'];
            if (isset($seen[$k]) || teacher_busy_on((int) $o['tid'], $date, (int) $sl['debut'], $min)) continue;
            $seen[$k] = 1;
            $out[] = ['tid' => (int) $o['tid'], 'nom' => $o['nom'], 'date' => $date, 'debut' => (int) $sl['debut']];
            if (count($out) >= $max) break 2;
        }
    }
    usort($out, fn($a, $b) => [$a['date'], $a['debut']] <=> [$b['date'], $b['debut']]);
    return $out;
}
/** Programme (ou déplace) une séance d'essai. $d : request_id ou name/phone/course_id, teacher_id, date, start (minutes, heure d'Alger), id pour déplacer. */
function save_trial(array $d): array
{
    $tid = (int) ($d['teacher_id'] ?? 0);
    $date = (string) ($d['date'] ?? '');
    $start = $d['start'] ?? null;
    if (!$tid || !val('SELECT id FROM teachers WHERE id = ?', [$tid])) throw new RuntimeException("Choisissez l'enseignante.");
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $start === null) throw new RuntimeException("Indiquez la date et l'heure de la séance d'essai.");
    if ($date < today()) throw new RuntimeException("La date de la séance d'essai est passée.");
    $start = (int) $start;
    $min = trial_minutes();
    $id = (int) ($d['id'] ?? 0);
    // essai commun d'un binôme : on déplace toujours la séance principale, les autres suivent
    if ($id && ($jo = (int) val('SELECT joint_of FROM trials WHERE id = ?', [$id]))) {
        $id = $jo;
        $d['request_id'] = val('SELECT request_id FROM trials WHERE id = ?', [$id]) ?: null;
    }
    if ($busy = teacher_busy_on($tid, $date, $start, $min, $id)) throw new RuntimeException('L\'enseignante n\'est pas libre à ce moment-là (' . $busy . ').');
    $r = !empty($d['request_id']) ? row('SELECT * FROM requests WHERE id = ?', [(int) $d['request_id']]) : null;
    if (!empty($d['request_id']) && !$r) throw new RuntimeException('Demande introuvable.');
    $courseId = (int) ($r['course_id'] ?? $d['course_id'] ?? 0);
    if (!$courseId || !isset(courses()[$courseId])) throw new RuntimeException('Choisissez la formation.');
    $tcourses = array_map('intval', array_column(rows('SELECT course_id FROM teacher_courses WHERE teacher_id = ?', [$tid]), 'course_id'));
    $warn = [];
    if (!in_array($courseId, $tcourses, true)) $warn[] = "l'enseignante ne propose pas cette formation";
    if (!within_dispo($tid, $date, $start, $min)) $warn[] = 'en dehors de ses disponibilités';
    $alert = null;
    $phone = $r['phone'] ?? norm_tel((string) ($d['phone'] ?? ''), $alert);
    $name = $r['name'] ?? trim((string) ($d['name'] ?? ''));
    if ($name === '' || $phone === '') throw new RuntimeException("Le nom de l'élève et son numéro WhatsApp sont obligatoires.");
    $row = ['teacher_id' => $tid, 'date' => $date, 'start_min' => $start, 'minutes' => $min];
    // élèves de la même séance d'essai (binôme ou groupe), traités ensemble à la création
    $partners = array_values(array_unique(array_filter(array_map('intval', array_merge((array) ($d['partner_request_ids'] ?? []), [(int) ($d['partner_request_id'] ?? 0)])))));
    if (!$id && $partners) {
        $okIds = $r ? array_map(fn($x) => (int) $x['id'], trial_partner_candidates($r)) : [];
        foreach ($partners as $pr) if (!in_array($pr, $okIds, true)) throw new RuntimeException("Un élève choisi ne peut pas partager cet essai (autre formation, autre type de cours, ou essai déjà prévu ou fait).");
    }
    $sid0 = !empty($r['student_id']) ? (int) $r['student_id'] : (!empty($d['student_id']) ? (int) $d['student_id'] : null);
    if ($busy = person_busy_on($sid0, $phone, $name, $date, $start, $min, $id)) $warn[] = "l'élève a déjà " . $busy;
    if ($id) {
        $t = row('SELECT * FROM trials WHERE id = ?', [$id]);
        if (!$t || $t['status'] !== ST_PREVUE) throw new RuntimeException("Seule une séance d'essai prévue peut être déplacée.");
        if ($t['date'] !== $date || (int) $t['start_min'] !== $start || (int) $t['teacher_id'] !== $tid) { $row['rescheduled_at'] = now_utc(); $row['reschedule_reason'] = 'Déplacée par l\'administration'; }
        update('trials', $id, $row);
        left_behind_set('déplacé(e)', rows('SELECT * FROM trials WHERE joint_of = ? AND status <> ?', [$id, ST_PREVUE]));
        q('UPDATE trials SET teacher_id = ?, date = ?, start_min = ?, minutes = ? WHERE joint_of = ? AND status = ?', [$tid, $date, $start, $min, $id, ST_PREVUE]);
        if (!empty($row['rescheduled_at'])) q('UPDATE trials SET rescheduled_at = ?, reschedule_reason = ? WHERE joint_of = ? AND status = ?', [$row['rescheduled_at'], $row['reschedule_reason'], $id, ST_PREVUE]);
        audit('essai_deplace', $t['code'] . " $date " . hm($start));
        $code = $t['code'];
    } else {
        [$id, $code] = insert_coded('trials', 'ESS', $row + ['request_id' => $r['id'] ?? null, 'student_id' => $r['student_id'] ?? ($d['student_id'] ?? null), 'name' => $name, 'phone' => $phone,
            'offset_min' => $r ? (int) $r['offset_min'] : offset_vs_alger(tz_from_tel($phone)), 'course_id' => $courseId,
            'course_label' => $r['course_label'] ?? courses()[$courseId]['name'], 'status' => ST_PREVUE, 'created_at' => now_utc(),
            'paid' => ($why = trial_paid_reason($sid0, $phone, $name)) !== null ? 1 : 0]);
        audit('essai', "$code $name $date " . hm($start) . ($why ? ' (payant)' : ''));
        if ($why) $warn[] = "séance d'essai payante : " . $why;
        foreach ($partners as $pr) $warn = array_merge($warn, add_trial_partner($id, $pr));
    }
    if ($r) {
        update('requests', (int) $r['id'], ['trial' => 1, 'history' => trim($r['history'] . "\n" . date('d/m H:i') . " essai $code : " . fd($date) . ' ' . hm($start) . ' avec ' . teacher_name($tid))]);
        // le créneau proposé passe sur l'enseignante de l'essai si elle fait partie des propositions
        foreach (json_decode((string) $r['options'], true) ?: [] as $i => $o) if ((int) ($o['tid'] ?? 0) === $tid && empty($o['groupe'])) { if ($r['status'] === DEM_NOUVELLE) update('requests', (int) $r['id'], ['choice' => $i]); break; }
    }
    return [$id, $code, $warn];
}
/** Reporte une séance d'essai prévue (la même séance est déplacée : même code, même enseignante). Les élèves d'un essai en binôme suivent. */
function reschedule_trial(int $id, string $date, int $start, string $reason, ?int $teacherId = null): string
{
    $t = row('SELECT * FROM trials WHERE id = ?', [$id]);
    if (!$t || ($teacherId && (int) $t['teacher_id'] !== $teacherId)) throw new RuntimeException("Séance d'essai introuvable.");
    $clicked = $id;
    if ($t['joint_of']) $id = (int) $t['joint_of']; // les élèves d'un essai en binôme se déplacent ensemble, quel que soit l'état de la séance principale
    if ($t['status'] === ST_FAITE) throw new RuntimeException("Cette séance d'essai a déjà eu lieu (pointée « Faite ») : on ne la reporte pas. Pour la corriger, utilisez « Modifier ».");
    if (!in_array($t['status'], [ST_PREVUE, TR_ABSENT, ST_ANNULEE], true)) throw new RuntimeException("Cette séance d'essai est « " . $t['status'] . " » : elle ne peut pas être reportée.");
    if ($t['status'] !== ST_PREVUE && payroll_closed(substr($t['date'], 0, 7), (int) $t['teacher_id'])) throw new RuntimeException('Le mois de cette séance d\'essai est clôturé pour les salaires : rouvrez-le dans Salaires avant de la reporter.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new RuntimeException('Date invalide.');
    if ($date === $t['date'] && $start === (int) $t['start_min']) throw new RuntimeException("La date et l'heure sont déjà celles de cette séance d'essai.");
    if (has_started($date, $start)) throw new RuntimeException('Choisissez une date et une heure à venir.');
    $reason = mb_substr(trim($reason), 0, 250);
    if ($reason === '') throw new RuntimeException('Indiquez le motif du report.');
    $min = (int) $t['minutes'];
    if ($busy = teacher_busy_on((int) $t['teacher_id'], $date, $start, $min, $id)) throw new RuntimeException('Vous avez déjà ' . $busy . ' à ce moment-là.');
    $set = rows('SELECT * FROM trials WHERE (id = ? OR joint_of = ?) AND status IN (?, ?, ?)', [$id, $id, ST_PREVUE, TR_ABSENT, ST_ANNULEE]);
    left_behind_set('reporté(e)', rows('SELECT * FROM trials WHERE (id = ? OR joint_of = ?) AND status NOT IN (?, ?, ?)', [$id, $id, ST_PREVUE, TR_ABSENT, ST_ANNULEE]));
    foreach ($set as $x) if ($busy = person_busy_on($x['student_id'] ? (int) $x['student_id'] : null, (string) $x['phone'], (string) $x['name'], $date, $start, $min, $id)) throw new RuntimeException($x['name'] . ' a déjà ' . $busy . ' ce jour-là.');
    $old = fd($t['date']) . ' à ' . hm((int) $t['start_min']);
    q('UPDATE trials SET date = ?, start_min = ?, rescheduled_at = ?, reschedule_reason = ?, status = ?, marked_at = NULL, marked_by = NULL WHERE (id = ? OR joint_of = ?) AND status IN (?, ?, ?)', [$date, $start, now_utc(), $reason, ST_PREVUE, $id, $id, ST_PREVUE, TR_ABSENT, ST_ANNULEE]);
    foreach ($set as $x) {
        $r = $x['request_id'] ? row('SELECT * FROM requests WHERE id = ?', [(int) $x['request_id']]) : null;
        if ($r) update('requests', (int) $r['id'], ['history' => trim($r['history'] . "\n" . date('d/m H:i') . ' essai ' . $x['code'] . ' reporté : ' . $old . ' → ' . fd($date) . ' ' . hm($start) . ' (' . $reason . ')')]);
        $fam = $x['phone'] ? row('SELECT id FROM families WHERE phone = ? OR phone2 = ?', [$x['phone'], $x['phone']]) : null;
        if ($fam) notify('famille', (int) $fam['id'], 'Séance d\'essai reportée', 'Nouveau rendez-vous : ' . fd($date) . ' à ' . hm($start + (int) $x['offset_min']) . ' (votre heure).', 'index.php?p=famille');
    }
    audit('essai_reporte', $t['code'] . " : $old → " . fd($date) . ' ' . hm($start) . " ($reason)");
    notify_admins('Séance d\'essai reportée', $t['name'] . ' : ' . fd($date) . ' à ' . hm($start) . '. Envoyez le nouveau message à la famille.', 'index.php?p=admin/essais&id=' . $clicked);
    return "Séance d'essai de " . $t['name'] . ' reportée au ' . fd($date) . ' à ' . hm($start) . ". L'institut est prévenu et informe la famille.";
}
/* ---------- séance d'essai commune d'un binôme ---------- */
/** Demandes qui peuvent partager l'essai de cette demande : binôme ou collectif, même formation, en cours, autre élève, sans essai prévu. */
function trial_partner_candidates(array $r): array
{
    if (!is_group_type((string) $r['type'])) return [];
    $sid = !empty($r['student_id']) ? (int) $r['student_id'] : null;
    return array_values(array_filter(rows("SELECT * FROM requests WHERE kind = 'nouvelle' AND id <> ? AND course_id = ? AND type = ? AND status IN (?, ?, ?) ORDER BY received_at", [(int) $r['id'], (int) $r['course_id'], $r['type'], DEM_NOUVELLE, DEM_ATTENTE, DEM_PROPOSE]),
        fn($x) => !same_person($x, $sid, (string) $r['phone'], (string) $r['name']) && !val('SELECT 1 FROM trials WHERE request_id = ? AND status <> ? LIMIT 1', [(int) $x['id'], ST_ANNULEE])));   // déjà un essai prévu, fait ou absent : jamais proposé une seconde fois
}
/** Ajoute l'élève d'une autre demande à une séance d'essai (même enseignante, même date, même heure). Renvoie les avertissements. */
function add_trial_partner(int $trialId, int $requestId): array
{
    $t = row('SELECT * FROM trials WHERE id = ?', [$trialId]);
    $r = row('SELECT * FROM requests WHERE id = ?', [$requestId]);
    if (!$t || $t['status'] !== ST_PREVUE) throw new RuntimeException("Séance d'essai introuvable.");
    if ($t['joint_of']) $t = row('SELECT * FROM trials WHERE id = ?', [(int) $t['joint_of']]);
    if (!$r || $r['kind'] !== 'nouvelle') throw new RuntimeException('Demande du binôme introuvable.');
    $main = $t['request_id'] ? row('SELECT * FROM requests WHERE id = ?', [(int) $t['request_id']]) : null;
    if ($main && !in_array((int) $r['id'], array_map(fn($x) => (int) $x['id'], trial_partner_candidates($main)), true)) throw new RuntimeException("Cette demande ne peut pas partager l'essai (autre formation, autre type de cours, ou essai déjà prévu).");
    $sid = !empty($r['student_id']) ? (int) $r['student_id'] : null;
    // jamais deux fois le même élève dans une séance d'essai
    foreach (rows('SELECT * FROM trials WHERE (id = ? OR joint_of = ?) AND status <> ?', [(int) $t['id'], (int) $t['id'], ST_ANNULEE]) as $x)
        if ((int) $x['request_id'] === (int) $r['id'] || ($x['name'] !== '' && mb_strtolower(trim($x['name'])) === mb_strtolower(trim((string) $r['name'])) && $x['phone'] === $r['phone']) || ($sid && (int) $x['student_id'] === $sid))
            throw new RuntimeException($r['name'] . ' fait déjà partie de cette séance d\'essai (' . $x['code'] . ').');
    $warn = [];
    if ($busy = person_busy_on($sid, (string) $r['phone'], (string) $r['name'], $t['date'], (int) $t['start_min'], (int) $t['minutes'])) $warn[] = $r['name'] . ' a déjà ' . $busy;
    $why = trial_paid_reason($sid, (string) $r['phone'], (string) $r['name']);
    [, $code] = insert_coded('trials', 'ESS', ['teacher_id' => (int) $t['teacher_id'], 'date' => $t['date'], 'start_min' => (int) $t['start_min'], 'minutes' => (int) $t['minutes'],
        'request_id' => (int) $r['id'], 'student_id' => $sid, 'name' => $r['name'], 'phone' => $r['phone'], 'offset_min' => (int) $r['offset_min'], 'course_id' => (int) $r['course_id'],
        'course_label' => $r['course_label'], 'status' => ST_PREVUE, 'created_at' => now_utc(), 'paid' => $why !== null ? 1 : 0, 'joint_of' => (int) $t['id']]);
    update('requests', (int) $r['id'], ['trial' => 1, 'history' => trim($r['history'] . "\n" . date('d/m H:i') . " essai $code en binôme avec " . $t['name'] . ' : ' . fd($t['date']) . ' ' . hm((int) $t['start_min']))]);
    audit('essai_binome', $t['code'] . ' + ' . $code . ' ' . $r['name']);
    if ($why) $warn[] = 'essai de ' . $r['name'] . ' payant : ' . $why;
    return $warn;
}
/** Les autres élèves de la même séance d'essai (non annulés). */
function trial_partners(array $t): array
{
    $main = $t['joint_of'] ? (int) $t['joint_of'] : (int) $t['id'];
    return rows('SELECT * FROM trials WHERE (id = ? OR joint_of = ?) AND id <> ? AND status <> ? ORDER BY id', [$main, $main, (int) $t['id'], ST_ANNULEE]);
}
/** Une séance principale annulée ou supprimée : la suivante devient principale, les autres la suivent. */
function detach_joint_trial(array $t): void
{
    if ($t['joint_of']) { update('trials', (int) $t['id'], ['joint_of' => null]); return; }
    $rest = rows('SELECT id FROM trials WHERE joint_of = ? ORDER BY id', [(int) $t['id']]);
    if (!$rest) return;
    $new = (int) $rest[0]['id'];
    update('trials', $new, ['joint_of' => null]);
    q('UPDATE trials SET joint_of = ? WHERE joint_of = ?', [$new, (int) $t['id']]);
}

function set_trial_status(int $id, string $status, ?int $tid = null, string $notes = ''): string
{
    if (!in_array($status, [ST_PREVUE, ST_FAITE, TR_ABSENT, ST_ANNULEE], true)) throw new RuntimeException('Statut invalide.');
    $t = row('SELECT * FROM trials WHERE id = ?', [$id]);
    if (!$t || ($tid && (int) $t['teacher_id'] !== $tid)) throw new RuntimeException("Séance d'essai introuvable.");
    if (in_array($status, [ST_FAITE, TR_ABSENT], true) && !has_started($t['date'], (int) $t['start_min'])) throw new RuntimeException(not_started_msg($t['date'], (int) $t['start_min'], "La séance d'essai"));
    if ($tid && $t['status'] === ST_ANNULEE) throw new RuntimeException('Cette séance d\'essai a été annulée par l\'administration : elle ne peut plus être pointée.');
    if ($t['status'] !== $status && payroll_closed(substr($t['date'], 0, 7), (int) $t['teacher_id'])) throw new RuntimeException('Le mois de cette séance d\'essai est clôturé pour les salaires.');
    $upd = ['status' => $status, 'marked_at' => $status === ST_PREVUE ? null : now_utc(), 'marked_by' => $status === ST_PREVUE ? null : ($tid ? 'enseignante' : 'administration')];
    if (trim($notes) !== '') $upd['notes'] = trim(($t['notes'] ? $t['notes'] . "\n" : '') . trim($notes));
    update('trials', $id, $upd);
    if ($t['request_id']) q('UPDATE requests SET history = ? WHERE id = ?', [trim((string) val('SELECT history FROM requests WHERE id = ?', [$t['request_id']]) . "\n" . date('d/m H:i') . ' essai ' . $t['code'] . ' : ' . mb_strtolower($status)), $t['request_id']]);
    audit('essai_statut', $t['code'] . ' ' . $status);
    if ($status === ST_ANNULEE) {
        if (!$tid && $t['status'] !== ST_ANNULEE) notify_trial_cancelled($t);
        detach_joint_trial($t); return promote_free_trial($t);
    }
    return '';
}
/** Prévient l'enseignante qu'un essai a été annulé par l'administration (il disparaît de son planning). */
function notify_trial_cancelled(array $t): void
{
    if (empty($t['teacher_id'])) return;
    notify('enseignant', (int) $t['teacher_id'], "Séance d'essai annulée : " . $t['name'], "L'essai du " . fd($t['date']) . ' à ' . hm((int) $t['start_min']) . ' est annulé par l\'institut : il est retiré de votre planning.', url('prof'), 'essai-annule-' . $t['id']);
}
/** Corrige un essai déjà pointé (faite / élève absent). Statut : 7 jours pour l'enseignante, jamais si le mois de salaires est clôturé ; la note s'ajoute à celles déjà écrites. */
function amend_trial(int $id, string $status, string $notes, ?int $tid = null): string
{
    $t = row('SELECT * FROM trials WHERE id = ?', [$id]);
    if (!$t || ($tid && (int) $t['teacher_id'] !== $tid)) throw new RuntimeException("Séance d'essai introuvable.");
    if (!in_array($t['status'], [ST_FAITE, TR_ABSENT], true)) throw new RuntimeException("Cet essai n'est pas encore pointé.");
    if (!in_array($status, [ST_FAITE, TR_ABSENT], true)) throw new RuntimeException('Statut invalide.');
    if ($status !== $t['status'] && $tid && $t['date'] < add_days(today(), -AMEND_DAYS)) throw new RuntimeException('Cet essai date de plus de ' . AMEND_DAYS . ' jours : demandez à l\'administration de changer son statut (la note reste modifiable).');
    if ($status === $t['status'] && trim($notes) === '') return 'Aucun changement.';
    $keep = $t['marked_by'];
    $r = set_trial_status($id, $status, $tid, $notes);
    if ($status === $t['status']) q('UPDATE trials SET marked_at = ?, marked_by = ? WHERE id = ?', [$t['marked_at'], $keep, $id]);   // seule la note change : le pointage d'origine reste
    audit('essai_corrige', $t['code'] . ' : ' . $t['status'] . ' → ' . $status);
    return $r;
}
/** Annule le pointage d'un essai (administration) : il redevient « Prévu », l'enseignante le retrouve à pointer. La note est gardée. */
function unmark_trial(int $id): string
{
    $t = row('SELECT * FROM trials WHERE id = ?', [$id]);
    if (!$t) throw new RuntimeException("Séance d'essai introuvable.");
    if (!in_array($t['status'], [ST_FAITE, TR_ABSENT], true)) throw new RuntimeException("Cet essai n'est pas pointé.");
    if (payroll_closed(substr($t['date'], 0, 7), (int) $t['teacher_id'])) throw new RuntimeException('Le mois de cet essai est clôturé pour les salaires : rouvrez-le dans Salaires avant d\'annuler le pointage.');
    $line = 'Pointage « ' . $t['status'] . ' » annulé le ' . date('d/m à H:i') . " par l'administration.";
    $upd = ['status' => ST_PREVUE, 'marked_at' => null, 'marked_by' => null, 'notes' => trim(($t['notes'] ? $t['notes'] . "\n" : '') . $line)];
    // essai en binôme : il reprend la date, l'heure et l'enseignante actuelles du groupe (la séance a pu être déplacée entre-temps)
    $main = $t['joint_of'] ? row('SELECT * FROM trials WHERE id = ?', [(int) $t['joint_of']]) : null;
    if ($main && $main['status'] === ST_PREVUE && ($main['date'] !== $t['date'] || (int) $main['start_min'] !== (int) $t['start_min'] || (int) $main['teacher_id'] !== (int) $t['teacher_id']))
        $upd += ['date' => $main['date'], 'start_min' => (int) $main['start_min'], 'teacher_id' => (int) $main['teacher_id'], 'minutes' => (int) $main['minutes']];
    update('trials', $id, $upd);
    if ($t['request_id']) q('UPDATE requests SET history = ? WHERE id = ?', [trim((string) val('SELECT history FROM requests WHERE id = ?', [$t['request_id']]) . "\n" . date('d/m H:i') . ' essai ' . $t['code'] . ' : pointage annulé'), $t['request_id']]);
    audit('essai_pointage_annule', $t['code'] . ' : ' . $t['status'] . ' → ' . ST_PREVUE);
    return "Pointage annulé : l'essai de " . $t['name'] . ' du ' . fd($t['date']) . ' est de nouveau « Prévu ».';
}
function delete_trial(int $id): string
{
    $t = row('SELECT * FROM trials WHERE id = ?', [$id]);
    if (!$t) throw new RuntimeException("Séance d'essai introuvable.");
    if ($t['status'] === ST_FAITE) throw new RuntimeException("Une séance d'essai faite ne peut pas être supprimée (elle est comptée dans les heures de l'enseignante) : passez-la en « Annulée » si c'est une erreur.");
    detach_joint_trial($t);
    q('DELETE FROM trials WHERE id = ?', [$id]);
    if ($t['status'] === ST_PREVUE) notify_trial_cancelled($t);
    audit('essai_supprime', $t['code']);
    return $t['status'] !== ST_ANNULEE ? promote_free_trial($t) : '';
}
/* ---------- un même élève à travers ses demandes, essais et inscriptions ---------- */
/** Même élève : même fiche élève, ou même téléphone et même nom complet (comme find_student). */
function same_person(array $a, ?int $studentId, string $phone, string $name): bool
{
    if ($studentId && !empty($a['student_id']) && (int) $a['student_id'] === $studentId) return true;
    return $phone !== '' && (string) ($a['phone'] ?? '') === $phone && norm((string) ($a['name'] ?? '')) === norm($name);
}
function person_student_id(?int $studentId, string $phone, string $name): ?int
{
    if ($studentId) return $studentId;
    $s = $phone !== '' && trim($name) !== '' ? find_student($phone, $name) : null;
    return $s ? (int) $s['id'] : null;
}
/** Séances d'essai non annulées de cet élève (sauf $except). */
function person_trials(?int $studentId, string $phone, string $name, int $except = 0): array
{
    $sid = person_student_id($studentId, $phone, $name);
    $rs = rows('SELECT * FROM trials WHERE status <> ? AND id <> ? AND (phone = ? OR student_id = ?) ORDER BY id', [ST_ANNULEE, $except, $phone, $sid ?? -1]);
    return array_values(array_filter($rs, fn($t) => same_person($t, $sid, $phone, $name)));
}
/** Déjà élève de l'institut (au moins une inscription) ? */
function person_is_student(?int $studentId, string $phone, string $name): bool
{
    $sid = person_student_id($studentId, $phone, $name);
    return $sid !== null && (bool) val('SELECT 1 FROM enrollments WHERE student_id = ? LIMIT 1', [$sid]);
}
/** Une seule séance d'essai offerte par élève, réservée aux nouveaux élèves. Renvoie pourquoi un essai serait payant, ou null s'il peut être offert.
    $beforeRequest : pour une demande pas encore programmée, les demandes d'essai plus anciennes du même élève passent avant. */
function trial_paid_reason(?int $studentId, string $phone, string $name, int $exceptTrial = 0, int $beforeRequest = 0): ?string
{
    foreach (person_trials($studentId, $phone, $name, $exceptTrial) as $t)
        if (!(int) ($t['paid'] ?? 0)) return 'essai offert déjà ' . ($t['status'] === ST_PREVUE ? 'prévu' : 'utilisé') . ' (' . $t['code'] . ', ' . $t['course_label'] . ')';
    if (person_is_student($studentId, $phone, $name)) return "déjà élève de l'institut";
    if ($beforeRequest && $phone !== '') {
        $sid = person_student_id($studentId, $phone, $name);
        foreach (rows('SELECT * FROM requests WHERE trial = 1 AND kind = ? AND id < ? AND phone = ? AND status IN (?, ?, ?, ?, ?) ORDER BY id', ['nouvelle', $beforeRequest, $phone, DEM_NOUVELLE, DEM_ATTENTE, DEM_PROPOSE, DEM_VERIF, DEM_REFUS]) as $r)
            if (same_person($r, $sid, $phone, $name) && !val('SELECT 1 FROM trials WHERE request_id = ? LIMIT 1', [$r['id']])) return 'essai offert demandé pour ' . $r['course_label'] . ' (' . $r['code'] . ')';
    }
    return null;
}
/** Essai d'une demande : ['paid' => bool, 'why' => ?string]. Une fois programmé, c'est la séance d'essai qui fait foi. */
function request_trial_info(array $r): array
{
    $t = row('SELECT * FROM trials WHERE request_id = ? AND status <> ? ORDER BY id DESC LIMIT 1', [$r['id'], ST_ANNULEE]);
    if ($t) return ['paid' => (bool) (int) $t['paid'], 'why' => null];
    $why = trial_paid_reason(!empty($r['student_id']) ? (int) $r['student_id'] : null, (string) $r['phone'], (string) $r['name'], 0, (int) $r['id']);
    return ['paid' => $why !== null, 'why' => $why];
}
/** L'essai offert d'un élève est annulé ou supprimé : son prochain essai prévu (payant) devient offert. */
function promote_free_trial(array $t): string
{
    if ((int) ($t['paid'] ?? 0)) return '';
    $sid = !empty($t['student_id']) ? (int) $t['student_id'] : null;
    if (trial_paid_reason($sid, (string) $t['phone'], (string) $t['name'], (int) $t['id']) !== null) {
        // encore un essai offert ailleurs, ou déjà élève : rien à promouvoir
        return '';
    }
    foreach (person_trials($sid, (string) $t['phone'], (string) $t['name'], (int) $t['id']) as $x)
        if ($x['status'] === ST_PREVUE && (int) $x['paid']) {
            update('trials', (int) $x['id'], ['paid' => 0]);
            audit('essai_offert', $x['code'] . ' devient offert');
            return " L'essai " . $x['code'] . ' (' . $x['course_label'] . ') devient offert : renvoyez-lui le message.';
        }
    return '';
}
/** Rendre une séance d'essai offerte ou payante (décision de l'institut). */
function set_trial_paid(int $id, bool $paid): void
{
    $t = row('SELECT * FROM trials WHERE id = ?', [$id]);
    if (!$t) throw new RuntimeException("Séance d'essai introuvable.");
    if ((int) $t['paid'] === ($paid ? 1 : 0)) return;
    $pointed = in_array($t['status'], [ST_FAITE, TR_ABSENT], true);
    // après le pointage, le tarif change la paie de l'enseignante : jamais sur un mois clôturé
    if ($pointed && payroll_closed(substr($t['date'], 0, 7), (int) $t['teacher_id'])) throw new RuntimeException('Le mois de cet essai est clôturé pour les salaires : rouvrez-le dans Salaires avant de changer son tarif.');
    if (!$paid) foreach (person_trials(!empty($t['student_id']) ? (int) $t['student_id'] : null, (string) $t['phone'], (string) $t['name'], $id) as $x)
        if (!(int) $x['paid']) throw new RuntimeException($t['name'] . ' a déjà un essai offert (' . $x['code'] . ', ' . $x['course_label'] . ') : un seul essai offert par élève. Rendez d\'abord celui-là payant.');
    $upd = ['paid' => $paid ? 1 : 0];
    if ($pointed) $upd['notes'] = trim(($t['notes'] ? $t['notes'] . "\n" : '') . 'Tarif changé en « ' . ($paid ? 'payant' : 'offert') . ' » le ' . date('d/m à H:i') . " par l'administration, après le pointage.");
    update('trials', $id, $upd);
    audit('essai_tarif', $t['code'] . ($paid ? ' payant' : ' offert') . ($pointed ? ' (après pointage)' : ''));
}
/** Message à la famille quand le tarif d'un essai pointé change. */
function msg_trial_tarif(array $t): string
{
    $detail = (int) $t['paid'] ? 'cette séance est payante, la participation est de ' . number_format(trial_price($t), 2, ',', ' ') . ' €.' : 'cette séance vous est finalement offerte, aucune participation n\'est due.';
    return tpl('essai_tarif', ['prenom' => first_name($t), 'formation' => $t['course_label'], 'date' => fdl($t['date']), 'detail' => $detail]);
}
/** Demandes en cours du même élève vers lesquelles l'essai peut être déplacé (autre formation). */
function trial_other_requests(array $t): array
{
    $sid = !empty($t['student_id']) ? (int) $t['student_id'] : null;
    return array_values(array_filter(rows('SELECT * FROM requests WHERE kind = ? AND id <> ? AND phone = ? AND status IN (?, ?, ?, ?, ?) ORDER BY id', ['nouvelle', (int) $t['request_id'], (string) $t['phone'], DEM_NOUVELLE, DEM_ATTENTE, DEM_PROPOSE, DEM_VERIF, DEM_REFUS]),
        fn($r) => same_person($r, $sid, (string) $t['phone'], (string) $t['name'])));
}
/** Déplace une séance d'essai prévue vers une autre formation : « r:<id> » (autre demande du même élève) ou « c:<id> » (formation du catalogue). Renvoie les avertissements. */
function move_trial_course(int $id, string $target): array
{
    $t = row('SELECT * FROM trials WHERE id = ?', [$id]);
    if (!$t || $t['status'] !== ST_PREVUE) throw new RuntimeException("Seule une séance d'essai prévue peut changer de formation.");
    $old = $t['request_id'] ? row('SELECT * FROM requests WHERE id = ?', [(int) $t['request_id']]) : null;
    [$kind, $ref] = explode(':', $target . ':') + ['', ''];
    $ref = (int) $ref;
    if ($kind === 'r') {
        $r = null;
        foreach (trial_other_requests($t) as $x) if ((int) $x['id'] === $ref) $r = $x;
        if (!$r) throw new RuntimeException("Choisissez une autre demande en cours de cet élève.");
        $upd = ['request_id' => (int) $r['id'], 'course_id' => (int) $r['course_id'], 'course_label' => $r['course_label']];
        if (!$t['student_id'] && $r['student_id']) $upd['student_id'] = (int) $r['student_id'];
    } elseif ($kind === 'c' && isset(courses()[$ref])) {
        $r = null;
        $upd = ['request_id' => null, 'course_id' => $ref, 'course_label' => courses()[$ref]['name']];
    } else throw new RuntimeException('Choisissez la nouvelle formation.');
    if ((int) $upd['course_id'] === (int) $t['course_id'] && ($kind === 'c' || (int) ($upd['request_id'] ?? 0) === (int) $t['request_id'])) throw new RuntimeException("La séance d'essai est déjà sur cette formation.");
    tx(function () use ($id, $t, $upd, $old, $r) {
        update('trials', $id, $upd);
        $line = date('d/m H:i') . ' essai ' . $t['code'] . ' déplacé';
        if ($old) update('requests', (int) $old['id'], ['trial' => 0, 'history' => trim($old['history'] . "\n$line vers " . $upd['course_label'])]);
        if ($r) update('requests', (int) $r['id'], ['trial' => 1, 'history' => trim($r['history'] . "\n$line depuis " . $t['course_label'])]);
        audit('essai_formation', $t['code'] . ' : ' . $t['course_label'] . ' → ' . $upd['course_label']);
    });
    $warn = [];
    if (!val('SELECT 1 FROM teacher_courses WHERE teacher_id = ? AND course_id = ?', [(int) $t['teacher_id'], (int) $upd['course_id']])) $warn[] = teacher_name((int) $t['teacher_id']) . ' ne propose pas « ' . $upd['course_label'] . ' » : déplacez aussi l\'essai vers une autre enseignante si besoin';
    return $warn;
}

/* ---------- emploi du temps de l'élève (éviter deux cours au même moment) ---------- */
/** Créneaux hebdomadaires déjà pris par cet élève : ses inscriptions actives et ses autres demandes en cours (créneau coché). Heure d'Alger. */
function student_week_busy(?int $studentId, string $phone, string $name, int $exceptRequest = 0, int $exceptEnr = 0): array
{
    $out = [];
    $sid = person_student_id($studentId, $phone, $name);
    if ($sid) {
        $latest = [];
        foreach (rows("SELECT s.*, c.name cn FROM schedules s JOIN enrollments e ON e.id = s.enrollment_id JOIN courses c ON c.id = e.course_id WHERE e.status = 'Active' AND e.student_id = ? AND e.id <> ? ORDER BY s.id", [$sid, $exceptEnr]) as $s) $latest[$s['enrollment_id']] = $s;
        foreach ($latest as $s) foreach (json_decode($s['slots'], true) ?: [] as $sl)
            $out[] = ['jour' => (int) $sl['jour'], 'debut' => (int) $sl['debut'], 'min' => slot_dur($sl, (int) $s['minutes']), 'lbl' => 'cours de ' . $s['cn']];
    }
    if ($phone !== '' || $sid) {
        foreach (rows('SELECT * FROM requests WHERE kind = ? AND id <> ? AND (phone = ? OR student_id = ?) AND status IN (?, ?, ?, ?) AND choice IS NOT NULL', ['nouvelle', $exceptRequest, $phone, $sid ?? -1, DEM_NOUVELLE, DEM_PROPOSE, DEM_VERIF, DEM_REFUS]) as $r) {
            if (!same_person($r, $sid, $phone, $name)) continue;
            $o = (json_decode((string) $r['options'], true) ?: [])[(int) $r['choice']] ?? null;
            if (!$o) continue;
            $min = (int) (!empty($o['groupe']) ? ($o['minutes'] ?? $r['minutes']) : $r['minutes']) ?: 60;
            foreach ($o['slots'] ?? [] as $sl) $out[] = ['jour' => (int) $sl['jour'], 'debut' => (int) $sl['debut'], 'min' => slot_dur($sl, $min), 'lbl' => 'la demande ' . $r['course_label'] . ' (' . $r['code'] . ')'];
        }
    }
    return $out;
}
/** Chevauchement avec un créneau déjà pris : libellé, ou null. */
function week_clash(array $busy, int $jour, int $start, int $min): ?string
{
    foreach ($busy as $b) if ($b['jour'] === $jour && $start < $b['debut'] + $b['min'] && $b['debut'] < $start + $min) return $b['lbl'] . ' le ' . mb_strtolower(JOURS[$jour]) . ' à ' . hm($b['debut']);
    return null;
}
/** Ce jour-là, à cette heure : l'élève a-t-il déjà une séance ou un essai ? Libellé, ou null. */
function person_busy_on(?int $studentId, string $phone, string $name, string $date, int $start, int $min, int $exceptTrial = 0, array $exceptSessions = []): ?string
{
    $sid = person_student_id($studentId, $phone, $name);
    if ($sid) {
        $ex = $exceptSessions ? ' AND s.id NOT IN (' . implode(',', array_map('intval', $exceptSessions)) . ')' : '';
        foreach (rows("SELECT s.start_min, s.minutes, c.name cn FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id JOIN courses c ON c.id = e.course_id WHERE s.student_id = ? AND s.date = ? AND s.status = ?$ex", [$sid, $date, ST_PREVUE]) as $x)
            if ($start < (int) $x['start_min'] + (int) $x['minutes'] && (int) $x['start_min'] < $start + $min) return 'un cours de ' . $x['cn'] . ' à ' . hm((int) $x['start_min']);
    }
    foreach (person_trials($studentId, $phone, $name, $exceptTrial) as $x)
        if ($x['status'] === ST_PREVUE && $x['date'] === $date && $start < (int) $x['start_min'] + (int) $x['minutes'] && (int) $x['start_min'] < $start + $min) return "une séance d'essai à " . hm((int) $x['start_min']);
    return null;
}

/** Prix d'un essai payant pour la famille : tarif horaire du cours (matière et type : individuel, binôme, collectif) au prorata de la durée de l'essai. */
function trial_price(array $t): float
{
    $sid = (int) val('SELECT subject_id FROM courses WHERE id = ?', [(int) $t['course_id']]);
    $type = !empty($t['request_id']) ? (string) val('SELECT type FROM requests WHERE id = ?', [(int) $t['request_id']]) : '';
    return round(price_for($sid, $type ?: 'Individuel') * (int) $t['minutes'] / 60, 2);
}
function msg_trial(array $t): string
{
    $off = $t['phone'] ? offset_vs_alger(tz_from_tel((string) $t['phone']), $t['date']) : (int) $t['offset_min'];
    $link = teacher_room((int) $t['teacher_id']);
    $tn = teacher_name((int) $t['teacher_id']);
    $paid = !empty($t['paid']);
    $prix = $paid ? trial_price($t) : (float) setting('prix_essai', '0');
    $with = array_map(fn($x) => first_name($x), trial_partners($t));
    return tpl(!empty($t['rescheduled_at']) ? 'essai_report' : 'essai', ['prenom' => first_name($t), 'formation' => $t['course_label'] . ($with ? ' en binôme avec ' . implode(' et ', $with) : ''), 'duree' => $t['minutes'], 'date' => mb_strtolower(date_longue($t['date'])),
        'heure' => hfr((int) $t['start_min'] + $off) . ($off ? ' chez vous (' . hfr((int) $t['start_min']) . " heure d'Alger)" : ''),
        'enseignant' => $tn, 'enseignant_prenom' => explode(' ', trim($tn))[0], 'la_titre' => la_titre((int) $t['teacher_id']),
        'prix' => $prix > 0 ? '💶 Participation : ' . money($prix) . ".\n" : ($paid ? "💶 Cette séance d'essai est payante : le tarif d'un cours, au prorata de sa durée.\n" : "🎁 Cette séance est offerte.\n"), 'lien' => meeting_line($link)]);
}

/* ---------- changement d'enseignante ---------- */
/** Demande d'origine d'une inscription (null pour un élève repris de la V3). */
function origin_request(int $eid): ?array
{
    return row("SELECT * FROM requests WHERE enrollment_id = ? AND kind = 'nouvelle' ORDER BY id LIMIT 1", [$eid]) ?: null;
}
/** Parties de la formation suivies (ids des formations). */
function enrollment_topics(array $e, ?array $req = null): array
{
    if ($req && ($t = request_topics($req))) return $t;
    if (!empty($e['topics_label'])) {
        $sid = (int) (courses()[(int) $e['course_id']]['subject_id'] ?? 0);
        $ids = [];
        foreach (array_map('trim', explode(',', (string) $e['topics_label'])) as $name)
            foreach (courses() as $c) if ((int) $c['subject_id'] === $sid && $c['name'] === $name) $ids[] = (int) $c['id'];
        if ($ids) return $ids;
    }
    return [(int) $e['course_id']];
}
/** Enseignantes qui conviennent à l'inscription (tous les élèves du groupe s'il y en a un), selon la demande d'origine.
 *  Renvoie [[teacher, libres_aux_memes_creneaux (bool), raison si non libre], …], les libres d'abord. */
function teacher_change_candidates(int $eid): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    if (!$e) return [];
    $req = origin_request($eid);
    $topics = enrollment_topics($e, $req);
    $members = $e['group_id'] ? group_members((int) $e['group_id']) : [$e + ['sid' => $e['student_id']]];
    $studs = [];
    foreach ($members as $m) $studs[] = row('SELECT audience, gender FROM students WHERE id = ?', [(int) ($m['student_id'] ?? $m['sid'] ?? 0)]) ?: [];
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $slots = json_decode($sch['slots'] ?? '[]', true) ?: [];
    $min = (int) ($sch['minutes'] ?? 60);
    if ($e['group_id'] && ($g = group_row((int) $e['group_id']))) { $slots = json_decode($g['slots'], true) ?: $slots; $min = (int) $g['minutes']; }
    $occ = occupied_slots();
    $out = [];
    foreach (teachers_full(true) as $t) {
        if ($t['id'] === (int) $e['teacher_id'] || array_diff($topics, $t['course_ids'])) continue;
        if ($t['types_a'] && !in_array($e['type'], $t['types_a'], true)) continue;
        if ($t['levels_a'] && $e['level'] && !in_array($e['level'], $t['levels_a'], true)) continue;
        foreach ($studs as $st) {
            if ($t['audiences_a'] && !empty($st['audience']) && !in_array($st['audience'], $t['audiences_a'], true)) continue 2;
            if ($t['genders_a'] && !empty($st['gender']) && !in_array($st['gender'], $t['genders_a'], true)) continue 2;
        }
        $full = $t['max_students'] && $t['students'] + count($members) > (int) $t['max_students'];
        $busy = array_filter($slots, fn($sl) => slot_busy($occ, $t['id'], (int) $sl['jour'], (int) $sl['debut'], $min));
        $out_dispo = array_filter($slots, fn($sl) => !in_dispo($t, (int) $sl['jour'], (int) $sl['debut'], $min));
        $why = $busy ? 'déjà occupée sur ' . slots_text(array_values($busy)) : ($out_dispo ? 'pas disponible sur ' . slots_text(array_values($out_dispo)) : ($full ? 'nombre maximum d\'élèves atteint' : ''));
        $out[] = ['t' => $t, 'free' => $slots && $why === '', 'why' => $why ?: ($slots ? '' : 'aucun créneau actuel')];
    }
    usort($out, fn($a, $b) => [$b['free'], $a['t']['students']] <=> [$a['free'], $b['t']['students']]);
    return $out;
}
/** Autres enseignantes et créneaux selon les disponibilités de la demande d'origine ($ranges : disponibilités corrigées, heure d'Alger). */
function teacher_change_options(int $eid, ?array $ranges = null): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    $req = origin_request($eid);
    if (!$e || !$req || $e['group_id']) return [];
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $r = $req;
    $r['type'] = $e['type']; $r['level'] = $e['level'];
    $r['minutes'] = (int) ($sch['minutes'] ?? $req['minutes']);
    $r['sessions_week'] = max(1, count(json_decode($sch['slots'] ?? '[]', true) ?: []) ?: (int) $req['sessions_week']);
    if ($ranges !== null) {
        $norm = normalize_ranges($ranges, 0);
        $r['wish_ranges'] = $norm ? implode(',', array_map(fn($x) => ($x[0] === null ? '' : $x[0] . ':') . $x[1] . '-' . $x[2], $norm)) : null;
        $r['days'] = implode(',', array_values(array_unique(array_filter(array_column($norm, 0), fn($d) => $d !== null))));
        if (!$norm) $r['wish_min'] = 18 * 60;
    }
    $o = compute_options(['group_new' => 1] + $r);
    return array_values(array_filter($o['options'], fn($x) => empty($x['groupe']) && empty($x['nouveau_groupe']) && (int) $x['tid'] !== (int) $e['teacher_id']));
}
/** Change l'enseignante, et si besoin les créneaux, en notant le motif. */
function change_teacher_full(int $eid, int $tid, ?array $slots, string $reason, ?string $from = null): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    if (trim($reason) === '') throw new RuntimeException('Indiquez le motif du changement (il est noté au journal).');
    $old = teacher_name((int) $e['teacher_id']);
    $from = $from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : today();
    $n = change_teacher($eid, $tid, $from);
    $lines = ["Enseignante : $old → " . teacher_name($tid) . ' dès le ' . fd($from), "$n séance(s) transférée(s)"];
    if ($slots) {
        $sch = row('SELECT minutes FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
        $lines = array_merge($lines, change_slots($eid, $slots, (int) ($sch['minutes'] ?? 60), false, $from > today() ? $from : null));
    } else $lines = array_merge($lines, resolve_trial_conflicts($eid));
    audit('changement_enseignante_motif', $e['code'] . " : $old → " . teacher_name($tid) . ' · motif : ' . trim($reason));
    return $lines;
}
/** Message à la famille après un changement d'enseignante. */
function msg_teacher_change(int $eid): string
{
    $e = row('SELECT e.*, s.name sn, f.phone, f.parent_name, t.name tn, c.name cn FROM enrollments e JOIN students s ON s.id = e.student_id JOIN families f ON f.id = s.family_id
        JOIN teachers t ON t.id = e.teacher_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) return '';
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $slots = json_decode($sch['slots'] ?? '[]', true) ?: [];
    $off = offset_vs_alger(tz_from_tel((string) $e['phone']));
    $liste = implode("\n", array_map(fn($sl) => '- ' . JOURS[(int) $sl['jour']] . ' à ' . hfr((int) $sl['debut'] + $off) . slot_note($sl) . ($off ? ' chez vous (' . hfr((int) $sl['debut']) . " heure d'Alger)" : ''), $slots));
    $first = row('SELECT date FROM sessions WHERE enrollment_id = ? AND status = ? AND teacher_id = ? AND date >= ? ORDER BY date, start_min LIMIT 1', [$eid, ST_PREVUE, (int) $e['teacher_id'], today()]);
    $title = teacher_title((int) $e['teacher_id']);
    $link = zoom_link_for($eid);
    return tpl('changement_enseignante', ['prenom' => first_name(['parent_name' => $e['parent_name'], 'name' => $e['sn']]), 'eleve' => $e['sn'], 'formation' => enr_title($e),
        'la_titre' => (title_is_male($title) ? 'le ' : 'la ') . $title, 'enseignant_prenom' => explode(' ', trim($e['tn']))[0],
        'date' => $first ? lc_first(date_longue($first['date'])) : 'la prochaine séance', 'creneaux_liste' => $liste ?: '- à préciser', 'reste' => hrs(remaining_hours($eid)),
        'lien' => meeting_line($link)]);
}

/* ---------- salaires ---------- */
function payroll_closed(string $month, int $tid): bool
{
    return (bool) val('SELECT COUNT(*) FROM payroll_runs WHERE month = ? AND teacher_id = ? AND closed_at IS NOT NULL', [$month, $tid]);
}
/* ---------- rémunération des enseignants ---------- */
/** 'seance' : payé à l'heure de cours, quel que soit le nombre d'élèves (une séance de groupe compte une fois) ;
 *  'eleve'  : payé à l'heure et par élève (une séance de groupe compte autant de fois qu'il y a d'élèves). */
function pay_mode(): string { return setting('mode_remuneration', 'seance') === 'eleve' ? 'eleve' : 'seance'; }
function pay_currency(): string { return trim((string) setting('devise_salaires', '€')) ?: '€'; }
const PAY_KEYS = ['Individuel' => 'remu_ind', 'Binôme' => 'remu_bin', 'Collectif' => 'remu_col'];
/** Tarifs communs à toutes les enseignantes, par type de cours (null = pas défini). */
function common_rates(): array
{
    $out = [];
    foreach (PAY_KEYS as $type => $k) { $v = setting($k, ''); $out[$type] = $v === '' || $v === null ? null : (float) $v; }
    return $out;
}
function money_pay($x): string
{
    $x = (float) $x;
    return number_format($x, abs($x - round($x)) < 0.005 ? 0 : 2, ',', ' ') . ' ' . pay_currency();
}
/** Tarif d'une enseignante : son tarif propre (matière + type) s'il existe, sinon le tarif commun du type. */
function pay_rate(array $own, int $sid, string $type): ?float
{
    return $own["$sid|$type"] ?? common_rates()[$type] ?? null;
}
function payroll(string $month, int $tid): array
{
    $closed = row('SELECT * FROM payroll_runs WHERE month = ? AND teacher_id = ?', [$month, $tid]);
    $planned = (float) val('SELECT COALESCE(SUM(minutes), 0) FROM sessions WHERE teacher_id = ? AND date LIKE ? AND status = ?', [$tid, "$month-%", ST_PREVUE]) / 60;
    if ($closed && $closed['details']) {   // mois clôturé : le relevé validé ne bouge plus, même si les réglages changent
        $lines = json_decode((string) $closed['details'], true) ?: [];
        return ['lines' => $lines, 'hours' => (float) $closed['hours'], 'amount' => (float) $closed['amount'], 'planned' => $planned, 'closed' => $closed];
    }
    $statuses = [ST_FAITE, ST_ABSENT]; // absence non justifiée : payée ; absence justifiée : séance remplacée, non payée
    $in = implode(',', array_fill(0, count($statuses), '?'));
    // Le tarif d'une séance de groupe dépend du type du GROUPE (binôme, collectif), pas de l'inscription de chaque élève.
    $rs = rows("SELECT s.id sid_, s.subject_id, e.type etype, g.type gtype, e.group_id, s.enrollment_id, s.date, s.start_min, s.minutes, s.actual_min, s.status, st.name sname FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id
        LEFT JOIN class_groups g ON g.id = e.group_id JOIN students st ON st.id = s.student_id
        WHERE s.teacher_id = ? AND s.date LIKE ? AND s.status IN ($in) AND (s.date < ? OR (s.date = ? AND s.start_min <= ?)) ORDER BY s.date, s.start_min, s.id", [$tid, "$month-%", ...$statuses, today(), today(), (int) date('G') * 60 + (int) date('i')]);
    $mode = pay_mode();
    $units = [];   // une unité = une heure payée
    foreach ($rs as $r) {
        $type = ($r['group_id'] && $r['gtype']) ? $r['gtype'] : ($r['etype'] ?: 'Individuel');
        $start = (int) $r['start_min']; $end = $start + (int) $r['minutes'];
        $paidMin = $r['status'] === ST_FAITE && $r['actual_min'] !== null ? (int) $r['actual_min'] : (int) $r['minutes'];   // payée à la durée réelle
        $hit = null;
        if ($mode === 'seance') {
            // à l'heure de cours : les élèves d'un même groupe, le même jour, à des heures qui se chevauchent, forment une seule séance
            foreach ($units as $i => $u) {
                if ($r['group_id'] ? ($u['gid'] === (int) $r['group_id'] && $u['date'] === $r['date'] && $start < $u['end'] && $u['start'] < $end)
                                   : (!$u['gid'] && $u['eid'] === (int) $r['enrollment_id'] && $u['date'] === $r['date'] && $u['start'] === $start)) { $hit = $i; break; }
            }
        }
        if ($hit === null) { $units[] = ['sid' => (int) $r['subject_id'], 'type' => $type, 'min' => $paidMin, 'gid' => (int) $r['group_id'], 'eid' => (int) $r['enrollment_id'], 'date' => $r['date'], 'start' => $start, 'end' => $end, 'names' => [$r['sname']], 'ids' => [(int) $r['sid_']]]; continue; }
        $u = &$units[$hit];
        $u['min'] = max($u['min'], $paidMin); $u['start'] = min($u['start'], $start); $u['end'] = max($u['end'], $end); $u['names'][] = $r['sname']; $u['ids'][] = (int) $r['sid_'];
        unset($u);
    }
    $own = [];
    foreach (rows('SELECT subject_id, type, rate FROM teacher_rates WHERE teacher_id = ?', [$tid]) as $r) $own[(int) $r['subject_id'] . '|' . ($r['type'] ?: 'Individuel')] = (float) $r['rate'];
    $agg = []; $detail = [];
    foreach ($units as $u) {
        $k = $u['sid'] . '|' . $u['type']; $agg[$k] = ($agg[$k] ?? 0) + $u['min'];
        $rt = pay_rate($own, $u['sid'], $u['type']);
        $detail[] = ['date' => $u['date'], 'start' => $u['start'], 'type' => $u['type'], 'group' => (bool) $u['gid'], 'names' => $u['names'], 'ids' => $u['ids'], 'min' => $u['min'], 'rate' => $rt, 'amount' => round($u['min'] / 60 * (float) $rt, 2)];
    }
    $lines = [];
    foreach ($agg as $k => $m) {
        [$sid, $type] = explode('|', $k, 2);
        $rate = pay_rate($own, (int) $sid, $type);
        $h = $m / 60;
        $lines[] = ['subject' => (subjects()[(int) $sid]['name'] ?? '?') . ($type !== 'Individuel' ? ' · ' . mb_strtolower($type) : ''), 'type' => $type,
            'hours' => $h, 'rate' => (float) $rate, 'amount' => round($h * (float) $rate, 2), 'missing_rate' => $rate === null, 'own' => isset($own[$k])];
    }
    // Séances d'essai faites, ou élève absent (l'enseignante était là) : montant par essai, sinon tarif horaire individuel au prorata.
    // un essai commun (binôme) est payé une seule fois
    $seenT = []; $tr2 = [];
    foreach (rows('SELECT t.id, t.name, t.date, t.start_min, t.joint_of, t.minutes, t.paid, c.subject_id, r.type rtype FROM trials t LEFT JOIN courses c ON c.id = t.course_id LEFT JOIN requests r ON r.id = t.request_id WHERE t.teacher_id = ? AND t.date LIKE ? AND t.status IN (?, ?) ORDER BY t.id', [$tid, "$month-%", ST_FAITE, TR_ABSENT]) as $x) {
        $k = (int) ($x['joint_of'] ?: $x['id']);
        if (isset($seenT[$k]) && !(!empty($x['paid']) && pay_mode() === 'eleve')) continue;   // payé à l'heure et par élève : chaque élève d'un essai payant en binôme compte
        $seenT[$k] = 1; $tr2[] = $x;
    }
    $tr = $tr2;
    // essais offerts : rémunération fixe des Réglages (ou tarif individuel) ; essais payants : au même tarif qu'un cours, selon le type (individuel, binôme…)
    $paidTr = array_values(array_filter($tr, fn($x) => !empty($x['paid'])));
    $freeTr = array_values(array_filter($tr, fn($x) => empty($x['paid'])));
    // essai offert : l'enseignante n'est pas rémunérée (seule une séance d'essai payante l'est) ; il reste visible dans le détail, à 0.
    foreach ($freeTr as $x) $detail[] = ['date' => $x['date'], 'start' => (int) $x['start_min'], 'type' => 'Essai offert (non rémunéré)', 'group' => false, 'names' => [$x['name']], 'ids' => [], 'trial' => true, 'min' => (int) $x['minutes'], 'rate' => 0, 'amount' => 0.0];
    if ($paidTr) {
        $amt = 0; $miss = false; $m = 0;
        foreach ($paidTr as $x) {
            $m += (int) $x['minutes'];
            $rate = pay_rate($own, (int) $x['subject_id'], (string) ($x['rtype'] ?: 'Individuel'));
            if ($rate === null) $miss = true;
            $amt += (int) $x['minutes'] / 60 * (float) $rate;
            $detail[] = ['date' => $x['date'], 'start' => (int) $x['start_min'], 'type' => 'Essai payant', 'group' => false, 'names' => [$x['name']], 'ids' => [], 'trial' => true, 'min' => (int) $x['minutes'], 'rate' => $rate, 'amount' => round((int) $x['minutes'] / 60 * (float) $rate, 2)];
        }
        $lines[] = ['subject' => "Séances d'essai payantes (" . count($paidTr) . ')', 'type' => 'Essai', 'hours' => $m / 60, 'rate' => $m ? round($amt / ($m / 60), 2) : 0,
            'amount' => round($amt, 2), 'missing_rate' => $miss, 'own' => false];
    }
    usort($detail, fn($a, $b) => [$a['date'], $a['start']] <=> [$b['date'], $b['start']]);
    return ['lines' => $lines, 'hours' => array_sum(array_column($lines, 'hours')), 'amount' => round(array_sum(array_column($lines, 'amount')), 2), 'planned' => $planned, 'closed' => $closed, 'sessions' => $detail];
}

/* ---------- messages ---------- */
function tpl(string $k, array $vars): string
{
    $body = (string) val('SELECT body FROM templates WHERE k = ?', [$k]);
    $vars += ['institut' => institut()];
    $txt = trim(preg_replace('/\{(\w+)\}/u', '', strtr($body, array_combine(array_map(fn($x) => '{' . $x . '}', array_keys($vars)), array_map('strval', array_values($vars))))));
    // « de Anglais » → « d'Anglais », « de Ilyes » → « d'Ilyes » (élision devant une voyelle)
    return preg_replace("/\\b([Dd])e (?=[AEIOUYÉÈÊÂÎÔaeiouyéèêâîô])/u", "$1'", $txt);
}
function first_name(array $r): string
{
    $who = trim((string) ($r['parent_name'] ?? '')) ?: trim((string) ($r['name'] ?? ''));
    return explode(' ', $who)[0] ?: $who;
}
/** « 18h00 » */
function hfr(int $m): string { $m = (($m % 1440) + 1440) % 1440; return sprintf('%dh%02d', intdiv($m, 60), $m % 60); }
/** « 1 heure », « 30 minutes », « 1 heure 30 » */
function duree_fr(int $min): string
{
    $h = intdiv($min, 60); $m = $min % 60;
    if (!$h) return "$m minutes";
    return $h . ' heure' . ($h > 1 ? 's' : '') . ($m ? ' ' . $m : '');
}
function lc_first(string $s): string { return mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1); }
/** « Dimanche 1er novembre 2026 » */
function date_longue(string $d): string
{
    $t = strtotime($d); $j = (int) date('j', $t);
    return JOURS[wd($d)] . ' ' . ($j === 1 ? '1er' : $j) . ' ' . MOIS[(int) date('n', $t) - 1] . ' ' . date('Y', $t);
}
/** Disponibilités de l'élève en clair, à son heure (« lun., mar. 08:00–14:00 »), ou '' si non renseignées. */
function wish_text(array $r): string
{
    $off = (int) $r['offset_min'];
    $days = $r['days'] !== null && $r['days'] !== '' ? implode(', ', array_map(fn($j) => mb_strtolower(JOURS[(int) $j]), explode(',', $r['days']))) : '';
    if (!empty($r['wish_ranges'])) {
        $rl = ranges_label($r['wish_ranges'], $off);
        // plages sans jour : on rappelle les jours souhaités devant
        $generic = !array_filter(parse_ranges($r['wish_ranges']), fn($x) => $x[0] !== null);
        return $generic && $days ? "$days, $rl" : $rl;
    }
    $h = $r['wish_min'] !== null && $r['wish_min'] !== '' ? 'vers ' . hfr((int) $r['wish_min'] + $off) : '';
    return trim($days . ($days && $h ? ' ' : '') . $h);
}
/** Séances d'une proposition qui sortent des disponibilités de l'élève : [« mardi à 15h00 (hors jours) »…]. */
function option_mismatch(array $r, array $o): array
{
    $ranges = parse_ranges($r['wish_ranges'] ?? null);
    $days = $r['days'] !== null && $r['days'] !== '' ? array_map('intval', explode(',', $r['days'])) : [];
    $wish = $r['wish_min'] !== null && $r['wish_min'] !== '' ? (int) $r['wish_min'] : null;
    $min = max(15, (int) ($o['minutes'] ?? $r['minutes'] ?: 60));
    $off = (int) $r['offset_min'];
    $out = [];
    foreach ($o['slots'] as $sl) {
        $j = (int) $sl['jour']; $d = (int) $sl['debut'];
        $why = [];
        if ($days && !in_array($j, $days, true)) $why[] = 'jour non souhaité';
        if ($ranges ? day_penalty($j, $d, slot_dur($sl, $min), $ranges) > 0 : ($wish !== null && abs($d - $wish) > 60)) $why[] = 'heure non souhaitée';
        if ($why) $out[] = JOURS[$j] . ' à ' . hfr($d + $off) . ' (' . implode(', ', $why) . ')';
    }
    return $out;
}
/** Options présentées à la famille quand le créneau choisi sort de ses disponibilités : le choix d'abord, puis 2 autres (autres enseignantes si possible). [index => option] */
function alt_options(array $r): array
{
    $opts = json_decode((string) $r['options'], true) ?: [];
    $c = (int) $r['choice'];
    if (!isset($opts[$c])) return [];
    $out = [$c => $opts[$c]]; $seen = [(int) $opts[$c]['tid'] => 1];
    foreach ([true, false] as $otherTeacher) foreach ($opts as $i => $o) {
        if (count($out) >= 3) break 2;
        if (isset($out[$i]) || ($otherTeacher && isset($seen[(int) $o['tid']]))) continue;
        $out[$i] = $o; $seen[(int) $o['tid']] = 1;
    }
    return $out;
}
/** Message « pas de place sur vos disponibilités » : options numérotées, sans forfait ni paiement. */
function msg_proposal_alt(array $r): string
{
    $off = (int) $r['offset_min'];
    $lines = []; $n = 0;
    foreach (alt_options($r) as $o) {
        $n++;
        $lines[] = "Option $n : " . implode(' et ', array_map(fn($s) => JOURS[$s['jour']] . ' à ' . hfr((int) $s['debut'] + $off) . slot_note($s), $o['slots'])) . ($off ? ' (votre heure)' : '') . ' avec ' . ((title_is_male(teacher_title((int) $o['tid'])) ? 'le ' : 'la ') . teacher_title((int) $o['tid'])) . ' ' . explode(' ', trim($o['nom']))[0];
    }
    return tpl('proposition_hors_dispo', ['prenom' => first_name($r), 'formation' => $r['course_label'], 'type' => mb_strtolower($r['type']), 'dispos' => wish_text($r) ?: 'non précisées',
        'options' => implode("\n", $lines), 'duree_texte' => duree_fr((int) $r['minutes'])]);
}
/** Le créneau choisi sort des disponibilités et la famille ne l'a pas encore accepté. */
function proposal_needs_ok(array $r): bool
{
    if ($r['kind'] === 'renouvellement') return false;
    $o = (json_decode((string) $r['options'], true) ?: [])[(int) $r['choice']] ?? null;
    if (!$o || !option_mismatch($r, $o)) return false;
    return !isset($r['choice_ok']) || $r['choice_ok'] === null || (int) $r['choice_ok'] !== (int) $r['choice'];
}
/** Liste d'attente : demande d'autres disponibilités, avec les moments où il reste de la place (recherche sans les souhaits de l'élève). */
function msg_waitlist(array $r): string
{
    $off = (int) $r['offset_min'];
    $free = compute_options(['wish_ranges' => '', 'days' => '', 'wish_min' => null, 'group_new' => 1] + $r);
    $seen = [];
    foreach ($free['options'] as $o) foreach ($o['slots'] as $sl) { $k = mb_strtolower(JOURS[$sl['jour']]) . ' à ' . hfr((int) $sl['debut'] + $off); $seen[$k] = 1; if (count($seen) >= 4) break 2; }
    $places = $seen ? "\n\n📅 Nos enseignantes ont encore de la place par exemple le " . implode(', le ', array_keys($seen)) . ($off ? ' (votre heure)' : '') . '.' : '';
    return tpl('attente_dispos', ['prenom' => first_name($r), 'formation' => $r['course_label'], 'dispos' => wish_text($r) ?: 'non précisées', 'places' => $places]);
}
function msg_proposal(array $r): string
{
    if ($r['kind'] === 'renouvellement') return '';
    if (proposal_needs_ok($r)) return msg_proposal_alt($r);   // hors disponibilités : la famille choisit d'abord une option
    $o = (json_decode((string) $r['options'], true) ?: [])[(int) $r['choice']] ?? null;
    if (!$o) return '';
    $off = (int) $r['offset_min'];
    $liste = implode("\n", array_map(fn($s) => '- ' . JOURS[$s['jour']] . ' à ' . hfr((int) $s['debut'] + $off) . slot_note($s) . ($off ? ' chez vous (' . hfr((int) $s['debut']) . " heure d'Alger)" : ' (votre heure)'), $o['slots']));
    $cr = implode(' et ', array_map(fn($s) => JOURS[$s['jour']] . ' à ' . hm((int) $s['debut']) . slot_note($s) . " (heure d'Alger" . ($off ? ', soit ' . hm((int) $s['debut'] + $off) . ' chez vous' : '') . ')', $o['slots']));
    $newStudent = fee_due(request_student($r));
    return tpl('proposition', ['prenom' => first_name($r), 'formation' => $r['course_label'], 'type' => mb_strtolower($r['type']), 'enseignant' => $o['nom'], 'creneaux' => $cr,
        'enseignant_prenom' => explode(' ', trim($o['nom']))[0], 'la_titre' => (title_is_male(teacher_title((int) $o['tid'])) ? 'le ' : 'la ') . teacher_title((int) $o['tid']), 'creneaux_liste' => $liste, 'duree_texte' => duree_fr((int) $r['minutes']),
        'paiement' => trim((string) setting('coordonnees_paiement', '')) ?: (string) setting('modalites_paiement', ''),
        'duree' => $r['minutes'], 'heures' => str_replace('.', ',', (string) round(request_hours($r), 2)), 'montant' => money(request_amount($r)),
        'frais' => $newStudent && frais() > 0 ? ' + ' . money(frais()) . " de frais d'inscription (une seule fois)" : '', 'modalites' => setting('modalites_paiement', ''),
        'lien_paiement' => pay_link($r)]);
}
/** Jeton personnel du lien de paiement d'une demande (créé à la première utilisation). */
function pay_token(array $r): string
{
    $t = (string) ($r['pay_token'] ?? '');
    if ($t === '' && !empty($r['id'])) {
        $t = (string) val('SELECT pay_token FROM requests WHERE id = ?', [$r['id']]);
        if ($t === '') { $t = bin2hex(random_bytes(16)); q('UPDATE requests SET pay_token = ? WHERE id = ?', [$t, $r['id']]); }
    }
    return $t;
}
function pay_link(array $r): string { return $r['kind'] === 'nouvelle' && !empty($r['id']) ? base_url() . '/index.php?p=paiement&t=' . pay_token($r) : ''; }
/** Demande retrouvée par son lien de paiement, si elle peut encore recevoir un justificatif. */
function pay_request(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return null;
    $r = row("SELECT * FROM requests WHERE pay_token = ? AND kind = 'nouvelle'", [$token]);
    return $r && in_array($r['status'], [DEM_PROPOSE, DEM_VERIF, DEM_REFUS], true) ? $r : null;
}
const PAY_MAX_PER_DAY = 5;
/** Envoi du justificatif par la famille depuis son lien : la demande passe « Paiement à vérifier » et l'administration est prévenue. */
function pay_submit(array $r, string $method): void
{
    if ($r['status'] === DEM_VERIF) throw new RuntimeException('Votre justificatif est déjà arrivé : nous le vérifions.');
    $hs = request_hold_state($r);
    if (hold_days() > 0 && !$hs['active']) throw new RuntimeException('Cette proposition a expiré. Écrivez-nous sur WhatsApp pour la renouveler.');
    $key = 'pay:' . (int) $r['id'];
    if ((int) val("SELECT COUNT(*) FROM login_attempts WHERE kind = 'pay' AND account = ? AND at > ?", [$key, gmdate('Y-m-d H:i:s', time() - 86400)]) >= PAY_MAX_PER_DAY)
        throw new RuntimeException('Trop d\'envois aujourd\'hui. Écrivez-nous sur WhatsApp.');
    $proof = save_upload('proof');
    if (!$proof) throw new RuntimeException('Joignez le justificatif de paiement (photo ou PDF).');
    insert('login_attempts', ['ip' => client_ip(), 'account' => $key, 'kind' => 'pay', 'at' => now_utc()]);
    update('requests', (int) $r['id'], ['status' => DEM_VERIF, 'proof_path' => $proof[0], 'proof_mime' => $proof[1], 'method' => in_array($method, modes_paiement(), true) ? $method : 'Autre',
        'history' => trim($r['history'] . "\n" . date('d/m H:i') . ' justificatif envoyé par la famille (lien de paiement)')]);
    audit('justificatif_lien', $r['code']);
    notify_admins('Justificatif de paiement', $r['name'] . ' (' . $r['code'] . ') a envoyé son justificatif.', url('admin/demandes', ['id' => $r['id']]), 'pay' . $r['id']);
}
/** Pas de groupe pour une demande en binôme ou collectif : la famille choisit entre l'individuel et la liste d'attente. */
function msg_no_group(array $r): string
{
    return tpl('pas_groupe', ['prenom' => first_name($r), 'formation' => $r['course_label'], 'type' => mb_strtolower($r['type']), 'duree_texte' => duree_fr((int) $r['minutes']),
        'heures' => str_replace('.', ',', (string) round(request_hours($r), 2)), 'montant_indiv' => money(request_amount(['type' => 'Individuel'] + $r))]);
}
function msg_confirmation(array $r): string
{
    if (!$r['enrollment_id']) return '';
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$r['enrollment_id']]);
    if ($r['kind'] === 'renouvellement') {
        $p = row('SELECT * FROM packages WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$e['id']]);
        return tpl('renouvellement', ['eleve' => val('SELECT name FROM students WHERE id = ?', [$e['student_id']]), 'heures' => hrs($p['hours'] ?? 0), 'enseignant' => teacher_name((int) $e['teacher_id'])]);
    }
    $first = row('SELECT * FROM sessions WHERE enrollment_id = ? AND status = ? ORDER BY date, start_min LIMIT 1', [$e['id'], ST_PREVUE]);
    $lien = zoom_link_for((int) $e['id']);
    $off = offset_vs_alger(tz_from_tel((string) $r['phone']), $first['date'] ?? null);
    $tn = teacher_name((int) $e['teacher_id']);
    return tpl('confirmation', ['eleve' => $r['name'], 'enseignant' => $tn, 'enseignant_prenom' => explode(' ', trim($tn))[0], 'la_titre' => la_titre((int) $e['teacher_id']),
        'premiere' => $first ? date_longue($first['date']) . ' à ' . hfr((int) $first['start_min'] + $off) . ($off ? ' chez vous (' . hfr((int) $first['start_min']) . " heure d'Alger)" : '') : 'à venir',
        'lien' => meeting_line($lien), 'acces' => confirmation_access($r)]);
}
/**
 * Bloc « espace famille » du message de confirmation. Famille sans code : le code est créé et gardé chiffré sur la demande
 * (effacé à la première connexion ou après 30 jours). Famille avec un code : on ne le change pas.
 */
function confirmation_access(array $r, bool $forceNew = false): string
{
    if (empty($r['enrollment_id'])) return '';
    $fid = (int) val('SELECT s.family_id FROM enrollments e JOIN students s ON s.id = e.student_id WHERE e.id = ?', [$r['enrollment_id']]);
    $f = $fid ? row('SELECT id, access_hash FROM families WHERE id = ?', [$fid]) : null;
    if (!$f) return '';
    if (PHP_SAPI !== 'cli' && !can_act('req_newcode')) return "🔗 Votre espace famille : " . base_url() . "\n🔑 Votre code personnel : (réservé aux postes qui gèrent les demandes)\n";   // un poste en lecture seule ne crée ni n'affiche aucun code
    $code = !$forceNew && !empty($r['access_enc']) ? secret_decrypt((string) $r['access_enc']) : '';
    if ($code === '' && ($forceNew || !$f['access_hash'])) {
        $code = new_access_code('famille', $fid);
        q('UPDATE requests SET access_enc = ?, access_at = ? WHERE id = ?', [secret_encrypt($code), now_utc(), $r['id']]);
        audit('code_famille_confirmation', 'famille #' . $fid . ' · ' . ($r['code'] ?? ''));
    }
    $install = "📲 À la première connexion, installez l'application et activez les notifications pour recevoir le rappel avant chaque cours.";
    if ($code !== '') return "🔗 Votre espace famille : " . base_url() . "\n🔑 Votre code personnel : " . format_code(normalize_code($code)) . "\n" . $install . "\n";
    return "🔗 Votre espace famille : " . base_url() . " (avec votre code personnel habituel)\n" . $install . "\n";
}

/** Message à l'enseignante quand un élève lui est confié : fiche de l'élève, planning, forfait, première séance. */
function la_titre(int $tid): string { $t = teacher_title($tid); return (title_is_male($t) ? 'le ' : 'la ') . $t; }
function teacher_title(int $tid): string { return (string) (val('SELECT title FROM teachers WHERE id = ?', [$tid]) ?: teacher_titles()[0]); }
function msg_affectation(int $eid): string
{
    $e = row('SELECT e.*, s.name sn, s.code scode, s.age, s.audience, f.phone, f.parent_name, t.name tn, t.phone tphone, c.name cn FROM enrollments e JOIN students s ON s.id = e.student_id
        JOIN families f ON f.id = s.family_id JOIN teachers t ON t.id = e.teacher_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) return '';
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $slots = json_decode($sch['slots'] ?? '[]', true) ?: [];
    if ($e['group_id'] && ($g = group_row((int) $e['group_id']))) { $slots = json_decode($g['slots'], true) ?: $slots; $sch['minutes'] = $g['minutes']; }
    usort($slots, fn($a, $b) => [$a['jour'], $a['debut']] <=> [$b['jour'], $b['debut']]);
    $min = (int) ($sch['minutes'] ?? 60);
    $hours = array_unique(array_map(fn($s) => (int) $s['debut'], $slots));
    $jours = array_map(fn($s) => JOURS[(int) $s['jour']], $slots);
    $joinFr = fn(array $a) => count($a) > 1 ? implode(', ', array_slice($a, 0, -1)) . ' et ' . end($a) : (string) ($a[0] ?? '—');
    $custom = (bool) array_filter($slots, fn($sl) => !empty($sl['duree']));
    $planning = !$slots ? '- Créneaux à définir'
        : ($custom ? '- Jours et heures : ' . $joinFr(array_map(fn($sl) => JOURS[(int) $sl['jour']] . ' à ' . hfr((int) $sl['debut']) . ' (' . duree_fr(slot_dur($sl, $min)) . ')', $slots)) . "\n- Fréquence : " . count($slots) . ' séance' . (count($slots) > 1 ? 's' : '') . ' par semaine'
        : (count($hours) === 1 ? '- Jour' . (count($slots) > 1 ? 's' : '') . ' : ' . $joinFr($jours) . "\n- Heure : " . hfr($slots[0]['debut'])
            : '- Jours et heures : ' . $joinFr(array_map(fn($s) => JOURS[(int) $s['jour']] . ' à ' . hfr((int) $s['debut']), $slots)))
          . "\n- Durée : " . duree_fr($min) . "\n- Fréquence : " . count($slots) . ' séance' . (count($slots) > 1 ? 's' : '') . ' par semaine');
    $pkg = row('SELECT code FROM packages WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $pkgId = (int) val('SELECT id FROM packages WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $first = row('SELECT date, start_min FROM sessions WHERE package_id = ? AND status = ? ORDER BY date, start_min LIMIT 1', [$pkgId, ST_PREVUE]);
    $groupe = '';
    if ($e['group_id'] && ($g = group_row((int) $e['group_id']))) {
        $others = array_filter(group_members((int) $e['group_id']), fn($m) => (int) $m['id'] !== $eid);
        $groupe = "\n👥 " . ($e['type'] === 'Binôme' ? 'Binôme' : 'Groupe') . ' : ' . $g['code'] . ($others ? ', avec ' . implode(', ', array_column($others, 'sn')) : ' (premier élève du groupe)');
    }
    $cat = ['Enfants' => 'Enfant', 'Adolescents' => 'Adolescent(e)', 'Adultes' => 'Adulte'][$e['audience'] ?? ''] ?? ($e['audience'] ?: '—');
    $parent = trim((string) $e['parent_name']) !== '';
    return tpl('affectation', ['titre' => teacher_title((int) $e['teacher_id']), 'enseignant_prenom' => explode(' ', trim($e['tn']))[0], 'enseignant' => $e['tn'], 'eleve' => $e['sn'], 'code_eleve' => $e['scode'],
        'age' => $e['age'] ? (int) $e['age'] . ' ans' : 'non précisé', 'formation' => enr_title($e) . ($e['type'] !== 'Individuel' ? ' (' . mb_strtolower($e['type']) . ')' : ''), 'categorie' => $cat, 'groupe' => $groupe,
        'planning' => $planning, 'forfait' => $pkg['code'] ?? '—', 'premiere' => $first ? date_longue($first['date']) . ' à ' . hfr((int) $first['start_min']) : 'à programmer',
        'telephone_de' => $parent ? 'du parent' : "de l'élève", 'telephone' => $e['phone'] . ($parent ? ' (' . $e['parent_name'] . ')' : '')]);
}

/* ---------- fichiers ---------- */
/** Enregistre un justificatif hors du dossier public. Renvoie [chemin relatif, type] ou null si aucun fichier. */
function save_upload(string $field): ?array
{
    $f = $_FILES[$field] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Le fichier n\'a pas pu être envoyé (erreur ' . $f['error'] . ').');
    if ($f['size'] > 8 * 1024 * 1024) throw new RuntimeException('Fichier trop lourd (8 Mo maximum).');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$mime] ?? null;
    if (!$ext) throw new RuntimeException('Format accepté : photo (JPG, PNG, WEBP) ou PDF.');
    $dir = STORAGE . '/justificatifs/' . date('Y-m');
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new RuntimeException('Impossible d\'enregistrer le fichier.');
    return [date('Y-m') . '/' . $name, $mime];
}

function add_dispo(int $tid, int $wd, string $from, string $to): void
{
    $a = to_min($from); $b = to_min($to);
    if ($a === null || $b === null || $b <= $a) throw new RuntimeException("L'heure de fin doit suivre l'heure de début.");
    if ($wd < 0 || $wd > 6) throw new RuntimeException('Jour invalide.');
    insert('availabilities', ['teacher_id' => $tid, 'weekday' => $wd, 'start_min' => $a, 'end_min' => $b]);
}
/** Modifie une plage de disponibilité (jour, début, fin). Les cours déjà programmés ne bougent pas. */
function update_dispo(int $tid, int $id, int $wd, string $from, string $to): void
{
    if (!val('SELECT id FROM availabilities WHERE id = ? AND teacher_id = ?', [$id, $tid])) throw new RuntimeException('Plage introuvable.');
    $a = to_min($from); $b = to_min($to);
    if ($a === null || $b === null || $b <= $a) throw new RuntimeException("L'heure de fin doit suivre l'heure de début.");
    if ($wd < 0 || $wd > 6) throw new RuntimeException('Jour invalide.');
    q('UPDATE availabilities SET weekday = ?, start_min = ?, end_min = ? WHERE id = ?', [$wd, $a, $b, $id]);
    audit('dispo_modifiee', "ENS #$tid : " . JOURS[$wd] . ' ' . hm($a) . '–' . hm($b));
}

/* ---------- forfait et créneaux pour une inscription existante (reprise V3, réinscription) ---------- */
const MAX_SLOTS = 14;
const SLOT_DURATIONS = [30, 45, 60, 75, 90, 105, 120];
/** Durée d'un créneau : la sienne s'il en a une (« duree »), sinon la durée du forfait ou du groupe. */
function slot_dur(array $sl, int $default): int { $d = (int) ($sl['duree'] ?? 0); return in_array($d, SLOT_DURATIONS, true) ? $d : $default; }
/** Mention « (45 min) » pour un créneau qui a sa propre durée, sinon rien. */
function slot_note(array $sl): string { return !empty($sl['duree']) ? ' (' . (int) $sl['duree'] . ' min)' : ''; }
/** Durée de la plus courte séance d'une programmation. */
function schedule_min_duration(array $sch): int
{
    $m = (int) $sch['minutes'];
    foreach (json_decode((string) ($sch['slots'] ?? '[]'), true) ?: [] as $sl) $m = min($m, slot_dur($sl, (int) $sch['minutes']));
    return max(1, $m);
}
function slots_from_post(): array
{
    $slots = [];
    foreach ((array) ($_POST['slot_day'] ?? []) as $i => $d) {
        $t = to_min((string) ($_POST['slot_time'][$i] ?? ''));
        if ($d === '' || $t === null) continue;
        $sl = ['jour' => (int) $d, 'debut' => $t];
        $dur = (int) ($_POST['slot_dur'][$i] ?? 0);
        if (in_array($dur, SLOT_DURATIONS, true)) $sl['duree'] = $dur;   // vide = même durée que le forfait
        $slots[(int) $d * 10000 + $t] = $sl;   // même jour et même heure en double : gardé une fois
    }
    ksort($slots);
    if (count($slots) > MAX_SLOTS) throw new RuntimeException(MAX_SLOTS . ' créneaux par semaine au maximum.');
    return array_values($slots);
}
/** Deux créneaux du même jour qui se chevauchent (plusieurs séances le même jour sont possibles si elles ne se chevauchent pas) : message, ou null. Chaque créneau peut avoir sa durée. */
function slots_overlap(array $slots, int $minutes): ?string
{
    $by = [];
    foreach ($slots as $sl) $by[(int) $sl['jour']][] = [(int) $sl['debut'], slot_dur($sl, $minutes)];
    foreach ($by as $j => $hs) {
        usort($hs, fn($x, $y) => $x[0] <=> $y[0]);
        for ($i = 1; $i < count($hs); $i++) if ($hs[$i][0] < $hs[$i - 1][0] + $hs[$i - 1][1])
            return JOURS[$j] . ' : les séances de ' . hm($hs[$i - 1][0]) . ' et ' . hm($hs[$i][0]) . " se chevauchent (séance de {$hs[$i - 1][1]} min). Décalez la seconde, ou faites une seule séance plus longue.";
    }
    return null;
}
/** Saisie des créneaux de la semaine : 14 au maximum (plusieurs le même jour s'ils ne se chevauchent pas) ; les lignes remplies + une vide, les autres s'ajoutent avec « + Ajouter un créneau ». */
function slot_rows_html(array $cur, string $note = "Heure d'Alger. Un créneau = une séance par semaine. Deux séances le même jour sont possibles si elles ne se chevauchent pas. « Durée du forfait » = la durée choisie pour la formation ; choisissez une durée pour qu'un créneau soit plus court ou plus long que les autres."): string
{
    $cur = array_values($cur);
    $shown = min(MAX_SLOTS, max(1, count($cur) + 1));
    $h = '<div class="wide slot-list" data-slot-list>';
    for ($i = 0; $i < MAX_SLOTS; $i++) {
        $sl = $cur[$i] ?? null;
        $h .= '<div class="slot-row"' . ($i >= $shown ? ' hidden' : '') . '><span class="slot-n">Créneau ' . ($i + 1) . '</span><select name="slot_day[]" aria-label="Jour du créneau ' . ($i + 1) . '"><option value="">— jour —</option>' . jours_options($sl ? (int) ($sl['jour'] ?? $sl[0]) : null) . '</select>'
            . '<input type="time" name="slot_time[]" step="900" aria-label="Heure du créneau ' . ($i + 1) . ' (Alger)" value="' . ($sl ? hm((int) ($sl['debut'] ?? $sl[1])) : '') . '">'
            . '<select name="slot_dur[]" aria-label="Durée du créneau ' . ($i + 1) . '" title="Durée de cette séance"><option value="">Durée du forfait</option>' . options_html(array_combine(SLOT_DURATIONS, array_map(fn($m) => duree_fr($m), SLOT_DURATIONS)), $sl && !empty($sl['duree']) ? (int) $sl['duree'] : null) . '</select></div>';
    }
    return $h . '<div><button type="button" class="btn small ghost" data-add-slot' . ($shown >= MAX_SLOTS ? ' hidden' : '') . '>+ Ajouter un créneau</button></div><p class="muted small" style="margin:2px 0 0">' . e($note) . '</p></div>';
}
function slot_warnings(int $tid, array $slots, int $minutes, int $exceptEnr, ?int $exceptGrp = null): array
{
    $t = teachers_full()[$tid] ?? null;
    $occ = occupied_slots();
    if ($ov = slots_overlap($slots, $minutes)) throw new RuntimeException($ov);
    $w = [];
    foreach ($slots as $s) {
        $dm = slot_dur($s, $minutes);
        if ($t && !in_dispo($t, $s['jour'], $s['debut'], $dm)) $w[] = JOURS[$s['jour']] . ' ' . hm($s['debut']) . " est hors des disponibilités de l'enseignant";
        if (slot_busy($occ, $tid, $s['jour'], $s['debut'], $dm, $exceptEnr, $exceptGrp)) throw new RuntimeException(JOURS[$s['jour']] . ' ' . hm($s['debut']) . " : l'enseignant a déjà un élève sur ce créneau.");
    }
    return $w;
}
function create_package(int $eid, float $hours, int $minutes, string $start, array $slots, float $amount, string $method, ?float $price = null, string $note = ''): array
{
    $e = row('SELECT e.*, c.subject_id FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    if ($e['group_id'] && ($g = group_row((int) $e['group_id']))) { $slots = json_decode($g['slots'], true) ?: []; $minutes = (int) $g['minutes']; }
    if (!$slots) throw new RuntimeException('Indiquez au moins un jour et une heure de cours.');
    if ($hours <= 0 || $minutes < 15) throw new RuntimeException("Nombre d'heures ou durée invalide.");
    $warn = slot_warnings((int) $e['teacher_id'], $slots, $minutes, $eid, $e['group_id'] ? (int) $e['group_id'] : null);
    if ($e['group_id']) $warn = []; // créneaux d'un groupe existant : déjà validés à sa création
    return tx(function () use ($e, $hours, $minutes, $start, $slots, $amount, $method, $price, $note, $warn) {
        $p = $price ?? round(price_for((int) $e['subject_id'], $e['type']) * $hours, 2);
        [$pid, $pcode] = insert_coded('packages', 'FOR', ['enrollment_id' => $e['id'], 'hours' => $hours, 'minutes' => $minutes, 'start_date' => $start, 'discount' => 0,
            'price' => $p, 'price_note' => $note, 'status' => 'Actif', 'created_at' => now_utc()]);
        [$sid, $scode] = insert_coded('schedules', 'PRO', ['package_id' => $pid, 'enrollment_id' => $e['id'], 'teacher_id' => $e['teacher_id'], 'slots' => json_encode($slots), 'minutes' => $minutes]);
        $n = generate_sessions($sid);
        if ($amount > 0) insert_coded('payments', 'PAY', ['student_id' => $e['student_id'], 'package_id' => $pid, 'paid_on' => today(), 'amount' => $amount, 'method' => $method, 'kind' => 'Forfait', 'created_at' => now_utc()]);
        audit('forfait_cree', $e['code'] . " $pcode $scode");
        return array_merge(["Forfait $pcode — " . hrs($hours) . ' — ' . money($p), "Programmation $scode : " . slots_text($slots), "$n séances au planning à partir du " . fd($start)], $warn);
    });
}
/** Remplace les créneaux d'une inscription et recalcule ses séances prévues à partir de demain (à appeler dans une transaction). */
/** Premier jour à repartir quand on recalcule tout ce qui n'est pas encore pointé : le lendemain de la dernière séance faite, absente ou reportée (ou le début du premier forfait). */
function unpointed_restart(int $eid): string
{
    $last = val('SELECT MAX(date) FROM sessions WHERE enrollment_id = ? AND status IN (?, ?, ?)', [$eid, ST_FAITE, ST_ABSENT, ST_REPORTEE]);
    if ($last) return add_days($last, 1);
    return (string) (val('SELECT MIN(start_date) FROM packages WHERE enrollment_id = ?', [$eid]) ?: add_days(today(), 1));
}
/** $allUnpointed : toutes les séances encore « Prévues » sont recalculées, même passées ; sinon seulement celles à partir de demain. Les séances pointées ne bougent jamais. */
function reslot_enrollment(int $eid, array $slots, int $minutes, ?int $teacherId = null, bool $allUnpointed = false, ?string $fromDate = null): int
{
    $from = $allUnpointed ? unpointed_restart($eid) : max(add_days(today(), 1), $fromDate ?? '');
    $schs = rows('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id', [$eid]);
    foreach ($schs as $s) {
        q('UPDATE schedules SET slots = ?, minutes = ?' . ($teacherId ? ', teacher_id = ' . (int) $teacherId : '') . ' WHERE id = ?', [json_encode($slots), $minutes, $s['id']]);
        if ($allUnpointed) q('DELETE FROM sessions WHERE schedule_id = ? AND status = ?', [$s['id'], ST_PREVUE]);
        else q('DELETE FROM sessions WHERE schedule_id = ? AND status = ? AND date >= ?', [$s['id'], ST_PREVUE, $from]);
    }
    $n = 0;
    foreach ($schs as $s) {
        $last = last_session_date($eid);
        $n += generate_sessions((int) $s['id'], max($from, $last ? add_days($last, 1) : $from));
    }
    return $n;
}
/** Avant un changement de créneaux : combien de séances prévues seraient recalculées (à partir de demain, ou toutes) pour l'inscription ou son groupe. */
function slots_recalc_preview(int $eid): array
{
    $e = row('SELECT group_id FROM enrollments WHERE id = ?', [$eid]);
    $ids = $e && $e['group_id'] ? array_map(fn($m) => (int) $m['id'], group_members((int) $e['group_id'])) : [$eid];
    if (!$ids) $ids = [$eid];
    $in = implode(',', array_map('intval', $ids));
    $tom = add_days(today(), 1);
    $all = (int) val("SELECT COUNT(*) FROM sessions WHERE enrollment_id IN ($in) AND status = ?", [ST_PREVUE]);
    $future = (int) val("SELECT COUNT(*) FROM sessions WHERE enrollment_id IN ($in) AND status = ? AND date >= ?", [ST_PREVUE, $tom]);
    $moved = (int) val("SELECT COUNT(*) FROM sessions WHERE enrollment_id IN ($in) AND status = ? AND rescheduled_from IS NOT NULL AND date < ?", [ST_PREVUE, $tom]);
    $first = val("SELECT MIN(date) FROM sessions WHERE enrollment_id IN ($in) AND status = ?", [ST_PREVUE]);
    return ['all' => $all, 'future' => $future, 'past' => $all - $future, 'moved_past' => $moved, 'first' => $first ?: null];
}
/** Nouveaux jours/heures (pour tout le groupe s'il y en a un) : les séances prévues à venir sont recalculées ; avec $allUnpointed, toutes celles que l'enseignante n'a pas encore pointées (même passées). Les séances pointées ne bougent jamais. */
function change_slots(int $eid, array $slots, int $minutes, bool $allUnpointed = false, ?string $fromDate = null): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    if (!$slots) throw new RuntimeException('Indiquez au moins un jour et une heure de cours.');
    $gid = $e['group_id'] ? (int) $e['group_id'] : null;
    $warn = slot_warnings((int) $e['teacher_id'], $slots, $minutes, $eid, $gid);
    $ids = $gid ? array_map(fn($m) => (int) $m['id'], group_members($gid)) : [$eid];
    return tx(function () use ($e, $slots, $minutes, $warn, $gid, $ids, $allUnpointed, $fromDate) {
        $n = 0;
        foreach ($ids as $id) $n += reslot_enrollment($id, $slots, $minutes, null, $allUnpointed, $fromDate);
        $tw = [];
        foreach ($ids as $id) $tw = array_merge($tw, resolve_trial_conflicts($id));
        if ($gid) update('class_groups', $gid, ['slots' => json_encode($slots), 'minutes' => $minutes]);
        audit('creneaux_modifies', $e['code'] . ($gid ? ' (groupe)' : '') . ' ' . slots_text($slots) . ($allUnpointed ? ' · séances non pointées recalculées' : ''));
        return array_merge(['Nouveaux créneaux' . ($gid ? ' pour les ' . count($ids) . ' élèves du groupe' : '') . ' : ' . slots_text($slots), $allUnpointed ? "$n séances recalculées (toutes celles qui n'étaient pas encore pointées)" : "$n séances recalculées à partir du " . fd(add_days(today(), 1))], $warn, $tw);
    });
}
/** Place une inscription existante dans un groupe : elle prend l'enseignant et les créneaux du groupe. */
function join_group(int $eid, int $gid): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    $g = group_row($gid);
    if (!$e || !$g || $g['status'] !== 'Actif') throw new RuntimeException('Groupe ou inscription introuvable.');
    if ((int) $e['group_id'] === $gid) throw new RuntimeException('Cette inscription est déjà dans ce groupe.');
    if ((int) $g['course_id'] !== (int) $e['course_id'] || $g['type'] !== $e['type']) throw new RuntimeException('Le groupe doit avoir la même formation et le même type de cours.');
    $mem = group_members($gid);
    if (count($mem) >= group_capacity($g['type'])) throw new RuntimeException('Ce groupe est complet (' . group_capacity($g['type']) . ' élèves au maximum, voir Paramètres → Réglages).');
    if ($mem && (string) ($mem[0]['topics_label'] ?? '') !== (string) ($e['topics_label'] ?? '')) throw new RuntimeException('Ce groupe ne travaille pas les mêmes parties de la formation.');
    if (!row('SELECT id FROM schedules WHERE enrollment_id = ?', [(int) $e['id']])) throw new RuntimeException("Cette inscription n'a pas encore de forfait : créez-le depuis sa fiche en choisissant ce groupe.");
    return tx(function () use ($e, $g, $gid) {
        $oldGid = (int) $e['group_id'];
        update('enrollments', (int) $e['id'], ['group_id' => $gid, 'teacher_id' => $g['teacher_id']]);
        if ($oldGid && !val("SELECT COUNT(*) FROM enrollments WHERE group_id = ? AND status = 'Active'", [$oldGid])) delete_empty_group($oldGid);
        $n = reslot_enrollment((int) $e['id'], json_decode($g['slots'], true) ?: [], (int) $g['minutes'], (int) $g['teacher_id']);
        audit('groupe_ajout', $e['code'] . ' → ' . $g['code']);
        return ['Ajouté(e) au groupe ' . $g['code'] . ' avec ' . $g['tn'], "$n séances recalculées sur les créneaux du groupe"];
    });
}
/** Crée un groupe à partir des créneaux actuels d'une inscription (binôme ou collectif). */
function start_group(int $eid): string
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    if (!$e || !is_group_type($e['type'])) throw new RuntimeException('Seules les inscriptions en binôme ou en collectif forment un groupe.');
    if ($e['group_id']) throw new RuntimeException('Cette inscription est déjà dans un groupe.');
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    if (!$sch) throw new RuntimeException('Créez d\'abord le forfait et les créneaux de cette inscription.');
    if (!(json_decode($sch['slots'], true) ?: [])) throw new RuntimeException("Donnez d'abord des créneaux à cette inscription (cadre « Changer les créneaux »), puis créez le groupe.");
    $gid = create_group((int) $e['teacher_id'], (int) $e['course_id'], (string) $e['level'], $e['type'], json_decode($sch['slots'], true) ?: [], (int) $sch['minutes']);
    update('enrollments', $eid, ['group_id' => $gid]);
    $code = (string) val('SELECT code FROM class_groups WHERE id = ?', [$gid]);
    audit('groupe_cree', $e['code'] . ' → ' . $code);
    return $code;
}


/* ---------- inscription directe (sans passer par une demande) ---------- */
/** Vérifie les créneaux choisis pour une enseignante : [erreurs bloquantes, avertissements (hors disponibilités)]. */
function check_direct_slots(int $tid, array $slots, int $minutes, ?int $exceptGrp = null, array $studentBusy = []): array
{
    $errors = []; $warnings = [];
    $t = teachers_full(false)[$tid] ?? null;
    if (!$t) return [['Enseignante introuvable.'], []];
    $occ = occupied_slots();
    $holds = request_holds();
    if ($ov = slots_overlap($slots, $minutes)) $errors[] = $ov;
    foreach ($slots as $sl) {
        $j = (int) $sl['jour']; $m = (int) $sl['debut']; $dm = slot_dur($sl, $minutes);
        $lbl = JOURS[$j] . ' ' . hm($m);
        if (slot_busy($occ, $tid, $j, $m, $dm, null, $exceptGrp)) $errors[] = "$lbl : " . $t['name'] . ' a déjà un cours à cette heure.';
        $inDispo = false;
        foreach ($t['dispo'][$j] ?? [] as [$a, $b]) if ($m >= $a && $m + $dm <= $b) $inDispo = true;
        if (!$inDispo) $warnings[] = "$lbl : en dehors des disponibilités de " . $t['name'] . '.';
        if ($c = week_clash($studentBusy, $j, $m, $dm)) $warnings[] = "$lbl : l'élève a déjà $c.";
        foreach ($holds as $h) if (!$h['grp'] && $h['tid'] === $tid && array_filter($h['slots'], fn($a) => (int) $a['jour'] === $j && $m < (int) $a['debut'] + slot_dur($a, (int) $h['min']) && (int) $a['debut'] < $m + $dm)) { $warnings[] = "$lbl : " . $h['lbl'] . '.'; break; }
    }
    if ($t['max_students'] && $t['students'] >= (int) $t['max_students']) $warnings[] = $t['name'] . ' a déjà ' . $t['students'] . ' élèves (maximum ' . $t['max_students'] . ').';
    return [$errors, $warnings];
}
/**
 * Crée une inscription choisie par l'administration : élève (existant ou nouveau), formation (une ou plusieurs parties),
 * enseignante, créneaux (ou groupe existant), forfait, paiement. Mêmes règles que la validation d'une demande.
 * $d : student_id | name, phone, parent_name, email, age, gender, audience ; topics, level, type, minutes ;
 *      teacher_id, slots [[jour, debut]], group_id ; hours, start, discount, amount, method ; force (hors disponibilités accepté).
 */
function direct_enroll(array $d): array
{
    $topics = array_values(array_filter(array_map('intval', $d['topics'] ?? []), fn($id) => isset(courses()[$id])));
    if (!$topics) throw new RuntimeException('Choisissez la formation.');
    $course = courses()[$topics[0]];
    $type = in_array($d['type'] ?? '', TYPES, true) ? $d['type'] : 'Individuel';
    $minutes = max(15, (int) ($d['minutes'] ?? 60));
    $hours = (float) ($d['hours'] ?? 0);
    if ($hours <= 0) throw new RuntimeException("Indiquez le nombre d'heures du forfait.");
    $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['start'] ?? '')) ? $d['start'] : add_days(today(), 1);

    // élève
    $st = !empty($d['student_id']) ? row('SELECT s.*, f.phone, f.parent_name fparent, f.email femail FROM students s JOIN families f ON f.id = s.family_id WHERE s.id = ?', [(int) $d['student_id']]) : null;
    if (!empty($d['student_id']) && !$st) throw new RuntimeException('Élève introuvable.');
    if (!$st) {
        if (compose_name($d['first_name'] ?? '', $d['last_name'] ?? '') !== '') $d['name'] = compose_name($d['first_name'] ?? '', $d['last_name'] ?? '');
        else { [$d['first_name'], $d['last_name']] = split_name((string) ($d['name'] ?? '')); }
        if (trim((string) ($d['name'] ?? '')) === '' || trim((string) ($d['phone'] ?? '')) === '') throw new RuntimeException("Nouvel élève : le prénom, le nom et le numéro WhatsApp sont obligatoires.");
        $alert = null;
        $phone = norm_tel((string) $d['phone'], $alert);
        if (find_student($phone, (string) $d['name'])) throw new RuntimeException('Cet élève existe déjà (même numéro, même nom) : choisissez-le dans la liste « Élève déjà inscrit ».');
    }

    // enseignante et créneaux
    $gid = !empty($d['group_id']) ? (int) $d['group_id'] : null;
    $groupWarn = [];
    if ($gid) {
        if (!is_group_type($type)) throw new RuntimeException('Un groupe ne peut accueillir qu\'une inscription en binôme ou en collectif.');
        $g = group_row($gid);
        if (!$g || $g['status'] !== 'Actif') throw new RuntimeException('Ce groupe n\'est pas ouvert.');
        if ((int) $g['course_id'] !== (int) $course['id'] || $g['type'] !== $type) throw new RuntimeException('Le groupe ' . $g['code'] . ' est en ' . $g['cn'] . ' (' . mb_strtolower($g['type']) . ') : choisissez la même formation et la même formule.');
        $mem = group_members($gid);
        if (count($mem) >= group_capacity($type)) throw new RuntimeException('Le groupe ' . $g['code'] . ' est complet.');
        if ($mem && (string) ($mem[0]['topics_label'] ?? '') !== topics_label($topics)) throw new RuntimeException('Le groupe ' . $g['code'] . ' ne travaille pas les mêmes parties de la formation.');
        $tid = (int) $g['teacher_id'];
        $slots = json_decode($g['slots'], true) ?: [];
        $minutes = (int) $g['minutes'];
        if ($g['level'] && ($d['level'] ?? null) && $g['level'] !== $d['level']) $groupWarn[] = 'Niveau du groupe : ' . $g['level'] . '.';
    } else {
        $tid = (int) ($d['teacher_id'] ?? 0);
        $slots = [];
        foreach ($d['slots'] ?? [] as $sx) {
            $j = $sx[0] ?? null; $m = $sx[1] ?? null; $dd = (int) ($sx[2] ?? 0);
            if ($j === '' || $j === null || $m === null) continue;
            $sl = ['jour' => (int) $j, 'debut' => (int) $m];
            if (in_array($dd, SLOT_DURATIONS, true)) $sl['duree'] = $dd;
            $slots[] = $sl;
        }
        if (!$tid) throw new RuntimeException("Choisissez l'enseignante.");
        if (!$slots) throw new RuntimeException('Indiquez au moins un créneau (jour et heure).');
        usort($slots, fn($x, $y) => [$x['jour'], $x['debut']] <=> [$y['jour'], $y['debut']]);
    }
    $t = teachers_full(false)[$tid] ?? null;
    if (!$t || $t['status'] !== 'Actif') throw new RuntimeException("Cette enseignante n'est pas active.");
    $missing = array_diff($topics, $t['course_ids']);
    if ($missing) throw new RuntimeException($t['name'] . ' ne propose pas : ' . implode(', ', array_map(fn($id) => courses()[$id]['name'], $missing)) . '. Ajoutez la formation sur sa fiche, ou choisissez une autre enseignante.');
    $sbusy = $st ? student_week_busy((int) $st['id'], (string) $st['phone'], (string) $st['name']) : [];
    if ($gid && $sbusy) $groupWarn = array_merge($groupWarn, array_filter(array_map(fn($sl) => ($c = week_clash($sbusy, (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, $minutes))) ? JOURS[(int) $sl['jour']] . ' ' . hm((int) $sl['debut']) . " : l'élève a déjà $c." : null, $slots)));
    [$errors, $warnings] = $gid ? [[], []] : check_direct_slots($tid, $slots, $minutes, null, $sbusy);
    if ($errors) throw new RuntimeException(implode(' ', $errors));
    $warnings = array_merge($warnings, $groupWarn);
    if ($warnings && empty($d['force'])) throw new RuntimeException(implode(' ', $warnings) . ' Cochez « Créer quand même » pour confirmer.');

    // une demande « Inscription directe » déjà choisie, puis la validation habituelle
    $label = count($topics) > 1 ? subjects()[(int) $course['subject_id']]['name'] . ' : ' . topics_label($topics) : $course['name'];
    $name = $st ? $st['name'] : trim((string) $d['name']);
    $row = [
        'kind' => 'nouvelle', 'source' => 'Inscription directe', 'received_at' => now_utc(), 'status' => DEM_PROPOSE,
        'name' => $name, 'first_name' => $st ? $st['first_name'] : (isset($d['first_name']) ? trim((string) $d['first_name']) : split_name($name)[0]),
        'last_name' => $st ? $st['last_name'] : (isset($d['last_name']) ? trim((string) $d['last_name']) : split_name($name)[1]), 'phone' => $st ? (string) $st['phone'] : $phone, 'email' => $st ? (string) ($st['email'] ?: $st['femail']) : trim((string) ($d['email'] ?? '')),
        'parent_name' => $st ? (string) $st['fparent'] : trim((string) ($d['parent_name'] ?? '')),
        'audience' => $st ? $st['audience'] : (in_array($d['audience'] ?? '', publics(), true) ? $d['audience'] : audience_for_age((int) ($d['age'] ?? 0) ?: null, 'Adultes')),
        'gender' => $st ? $st['gender'] : (in_array($d['gender'] ?? '', GENRES, true) ? $d['gender'] : null), 'age' => $st ? $st['age'] : ((int) ($d['age'] ?? 0) ?: null),
        'level' => in_array($d['level'] ?? '', niveaux(), true) ? $d['level'] : 'Débutant', 'course_id' => $course['id'], 'course_label' => mb_substr($label, 0, 190),
        'topics' => count($topics) > 1 ? implode(',', $topics) : null, 'type' => $type, 'sessions_week' => count($slots), 'minutes' => $minutes,
        'days' => implode(',', array_column($slots, 'jour')), 'hours' => $hours, 'discount' => max(0, min(100, (float) ($d['discount'] ?? 0))),
        'options' => json_encode([['tid' => $tid, 'nom' => $t['name'], 'slots' => $slots, 'score' => 0] + ($gid ? ['groupe' => $gid, 'minutes' => $minutes] : (is_group_type($type) ? ['nouveau_groupe' => true] : []))]),
        'choice' => 0, 'alert' => $warnings ? 'Créée malgré : ' . implode(' ', $warnings) : null, 'student_id' => $st ? (int) $st['id'] : null, 'family_id' => $st ? (int) $st['family_id'] : null,
        'history' => date('d/m H:i') . ' inscription directe',
    ];
    [$rid] = insert_coded('requests', 'DEM', $row);
    try {
        $out = validate_request($rid, (float) ($d['amount'] ?? 0), in_array($d['method'] ?? '', modes_paiement(), true) ? $d['method'] : 'Autre', $start, null, null, $d['fee'] ?? true);
    } catch (Throwable $e) {
        q('DELETE FROM requests WHERE id = ?', [$rid]);
        throw $e;
    }
    return ['request_id' => $rid, 'enrollment_id' => (int) val('SELECT enrollment_id FROM requests WHERE id = ?', [$rid]), 'lines' => $out];
}

/* ---------- suppression d'une inscription (erreur de saisie) ---------- */
/** Ce que la suppression entraînerait, et si elle est permise (aucune séance faite ni absence non justifiée). */
function enrollment_delete_info(int $eid): array
{
    $done = (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status IN (?, ?)', [$eid, ST_FAITE, ST_ABSENT]);
    $sessions = (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ?', [$eid]);
    $pay = rows('SELECT pa.* FROM payments pa JOIN packages p ON p.id = pa.package_id WHERE p.enrollment_id = ?', [$eid]);
    return ['allowed' => $done === 0, 'done' => $done, 'sessions' => $sessions, 'payments' => count($pay), 'paid' => array_sum(array_map(fn($p) => (float) $p['amount'], $pay))];
}
function delete_enrollment(int $eid): string
{
    $e = row('SELECT e.*, st.name sn FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    $info = enrollment_delete_info($eid);
    if (!$info['allowed']) throw new RuntimeException("Cette inscription a déjà {$info['done']} séance(s) faite(s) ou payée(s) à l'enseignante : elle ne peut pas être supprimée, sinon les salaires seraient faussés. Passez-la en « Terminée ».");
    return tx(function () use ($e, $eid, $info) {
        q('DELETE FROM sessions WHERE enrollment_id = ?', [$eid]);
        q('DELETE FROM schedules WHERE enrollment_id = ?', [$eid]);
        q('DELETE FROM payments WHERE package_id IN (SELECT id FROM packages WHERE enrollment_id = ?)', [$eid]);
        q('DELETE FROM packages WHERE enrollment_id = ?', [$eid]);
        foreach (rows('SELECT * FROM requests WHERE enrollment_id = ?', [$eid]) as $r)
            update('requests', (int) $r['id'], ['status' => DEM_CLASSEE, 'enrollment_id' => null, 'history' => trim(($r['history'] ?? '') . "\n" . date('d/m H:i') . ' inscription ' . $e['code'] . ' supprimée')]);
        q('DELETE FROM enrollments WHERE id = ?', [$eid]);
        $gid = (int) $e['group_id'];
        if ($gid && !val('SELECT COUNT(*) FROM enrollments WHERE group_id = ?', [$gid])) q('DELETE FROM class_groups WHERE id = ?', [$gid]);
        $msg = 'Inscription ' . $e['code'] . ' de ' . $e['sn'] . ' supprimée (' . $info['sessions'] . ' séance(s) prévue(s) retirée(s) du planning'
            . ($info['payments'] ? ', ' . $info['payments'] . ' paiement(s) de forfait supprimé(s) : ' . money($info['paid']) : '') . ').';
        audit('inscription_supprimee', $msg);
        return $msg;
    });
}

/* ---------- suppression d'un élève ou d'une enseignante (erreur de saisie, doublon) ---------- */
/** Un élève se supprime s'il n'a plus aucune inscription (supprimez ou terminez-les d'abord). */
function student_delete_info(int $sid): array
{
    $enr = (int) val('SELECT COUNT(*) FROM enrollments WHERE student_id = ?', [$sid]);
    $pay = rows('SELECT amount FROM payments WHERE student_id = ?', [$sid]);
    return ['allowed' => $enr === 0, 'enrollments' => $enr, 'payments' => count($pay), 'paid' => array_sum(array_map(fn($p) => (float) $p['amount'], $pay))];
}
function delete_student(int $sid): array
{
    $s = row('SELECT * FROM students WHERE id = ?', [$sid]);
    if (!$s) throw new RuntimeException('Élève introuvable.');
    $info = student_delete_info($sid);
    if (!$info['allowed']) throw new RuntimeException($s['name'] . ' a encore ' . $info['enrollments'] . " inscription(s) : supprimez-les d'abord (si aucune séance n'a eu lieu), ou passez l'élève en « Inactif » pour garder son historique.");
    return tx(function () use ($s, $sid, $info) {
        q('DELETE FROM payments WHERE student_id = ?', [$sid]);
        q('UPDATE requests SET student_id = NULL WHERE student_id = ?', [$sid]);
        q('DELETE FROM students WHERE id = ?', [$sid]);
        $fid = (int) $s['family_id'];
        $famGone = false;
        if ($fid && !val('SELECT COUNT(*) FROM students WHERE family_id = ?', [$fid])) {
            q('UPDATE requests SET family_id = NULL WHERE family_id = ?', [$fid]);
            q('DELETE FROM families WHERE id = ?', [$fid]);
            $famGone = true;
        }
        $msg = 'Élève ' . $s['code'] . ' ' . $s['name'] . ' supprimé(e)' . ($info['payments'] ? ' avec ' . $info['payments'] . ' paiement(s) (' . money($info['paid']) . ')' : '') . ($famGone ? ' ; la famille, devenue vide, est supprimée avec son accès' : '') . '.';
        audit('eleve_supprime', $msg);
        return ['msg' => $msg, 'family_id' => $famGone ? null : $fid];
    });
}
/** Une enseignante se supprime si elle n'a jamais eu d'inscription, de groupe, de séance ni de salaire clôturé. */
function teacher_delete_info(int $tid): array
{
    $n = (int) val('SELECT COUNT(*) FROM enrollments WHERE teacher_id = ?', [$tid]) + (int) val('SELECT COUNT(*) FROM sessions WHERE teacher_id = ?', [$tid])
        + (int) val('SELECT COUNT(*) FROM class_groups WHERE teacher_id = ?', [$tid]) + (int) val('SELECT COUNT(*) FROM payroll_runs WHERE teacher_id = ?', [$tid])
        + (int) val('SELECT COUNT(*) FROM schedules WHERE teacher_id = ?', [$tid]) + (int) val('SELECT COUNT(*) FROM trials WHERE teacher_id = ?', [$tid]);
    return ['allowed' => $n === 0, 'links' => $n];
}
function delete_teacher(int $tid): string
{
    $t = row('SELECT * FROM teachers WHERE id = ?', [$tid]);
    if (!$t) throw new RuntimeException('Enseignante introuvable.');
    if (!teacher_delete_info($tid)['allowed']) throw new RuntimeException($t['name'] . " a un historique (inscriptions, séances ou salaires) : elle ne peut pas être supprimée. Passez-la en « Inactif » : elle disparaît des propositions et son accès est coupé, l'historique reste juste.");
    return tx(function () use ($t, $tid) {
        foreach (['availabilities', 'teacher_courses', 'teacher_rates'] as $tb) q("DELETE FROM $tb WHERE teacher_id = ?", [$tid]);
        q('DELETE FROM teachers WHERE id = ?', [$tid]);
        $msg = 'Enseignante ' . $t['code'] . ' ' . $t['name'] . ' supprimée.';
        audit('enseignant_supprime', $msg);
        return $msg;
    });
}


/* ---------- retirer un élève d'un groupe ---------- */
function delete_empty_group(int $gid): void
{
    q('UPDATE enrollments SET group_id = NULL WHERE group_id = ?', [$gid]);   // inscriptions terminées qui y étaient
    q('DELETE FROM class_groups WHERE id = ?', [$gid]);
}
/**
 * Retire une inscription de son groupe. $mode :
 *  - 'replanifier' : l'élève continue ; ses séances à venir sont retirées du planning, ses heures restent sur son forfait,
 *                    puis on lui donne de nouveaux créneaux ou un autre groupe depuis sa fiche ;
 *  - 'arreter'     : l'élève arrête ; l'inscription passe en « Terminée » (séances à venir annulées).
 * Les séances passées restent. Un groupe devenu vide est supprimé.
 */
function leave_group(int $eid, string $mode = 'replanifier'): string
{
    $e = row('SELECT e.*, st.name sn FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]);
    if (!$e || !$e['group_id']) throw new RuntimeException("Cette inscription n'est dans aucun groupe.");
    $g = group_row((int) $e['group_id']);
    return tx(function () use ($e, $g, $eid, $mode) {
        $from = add_days(today(), 1);
        update('enrollments', $eid, ['group_id' => null] + ($mode === 'arreter' ? ['status' => 'Terminée'] : []));
        if ($mode === 'arreter') {
            q('UPDATE sessions SET status = ?, marked_at = ?, marked_by = ? WHERE enrollment_id = ? AND status = ? AND date >= ?', [ST_ANNULEE, now_utc(), 'administration', $eid, ST_PREVUE, $from]);
        } else {
            q('DELETE FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ?', [$eid, ST_PREVUE, $from]);
            q('UPDATE schedules SET slots = ? WHERE enrollment_id = ?', ['[]', $eid]);
        }
        $left = (int) val("SELECT COUNT(*) FROM enrollments WHERE group_id = ? AND status = 'Active'", [$g['id']]);
        if (!$left) delete_empty_group((int) $g['id']);
        $msg = $e['sn'] . ' retiré(e) du groupe ' . $g['code'] . ($mode === 'arreter' ? ' ; inscription terminée.' : ' ; ses heures restent sur son forfait : donnez-lui de nouveaux créneaux ou un autre groupe depuis sa fiche.')
            . (!$left ? ' Le groupe, devenu vide, est supprimé.' : '');
        audit('groupe_retrait', $e['code'] . ' ← ' . $g['code'] . " ($mode)");
        return $msg;
    });
}
/** Inscriptions qui peuvent entrer dans ce groupe : actives, même formation (et mêmes parties), même formule, avec un forfait, pas déjà dedans. */
function group_candidates(int $gid): array
{
    $g = group_row($gid);
    if (!$g) return [];
    $mem = group_members($gid);
    $topics = $mem ? (string) ($mem[0]['topics_label'] ?? '') : null;
    $rows = rows("SELECT e.*, st.name sn, (SELECT code FROM class_groups x WHERE x.id = e.group_id) gcode FROM enrollments e JOIN students st ON st.id = e.student_id
        WHERE e.status = 'Active' AND e.course_id = ? AND e.type = ? AND (e.group_id IS NULL OR e.group_id <> ?) AND EXISTS (SELECT 1 FROM schedules s WHERE s.enrollment_id = e.id) ORDER BY st.name", [$g['course_id'], $g['type'], $gid]);
    return array_values(array_filter($rows, fn($r) => $topics === null || (string) ($r['topics_label'] ?? '') === $topics));
}


/* ---------- suppression d'un encaissement (erreur de saisie) ---------- */
function delete_payment(int $pid): string
{
    $p = row('SELECT pa.*, st.name sn FROM payments pa JOIN students st ON st.id = pa.student_id WHERE pa.id = ?', [$pid]);
    if (!$p) throw new RuntimeException('Paiement introuvable.');
    return tx(function () use ($p, $pid) {
        q('DELETE FROM payments WHERE id = ?', [$pid]);
        $fee = $p['kind'] === "Frais d'inscription";
        // Si c'était le seul paiement des frais d'inscription, l'élève redevient « frais à payer ».
        if ($fee && !val("SELECT COUNT(*) FROM payments WHERE student_id = ? AND kind = ?", [$p['student_id'], "Frais d'inscription"])) update('students', (int) $p['student_id'], ['fee_paid' => 0]);
        $msg = 'Encaissement ' . $p['code'] . ' supprimé : ' . money($p['amount']) . ' (' . $p['kind'] . ', ' . $p['sn'] . ', ' . fd($p['paid_on']) . ')' . ($fee ? ". Les frais d'inscription de l'élève sont de nouveau à payer." : '.');
        audit('paiement_supprime', $msg);
        return $msg;
    });
}

/* ---------- modification d'un encaissement (erreur de montant, de date ou de mode) ---------- */
function update_payment(int $pid, array $d, ?array $proof = null): string
{
    $p = row('SELECT pa.*, st.name sn FROM payments pa JOIN students st ON st.id = pa.student_id WHERE pa.id = ?', [$pid]);
    if (!$p) throw new RuntimeException('Paiement introuvable.');
    $amount = round((float) ($d['amount'] ?? 0), 2);
    if ($amount <= 0) throw new RuntimeException('Le montant doit être supérieur à 0. Pour annuler un encaissement, supprimez-le.');
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['date'] ?? '')) ? $d['date'] : $p['paid_on'];
    if ($date > today()) throw new RuntimeException('La date de paiement ne peut pas être dans le futur.');
    $new = ['amount' => $amount, 'paid_on' => $date, 'method' => in_array($d['method'] ?? '', array_merge(modes_paiement(), [(string) $p['method']]), true) ? $d['method'] : $p['method'], 'note' => trim((string) ($d['note'] ?? $p['note'] ?? '')) ?: null];
    if ($proof) { $new['proof_path'] = $proof[0]; $new['proof_mime'] = $proof[1]; }
    $changes = [];
    if ((float) $p['amount'] !== $amount) $changes[] = 'montant ' . money($p['amount']) . ' → ' . money($amount);
    if ($p['paid_on'] !== $date) $changes[] = 'date ' . fd($p['paid_on']) . ' → ' . fd($date);
    if ($p['method'] !== $new['method']) $changes[] = 'mode ' . $p['method'] . ' → ' . $new['method'];
    if ((string) $p['note'] !== (string) $new['note']) $changes[] = 'note modifiée';
    if ($proof) $changes[] = 'justificatif remplacé';
    if (!$changes) return 'Aucun changement.';
    update('payments', $pid, $new);
    $msg = 'Encaissement ' . $p['code'] . ' (' . $p['sn'] . ') modifié : ' . implode(', ', $changes) . '.';
    audit('paiement_modifie', $msg);
    return $msg;
}

/* ---------- suppression d'un forfait (enregistré par erreur) ---------- */
function package_delete_info(int $pid): array
{
    $done = (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status IN (?, ?)', [$pid, ST_FAITE, ST_ABSENT]);
    $pay = rows('SELECT amount FROM payments WHERE package_id = ?', [$pid]);
    return ['allowed' => $done === 0, 'done' => $done, 'sessions' => (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$pid]),
        'payments' => count($pay), 'paid' => array_sum(array_map(fn($p) => (float) $p['amount'], $pay))];
}
function delete_package(int $pid): string
{
    $p = row('SELECT p.*, e.code ecode, e.id eid FROM packages p JOIN enrollments e ON e.id = p.enrollment_id WHERE p.id = ?', [$pid]);
    if (!$p) throw new RuntimeException('Forfait introuvable.');
    $info = package_delete_info($pid);
    if (!$info['allowed']) throw new RuntimeException("Ce forfait a déjà {$info['done']} séance(s) faite(s) ou payée(s) à l'enseignante : il ne peut pas être supprimé, sinon les salaires seraient faussés. Corrigez-le plutôt (bouton « Modifier » : heures, prix…), ou passez l'inscription en « Terminée ».");
    return tx(function () use ($p, $pid, $info) {
        q('DELETE FROM sessions WHERE package_id = ?', [$pid]);
        q('DELETE FROM payments WHERE package_id = ?', [$pid]);
        q('DELETE FROM schedules WHERE package_id = ?', [$pid]);
        q('DELETE FROM packages WHERE id = ?', [$pid]);
        $left = (int) val('SELECT COUNT(*) FROM packages WHERE enrollment_id = ?', [$p['eid']]);
        $msg = 'Forfait ' . $p['code'] . ' (' . hrs($p['hours']) . ') de l\'inscription ' . $p['ecode'] . ' supprimé : ' . $info['sessions'] . ' séance(s) prévue(s) retirée(s)'
            . ($info['payments'] ? ', ' . $info['payments'] . ' encaissement(s) supprimé(s) (' . money($info['paid']) . ')' : '') . '.'
            . (!$left ? ' L\'inscription n\'a plus de forfait : créez le bon depuis cette page (cadre « Créer le forfait et les créneaux »).' : '');
        audit('forfait_supprime', $msg);
        return $msg;
    });
}

/* ---------- mise à jour d'un forfait (heures, durée, début, remise, prix) ---------- */
/**
 * $d : hours, minutes, start, discount, recalc (bool : prix = tarif × heures − remise), price, price_note.
 * Les séances déjà faites ou passées ne bougent pas ; les séances prévues à venir sont recalculées.
 */
/** Une séance de ce forfait a-t-elle déjà été pointée (faite ou absence) ? Tant que non, tout le planning du forfait peut être recalculé. */
function package_pointed(int $pid): bool { return (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status IN (?, ?)', [$pid, ST_FAITE, ST_ABSENT]) > 0; }
function update_package(int $pid, array $d): string
{
    $p = row('SELECT p.*, e.id eid, e.type, e.group_id, e.teacher_id, c.subject_id FROM packages p JOIN enrollments e ON e.id = p.enrollment_id JOIN courses c ON c.id = e.course_id WHERE p.id = ?', [$pid]);
    if (!$p) throw new RuntimeException('Forfait introuvable.');
    $hours = round((float) ($d['hours'] ?? $p['hours']), 2);
    $minutes = (int) ($d['minutes'] ?? $p['minutes']);
    $discount = (float) max(0, min(100, (float) ($d['discount'] ?? $p['discount'])));
    $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['start'] ?? '')) ? $d['start'] : $p['start_date'];
    $consumed = package_consumed($pid);
    $started = package_pointed($pid);
    if ($hours <= 0) throw new RuntimeException("Le nombre d'heures doit être supérieur à 0.");
    if ($hours + 0.001 < $consumed) throw new RuntimeException(hrs($consumed) . ' sont déjà consommées sur ce forfait : le nombre d\'heures ne peut pas être inférieur.');
    if (!in_array($minutes, [30, 45, 60, 75, 90, 105, 120], true)) throw new RuntimeException('Durée de séance invalide.');
    if ($minutes !== (int) $p['minutes'] && $p['group_id']) throw new RuntimeException("Cet élève est dans un groupe : la durée des séances se change pour tout le groupe, avec « Changer les créneaux ».");
    $moveStart = $start !== $p['start_date'];
    if ($moveStart) {
        // une séance qui a eu lieu ne peut pas précéder le début de son forfait
        $before = rows('SELECT date, status FROM sessions WHERE package_id = ? AND status IN (?, ?) AND date < ? ORDER BY date', [$pid, ST_FAITE, ST_ABSENT, $start]);
        if ($before) throw new RuntimeException('Impossible de commencer le forfait le ' . fd($start) . ' : ' . implode(', ', array_map(fn($x) => 'séance ' . ($x['status'] === ST_FAITE ? 'faite' : 'absente') . ' du ' . fd($x['date']), array_slice($before, 0, 5))) . (count($before) > 5 ? '…' : '') . ' avant cette date. Gardez la date actuelle ou annulez d\'abord ce pointage.');
    }
    if ($minutes > (int) $p['minutes']) {
        foreach (rows('SELECT slots FROM schedules WHERE package_id = ?', [$pid]) as $sch) if ($ov = slots_overlap(json_decode($sch['slots'], true) ?: [], $minutes)) throw new RuntimeException($ov);
        $occ = occupied_slots();
        foreach (rows('SELECT slots FROM schedules WHERE package_id = ?', [$pid]) as $sch) foreach (json_decode($sch['slots'], true) ?: [] as $sl)
            if (slot_busy($occ, (int) $p['teacher_id'], (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, $minutes), (int) $p['eid']))
                throw new RuntimeException(JOURS[(int) $sl['jour']] . ' ' . hm((int) $sl['debut']) . " : avec des séances de $minutes min, l'enseignante aurait deux cours en même temps. Changez d'abord les créneaux.");
    }
    if ($d['recalc'] ?? true) { $price = round(price_for((int) $p['subject_id'], $p['type']) * $hours * (1 - $discount / 100), 2); $note = null; }
    else {
        $price = round((float) ($d['price'] ?? $p['price']), 2);
        $note = trim((string) ($d['price_note'] ?? ''));
        if ($note === '') throw new RuntimeException('Prix fixé à la main : indiquez la raison (justification).');
    }
    $changes = [];
    if ((float) $p['hours'] !== $hours) $changes[] = 'heures ' . hrs($p['hours']) . ' → ' . hrs($hours);
    if ((int) $p['minutes'] !== $minutes) $changes[] = 'séances ' . $p['minutes'] . ' → ' . $minutes . ' min';
    if ($p['start_date'] !== $start) $changes[] = 'début ' . fd($p['start_date']) . ' → ' . fd($start);
    if ((float) $p['discount'] !== $discount) $changes[] = 'remise ' . (float) $p['discount'] . ' → ' . $discount . ' %';
    if ((float) $p['price'] !== $price) $changes[] = 'prix ' . money($p['price']) . ' → ' . money($price);
    if (!$changes) return 'Aucun changement.';
    return tx(function () use ($p, $pid, $hours, $minutes, $discount, $start, $price, $note, $changes, $started, $moveStart) {
        update('packages', $pid, ['hours' => $hours, 'minutes' => $minutes, 'start_date' => $start, 'discount' => $discount, 'price' => $price, 'price_note' => $note ?? ($p['price_note'] && str_starts_with((string) $p['price_note'], 'Reprise') ? $p['price_note'] : null)]);
        q('UPDATE schedules SET minutes = ? WHERE package_id = ?', [$minutes, $pid]);
        // séances prévues à venir recalculées (toutes si le forfait n'a pas commencé ; toutes à partir de la nouvelle date si le début change)
        $from = $started ? add_days(today(), 1) : null;
        if ($moveStart && $started) {
            q('DELETE FROM sessions WHERE package_id = ? AND status = ?', [$pid, ST_PREVUE]);
            $n = 0;
            foreach (rows('SELECT id FROM schedules WHERE package_id = ? ORDER BY id', [$pid]) as $s) $n += generate_sessions((int) $s['id'], $start);
            $msg = 'Forfait ' . $p['code'] . ' mis à jour : ' . implode(', ', $changes) . ". Séances pointées inchangées, $n séance(s) prévue(s) recalculée(s) à partir du " . fd($start) . '.';
            audit('forfait_modifie', $msg);
            return $msg;
        }
        if ($from) q('DELETE FROM sessions WHERE package_id = ? AND status = ? AND date >= ?', [$pid, ST_PREVUE, $from]);
        else q('DELETE FROM sessions WHERE package_id = ? AND status = ?', [$pid, ST_PREVUE]);
        $n = 0;
        foreach (rows('SELECT id FROM schedules WHERE package_id = ? ORDER BY id', [$pid]) as $s) {
            $last = val('SELECT MAX(date) FROM sessions WHERE package_id = ? AND status NOT IN (?, ?)', [$pid, ST_ANNULEE, ST_JUSTIF]);
            $n += generate_sessions((int) $s['id'], $from ? max($from, $last ? add_days($last, 1) : $from) : null);
        }
        $msg = 'Forfait ' . $p['code'] . ' mis à jour : ' . implode(', ', $changes) . ". $n séance(s) prévue(s) recalculée(s).";
        audit('forfait_modifie', $msg);
        return $msg;
    });
}

/** Aperçu d'une modification de forfait : la modification est faite puis annulée ; renvoie ce qui changerait dans les séances prévues. */
function update_package_preview(int $pid, array $d): array
{
    $snap = fn() => array_column(rows('SELECT id, date, start_min FROM sessions WHERE package_id = ? AND status = ?', [$pid, ST_PREVUE]), null, 'id');
    $pdo = db();
    $before = $snap();
    $pdo->beginTransaction();
    try { update_package($pid, $d); $after = $snap(); }
    finally { $pdo->rollBack(); }
    $key = fn($x) => $x['date'] . '|' . $x['start_min'];
    $b = array_map($key, $before); $a = array_map($key, $after);
    $removed = array_values(array_diff($b, $a)); $added = array_values(array_diff($a, $b));
    sort($removed); sort($added);
    $dates = array_map(fn($x) => $x['date'], $after); sort($dates);
    return ['removed' => count($removed), 'added' => count($added), 'total' => count($after), 'first' => $dates[0] ?? null, 'last' => $dates ? end($dates) : null,
        'past' => count(array_filter($after, fn($x) => $x['date'] < today()))];
}

/* ---------- pause et reprise d'une inscription ---------- */
/** Met une inscription en pause : séances à venir annulées, créneau libéré, heures conservées sur le forfait. */
function pause_enrollment(int $eid, string $reason, ?string $until = null, ?string $from = null): string
{
    $e = row('SELECT e.*, st.name sn FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    if ($e['status'] !== 'Active') throw new RuntimeException('Seule une inscription active peut être mise en pause.');
    $reason = mb_substr(trim($reason), 0, 255);
    if ($reason === '') throw new RuntimeException('Indiquez le motif de la pause (voyage, examens, raisons familiales…).');
    $from = trim((string) $from) ?: today();   // début de la pause : les séances prévues à partir de ce jour sont annulées
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || $from < add_days(today(), -30) || $from > add_days(today(), 90)) throw new RuntimeException('Le début de la pause doit être compris entre 30 jours en arrière et 90 jours en avant.');
    $until = trim((string) $until) ?: null;
    if ($until !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) || $until < $from)) throw new RuntimeException('La date de reprise prévue doit être le jour du début de la pause ou plus tard.');
    return tx(function () use ($e, $eid, $reason, $until, $from) {
        update('enrollments', $eid, ['status' => 'Suspendue', 'pause_reason' => $reason, 'pause_until' => $until, 'paused_on' => $from]);
        $n = q('UPDATE sessions SET status = ?, reason = ?, marked_at = ?, marked_by = ? WHERE enrollment_id = ? AND status = ? AND date >= ?', [ST_ANNULEE, mb_substr("Pause : $reason", 0, 255), now_utc(), 'administration', $eid, ST_PREVUE, $from])->rowCount();
        audit('inscription_pause', $e['code'] . ' · dès le ' . fd($from) . " · motif : $reason" . ($until ? ' · reprise prévue le ' . fd($until) : ''));
        notify('enseignant', (int) $e['teacher_id'], 'Pause : ' . $e['sn'], $e['sn'] . ' fait une pause' . ($from > today() ? ' à partir du ' . fd($from) : '') . ($until ? ' jusqu\'au ' . fd($until) : '') . ' : ' . $n . ' séance(s) retirée(s) de votre planning, le créneau est libéré.', url('prof/eleves'), 'pause-' . $eid);
        return $e['sn'] . ' est en pause' . ($from !== today() ? ' dès le ' . fd($from) : '') . " : $n séance(s) à venir annulée(s), le créneau est libéré et il reste " . hrs(remaining_hours($eid)) . ' sur le forfait.';
    });
}
/** Ce que donnerait une reprise : enseignante, créneaux, durée, groupe éventuel et obstacles (créneau pris, groupe complet). */
function resume_plan(int $eid, ?int $tid = null, ?array $slots = null, ?int $minutes = null): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $g = $e && $e['group_id'] ? group_row((int) $e['group_id']) : null;
    $occ = occupied_slots();
    if ($g) {
        $gs = json_decode($g['slots'], true) ?: [];
        $mem = group_members((int) $g['id']);
        $blocks = [];
        if (count($mem) >= group_capacity($g['type'])) $blocks[] = 'Le groupe ' . $g['code'] . ' est complet : retirez d\'abord l\'élève du groupe (cadre « Groupe », bouton « Retirer du groupe (continue ailleurs) »), puis reprenez avec d\'autres créneaux.';
        if (!$mem) foreach ($gs as $sl) if (slot_busy($occ, (int) $g['teacher_id'], (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, (int) $g['minutes']), null, (int) $g['id'])) $blocks[] = JOURS[(int) $sl['jour']] . ' ' . hm((int) $sl['debut']) . ' : ' . $g['tn'] . ' a pris un autre élève sur ce créneau.';
        return ['group' => $g, 'tid' => (int) $g['teacher_id'], 'slots' => $gs, 'minutes' => (int) $g['minutes'], 'blocks' => $blocks, 'warnings' => []];
    }
    $tid = $tid ?: (int) $e['teacher_id'];
    $slots = $slots ?? (json_decode($sch['slots'] ?? '[]', true) ?: []);
    $minutes = $minutes ?: (int) ($sch['minutes'] ?? 60);
    $t = teachers_full()[$tid] ?? null;
    $blocks = $warn = [];
    if (!$slots) $blocks[] = 'Indiquez au moins un jour et une heure de cours.';
    if ($ov = slots_overlap($slots, $minutes)) $blocks[] = $ov;
    foreach ($slots as $sl) {
        if (slot_busy($occ, $tid, (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, $minutes), $eid)) $blocks[] = JOURS[(int) $sl['jour']] . ' ' . hm((int) $sl['debut']) . ' : ' . ($t['name'] ?? 'l\'enseignante') . ' a déjà un élève sur ce créneau.';
        elseif ($t && !in_dispo($t, (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, $minutes))) $warn[] = JOURS[(int) $sl['jour']] . ' ' . hm((int) $sl['debut']) . ' est hors des disponibilités de ' . $t['name'] . '.';
    }
    return ['group' => null, 'tid' => $tid, 'slots' => $slots, 'minutes' => $minutes, 'blocks' => $blocks, 'warnings' => $warn];
}
/** Créneaux encore libres d'une enseignante dans ses disponibilités (pour proposer une alternative à la reprise). */
function free_slots_for(int $tid, int $minutes, ?int $exceptEnr = null, int $limit = 10): array
{
    $t = teachers_full()[$tid] ?? null;
    if (!$t) return [];
    $occ = occupied_slots();
    $out = [];
    foreach ($t['dispo'] as $j => $ranges) foreach ($ranges as [$a, $b]) {
        $perDay = 0;
        for ($m = $a; $m + $minutes <= $b && $perDay < 3; $m += 30) {
            if (slot_busy($occ, $tid, (int) $j, $m, $minutes, $exceptEnr)) continue;
            $out[] = ['jour' => (int) $j, 'debut' => $m];
            $perDay++;
            $m += $minutes - 30;   // propositions espacées d'une séance
        }
    }
    usort($out, fn($x, $y) => [$x['jour'], $x['debut']] <=> [$y['jour'], $y['debut']]);
    return array_slice($out, 0, $limit);
}
/** Reprend une inscription en pause à partir de $from : vérifie le créneau, puis recrée exactement les séances restantes. */
function resume_enrollment(int $eid, string $from, ?int $tid = null, ?array $slots = null, ?int $minutes = null): array
{
    $e = row('SELECT e.*, st.name sn FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    if ($e['status'] !== 'Suspendue') throw new RuntimeException("Cette inscription n'est pas en pause.");
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) throw new RuntimeException('Date de reprise invalide.');
    if ($from < resume_min_date($e)) throw new RuntimeException('La date de reprise peut remonter au plus à ' . RESUME_BACK_DAYS . ' jours, et pas avant le début de la pause (au plus tôt le ' . fd(resume_min_date($e)) . ').');
    $plan = resume_plan($eid, $tid, $slots, $minutes);
    if ($plan['blocks']) throw new RuntimeException(implode(' ', $plan['blocks']));
    for ($m = substr($from, 0, 7); $from < today() && $m <= substr(add_days(today(), -1), 0, 7); $m = date('Y-m', strtotime($m . '-01 +1 month')))
        if (payroll_closed($m, $plan['tid'])) throw new RuntimeException('Le mois ' . $m . ' est clôturé pour les salaires de ' . teacher_name($plan['tid']) . ' : rouvrez-le d\'abord dans Salaires, ou choisissez une date de reprise après ce mois.');
    $schs = rows('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id', [$eid]);
    return tx(function () use ($e, $eid, $from, $plan, $schs) {
        $oldTid = (int) $e['teacher_id'];
        update('enrollments', $eid, ['status' => 'Active', 'teacher_id' => $plan['tid'], 'pause_reason' => null, 'pause_until' => null, 'paused_on' => null]);
        q('DELETE FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ?', [$eid, ST_PREVUE, $from]);
        // reprise rétroactive : les séances annulées par la pause à partir de la date de reprise n'ont plus lieu d'être
        q('DELETE FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? AND reason LIKE ?', [$eid, ST_ANNULEE, $from, 'Pause :%']);
        $n = 0;
        foreach ($schs as $s) q('UPDATE schedules SET slots = ?, minutes = ?, teacher_id = ? WHERE id = ?', [json_encode($plan['slots']), $plan['minutes'], $plan['tid'], $s['id']]);
        foreach ($schs as $s) {
            $last = last_session_date($eid);
            $n += generate_sessions((int) $s['id'], max($from, $last && $last >= $from ? add_days($last, 1) : $from));
        }
        $tw = resolve_trial_conflicts($eid);
        $rest = remaining_hours($eid);
        audit('inscription_reprise', $e['code'] . ' à partir du ' . fd($from) . ' · ' . slots_text($plan['slots']) . ($plan['tid'] !== $oldTid ? ' · enseignante : ' . teacher_name($oldTid) . ' → ' . teacher_name($plan['tid']) : ''));
        $first = (string) val('SELECT MIN(date) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ?', [$eid, ST_PREVUE, $from]);
        $pastN = (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? AND date < ?', [$eid, ST_PREVUE, $from, today()]);
        notify('enseignant', $plan['tid'], ($plan['tid'] !== $oldTid ? 'Nouvel élève : ' : 'Reprise : ') . $e['sn'], $e['sn'] . ($first && $first < today() ? ' a repris le ' : ' reprend ') . ($first ? 'le ' . fd($first) : 'à partir du ' . fd($from)) . ' : ' . slots_text($plan['slots']) . '. Les séances sont dans votre planning.'
            . ($pastN ? " Pensez à pointer $pastN séance(s) déjà passée(s)." : ''), url($pastN ? 'prof/calendrier' : 'prof/eleves'), 'reprise-' . $eid);
        if ($plan['tid'] !== $oldTid && $oldTid) notify('enseignant', $oldTid, 'Élève confié à une autre enseignante : ' . $e['sn'], $e['sn'] . ' reprend ses cours avec une autre enseignante : il (elle) n\'est plus dans votre planning.', url('prof/eleves'), 'reprise-old-' . $eid);
        $out = [$e['sn'] . ' reprend' . ($first ? ' le ' . fd($first) : ' à partir du ' . fd($from)) . ($plan['group'] ? ' dans le groupe ' . $plan['group']['code'] : '') . ' : ' . slots_text($plan['slots']) . " avec " . teacher_name($plan['tid']) . '.',
            $n ? "$n séance(s) recréée(s) au planning (il reste " . hrs($rest) . ' sur le forfait).' : 'Aucune séance recréée : le forfait est épuisé. Créez un nouveau forfait avec « Renouveler ».'];
        if ($pastN) $out[] = "$pastN séance(s) déjà passée(s) depuis le " . fd($from) . ' : ' . teacher_name($plan['tid']) . ' doit les pointer (Faite ou absence) ; elle en est prévenue.';
        return array_merge($out, $plan['warnings'], $tw);
    });
}
/** Jours en arrière autorisés pour une reprise enregistrée après coup (l'élève a déjà repris). */
const RESUME_BACK_DAYS = 30;
/** Date de reprise la plus ancienne acceptée : 30 jours en arrière, jamais avant le début de la pause. */
function resume_min_date(array $e): string
{
    return max(add_days(today(), -RESUME_BACK_DAYS), (string) ($e['paused_on'] ?: today()));
}
function msg_pause(int $eid): string
{
    $e = row('SELECT e.*, s.name sn, f.parent_name, c.name cn FROM enrollments e JOIN students s ON s.id = e.student_id JOIN families f ON f.id = s.family_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) return '';
    return tpl('pause', ['prenom' => first_name(['parent_name' => $e['parent_name'], 'name' => $e['sn']]), 'eleve' => $e['sn'], 'formation' => enr_title($e),
        'jusqua' => $e['pause_until'] ? ' jusqu\'au ' . lc_first(date_longue($e['pause_until'])) : '', 'reste' => hrs(remaining_hours($eid))]);
}
function msg_reprise(int $eid): string
{
    $e = row('SELECT e.*, s.name sn, f.phone, f.parent_name, t.name tn, c.name cn FROM enrollments e JOIN students s ON s.id = e.student_id JOIN families f ON f.id = s.family_id
        JOIN teachers t ON t.id = e.teacher_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) return '';
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $off = offset_vs_alger(tz_from_tel((string) $e['phone']));
    $liste = implode("\n", array_map(fn($sl) => '- ' . JOURS[(int) $sl['jour']] . ' à ' . hfr((int) $sl['debut'] + $off) . slot_note($sl) . ($off ? ' chez vous (' . hfr((int) $sl['debut']) . " heure d'Alger)" : ''), json_decode($sch['slots'] ?? '[]', true) ?: []));
    $first = row('SELECT date FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? ORDER BY date, start_min LIMIT 1', [$eid, ST_PREVUE, today()]);
    $title = teacher_title((int) $e['teacher_id']);
    $link = zoom_link_for($eid);
    return tpl('reprise', ['prenom' => first_name(['parent_name' => $e['parent_name'], 'name' => $e['sn']]), 'eleve' => $e['sn'], 'eleve_prenom' => explode(' ', trim($e['sn']))[0], 'formation' => enr_title($e),
        'la_titre' => (title_is_male($title) ? 'le ' : 'la ') . $title, 'enseignant_prenom' => explode(' ', trim($e['tn']))[0],
        'date' => $first ? lc_first(date_longue($first['date'])) : 'la prochaine séance', 'creneaux_liste' => $liste ?: '- à préciser', 'reste' => hrs(remaining_hours($eid)),
        'lien' => meeting_line($link)]);
}
/** Message à l'enseignante quand son élève revient de pause (si l'enseignante change à la reprise, on envoie plutôt la fiche d'affectation). */
const END_REASONS = ['Forfait non renouvelé', 'Arrêt demandé par la famille', 'Changement d\'enseignante', 'Objectif atteint', 'Autre'];
/** Contexte commun des messages à l'enseignante d'une inscription. */
function enr_teacher_ctx(int $eid): ?array
{
    $e = row('SELECT e.*, s.name sn, t.name tn, t.phone tphone, c.name cn FROM enrollments e JOIN students s ON s.id = e.student_id JOIN teachers t ON t.id = e.teacher_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) return null;
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $title = teacher_title((int) $e['teacher_id']);
    $e['vars'] = ['titre' => $title, 'enseignant_prenom' => explode(' ', trim($e['tn']))[0], 'eleve' => $e['sn'], 'formation' => enr_title($e),
        'creneaux' => slots_text(json_decode($sch['slots'] ?? '[]', true) ?: []) ?: 'à préciser', 'barak' => msg_barak(title_is_male($title))];
    return $e;
}
function msg_fin_enseignante(int $eid): string
{
    $e = enr_teacher_ctx($eid);
    if (!$e) return '';
    $g = $e['group_id'] ? group_row((int) $e['group_id']) : null;
    return tpl('fin_enseignante', $e['vars'] + ['date' => lc_first(date_longue((string) ($e['ended_on'] ?: today()))),
        'groupe' => $g ? "\n👥 " . $e['sn'] . ' quitte le groupe ' . $g['code'] . ' : les séances des autres élèves ne changent pas.' : '']);
}
function msg_pause_enseignante(int $eid): string
{
    $e = enr_teacher_ctx($eid);
    if (!$e) return '';
    return tpl('pause_enseignante', $e['vars'] + ['date' => lc_first(date_longue((string) ($e['paused_on'] ?: today()))), 'jusqua' => $e['pause_until'] ? ', reprise prévue le ' . lc_first(date_longue($e['pause_until'])) : '']);
}
/** Termine une inscription : motif obligatoire, séances à venir annulées, enseignante prévenue (sans le motif). */
function end_enrollment(int $eid, string $reason, string $note = '', ?string $from = null): string
{
    $e = row('SELECT e.*, st.name sn FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    if ($e['status'] === 'Terminée') throw new RuntimeException('Cette inscription est déjà terminée.');
    if (!in_array($reason, END_REASONS, true)) throw new RuntimeException('Choisissez le motif de la fin des cours.');
    $why = $reason . (trim($note) !== '' ? ' : ' . trim($note) : '');
    $from = $from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : today();   // date d'arrêt : les séances prévues à partir de ce jour sont annulées
    if ($from < add_days(today(), -30)) throw new RuntimeException("La date d'arrêt ne peut pas remonter à plus de 30 jours.");
    if ($from > add_days(today(), 90)) throw new RuntimeException("La date d'arrêt ne peut pas dépasser 90 jours.");
    return tx(function () use ($e, $eid, $why, $from) {
        $rest = remaining_hours($eid);
        update('enrollments', $eid, ['status' => 'Terminée', 'end_reason' => mb_substr($why, 0, 60), 'ended_on' => $from]);
        $n = q('UPDATE sessions SET status = ?, reason = ?, marked_at = ?, marked_by = ? WHERE enrollment_id = ? AND status = ? AND date >= ?', [ST_ANNULEE, 'Fin des cours', now_utc(), 'administration', $eid, ST_PREVUE, $from])->rowCount();
        audit('inscription_fin', $e['code'] . ' · ' . $why . ' · reste ' . hrs($rest));
        $g = $e['group_id'] ? group_row((int) $e['group_id']) : null;
        notify('enseignant', (int) $e['teacher_id'], 'Fin des cours : ' . $e['sn'], 'Les cours de ' . $e['sn'] . ' s\'arrêtent ' . ($from === today() ? 'à partir d\'aujourd\'hui' : 'à partir du ' . fd($from)) . ($g ? ' (il ou elle quitte le groupe ' . $g['code'] . ', les autres élèves continuent)' : '') . '. ' . $n . ' séance(s) retirée(s) de votre planning.', url('prof/eleves'), 'fin-' . $eid);
        return $e['sn'] . ' : inscription terminée (' . $why . ') à partir du ' . fd($from) . ', ' . $n . ' séance(s) à venir annulée(s), enseignante prévenue.' . ($rest > 0.01 ? ' Attention : il restait ' . hrs($rest) . ' sur le forfait (remboursement ou avoir à décider).' : '');
    });
}
function msg_reprise_enseignante(int $eid): string
{
    $e = row('SELECT e.*, s.name sn, t.name tn, c.name cn FROM enrollments e JOIN students s ON s.id = e.student_id JOIN teachers t ON t.id = e.teacher_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) return '';
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $liste = implode("\n", array_map(fn($sl) => '- ' . JOURS[(int) $sl['jour']] . ' à ' . hfr((int) $sl['debut']) . slot_note($sl), json_decode($sch['slots'] ?? '[]', true) ?: []));
    $first = row('SELECT date FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? ORDER BY date, start_min LIMIT 1', [$eid, ST_PREVUE, today()]);
    $title = teacher_title((int) $e['teacher_id']);
    $male = title_is_male($title);
    return tpl('reprise_enseignante', ['titre' => $title, 'enseignant_prenom' => explode(' ', trim($e['tn']))[0], 'eleve' => $e['sn'], 'formation' => enr_title($e),
        'date' => $first ? lc_first(date_longue($first['date'])) : 'la prochaine séance', 'creneaux_liste' => $liste ?: '- à préciser', 'reste' => hrs(remaining_hours($eid)),
        'barak' => msg_barak((bool) $male)]);
}

/* ---------- reliquat, impayés et régularisation ---------- */
/** Reliquat des forfaits d'une inscription (minutes payées mais non programmées, après des séances raccourcies) : retiré d'eux, il est renvoyé pour le nouveau forfait. */
function carry_leftover(int $eid): int
{
    $carry = 0;
    foreach (rows('SELECT * FROM packages WHERE enrollment_id = ? ORDER BY id', [$eid]) as $p) {
        if (($p['kind'] ?? '') === 'regularisation') continue;
        $left = package_capacity_min($p) - (int) round(package_planned((int) $p['id']) * 60);
        if ($left <= 0) continue;
        q('UPDATE packages SET carry_out_min = ? WHERE id = ?', [(int) ($p['carry_out_min'] ?? 0) + $left, $p['id']]);
        $carry += $left;
    }
    return $carry;
}
/** Impayés d'une inscription : reste dû sur ses forfaits, et part des cours déjà suivis qui n'est pas payée (en euros et en heures). */
function enrollment_debt(int $eid): array
{
    $due = 0; $studied = 0; $min = 0;
    foreach (rows('SELECT * FROM packages WHERE enrollment_id = ?', [$eid]) as $p) {
        $price = (float) $p['price']; $cap = max(1, package_capacity_min($p));
        if ($price <= 0) continue;
        $paid = package_paid((int) $p['id']);
        $due += max(0, $price - $paid);
        $paidMin = min($cap, $paid / $price * $cap);
        $unpaidMin = max(0, package_consumed((int) $p['id']) * 60 - $paidMin);
        $min += $unpaidMin;
        $studied += $unpaidMin / $cap * $price;
    }
    return ['due' => round($due, 2), 'studied' => round($studied, 2), 'hours' => round($min / 60, 2)];
}
/**
 * Séances déjà faites mais jamais enregistrées ni payées (« solde négatif ») : un forfait de régularisation est créé,
 * ses séances sont pointées « Faite » aux dates données, au tarif normal, avec un solde dû. L'élève garde son créneau.
 */
function record_unpaid_sessions(int $eid, array $dates, int $minutes, string $content = ''): array
{
    $e = row('SELECT e.*, c.subject_id FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $dates = array_values(array_unique(array_filter(array_map('trim', $dates), fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d))));
    sort($dates);
    if (!$dates) throw new RuntimeException('Indiquez la date d\'au moins une séance faite.');
    if ($minutes < 5 || $minutes > 240) throw new RuntimeException('Durée de séance invalide.');
    foreach ($dates as $d) {
        if ($d > today()) throw new RuntimeException('Le ' . fd($d) . ' est dans le futur : seules les séances déjà faites se régularisent.');
        if (payroll_closed(substr($d, 0, 7), (int) $e['teacher_id'])) throw new RuntimeException('Le mois de ' . MOIS[(int) substr($d, 5, 2) - 1] . ' est clôturé pour les salaires : rouvrez-le d\'abord.');
        if (val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND date = ? AND status IN (?, ?)', [$eid, $d, ST_FAITE, ST_ABSENT])) throw new RuntimeException('Une séance est déjà enregistrée le ' . fd($d) . ' pour cette inscription.');
    }
    $slots = json_decode($sch['slots'] ?? '[]', true) ?: [];
    $startOf = function (string $d) use ($slots) { foreach ($slots as $sl) if ((int) $sl['jour'] === wd($d)) return (int) $sl['debut']; return (int) ($slots[0]['debut'] ?? 18 * 60); };
    $hours = round(count($dates) * $minutes / 60, 2);
    $price = round(price_for((int) $e['subject_id'], $e['type']) * $hours, 2);
    return tx(function () use ($e, $eid, $dates, $minutes, $content, $hours, $price, $slots, $startOf) {
        [$pid, $pcode] = insert_coded('packages', 'FOR', ['enrollment_id' => $eid, 'hours' => $hours, 'minutes' => $minutes, 'start_date' => $dates[0], 'discount' => 0,
            'price' => $price, 'price_note' => 'Régularisation : séances faites non payées', 'status' => 'Actif', 'created_at' => now_utc(), 'kind' => 'regularisation']);
        [$sid] = insert_coded('schedules', 'PRO', ['package_id' => $pid, 'enrollment_id' => $eid, 'teacher_id' => $e['teacher_id'], 'slots' => json_encode($slots), 'minutes' => $minutes]);
        foreach ($dates as $d) insert_coded('sessions', 'SE', ['schedule_id' => $sid, 'package_id' => $pid, 'enrollment_id' => $eid, 'student_id' => $e['student_id'], 'teacher_id' => $e['teacher_id'],
            'subject_id' => $e['subject_id'], 'date' => $d, 'start_min' => $startOf($d), 'minutes' => $minutes, 'actual_min' => $minutes, 'status' => ST_FAITE, 'marked_at' => now_utc(), 'marked_by' => 'administration',
            'report_content' => trim($content) ?: 'Séance faite avant son enregistrement (régularisation).'], 5);
        audit('regularisation', $e['code'] . " $pcode : " . count($dates) . ' séance(s) faite(s) non payée(s), ' . money($price));
        return ["Forfait de régularisation $pcode : " . count($dates) . ' séance(s) de ' . $minutes . ' min (' . hrs($hours) . ') = ' . money($price) . ' à régler.',
            'Les séances sont pointées « Faite » et comptent dans la paie de l\'enseignante. Le créneau de l\'élève est conservé.'];
    });
}
function msg_relance(int $eid): string
{
    $e = row('SELECT e.*, s.name sn, f.parent_name, c.name cn FROM enrollments e JOIN students s ON s.id = e.student_id JOIN families f ON f.id = s.family_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$eid]);
    if (!$e) return '';
    $d = enrollment_debt($eid);
    if ($d['due'] <= 0.01) return '';
    $n = (int) val("SELECT COUNT(*) FROM sessions s JOIN packages p ON p.id = s.package_id WHERE s.enrollment_id = ? AND p.kind = 'regularisation'", [$eid]);
    $detail = $d['studied'] > 0.01 ? hrs($d['hours']) . ' de cours déjà suivies et non réglées' . ($n ? " (dont $n séance(s) faite(s) avant leur enregistrement)" : '') : 'Forfait en cours, pas encore entièrement réglé';
    return tpl('relance_paiement', ['prenom' => first_name(['parent_name' => $e['parent_name'], 'name' => $e['sn']]), 'eleve' => $e['sn'], 'formation' => enr_title($e),
        'detail' => $detail, 'montant' => money($d['due']), 'paiement' => setting('coordonnees_paiement', '')]);
}
/** Paiements par virement enregistrés sans justificatif : un motif est demandé (rien n'est bloqué, mais rien ne passe inaperçu). */
function needs_proof_reason(string $method, float $amount, bool $hasProof): bool
{
    return $amount > 0 && !$hasProof && in_array($method, modes_a_justificatif(), true);
}
/** Lit la case « Valider sans justificatif » et son motif ; exige le motif pour un paiement à distance sans justificatif. */
function proof_reason_from_post(string $method, float $amount, bool $alreadyHasProof): ?string
{
    $uploaded = isset($_FILES['proof']) && ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if (!needs_proof_reason($method, $amount, $uploaded || $alreadyHasProof)) return null;
    $why = mb_substr(trim((string) ($_POST['no_proof_reason'] ?? '')), 0, 255);
    if (empty($_POST['no_proof']) || $why === '') throw new RuntimeException("Paiement par $method sans justificatif : joignez le justificatif, ou cochez « Valider sans justificatif » et indiquez un motif (ex. : reçu par WhatsApp).");
    return $why;
}
/** Note le motif sur les paiements créés depuis $beforeId qui n'ont pas de justificatif. */
function tag_no_proof(int $beforeId, ?string $why): void
{
    if ($why === null) return;
    q('UPDATE payments SET no_proof_reason = ? WHERE id > ? AND proof_path IS NULL', [$why, $beforeId]);
    audit('paiement_sans_justificatif', $why);
}

/** Pour chaque enseignante active : est-elle proposable pour cette demande, et sinon pourquoi (formation, critère, maximum, disponibilités). */
function teacher_exclusions(array $r): array
{
    $course = $r['course_id'] ? (courses()[(int) $r['course_id']] ?? null) : null;
    if (!$course) return [];
    $min = max(15, (int) ($r['minutes'] ?: 60));
    $n = max(1, (int) ($r['sessions_week'] ?: 1));
    $ranges = parse_ranges($r['wish_ranges'] ?? null);
    $days = $r['days'] !== null && $r['days'] !== '' ? array_map('intval', explode(',', (string) $r['days'])) : [];
    $topics = request_topics($r);
    $occ = occupied_slots();
    $out = [];
    foreach (teachers_full(true) as $t) {
        $why = '';
        if ($miss = array_diff($topics ?: [(int) $course['id']], $t['course_ids'])) $why = 'ne propose pas « ' . implode(' », « ', array_map(fn($id) => courses()[$id]['name'] ?? "#$id", $miss)) . ' » (à cocher sur sa fiche)';
        if (!$why) foreach ([['audiences_a', $r['audience'], 'public'], ['levels_a', $r['level'], 'niveau'], ['types_a', $r['type'], 'type de cours'], ['genders_a', $r['gender'], 'genre de l\'élève']] as [$k, $v, $lbl])
            if ($v && $t[$k] && !in_array($v, $t[$k], true)) { $why = "$lbl « $v » non accepté sur sa fiche (" . implode(', ', $t[$k]) . ')'; break; }
        if (!$why && $t['max_students'] && $t['students'] >= (int) $t['max_students']) $why = 'nombre maximum d\'élèves atteint (' . $t['students'] . '/' . (int) $t['max_students'] . ')';
        $note = '';
        if (!$why) {
            $dispoTxt = [];
            $freeDays = []; $inWish = false;
            for ($j = 0; $j < 7; $j++) foreach ($t['dispo'][$j] ?? [] as [$a, $b]) {
                $dispoTxt[] = J3[$j] . ' ' . hm($a) . '–' . hm($b);
                for ($m = $a; $m + $min <= $b; $m += 30) {
                    if (slot_busy($occ, $t['id'], $j, $m, $min)) continue;
                    $freeDays[$j] = true;
                    if ((!$days || in_array($j, $days, true)) && (!$ranges || day_penalty($j, $m, $min, $ranges) === 0)) $inWish = true;
                }
            }
            if (!$dispoTxt) $why = 'aucune disponibilité saisie';
            elseif (!$freeDays) $why = "aucune plage libre de $min min (disponibilités : " . implode(', ', $dispoTxt) . ', déjà occupées ou trop courtes)';
            elseif (count($freeDays) < $n) $why = 'seulement ' . count($freeDays) . " jour(s) libre(s) pour $n séances par semaine";
            elseif (!$inWish) $note = 'libre, mais pas dans les jours et heures souhaités : proposée sur d\'autres horaires';
        }
        $out[] = ['name' => $t['name'], 'ok' => $why === '', 'why' => $why ?: ($note ?: 'compatible')];
    }
    usort($out, fn($a, $b) => [$b['ok'], $a['name']] <=> [$a['ok'], $b['name']]);
    return $out;
}

/* ---------- absences et congés ---------- */
const ABS_ENS = 'enseignante', ABS_ELEVE = 'eleve', ABS_FERM = 'fermeture';
const ABS_MOTIFS = ['Maladie', 'Congé', 'Voyage', 'Raisons familiales', 'Examens', 'Autre'];
/** Le jour $d est-il bloqué pour cette enseignante / cette inscription (absence, congé, fermeture) ? */
function date_blocked(int $tid, int $eid, string $d): bool
{
    static $cache = null;
    $ver = $GLOBALS['absences_ver'] ?? 0;
    if ($cache === null || $cache['v'] !== $ver) $cache = ['v' => $ver, 'rows' => rows('SELECT * FROM absences')];
    foreach ($cache['rows'] as $a) {
        if ($d < $a['start_date'] || $d > $a['end_date']) continue;
        if ($a['kind'] === ABS_FERM || ($a['kind'] === ABS_ENS && (int) $a['teacher_id'] === $tid) || ($a['kind'] === ABS_ELEVE && (int) $a['enrollment_id'] === $eid)) return true;
    }
    return false;
}
function absence_check_dates(string $from, string $to): void
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) throw new RuntimeException('Indiquez les dates de début et de fin.');
    if ($to < $from) throw new RuntimeException('La date de fin doit suivre la date de début.');
    if ($from < add_days(today(), -60)) throw new RuntimeException('Date de début trop ancienne (60 jours au plus).');
}
/**
 * Enseignante absente (maladie, congé…) ou institut fermé : les séances prévues de la période sont reportées
 * (non payées, non décomptées), des séances sont ajoutées à la suite du planning, hors période.
 */
function record_absence(string $kind, ?int $tid, string $from, string $to, string $reason, string $by = 'admin'): array
{
    if (!in_array($kind, [ABS_ENS, ABS_FERM], true)) throw new RuntimeException('Type d\'absence invalide.');
    absence_check_dates($from, $to);
    if ($kind === ABS_ENS && !val('SELECT id FROM teachers WHERE id = ?', [(int) $tid])) throw new RuntimeException('Choisissez l\'enseignante.');
    $reason = mb_substr(trim($reason), 0, 255) ?: ($kind === ABS_FERM ? 'Fermeture' : 'Absence');
    return tx(function () use ($kind, $tid, $from, $to, $reason, $by) {
        $GLOBALS['absences_ver'] = ($GLOBALS['absences_ver'] ?? 0) + 1;
        $aid = insert('absences', ['kind' => $kind, 'teacher_id' => $kind === ABS_ENS ? $tid : null, 'start_date' => $from, 'end_date' => $to, 'reason' => $reason,
            'declared_by' => $by, 'declared_at' => now_utc(), 'created_at' => now_utc()]);
        $where = $kind === ABS_ENS ? 'teacher_id = ? AND ' : '';
        $ss = rows("SELECT * FROM sessions WHERE {$where}status = ? AND date BETWEEN ? AND ?", array_merge($kind === ABS_ENS ? [$tid] : [], [ST_PREVUE, $from, $to]));
        $label = ($kind === ABS_ENS ? 'Absence de l\'enseignante' : 'Fermeture de l\'institut') . " : $reason";
        $pkgs = [];
        foreach ($ss as $x) {
            q('UPDATE sessions SET status = ?, reason = ?, absence_id = ?, marked_at = ?, marked_by = ? WHERE id = ?', [ST_ANNULEE, mb_substr($label, 0, 255), $aid, now_utc(), 'administration', $x['id']]);
            $pkgs[(int) $x['package_id']] = true;
        }
        foreach (array_keys($pkgs) as $pid) rebalance_package($pid);
        $enr = array_values(array_unique(array_map(fn($x) => (int) $x['enrollment_id'], $ss)));
        audit('absence_' . $kind, ($kind === ABS_ENS ? teacher_name((int) $tid) . ' · ' : '') . fd($from) . ' → ' . fd($to) . " · $reason · " . count($ss) . ' séance(s) reportée(s)');
        $days = (int) ((strtotime($to) - strtotime($from)) / 86400) + 1;
        // notification aux familles concernées (enseignante absente, institut fermé)
        $sts = array_values(array_unique(array_map(fn($x) => (int) $x['student_id'], $ss)));
        $dts = $from === $to ? 'le ' . fd($from) : 'du ' . fd($from) . ' au ' . fd($to);
        notify_students_families($sts, $kind === ABS_FERM ? 'Institut fermé ' . $dts : 'Cours reporté', $kind === ABS_FERM ? 'Les séances de cette période sont reportées en fin de forfait.' : 'L\'enseignante est absente ' . $dts . ' : la séance est reportée en fin de forfait, sans être décomptée.', 'index.php?p=famille/seances', 'abs' . $aid);
        return ['id' => $aid, 'sessions' => count($ss), 'enrollments' => $enr, 'long' => $kind === ABS_ENS && $days >= (int) setting('seuil_absence_longue', '14'), 'days' => $days];
    });
}
/**
 * Congé ou absence d'un élève : prévenu au moins N heures avant (réglage « délai de prévenance »), la séance est reportée
 * (absence justifiée, ni payée ni décomptée) ; sinon elle compte comme une absence non justifiée (décomptée et payée).
 */
function record_student_leave(int $eid, string $from, string $to, string $reason, string $by = 'admin', ?string $noticeAt = null): array
{
    $e = row('SELECT e.*, st.name sn FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]);
    if (!$e || !in_array($e['status'], ['Active'], true)) throw new RuntimeException('Inscription active introuvable.');
    absence_check_dates($from, $to);
    if ($from < today() && $by === 'famille') throw new RuntimeException('Une absence se signale à l\'avance : la date de début est passée.');
    $reason = mb_substr(trim($reason), 0, 255) ?: 'Absence';
    $delay = max(0, (int) setting('delai_conge_eleve', '48'));
    $notice = strtotime(($noticeAt ?: date('Y-m-d H:i:s')));
    return tx(function () use ($e, $eid, $from, $to, $reason, $by, $delay, $notice) {
        $GLOBALS['absences_ver'] = ($GLOBALS['absences_ver'] ?? 0) + 1;
        $aid = insert('absences', ['kind' => ABS_ELEVE, 'enrollment_id' => $eid, 'start_date' => $from, 'end_date' => $to, 'reason' => $reason, 'declared_by' => $by, 'declared_at' => now_utc(), 'created_at' => now_utc()]);
        $rep = $abs = 0; $pkgs = []; $tids = [];
        foreach (rows('SELECT * FROM sessions WHERE enrollment_id = ? AND status = ? AND date BETWEEN ? AND ?', [$eid, ST_PREVUE, $from, $to]) as $x) {
            $tids[(int) $x['teacher_id']] = $x['date'];
            $start = strtotime($x['date'] . ' ' . hm((int) $x['start_min']) . ':00');
            $inTime = ($start - $notice) >= $delay * 3600;
            if ($x['date'] < today() || !$inTime) {
                if (payroll_closed(substr($x['date'], 0, 7), (int) $x['teacher_id'])) continue;
                q('UPDATE sessions SET status = ?, reason = ?, absence_id = ?, marked_at = ?, marked_by = ? WHERE id = ?', [ST_ABSENT, mb_substr("Absence signalée trop tard ($reason)", 0, 255), $aid, now_utc(), $by === 'famille' ? 'famille' : 'administration', $x['id']]);
                $abs++;
            } else {
                q('UPDATE sessions SET status = ?, reason = ?, absence_id = ?, marked_at = ?, marked_by = ? WHERE id = ?', [ST_JUSTIF, mb_substr("Congé de l'élève : $reason", 0, 255), $aid, now_utc(), $by === 'famille' ? 'famille' : 'administration', $x['id']]);
                $rep++;
            }
            $pkgs[(int) $x['package_id']] = true;
        }
        foreach (array_keys($pkgs) as $pid) rebalance_package($pid);
        audit('conge_eleve', $e['code'] . ' · ' . fd($from) . ' → ' . fd($to) . " · $reason · $rep reportée(s), $abs comptée(s) absente(s) · signalé par $by");
        // l'enseignante de chaque séance touchée est prévenue (sans avoir à décider)
        foreach ($tids as $tid => $_d) notify('enseignant', (int) $tid, 'Absence d\'un élève : ' . $e['sn'], fd($from) . ($from !== $to ? ' au ' . fd($to) : '') . ' · ' . $reason . ' · séance(s) reportée(s) ou comptée(s) absente(s). Détail dans votre calendrier.', 'index.php?p=prof/calendrier', 'abseleve' . $eid . '-' . $from);
        $msg = $e['sn'] . ' absent(e) du ' . fd($from) . ' au ' . fd($to) . ' : ';
        $msg .= $rep || $abs ? ($rep ? "$rep séance(s) reportée(s) en fin de forfait" : '') . ($rep && $abs ? ', ' : '') . ($abs ? "$abs séance(s) comptée(s) comme absence (prévenu moins de $delay h avant)" : '') . '.' : 'aucune séance prévue pendant cette période.';
        return ['id' => $aid, 'reported' => $rep, 'absent' => $abs, 'message' => $msg];
    });
}
/** Annule une absence : les séances encore à venir qu'elle avait reportées redeviennent prévues, les séances ajoutées en trop sont retirées. */
function delete_absence(int $aid): string
{
    $a = row('SELECT * FROM absences WHERE id = ?', [$aid]);
    if (!$a) throw new RuntimeException('Absence introuvable.');
    return tx(function () use ($a, $aid) {
        $ss = rows('SELECT * FROM sessions WHERE absence_id = ? AND date >= ?', [$aid, today()]);
        q('DELETE FROM absences WHERE id = ?', [$aid]);
        $GLOBALS['absences_ver'] = ($GLOBALS['absences_ver'] ?? 0) + 1;
        $pkgs = [];
        foreach ($ss as $x) { q('UPDATE sessions SET status = ?, reason = NULL, absence_id = NULL, marked_at = NULL, marked_by = NULL WHERE id = ?', [ST_PREVUE, $x['id']]); $pkgs[(int) $x['package_id']] = true; }
        foreach (array_keys($pkgs) as $pid) rebalance_package($pid);
        audit('absence_annulee', $a['kind'] . ' · ' . fd($a['start_date']) . ' → ' . fd($a['end_date']));
        return 'Absence annulée : ' . count($ss) . ' séance(s) à venir remise(s) au planning.';
    });
}
/** Messages aux familles pour une absence d'enseignante ou une fermeture (une par inscription touchée). */
function absence_messages(int $aid): array
{
    $a = row('SELECT * FROM absences WHERE id = ?', [$aid]);
    if (!$a || $a['kind'] === ABS_ELEVE) return [];
    $out = [];
    $per = 'du ' . lc_first(date_longue($a['start_date'])) . ' au ' . lc_first(date_longue($a['end_date']));
    if ($a['start_date'] === $a['end_date']) $per = 'le ' . lc_first(date_longue($a['start_date']));
    foreach (rows('SELECT s.enrollment_id, GROUP_CONCAT(s.date) ds FROM sessions s WHERE s.absence_id = ? GROUP BY s.enrollment_id', [$aid]) as $g) {
        $e = row('SELECT e.*, st.name sn, f.parent_name, f.phone, t.name tn, c.name cn FROM enrollments e JOIN students st ON st.id = e.student_id JOIN families f ON f.id = st.family_id JOIN teachers t ON t.id = e.teacher_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [$g['enrollment_id']]);
        if (!$e) continue;
        $dates = explode(',', (string) $g['ds']); sort($dates);
        $title = teacher_title((int) $e['teacher_id']);
        $txt = tpl($a['kind'] === ABS_ENS ? 'absence_enseignante' : 'fermeture_institut', ['prenom' => first_name(['parent_name' => $e['parent_name'], 'name' => $e['sn']]), 'eleve' => $e['sn'], 'formation' => enr_title($e),
            'la_titre' => (title_is_male($title) ? 'Le ' : 'La ') . $title, 'enseignant_prenom' => explode(' ', trim($e['tn']))[0], 'periode' => $per, 'motif' => mb_strtolower($a['reason']),
            'seances' => implode("\n", array_map(fn($d) => '- ' . date_longue($d), $dates))]);
        if ($a['kind'] === ABS_ENS && title_is_male($title)) $txt = str_replace(' sera absente ', ' sera absent ', $txt);
        $out[] = ['eid' => (int) $e['id'], 'name' => $e['sn'], 'phone' => $e['phone'], 'text' => $txt];
    }
    return $out;
}

/* ---------- supports de cours ---------- */
const SUPPORT_MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a',
    'audio/ogg' => 'ogg', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx'];
/**
 * Ajoute un support : bibliothèque d'une formation (administration ; vue par les enseignantes de la formation et l'administration),
 * ou support pour un élève / un groupe (enseignante de l'élève ou administration ; vu aussi par la famille).
 */
function add_support(array $d, string $role, int $authorId): string
{
    $scope = (string) ($d['scope'] ?? '');
    $title = mb_substr(trim((string) ($d['title'] ?? '')), 0, 255);
    $url = trim((string) ($d['url'] ?? ''));
    if ($title === '') throw new RuntimeException('Donnez un titre au support (ex. : « Livre Al-Qaida An-Nouraniya », « Résumé de la leçon 3 »).');
    if ($url !== '' && !preg_match('#^https?://[^\s]+$#i', $url)) throw new RuntimeException('Le lien doit commencer par https://');
    $row = ['scope' => $scope, 'title' => $title, 'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 500) ?: null, 'url' => $url ?: null, 'author_role' => $role, 'author_id' => $authorId, 'created_at' => now_utc()];
    if ($scope === 'proposition') {   // proposée par une enseignante à la bibliothèque de l'institut, validée ensuite par l'administration
        if ($role !== 'enseignant') throw new RuntimeException('Proposition réservée aux enseignantes.');
        if (!val('SELECT 1 FROM teacher_courses WHERE teacher_id = ? AND course_id = ?', [$authorId, (int) ($d['course_id'] ?? 0)])) throw new RuntimeException('Choisissez une formation que vous enseignez.');
        if (empty($d['rights'])) throw new RuntimeException('Cochez la case sur les droits : vous avez créé ce document, ou il est libre de droits.');
        $row['course_id'] = (int) $d['course_id']; $row['status'] = 'Proposé';
    } elseif ($scope === 'formation') {
        if ($role !== 'admin') throw new RuntimeException('Seule l\'administration gère la bibliothèque des formations.');
        if (!isset(courses()[(int) ($d['course_id'] ?? 0)])) throw new RuntimeException('Choisissez la formation.');
        $row['course_id'] = (int) $d['course_id'];
    } elseif ($scope === 'eleve') {
        $e = row("SELECT * FROM enrollments WHERE id = ? AND status IN ('Active', 'Suspendue')", [(int) ($d['enrollment_id'] ?? 0)]);
        if (!$e || ($role === 'enseignant' && (int) $e['teacher_id'] !== $authorId)) throw new RuntimeException('Élève introuvable.');
        $row['enrollment_id'] = (int) $e['id']; $row['course_id'] = (int) $e['course_id'];
        if ($e['group_id'] && !empty($d['for_group'])) { $row['scope'] = 'groupe'; $row['group_id'] = (int) $e['group_id']; $row['enrollment_id'] = null; }
    } else throw new RuntimeException('Type de support invalide.');
    $f = $_FILES['file'] ?? null;
    if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Le fichier n\'a pas pu être envoyé (erreur ' . $f['error'] . ').');
        if ($f['size'] > 10 * 1024 * 1024) throw new RuntimeException('Fichier trop lourd (10 Mo maximum). Pour un fichier plus gros, mettez-le sur Google Drive et collez le lien.');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $ext = SUPPORT_MIMES[$mime] ?? null;
        if (!$ext) throw new RuntimeException('Format accepté : PDF, image, audio (MP3, M4A, OGG, WAV), Word ou PowerPoint.');
        $dir = STORAGE . '/supports/' . date('Y-m');
        if (!is_dir($dir)) mkdir($dir, 0750, true);
        $name = date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new RuntimeException('Impossible d\'enregistrer le fichier.');
        $row += ['file_path' => date('Y-m') . '/' . $name, 'mime' => $mime, 'size' => (int) $f['size']];
    }
    if (empty($row['url']) && empty($row['file_path'])) throw new RuntimeException('Joignez un fichier ou collez un lien.');
    $sid = insert('supports', $row);
    audit('support_ajoute', $row['scope'] . ' · ' . $title);
    if ($row['scope'] === 'proposition') {
        notify_admins('Support proposé par ' . teacher_name($authorId), '« ' . $title . ' » pour ' . (courses()[$row['course_id']]['name'] ?? 'une formation') . ' : à valider pour la bibliothèque de l\'institut.', url('admin/parametres', ['t' => 'supports']) . '#propositions', 'sup' . $sid);
        return 'Support « ' . $title . ' » proposé à l\'institut : vous serez prévenue de la décision.';
    }
    return 'Support « ' . $title . ' » ajouté.';
}
function support_visible(array $s, array $u): bool
{
    if ($u['role'] === 'admin') return true;
    if ($u['role'] === 'enseignant') {
        if ($s['scope'] === 'proposition') return $s['author_role'] === 'enseignant' && (int) $s['author_id'] === (int) $u['id'];
        if ($s['scope'] === 'formation') return (bool) val('SELECT 1 FROM teacher_courses WHERE teacher_id = ? AND course_id = ?', [$u['id'], $s['course_id']]);
        if ($s['scope'] === 'eleve') return (bool) val('SELECT 1 FROM enrollments WHERE id = ? AND teacher_id = ?', [$s['enrollment_id'], $u['id']]);
        if ($s['scope'] === 'groupe') return (bool) val('SELECT 1 FROM class_groups WHERE id = ? AND teacher_id = ?', [$s['group_id'], $u['id']]);
    }
    if ($u['role'] === 'famille') {
        if ($s['scope'] === 'eleve') return (bool) val('SELECT 1 FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ? AND st.family_id = ?', [$s['enrollment_id'], $u['id']]);
        if ($s['scope'] === 'groupe') return (bool) val('SELECT 1 FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.group_id = ? AND st.family_id = ?', [$s['group_id'], $u['id']]);
    }
    return false;
}
function delete_support(int $id, string $role, int $uid): string
{
    $s = row('SELECT * FROM supports WHERE id = ?', [$id]);
    if (!$s || ($role !== 'admin' && !($s['author_role'] === $role && (int) $s['author_id'] === $uid))) throw new RuntimeException('Support introuvable.');
    if ($role !== 'admin' && $s['scope'] === 'formation') throw new RuntimeException('Ce support fait partie de la bibliothèque de l\'institut : seule l\'administration peut le retirer.');
    q('DELETE FROM supports WHERE id = ?', [$id]);
    if ($s['file_path']) { $full = realpath(STORAGE . '/supports/' . $s['file_path']); $base = realpath(STORAGE . '/supports'); if ($full && $base && str_starts_with($full, $base . DIRECTORY_SEPARATOR)) @unlink($full); }
    audit('support_supprime', $s['title']);
    return 'Support supprimé.';
}
/** Propose à l'institut un support déjà donné à un élève : copie du fichier, l'original reste chez l'élève. */
function propose_existing_support(int $srcId, int $tid, int $courseId, bool $rights): string
{
    $s = row("SELECT * FROM supports WHERE id = ? AND author_role = 'enseignant' AND author_id = ? AND scope IN ('eleve', 'groupe')", [$srcId, $tid]);
    if (!$s) throw new RuntimeException('Support introuvable.');
    if (!$rights) throw new RuntimeException('Cochez la case sur les droits : vous avez créé ce document, ou il est libre de droits.');
    $courseId = $courseId ?: (int) $s['course_id'];
    if (!val('SELECT 1 FROM teacher_courses WHERE teacher_id = ? AND course_id = ?', [$tid, $courseId])) throw new RuntimeException('Choisissez une formation que vous enseignez.');
    if (val("SELECT 1 FROM supports WHERE scope IN ('proposition', 'formation') AND author_id = ? AND title = ? AND course_id = ? AND (status IS NULL OR status = 'Proposé')", [$tid, $s['title'], $courseId])) throw new RuntimeException('Ce support est déjà proposé ou dans la bibliothèque.');
    $file = null;
    if ($s['file_path']) {
        $src = STORAGE . '/supports/' . $s['file_path'];
        if (!is_file($src)) throw new RuntimeException('Fichier introuvable.');
        $dir = STORAGE . '/supports/' . date('Y-m'); if (!is_dir($dir)) mkdir($dir, 0750, true);
        $name = date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . pathinfo($src, PATHINFO_EXTENSION);
        if (!copy($src, "$dir/$name")) throw new RuntimeException('Impossible de copier le fichier.');
        $file = date('Y-m') . '/' . $name;
    }
    $id = insert('supports', ['scope' => 'proposition', 'status' => 'Proposé', 'course_id' => $courseId, 'title' => $s['title'], 'note' => $s['note'], 'url' => $s['url'], 'file_path' => $file, 'mime' => $s['mime'], 'size' => $s['size'], 'author_role' => 'enseignant', 'author_id' => $tid, 'created_at' => now_utc()]);
    audit('support_propose', $s['title']);
    notify_admins('Support proposé par ' . teacher_name($tid), '« ' . $s['title'] . ' » pour ' . (courses()[$courseId]['name'] ?? 'une formation') . ' : à valider pour la bibliothèque de l\'institut.', url('admin/parametres', ['t' => 'supports']) . '#propositions', 'sup' . $id);
    return 'Support « ' . $s['title'] . ' » proposé à l\'institut : vous serez prévenue de la décision.';
}
/** Décision de l'administration sur une proposition : validé (entre dans la bibliothèque) ou refusé (motif). */
function decide_support(int $id, bool $accept, array $in): string
{
    $s = row("SELECT * FROM supports WHERE id = ? AND scope = 'proposition' AND status = 'Proposé'", [$id]);
    if (!$s) throw new RuntimeException('Proposition introuvable ou déjà traitée.');
    $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 255) ?: $s['title'];
    $course = (int) ($in['course_id'] ?? 0) ?: (int) $s['course_id'];
    if (!isset(courses()[$course])) throw new RuntimeException('Formation inconnue.');
    if ($accept) {
        update('supports', $id, ['scope' => 'formation', 'status' => null, 'title' => $title, 'note' => mb_substr(trim((string) ($in['note'] ?? $s['note'] ?? '')), 0, 500) ?: null, 'course_id' => $course, 'reviewed_at' => now_utc()]);
        audit('support_valide', $title . ' · ' . teacher_name((int) $s['author_id']));
        notify('enseignant', (int) $s['author_id'], 'Support validé ✓', '« ' . $title . ' » est ajouté à la bibliothèque de l\'institut (' . courses()[$course]['name'] . '). Merci !', url('prof/supports'), 'sup' . $id);
        return 'Support validé : il est dans la bibliothèque de « ' . courses()[$course]['name'] . ' ».';
    }
    $why = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 255);
    if ($why === '') throw new RuntimeException('Indiquez le motif du refus (il est envoyé à l\'enseignante).');
    update('supports', $id, ['status' => 'Refusé', 'review_note' => $why, 'reviewed_at' => now_utc()]);
    audit('support_refuse', $s['title'] . ' · ' . $why);
    notify('enseignant', (int) $s['author_id'], 'Support non retenu', '« ' . $s['title'] . ' » : ' . $why, url('prof/supports'), 'sup' . $id);
    return 'Proposition refusée : l\'enseignante est prévenue avec le motif.';
}
/** Supports d'un élève (les siens et ceux de son groupe). */
function enrollment_supports(int $eid): array
{
    $e = row('SELECT group_id FROM enrollments WHERE id = ?', [$eid]);
    return rows("SELECT * FROM supports WHERE (scope = 'eleve' AND enrollment_id = ?) OR (scope = 'groupe' AND group_id = ?) ORDER BY created_at DESC", [$eid, (int) ($e['group_id'] ?? 0)]);
}

/* ---------- demandes d'absence (enseignante, famille) ---------- */
const AR_ATTENTE = 'En attente', AR_OK = 'Acceptée', AR_REFUS = 'Refusée';
/** L'enseignante demande une absence (maladie, congé…) : en attente de l'accord de l'institut. */
function teacher_request_absence(int $tid, string $from, string $to, string $reason): string
{
    absence_check_dates($from, $to);
    if ($from < today()) throw new RuntimeException("La date de début est passée : prévenez directement l'institut.");
    $reason = mb_substr(trim($reason), 0, 500);
    if ($reason === '') throw new RuntimeException('Indiquez le motif (maladie, congé, raison familiale…).');
    if (val('SELECT 1 FROM absence_requests WHERE teacher_id = ? AND status = ? AND start_date <= ? AND end_date >= ?', [$tid, AR_ATTENTE, $to, $from])) throw new RuntimeException('Une demande pour ces dates est déjà en attente.');
    $proof = save_upload('proof');
    [, $code] = insert_coded('absence_requests', 'DAB', ['who' => 'enseignante', 'teacher_id' => $tid, 'start_date' => $from, 'end_date' => $to, 'reason' => $reason,
        'proof_path' => $proof[0] ?? null, 'proof_mime' => $proof[1] ?? null, 'status' => AR_ATTENTE, 'created_at' => now_utc()]);
    $n = (int) val('SELECT COUNT(*) FROM sessions WHERE teacher_id = ? AND status = ? AND date BETWEEN ? AND ?', [$tid, ST_PREVUE, $from, $to]);
    audit('absence_demandee', teacher_name($tid) . " $code " . fd($from) . ' → ' . fd($to));
    notify_admins("Demande d'absence : " . teacher_name($tid), ($from === $to ? fd($from) : fd($from) . ' → ' . fd($to)) . ' · ' . $reason, 'index.php?p=admin/absences#demandes', 'dab' . $code);
    return "Demande envoyée à l'institut ($n séance(s) concernée(s)). Vous verrez la réponse ici ; les familles seront prévenues si elle est acceptée.";
}
/** Délai entre le signalement d'une absence et la première séance concernée, en minutes (négatif : séance déjà commencée). Null si aucune séance liée. */
function absence_notice_min(?int $absenceId, string $createdUtc): ?int
{
    if (!$absenceId) return null;
    $x = row('SELECT date, start_min FROM sessions WHERE absence_id = ? ORDER BY date, start_min LIMIT 1', [$absenceId]);
    if (!$x) return null;
    $start = strtotime($x['date'] . ' ' . hm((int) $x['start_min']) . ':00');
    $made = strtotime($createdUtc . ' UTC');
    return (int) floor(($start - $made) / 60);
}
define('ABS_URGENT_MIN', 120);
/** Absence signalée trop tard AVEC un motif : crée une demande « à traiter » pour l'institut (Accepter / Refuser), même si la séance a déjà commencé. */
function auto_absence_request(int $eid, int $fid, string $from, string $to, string $reason, int $absenceId): void
{
    if (val('SELECT 1 FROM absence_requests WHERE enrollment_id = ? AND status = ? AND start_date <= ? AND end_date >= ?', [$eid, AR_ATTENTE, $to, $from])) return;
    $reason = mb_substr(trim($reason), 0, 500);
    $absenceId = $absenceId ?: null;
    [, $code] = insert_coded('absence_requests', 'DAB', ['who' => 'famille', 'enrollment_id' => $eid, 'family_id' => $fid, 'start_date' => $from, 'end_date' => $to, 'reason' => $reason,
        'status' => AR_ATTENTE, 'absence_id' => $absenceId, 'created_at' => now_utc()]);
    audit('absence_motif_demande', "$code ENR #$eid " . fd($from) . ' → ' . fd($to) . " · $reason");
    $mins = absence_notice_min($absenceId, now_utc());
    $urgent = $mins !== null && $mins < ABS_URGENT_MIN;
    notify_admins($urgent ? "URGENT : absence à $mins min du cours" : "Absence signalée trop tard avec motif", (string) val('SELECT st.name FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]) . ' · ' . fd($from) . ' · ' . $reason, 'index.php?p=admin/absences#demandes', 'dab' . $code);
}
/** La famille justifie une absence comptée (signalée trop tard, ou marquée absente) : en attente de l'accord de l'institut. */
function family_justify_absence(int $eid, int $fid, string $from, string $to, string $reason, ?int $absenceId = null, bool $needProof = false): string
{
    absence_check_dates($from, $to);
    $reason = mb_substr(trim($reason), 0, 500) ?: 'Absence justifiée';
    $proof = save_upload('proof');
    if ($needProof && !$proof && trim((string) post('justif_note', '')) === '') throw new RuntimeException('Joignez le justificatif (certificat, photo) ou expliquez la raison.');
    if (trim((string) post('justif_note', '')) !== '') $reason = mb_substr($reason . ' — ' . trim((string) post('justif_note')), 0, 500);
    [, $code] = insert_coded('absence_requests', 'DAB', ['who' => 'famille', 'enrollment_id' => $eid, 'family_id' => $fid, 'start_date' => $from, 'end_date' => $to, 'reason' => $reason,
        'proof_path' => $proof[0] ?? null, 'proof_mime' => $proof[1] ?? null, 'status' => AR_ATTENTE, 'absence_id' => $absenceId, 'created_at' => now_utc()]);
    audit('absence_justif_demandee', "$code ENR #$eid " . fd($from) . ' → ' . fd($to));
    notify_admins("Justificatif d'absence reçu", (string) val('SELECT st.name FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]) . ' · ' . fd($from) . ' · ' . $reason, 'index.php?p=admin/absences#demandes', 'dab' . $code);
    return "Justification envoyée à l'institut : si elle est acceptée, la séance sera reportée en fin de forfait au lieu d'être décomptée.";
}
/** Séances comptées absentes de cet élève sur la période (celles qu'une justification peut transformer en report). */
function justifiable_sessions(int $eid, string $from, string $to): array
{
    return rows('SELECT * FROM sessions WHERE enrollment_id = ? AND status = ? AND date BETWEEN ? AND ? ORDER BY date, start_min', [$eid, ST_ABSENT, $from, $to]);
}
/** Décision de l'institut. Acceptée : enseignante → absence enregistrée (séances reportées, messages aux familles) ; famille → séances absentes reportées. */
function decide_absence_request(int $id, bool $accept, string $note = ''): array
{
    $r = row('SELECT * FROM absence_requests WHERE id = ?', [$id]);
    if (!$r || $r['status'] !== AR_ATTENTE) throw new RuntimeException('Demande introuvable ou déjà traitée.');
    $note = mb_substr(trim($note), 0, 500);
    if (!$accept && $note === '') throw new RuntimeException('Indiquez la raison du refus : elle sera transmise.');
    $out = ['message' => '', 'absence' => null];
    if ($accept && $r['who'] === 'enseignante') {
        $res = record_absence(ABS_ENS, (int) $r['teacher_id'], $r['start_date'], $r['end_date'], mb_substr((string) $r['reason'], 0, 255), 'enseignante');
        update('absence_requests', $id, ['status' => AR_OK, 'decision_note' => $note ?: null, 'decided_at' => now_utc(), 'absence_id' => $res['id']]);
        $out = ['message' => $res['sessions'] . ' séance(s) reportée(s) en fin de forfait (non payées, non décomptées). Les messages aux familles sont prêts ci-dessous.', 'absence' => $res];
    } elseif ($accept) {
        $n = 0; $pkgs = [];
        foreach (justifiable_sessions((int) $r['enrollment_id'], $r['start_date'], $r['end_date']) as $x) {
            if (payroll_closed(substr($x['date'], 0, 7), (int) $x['teacher_id'])) continue;
            q('UPDATE sessions SET status = ?, reason = ?, marked_at = ?, marked_by = ? WHERE id = ?', [ST_JUSTIF, mb_substr('Absence justifiée : ' . $r['reason'], 0, 255), now_utc(), 'administration', $x['id']]);
            $pkgs[(int) $x['package_id']] = true; $n++;
        }
        foreach (array_keys($pkgs) as $pid) rebalance_package($pid);
        update('absence_requests', $id, ['status' => AR_OK, 'decision_note' => $note ?: null, 'decided_at' => now_utc()]);
        $out['message'] = $n ? "$n séance(s) passée(s) en absence justifiée : reportée(s) en fin de forfait." : "Justification acceptée (aucune séance comptée absente sur ces dates pour l'instant).";
    } else {
        update('absence_requests', $id, ['status' => AR_REFUS, 'decision_note' => $note, 'decided_at' => now_utc()]);
        $out['message'] = 'Demande refusée.';
    }
    audit('absence_decision', $r['code'] . ' ' . ($accept ? 'acceptée' : 'refusée'));
    $dts = $r['start_date'] === $r['end_date'] ? fd($r['start_date']) : fd($r['start_date']) . ' → ' . fd($r['end_date']);
    if ($r['who'] === 'enseignante') notify('enseignant', (int) $r['teacher_id'], $accept ? 'Absence acceptée' : 'Absence refusée', $dts . ($accept ? ' : vos séances sont reportées, les familles sont prévenues.' : ($note ? ' : ' . $note : '')), 'index.php?p=prof/absences', 'dabr' . $r['id']);
    elseif ($r['family_id']) notify('famille', (int) $r['family_id'], $accept ? 'Absence justifiée acceptée' : 'Justification refusée', $dts . ($accept ? ' : la séance est reportée en fin de forfait.' : ($note ? ' : ' . $note : '')), 'index.php?p=famille/seances', 'dabr' . $r['id']);
    return $out;
}
/** Message WhatsApp de la réponse, pour l'enseignante ou la famille. */
function msg_absence_decision(array $r): string
{
    $ok = $r['status'] === AR_OK;
    $dates = $r['start_date'] === $r['end_date'] ? 'du ' . fd($r['start_date']) : 'du ' . fd($r['start_date']) . ' au ' . fd($r['end_date']);
    if ($r['who'] === 'enseignante') {
        $t = row('SELECT name FROM teachers WHERE id = ?', [(int) $r['teacher_id']]);
        $who = first_name(['name' => $t['name'] ?? '']);
        return msg_salut($who) . ",\n\n" . ($ok ? "Votre absence $dates est bien notée. Vos séances de cette période sont reportées et les familles sont prévenues." : "Votre demande d'absence $dates n'a pas pu être acceptée" . ($r['decision_note'] ? ' : ' . $r['decision_note'] : '.')) . "\n\n" . setting('nom_institut', 'Institut El Anis');
    }
    $e = row('SELECT st.name FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [(int) $r['enrollment_id']]);
    return msg_salut() . ",\n\n" . ($ok ? "L'absence de " . first_name(['name' => $e['name'] ?? '']) . " $dates est justifiée : la séance est reportée en fin de forfait." : "La justification de l'absence de " . first_name(['name' => $e['name'] ?? '']) . " $dates n'a pas été acceptée" . ($r['decision_note'] ? ' : ' . $r['decision_note'] : '.') . ' La séance reste décomptée.') . "\n\n" . setting('nom_institut', 'Institut El Anis');
}
function pending_absence_requests(): array
{
    return rows("SELECT ar.*, t.name tn, st.name sn, f.phone fphone, t.phone tphone FROM absence_requests ar LEFT JOIN teachers t ON t.id = ar.teacher_id LEFT JOIN enrollments e ON e.id = ar.enrollment_id
        LEFT JOIN students st ON st.id = e.student_id LEFT JOIN families f ON f.id = st.family_id WHERE ar.status = ? ORDER BY ar.start_date", [AR_ATTENTE]);
}

/* ---------- devoirs ---------- */
const HW_AFAIRE = 'À faire', HW_RENDU = 'Rendu', HW_CORRIGE = 'Corrigé';
const HOMEWORK_MIMES = SUPPORT_MIMES + ['audio/webm' => 'webm', 'video/webm' => 'webm', 'audio/ogg' => 'ogg', 'audio/aac' => 'aac', 'audio/x-wav' => 'wav', 'audio/wave' => 'wav', 'image/heic' => 'heic', 'video/mp4' => 'mp4', 'audio/3gpp' => '3gp', 'video/3gpp' => '3gp'];
/** Enregistre un fichier de devoir ou de rendu (photo, PDF, audio, 10 Mo). [chemin, mime, taille] ou null. */
function save_homework_file(string $field): ?array
{
    $f = $_FILES[$field] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Le fichier n\'a pas pu être envoyé (erreur ' . $f['error'] . ').');
    if ($f['size'] > 10 * 1024 * 1024) throw new RuntimeException('Fichier trop lourd (10 Mo maximum). Pour un enregistrement long, coupez-le en deux.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = HOMEWORK_MIMES[$mime] ?? null;
    if (!$ext) throw new RuntimeException('Format accepté : photo, PDF, enregistrement audio, Word ou PowerPoint.');
    $dir = STORAGE . '/devoirs/' . date('Y-m');
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new RuntimeException('Impossible d\'enregistrer le fichier.');
    return [date('Y-m') . '/' . $name, $mime, (int) $f['size']];
}
/** L'enseignante donne un devoir à un élève (ou à tout son groupe). */
function add_homework(array $d, int $tid): string
{
    $e = row("SELECT * FROM enrollments WHERE id = ? AND teacher_id = ? AND status = 'Active'", [(int) ($d['enrollment_id'] ?? 0), $tid]);
    if (!$e) throw new RuntimeException('Élève introuvable.');
    $title = mb_substr(trim((string) ($d['title'] ?? '')), 0, 255);
    if ($title === '') throw new RuntimeException('Donnez un titre au devoir (ex. : « Réviser la sourate Al-Fil », « Exercice page 12 »).');
    $url = trim((string) ($d['url'] ?? ''));
    if ($url !== '' && !preg_match('#^https?://[^\s]+$#i', $url)) throw new RuntimeException('Le lien doit commencer par https://');
    $due = (string) ($d['due_date'] ?? '');
    if ($due === '') $due = (string) (val('SELECT MIN(date) FROM sessions WHERE enrollment_id = ? AND status = ? AND date > ?', [$e['id'], ST_PREVUE, today()]) ?: add_days(today(), 7));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) throw new RuntimeException('Date à rendre invalide.');
    $group = $e['group_id'] && !empty($d['for_group']);
    $targets = $group ? rows("SELECT id, student_id FROM enrollments WHERE group_id = ? AND status = 'Active'", [(int) $e['group_id']]) : [['id' => $e['id'], 'student_id' => $e['student_id']]];
    $file = save_homework_file('file');
    return tx(function () use ($e, $tid, $title, $d, $due, $url, $file, $group, $targets) {
        [$hid, $code] = insert_coded('homework', 'DEV', ['teacher_id' => $tid, 'enrollment_id' => $group ? null : (int) $e['id'], 'group_id' => $group ? (int) $e['group_id'] : null, 'course_id' => (int) $e['course_id'],
            'title' => $title, 'instructions' => trim((string) ($d['instructions'] ?? '')) ?: null, 'due_date' => $due, 'url' => $url ?: null,
            'file_path' => $file[0] ?? null, 'mime' => $file[1] ?? null, 'created_at' => now_utc()]);
        foreach ($targets as $x) insert('homework_submissions', ['homework_id' => $hid, 'student_id' => (int) $x['student_id'], 'enrollment_id' => (int) $x['id'], 'status' => HW_AFAIRE]);
        audit('devoir_donne', "$code " . $title . ' · ' . count($targets) . ' élève(s)');
        notify_students_families(array_map(fn($x) => (int) $x['student_id'], $targets), 'Nouveau devoir : ' . $title, 'À rendre pour le ' . fd($due) . '.', 'index.php?p=famille/devoirs', 'dev' . $hid);
        return "Devoir « $title » donné" . ($group ? ' au groupe (' . count($targets) . ' élèves)' : '') . ', à rendre pour le ' . fd($due) . '. La famille le voit dans son espace.';
    });
}
function delete_homework(int $id, int $tid): string
{
    $h = row('SELECT * FROM homework WHERE id = ? AND teacher_id = ?', [$id, $tid]);
    if (!$h) throw new RuntimeException('Devoir introuvable.');
    $files = array_filter(array_merge([$h['file_path']], array_column(rows('SELECT file_path FROM homework_submissions WHERE homework_id = ?', [$id]), 'file_path')));
    q('DELETE FROM homework_submissions WHERE homework_id = ?', [$id]);
    q('DELETE FROM homework WHERE id = ?', [$id]);
    $base = realpath(STORAGE . '/devoirs');
    foreach ($files as $fp) { $full = realpath(STORAGE . '/devoirs/' . $fp); if ($full && $base && str_starts_with($full, $base . DIRECTORY_SEPARATOR)) @unlink($full); }
    audit('devoir_supprime', $h['code']);
    return 'Devoir supprimé.';
}
/** La famille rend le devoir (texte, photo, PDF ou enregistrement audio), ou le marque simplement fait. */
function submit_homework(int $subId, int $fid, string $note): string
{
    $s = row('SELECT hs.*, h.title FROM homework_submissions hs JOIN homework h ON h.id = hs.homework_id JOIN students st ON st.id = hs.student_id WHERE hs.id = ? AND st.family_id = ?', [$subId, $fid]);
    if (!$s) throw new RuntimeException('Devoir introuvable.');
    $file = save_homework_file('file');
    $upd = ['status' => HW_RENDU, 'note' => mb_substr(trim($note), 0, 2000) ?: $s['note'], 'submitted_at' => now_utc()];
    if ($file) {
        if ($s['file_path']) { $old = realpath(STORAGE . '/devoirs/' . $s['file_path']); $base = realpath(STORAGE . '/devoirs'); if ($old && $base && str_starts_with($old, $base . DIRECTORY_SEPARATOR)) @unlink($old); }
        $upd += ['file_path' => $file[0], 'mime' => $file[1], 'size' => $file[2]];
    }
    update('homework_submissions', $subId, $upd);
    audit('devoir_rendu', $s['title'] . ' #' . $subId);
    $hw = row('SELECT h.teacher_id, st.name FROM homework h JOIN homework_submissions hs ON hs.homework_id = h.id JOIN students st ON st.id = hs.student_id WHERE hs.id = ?', [$subId]);
    if ($hw) notify('enseignant', (int) $hw['teacher_id'], 'Devoir rendu : ' . $hw['name'], $s['title'], 'index.php?p=prof/devoirs', 'rendu' . $subId . '-' . time());
    return 'Devoir « ' . $s['title'] . ' » rendu : l\'enseignante le verra dans son espace.';
}
/** L'enseignante commente un rendu (ou un devoir non rendu). */
function comment_homework(int $subId, int $tid, string $comment): string
{
    $s = row('SELECT hs.* FROM homework_submissions hs JOIN homework h ON h.id = hs.homework_id WHERE hs.id = ? AND h.teacher_id = ?', [$subId, $tid]);
    if (!$s) throw new RuntimeException('Rendu introuvable.');
    $comment = mb_substr(trim($comment), 0, 2000);
    if ($comment === '') throw new RuntimeException('Écrivez votre commentaire.');
    update('homework_submissions', $subId, ['comment' => $comment, 'commented_at' => now_utc(), 'status' => HW_CORRIGE]);
    notify_students_families([(int) $s['student_id']], "Commentaire de l'enseignante", mb_strimwidth($comment, 0, 140, '…'), 'index.php?p=famille/devoirs', 'com' . $subId . '-' . time());
    return 'Commentaire enregistré : la famille le voit dans son espace.';
}
/** Devoirs d'une famille (tous ses enfants), du plus récent au plus ancien. */
function family_homework(int $fid, int $limit = 60): array
{
    return rows('SELECT hs.*, h.title, h.instructions, h.due_date, h.url, h.file_path hfile, h.mime hmime, h.id hid, h.created_at hcreated, st.name sn, t.name tn, c.name cn
        FROM homework_submissions hs JOIN homework h ON h.id = hs.homework_id JOIN students st ON st.id = hs.student_id JOIN teachers t ON t.id = h.teacher_id JOIN courses c ON c.id = h.course_id
        WHERE st.family_id = ? ORDER BY (hs.status = ?) DESC, h.due_date DESC, h.id DESC LIMIT ' . $limit, [$fid, HW_AFAIRE]);
}
/** Devoirs donnés par une enseignante, avec leurs rendus. */
function teacher_homework(int $tid, int $limit = 40): array
{
    $hs = rows('SELECT h.*, c.name cn FROM homework h JOIN courses c ON c.id = h.course_id WHERE h.teacher_id = ? ORDER BY h.id DESC LIMIT ' . $limit, [$tid]);
    foreach ($hs as &$h) $h['subs'] = rows('SELECT hs.*, st.name sn FROM homework_submissions hs JOIN students st ON st.id = hs.student_id WHERE hs.homework_id = ? ORDER BY st.name', [$h['id']]);
    return $hs;
}
/** Devoirs d'une inscription (pour la fiche côté administration). */
function enrollment_homework(int $eid): array
{
    return rows('SELECT hs.*, h.title, h.due_date, h.code FROM homework_submissions hs JOIN homework h ON h.id = hs.homework_id WHERE hs.enrollment_id = ? ORDER BY h.due_date DESC, h.id DESC LIMIT 30', [$eid]);
}
/** Qui peut ouvrir un fichier de devoir ($kind = 'dev' : la consigne ; 'rendu' : le travail de l'élève). Renvoie [chemin, mime, nom] ou null. */
function homework_file_for(string $kind, int $id, array $u): ?array
{
    if ($kind === 'dev') {
        $h = row('SELECT * FROM homework WHERE id = ?', [$id]);
        if (!$h || !$h['file_path']) return null;
        $ok = $u['role'] === 'admin' || ($u['role'] === 'enseignant' && (int) $h['teacher_id'] === (int) $u['id'])
            || ($u['role'] === 'famille' && val('SELECT 1 FROM homework_submissions hs JOIN students st ON st.id = hs.student_id WHERE hs.homework_id = ? AND st.family_id = ? LIMIT 1', [$id, $u['id']]));
        return $ok ? [$h['file_path'], $h['mime'], $h['title']] : null;
    }
    $s = row('SELECT hs.*, h.teacher_id, h.title, st.family_id, st.name sn FROM homework_submissions hs JOIN homework h ON h.id = hs.homework_id JOIN students st ON st.id = hs.student_id WHERE hs.id = ?', [$id]);
    if (!$s || !$s['file_path']) return null;
    $ok = $u['role'] === 'admin' || ($u['role'] === 'enseignant' && (int) $s['teacher_id'] === (int) $u['id']) || ($u['role'] === 'famille' && (int) $s['family_id'] === (int) $u['id']);
    return $ok ? [$s['file_path'], $s['mime'], $s['title'] . ' - ' . $s['sn']] : null;
}

/* ---------- forfaits à renouveler ---------- */
/** Jours pendant lesquels le créneau d'un forfait terminé reste gardé avant de vous le signaler. */
function keep_slot_days(): int { return max(0, (int) setting('garde_creneau_fin', '14')); }
/** Date de la dernière séance décomptée (faite ou absence non justifiée), ou null. */
function last_consumed_date(int $eid): ?string
{
    return val('SELECT MAX(date) FROM sessions WHERE enrollment_id = ? AND status IN (?, ?)', [$eid, ST_FAITE, ST_ABSENT]) ?: null;
}
/** Inscriptions actives à renouveler : forfait terminé (0 h) ou sous le seuil, sans renouvellement déjà en cours. Terminés d'abord. */
function renewals_list(): array
{
    $out = [];
    foreach (rows("SELECT e.*, st.name sn, st.family_id, f.phone, f.parent_name, c.name cn, t.name tn FROM enrollments e JOIN students st ON st.id = e.student_id LEFT JOIN families f ON f.id = st.family_id
        JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = e.teacher_id WHERE e.status = 'Active' ORDER BY st.name") as $e) {
        $rest = remaining_hours((int) $e['id']);
        if ($rest > seuil_renouvellement()) continue;
        if (val("SELECT 1 FROM requests WHERE kind = 'renouvellement' AND enrollment_id = ? AND status NOT IN (?, ?) LIMIT 1", [$e['id'], DEM_INSCRITE, DEM_CLASSEE])) continue;
        $ended = $rest <= 0.01;
        $last = last_consumed_date((int) $e['id']);
        $next = $ended ? null : val('SELECT MIN(date) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ?', [$e['id'], ST_PREVUE, today()]);
        $out[] = $e + ['rest' => $rest, 'ended' => $ended, 'last' => $last, 'next' => $next, 'keep_until' => $ended && $last && keep_slot_days() ? add_days($last, keep_slot_days()) : null];
    }
    usort($out, fn($a, $b) => [$b['ended'], $a['last'] ?? ''] <=> [$a['ended'], $b['last'] ?? '']);
    return $out;
}
/** Message de relance : « Forfait terminé » ou « Forfait bientôt terminé ». */
function msg_renew(array $e): string
{
    return tpl($e['ended'] ? 'fin_forfait' : 'rappel_renouvellement', ['prenom' => first_name(['parent_name' => $e['parent_name'] ?? '', 'name' => $e['sn']]), 'eleve' => $e['sn'],
        'formation' => enr_title($e), 'reste' => hrs($e['rest']), 'url' => base_url() . '/index.php?p=famille']);
}
/** Note la relance (pour ne pas relancer deux fois la même famille). */
function mark_renew_reminded(int $eid): void
{
    update('enrollments', $eid, ['renew_reminded_at' => now_utc()]);
    audit('relance_renouvellement', "INS #$eid");
}
/** Forfaits terminés depuis plus de N jours : créneau à libérer ? (pour le tableau de bord). */
function slots_to_release(): array
{
    if (!keep_slot_days()) return [];
    return array_values(array_filter(renewals_list(), fn($e) => $e['ended'] && $e['keep_until'] && $e['keep_until'] < today()));
}
/** Relance automatique sur le téléphone des familles (une fois au seuil, une fois à la fin). Appelée chaque nuit par cron.php. */
function auto_renew_notifications(): int
{
    $n = 0;
    foreach (renewals_list() as $e) {
        if (!$e['family_id']) continue;
        $pk = (int) val('SELECT MAX(id) FROM packages WHERE enrollment_id = ?', [$e['id']]);
        $n += $e['ended']
            ? notify('famille', (int) $e['family_id'], 'Forfait terminé : ' . first_name(['name' => $e['sn']]), 'Le forfait de ' . $e['cn'] . ' est terminé. Renouvelez depuis votre espace pour garder le créneau.', 'index.php?p=famille/renouveler&e=' . $e['id'], 'renew-end-' . $pk)
            : notify('famille', (int) $e['family_id'], 'Forfait bientôt terminé : ' . first_name(['name' => $e['sn']]), 'Il reste ' . hrs($e['rest']) . ' de ' . $e['cn'] . '. Vous pouvez renouveler depuis votre espace.', 'index.php?p=famille/renouveler&e=' . $e['id'], 'renew-low-' . $pk);
    }
    return $n;
}

/** Formation d'un paiement (forfait → inscription), vide pour les frais d'inscription. */
function payment_formation(array $pa): string
{
    static $cache = [];
    $pid = (int) ($pa['package_id'] ?? 0);
    if (!$pid) return '';
    if (!isset($cache[$pid])) {
        $e = row('SELECT e.course_id, e.topics_label, p.code pcode FROM packages p JOIN enrollments e ON e.id = p.enrollment_id WHERE p.id = ?', [$pid]);
        $cache[$pid] = $e ? enr_title($e) : '';
    }
    return $cache[$pid];
}

/* ---------- profil de l'enseignante et candidatures ---------- */
/** Ce que l'enseignante modifie elle-même : contact, langues, présentation. */
function teacher_profile_save(int $tid, array $in): void
{
    $email = trim((string) ($in['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Adresse e-mail invalide.');
    $phone = trim((string) ($in['phone'] ?? ''));
    $data = ['email' => $email ?: null, 'languages' => mb_substr(trim((string) ($in['languages'] ?? '')), 0, 120) ?: null, 'bio' => mb_substr(trim((string) ($in['bio'] ?? '')), 0, 1500) ?: null];
    if ($phone !== '') {
        if (!preg_match('/\d{6,}/', preg_replace('/\D/', '', $phone))) throw new RuntimeException('Numéro WhatsApp incomplet.');
        $data['phone'] = norm_tel($phone, $al, (string) setting('indicatif_enseignants', '+213'));
    }
    update('teachers', $tid, $data);
    audit('profil_enseignante', "ENS #$tid : contact et présentation");
}
/** Ce qui pilote les propositions automatiques (formations, niveaux, public, types) : envoyé à l'administration pour validation. */
function teacher_profile_request(int $tid, array $courses, array $levels, array $audiences, array $types): string
{
    $courses = array_values(array_unique(array_filter(array_map('intval', $courses), fn($c) => isset(courses()[$c]))));
    if (!$courses) throw new RuntimeException('Cochez au moins une formation.');
    $payload = ['courses' => $courses, 'levels' => array_values(array_intersect(niveaux(), $levels)), 'audiences' => array_values(array_intersect(publics(), $audiences)), 'types' => array_values(array_intersect(TYPES, $types))];
    if (!$payload['levels'] || !$payload['audiences'] || !$payload['types']) throw new RuntimeException('Cochez au moins un niveau, un public et un type de cours.');
    q('DELETE FROM teacher_profile_requests WHERE teacher_id = ? AND status = ?', [$tid, 'En attente']);   // une seule demande en cours : la nouvelle remplace l'ancienne
    insert('teacher_profile_requests', ['teacher_id' => $tid, 'payload' => json_encode($payload), 'status' => 'En attente', 'created_at' => now_utc()]);
    audit('profil_demande', "ENS #$tid : demande de modification des formations");
    return 'Demande envoyée à l\'institut : vos formations changeront dès qu\'elle sera acceptée.';
}
function teacher_profile_pending(?int $tid = null): array
{
    return rows('SELECT r.*, t.name tn FROM teacher_profile_requests r JOIN teachers t ON t.id = r.teacher_id WHERE r.status = ?' . ($tid ? ' AND r.teacher_id = ?' : '') . ' ORDER BY r.id', $tid ? ['En attente', $tid] : ['En attente']);
}
function teacher_profile_decide(int $rid, bool $accept, string $reason = ''): string
{
    $r = row('SELECT * FROM teacher_profile_requests WHERE id = ?', [$rid]);
    if (!$r || $r['status'] !== 'En attente') throw new RuntimeException('Demande introuvable ou déjà traitée.');
    if (!$accept && trim($reason) === '') throw new RuntimeException('Indiquez la raison du refus : l\'enseignante la verra.');
    $p = json_decode((string) $r['payload'], true) ?: [];
    $tid = (int) $r['teacher_id'];
    tx(function () use ($r, $p, $tid, $accept, $reason) {
        if ($accept) {
            update('teachers', $tid, ['levels' => implode(', ', $p['levels'] ?? []), 'audiences' => implode(', ', $p['audiences'] ?? []), 'types' => implode(', ', $p['types'] ?? [])]);
            q('DELETE FROM teacher_courses WHERE teacher_id = ?', [$tid]);
            foreach ($p['courses'] ?? [] as $c) insert('teacher_courses', ['teacher_id' => $tid, 'course_id' => (int) $c]);
        }
        update('teacher_profile_requests', (int) $r['id'], ['status' => $accept ? 'Acceptée' : 'Refusée', 'decided_at' => now_utc(), 'reason' => $accept ? null : mb_substr(trim($reason), 0, 250)]);
    });
    audit('profil_decision', "ENS #$tid : demande " . ($accept ? 'acceptée' : 'refusée'));
    return $accept ? 'Profil mis à jour : les nouvelles formations sont prises en compte dans les propositions.' : 'Demande refusée.';
}
/** Résumé lisible d'une demande de modification, avec ce qui change. */
function teacher_profile_diff(array $r): array
{
    $p = json_decode((string) $r['payload'], true) ?: [];
    $t = row('SELECT * FROM teachers WHERE id = ?', [$r['teacher_id']]);
    $cur = array_map('intval', array_column(rows('SELECT course_id FROM teacher_courses WHERE teacher_id = ?', [$r['teacher_id']]), 'course_id'));
    $cn = fn($ids) => implode(', ', array_map(fn($c) => courses()[$c]['name'] ?? '?', $ids)) ?: '—';
    return [
        'Formations' => [$cn($cur), $cn($p['courses'] ?? [])],
        'Niveaux' => [(string) $t['levels'], implode(', ', $p['levels'] ?? [])],
        'Public' => [(string) $t['audiences'], implode(', ', $p['audiences'] ?? [])],
        'Types de cours' => [(string) $t['types'], implode(', ', $p['types'] ?? [])],
    ];
}

const APP_PENDING = 'Nouvelle';
/** Candidature d'une nouvelle enseignante (formulaire public). Rien n'est actif tant que l'administration n'a pas accepté. */
function application_submit(array $in, ?array $file = null): string
{
    $name = trim((string) ($in['name'] ?? ''));
    $phone = trim((string) ($in['phone'] ?? ''));
    if ($name === '' || $phone === '') throw new RuntimeException('Le nom et le numéro WhatsApp sont obligatoires.');
    if (!preg_match('/\d{6,}/', preg_replace('/\D/', '', $phone))) throw new RuntimeException('Le numéro WhatsApp semble incomplet : indiquez-le avec l\'indicatif du pays.');
    $email = trim((string) ($in['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Adresse e-mail invalide.');
    $courses = array_values(array_unique(array_filter(array_map('intval', (array) ($in['courses'] ?? [])), fn($c) => isset(courses()[$c]))));
    if (!$courses) throw new RuntimeException('Cochez au moins une formation que vous pouvez enseigner.');
    $dispo = [];
    foreach ((array) ($in['d_day'] ?? []) as $i => $d) {
        $a = to_min((string) ($in['d_from'][$i] ?? '')); $b = to_min((string) ($in['d_to'][$i] ?? ''));
        if ($d === '' || $a === null || $b === null) continue;
        if ($b <= $a) throw new RuntimeException('Disponibilités : l\'heure de fin doit suivre l\'heure de début.');
        $dispo[] = ['jour' => max(0, min(6, (int) $d)), 'debut' => $a, 'fin' => $b];
    }
    if (!$dispo) throw new RuntimeException('Indiquez au moins une plage de disponibilité.');
    $extra = [];
    if (val('SELECT id FROM teacher_applications WHERE phone = ? AND status = ?', [norm_tel($phone, $al, '+213'), APP_PENDING])) throw new RuntimeException('Une candidature avec ce numéro est déjà en cours d\'examen. Nous revenons vers vous très bientôt.');
    [, $code] = insert_coded('teacher_applications', 'CAN', ['name' => mb_substr($name, 0, 120), 'phone' => norm_tel($phone, $al, '+213'), 'email' => $email ?: null, 'country' => mb_substr(trim((string) ($in['country'] ?? '')), 0, 60) ?: null,
        'gender' => in_array($in['gender'] ?? '', GENRES, true) ? $in['gender'] : null, 'courses' => json_encode($courses),
        'levels' => implode(', ', array_intersect(niveaux(), (array) ($in['levels'] ?? []))), 'audiences' => implode(', ', array_intersect(publics(), (array) ($in['audiences'] ?? []))), 'types' => implode(', ', array_intersect(TYPES, (array) ($in['types'] ?? []))),
        'dispo' => json_encode($dispo), 'languages' => mb_substr(trim((string) ($in['languages'] ?? '')), 0, 120) ?: null, 'bio' => mb_substr(trim((string) ($in['bio'] ?? '')), 0, 2000) ?: null,
        'file_path' => $file[0] ?? null, 'file_mime' => $file[1] ?? null, 'status' => APP_PENDING, 'received_at' => now_utc()] + $extra);
    audit('candidature', "$code $name");
    if (!function_exists('notify_admins') && is_file(APP . '/push.php')) require_once APP . '/push.php';
    if (function_exists('notify_admins')) try { notify_admins('Nouvelle candidature', "$name souhaite enseigner à l'institut.", 'index.php?p=admin/enseignantes&v=cand', 'cand' . $code); } catch (Throwable $e) { }
    return $code;
}
/** Accepte une candidature : crée la fiche enseignante (formations, niveaux, public, disponibilités), statut Actif. */
function application_accept(int $id): int
{
    $a = row('SELECT * FROM teacher_applications WHERE id = ?', [$id]);
    if (!$a || $a['status'] !== APP_PENDING) throw new RuntimeException('Candidature introuvable ou déjà traitée.');
    $tid = tx(function () use ($a) {
        [$tid] = insert_coded('teachers', 'ENS', ['name' => $a['name'], 'phone' => $a['phone'], 'email' => $a['email'], 'status' => 'Actif', 'max_students' => 8, 'levels' => $a['levels'] ?: implode(', ', niveaux()),
            'audiences' => $a['audiences'] ?: implode(', ', publics()), 'types' => $a['types'] ?: implode(', ', TYPES), 'genders' => implode(', ', GENRES), 'country' => $a['country'], 'languages' => $a['languages'], 'bio' => $a['bio'],
            'title' => (($a['gender'] === 'Masculin') ? (array_values(array_filter(teacher_titles(), 'title_is_male'))[0] ?? teacher_titles()[0]) : teacher_titles()[0]), 'notes' => 'Candidature ' . $a['code'], 'created_at' => now_utc()]);
        foreach (json_decode((string) $a['courses'], true) ?: [] as $c) if (isset(courses()[(int) $c])) insert('teacher_courses', ['teacher_id' => $tid, 'course_id' => (int) $c]);
        foreach (json_decode((string) $a['dispo'], true) ?: [] as $d) insert('availabilities', ['teacher_id' => $tid, 'weekday' => (int) $d['jour'], 'start_min' => (int) $d['debut'], 'end_min' => (int) $d['fin']]);
        update('teacher_applications', (int) $a['id'], ['status' => 'Acceptée', 'decided_at' => now_utc(), 'teacher_id' => $tid]);
        return $tid;
    });
    audit('candidature_acceptee', $a['code'] . ' → ENS #' . $tid);
    return $tid;
}
function application_refuse(int $id, string $reason): void
{
    $a = row('SELECT * FROM teacher_applications WHERE id = ?', [$id]);
    if (!$a || $a['status'] !== APP_PENDING) throw new RuntimeException('Candidature introuvable ou déjà traitée.');
    if (trim($reason) === '') throw new RuntimeException('Indiquez la raison du refus.');
    update('teacher_applications', $id, ['status' => 'Refusée', 'decided_at' => now_utc(), 'reason' => mb_substr(trim($reason), 0, 250)]);
    audit('candidature_refusee', $a['code']);
}

/* ---------- cours proposé à une enseignante hors de ses disponibilités ---------- */
const OF_PROPOSEE = 'Proposée';
const OF_ACCEPTEE = 'Acceptée';
const OF_REFUSEE = 'Refusée';
/** Plages souhaitées par l'élève, en heure d'Alger : [[jour, début, fin]…] (jours souhaités × plages ; à défaut l'heure souhaitée + la durée). */
function request_windows(array $r): array
{
    $min = max(15, (int) ($r['minutes'] ?: 60));
    $days = $r['days'] !== null && $r['days'] !== '' ? array_map('intval', explode(',', (string) $r['days'])) : [];
    $ranges = parse_ranges($r['wish_ranges'] ?? null);
    $out = [];
    if ($ranges) {
        $perDay = array_filter($ranges, fn($x) => $x[0] !== null);
        $generic = array_values(array_filter($ranges, fn($x) => $x[0] === null));
        foreach ($perDay as [$j, $a, $b]) if (!$days || in_array($j, $days, true)) $out[] = [$j, $a, $b];
        if ($generic) foreach ($days ?: [] as $j) if (!array_filter($perDay, fn($x) => $x[0] === $j)) foreach ($generic as [, $a, $b]) $out[] = [$j, $a, $b];
    } elseif ($r['wish_min'] !== null && $r['wish_min'] !== '') {
        foreach ($days as $j) $out[] = [$j, (int) $r['wish_min'], (int) $r['wish_min'] + $min];
    }
    // une plage trop courte pour une séance est élargie à la durée de la séance
    return array_values(array_map(fn($w) => [$w[0], max(0, $w[1]), min(1440, max($w[2], $w[1] + $min))], array_filter($out, fn($w) => $w[1] < 1440)));
}
function windows_label(array $w): string
{
    usort($w, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return implode(', ', array_map(fn($x) => mb_strtolower(JOURS[$x[0]]) . ' ' . hm($x[1]) . '–' . hm($x[2]), $w));
}
/** Enseignantes compatibles (formation, public, niveau, type, genre, places) à qui proposer le cours, les plus libres sur les horaires demandés d'abord. */
function offer_candidates(array $r): array
{
    $course = $r['course_id'] ? (courses()[(int) $r['course_id']] ?? null) : null;
    $win = request_windows($r);
    if (!$course || !$win) return [];
    $min = max(15, (int) ($r['minutes'] ?: 60));
    $topics = request_topics($r) ?: [(int) $course['id']];
    $occ = occupied_slots();
    $out = [];
    foreach (teachers_full(true) as $t) {
        if (array_diff($topics, $t['course_ids'])) continue;
        foreach ([['audiences_a', $r['audience']], ['levels_a', $r['level']], ['types_a', $r['type']], ['genders_a', $r['gender']]] as [$k, $v]) if ($v && $t[$k] && !in_array($v, $t[$k], true)) continue 2;
        if ($t['max_students'] && $t['students'] >= (int) $t['max_students']) continue;
        $free = [];   // jours où elle n'a pas déjà cours sur la plage souhaitée
        foreach ($win as [$j, $a, $b]) for ($m = $a; $m + $min <= $b; $m += 15) if (!slot_busy($occ, (int) $t['id'], $j, $m, $min)) { $free[$j] = true; break; }
        if (!$free) continue;
        $out[] = ['id' => (int) $t['id'], 'name' => $t['name'], 'phone' => (string) ($t['phone'] ?? ''), 'free_days' => count($free), 'students' => (int) $t['students']];
    }
    usort($out, fn($a, $b) => [$b['free_days'], $a['students']] <=> [$a['free_days'], $b['students']]);
    return $out;
}
/** Le créneau demandé ne tient chez aucune enseignante : aucune proposition dans les disponibilités de l'élève. */
function request_needs_offer(array $r): bool
{
    if ($r['kind'] !== 'nouvelle' || !in_array($r['status'], [DEM_NOUVELLE, DEM_ATTENTE], true) || !request_windows($r)) return false;
    $opts = json_decode((string) $r['options'], true) ?: [];
    return !array_filter($opts, fn($o) => !option_mismatch($r, $o));
}
function offer_detail(array $r): array
{
    $bits = array_filter([mb_strtolower((string) $r['type']), $r['audience'] === 'Enfants' && $r['age'] ? 'enfant de ' . (int) $r['age'] . ' ans' : mb_strtolower((string) $r['audience']), mb_strtolower((string) $r['level']), $r['gender'] ? mb_strtolower((string) $r['gender']) : '']);
    return ['detail' => implode(', ', $bits), 'rythme' => (int) $r['sessions_week'] . ' × ' . (int) $r['minutes'] . ' min par semaine'];
}
function msg_teacher_offer(array $r, array $t): string
{
    $d = offer_detail($r);
    return tpl('offre_enseignante', ['prenom' => explode(' ', trim((string) $t['name']))[0], 'formation' => $r['course_label'], 'detail' => $d['detail'], 'rythme' => $d['rythme'], 'horaires' => windows_label(request_windows($r))]);
}
/** Propose le cours à une enseignante : carte « Cours à pourvoir » dans son espace + notification. */
function create_offer(int $rid, int $tid): string
{
    $r = row('SELECT * FROM requests WHERE id = ?', [$rid]);
    if (!$r || !request_needs_offer($r)) throw new RuntimeException('Cette demande a déjà des créneaux dans les disponibilités de l\'élève.');
    if (!in_array($tid, array_column(offer_candidates($r), 'id'), true)) throw new RuntimeException('Cette enseignante ne peut pas prendre ce cours (formation, public, places ou horaires déjà pris).');
    if (val('SELECT id FROM teacher_offers WHERE request_id = ? AND teacher_id = ? AND status = ?', [$rid, $tid, OF_PROPOSEE])) throw new RuntimeException('Déjà proposé à cette enseignante : en attente de sa réponse.');
    $win = request_windows($r);
    insert('teacher_offers', ['request_id' => $rid, 'teacher_id' => $tid, 'windows' => json_encode($win), 'status' => OF_PROPOSEE, 'created_at' => now_utc()]);
    notify('enseignant', $tid, 'Cours à pourvoir', $r['course_label'] . ' · ' . windows_label($win) . ' : acceptez-vous ce créneau ?', url('prof') . '#offres', 'offre');
    q('UPDATE requests SET history = ? WHERE id = ?', [trim((string) $r['history'] . "\n" . date('d/m H:i') . ' cours proposé à ' . teacher_name($tid)), $rid]);
    audit('offre_enseignante', $r['code'] . ' → ' . teacher_name($tid));
    return 'Cours proposé à ' . teacher_name($tid) . ' : elle le voit dans « Ma semaine » et reçoit une notification.';
}
/** Offres en attente pour une enseignante (demandes encore ouvertes). */
function teacher_open_offers(int $tid): array
{
    return rows('SELECT o.*, r.course_label, r.type, r.audience, r.age, r.level, r.gender, r.sessions_week, r.minutes FROM teacher_offers o JOIN requests r ON r.id = o.request_id
        WHERE o.teacher_id = ? AND o.status = ? AND r.status IN (?, ?) ORDER BY o.id', [$tid, OF_PROPOSEE, DEM_NOUVELLE, DEM_ATTENTE]);
}
/** Réponse de l'enseignante. Si elle accepte : les plages manquantes sont ajoutées à ses disponibilités et la recherche de la demande est relancée. */
function answer_offer(int $oid, int $tid, bool $accept): string
{
    $o = row('SELECT * FROM teacher_offers WHERE id = ? AND teacher_id = ?', [$oid, $tid]);
    if (!$o || $o['status'] !== OF_PROPOSEE) throw new RuntimeException('Proposition introuvable ou déjà traitée.');
    $r = row('SELECT * FROM requests WHERE id = ?', [(int) $o['request_id']]);
    $name = teacher_name($tid);
    if (!$accept) {
        update('teacher_offers', $oid, ['status' => OF_REFUSEE, 'answered_at' => now_utc()]);
        notify_admins('Cours refusé par ' . $name, ($r['code'] ?? '') . ' · ' . ($r['course_label'] ?? '') . ' : proposez-le à une autre enseignante.', url('admin/demandes', ['id' => $o['request_id']]), 'offre');
        audit('offre_refusee', ($r['code'] ?? '') . ' · ' . $name);
        return 'Merci, votre réponse est transmise à l\'institut.';
    }
    $added = 0;
    tx(function () use ($o, $tid, $oid, &$added) {
        foreach (json_decode((string) $o['windows'], true) ?: [] as [$j, $a, $b]) {
            // seulement la partie qui n'est pas déjà dans ses disponibilités
            $segs = [[$a, $b]];
            foreach (rows('SELECT start_min, end_min FROM availabilities WHERE teacher_id = ? AND weekday = ?', [$tid, $j]) as $av) {
                $next = [];
                foreach ($segs as [$x, $y]) {
                    if ((int) $av['end_min'] <= $x || (int) $av['start_min'] >= $y) { $next[] = [$x, $y]; continue; }
                    if ((int) $av['start_min'] > $x) $next[] = [$x, (int) $av['start_min']];
                    if ((int) $av['end_min'] < $y) $next[] = [(int) $av['end_min'], $y];
                }
                $segs = $next;
            }
            foreach ($segs as [$x, $y]) if ($y - $x >= 15) { insert('availabilities', ['teacher_id' => $tid, 'weekday' => (int) $j, 'start_min' => (int) $x, 'end_min' => (int) $y]); $added++; }
        }
        update('teacher_offers', $oid, ['status' => OF_ACCEPTEE, 'answered_at' => now_utc()]);
    });
    $after = $r ? refresh_request((int) $r['id']) : [];
    refresh_waiting();
    notify_admins('Cours accepté par ' . $name, ($r['code'] ?? '') . ' · ' . ($r['course_label'] ?? '') . ' : disponibilités ajoutées, créneaux recalculés. Envoyez la proposition à la famille.', url('admin/demandes', ['id' => $o['request_id']]), 'offre');
    audit('offre_acceptee', ($r['code'] ?? '') . ' · ' . $name . " · $added plage(s) ajoutée(s)");
    return 'Merci ! Le créneau est ajouté à vos disponibilités ; l\'institut prépare la proposition pour la famille.';
}

/* ---------- messages WhatsApp envoyés pour une demande : étiquette, réponse attendue, relance ---------- */
/** Types de message suivis : [libellé, réponse attendue de la famille] */
const MSG_KINDS = [
    'options' => ['Options envoyées', true], 'dispos' => ['Disponibilités demandées', true], 'proposition' => ['Proposition envoyée', true],
    'relance' => ['Relance envoyée', true], 'essai' => ['Essai envoyé', false], 'offre' => ['Proposé à', false], 'refus' => ['Refus envoyé', true], 'pas_groupe' => ['Pas de groupe : choix demandé', true],
];
function relance_days(): int { return max(1, (int) setting('relance_jours', '3')); }
/** Note qu'un message a été envoyé (clic sur « Envoyer sur WhatsApp » ou « Copier le message »). */
function record_msg(int $rid, string $kind, string $info = ''): void
{
    if (!isset(MSG_KINDS[$kind])) throw new RuntimeException('Message inconnu.');
    $r = row('SELECT * FROM requests WHERE id = ?', [$rid]);
    if (!$r) return;
    $wait = MSG_KINDS[$kind][1];
    // un message pour l'enseignante ou l'essai ne change pas l'attente d'une réponse de la famille
    $upd = ['last_msg' => $kind, 'last_msg_info' => mb_substr($info, 0, 120), 'last_msg_at' => now_utc()];
    if ($wait) $upd['msg_waiting'] = 1;
    $lbl = MSG_KINDS[$kind][0] . ($info !== '' ? ' ' . $info : '');
    // pas de doublon dans l'historique si le même message est envoyé puis copié dans la minute
    $same = $r['last_msg'] === $kind && (string) $r['last_msg_info'] === $info && $r['last_msg_at'] && strtotime($r['last_msg_at'] . ' UTC') > time() - 120;
    if (!$same) $upd['history'] = trim((string) $r['history'] . "\n" . date('d/m H:i') . ' WhatsApp : ' . mb_strtolower($lbl));
    update('requests', $rid, $upd);
}
/** La famille a répondu (option choisie, nouvelles disponibilités, paiement…) : l'attente s'arrête. */
function msg_answered(int $rid): void { q('UPDATE requests SET msg_waiting = 0 WHERE id = ?', [$rid]); }
/** Étiquette de la liste : [texte, classe] ou null. */
function request_msg_label(array $r): ?array
{
    if (empty($r['last_msg']) || !isset(MSG_KINDS[$r['last_msg']])) return null;
    $at = $r['last_msg_at'] ? strtotime($r['last_msg_at'] . ' UTC') : time();
    $txt = MSG_KINDS[$r['last_msg']][0] . ($r['last_msg_info'] ? ' ' . $r['last_msg_info'] : '') . ' ' . date('d/m', $at);
    $open = in_array($r['status'], [DEM_NOUVELLE, DEM_ATTENTE, DEM_PROPOSE, DEM_REFUS], true);
    if (!empty($r['msg_waiting']) && $open) {
        $days = (int) floor((time() - $at) / 86400);
        if ($days >= relance_days()) return ["Sans réponse depuis $days j · " . $txt, 'p-warn'];
        return [$txt . ' · réponse attendue', 'p-info'];
    }
    return [$txt, 'p-mute'];
}
function request_needs_relance(array $r): bool
{
    $l = request_msg_label($r);
    return $l && $l[1] === 'p-warn';
}
function msg_relance_famille(array $r): string
{
    return tpl('relance_famille', ['prenom' => first_name($r), 'formation' => $r['course_label']]);
}

/* ---------- recherche : chaque mot doit se retrouver dans au moins un champ, dans n'importe quel ordre ---------- */
/**
 * Condition SQL de recherche : [sql, paramètres]. $fields : colonnes texte ; $phones : colonnes téléphone,
 * comparées sur les chiffres seuls (espaces, +, tirets et points ignorés ; un 0 initial accepté).
 */
function search_where(string $q, array $fields, array $phones = []): array
{
    $q = preg_replace('/(?<=\d)[\s.\-]+(?=\d)/u', '', trim($q));   // « 06 64 85 82 10 » = un seul numéro
    $words = array_values(array_filter(preg_split('/\s+/u', $q), fn($w) => $w !== ''));
    if (!$words) return ['1 = 1', []];
    $sql = []; $args = [];
    foreach (array_slice($words, 0, 6) as $w) {
        $or = [];
        foreach ($fields as $f) { $or[] = "$f LIKE ?"; $args[] = '%' . $w . '%'; }
        $dg = preg_replace('/\D/', '', $w);
        if (strlen($dg) >= 4) {
            if (strlen($dg) >= 9 && $dg[0] === '0') $dg = substr($dg, 1);   // 06 12… = +33 6 12…
            foreach ($phones as $f) { $or[] = "REPLACE(REPLACE(REPLACE(REPLACE($f, ' ', ''), '+', ''), '-', ''), '.', '') LIKE ?"; $args[] = '%' . $dg . '%'; }
        }
        $sql[] = '(' . implode(' OR ', $or) . ')';
    }
    return ['(' . implode(' AND ', $sql) . ')', $args];
}

/* ---------- changement de créneau demandé par l'enseignante, validé par l'administration ---------- */
const SR_ATTENTE = 'En attente';
const SR_OK = 'Validée';
const SR_REFUS = 'Refusée';
/** Contrôles d'une demande de changement : [erreurs bloquantes, avertissements]. */
function slot_request_check(int $eid, array $slots, int $minutes, string $from): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    if (!$e || $e['status'] !== 'Active') return [['Inscription introuvable ou inactive.'], []];
    $errors = []; $warn = [];
    if (!$slots) $errors[] = 'Indiquez au moins un jour et une heure de cours.';
    if ($from <= today()) $errors[] = 'Le changement doit commencer au plus tôt demain.';
    $nCur = count(enrollment_slots($eid));
    if ($slots && $nCur && count($slots) !== $nCur) $errors[] = "Gardez le même nombre de séances par semaine ($nCur) : le forfait de la famille en dépend.";
    $gid = $e['group_id'] ? (int) $e['group_id'] : null;
    if ($slots && !$errors) {
        try { $warn = slot_warnings((int) $e['teacher_id'], $slots, $minutes, $eid, $gid); } catch (RuntimeException $ex) { $errors[] = $ex->getMessage(); }
        // les autres cours de chaque élève concerné (tout le groupe)
        $mem = $gid ? group_members($gid) : [$e];
        foreach ($mem as $m) {
            $st = row('SELECT s.id, s.name, f.phone FROM students s LEFT JOIN families f ON f.id = s.family_id WHERE s.id = ?', [(int) $m['student_id']]);
            if (!$st) continue;
            $busy = student_week_busy((int) $st['id'], (string) $st['phone'], (string) $st['name'], 0, (int) $m['id']);
            foreach ($slots as $sl) if ($c = week_clash($busy, (int) $sl['jour'], (int) $sl['debut'], slot_dur($sl, $minutes))) $errors[] = $st['name'] . ' a déjà ' . $c . ' (' . JOURS[(int) $sl['jour']] . ' ' . hm((int) $sl['debut']) . ').';
        }
        if (date_blocked((int) $e['teacher_id'], $eid, $from)) $warn[] = 'Le ' . fd($from) . ' est un jour bloqué (absence ou fermeture) : le changement commencera à la séance suivante.';
    }
    return [array_values(array_unique($errors)), $warn];
}
/** L'enseignante demande un changement de créneau : rien ne change avant la validation de l'administration. */
function create_slot_request(int $eid, int $tid, array $slots, int $minutes, string $from, string $reason): string
{
    $e = row('SELECT * FROM enrollments WHERE id = ? AND teacher_id = ?', [$eid, $tid]);
    if (!$e) throw new RuntimeException('Cet élève ne fait pas partie de vos cours.');
    if (trim($reason) === '') throw new RuntimeException('Indiquez le motif du changement.');
    [$err] = slot_request_check($eid, $slots, $minutes, $from);
    if ($err) throw new RuntimeException(implode(' ', $err));
    $ids = $e['group_id'] ? array_map(fn($m) => (int) $m['id'], group_members((int) $e['group_id'])) : [$eid];
    if (val('SELECT id FROM slot_requests WHERE enrollment_id IN (' . implode(',', $ids) . ') AND status = ?', [SR_ATTENTE])) throw new RuntimeException('Une demande de changement est déjà en attente pour ce cours.');
    insert('slot_requests', ['enrollment_id' => $eid, 'teacher_id' => $tid, 'slots' => json_encode(array_values($slots)), 'minutes' => $minutes, 'from_date' => $from, 'reason' => mb_substr(trim($reason), 0, 500), 'status' => SR_ATTENTE, 'created_at' => now_utc(), 'who' => 'enseignante', 'kind' => 'creneau']);
    notify_admins('Changement de créneau demandé', teacher_name($tid) . ' · ' . $e['code'] . ' : ' . slots_text(array_values($slots)) . ' à partir du ' . fd($from), url('admin/creneaux'), 'creneau');
    audit('creneau_demande', $e['code'] . ' · ' . teacher_name($tid) . ' · ' . slots_text(array_values($slots)));
    return 'Demande envoyée : elle prendra effet après validation par l\'administration.';
}
function pending_slot_requests(): array
{
    return rows('SELECT r.*, e.code ecode, e.group_id, e.type, st.name sn, st.id sid, t.name tn, c.name cn FROM slot_requests r JOIN enrollments e ON e.id = r.enrollment_id JOIN students st ON st.id = e.student_id
        JOIN teachers t ON t.id = r.teacher_id JOIN courses c ON c.id = e.course_id WHERE r.status = ? ORDER BY r.id', [SR_ATTENTE]);
}
/** Créneaux actuels de l'inscription (programmation la plus récente). */
function enrollment_slots(int $eid): array
{
    return json_decode((string) val('SELECT slots FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]), true) ?: [];
}
/** Message à la famille (ou à chaque famille du groupe) pour lui demander son accord. */
function msg_slot_request(array $r, array $member): string
{
    $off = (int) (val('SELECT offset_min FROM requests WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [(int) $member['id']]) ?: 0);
    return tpl('changement_creneau', ['titre' => teacher_title((int) ($r['teacher_id'] ?? 0)), 'prenom' => first_name(['name' => $member['sn'] ?? $member['name'] ?? '']), 'enseignante' => explode(' ', trim((string) $r['tn']))[0],
        'formation' => $r['cn'], 'date' => fdl($r['from_date']), 'ancien' => slots_long(enrollment_slots((int) $member['id']), $off) ?: '—', 'nouveau' => slots_long(json_decode((string) $r['slots'], true) ?: [], $off)]);
}
/** Créneaux en toutes lettres pour une famille : « Mardi à 17h00 et Jeudi à 17h00 » (à son heure). */
function slots_long(array $slots, int $off = 0): string
{
    return implode(' et ', array_map(fn($s) => JOURS[(int) $s['jour']] . ' à ' . hfr((int) $s['debut'] + $off), $slots)) . ($off && $slots ? ' (votre heure)' : '');
}
/** Validation : séances prévues recalculées à partir de la date choisie (tout le groupe), disponibilités complétées, notifications. */
function decide_slot_request(int $id, bool $ok, string $why = ''): string
{
    $r = row('SELECT * FROM slot_requests WHERE id = ?', [$id]);
    if (!$r || $r['status'] !== SR_ATTENTE) throw new RuntimeException('Demande introuvable ou déjà traitée.');
    if (($r['who'] ?? '') === 'famille') return decide_family_change($id, $ok, 0, $why);
    $e = row('SELECT * FROM enrollments WHERE id = ?', [(int) $r['enrollment_id']]);
    $tid = (int) $r['teacher_id'];
    if (!$ok) {
        update('slot_requests', $id, ['status' => SR_REFUS, 'admin_reason' => mb_substr(trim($why), 0, 500), 'decided_at' => now_utc()]);
        notify('enseignant', $tid, 'Changement de créneau refusé', ($e['code'] ?? '') . ($why !== '' ? ' : ' . $why : ''), url('prof/eleves'), 'creneau');
        audit('creneau_refuse', ($e['code'] ?? '') . ($why !== '' ? ' · ' . $why : ''));
        return 'Demande refusée : l\'enseignante est prévenue.';
    }
    $slots = json_decode((string) $r['slots'], true) ?: [];
    $from = max((string) $r['from_date'], add_days(today(), 1));
    [$err] = slot_request_check((int) $r['enrollment_id'], $slots, (int) $r['minutes'], $from);
    if ($err) throw new RuntimeException('Impossible de valider : ' . implode(' ', $err));
    $out = tx(function () use ($r, $slots, $from, $id, $tid) {
        $out = change_slots((int) $r['enrollment_id'], $slots, (int) $r['minutes'], false, $from);
        // nouvelles heures ajoutées aux disponibilités de l'enseignante si besoin
        $t = teachers_full()[$tid] ?? null;
        foreach ($slots as $sl) { $dm = slot_dur($sl, (int) $r['minutes']); if ($t && !in_dispo($t, (int) $sl['jour'], (int) $sl['debut'], $dm)) insert('availabilities', ['teacher_id' => $tid, 'weekday' => (int) $sl['jour'], 'start_min' => (int) $sl['debut'], 'end_min' => (int) $sl['debut'] + $dm]); }
        update('slot_requests', $id, ['status' => SR_OK, 'decided_at' => now_utc()]);
        return $out;
    });
    notify('enseignant', $tid, 'Changement de créneau validé', ($e['code'] ?? '') . ' : ' . slots_text($slots) . ' à partir du ' . fd($from), url('prof'), 'creneau');
    $ids = $e['group_id'] ? array_map(fn($m) => (int) $m['id'], group_members((int) $e['group_id'])) : [(int) $e['id']];
    foreach ($ids as $eid2) { $fid = (int) val('SELECT st.family_id FROM enrollments en JOIN students st ON st.id = en.student_id WHERE en.id = ?', [$eid2]); if ($fid) notify('famille', $fid, 'Nouveaux horaires de cours', slots_text($slots) . ' à partir du ' . fd($from), url('famille/seances'), 'creneau'); }
    audit('creneau_valide', ($e['code'] ?? '') . ' · ' . slots_text($slots) . ' dès le ' . fd($from));
    return 'Changement validé : ' . implode(' · ', $out);
}

/* ---------- demandes de la famille : changer de créneau ou d'enseignante ---------- */
const CH_MOTIFS = ['Horaires', 'Pédagogie', 'Entente', 'Préférence homme / femme', 'Autre'];
/** L'inscription vue comme une demande, pour la recherche de créneaux (formation, public, niveau, rythme…). */
function enrollment_as_request(int $eid): array
{
    $e = row('SELECT e.*, st.name sn, st.age, st.gender, st.audience, st.tz, f.phone FROM enrollments e JOIN students st ON st.id = e.student_id LEFT JOIN families f ON f.id = st.family_id WHERE e.id = ?', [$eid]);
    if (!$e) throw new RuntimeException('Inscription introuvable.');
    $last = row('SELECT * FROM requests WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $slots = $sch ? (json_decode((string) $sch['slots'], true) ?: []) : [];
    return [
        'id' => 0, 'kind' => 'nouvelle', 'status' => DEM_NOUVELLE, 'student_id' => (int) $e['student_id'], 'name' => $e['sn'], 'phone' => (string) $e['phone'],
        'course_id' => (int) $e['course_id'], 'course_label' => (string) (courses()[(int) $e['course_id']]['name'] ?? ''), 'topics' => (string) ($last['topics'] ?? ''),
        'type' => $e['type'], 'level' => $e['level'], 'audience' => $e['audience'], 'age' => $e['age'], 'gender' => $e['gender'],
        'minutes' => (int) ($sch['minutes'] ?? 60), 'sessions_week' => max(1, count($slots)), 'offset_min' => (int) ($last['offset_min'] ?? offset_vs_alger(tz_from_tel((string) $e['phone']))),
        'days' => '', 'wish_ranges' => '', 'wish_min' => null, 'options' => '[]', 'choice' => 0,
    ];
}
/** La famille demande un changement (créneau ou enseignante) pour un de ses cours. */
function create_family_change(int $eid, int $fid, string $kind, array $d): string
{
    $e = row('SELECT e.*, st.family_id FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?', [$eid]);
    if (!$e || (int) $e['family_id'] !== $fid || $e['status'] !== 'Active') throw new RuntimeException('Cours introuvable.');
    if (!in_array($kind, ['creneau', 'enseignant'], true)) throw new RuntimeException('Demande inconnue.');
    $ids = $e['group_id'] ? array_map(fn($m) => (int) $m['id'], group_members((int) $e['group_id'])) : [$eid];
    if (val('SELECT id FROM slot_requests WHERE enrollment_id IN (' . implode(',', $ids) . ') AND status = ?', [SR_ATTENTE])) throw new RuntimeException('Une demande de changement est déjà en cours pour ce cours : l\'institut vous répond bientôt.');
    $from = (string) ($d['from'] ?? '');
    if ($from <= today()) $from = add_days(today(), 7);
    $row = ['enrollment_id' => $eid, 'teacher_id' => (int) $e['teacher_id'], 'slots' => '[]', 'minutes' => (int) (val('SELECT minutes FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]) ?: 60),
        'from_date' => $from, 'reason' => mb_substr(trim((string) ($d['reason'] ?? '')), 0, 500), 'status' => SR_ATTENTE, 'created_at' => now_utc(), 'who' => 'famille', 'kind' => $kind, 'family_id' => $fid];
    if ($kind === 'creneau') {
        $off = enrollment_as_request($eid)['offset_min'];
        $days = array_values(array_unique(array_filter(array_map('intval', (array) ($d['days'] ?? [])), fn($j) => $j >= 0 && $j <= 6)));
        $a = to_min((string) ($d['start'] ?? '')); $b = to_min((string) ($d['end'] ?? ''));
        if (!$days) throw new RuntimeException('Cochez au moins un jour.');
        if ($a === null || $b === null || $b - $a < 30) throw new RuntimeException('Indiquez une plage horaire d\'au moins 30 minutes.');
        $row['days'] = implode(',', $days);
        $row['wish_ranges'] = ($a - $off) . '-' . ($b - $off);   // enregistrée à l'heure d'Alger
    } else {
        $cat = (string) ($d['reason_cat'] ?? '');
        if (!in_array($cat, CH_MOTIFS, true)) throw new RuntimeException('Choisissez un motif.');
        $row['reason_cat'] = $cat;
        $row['keep_slots'] = !empty($d['keep_slots']) ? 1 : 0;
    }
    insert('slot_requests', $row);
    notify_admins($kind === 'creneau' ? 'Changement de créneau demandé par une famille' : 'Changement d\'enseignante demandé', $e['code'] . ' · à partir du ' . fd($from), url('admin/creneaux'), 'creneau');
    audit('changement_famille', $e['code'] . ' · ' . $kind);
    return 'Demande envoyée à l\'institut : vous serez prévenu(e) de sa réponse.';
}
/** Propositions pour une demande de la famille : [index => option] (même enseignante d'abord pour un créneau ; autres enseignantes pour un changement d'enseignante). */
function family_change_options(array $r): array
{
    $q = enrollment_as_request((int) $r['enrollment_id']);
    $cur = (int) $r['teacher_id'];
    if ($r['kind'] === 'creneau') { $q['days'] = (string) $r['days']; $q['wish_ranges'] = (string) $r['wish_ranges']; }
    elseif ($r['keep_slots']) {   // garder les mêmes horaires si possible
        $sl = enrollment_slots((int) $r['enrollment_id']);
        $q['days'] = implode(',', array_unique(array_map(fn($s) => (int) $s['jour'], $sl)));
        $q['wish_ranges'] = implode(',', array_map(fn($s) => (int) $s['jour'] . ':' . (int) $s['debut'] . '-' . ((int) $s['debut'] + slot_dur($s, (int) $q['minutes'])), $sl));
    }
    $opts = compute_options($q)['options'];
    if ($r['kind'] === 'enseignant') $opts = array_values(array_filter($opts, fn($o) => (int) $o['tid'] !== $cur));
    else usort($opts, fn($a, $b) => ((int) $a['tid'] !== $cur) <=> ((int) $b['tid'] !== $cur));
    return array_slice($opts, 0, 6);
}
/** Change l'enseignante (et les créneaux) d'une inscription ou de tout son groupe à partir d'une date ; les séances pointées restent à l'ancienne. */
function change_teacher_slots(int $eid, int $tid, array $slots, int $minutes, string $from): array
{
    $e = row('SELECT * FROM enrollments WHERE id = ?', [$eid]);
    $gid = $e['group_id'] ? (int) $e['group_id'] : null;
    $ids = $gid ? array_map(fn($m) => (int) $m['id'], group_members($gid)) : [$eid];
    $old = (int) $e['teacher_id'];
    return tx(function () use ($ids, $tid, $slots, $minutes, $from, $gid, $old, $e) {
        $n = 0;
        foreach ($ids as $id) { update('enrollments', $id, ['teacher_id' => $tid]); $n += reslot_enrollment($id, $slots, $minutes, $tid, false, $from); }
        if ($gid) update('class_groups', $gid, ['teacher_id' => $tid, 'slots' => json_encode($slots), 'minutes' => $minutes]);
        audit('enseignante_changee', $e['code'] . ($gid ? ' (groupe)' : '') . ' · ' . teacher_name($old) . ' → ' . teacher_name($tid) . ' dès le ' . fd($from));
        return ['Nouvelle enseignante : ' . teacher_name($tid) . ' · ' . slots_text($slots), "$n séance(s) recalculée(s) à partir du " . fd($from)];
    });
}
/** Décision sur une demande de la famille : option choisie (créneaux + enseignante) ou refus avec message. */
function decide_family_change(int $id, bool $ok, int $opt = 0, string $why = '', string $from = ''): string
{
    $r = row('SELECT * FROM slot_requests WHERE id = ?', [$id]);
    if (!$r || $r['status'] !== SR_ATTENTE || $r['who'] !== 'famille') throw new RuntimeException('Demande introuvable ou déjà traitée.');
    $e = row('SELECT * FROM enrollments WHERE id = ?', [(int) $r['enrollment_id']]);
    $fid = (int) $r['family_id'];
    if (!$ok) {
        update('slot_requests', $id, ['status' => SR_REFUS, 'admin_reason' => mb_substr(trim($why), 0, 500), 'decided_at' => now_utc()]);
        if ($fid) notify('famille', $fid, 'Réponse à votre demande de changement', $why !== '' ? $why : 'Votre demande n\'a pas pu être acceptée.', url('famille'), 'changement');
        audit('changement_famille_refuse', ($e['code'] ?? '') . ($why !== '' ? ' · ' . $why : ''));
        return 'Demande refusée : la famille voit votre réponse dans son espace.';
    }
    $o = family_change_options($r)[$opt] ?? null;
    if (!$o) throw new RuntimeException('Option introuvable : rechargez la page.');
    $from = $from !== '' && $from > today() ? $from : max((string) $r['from_date'], add_days(today(), 1));
    $tid = (int) $o['tid']; $old = (int) $e['teacher_id'];
    $slots = array_map(fn($s) => array_intersect_key($s, ['jour' => 1, 'debut' => 1, 'duree' => 1]), $o['slots']);
    $out = $tid === $old ? change_slots((int) $e['id'], $slots, (int) $r['minutes'], false, $from) : change_teacher_slots((int) $e['id'], $tid, $slots, (int) $r['minutes'], $from);
    update('slot_requests', $id, ['status' => SR_OK, 'slots' => json_encode($slots), 'new_teacher_id' => $tid, 'decided_at' => now_utc()]);
    $sn = (string) val('SELECT st.name FROM students st WHERE st.id = ?', [(int) $e['student_id']]);
    if ($tid !== $old) {
        // l'ancienne enseignante est prévenue sans le motif
        notify('enseignant', $old, 'Changement d\'élève', $sn . ' ne fera plus partie de vos cours à partir du ' . fd($from) . '.', url('prof/eleves'), 'changement');
        notify('enseignant', $tid, 'Nouvel élève', $sn . ' : ' . slots_text($slots) . ' à partir du ' . fd($from), url('prof/eleves'), 'changement');
    } else notify('enseignant', $tid, 'Nouveaux horaires', $sn . ' : ' . slots_text($slots) . ' à partir du ' . fd($from), url('prof'), 'changement');
    $ids = $e['group_id'] ? array_map(fn($m) => (int) $m['id'], group_members((int) $e['group_id'])) : [(int) $e['id']];
    foreach ($ids as $x) { $f2 = (int) val('SELECT st.family_id FROM enrollments en JOIN students st ON st.id = en.student_id WHERE en.id = ?', [$x]); if ($f2) notify('famille', $f2, 'Votre cours change', slots_text($slots) . ($tid !== $old ? ' avec ' . teacher_name($tid) : '') . ' à partir du ' . fd($from), url('famille/seances'), 'changement'); }
    audit('changement_famille_valide', ($e['code'] ?? '') . ' · ' . slots_text($slots) . ' · ' . teacher_name($tid));
    return 'Changement validé : ' . implode(' · ', $out);
}
/** Dernière demande de changement d'un cours (pour l'espace famille). */
function last_family_change(int $eid): ?array
{
    $e = row('SELECT group_id FROM enrollments WHERE id = ?', [$eid]);
    $ids = $e && $e['group_id'] ? array_map(fn($m) => (int) $m['id'], group_members((int) $e['group_id'])) : [$eid];
    return row("SELECT * FROM slot_requests WHERE enrollment_id IN (" . implode(',', $ids) . ") AND who = 'famille' ORDER BY id DESC LIMIT 1") ?: null;
}

/** Doublons possibles avant validation : une autre demande (non classée) ou une inscription en cours, même élève et même formation. */
function request_duplicates(array $r): array
{
    if (($r['kind'] ?? '') === 'renouvellement' || trim((string) $r['name']) === '') return [];
    $out = [];
    foreach (rows("SELECT code, status FROM requests WHERE id <> ? AND course_id = ? AND LOWER(name) = LOWER(?) AND status NOT IN (?, ?) AND (kind IS NULL OR kind <> 'renouvellement')", [$r['id'], $r['course_id'], trim((string) $r['name']), DEM_CLASSEE, DEM_REFUS]) as $x)
        $out[] = 'la demande ' . $x['code'] . ' (' . $x['status'] . ')';
    foreach (rows("SELECT e.code, e.status FROM enrollments e JOIN students s ON s.id = e.student_id WHERE e.course_id = ? AND LOWER(s.name) = LOWER(?) AND e.status IN ('Actif', 'Pause')", [$r['course_id'], trim((string) $r['name'])]) as $x)
        $out[] = "l'inscription " . $x['code'] . ' (' . $x['status'] . ')';
    return $out;
}

/** Import en lot de supports « lien » dans la bibliothèque d'une formation : lignes « collection ; titre ; lien » (CSV). Déjà présents (même lien) : ignorés. */
function import_supports(int $courseId, string $csv, int $adminId): string
{
    if ($courseId && !isset(courses()[$courseId])) throw new RuntimeException('Choisissez la formation.');
    $byName = [];
    foreach (courses() as $cid => $cc) $byName[mb_strtolower(trim($cc['name']))] = $cid;
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
    $lines = preg_split('/\r\n|\r|\n/', $csv);
    $added = 0; $skipped = 0; $bad = [];
    if (count($lines) > 1200) throw new RuntimeException('Fichier trop long (1 200 lignes au plus).');
    $per = [];
    tx(function () use ($lines, $courseId, $adminId, $byName, &$added, &$skipped, &$bad, &$per) {
        foreach ($lines as $i => $line) {
            if (trim($line) === '') continue;
            $sep = substr_count($line, ';') >= 2 ? ';' : (substr_count($line, "\t") >= 2 ? "\t" : ',');
            $c = array_map('trim', str_getcsv($line, $sep));
            if (count($c) < 3) { $bad[] = $i + 1; continue; }
            [$coll, $title, $url] = $c;
            $cid = $courseId;
            if (!empty($c[3])) {   // 4e colonne facultative : nom de la formation
                $cid = $byName[mb_strtolower($c[3])] ?? 0;
                if (!$cid) { $bad[] = ($i + 1) . ' (formation « ' . $c[3] . ' » inconnue)'; continue; }
            }
            if (!$cid) { $bad[] = ($i + 1) . ' (sans formation)'; continue; }
            if (!preg_match('#^https?://[^\s]+$#i', $url)) { if ($i > 0) $bad[] = $i + 1; continue; }   // la ligne d'en-tête est ignorée sans bruit
            if ($title === '') { $bad[] = $i + 1; continue; }
            if (val("SELECT 1 FROM supports WHERE scope = 'formation' AND course_id = ? AND url = ?", [$cid, $url])) { $skipped++; continue; }
            $per[$cid] = ($per[$cid] ?? 0) + 1;
            insert('supports', ['scope' => 'formation', 'course_id' => $cid, 'title' => mb_substr($title, 0, 255), 'note' => $coll !== '' ? mb_substr('Collection : ' . $coll, 0, 500) : null,
                'url' => mb_substr($url, 0, 500), 'author_role' => 'admin', 'author_id' => $adminId, 'created_at' => now_utc()]);
            $added++;
        }
    });
    $where = implode(', ', array_map(fn($cid, $n) => courses()[$cid]['name'] . ' (' . $n . ')', array_keys($per), $per));
    audit('supports_importes', $where . ' · ' . $skipped . ' déjà présent(s)');
    return $added . ' support(s) ajouté(s)' . ($where ? ' : ' . $where : '') . ($skipped ? ', ' . $skipped . ' déjà présent(s) ignoré(s)' : '') . ($bad ? '. Lignes non reconnues : ' . implode(', ', array_slice($bad, 0, 15)) : '') . '.';
}

/** Déplace des supports de la bibliothèque vers une autre formation : cases cochées et/ou toute une collection (note « Collection : … »). */
function move_supports(int $courseId, array $ids, string $collection = '', ?int $fromCourse = null): string
{
    if (!isset(courses()[$courseId])) throw new RuntimeException('Choisissez la formation de destination.');
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $n = 0;
    tx(function () use ($courseId, $ids, $collection, $fromCourse, &$n) {
        foreach ($ids as $id) $n += q("UPDATE supports SET course_id = ? WHERE id = ? AND scope = 'formation' AND course_id <> ?", [$courseId, $id, $courseId])->rowCount();
        if ($collection !== '') {
            $sql = "UPDATE supports SET course_id = ? WHERE scope = 'formation' AND note = ? AND course_id <> ?"; $par = [$courseId, 'Collection : ' . $collection, $courseId];
            if ($fromCourse) { $sql .= ' AND course_id = ?'; $par[] = $fromCourse; }
            $n += q($sql, $par)->rowCount();
        }
    });
    if (!$n) throw new RuntimeException('Aucun support déplacé : cochez des supports ou choisissez une collection (déjà dans cette formation ?).');
    audit('supports_deplaces', $n . ' vers ' . courses()[$courseId]['name']);
    return $n . ' support(s) déplacé(s) vers « ' . courses()[$courseId]['name'] . ' ».';
}
