<?php
/* Import standard (Paramètres → Importer des données) : enseignants, élèves et familles, inscriptions en cours avec leurs heures restantes.
   Fichiers .xlsx (première feuille) ou .csv (séparateur ; , ou tabulation, UTF-8), première ligne = en-têtes des modèles.
   Toujours vérifier d'abord : l'aperçu liste les erreurs ligne par ligne, rien n'est enregistré. Les lignes en erreur ne sont jamais importées. */

require_once __DIR__ . '/xlsx.php';

/** Colonnes de chaque modèle : clé => [en-tête, obligatoire, exemple 1, exemple 2]. */
function import_models(): array
{
    $c = array_values(courses());
    $f1 = $c[0]['name'] ?? 'Anglais général';
    $f2 = $c[1]['name'] ?? $f1;
    return [
        'enseignants' => ['label' => 'Enseignants', 'desc' => 'Fiches, formations proposées et disponibilités de la semaine.', 'cols' => [
            'nom' => ['Nom', true, 'Claire DUPONT', 'Karim BENSALEM'],
            'telephone' => ['Téléphone', true, '+33 6 12 34 56 78', '0555 12 34 56'],
            'titre' => ['Titre (messages)', false, teacher_titles()[0] ?? '', teacher_titles()[1] ?? ''],
            'formations' => ['Formations (séparées par |)', true, $f1, "$f1 | $f2"],
            'niveaux' => ['Niveaux (vide = tous)', false, '', implode(' | ', array_slice(niveaux(), 0, 2))],
            'publics' => ['Publics (vide = tous)', false, '', publics()[count(publics()) - 1]],
            'types' => ['Types de cours (vide = tous)', false, '', 'Individuel | Binôme'],
            'genres' => ["Genres d'élèves acceptés (vide = tous)", false, '', 'Masculin'],
            'max' => ['Élèves max', false, '8', '10'],
            'lien' => ['Lien de cours (Zoom, Meet…)', false, '', ''],
            'dispos' => ['Disponibilités', false, 'Lun 18:00-21:00 | Sam 09:00-12:00', 'Mar 17:00-20:00 | Jeu 17:00-20:00'],
        ]],
        'eleves' => ['label' => 'Élèves et familles', 'desc' => 'Même téléphone et prénom différent = frères et sœurs, dans la même famille.', 'cols' => [
            'prenom' => ['Prénom', true, 'Inès', 'Adam'],
            'nom' => ['Nom', true, 'MARTIN', 'MARTIN'],
            'telephone' => ['Téléphone (WhatsApp de la famille)', true, '+33 6 98 76 54 32', '+33 6 98 76 54 32'],
            'parent' => ['Nom du parent', false, 'Sophie MARTIN', 'Sophie MARTIN'],
            'email' => ['E-mail', false, '', ''],
            'age' => ['Âge', false, '9', '12'],
            'genre' => ['Genre', false, 'Féminin', 'Masculin'],
            'public' => ["Public (vide = d'après l'âge)", false, '', ''],
            'frais' => ["Frais d'inscription déjà payés (oui/non)", false, 'oui', 'oui'],
        ]],
        'inscriptions' => ['label' => 'Inscriptions en cours', 'desc' => "Une ligne par inscription : l'élève repart avec ses heures restantes (forfait de reprise à 0), ses créneaux et son enseignant.", 'cols' => [
            'telephone' => ["Téléphone de l'élève", true, '+33 6 98 76 54 32', '+33 6 98 76 54 32'],
            'prenom' => ['Prénom', true, 'Inès', 'Adam'],
            'nom' => ['Nom', false, 'MARTIN', 'MARTIN'],
            'formation' => ['Formation', true, $f1, $f2],
            'enseignant' => ['Enseignant (nom ou code)', true, 'Claire DUPONT', 'ENS0002'],
            'type' => ['Type de cours', false, 'Individuel', 'Individuel'],
            'niveau' => ['Niveau', false, niveaux()[0] ?? '', niveaux()[0] ?? ''],
            'creneaux' => ['Créneaux (heure de l\'institut)', true, 'Lun 18:00 | Mer 18:00', 'Sam 10:00'],
            'duree' => ['Durée d\'une séance (min)', false, '60', '45'],
            'heures' => ['Heures restantes', true, '6', '3,5'],
            'debut' => ['Date de reprise', false, '', ''],
        ]],
    ];
}

/** Modèle à télécharger : CSV (point-virgule, UTF-8 avec BOM) qu'Excel ouvre directement. */
function import_template_csv(string $type): string
{
    $m = import_models()[$type] ?? throw new RuntimeException('Modèle inconnu.');
    $out = fopen('php://temp', 'r+');
    fputcsv($out, array_column($m['cols'], 0), ';');
    fputcsv($out, array_column($m['cols'], 2), ';');
    fputcsv($out, array_column($m['cols'], 3), ';');
    rewind($out);
    return "\u{FEFF}" . stream_get_contents($out);
}

/** Lit un fichier envoyé (.xlsx ou .csv) : [[n° de ligne, [clé => valeur]], …] selon les en-têtes du modèle. */
function import_read(string $type, string $path, string $name): array
{
    $m = import_models()[$type] ?? throw new RuntimeException('Type de données inconnu.');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        $sheets = xlsx_read($path);
        $grid = $sheets ? reset($sheets) : [];
    } elseif (in_array($ext, ['csv', 'txt'], true)) {
        $txt = (string) file_get_contents($path);
        $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
        if (!mb_check_encoding($txt, 'UTF-8')) $txt = mb_convert_encoding($txt, 'UTF-8', 'Windows-1252');
        $first = strtok($txt, "\n");
        $sep = substr_count($first, ';') >= substr_count($first, ',') ? (substr_count($first, "\t") > substr_count($first, ';') ? "\t" : ';') : ',';
        $grid = [];
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $txt); rewind($fh);
        while (($r = fgetcsv($fh, 0, $sep)) !== false) $grid[] = $r;
    } else {
        throw new RuntimeException('Envoyez un fichier .xlsx ou .csv (le modèle téléchargé ici, rempli).');
    }
    $grid = array_values($grid);
    if (!$grid) throw new RuntimeException('Le fichier est vide.');
    // En-têtes : reconnus par leur début (« Formations », « Formations (séparées par |) »…).
    $head = array_map(fn($h) => norm((string) $h), (array) $grid[0]);
    $map = [];
    foreach ($m['cols'] as $k => [$label]) {
        $want = norm(preg_replace('/\s*\(.*$/', '', $label));
        foreach ($head as $i => $h) if ($h !== '' && (str_starts_with($h, $want) || str_starts_with($want, $h))) { $map[$k] = $i; break; }
    }
    $missing = array_keys(array_filter($m['cols'], fn($c, $k) => $c[1] && !isset($map[$k]), ARRAY_FILTER_USE_BOTH));
    if ($missing) throw new RuntimeException('Colonnes obligatoires absentes : ' . implode(', ', array_map(fn($k) => '« ' . $m['cols'][$k][0] . ' »', $missing)) . '. Utilisez le modèle téléchargé ici.');
    $rows = [];
    foreach (array_slice($grid, 1) as $i => $r) {
        $v = [];
        foreach ($m['cols'] as $k => $_) $v[$k] = trim((string) ($r[$map[$k] ?? -1] ?? ''));
        if (implode('', $v) === '') continue;
        $rows[] = [$i + 2, $v];
    }
    return $rows;
}

/* ---------- lecture des valeurs ---------- */
function import_list(string $s): array { return array_values(array_filter(array_map('trim', preg_split('/[|;,\n]/', $s)), fn($x) => $x !== '')); }
/** Valeurs d'une liste fermée (niveaux, publics…) : vide = toutes ; renvoie [valeurs reconnues, inconnues]. */
function import_pick(string $s, array $allowed, array $aliases = []): array
{
    if (trim($s) === '') return [$allowed, []];
    $ok = []; $bad = [];
    foreach (import_list($s) as $x) {
        $hit = null;
        foreach ($allowed as $a) if (norm($a) === norm($x) || norm($aliases[$a] ?? '') === norm($x)) $hit = $a;
        $hit ? $ok[] = $hit : $bad[] = $x;
    }
    return [array_values(array_unique($ok)), $bad];
}
function import_day(string $s): ?int
{
    $s = norm($s);
    foreach (JOURS as $i => $j) if (str_starts_with(norm($j), substr($s, 0, 3)) && strlen($s) >= 3) return $i;
    return null;
}
/** « 18:00 », « 9h », « 9h30 », « 9 » → minutes (0 à 24 h) ; null si l'heure n'existe pas. */
function import_time(string $s): ?int
{
    if (!preg_match('/^(\d{1,2})(?:[:h](\d{2})?)?h?$/', trim($s), $m)) return null;
    $h = (int) $m[1]; $mi = (int) ($m[2] ?? 0);
    return $h > 24 || $mi > 59 || ($h === 24 && $mi > 0) ? null : $h * 60 + $mi;
}
/** « Lun 18:00-21:00 | Sam 9h-12h » → [[jour, début, fin], …] ; erreurs dans $err. */
function import_dispos(string $s, array &$err): array
{
    $out = [];
    foreach (import_list(str_replace(',', '|', $s)) as $p) {
        if (!preg_match('/^(\p{L}+)\.?\s+(\d{1,2}(?:[:h]\d{2})?h?)\s*[-–à]\s*(\d{1,2}(?:[:h]\d{2})?h?)$/u', $p, $m) || ($d = import_day($m[1])) === null) { $err[] = "disponibilité « $p » non comprise (exemple : Lun 18:00-21:00)"; continue; }
        $a = import_time($m[2]); $b = import_time($m[3]);
        if ($a === null || $b === null) { $err[] = "disponibilité « $p » : heure invalide"; continue; }
        if ($b <= $a) { $err[] = "disponibilité « $p » : la fin doit être après le début"; continue; }
        $out[] = [$d, $a, $b];
    }
    return $out;
}
/** « Lun 18:00 | Mer 18h30 » → [[jour, début], …]. */
function import_slots(string $s, array &$err): array
{
    $out = [];
    foreach (import_list(str_replace(',', '|', $s)) as $p) {
        if (!preg_match('/^(\p{L}+)\.?\s+(\d{1,2}(?:[:h]\d{2})?h?)$/u', $p, $m) || ($d = import_day($m[1])) === null || ($t = import_time($m[2])) === null) { $err[] = "créneau « $p » non compris (exemple : Lun 18:00)"; continue; }
        $out[] = [$d, $t];
    }
    return $out;
}
function import_date(string $s): ?string
{
    if ($s === '') return null;
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s)) return $s;
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2,4})$#', $s, $m)) return sprintf('%04d-%02d-%02d', strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3], $m[2], $m[1]);
    return null;
}
function import_teacher(string $s): ?array
{
    $s = trim($s);
    if ($s === '') return null;
    return row('SELECT * FROM teachers WHERE code = ?', [mb_strtoupper($s)]) ?? (function () use ($s) {
        foreach (rows('SELECT * FROM teachers') as $t) if (norm($t['name']) === norm($s)) return $t;
        return null;
    })();
}

/**
 * Vérifie puis (si $apply) importe les lignes lues. Renvoie ['ok' => lignes valides, 'done' => lignes importées, 'errors' => [[ligne, message]], 'notes' => [...]].
 * Les lignes en erreur ne sont jamais importées ; les autres le sont.
 */
function import_standard(string $type, array $rows, bool $apply): array
{
    $rep = ['type' => $type, 'applied' => $apply, 'total' => count($rows), 'ok' => 0, 'done' => 0, 'errors' => [], 'notes' => []];
    $types = type_options();
    $seen = [];
    foreach ($rows as [$line, $v]) {
        $err = [];
        try {
            if ($type === 'enseignants') {
                $alert = null;
                $phone = norm_tel($v['telephone'], $alert, (string) setting('indicatif_enseignants', '') ?: null);
                if ($v['nom'] === '') $err[] = 'nom manquant';
                if ($phone === '') $err[] = 'téléphone manquant';
                elseif (val('SELECT COUNT(*) FROM teachers WHERE phone = ?', [$phone]) || isset($seen[$phone])) $err[] = "un enseignant avec le numéro $phone existe déjà";
                $courseIds = []; $unknown = [];
                foreach (import_list($v['formations']) as $f) ($c = course_by_label($f)) ? $courseIds[] = (int) $c['id'] : $unknown[] = $f;
                if ($unknown) $err[] = 'formation(s) inconnue(s) du catalogue : ' . implode(', ', $unknown);
                if (!$courseIds && !$unknown) $err[] = 'aucune formation';
                [$lv, $b1] = import_pick($v['niveaux'], niveaux());
                [$pu, $b2] = import_pick($v['publics'], publics());
                [$ty, $b3] = import_pick($v['types'], TYPES, array_combine(TYPES, array_map('type_label', TYPES)));
                [$ge, $b4] = import_pick($v['genres'], GENRES);
                foreach (['niveau' => $b1, 'public' => $b2, 'type de cours' => $b3, 'genre' => $b4] as $what => $bad) if ($bad) $err[] = "$what inconnu : " . implode(', ', $bad);
                $disp = import_dispos($v['dispos'], $err);
                $link = $v['lien'];
                if ($link !== '' && !preg_match('#^https://\S+$#i', $link)) $err[] = 'le lien de cours doit commencer par https://';
                if ($err) { $rep['errors'][] = [$line, $v['nom'] . ' : ' . implode(' ; ', $err)]; continue; }
                $seen[$phone] = true;
                $rep['ok']++;
                if ($alert) $rep['notes'][] = "Ligne $line ({$v['nom']}) : $alert";
                if (!$apply) continue;
                $title = in_array($v['titre'], teacher_titles(), true) ? $v['titre'] : (teacher_titles()[0] ?? null);
                [$tid] = insert_coded('teachers', 'ENS', ['name' => $v['nom'], 'phone' => $phone, 'status' => 'Actif', 'max_students' => max(1, (int) ($v['max'] ?: 8)),
                    'levels' => implode(', ', $lv), 'audiences' => implode(', ', $pu), 'types' => implode(', ', $ty), 'genders' => implode(', ', $ge),
                    'country' => pays_from_tz(tz_from_tel($phone)), 'zoom_link' => $link ?: null, 'title' => $title, 'notes' => 'Importé le ' . date('d/m/Y'), 'created_at' => now_utc()]);
                foreach (array_unique($courseIds) as $cid) insert('teacher_courses', ['teacher_id' => $tid, 'course_id' => $cid]);
                foreach ($disp as [$d, $a, $b]) insert('availabilities', ['teacher_id' => $tid, 'weekday' => $d, 'start_min' => $a, 'end_min' => $b]);
                $rep['done']++;
            } elseif ($type === 'eleves') {
                $alert = null;
                $phone = norm_tel($v['telephone'], $alert);
                $name = compose_name($v['prenom'], $v['nom']);
                if ($v['prenom'] === '' || $v['nom'] === '') $err[] = 'prénom et nom obligatoires';
                if ($phone === '') $err[] = 'téléphone manquant';
                $age = $v['age'] === '' ? null : (int) $v['age'];
                if ($v['age'] !== '' && ($age < 3 || $age > 99)) $err[] = "âge « {$v['age']} » invalide";
                [$g, $bg] = $v['genre'] === '' ? [[null], []] : import_pick($v['genre'], GENRES);
                [$pu, $bp] = $v['public'] === '' ? [[null], []] : import_pick($v['public'], publics());
                if ($bg) $err[] = 'genre inconnu : ' . implode(', ', $bg);
                if ($bp) $err[] = 'public inconnu : ' . implode(', ', $bp);
                $key = $phone . '|' . norm($name);
                if (!$err && (find_student($phone, $name) || isset($seen[$key]))) { $rep['notes'][] = "Ligne $line : $name ($phone) existe déjà, ignoré(e)."; continue; }
                if ($err) { $rep['errors'][] = [$line, ($name ?: '?') . ' : ' . implode(' ; ', $err)]; continue; }
                $seen[$key] = true;
                $rep['ok']++;
                if ($alert) $rep['notes'][] = "Ligne $line ($name) : $alert";
                if (!$apply) continue;
                $fid = family_for_phone($phone, $v['parent'], $v['email']);
                $tz = tz_from_tel($phone);
                insert_coded('students', 'EL', ['family_id' => $fid, 'name' => $name, 'first_name' => $v['prenom'], 'last_name' => $v['nom'], 'email' => $v['email'], 'age' => $age,
                    'gender' => $g[0] ?? null, 'audience' => $pu[0] ?? audience_for_age($age, publics()[count(publics()) - 1]), 'country' => pays_from_tz($tz), 'tz' => $tz,
                    'fee_paid' => in_array(norm($v['frais']), ['oui', 'o', 'yes', '1', 'x'], true) ? 1 : 0, 'status' => 'Actif', 'notes' => 'Importé le ' . date('d/m/Y'), 'created_at' => now_utc()]);
                $rep['done']++;
            } elseif ($type === 'inscriptions') {
                $alert = null;
                $phone = norm_tel($v['telephone'], $alert);
                $name = compose_name($v['prenom'], $v['nom']);
                $st = null;
                foreach (rows('SELECT s.* FROM students s JOIN families f ON f.id = s.family_id WHERE f.phone = ?', [$phone]) as $s)
                    if (norm($s['first_name'] ?: $s['name']) === norm($v['prenom']) || norm($s['name']) === norm($name)) $st = $s;
                if (!$st && $v['nom'] === '') $err[] = "élève introuvable (importez d'abord les élèves, ou indiquez son nom pour le créer)";
                $course = course_by_label($v['formation']);
                if (!$course) $err[] = "formation « {$v['formation']} » inconnue du catalogue";
                $t = import_teacher($v['enseignant']);
                if (!$t) $err[] = "enseignant « {$v['enseignant']} » introuvable";
                [$ty, $bt] = $v['type'] === '' ? [['Individuel'], []] : import_pick($v['type'], TYPES, array_combine(TYPES, array_map('type_label', TYPES)));
                if ($bt) $err[] = 'type de cours inconnu : ' . implode(', ', $bt);
                [$lv, $bl] = $v['niveau'] === '' ? [[niveau_defaut()], []] : import_pick($v['niveau'], niveaux());
                if ($bl) $err[] = 'niveau inconnu : ' . implode(', ', $bl);
                $slots = import_slots($v['creneaux'], $err);
                if (!$slots && $v['creneaux'] === '') $err[] = 'créneaux manquants';
                $hours = num($v['heures']);
                if ($hours <= 0) $err[] = 'heures restantes manquantes';
                $start = import_date($v['debut']) ?? add_days(today(), (8 - wd(today()) - 1) % 7 ?: 7);
                if ($err) { $rep['errors'][] = [$line, ($name ?: '?') . ' : ' . implode(' ; ', $err)]; continue; }
                $rep['ok']++;
                if (!$apply) continue;
                $d = ['topics' => [(int) $course['id']], 'level' => $lv[0], 'type' => $ty[0], 'minutes' => max(15, (int) ($v['duree'] ?: 60)), 'teacher_id' => (int) $t['id'],
                    'slots' => $slots, 'hours' => $hours, 'start' => $start, 'discount' => 100, 'amount' => 0, 'fee' => false, 'force' => true, 'method' => 'Autre'];
                $d += $st ? ['student_id' => (int) $st['id']] : ['first_name' => $v['prenom'], 'last_name' => $v['nom'], 'phone' => $phone];
                try {
                    $res = direct_enroll($d);
                    q("UPDATE packages SET price_note = 'Reprise : heures restantes' WHERE enrollment_id = ?", [$res['enrollment_id']]);
                    $rep['done']++;
                } catch (RuntimeException $ex) { $rep['ok']--; $rep['errors'][] = [$line, "$name : " . $ex->getMessage()]; }
            }
        } catch (RuntimeException $ex) {
            $rep['errors'][] = [$line, $ex->getMessage()];
        }
    }
    if ($apply) audit('import_' . $type, $rep['done'] . ' ligne(s) importée(s), ' . count($rep['errors']) . ' en erreur');
    return $rep;
}
