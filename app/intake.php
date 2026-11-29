<?php
/* Création des demandes : formulaires Google, formulaire public, espace famille, saisie manuelle. */
require_once APP . '/bootstrap.php';

function parse_minutes_text(string $t): ?int
{
    $t = norm($t);
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*h(?:eures?)?\s*(\d{1,2})?/', $t, $m)) return (int) round(num($m[1]) * 60) + (int) ($m[2] ?? 0);
    if (preg_match('/(\d+)\s*min/', $t, $m)) return (int) $m[1];
    return null;
}
function parse_days_text(string $t): array
{
    $n = norm($t);
    $out = [];
    foreach (JOURS as $i => $j) if (str_contains($n, norm($j))) $out[] = $i;
    return $out;
}
function parse_hour_text(string $t): ?int
{
    $n = norm($t);
    if (preg_match('/(\d{1,2})\s*(?:h|:)\s*(\d{2})?/', $n, $m) && (int) $m[1] < 24) return (int) $m[1] * 60 + (int) ($m[2] ?? 0);
    if (str_contains($n, 'soir')) return 19 * 60;
    if (str_contains($n, 'matin')) return 10 * 60;
    if (str_contains($n, 'apres-midi') || str_contains($n, 'apres midi')) return 15 * 60;
    return null;
}
function parse_type_text(string $t): string
{
    $n = norm($t);
    if (str_contains($n, 'bin')) return 'Binôme';
    if (str_contains($n, 'group') || str_contains($n, 'collect')) return 'Collectif';
    return 'Individuel';
}
function match_option(string $v, array $choices): string
{
    foreach ($choices as $c) if (norm($c) === norm($v) || str_starts_with(norm($v), norm($c))) return $c;
    return trim($v);
}
/** « Coran - Règles du Tajwid, Coran -Amélioration de la récitation » → formations connues du catalogue. */
function parse_courses_text(string $t): array
{
    $out = [];
    foreach (preg_split('/\s*[,;\n]\s*/', $t) as $item) {
        $item = trim($item);
        if ($item === '') continue;
        $parts = preg_split('/\s+-\s*|\s*-\s+/', $item);
        $label = trim(end($parts));
        $c = course_by_label($label) ?? course_by_label($item);
        $out[] = ['label' => $c['name'] ?? $label, 'course_id' => $c['id'] ?? null];
    }
    return $out;
}

/** Enregistre une demande et calcule ses créneaux. Renvoie l'id, ou null si la clé source existe déjà. */
/** Champs d'une demande calculés depuis une saisie (élève, formation et ses parties, rythme, disponibilités converties en heure de l'institut). */
function request_fields(array $f): array
{
    $alert = null;
    $phone = norm_tel((string) ($f['phone'] ?? ''), $alert);
    $course = !empty($f['course_id']) ? (courses()[(int) $f['course_id']] ?? null) : course_by_label((string) ($f['course_label'] ?? ''));
    // Fuseau : celui du navigateur (formulaire en ligne) s'il est valide, sinon celui déduit de l'indicatif.
    $tz = (!empty($f['tz']) && in_array($f['tz'], timezone_identifiers_list(), true)) ? $f['tz'] : tz_from_tel($phone);
    $offset = offset_vs_ref($tz);
    $wishLocal = $f['wish_min'] ?? null;
    // Plages horaires (heure de l'élève) → heure de l'institut. [début, fin] = tous les jours ; [jour, début, fin] = ce jour-là.
    $ro = !empty($f['wish_is_ref']) ? 0 : $offset;
    $ranges = normalize_ranges($f['ranges'] ?? [], $ro);
    if ($ranges && $wishLocal === null) { $r0 = end($f['ranges']); $wishLocal = (int) ((count($r0) === 3 ? $r0[1] + $r0[2] : $r0[0] + $r0[1]) / 2); }
    $rangeDays = array_values(array_unique(array_filter(array_column($ranges, 0), fn($d) => $d !== null)));
    if ($rangeDays && empty($f['days'])) { sort($rangeDays); $f['days'] = $rangeDays; }
    // Plusieurs parties d'une même formation : une seule demande.
    $topics = array_values(array_filter(array_map('intval', (array) ($f['topics'] ?? [])), fn($id) => isset(courses()[$id])));
    if ($topics && !$course) $course = courses()[$topics[0]];
    if ($course && !$topics) $topics = [(int) $course['id']];
    $label = $course['name'] ?? trim((string) ($f['course_label'] ?? ''));
    if (count($topics) > 1) $label = (subjects()[(int) $course['subject_id']]['name'] ?? '') . ' : ' . topics_label($topics);
    // Prénom et nom séparés quand le formulaire les donne ; sinon découpés depuis le nom complet.
    $fn = trim((string) ($f['first_name'] ?? '')); $ln = trim((string) ($f['last_name'] ?? ''));
    if ($fn === '' && $ln === '') [$fn, $ln] = split_name((string) ($f['name'] ?? ''));
    $fullName = compose_name($fn, $ln) ?: trim((string) ($f['name'] ?? ''));
    return [
        'wish_ranges' => $ranges ? implode(',', array_map(fn($r) => ($r[0] === null ? '' : $r[0] . ':') . $r[1] . '-' . $r[2], $ranges)) : null,
        'topics' => count($topics) > 1 ? implode(',', $topics) : null,
        'name' => $fullName, 'first_name' => $fn, 'last_name' => $ln, 'phone' => $phone, 'email' => trim((string) ($f['email'] ?? '')), 'parent_name' => trim((string) ($f['parent_name'] ?? '')),
        'audience' => $f['audience'] ?? null, 'gender' => $f['gender'] ?? null, 'age' => ($f['age'] ?? '') !== '' && $f['age'] !== null ? (int) $f['age'] : null, 'level' => $f['level'] ?? null,
        'course_id' => $course['id'] ?? null, 'course_label' => mb_substr($label, 0, 190), 'type' => $f['type'] ?? 'Individuel',
        'sessions_week' => max(1, (int) ($f['sessions_week'] ?? 1)), 'minutes' => max(15, (int) ($f['minutes'] ?? 60)),
        'days' => implode(',', $f['days'] ?? []), 'wish_min' => $wishLocal === null ? null : ((int) $wishLocal - (!empty($f['wish_is_ref']) ? 0 : $offset) + 1440) % 1440,
        'offset_min' => $offset, 'wish_text' => $f['wish_text'] ?? null, 'alert' => $alert, 'trial' => !empty($f['trial']) ? 1 : 0,
    ];
}
/** Enregistre une demande et calcule ses créneaux. Renvoie l'id, ou null si la clé source existe déjà. */
function create_request(array $f, string $source, ?string $sourceKey = null, ?string $receivedAt = null): ?int
{
    if ($sourceKey && val('SELECT id FROM requests WHERE source_key = ?', [$sourceKey])) return null;
    $row = request_fields($f) + [
        'kind' => 'nouvelle', 'source' => $source, 'source_key' => $sourceKey, 'received_at' => $receivedAt ?: now_utc(), 'status' => DEM_NOUVELLE,
        'discount' => 0, 'raw' => isset($f['raw']) ? json_encode($f['raw'], JSON_UNESCAPED_UNICODE) : null, 'history' => date('d/m H:i') . " reçue ($source)",
    ];
    if (!empty($f['family_id'])) $row['family_id'] = (int) $f['family_id'];
    if (!empty($f['student_id'])) $row['student_id'] = (int) $f['student_id'];   // élève déjà connu : repris tel quel à la validation
    [$id] = insert_coded('requests', 'DEM', $row);
    refresh_request($id);
    foreach (group_partners($row + ['id' => $id]) as $p) refresh_request((int) $p['id']);   // une demande compatible de la même famille vient d'arriver : elles peuvent former le groupe
    audit('demande', "DEM #$id $source " . $row['name']);
    return $id;
}

/* ---------- modifier ou supprimer une demande (avant l'inscription) ---------- */
const DEM_MODIFIABLES = [DEM_NOUVELLE, DEM_PROPOSE, DEM_ATTENTE, DEM_CLASSEE, DEM_REFUS];
function request_editable(array $r): bool { return $r['kind'] === 'nouvelle' && in_array($r['status'], DEM_MODIFIABLES, true); }
/** Met à jour une demande : le créneau choisi est oublié et les propositions recalculées. */
function update_request(int $id, array $f): string
{
    $r = row('SELECT * FROM requests WHERE id = ?', [$id]);
    if (!$r) throw new RuntimeException('Demande introuvable.');
    if (!request_editable($r)) throw new RuntimeException($r['status'] === DEM_INSCRITE ? "Cette demande est déjà inscrite : modifiez l'inscription elle-même (Élèves → l'inscription)." : 'Cette demande ne peut plus être modifiée.');
    $fields = request_fields($f) + ['status' => DEM_NOUVELLE, 'choice' => null, 'options' => null, 'hours' => null,
        'history' => trim(($r['history'] ?? '') . "\n" . date('d/m H:i') . ' modifiée')];
    update('requests', $id, $fields);
    refresh_request($id);
    audit('demande_modifiee', 'DEM ' . $r['code'] . ' ' . $fields['name']);
    return 'Demande ' . $r['code'] . ' modifiée : créneaux recalculés.' . ($r['status'] === DEM_PROPOSE ? ' Le message de proposition déjà envoyé n\'est plus valable : renvoyez la nouvelle proposition.' : '');
}
function delete_request(int $id): string
{
    $r = row('SELECT * FROM requests WHERE id = ?', [$id]);
    if (!$r) throw new RuntimeException('Demande introuvable.');
    if ($r['status'] === DEM_INSCRITE || $r['enrollment_id'] && $r['kind'] === 'nouvelle') throw new RuntimeException("Cette demande a donné une inscription : supprimez d'abord l'inscription (si aucune séance n'a eu lieu), ou laissez la demande comme trace.");
    if ($r['kind'] === 'renouvellement' && $r['status'] === DEM_INSCRITE) throw new RuntimeException('Ce renouvellement est validé : supprimez plutôt le forfait créé.');
    q('DELETE FROM trials WHERE request_id = ? AND status <> ?', [$id, ST_FAITE]);   // essais prévus ou annulés : supprimés ; essais faits : gardés pour la paie
    q('UPDATE trials SET request_id = NULL WHERE request_id = ?', [$id]);
    q('DELETE FROM requests WHERE id = ?', [$id]);
    audit('demande_supprimee', 'DEM ' . $r['code'] . ' ' . $r['name'] . ' (' . $r['status'] . ')');
    return 'Demande ' . $r['code'] . ' (' . $r['name'] . ') supprimée.';
}
/** Valeurs d'une demande au format du formulaire de saisie (pour la modifier). Disponibilités rendues en heure de l'institut. */
function request_to_form(array $r): array
{
    [$sf, $sl] = $r['first_name'] !== null || $r['last_name'] !== null ? [(string) $r['first_name'], (string) $r['last_name']] : split_name((string) $r['name']);
    $old = ['name' => $r['name'], 'first_name' => $sf, 'last_name' => $sl, 'phone' => $r['phone'], 'email' => $r['email'], 'parent_name' => $r['parent_name'], 'age' => (string) ($r['age'] ?? ''),
        'gender' => $r['gender'], 'audience' => $r['audience'], 'wish_text' => $r['wish_text'], 'wish_tz' => 'ref', 'trial' => !empty($r['trial']) ? '1' : ''];
    $topics = request_topics($r);
    if ($topics) {
        $sid = (int) courses()[$topics[0]]['subject_id'];
        $old['f'][$sid] = ['topics' => array_map('strval', $topics), 'level' => $r['level'], 'type' => $r['type'], 'sessions' => (string) $r['sessions_week'], 'minutes' => (string) $r['minutes']];
    }
    $days = $r['days'] !== null && $r['days'] !== '' ? array_map('intval', explode(',', $r['days'])) : [];
    foreach (parse_ranges($r['wish_ranges'] ?? null) as [$d, $a, $b]) {
        foreach ($d === null ? ($days ?: range(0, 6)) : [$d] as $dd) {
            $a2 = (($a % 1440) + 1440) % 1440; $b2 = min(1439, $a2 + ($b - $a));
            // une seule plage d'heures précises par jour dans le formulaire : on garde la plus large
            $cur = $old['j'][$dd] ?? null;
            if (!$cur || to_min($cur['a']) - to_min($cur['de']) < $b2 - $a2) $old['j'][$dd] = ['on' => '1', 'de' => hm($a2), 'a' => hm($b2)];
        }
    }
    if (!$r['wish_ranges']) foreach ($days as $dd) $old['j'][$dd] = ['on' => '1'] + ($r['wish_min'] !== null ? ['de' => hm((int) $r['wish_min']), 'a' => hm(min(1439, (int) $r['wish_min'] + (int) $r['minutes']))] : []);
    return $old;
}

/** Convertit des plages (heure de l'élève) vers l'heure de l'institut, rattache au bon jour si l'heure passe minuit, et fusionne les plages qui se touchent. */
function normalize_ranges(array $in, int $offset): array
{
    $by = [];
    foreach ($in as $r) {
        [$d, $a, $b] = count($r) === 3 ? [(int) $r[0], (int) $r[1], (int) $r[2]] : [null, (int) $r[0], (int) $r[1]];
        if ($b <= $a) continue;
        $a -= $offset; $b -= $offset;
        if ($d !== null) { if ($a < 0) { $a += 1440; $b += 1440; $d = ($d + 6) % 7; } elseif ($a >= 1440) { $a -= 1440; $b -= 1440; $d = ($d + 1) % 7; } }
        $by[$d === null ? 'x' : $d][] = [$a, $b];
    }
    $out = [];
    foreach ($by as $d => $list) {
        usort($list, fn($x, $y) => $x[0] <=> $y[0]);
        $cur = null;
        foreach ($list as $r) {
            if ($cur && $r[0] <= $cur[1]) { $cur[1] = max($cur[1], $r[1]); continue; }
            if ($cur) $out[] = [$d === 'x' ? null : (int) $d, $cur[0], $cur[1]];
            $cur = $r;
        }
        if ($cur) $out[] = [$d === 'x' ? null : (int) $d, $cur[0], $cur[1]];
    }
    return $out;
}

/** Une ligne de réponse de formulaire Google (en-tête → valeur affichée). Renvoie le nombre de demandes créées. */
function intake_form_row(string $sheet, array $answers): int
{
    $get = function (string ...$names) use ($answers) {
        foreach ($names as $n) foreach ($answers as $k => $v) if (str_contains(norm((string) $k), norm($n))) return trim((string) $v);
        return '';
    };
    $exact = function (string $name) use ($answers) { foreach ($answers as $k => $v) if (norm((string) $k) === norm($name)) return trim((string) $v); return ''; };
    $ts = $get('horodateur', 'timestamp');
    $name = $get('nom et prenom', 'nom');
    if ($name === '' || $ts === '') return 0;
    $tsIso = preg_match('#(\d{2})/(\d{2})/(\d{4})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?#', $ts, $m) ? sprintf('%s-%s-%s %02d:%s:%s', $m[3], $m[2], $m[1], $m[4], $m[5], $m[6] ?? '00') : null;
    if ($tsIso && substr($tsIso, 0, 10) < (string) setting('date_demarrage', '2000-01-01')) return 0;
    $totalMin = parse_minutes_text($get("nombre d'heures", 'heures de cours')) ?? 60;
    $sem = (int) (preg_match('/\d+/', $get('nombre de seance', 'seances par semaine'), $mm) ? $mm[0] : 1) ?: 1;
    $minutes = max(30, (int) (round($totalMin / $sem / 15) * 15));
    $hourText = $get('disponibilites en heur', 'heure');
    $courses = parse_courses_text($get('choix du programme', 'programme', 'formation'));
    if (!$courses) $courses = [['label' => preg_replace('/^Inscription Cours\s*/i', '', $sheet), 'course_id' => null]];
    $keyBase = $sheet . '|' . ($tsIso ? preg_replace('/\D/', '', $tsIso) : md5($ts)) . '|' . norm($name);
    $n = 0;
    // Plusieurs parties d'une même matière (ex. Prière + Invocations) : une seule demande ; la clé reprend l'indice de la première.
    $grouped = [];
    foreach ($courses as $i => $c) {
        $sid = $c['course_id'] ? (int) (courses()[$c['course_id']]['subject_id'] ?? 0) : 0;
        $k = $sid ? "s$sid" : "x$i";
        if (!isset($grouped[$k])) $grouped[$k] = ['i' => $i, 'c' => $c, 'topics' => []];
        if ($c['course_id']) $grouped[$k]['topics'][] = (int) $c['course_id'];
    }
    foreach ($grouped as ['i' => $i, 'c' => $c, 'topics' => $topics]) {
        $id = create_request(['topics' => $topics] + [
            'name' => $name, 'email' => $get('adresse e-mail', 'e-mail', 'email'), 'phone' => $get('whatsapp', 'telephone'),
            'audience' => match_option($get("categorie d'age", 'public'), publics()), 'level' => match_option($get('niveau'), niveaux()),
            'gender' => match_option($get('genre'), GENRES), 'age' => preg_replace('/\D/', '', $exact('Âge')),
            'course_label' => $c['label'], 'course_id' => $c['course_id'], 'type' => parse_type_text($get('formule')),
            'sessions_week' => $sem, 'minutes' => $minutes, 'days' => parse_days_text($get('disponibilites en jours', 'jours')),
            'wish_min' => parse_hour_text($hourText), 'wish_text' => $hourText, 'raw' => $answers,
        ], 'Formulaire ' . preg_replace('/^Inscription Cours\s*/i', '', $sheet), "$keyBase|$i", $tsIso ? get_utc($tsIso) : null);
        if ($id) $n++;
    }
    return $n;
}
function get_utc(string $local): string
{
    return (new DateTimeImmutable($local, new DateTimeZone(tz_ref())))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** Champs communs du formulaire de demande (public, famille, administration). */
/** Plages horaires proposées dans les formulaires (heure locale de l'élève, en minutes). */
// Liste réglable dans Paramètres → Listes : plages() (app/lists.php).
function ranges_from_post(): array
{
    $out = [];
    foreach ((array) ($_POST['plages'] ?? []) as $k) if (isset(plages()[$k])) $out[] = [plages()[$k][1], plages()[$k][2]];
    return $out;
}
function request_from_post(): array
{
    $days = array_map('intval', (array) ($_POST['days'] ?? []));
    return [
        'name' => (string) post('name'), 'phone' => (string) post('phone'), 'email' => (string) post('email', ''), 'parent_name' => (string) post('parent_name', ''),
        'age' => post('age', ''), 'audience' => in_array(post('audience'), publics(), true) ? post('audience') : null,
        'gender' => in_array(post('gender'), GENRES, true) ? post('gender') : null, 'level' => in_array(post('level'), niveaux(), true) ? post('level') : null,
        'course_id' => (int) post('course_id'), 'type' => in_array(post('type'), types_actifs(), true) ? post('type') : 'Individuel',
        'sessions_week' => (int) post('sessions_week', 1), 'minutes' => (int) post('minutes', 60), 'days' => array_values(array_filter($days, fn($d) => $d >= 0 && $d < 7)),
        'ranges' => ranges_from_post(), 'wish_min' => post('wish') ? to_min((string) post('wish')) : (ranges_from_post() ? null : 18 * 60), 'wish_is_ref' => post('wish_tz') === 'ref', 'wish_text' => (string) post('wish_text', ''),
    ];
}
function request_form_fields(array $opts = []): string
{
    $courses = '';
    $bySubject = [];
    foreach (courses() as $c) $bySubject[$c['subject']][] = $c;
    foreach ($bySubject as $s => $cs) {
        $courses .= '<optgroup label="' . e($s) . '">';
        foreach ($cs as $c) $courses .= '<option value="' . $c['id'] . '">' . e($c['name']) . '</option>';
        $courses .= '</optgroup>';
    }
    $who = $opts['who'] ?? '<label class="f">Nom et prénom de l\'élève<input name="name" required maxlength="120"></label>
        <label class="f">WhatsApp (avec indicatif)<input name="phone" required placeholder="+33 6 12 34 56 78" inputmode="tel"></label>
        <label class="f">E-mail<input type="email" name="email"></label>
        <label class="f">Parent (si l\'élève est un enfant)<input name="parent_name"></label>';
    $days = '';
    foreach (JOURS as $i => $j) $days .= '<label class="c"><input type="checkbox" name="days[]" value="' . $i . '"> ' . $j . '</label>';
    $plages = '';
    foreach (plages() as $k => [$l, $a, $b]) $plages .= '<label class="c"><input type="checkbox" name="plages[]" value="' . $k . '"> ' . e($l) . ' (' . (int) ($a / 60) . '–' . (int) ($b / 60) . ' h)</label>';
    $tzChoice = !empty($opts['ref_choice']) ? '<label class="f">Heure exprimée en<select name="wish_tz"><option value="local">heure de l\'élève</option><option value="ref">' . heure_ref() . '</option></select></label>' : '';
    return '<div class="form">' . $who . '
      <label class="f">Âge<input type="number" name="age" min="3" max="99"></label>
      <label class="f">Public<select name="audience">' . options_html(publics()) . '</select></label>
      <label class="f">Genre<select name="gender">' . options_html(GENRES, null, true) . '</select></label>
      <label class="f">Formation<select name="course_id" required>' . $courses . '</select></label>
      <label class="f">Niveau<select name="level">' . options_html(niveaux()) . '</select></label>
      <label class="f">Type de cours<select name="type">' . options_html(types_actifs()) . '</select></label>
      <label class="f">Séances par semaine<select name="sessions_week">' . options_html([1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5'], 2) . '</select></label>
      <label class="f">Durée d\'une séance<select name="minutes">' . options_html([30 => '30 min', 45 => '45 min', 60 => '1 h', 90 => '1 h 30', 120 => '2 h'], 60) . '</select></label>
      <label class="f">Heure souhaitée<input type="time" name="wish"></label>' . $tzChoice . '
      <div class="wide"><div class="eyebrow" style="margin-bottom:6px">Ou moments possibles (plusieurs choix)</div><div class="checks">' . $plages . '</div></div>
      <div class="wide"><div class="eyebrow" style="margin-bottom:6px">Jours souhaités</div><div class="checks">' . $days . '</div></div>
      <label class="f wide">Précisions (facultatif)<input name="wish_text" maxlength="250" placeholder="Ex. : mercredi seulement après 17 h"></label>
    </div>';
}

/* =================== formations et disponibilités (formulaire en ligne, espace famille, saisie) =================== */

function chip_input(string $type, string $name, string $value, string $label, bool $checked, string $extra = ''): string
{
    return '<label class="ch"><input type="' . $type . '" name="' . e($name) . '" value="' . e($value) . '"' . ($checked ? ' checked' : '') . $extra . '><span>' . $label . '</span></label>';
}
function courses_by_subject(): array
{
    $by = [];
    foreach (courses() as $c) $by[(int) $c['subject_id']][] = $c;
    return $by;
}

/** Formations choisies : [sid => [topics, level, type, sessions_week, minutes]]. Plusieurs parties d'une même matière = une formation. */
function posted_formations(): array
{
    $bySubject = courses_by_subject();
    $out = [];
    foreach ((array) ($_POST['f'] ?? []) as $sid => $f) {
        $sid = (int) $sid;
        if (!isset($bySubject[$sid]) || !is_array($f)) continue;
        $valid = array_map(fn($c) => (int) $c['id'], $bySubject[$sid]);
        $topics = array_values(array_intersect($valid, array_map('intval', (array) ($f['topics'] ?? []))));
        if (!$topics) continue;
        $out[$sid] = ['topics' => $topics, 'level' => in_array($f['level'] ?? '', niveaux(), true) ? $f['level'] : 'Débutant',
            'type' => in_array($f['type'] ?? '', types_actifs(), true) ? $f['type'] : 'Individuel',
            'sessions_week' => min(7, max(1, (int) ($f['sessions'] ?? 1))), 'minutes' => in_array((int) ($f['minutes'] ?? 60), [30, 45, 60, 90, 120], true) ? (int) ($f['minutes'] ?? 60) : 60];
    }
    return $out;
}
/** Disponibilités : [[jour, début, fin], …] dans l'heure saisie. Un jour coché sans précision = toute la journée (5 h – 22 h). */
function posted_dispos(): array
{
    $out = [];
    foreach ((array) ($_POST['j'] ?? []) as $d => $j) {
        $d = (int) $d;
        if ($d < 0 || $d > 6 || !is_array($j) || empty($j['on'])) continue;
        $n = 0;
        foreach ((array) ($j['m'] ?? []) as $k) if (isset(plages()[$k])) { $out[] = [$d, plages()[$k][1], plages()[$k][2]]; $n++; }
        $a = to_min((string) ($j['de'] ?? '')); $b = to_min((string) ($j['a'] ?? ''));
        if ($a !== null && $b !== null && $b > $a) { $out[] = [$d, $a, $b]; $n++; }
        if (!$n) $out[] = [$d, 5 * 60, 22 * 60];
    }
    return $out;
}
/** Crée une demande par formation choisie. $base : élève, contact, disponibilités. Renvoie [ids, libellés]. */
function create_requests_for(array $forms, array $base, string $source): array
{
    $ids = []; $labels = [];
    foreach ($forms as $sid => $f) {
        $id = create_request(['topics' => $f['topics'], 'course_id' => $f['topics'][0]] + $f + $base, $source);
        if ($id) $ids[] = $id;
        $labels[] = count($f['topics']) > 1 ? subjects()[$sid]['name'] . ' (' . topics_label($f['topics']) . ')' : courses()[$f['topics'][0]]['name'];
    }
    if ($ids) notify_admins('Nouvelle demande : ' . ($base['name'] ?? ''), implode(', ', $labels) . ($source ? ' · ' . $source : ''), 'index.php?p=admin/demandes&id=' . $ids[0], 'req' . $ids[0]);
    return [$ids, $labels];
}
function dispos_base(array $dispos): array
{
    return ['ranges' => $dispos, 'days' => array_values(array_unique(array_column($dispos, 0)))];
}
/** Case « séance d'essai » des formulaires (rien si l'option est désactivée dans les réglages). Jamais cochée d'avance, texte sobre. */
function trial_checkbox(bool $checked = false, string $who = 'famille'): string
{
    if (!trials_enabled()) return '';
    if ($who !== 'admin' && setting('essai_formulaire', '1') !== '1') return '';   // case masquée : seule l'administration programme les essais
    $prix = (float) setting('prix_essai', '0');
    if ($who === 'admin') return '<label class="c"><input type="checkbox" name="trial" value="1"' . ($checked ? ' checked' : '') . '> <span>La famille souhaite d\'abord une séance d\'essai de ' . trial_minutes() . ' min'
        . ' <small class="muted">(un seul essai offert par élève, réservé aux nouveaux élèves ; les suivants sont payants)</small></span></label>';
    return '<label class="c trial-opt"><input type="checkbox" name="trial" value="1"' . ($checked ? ' checked' : '') . '> <span>Séance d\'essai de ' . trial_minutes() . ' minutes avant de m\'inscrire <small class="muted">(facultatif)</small>'
        . '<br><small class="muted">' . ($prix > 0 ? 'Participation : ' . e(money_short($prix)) . '. ' : '') . 'Une seule séance d\'essai ' . ($prix > 0 ? '' : 'offerte ') . 'par élève, réservée aux nouveaux élèves'
        . '. Un essai supplémentaire (autre formation) est payant, au tarif du cours.</small></span></label>';
}
/** Garçon au-delà de l'âge maximum fixé dans les réglages : message, ou null. */
function age_limit(): int { return (int) setting('age_max_garcons', '10'); }
function age_limit_issue(array $r): ?string
{
    $max = age_limit();
    if ($max <= 0 || ($r['gender'] ?? '') !== 'Masculin' || empty($r['age']) || (int) $r['age'] <= $max) return null;
    return 'Garçon de ' . (int) $r['age'] . " ans : au-delà de l'âge maximum de $max ans fixé dans les réglages.";
}
function audience_for_age(?int $age, ?string $fallback = null): ?string
{
    if (!$age) return $fallback;
    return $age < 12 ? 'Enfants' : ($age < 18 ? 'Adolescents' : 'Adultes');
}

/** Cartes des formations : parties à cocher, puis niveau, formule, rythme de chaque formation choisie. */
function formations_fields(array $old = []): string
{
    $fo = fn(int $sid, string $k) => $old['f'][$sid][$k] ?? null;
    $showPrices = setting('afficher_tarifs', '1') === '1';
    $maxCol = (int) setting('max_collectif', '6');
    $bySubject = courses_by_subject();
    $h = '<div class="subjects" data-group-required="formations">';
    foreach (subjects() as $sid => $s) {
        $sid = (int) $sid;
        if (empty($bySubject[$sid])) continue;
        $h .= '<div class="subject" data-subject="' . $sid . '"><div class="subject-head"><b>' . e($s['name']) . '</b>' . (count($bySubject[$sid]) > 1 ? '<span>une ou plusieurs parties</span>' : '') . '</div><div class="chs topics">';
        foreach ($bySubject[$sid] as $c) $h .= chip_input('checkbox', "f[$sid][topics][]", (string) $c['id'], e($c['name']), in_array((string) $c['id'], array_map('strval', (array) ($fo($sid, 'topics') ?? [])), true));
        $h .= '</div><p class="subject-hint">Cochez une partie pour choisir ensuite le niveau, la formule' . (module_on('groupes') ? ' (individuel, binôme ou collectif)' : '') . ' et le rythme.</p>'
            . '<div class="subject-opts"><div class="wiz-q"><div class="wiz-label">Niveau</div><div class="chs three compact">';
        foreach (niveaux() as $n) $h .= chip_input('radio', "f[$sid][level]", $n, $n, ($fo($sid, 'level') ?? 'Débutant') === $n);
        $h .= '</div></div><div class="wiz-q"><div class="wiz-label">Formule</div><div class="chs three">';
        $desc = ['Individuel' => ['Seul(e) avec l\'enseignant(e)', 'price_ind'], 'Binôme' => ['À deux', 'price_bin'], 'Collectif' => ["Petit groupe, jusqu'à $maxCol", 'price_col']];
        foreach (types_actifs() as $t) $h .= chip_input('radio', "f[$sid][type]", $t, '<b>' . $t . '</b><small>' . e($desc[$t][0]) . '</small>' . ($showPrices ? '<em>' . money_short($s[$desc[$t][1]]) . ' / h</em>' : ''), ($fo($sid, 'type') ?? 'Individuel') === $t);
        $h .= '</div></div><div class="wiz-row even"><div class="wiz-q"><div class="wiz-label">Séances par semaine</div><div class="chs five compact">';
        foreach ([1, 2, 3, 4, 5] as $n) $h .= chip_input('radio', "f[$sid][sessions]", (string) $n, (string) $n, (int) ($fo($sid, 'sessions') ?? 2) === $n);
        $h .= '</div></div><div class="wiz-q"><div class="wiz-label">Durée d\'une séance</div><div class="chs five compact">';
        foreach ([30 => '30 min', 45 => '45 min', 60 => '1 h', 90 => '1 h 30', 120 => '2 h'] as $m => $l) $h .= chip_input('radio', "f[$sid][minutes]", (string) $m, $l, (int) ($fo($sid, 'minutes') ?? 60) === $m);
        $h .= '</div></div></div></div></div>';
    }
    return $h . '</div>';
}

/** Les 7 jours : chaque jour coché s'ouvre sur ses moments et/ou des heures précises. */
function dispos_fields(array $old = []): string
{
    $dOld = fn(int $d, string $k) => $old['j'][$d][$k] ?? null;
    $h = '<div class="days" data-group-required="jours">';
    foreach (JOURS as $d => $jn) {
        $h .= '<div class="day-card" data-day="' . $d . '"><label class="day-head"><input type="checkbox" name="j[' . $d . '][on]" value="1"' . (!empty($dOld($d, 'on')) ? ' checked' : '') . '><span>' . $jn . '</span><small class="day-sum" aria-hidden="true"></small></label>'
            . '<div class="day-body"><div class="chs moments">';
        foreach (plages() as $k => [$l, $a, $b]) $h .= chip_input('checkbox', "j[$d][m][]", $k, '<b>' . e($l) . '</b><small>' . (int) ($a / 60) . ' h – ' . (int) ($b / 60) . ' h</small>', in_array($k, (array) ($dOld($d, 'm') ?? []), true));
        $h .= '</div><div class="day-hours"><span>ou de</span><input type="time" name="j[' . $d . '][de]" step="900" value="' . e((string) ($dOld($d, 'de') ?? '')) . '" aria-label="' . $jn . ' : à partir de">'
            . '<span>à</span><input type="time" name="j[' . $d . '][a]" step="900" value="' . e((string) ($dOld($d, 'a') ?? '')) . '" aria-label="' . $jn . ' : jusqu\'à">'
            . '<button type="button" class="btn ghost small" data-copy-day hidden>Mêmes horaires pour les autres jours cochés</button></div></div></div>';
    }
    return $h . '</div>';
}
