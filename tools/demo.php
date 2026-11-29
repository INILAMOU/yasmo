<?php
/* Données de démonstration : enseignantes, familles, élèves, inscriptions, forfaits, séances passées et à venir,
   paiements, un binôme, des demandes à chaque étape et des séances d'essai. Tout est fictif.
   Les numéros sont dans la plage réservée à la fiction par l'ARCEP (06 39 98 xx xx) : aucun message ne peut atteindre une vraie personne.
   Uniquement sur une base vide ; à retirer avec « Vider les données » avant la mise en service. */

const DEMO_FLAG = 'donnees_demo';

function demo_phone(int $n): string { return '+3363998' . sprintf('%04d', $n); }
function demo_is_on(): bool { return setting(DEMO_FLAG, '0') === '1'; }
function demo_base_empty(): bool
{
    foreach (['teachers', 'students', 'requests', 'enrollments'] as $t) if ((int) val("SELECT COUNT(*) FROM $t")) return false;
    return true;
}

function demo_fill(): array
{
    if (!demo_base_empty()) throw new RuntimeException("La base contient déjà des données : videz-la d'abord (« Vider les données »), puis relancez.");
    // Deux scénarios : un institut de langues (neutre, par défaut) ou, si son catalogue est déjà là, langue arabe et sciences islamiques.
    $islam = (bool) val('SELECT COUNT(*) FROM courses WHERE name = ?', ['Règles du Tajwid']);
    if (!$islam) apply_catalogue('langues');
    $F = $islam
        ? ['a' => 'Arabe', 'a2' => 'Nouranya', 'b1' => 'Amélioration de la récitation', 'b2' => 'Règles du Tajwid', 'b3' => 'Points de sortie des lettres',
           'c1' => 'Apprentissage de la prière', 'c2' => 'Invocations et Adhkar', 'c3' => 'Histoires des prophètes et Sira', 'c4' => 'Les trois fondements', 'c5' => 'L’Unicité (Tawhid)', 'd1' => 'Anglais', 'd2' => 'Darija']
        : ['a' => 'Arabe littéraire', 'a2' => 'Arabe - conversation', 'b1' => 'Anglais général', 'b2' => 'Anglais - conversation', 'b3' => 'Anglais - préparation aux examens',
           'c1' => 'Français langue étrangère', 'c2' => 'Français - conversation', 'c3' => 'Français langue étrangère', 'c4' => 'Français - conversation', 'c5' => 'Français langue étrangère', 'd1' => 'Espagnol', 'd2' => 'Allemand'];
    $NOMS = $islam ? ['Amina DÉMO', 'Khadija DÉMO', 'Sofiane DÉMO', 'Nadia DÉMO', 'Yasmine DÉMO'] : ['Claire DÉMO', 'Thomas DÉMO', 'Marc DÉMO', 'Lucia DÉMO', 'Sophie DÉMO'];
    $C = fn(string $n) => (int) val('SELECT id FROM courses WHERE name = ?', [$F[$n] ?? $n]) ?: throw new RuntimeException("Formation « " . ($F[$n] ?? $n) . " » absente du catalogue.");
    // Tarifs de démonstration pour les matières qui n'en ont pas encore.
    foreach (rows('SELECT id FROM subjects WHERE price_ind = 0 AND price_bin = 0 AND price_col = 0') as $sb) update('subjects', (int) $sb['id'], ['price_ind' => 15, 'price_bin' => 12, 'price_col' => 10]);
    $S = fn(string $n) => (int) val('SELECT id FROM subjects WHERE name = ?', [$n]);
    $set = fn(string $k, string $v) => setting($k, '') === '' ? set_setting($k, $v) : null;
    if ($islam) { $set('devise_salaires', 'DA'); $set('remu_ind', '600'); $set('remu_bin', '800'); $set('remu_col', '1000'); }
    else { $set('devise_salaires', devise_eleves()); $set('remu_ind', '12'); $set('remu_bin', '14'); $set('remu_col', '16'); }

    // ---- enseignants (heure de l'institut)
    $T = [];
    $mk = function (string $name, string $gender, array $courses, array $dispo, array $extra = []) use ($C, &$T) {
        [$id] = insert_coded('teachers', 'ENS', $extra + ['name' => $name, 'phone' => demo_phone(100 + count($T)), 'status' => 'Actif', 'max_students' => 10,
            'levels' => 'Débutant, Intermédiaire, Avancé', 'audiences' => 'Enfants, Adolescents, Adultes', 'types' => 'Individuel, Binôme, Collectif',
            'genders' => 'Féminin, Masculin', 'country' => pays_from_tz(tz_ref()), 'notes' => 'Fiche fictive (démonstration)', 'created_at' => now_utc()]);
        foreach (array_unique(array_map($C, $courses)) as $cid) insert('teacher_courses', ['teacher_id' => $id, 'course_id' => $cid]);
        foreach ($dispo as [$j, $a, $b]) insert('availabilities', ['teacher_id' => $id, 'weekday' => $j, 'start_min' => $a * 60, 'end_min' => $b * 60]);
        return $T[$name] = $id;
    };
    $early = $islam ? 5 : 7;   // séances tôt le matin
    $amina = $mk($NOMS[0], 'F', ['a', 'a2'], [[0, 17, 21], [2, 17, 21], [5, 9, 13], [6, 9, 12]]);
    $khadija = $mk($NOMS[1], $islam ? 'F' : 'M', ['b1', 'b2', 'b3'], [[1, 18, 22], [3, 18, 22], [5, $early, $early + 3], [6, $early, $early + 3]]);
    $sofiane = $mk($NOMS[2], 'M', ['c1', 'c2', 'c3', 'c4', 'c5'], [[0, 19, 22], [4, 14, 18], [5, 14, 18]], ['genders' => 'Masculin', 'title' => 'Mou3alim']);
    $nadia = $mk($NOMS[3], 'F', ['d1', 'd2'], [[1, 17, 20], [3, 17, 20], [6, 14, 17]], ['audiences' => 'Adolescents, Adultes']);
    $mk($NOMS[4], 'F', ['a', 'b1'], [[2, 19, 22], [4, 19, 22]]);

    // ---- inscriptions en cours : démarrées il y a 3 semaines, séances passées pointées
    $start = add_days(monday(today()), -21);
    $n = 0;
    $enr = function (array $who, string $course, int $tid, array $slots, float $hours, string $type = 'Individuel', int $minutes = 60, ?int $gid = null) use ($C, $start, &$n) {
        $n++;
        $d = $who + ['topics' => [$C($course)], 'level' => 'Débutant', 'type' => $type, 'minutes' => $minutes, 'teacher_id' => $tid, 'group_id' => $gid,
            'slots' => array_map(fn($s) => [$s[0], $s[1] * 60 + ($s[2] ?? 0)], $slots), 'hours' => $hours, 'start' => $start, 'force' => true, 'method' => 'Virement'];
        $base = round(price_for((int) courses()[$C($course)]['subject_id'], $type) * $hours, 2);
        $d['amount'] = $base + (empty($who['student_id']) ? frais() : 0);
        if ($n % 5 === 0) $d['amount'] = round($base / 2, 2);          // quelques forfaits payés à moitié
        return direct_enroll($d)['enrollment_id'];
    };
    $fam = fn(int $k, string $first, string $last, int $age, string $g, ?string $parent = null) => ['first_name' => $first, 'last_name' => $last, 'name' => "$first $last",
        'phone' => demo_phone($k), 'parent_name' => $parent, 'age' => $age, 'gender' => $g, 'email' => ''];
    $e = [];
    $e[] = $enr($fam(1, 'Inès', 'MARTIN', 9, 'Féminin', 'Sophie MARTIN'), 'a', $amina, [[0, 17], [2, 17]], 8);
    $e[] = $enr($fam(1, 'Adam', 'MARTIN', 12, 'Masculin', 'Sophie MARTIN'), 'b2', $khadija, [[1, 18]], 4);          // frère : même numéro
    $e[] = $enr($fam(2, 'Yanis', 'BENALI', 34, 'Masculin'), 'c1', $sofiane, [[0, 20]], 4);
    $e[] = $enr($fam(3, 'Sarah', 'DUBOIS', 27, 'Féminin'), 'd1', $nadia, [[1, 17], [3, 17]], 8, 'Individuel', 45);
    $e[] = $enr($fam(4, 'Lina', 'HADDAD', 8, 'Féminin', 'Karim HADDAD'), 'a2', $amina, [[5, 10]], 4);
    $e[] = $enr($fam(5, 'Mehdi', 'ROUSSEL', 41, 'Masculin'), 'b1', $khadija, [[5, $early, 30]], 4, 'Individuel', 60);   // tôt le matin
    $e[] = $enr($fam(6, 'Maryam', 'LEROY', 15, 'Féminin', 'Claire LEROY'), 'd2', $nadia, [[6, 15]], 4);
    // binôme de Coran (groupe créé avec la première inscription, la seconde le rejoint)
    $b1 = $enr($fam(7, 'Hana', 'BERNARD', 10, 'Féminin', 'Julie BERNARD'), 'b2', $khadija, [[3, 19]], 4, 'Binôme');
    $gid = (int) val('SELECT group_id FROM enrollments WHERE id = ?', [$b1]);
    if ($gid) $e[] = $enr($fam(8, 'Nour', 'PETIT', 10, 'Féminin', 'Amel PETIT'), 'b2', $khadija, [], 4, 'Binôme', 60, $gid);
    $e[] = $b1;

    // séances passées : faites, avec une absence justifiée et une non justifiée
    $k = 0;
    foreach (rows('SELECT id FROM sessions WHERE status = ? AND date < ? ORDER BY date, start_min', [ST_PREVUE, today()]) as $s) {
        $k++;
        set_session_status((int) $s['id'], $k % 11 === 4 ? ST_JUSTIF : ($k % 13 === 7 ? ST_ABSENT : ST_FAITE));
    }

    // ---- demandes à chaque étape (créneaux calculés automatiquement)
    $req = fn(array $f, string $src = 'Inscription en ligne') => create_request($f + ['tz' => 'Europe/Paris', 'level' => 'Débutant', 'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60], $src);
    $r1 = $req(['name' => 'Rayan GIRARD', 'phone' => demo_phone(20), 'age' => 11, 'audience' => 'Enfants', 'gender' => 'Masculin', 'parent_name' => 'Laura GIRARD',
        'course_id' => $C('a'), 'ranges' => [[0, 17 * 60, 20 * 60], [5, 9 * 60, 12 * 60]], 'days' => [0, 5]]);
    $req(['name' => 'Salma FONTAINE', 'phone' => demo_phone(21), 'age' => 29, 'audience' => 'Adultes', 'gender' => 'Féminin', 'course_id' => $C('d1'),
        'sessions_week' => 2, 'ranges' => [[1, 18 * 60, 21 * 60], [3, 18 * 60, 21 * 60]], 'days' => [1, 3], 'trial' => true]);
    $r3 = $req(['name' => 'Ilyes MOREL', 'phone' => demo_phone(22), 'age' => 9, 'audience' => 'Enfants', 'gender' => 'Masculin', 'parent_name' => 'Nadia MOREL',
        'course_id' => $C('c1'), 'topics' => [$C('c1'), $C('c2')], 'ranges' => [[5, 14 * 60, 17 * 60]], 'days' => [5], 'trial' => true]);
    $r4 = $req(['name' => 'Aya CHEVALIER', 'phone' => demo_phone(23), 'age' => 13, 'audience' => 'Adolescents', 'gender' => 'Féminin', 'parent_name' => 'Marion CHEVALIER',
        'course_id' => $C('b2'), 'ranges' => [[6, $early * 60, ($early + 3) * 60]], 'days' => [6]], 'Saisie manuelle');
    $req(['name' => 'Omar LAMBERT', 'phone' => demo_phone(24), 'age' => 45, 'audience' => 'Adultes', 'gender' => 'Masculin', 'course_id' => $C('d2'),
        'ranges' => [[2, 8 * 60, 10 * 60]], 'days' => [2], 'wish_text' => 'Uniquement le mercredi matin'], 'Saisie manuelle');   // sans créneau : liste d'attente
    // une demande déjà proposée sur WhatsApp, en attente du paiement
    if ($r4 && row('SELECT status FROM requests WHERE id = ?', [$r4])['status'] === DEM_NOUVELLE) update('requests', $r4, ['status' => DEM_PROPOSE, 'hours' => 4]);

    // ---- séances d'essai : une prévue (demande d'Ilyes), une faite avec retour, une sans demande
    $trials = 0;
    foreach ([$r3, $r1] as $i => $rid) {
        $r = $rid ? row('SELECT * FROM requests WHERE id = ?', [$rid]) : null;
        $sug = $r ? trial_suggestions($r) : [];
        if (!$sug) continue;
        [$tid] = save_trial(['request_id' => $rid, 'teacher_id' => $sug[0]['tid'], 'date' => $sug[0]['date'], 'start' => $sug[0]['debut']]);
        $trials++;
        if ($i === 1) {   // l'essai de Rayan a eu lieu hier
            q('UPDATE trials SET date = ? WHERE id = ?', [add_days(today(), -1), $tid]);
            set_trial_status($tid, ST_FAITE, null, 'Bases acquises, manque encore d\'aisance à l\'oral. Motivé. Niveau débutant.');
        }
    }
    try { save_trial(['name' => 'Zakaria BLANC', 'phone' => demo_phone(25), 'course_id' => $C('a'), 'teacher_id' => $amina, 'date' => next_weekday(6), 'start' => 11 * 60 + 30]); $trials++; }
    catch (RuntimeException $ex) { }

    set_setting(DEMO_FLAG, '1');
    audit('donnees_demo', 'base remplie avec des données fictives');
    return ['enseignants' => count($T), 'élèves' => (int) val('SELECT COUNT(*) FROM students'), 'inscriptions' => (int) val('SELECT COUNT(*) FROM enrollments'),
        'séances' => (int) val('SELECT COUNT(*) FROM sessions'), 'demandes en cours' => (int) val("SELECT COUNT(*) FROM requests WHERE source <> 'Inscription directe'"), "séances d'essai" => $trials];
}
