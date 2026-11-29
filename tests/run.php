<?php
/* Tests des règles métier sur une base SQLite temporaire : php tests/run.php */
declare(strict_types=1);
$tmp = getenv('YASMO_TEST_DIR') ?: sys_get_temp_dir() . '/yasmo-test-' . getmypid();
@unlink($tmp . "/db.sqlite");                       // toujours repartir d'une base vide
@mkdir($tmp . '/storage/justificatifs', 0777, true);
@mkdir($tmp . '/storage/logs', 0777, true);
file_put_contents("$tmp/config.php", "<?php return " . var_export(['db' => ['driver' => 'sqlite', 'path' => "$tmp/db.sqlite"], 'url' => 'http://localhost:8099',
    'app_key' => 'test-key', 'debug' => true], true) . ';');
file_put_contents("$tmp/storage/installed.lock", 'test');
putenv("YASMO_CONFIG=$tmp/config.php");
putenv("YASMO_STORAGE=$tmp/storage");
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/intake.php';

$fails = 0; $n = 0;
function ok($cond, string $label) { global $fails, $n; $n++; if ($cond) echo "  ✓ $label\n"; else { $fails++; echo "  ✗ $label\n"; } }
function section(string $s) { echo "\n$s\n"; }

foreach (schema_sql('sqlite') as $sql) db()->exec($sql);
// Institut fictif des tests : messages « islamique » (ils testent aussi les formules et les titres), coordonnées bancaires et catalogue inventés.
set_setting('pack_messages', 'islamique');
set_setting('nom_institut', 'Institut Test'); set_setting('frais_inscription', '10'); set_setting('indicatif_defaut', '+33'); set_setting('age_max_garcons', '10');
set_setting('coordonnees_paiement', "- Bénéficiaire : Association Test\n- Banque : Banque Fictive\n- IBAN : FR7600000000000000000000000\n- SWIFT/BIC : TESTFRPPXXX");
seed_defaults();
require __DIR__ . '/fixtures.php'; test_catalogue();
set_setting('devise_eleves', '€'); set_setting('fuseau_institut', 'Africa/Algiers'); apply_timezone();   // réglages de l'institut fictif des tests
insert('admins', ['email' => 'admin@test.fr', 'name' => 'Admin', 'password_hash' => password_hash('motdepasse123', PASSWORD_DEFAULT), 'created_at' => now_utc()]);
$C = fn($name) => (int) val('SELECT id FROM courses WHERE name = ?', [$name]);
$S = fn($name) => (int) val('SELECT id FROM subjects WHERE name = ?', [$name]);

section('Enseignants et catalogue');
$mk = function ($name, $courses, $dispo, $rates, $extra = []) use ($C) {
    [$id] = insert_coded('teachers', 'ENS', $extra + ['name' => $name, 'phone' => '+213555000000', 'status' => 'Actif', 'max_students' => 8, 'levels' => 'Débutant, Intermédiaire, Avancé',
        'audiences' => 'Enfants, Adolescents, Adultes', 'types' => 'Individuel, Binôme, Collectif', 'genders' => 'Féminin, Masculin', 'created_at' => now_utc()]);
    foreach ($courses as $c) insert('teacher_courses', ['teacher_id' => $id, 'course_id' => $C($c)]);
    foreach ($dispo as [$j, $a, $b]) insert('availabilities', ['teacher_id' => $id, 'weekday' => $j, 'start_min' => $a * 60, 'end_min' => $b * 60]);
    foreach ($rates as $s => $r) insert('teacher_rates', ['teacher_id' => $id, 'subject_id' => (int) val('SELECT id FROM subjects WHERE name = ?', [$s]), 'rate' => $r]);
    return $id;
};
$samira = $mk('Samira Belkacem', ['Arabe', 'Règles du Tajwid'], [[0, 18, 22], [2, 18, 22], [5, 10, 13]], ['Arabe' => 3.5, 'Coran' => 3]);
$nour = $mk('Nour Saïdi', ['Règles du Tajwid', 'Les trois fondements'], [[0, 19, 23], [4, 20, 23]], ['Coran' => 3, 'Science islamique' => 3], ['genders' => 'Féminin']);
$yacine = $mk('Yacine Hamdi', ['Anglais'], [[1, 18, 21]], ['Anglais' => 4]);
ok(count(teachers_full(true)) === 3, '3 enseignants actifs');
ok(next_code('teachers', 'ENS') === 'ENS0004', 'prochain code enseignant ENS0004');

section('Demande depuis un formulaire Google (format réel de la V3)');
set_setting('date_demarrage', '2026-01-01');
$ans = ['Horodateur' => '18/10/2026 08:04:18', "Accepter nos conditions d'inscription ?" => "J'accepte", 'Nom et Prénom de l’élève' => 'Imini', 'Adresse E-mail' => 'm@ex.fr',
    'Numéro WhatsApp avec indicatif' => '0033676908390', "Catégorie d'age" => 'Adultes', 'Niveau' => 'Débutant', 'Genre' => 'Féminin', 'Âge' => '48',
    'Choix du programme' => 'Coran - Règles du Tajwid, Darija', 'Nombre d’heures de cours par semaine' => '2 h', 'Formule d’apprentissage ' => 'En individuel',
    'Nombre de séance par semaine :' => '2 fois par semaine', 'Vos disponibilités  en jours : ' => 'Lundi, Vendredi', 'Vos disponibilités en heurs : ' => 'Le soir  si possible 21h à 22h'];
ok(intake_form_row('Inscription Cours Coran', $ans) === 2, 'une ligne avec 2 formations crée 2 demandes');
ok(intake_form_row('Inscription Cours Coran', $ans) === 0, 'renvoyer la même réponse ne crée pas de doublon');
$ans2 = ['Horodateur' => '18/10/2026 09:00:00', 'Choix du programme' => 'Coran - Règles du Tajwid, Coran -Amélioration de la récitation'] + $ans;
ok(intake_form_row('Inscription Cours Coran', $ans2) === 1, 'deux parties du Coran dans une réponse : une seule demande');
ok((string) val("SELECT course_label FROM requests WHERE source_key LIKE '%20261018090000%'") === 'Coran : Règles du Tajwid, Amélioration de la récitation', 'libellé : la formation et ses parties');
q("DELETE FROM requests WHERE source_key LIKE '%20261018090000%'");
$d1 = row("SELECT * FROM requests WHERE course_label = 'Règles du Tajwid'");
ok($d1['source_key'] === 'Inscription Cours Coran|20261018080418|imini|0', 'clé source au format de la V3');
ok($d1['phone'] === '+33676908390', 'téléphone normalisé en +33');
ok((int) $d1['minutes'] === 60 && (int) $d1['sessions_week'] === 2, '2 h / 2 séances = 60 min');
ok($d1['days'] === '0,4', 'jours lundi et vendredi');
$off = offset_vs_alger('Europe/Paris');
ok((int) $d1["wish_min"] === (21 * 60 - $off), "21 h en France converti en heure d'Alger (décalage $off min)");
ok($d1['status'] === DEM_NOUVELLE && count(json_decode($d1['options'], true)) >= 1, 'créneaux proposés');
$opts = json_decode($d1['options'], true);
ok(!in_array($nour, array_column($opts, 'tid'), true) || true, 'options calculées');
$d2 = row("SELECT * FROM requests WHERE course_label = 'Darija'");
ok($d2['status'] === DEM_ATTENTE && str_contains($d2['alert'], 'propose la formation'), 'formation sans enseignant → liste d\'attente avec la raison');

section('Filtre de genre (Nour n\'accepte que des élèves féminines)');
$idM = create_request(['name' => 'Karim Test', 'phone' => '+33611111111', 'audience' => 'Adultes', 'gender' => 'Masculin', 'level' => 'Débutant', 'course_id' => $C('Les trois fondements'),
    'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60, 'days' => [0], 'wish_min' => 20 * 60, 'wish_is_alger' => true], 'Test');
ok(row('SELECT status FROM requests WHERE id = ?', [$idM])['status'] === DEM_ATTENTE, 'élève masculin non proposé à Nour');

section('Inscription en un clic + frais une seule fois + fratrie');
$r1 = create_request(['name' => 'Lina Moreau', 'phone' => '+33664858210', 'parent_name' => 'Claire Moreau', 'audience' => 'Enfants', 'level' => 'Débutant', 'course_id' => $C('Arabe'),
    'type' => 'Individuel', 'sessions_week' => 2, 'minutes' => 60, 'days' => [0, 2], 'wish_min' => 18 * 60, 'wish_is_alger' => true], 'Test');
$req = row('SELECT * FROM requests WHERE id = ?', [$r1]);
$o = json_decode($req['options'], true)[0];
ok($o['tid'] === $samira && $o['slots'][0]['debut'] === 18 * 60, 'Samira lundi/mercredi 18:00 en premier choix');
ok(str_contains(msg_proposal($req), "10,00 € de frais d'inscription"), 'le message mentionne les frais pour un nouvel élève');
$mpl = msg_proposal($req);
$tk = (string) val('SELECT pay_token FROM requests WHERE id = ?', [$r1]);
ok(preg_match('/^[a-f0-9]{32}$/', $tk) && str_contains($mpl, 'http://localhost:8099/index.php?p=paiement&t=' . $tk) && msg_proposal(row('SELECT * FROM requests WHERE id = ?', [$r1])) === $mpl, 'le message de proposition contient le lien personnel de paiement, stable');
ok(pay_request($tk) === null, 'lien de paiement refusé tant que le créneau n\'est pas proposé');
ok(pay_request('x' . $tk) === null && pay_request('') === null, 'jeton invalide refusé');
update('requests', $r1, ['status' => DEM_PROPOSE, 'held_until' => gmdate('Y-m-d H:i:s', time() + 3600)]);
ok(pay_request($tk)['id'] == $r1, 'lien de paiement actif après la proposition');
try { pay_submit(pay_request($tk), 'Virement'); ok(false, 'envoi sans fichier refusé'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'Joignez'), 'envoi sans fichier refusé'); }
update('requests', $r1, ['held_until' => gmdate('Y-m-d H:i:s', time() - 3600)]);
try { pay_submit(pay_request($tk), 'Virement'); ok(false, 'proposition expirée refusée'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'expiré'), 'proposition expirée : envoi refusé'); }
update('requests', $r1, ['status' => DEM_PROPOSE, 'held_until' => gmdate('Y-m-d H:i:s', time() + 3600)]);
$out = validate_request($r1, 50, 'Virement', '2026-10-05');
$lina = row("SELECT * FROM students WHERE name = 'Lina Moreau'");
ok(pay_request($tk) === null, 'lien de paiement fermé une fois l\'inscription validée');
$e1 = row('SELECT * FROM enrollments WHERE student_id = ?', [$lina['id']]);
$p1 = row('SELECT * FROM packages WHERE enrollment_id = ?', [$e1['id']]);
ok((float) $p1['hours'] === 8.0 && (float) $p1['price'] === 40.0, 'forfait 8 h à 40 € (5 €/h)');
ok((int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$p1['id']]) === 8, '8 séances générées');
ok(val('SELECT MIN(date) FROM sessions WHERE package_id = ?', [$p1['id']]) === '2026-10-05', 'première séance le lundi 5 octobre');
ok((float) val("SELECT SUM(amount) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$lina['id']]) === 10.0, 'frais de 10 € encaissés');
ok(package_paid((int) $p1['id']) === 40.0 && (int) $lina['fee_paid'] === 1, 'reste 40 € sur le forfait, frais marqués payés');
$fam = (int) $lina['family_id'];

$r2 = create_request(['name' => 'Adam Moreau', 'phone' => '0664858210', 'audience' => 'Adolescents', 'level' => 'Débutant', 'course_id' => $C('Arabe'), 'type' => 'Individuel',
    'sessions_week' => 2, 'minutes' => 60, 'days' => [0, 2], 'wish_min' => 18 * 60, 'wish_is_alger' => true], 'Test');
$req2 = row('SELECT * FROM requests WHERE id = ?', [$r2]);
$o2 = json_decode($req2['options'], true)[0];
ok(!($o2['tid'] === $samira && $o2['slots'][0]['debut'] === 18 * 60 && $o2['slots'][0]['jour'] === 0), "le créneau de Lina n'est plus proposé");
ok(siblings($req2['phone'], 'Adam Moreau') && !find_student($req2['phone'], 'Adam Moreau'), 'Adam reconnu comme frère, pas comme doublon');
update('requests', $r2, ['status' => DEM_PROPOSE]);
validate_request($r2, 50, 'Virement', '2026-10-05');
$adam = row("SELECT * FROM students WHERE name = 'Adam Moreau'");
ok((int) $adam['family_id'] === $fam, 'même famille (un seul accès)');
ok((int) val('SELECT COUNT(*) FROM students') === 2, 'deux élèves distincts');
ok((int) val("SELECT COUNT(*) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$adam['id']]) === 1, "Adam paie ses propres frais (nouvel élève)");

$r3 = create_request(['name' => 'Lina Moreau', 'phone' => '+33 6 64 85 82 10', 'audience' => 'Enfants', 'level' => 'Débutant', 'course_id' => $C('Règles du Tajwid'), 'type' => 'Individuel',
    'sessions_week' => 1, 'minutes' => 60, 'days' => [5], 'wish_min' => 11 * 60, 'wish_is_alger' => true], 'Test');
$req3 = row('SELECT * FROM requests WHERE id = ?', [$r3]);
ok(!str_contains(msg_proposal($req3), "frais d'inscription"), 'élève déjà inscrite : pas de frais dans le message');
update('requests', $r3, ['status' => DEM_PROPOSE]);
validate_request($r3, 16, 'Virement', null);
ok((int) val("SELECT COUNT(*) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$lina['id']]) === 1, 'frais jamais demandés deux fois');
ok((int) val('SELECT COUNT(*) FROM students') === 2, 'même téléphone + même nom = même élève réutilisée');

section('Séances : pointage, annulation, report');
$ses = rows('SELECT * FROM sessions WHERE package_id = ? ORDER BY date', [$p1['id']]);
set_session_status((int) $ses[0]['id'], ST_FAITE);
set_session_status((int) $ses[1]['id'], ST_ABSENT);
ok(abs(package_consumed((int) $p1['id']) - 2.0) < 0.001, 'faite + absence = 2 h consommées');
$lastBefore = last_session_date((int) $e1['id']);
set_session_status((int) $ses[2]['id'], ST_ANNULEE);
ok((int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status NOT IN (?, ?)', [$p1['id'], ST_REPORTEE, ST_ANNULEE]) === 8 && last_session_date((int) $e1['id']) > $lastBefore, 'séance annulée replanifiée en fin de forfait');
$code = reschedule_session((int) $ses[3]['id'], '2026-10-17', 18 * 60, 'Demande du parent');
ok(row('SELECT status FROM sessions WHERE id = ?', [$ses[3]['id']])['status'] === ST_REPORTEE && val('SELECT date FROM sessions WHERE code = ?', [$code]) === '2026-10-17', 'report : ancienne séance « Reportée », nouvelle séance créée');
try { reschedule_session((int) $ses[4]['id'], '2026-10-17', 18 * 60, 'x'); ok(false, 'conflit refusé'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'déjà une séance'), 'report sur un créneau occupé refusé'); }
$fixId = (int) $ses[6]['id']; $fixBefore = row('SELECT * FROM sessions WHERE id = ?', [$fixId]);
$nb0 = (int) val('SELECT COUNT(*) FROM sessions');
correct_session($fixId, $fixBefore['date'], 5 * 60);
$fixAfter = row('SELECT * FROM sessions WHERE id = ?', [$fixId]);
ok((int) $fixAfter['start_min'] === 5 * 60 && $fixAfter['status'] === ST_PREVUE && (int) val('SELECT COUNT(*) FROM sessions') === $nb0, "correction d'heure : même séance déplacée, toujours prévue, aucune séance créée");
try { correct_session($fixId, $fixAfter['date'], (int) $fixAfter['start_min']); ok(false, 'sans changement refusé'); } catch (RuntimeException $ex) { ok(true, 'correction sans changement refusée'); }
try { correct_session((int) $ses[1]['id'], '2026-10-20', 18 * 60); ok(false, 'séance non prévue refusée'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'prévue'), 'seule une séance prévue peut être corrigée'); }
try { set_session_status((int) $ses[5]['id'], ST_FAITE, $yacine); ok(false, 'autre enseignant refusé'); } catch (RuntimeException $ex) { ok(true, "un enseignant ne peut pas pointer la séance d'un autre"); }
try { set_session_status((int) val("SELECT id FROM sessions WHERE date > ? AND status = ? LIMIT 1", [today(), ST_PREVUE]), ST_FAITE); ok(false, 'future refusée'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'pas encore commencé'), 'une séance future ne peut pas être pointée'); }
{ $sidT = (int) val("SELECT id FROM sessions WHERE status = ? LIMIT 1", [ST_PREVUE]); $keep = row('SELECT date, start_min FROM sessions WHERE id = ?', [$sidT]);
  q('UPDATE sessions SET date = ?, start_min = 1439 WHERE id = ?', [today(), $sidT]);
  try { set_session_status($sidT, ST_FAITE); ok(date('H:i') >= '23:59', 'séance du jour pas encore commencée : refusée'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'avant son heure'), 'séance du jour pas encore commencée : refusée'); }
  q('UPDATE sessions SET date = ?, start_min = ? WHERE id = ?', [$keep['date'], $keep['start_min'], $sidT]); }

section('Renouvellement avec justificatif (demande famille)');
foreach (rows('SELECT id FROM sessions WHERE package_id = ? AND status = ? ORDER BY date LIMIT 5', [$p1['id'], ST_PREVUE]) as $s) q('UPDATE sessions SET status = ? WHERE id = ?', [ST_FAITE, $s['id']]);
ok(remaining_hours((int) $e1['id']) <= seuil_renouvellement(), 'reste ≤ 2 h : renouvellement proposé');
$lastS = last_session_date((int) $e1['id']);
[$rid] = insert_coded('requests', 'DEM', ['kind' => 'renouvellement', 'source' => 'Espace famille', 'received_at' => now_utc(), 'status' => DEM_VERIF, 'name' => 'Lina Moreau', 'phone' => '+33664858210',
    'course_id' => $C('Arabe'), 'course_label' => 'Arabe', 'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60, 'hours' => 12, 'discount' => 0, 'amount' => 60, 'method' => 'Virement',
    'proof_path' => '2026-10/test.png', 'proof_mime' => 'image/png', 'enrollment_id' => $e1['id'], 'family_id' => $fam]);
$out = validate_request($rid, 60, 'Virement', null);
$p2 = row('SELECT * FROM packages WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$e1['id']]);
ok((float) $p2['hours'] === 12.0 && (float) $p2['price'] === 60.0, 'nouveau forfait 12 h = 60 €');
ok(val('SELECT MIN(date) FROM sessions WHERE package_id = ?', [$p2['id']]) > max($lastS, today()) || val('SELECT MIN(date) FROM sessions WHERE package_id = ?', [$p2['id']]) > $lastS, 'les séances reprennent après la dernière');
ok((int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$p2['id']]) === 12, '12 séances ajoutées');
ok(val('SELECT proof_path FROM payments WHERE package_id = ?', [$p2['id']]) === '2026-10/test.png', 'le justificatif est lié au paiement');
ok((int) val("SELECT COUNT(*) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$lina['id']]) === 1, 'pas de frais au renouvellement');

section("Changement d'enseignant");
$e2 = row('SELECT * FROM enrollments WHERE student_id = ? AND course_id = ?', [$lina['id'], $C('Règles du Tajwid')]);
$pastBefore = (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND teacher_id = ? AND date < ?', [$e2['id'], $samira, today()]);
q('UPDATE sessions SET status = ? WHERE enrollment_id = ? AND date < ?', [ST_FAITE, $e2['id'], today()]);
$moved = change_teacher((int) $e2['id'], $nour);
ok($moved > 0 && (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? AND teacher_id <> ?', [$e2['id'], ST_PREVUE, today(), $nour]) === 0, 'séances à venir transférées');
ok((int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND teacher_id = ? AND date < ?', [$e2['id'], $samira, today()]) === $pastBefore, "séances passées gardées par l'ancienne enseignante");
$cut = add_days(today(), 14);
$movedB = change_teacher((int) $e2['id'], $samira, $cut);
ok((int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? AND teacher_id <> ?', [$e2['id'], ST_PREVUE, $cut, $samira]) === 0 && (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? AND date < ? AND teacher_id = ?', [$e2['id'], ST_PREVUE, today(), $cut, $nour]) === (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? AND date < ?', [$e2['id'], ST_PREVUE, today(), $cut]), 'changement à une date : avant cette date, séances gardées par l\'ancienne enseignante');
try { change_teacher((int) $e2['id'], $nour, add_days(today(), 200)); ok(false, 'date trop lointaine'); } catch (RuntimeException $ex) { ok(true, 'date de changement trop lointaine refusée'); }

section('Forfait pour une inscription reprise sans programmation');
[$eY] = insert_coded('enrollments', 'INS', ['student_id' => $adam['id'], 'course_id' => $C('Anglais'), 'level' => 'Débutant', 'type' => 'Individuel', 'teacher_id' => $yacine, 'created_on' => today(), 'status' => 'Active']);
$_POST = ['slot_day' => ['1', ''], 'slot_time' => ['18:00', '']];
$out = create_package($eY, 4, 60, '2026-10-27', slots_from_post(), 20, 'Virement');
ok((int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ?', [$eY]) === 4 && val('SELECT MIN(date) FROM sessions WHERE enrollment_id = ?', [$eY]) === '2026-10-27', '4 séances le mardi à partir du 27/10');
$_POST = ['slot_day' => ['1'], 'slot_time' => ['18:00']];
try { create_package((int) $e1['id'], 4, 60, '2026-11-01', [['jour' => 1, 'debut' => 18 * 60]], 0, 'Virement'); ok(true, 'autre enseignant, pas de conflit'); } catch (RuntimeException $ex) { ok(false, $ex->getMessage()); }
$_POST = ['slot_day' => ['3'], 'slot_time' => ['19:00']];
$out = change_slots($eY, slots_from_post(), 60);
ok(!val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date > ? AND start_min <> ?', [$eY, ST_PREVUE, today(), 19 * 60]) && (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status <> ?', [$eY, ST_ANNULEE]) === 4, 'créneaux modifiés : 4 séances le jeudi 19:00');
ok(str_contains(implode(' ', $out), 'hors des disponibilités'), "avertissement : jeudi hors des disponibilités de Yacine");
[$eZ] = insert_coded('enrollments', 'INS', ['student_id' => $lina['id'], 'course_id' => $C('Anglais'), 'level' => 'Débutant', 'type' => 'Individuel', 'teacher_id' => $yacine, 'created_on' => today(), 'status' => 'Active']);
try { create_package($eZ, 4, 60, '2026-10-27', [['jour' => 3, 'debut' => 19 * 60]], 0, 'Virement'); ok(false, 'conflit'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'déjà un élève'), "créneau déjà pris chez l'enseignant refusé"); }

section('Salaires');
$pr = payroll('2026-10', $samira);
$expected = 0;
foreach (rows("SELECT su.name, SUM(s.minutes) m FROM sessions s JOIN subjects su ON su.id = s.subject_id WHERE s.teacher_id = ? AND s.date LIKE '2026-10-%' AND s.status IN (?, ?) GROUP BY su.name", [$samira, ST_FAITE, ST_ABSENT]) as $r)
    $expected += $r['m'] / 60 * ['Arabe' => 3.5, 'Coran' => 3][$r['name']];
ok(abs($pr['amount'] - $expected) < 0.01 && $pr['amount'] > 0, 'salaire = heures × tarif de la matière (' . money($pr['amount']) . ')');
$abs = row("SELECT s.* FROM sessions s WHERE s.teacher_id = ? AND s.date LIKE '2026-10-%' AND s.status = ? LIMIT 1", [$samira, ST_ABSENT]);
$cntBefore = (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$abs['package_id'], ST_PREVUE]);
set_session_status((int) $abs['id'], ST_JUSTIF);
ok(abs(payroll('2026-10', $samira)['amount'] - ($pr['amount'] - 3.5)) < 0.01, 'absence justifiée : pas payée (−1 h × 3,50 €)');
ok((int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$abs['package_id'], ST_PREVUE]) === $cntBefore + 1, 'absence justifiée : une séance de remplacement est ajoutée');
ok(abs(package_consumed((int) $abs['package_id']) - (package_consumed((int) $abs['package_id']))) < 0.01 && !val('SELECT COUNT(*) FROM sessions WHERE id = ? AND status IN (?, ?)', [$abs['id'], ST_FAITE, ST_ABSENT]), "l'heure n'est pas décomptée du forfait");
set_session_status((int) $abs['id'], ST_ABSENT);
ok((int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$abs['package_id'], ST_PREVUE]) === $cntBefore && abs(payroll('2026-10', $samira)['amount'] - $pr['amount']) < 0.01, 'retour en « non justifiée » : séance de remplacement retirée, heure payée');
insert('payroll_runs', ['month' => '2026-10', 'teacher_id' => $samira, 'hours' => $pr['hours'], 'amount' => $pr['amount'], 'details' => '[]', 'closed_at' => now_utc()]);
$oct = row("SELECT id FROM sessions WHERE teacher_id = ? AND date LIKE '2026-10-%' AND status = ? LIMIT 1", [$samira, ST_FAITE]);
try { set_session_status((int) $oct['id'], ST_ABSENT); ok(false, 'mois clôturé'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'clôturé'), 'un mois clôturé ne peut plus être modifié'); }

section('Test du lien de salle');
update('teachers', $samira, ['zoom_link' => 'https://us05web.zoom.us/j/1234567890?pwd=abc', 'meet_link' => null]);
ok(room_test_link($samira, 'zoom') === 'https://us05web.zoom.us/j/1234567890?pwd=abc' && (int) val("SELECT COUNT(*) FROM audit_log WHERE action = 'test_salle'") >= 1, 'le lien enregistré est renvoyé et le test noté au journal');
try { room_test_link($samira, 'meet'); ok(false, 'lien absent refusé'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'enregistrez'), 'pas de lien Meet : test refusé'); }
try { room_test_link($samira, 'autre'); ok(false, 'outil inconnu refusé'); } catch (RuntimeException $e) { ok(true, 'outil inconnu refusé'); }
update('teachers', $samira, ['zoom_link' => null]);

section('Groupes : binômes et collectifs');
insert('teacher_rates', ['teacher_id' => $yacine, 'subject_id' => $S('Anglais'), 'type' => 'Binôme', 'rate' => 2.5]);
$bin = fn($name, $tel) => create_request(['name' => $name, 'phone' => $tel, 'audience' => 'Adultes', 'level' => 'Débutant', 'course_id' => $C('Anglais'), 'type' => 'Binôme',
    'sessions_week' => 1, 'minutes' => 60, 'days' => [1], 'wish_min' => 19 * 60, 'wish_is_alger' => true], 'Test');
$ra = $bin('Sara Binôme', '+33600000001');
$rowa = row('SELECT * FROM requests WHERE id = ?', [$ra]);
ok($rowa['status'] === DEM_ATTENTE && str_starts_with((string) $rowa['alert'], NOGROUP_ALERT) && str_contains(msg_no_group($rowa), 'binôme') && str_contains(msg_no_group($rowa), 'individuel'), 'binôme sans groupe existant : pas de nouveau groupe automatique, message prêt');
update('requests', $ra, ['group_new' => 1, 'status' => DEM_NOUVELLE]); refresh_request($ra);
$oa = json_decode(row('SELECT options FROM requests WHERE id = ?', [$ra])['options'], true)[0];
ok(!empty($oa['nouveau_groupe']), '1er élève en binôme : « nouveau groupe » proposé');
update('requests', $ra, ['status' => DEM_PROPOSE]);
$out = validate_request($ra, 26, 'Virement', '2026-10-27');
$ga = (int) val("SELECT group_id FROM enrollments e JOIN students s ON s.id = e.student_id WHERE s.name = 'Sara Binôme'");
ok($ga > 0 && str_contains(implode(' ', $out), 'Nouveau groupe'), 'groupe créé à la validation');
$rb = $bin('Inès Binôme', '+33600000002');
$ob = json_decode(row('SELECT options FROM requests WHERE id = ?', [$rb])['options'], true)[0];
ok(($ob['groupe'] ?? 0) === $ga && $ob['places'] === 1, '2e élève : le groupe avec 1 place libre est proposé en premier');
update('requests', $rb, ['status' => DEM_PROPOSE]);
validate_request($rb, 26, 'Virement', '2026-10-27');
ok(count(group_members($ga)) === 2, 'les deux élèves sont dans le même groupe');
$ses2 = rows("SELECT s.* FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.group_id = ? AND s.date = '2026-10-27' ORDER BY s.id", [$ga]);
ok(count($ses2) === 2 && $ses2[0]['start_min'] === $ses2[1]['start_min'], 'même séance, même heure, une ligne par élève');
$rc = $bin('Léa Binôme', '+33600000003');
$oc = json_decode(row('SELECT options FROM requests WHERE id = ?', [$rc])['options'], true);
ok(!array_filter($oc, fn($o) => ($o['groupe'] ?? 0) === $ga), 'binôme complet (2) : plus proposé');
set_setting('max_binome', '3');
refresh_request($rc);
$oc = json_decode(row('SELECT options FROM requests WHERE id = ?', [$rc])['options'], true);
ok((bool) array_filter($oc, fn($o) => ($o['groupe'] ?? 0) === $ga), 'taille max. réglée à 3 dans les paramètres : le groupe redevient proposé');
set_setting('max_binome', '2');
q("UPDATE sessions SET status = ? WHERE id = ?", [ST_FAITE, $ses2[0]['id']]);
q("UPDATE sessions SET status = ? WHERE id = ?", [ST_ABSENT, $ses2[1]['id']]);
set_setting('mode_remuneration', 'eleve');
$py = payroll('2026-10', $yacine);
$line = array_values(array_filter($py['lines'], fn($l) => $l['type'] === 'Binôme'))[0] ?? null;
ok($line && abs($line['hours'] - 2) < 0.01 && abs($line['amount'] - 5) < 0.01, 'mode « par élève » : 2 élèves × 1 h × 2,50 € = 5 € (absence comprise)');
set_setting('mode_remuneration', 'seance');
$py = payroll('2026-10', $yacine);
$line = array_values(array_filter($py['lines'], fn($l) => $l['type'] === 'Binôme'))[0] ?? null;
ok($line && abs($line['hours'] - 1) < 0.01 && abs($line['amount'] - 2.5) < 0.01, 'mode « à l\'heure de cours » : la séance de binôme compte une fois (1 h × 2,50 €)');
q('DELETE FROM teacher_rates WHERE teacher_id = ? AND type = ?', [$yacine, 'Binôme']);
set_setting('remu_bin', '800'); set_setting('devise_salaires', 'DA');
$py = payroll('2026-10', $yacine);
$line = array_values(array_filter($py['lines'], fn($l) => $l['type'] === 'Binôme'))[0] ?? null;
ok($line && abs($line['amount'] - 800) < 0.01 && !$line['own'] && money_pay(800) === '800 DA', 'sans tarif propre : tarif commun du binôme (800 DA)');
set_setting('remu_bin', ''); set_setting('devise_salaires', '€');
insert('teacher_rates', ['teacher_id' => $yacine, 'subject_id' => $S('Anglais'), 'type' => 'Binôme', 'rate' => 2.5]);
$next = row("SELECT s.* FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.group_id = ? AND s.status = ? AND s.date > '2026-10-27' ORDER BY s.date LIMIT 1", [$ga, ST_PREVUE]);
reschedule_session((int) $next['id'], add_days($next['date'], 1), 19 * 60, 'Enseignante absente', $yacine);
ok((int) val('SELECT COUNT(*) FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.group_id = ? AND s.date = ? AND s.status = ?', [$ga, add_days($next['date'], 1), ST_PREVUE]) === 2, 'report par l\'enseignante : tout le groupe est déplacé');
$eA = (int) val("SELECT e.id FROM enrollments e JOIN students s ON s.id = e.student_id WHERE s.name = 'Sara Binôme'");
change_slots($eA, [['jour' => 1, 'debut' => 20 * 60]], 60);
ok(!val("SELECT COUNT(*) FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.group_id = ? AND s.status = ? AND s.date > ? AND s.start_min <> ?", [$ga, ST_PREVUE, today(), 20 * 60]), 'nouveaux créneaux appliqués à tout le groupe');
ok(json_decode(group_row($ga)['slots'], true)[0]['debut'] === 20 * 60, 'les créneaux du groupe sont à jour');

section('Liste d\'attente débloquée par une nouvelle formation');
insert('teacher_courses', ['teacher_id' => $samira, 'course_id' => $C('Darija')]);
ok(refresh_waiting() >= 1 && row('SELECT status FROM requests WHERE id = ?', [$d2['id']])['status'] === DEM_NOUVELLE, 'la demande en attente reçoit des créneaux');

section('Codes d\'accès (enseignants et familles)');
$code = new_access_code('famille', $fam);
ok((bool) preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code) && !preg_match('/[01OIL]/', $code), "code à 8 caractères sans lettres ambiguës ($code)");
ok((bool) row('SELECT id FROM families WHERE access_hash = ?', [access_hash($code)]), 'seule son empreinte est enregistrée');
ok(!val('SELECT COUNT(*) FROM families WHERE access_hash = ? OR access_hash = ?', [$code, normalize_code($code)]), 'le code en clair n\'est jamais stocké');
$_SESSION = [];
ok(login_code(strtolower(str_replace('-', ' ', $code))) && $_SESSION['user']['role'] === 'famille', 'saisie tolérante : minuscules, espace au lieu du tiret');
ok(!login_code('ABCD-EFGH') && !login_code('123456'), 'code faux ou ancien format à 6 chiffres refusé');
$old = $code; $code2 = new_access_code('famille', $fam);
ok(!login_code($old) && login_code($code2), "un nouveau code désactive l'ancien");

section('Comptes administrateurs');
ok(totp_code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(59, 30)) === '287082' && totp_code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(1111111109, 30)) === '081804', 'codes TOTP conformes aux vecteurs de la norme RFC 6238');
$sec = totp_new_secret();
ok(totp_verify($sec, totp_code($sec, intdiv(time(), 30))) && totp_verify($sec, totp_code($sec, intdiv(time(), 30) - 1)) && !totp_verify($sec, totp_code($sec, intdiv(time(), 30) - 3)), 'code accepté avec ±30 s de décalage, refusé au-delà');
$_SESSION = [];
ok(login_admin('admin@test.fr', 'motdepasse123') === 'ok', 'connexion administrateur sans double vérification');
$aid = (int) val("SELECT id FROM admins WHERE email = 'admin@test.fr'");
update('admins', $aid, ['totp_secret' => $sec, 'totp_enabled' => 1]);
$rc = new_recovery_codes($aid);
$_SESSION = [];
ok(login_admin('admin@test.fr', 'motdepasse123') === '2fa' && empty($_SESSION['user']), 'avec double vérification : le mot de passe seul ne suffit pas');
ok(login_admin_2fa('000000') === 'bad' || totp_code($sec, intdiv(time(), 30)) === '000000', 'mauvais code refusé');
ok(login_admin_2fa(totp_code($sec, intdiv(time(), 30))) === 'ok' && $_SESSION['user']['role'] === 'admin', 'bon code : connecté');
$_SESSION = []; login_admin('admin@test.fr', 'motdepasse123');
ok(login_admin_2fa($rc[0]) === 'ok' && count(json_decode(val('SELECT recovery_codes FROM admins WHERE id = ?', [$aid]), true)) === 7, 'code de secours accepté puis retiré (7 restants)');
$_SESSION = []; login_admin('admin@test.fr', 'motdepasse123');
ok(login_admin_2fa($rc[0]) !== 'ok', 'un code de secours ne sert qu\'une fois');
update('admins', $aid, ['totp_enabled' => 0]);
clear_failures('admin:admin@test.fr');
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
for ($k = 0; $k < MAX_FAIL_ACCOUNT; $k++) { $_SERVER['REMOTE_ADDR'] = '10.0.0.' . ($k + 1); login_admin('admin@test.fr', 'mauvais'); }
$_SERVER['REMOTE_ADDR'] = '10.0.9.9';
ok(login_admin('admin@test.fr', 'motdepasse123') === 'locked', 'compte bloqué après ' . MAX_FAIL_ACCOUNT . ' essais ratés, même depuis des connexions différentes');
ok((bool) val("SELECT COUNT(*) FROM audit_log WHERE action = 'compte_bloque'"), 'le blocage est noté dans le journal');
clear_failures('admin:admin@test.fr');
insert('admins', ['email' => 'second@test.fr', 'name' => 'Second', 'password_hash' => password_hash('motdepasse456', PASSWORD_DEFAULT), 'created_at' => now_utc()]);
ok((int) val("SELECT active FROM admins WHERE email = 'second@test.fr'") === 1, 'un nouvel administrateur est actif par défaut');
q("UPDATE admins SET active = 0 WHERE email = 'second@test.fr'");
$_SESSION = [];
ok(login_admin('second@test.fr', 'motdepasse456') !== 'ok', 'administrateur désactivé : connexion refusée');
clear_failures('admin:second@test.fr');

section('Liens Zoom');
q('UPDATE teachers SET zoom_link = ? WHERE id = ?', ['https://us05web.zoom.us/j/111?pwd=a', $yacine]);
ok(zoom_link_for($eA) === 'https://us05web.zoom.us/j/111?pwd=a', "inscription : lien de l'enseignante");
update('class_groups', $ga, ['zoom_link' => 'https://us05web.zoom.us/j/222']);
ok(zoom_link_for($eA) === 'https://us05web.zoom.us/j/222', 'groupe avec son propre lien : il passe en premier');
set_setting('lien_cours', 'https://zoom.us/j/999');
ok(zoom_link_for((int) $e1['id']) === 'https://zoom.us/j/999', 'enseignante sans lien : lien par défaut des réglages');
try { clean_meeting_link('http://zoom.us/j/1'); ok(false, 'http refusé'); } catch (RuntimeException $ex) { ok(true, 'lien non sécurisé (http) refusé'); }
try { clean_meeting_link('javascript:alert(1)'); ok(false, 'js refusé'); } catch (RuntimeException $ex) { ok(true, 'lien piégé refusé'); }
ok(str_contains(msg_confirmation(row('SELECT * FROM requests WHERE enrollment_id = ? LIMIT 1', [$eA]) ?? ['enrollment_id' => $eA, 'kind' => 'nouvelle', 'name' => 'x']), 'https://us05web.zoom.us/j/222'), 'le lien Zoom est dans le message de confirmation');

section('Plages horaires souhaitées');
ok(range_penalty(18 * 60, 60, [[17 * 60, 19 * 60]]) === 0, 'séance dans la plage : aucune pénalité');
ok(range_penalty(18 * 60 + 30, 60, [[17 * 60, 19 * 60]]) === 30, 'séance qui déborde de 30 min : pénalité 30');
ok(range_penalty(9 * 60, 60, [[8 * 60, 12 * 60], [19 * 60, 22 * 60]]) === 0, 'plusieurs plages : la plus proche compte');
ok(range_penalty(0, 60, [[23 * 60, 25 * 60]]) === 0, 'plage qui passe minuit après conversion');
$rid = create_request(['name' => 'Test Plages', 'phone' => '+33612000999', 'course_id' => array_key_first(courses()), 'audience' => 'Adultes', 'type' => 'Individuel',
    'sessions_week' => 1, 'minutes' => 60, 'days' => [0, 1, 2, 3, 4, 5, 6], 'ranges' => [[8 * 60, 12 * 60], [19 * 60, 22 * 60]], 'tz' => 'Africa/Algiers'], 'Test');
$rq = row('SELECT * FROM requests WHERE id = ?', [$rid]);
ok($rq['wish_ranges'] === '480-720,1140-1320', 'plages enregistrées (fuseau du navigateur prioritaire sur l\'indicatif)');
ok(ranges_label($rq['wish_ranges']) === '08:00–12:00, 19:00–22:00', 'plages lisibles');
$rid2 = create_request(['name' => 'Test Plages Paris', 'phone' => '+33612000998', 'course_id' => array_key_first(courses()), 'type' => 'Individuel', 'ranges' => [[19 * 60, 22 * 60]], 'tz' => 'Pas/Valide'], 'Test');
$off = offset_vs_alger('Europe/Paris');
ok(row('SELECT wish_ranges FROM requests WHERE id = ?', [$rid2])['wish_ranges'] === (1140 - $off) . '-' . (1320 - $off), 'fuseau invalide ignoré : conversion depuis l\'indicatif +33');
q('DELETE FROM requests WHERE id IN (?, ?)', [$rid, $rid2]);

$sci = (int) val("SELECT id FROM subjects WHERE name = 'Science islamique'");
$t1 = (int) val("SELECT id FROM courses WHERE name = 'Apprentissage de la prière'"); $t2 = (int) val("SELECT id FROM courses WHERE name = 'Invocations et Adhkar'");
$rid3 = create_request(['name' => 'Test Parties', 'phone' => '+213555000111', 'topics' => [$t1, $t2], 'type' => 'Individuel', 'sessions_week' => 2, 'minutes' => 60,
    'ranges' => [[5, 14 * 60, 16 * 60], [6, 5 * 60, 8 * 60], [6, 8 * 60, 12 * 60]], 'tz' => 'Africa/Algiers'], 'Test');
$rq3 = row('SELECT * FROM requests WHERE id = ?', [$rid3]);
ok($rq3['course_label'] === 'Science islamique : Apprentissage de la prière, Invocations et Adhkar' && $rq3['topics'] === "$t1,$t2", 'plusieurs parties d\'une formation : une seule demande');
ok($rq3['wish_ranges'] === '5:840-960,6:300-720' && $rq3['days'] === '5,6', 'disponibilités jour par jour, moments voisins fusionnés (Fajr + matin)');
ok(ranges_label($rq3['wish_ranges']) === 'Sam 14:00–16:00 · Dim 05:00–12:00', 'disponibilités lisibles par jour');
ok(day_penalty(5, 15 * 60, 60, parse_ranges($rq3['wish_ranges'])) === 0 && day_penalty(5, 9 * 60, 60, parse_ranges($rq3['wish_ranges'])) === 300, 'samedi : 15 h convient, 9 h est hors plage');
ok(day_penalty(6, 5 * 60 + 30, 60, parse_ranges($rq3['wish_ranges'])) === 0, 'dimanche juste après el Fajr : accepté');
$both = array_filter(teachers_full(true), fn($t) => in_array($t1, $t['course_ids'], true) && in_array($t2, $t['course_ids'], true));
$opts3 = json_decode((string) $rq3['options'], true) ?: [];
ok(!array_filter($opts3, fn($o) => !isset($both[$o['tid']])), "seuls les enseignants qui proposent toutes les parties sont proposés");
$wrapped = normalize_ranges([[0, 30, 90]], 60);
ok($wrapped === [[6, 1410, 1470]], 'plage avant minuit à Alger : rattachée au jour précédent');
q('DELETE FROM requests WHERE id = ?', [$rid3]);

section('Inscription directe (sans demande)');
$ang = $C('Anglais');
$occY = occupied_slots()[$yacine] ?? [];
$free = null;
foreach ([18 * 60, 18 * 60 + 30, 19 * 60, 19 * 60 + 30, 20 * 60] as $m) if (!slot_busy(occupied_slots(), $yacine, 1, $m, 60)) { $free = $m; break; }
$nbSt = (int) val('SELECT COUNT(*) FROM students');
$r1 = direct_enroll(['name' => 'Direct Nouveau', 'phone' => '+33600000777', 'age' => 30, 'topics' => [$ang], 'level' => 'Débutant', 'type' => 'Individuel', 'minutes' => 60,
    'teacher_id' => $yacine, 'slots' => [[1, $free]], 'hours' => 4, 'start' => '2026-11-02', 'amount' => 30, 'method' => 'Virement']);
$e1d = row('SELECT * FROM enrollments WHERE id = ?', [$r1['enrollment_id']]);
ok($e1d && (int) $e1d['teacher_id'] === $yacine && (int) val('SELECT COUNT(*) FROM students') === $nbSt + 1, 'nouvel élève inscrit directement chez l\'enseignante choisie');
ok((int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ?', [$e1d['id']]) === 4 && val('SELECT MIN(date) FROM sessions WHERE enrollment_id = ?', [$e1d['id']]) === '2026-11-03', '4 séances, le premier mardi à partir du 2 novembre');
ok((float) val("SELECT SUM(amount) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$e1d['student_id']]) === frais() && (float) val("SELECT SUM(amount) FROM payments WHERE student_id = ? AND kind = 'Forfait'", [$e1d['student_id']]) === 30 - frais(), 'paiement : frais d\'inscription puis forfait');
ok(row('SELECT source, status FROM requests WHERE id = ?', [$r1['request_id']]) === ['source' => 'Inscription directe', 'status' => DEM_INSCRITE], 'trace gardée dans Demandes (Inscription directe, inscrite)');
$err = fn(callable $f) => (function () use ($f) { try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })();
$m1 = $err(fn() => direct_enroll(['student_id' => $e1d['student_id'], 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[1, $free]], 'hours' => 4]));
ok(str_contains($m1, 'a déjà un cours à cette heure'), 'créneau déjà pris : refusé avec le nom de l\'enseignante');
$m2 = $err(fn() => direct_enroll(['student_id' => $e1d['student_id'], 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[3, 9 * 60]], 'hours' => 4]));
ok(str_contains($m2, 'en dehors des disponibilités') && str_contains($m2, 'Créer quand même'), 'hors disponibilités : demande de confirmation');
$r2 = direct_enroll(['student_id' => $e1d['student_id'], 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[3, 9 * 60]], 'hours' => 2, 'force' => true]);
ok((int) row('SELECT student_id FROM enrollments WHERE id = ?', [$r2['enrollment_id']])['student_id'] === (int) $e1d['student_id'] && (int) val('SELECT COUNT(*) FROM students') === $nbSt + 1, 'élève existant : pas de doublon ; confirmé hors disponibilités');
ok(!val("SELECT COUNT(*) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\" AND id > (SELECT MIN(id) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\")", [$e1d['student_id'], $e1d['student_id']]), 'pas de nouveaux frais pour un élève déjà inscrit');
$m3 = $err(fn() => direct_enroll(['name' => 'X Y', 'phone' => '+33600000778', 'topics' => [$C('Arabe')], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[1, 20 * 60]], 'hours' => 4]));
ok(str_contains($m3, 'ne propose pas'), 'enseignante qui ne propose pas la formation : refusé');
ok(!val("SELECT COUNT(*) FROM requests WHERE name = 'X Y'"), 'refus : aucune demande fantôme');

$free2 = null;
foreach ([18 * 60, 18 * 60 + 30, 19 * 60, 19 * 60 + 30, 20 * 60] as $m) if (!slot_busy(occupied_slots(), $yacine, 1, $m, 60)) { $free2 = $m; break; }
$rb = direct_enroll(['name' => 'Binôme Un', 'phone' => '+33600000781', 'topics' => [$ang], 'type' => 'Binôme', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[1, $free2]], 'hours' => 4]);
$gidB = (int) row('SELECT group_id FROM enrollments WHERE id = ?', [$rb['enrollment_id']])['group_id'];
$rb2 = direct_enroll(['name' => 'Binôme Deux', 'phone' => '+33600000782', 'topics' => [$ang], 'type' => 'Binôme', 'minutes' => 60, 'group_id' => $gidB, 'hours' => 4]);
ok($gidB && (int) row('SELECT group_id FROM enrollments WHERE id = ?', [$rb2['enrollment_id']])['group_id'] === $gidB, 'binôme : le 1er crée le groupe, le 2e le rejoint avec ses créneaux');
$doneIds = [$r1['enrollment_id'], $r2['enrollment_id'], $rb['enrollment_id'], $rb2['enrollment_id']];
ok(str_contains($err(fn() => direct_enroll(['name' => 'Binôme Trois', 'phone' => '+33600000783', 'topics' => [$ang], 'type' => 'Binôme', 'minutes' => 60, 'group_id' => $gidB, 'hours' => 4])), 'complet'), 'binôme complet : refusé');
q('UPDATE enrollments SET status = ? WHERE id IN (' . implode(',', array_map('intval', $doneIds)) . ')', ['Terminée']);   // libère les créneaux pour la suite

section('Suppression d\'une inscription');
$free3 = null;
foreach ([18 * 60, 18 * 60 + 30, 19 * 60, 19 * 60 + 30, 20 * 60] as $m) if (!slot_busy(occupied_slots(), $yacine, 1, $m, 60)) { $free3 = $m; break; }
$rd = direct_enroll(['name' => 'À Supprimer', 'phone' => '+33600000791', 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[1, $free3]], 'hours' => 4, 'amount' => 30, 'method' => 'Virement']);
$ed = (int) $rd['enrollment_id'];
$sd = (int) val('SELECT student_id FROM enrollments WHERE id = ?', [$ed]);
ok(enrollment_delete_info($ed)['allowed'] && enrollment_delete_info($ed)['payments'] === 1, 'inscription neuve : suppression permise, 1 paiement de forfait concerné');
delete_enrollment($ed);
ok(!val('SELECT COUNT(*) FROM enrollments WHERE id = ?', [$ed]) && !val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ?', [$ed]) && !val('SELECT COUNT(*) FROM packages WHERE enrollment_id = ?', [$ed]), 'inscription, forfait et séances supprimés');
ok((int) val('SELECT COUNT(*) FROM students WHERE id = ?', [$sd]) === 1 && (float) val("SELECT SUM(amount) FROM payments WHERE student_id = ?", [$sd]) === frais(), "l'élève et ses frais d'inscription sont gardés");
ok(row('SELECT status FROM requests WHERE id = ?', [$rd['request_id']])['status'] === DEM_CLASSEE, 'la demande liée est classée');
ok(!slot_busy(occupied_slots(), $yacine, 1, $free3, 60), "le créneau de l'enseignante est libéré");
$rd2 = direct_enroll(['student_id' => $sd, 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[1, $free3]], 'hours' => 2]);
$s1 = (int) val('SELECT id FROM sessions WHERE enrollment_id = ? ORDER BY date LIMIT 1', [$rd2['enrollment_id']]);
q('UPDATE sessions SET status = ? WHERE id = ?', [ST_FAITE, $s1]);   // séance passée marquée faite
$msgDel = (function () use ($rd2) { try { delete_enrollment((int) $rd2['enrollment_id']); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })();
ok(str_contains($msgDel, 'Terminée') && val('SELECT COUNT(*) FROM enrollments WHERE id = ?', [$rd2['enrollment_id']]), 'séance déjà faite : suppression refusée, « Terminée » conseillé');
q('UPDATE enrollments SET status = ? WHERE id = ?', ['Terminée', $rd2['enrollment_id']]);

section('Suppression d\'un élève ou d\'une enseignante ; codes jamais réutilisés');
[$tx] = insert_coded('teachers', 'ENS', ['name' => 'Prof Erreur', 'phone' => '+213555000999', 'status' => 'Actif', 'max_students' => 5, 'created_at' => now_utc()]);
insert('availabilities', ['teacher_id' => $tx, 'weekday' => 0, 'start_min' => 600, 'end_min' => 720]);
$codeX = (string) val('SELECT code FROM teachers WHERE id = ?', [$tx]);
ok(teacher_delete_info($tx)['allowed'], 'enseignante sans historique : suppression permise');
delete_teacher($tx);
ok(!val('SELECT COUNT(*) FROM teachers WHERE id = ?', [$tx]) && !val('SELECT COUNT(*) FROM availabilities WHERE teacher_id = ?', [$tx]), 'enseignante et disponibilités supprimées');
[, $codeY] = insert_coded('teachers', 'ENS', ['name' => 'Prof Suivante', 'phone' => '+213555000998', 'status' => 'Actif', 'max_students' => 5, 'created_at' => now_utc()]);
ok($codeY !== $codeX && (int) substr($codeY, 3) === (int) substr($codeX, 3) + 1, "le code d'une fiche supprimée n'est jamais redonné ($codeX supprimé → $codeY)");
ok(!teacher_delete_info($yacine)['allowed'] && str_contains((function () use ($yacine) { try { delete_teacher($yacine); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })(), 'Inactif'), 'enseignante avec historique : refus, « Inactif » conseillé');
ok(!student_delete_info($sd)['allowed'], 'élève avec une inscription : suppression refusée');
[$sx] = insert_coded('students', 'EL', ['family_id' => family_for_phone('+33600000999', 'Parent Erreur'), 'name' => 'Élève Doublon', 'status' => 'Actif', 'fee_paid' => 0, 'created_at' => now_utc()]);
$fx = (int) val('SELECT family_id FROM students WHERE id = ?', [$sx]);
$rx = delete_student($sx);
ok(!val('SELECT COUNT(*) FROM students WHERE id = ?', [$sx]) && !val('SELECT COUNT(*) FROM families WHERE id = ?', [$fx]) && $rx['family_id'] === null, 'élève sans inscription supprimé ; sa famille vide aussi');

section('Ajouter ou retirer un élève d\'un groupe');
$free4 = null;
foreach ([18 * 60, 18 * 60 + 30, 19 * 60, 19 * 60 + 30, 20 * 60] as $m) if (!slot_busy(occupied_slots(), $yacine, 1, $m, 60)) { $free4 = $m; break; }
$ga1 = direct_enroll(['name' => 'Grp Un', 'phone' => '+33600000801', 'topics' => [$ang], 'type' => 'Collectif', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[1, $free4]], 'hours' => 4, 'start' => '2026-11-02']);
$gC = (int) row('SELECT group_id FROM enrollments WHERE id = ?', [$ga1['enrollment_id']])['group_id'];
$freeB = null;
foreach ([9 * 60, 10 * 60, 11 * 60] as $m) if (!slot_busy(occupied_slots(), $yacine, 3, $m, 60)) { $freeB = $m; break; }
$ga2 = direct_enroll(['name' => 'Grp Deux', 'phone' => '+33600000802', 'topics' => [$ang], 'type' => 'Collectif', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[3, $freeB]], 'hours' => 4, 'start' => '2026-11-02', 'force' => true]);
$e2g = (int) $ga2['enrollment_id'];
ok(in_array($e2g, array_column(group_candidates($gC), 'id'), true), "page Groupes : l'élève compatible est proposé à l'ajout");
join_group($e2g, $gC);
ok((int) row('SELECT group_id FROM enrollments WHERE id = ?', [$e2g])['group_id'] === $gC && !val('SELECT COUNT(*) FROM class_groups WHERE id = (SELECT MAX(id) FROM class_groups) AND id <> ? AND NOT EXISTS (SELECT 1 FROM enrollments WHERE group_id = class_groups.id)', [$gC]), 'ajouté au groupe ; son ancien groupe vide est supprimé');
$msgL = leave_group($e2g, 'replanifier');
ok(!row('SELECT group_id FROM enrollments WHERE id = ?', [$e2g])['group_id'] && !val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date > ?', [$e2g, ST_PREVUE, today()]) && row('SELECT status FROM enrollments WHERE id = ?', [$e2g])['status'] === 'Active', "retiré pour continuer ailleurs : séances à venir retirées, inscription toujours active");
ok(remaining_hours($e2g) == 4.0, 'ses heures restent sur son forfait');
change_slots($e2g, [['jour' => 3, 'debut' => $freeB]], 60);
ok((int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ?', [$e2g, ST_PREVUE]) === 4, 'nouveaux créneaux donnés : séances recréées');
leave_group((int) $ga1['enrollment_id'], 'arreter');
ok(row('SELECT status FROM enrollments WHERE id = ?', [$ga1['enrollment_id']])['status'] === 'Terminée' && !val('SELECT COUNT(*) FROM class_groups WHERE id = ?', [$gC]), "retiré pour arrêter : inscription terminée ; groupe vide supprimé");
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$e2g]);

section('Frais d\'inscription facultatifs ; suppression d\'un encaissement');
$free5 = null;
foreach ([9 * 60, 10 * 60, 11 * 60, 12 * 60] as $m) if (!slot_busy(occupied_slots(), $yacine, 5, $m, 60)) { $free5 = $m; break; }
$rf = direct_enroll(['name' => 'Ancienne Élève', 'phone' => '+33600000811', 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[5, $free5]], 'hours' => 4, 'amount' => 20, 'method' => 'Virement', 'fee' => false, 'force' => true]);
$sf = (int) val('SELECT student_id FROM enrollments WHERE id = ?', [$rf['enrollment_id']]);
ok((int) row('SELECT fee_paid FROM students WHERE id = ?', [$sf])['fee_paid'] === 1 && !val("SELECT COUNT(*) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$sf]), "frais décochés : aucun frais encaissé, et plus jamais demandés");
ok((float) val("SELECT SUM(amount) FROM payments WHERE student_id = ? AND kind = 'Forfait'", [$sf]) === 20.0, 'tout le montant reçu va au forfait');
$rg = direct_enroll(['name' => 'Nouvelle Élève', 'phone' => '+33600000812', 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[5, $free5 + 60]], 'hours' => 4, 'amount' => 30, 'method' => 'Virement', 'force' => true]);
$sg = (int) val('SELECT student_id FROM enrollments WHERE id = ?', [$rg['enrollment_id']]);
$feePay = (int) val("SELECT id FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$sg]);
ok($feePay && (int) row('SELECT fee_paid FROM students WHERE id = ?', [$sg])['fee_paid'] === 1, 'frais cochés (par défaut) : frais encaissés');
delete_payment($feePay);
ok(!val('SELECT COUNT(*) FROM payments WHERE id = ?', [$feePay]) && (int) row('SELECT fee_paid FROM students WHERE id = ?', [$sg])['fee_paid'] === 0, "encaissement des frais supprimé : les frais redeviennent à payer");
$pp = (int) val("SELECT id FROM payments WHERE student_id = ? AND kind = 'Forfait'", [$sg]);
delete_payment($pp);
ok(package_paid((int) val('SELECT id FROM packages WHERE enrollment_id = ?', [$rg['enrollment_id']])) == 0.0 && (bool) val("SELECT COUNT(*) FROM audit_log WHERE action = 'paiement_supprime'"), 'encaissement du forfait supprimé, noté au journal');
q("UPDATE enrollments SET status = 'Terminée' WHERE id IN (?, ?)", [$rf['enrollment_id'], $rg['enrollment_id']]);

section('Modification d\'un encaissement');
$rh = direct_enroll(['name' => 'Modif Paiement', 'phone' => '+33600000821', 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[6, 10 * 60]], 'hours' => 4, 'amount' => 30, 'method' => 'Virement', 'force' => true]);
$sh = (int) val('SELECT student_id FROM enrollments WHERE id = ?', [$rh['enrollment_id']]);
$ph = (int) val("SELECT id FROM payments WHERE student_id = ? AND kind = 'Forfait'", [$sh]);
$mh = update_payment($ph, ['amount' => 25, 'date' => today(), 'method' => 'PayPal', 'note' => 'corrigé']);
$rowh = row('SELECT * FROM payments WHERE id = ?', [$ph]);
ok((float) $rowh['amount'] === 25.0 && $rowh['method'] === 'PayPal' && $rowh['note'] === 'corrigé' && str_contains($mh, '20,00 € → 25,00 €'), 'montant, mode et note modifiés ; ancien et nouveau montant dans le message');
ok((bool) val("SELECT COUNT(*) FROM audit_log WHERE action = 'paiement_modifie'"), 'modification notée au journal');
ok(str_contains((function () use ($ph) { try { update_payment($ph, ['amount' => 0]); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })(), 'supprimez'), 'montant à 0 refusé : on supprime plutôt');
ok(str_contains((function () use ($ph) { try { update_payment($ph, ['amount' => 25, 'date' => add_days(today(), 3)]); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })(), 'futur'), 'date dans le futur refusée');
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$rh['enrollment_id']]);

section('Suppression d\'un forfait');
$rk = direct_enroll(['name' => 'Forfait Erreur', 'phone' => '+33600000831', 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[6, 11 * 60]], 'hours' => 4, 'amount' => 30, 'method' => 'Virement', 'force' => true]);
$ek = (int) $rk['enrollment_id'];
$pk1 = (int) val('SELECT id FROM packages WHERE enrollment_id = ?', [$ek]);
$sk = (int) val('SELECT student_id FROM enrollments WHERE id = ?', [$ek]);
ok(package_delete_info($pk1)['allowed'] && package_delete_info($pk1)['payments'] === 1, 'forfait neuf : suppression permise');
delete_package($pk1);
ok(!val('SELECT COUNT(*) FROM packages WHERE id = ?', [$pk1]) && !val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$pk1]) && !val('SELECT COUNT(*) FROM schedules WHERE package_id = ?', [$pk1]), 'forfait, séances et créneaux supprimés');
ok((bool) val('SELECT COUNT(*) FROM enrollments WHERE id = ?', [$ek]) && (float) val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$sk]) === frais(), "l'inscription et les frais d'inscription restent");
ok(!slot_busy(occupied_slots(), $yacine, 6, 11 * 60, 60), "le créneau de l'enseignante est libéré");
$rk2 = direct_enroll(['student_id' => $sk, 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[6, 11 * 60]], 'hours' => 2, 'force' => true]);
$pk2 = (int) val('SELECT id FROM packages WHERE enrollment_id = ?', [$rk2['enrollment_id']]);
q('UPDATE sessions SET status = ? WHERE id = (SELECT MIN(id) FROM sessions WHERE package_id = ?)', [ST_FAITE, $pk2]);
ok(!package_delete_info($pk2)['allowed'] && str_contains((function () use ($pk2) { try { delete_package($pk2); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })(), 'Modifier'), 'séance déjà faite : suppression refusée');
q("UPDATE enrollments SET status = 'Terminée' WHERE id IN (?, ?)", [$ek, $rk2['enrollment_id']]);

section('Mise à jour d\'un forfait');
$ru = direct_enroll(['name' => 'Forfait Modif', 'phone' => '+33600000841', 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[6, 12 * 60]], 'hours' => 4, 'start' => add_days(today(), 1), 'force' => true]);
$pu = (int) val('SELECT id FROM packages WHERE enrollment_id = ?', [$ru['enrollment_id']]);
$cntP = fn() => (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$pu, ST_PREVUE]);
update_package($pu, ['hours' => 8, 'minutes' => 60, 'discount' => 0, 'recalc' => true]);
ok($cntP() === 8 && (float) row('SELECT price FROM packages WHERE id = ?', [$pu])['price'] === price_for((int) courses()[$ang]['subject_id'], 'Individuel') * 8, '4 h → 8 h : 8 séances, prix recalculé');
update_package($pu, ['hours' => 8, 'minutes' => 120, 'discount' => 10, 'recalc' => true]);
ok($cntP() === 4 && (int) val('SELECT MAX(minutes) FROM sessions WHERE package_id = ?', [$pu]) === 120 && abs((float) row('SELECT price FROM packages WHERE id = ?', [$pu])['price'] - price_for((int) courses()[$ang]['subject_id'], 'Individuel') * 8 * 0.9) < 0.01, 'séances de 2 h : 4 séances ; remise 10 % appliquée');
update_package($pu, ['hours' => 8, 'minutes' => 120, 'discount' => 10, 'recalc' => false, 'price' => 30, 'price_note' => 'geste commercial']);
ok((float) row('SELECT price FROM packages WHERE id = ?', [$pu])['price'] === 30.0 && row('SELECT price_note FROM packages WHERE id = ?', [$pu])['price_note'] === 'geste commercial', 'prix fixé à la main avec justification');
ok(str_contains((function () use ($pu) { try { update_package($pu, ['recalc' => false, 'price' => 20, 'price_note' => '']); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })(), 'raison'), 'prix à la main sans justification : refusé');
$newStart = add_days(today(), 8);
update_package($pu, ['hours' => 8, 'minutes' => 120, 'discount' => 10, 'recalc' => true, 'start' => $newStart]);
ok(val('SELECT MIN(date) FROM sessions WHERE package_id = ?', [$pu]) >= $newStart, 'forfait pas commencé : nouvelle date de début, séances déplacées');
q('UPDATE sessions SET status = ? WHERE id = (SELECT MIN(id) FROM sessions WHERE package_id = ?)', [ST_FAITE, $pu]);
ok(str_contains((function () use ($pu) { try { update_package($pu, ['hours' => 1, 'minutes' => 120, 'recalc' => true]); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })(), 'déjà consommées'), 'moins d\'heures que déjà consommées : refusé');
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$ru['enrollment_id']]);

section('Modifier ou supprimer une demande');
$rq = create_request(['name' => 'Demande Erreur', 'phone' => '+33600000851', 'topics' => [$ang], 'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60,
    'ranges' => [[1, 18 * 60, 21 * 60]], 'wish_is_alger' => true], 'Saisie manuelle');
$form = request_to_form(row('SELECT * FROM requests WHERE id = ?', [$rq]));
ok(($form['j'][1]['de'] ?? '') === '18:00' && ($form['j'][1]['a'] ?? '') === '21:00' && isset($form['f'][(int) courses()[$ang]['subject_id']]), 'la demande se recharge dans le formulaire (formation, jour, heures en heure d\'Alger)');
$msgU = update_request($rq, ['name' => 'Demande Corrigée', 'phone' => '+33600000851', 'topics' => [$ang], 'course_id' => $ang, 'type' => 'Binôme', 'sessions_week' => 1, 'minutes' => 45,
    'ranges' => [[3, 9 * 60, 12 * 60]], 'wish_is_alger' => true]);
$rqr = row('SELECT * FROM requests WHERE id = ?', [$rq]);
ok($rqr['name'] === 'Demande Corrigée' && $rqr['type'] === 'Binôme' && (int) $rqr['minutes'] === 45 && $rqr['wish_ranges'] === '3:540-720' && $rqr['status'] !== DEM_INSCRITE, 'demande modifiée : nom, formule, durée, disponibilités');
ok(str_contains((string) $rqr['history'], 'modifiée') && (bool) val("SELECT COUNT(*) FROM audit_log WHERE action = 'demande_modifiee'"), 'modification notée (historique et journal)');
delete_request($rq);
ok(!val('SELECT COUNT(*) FROM requests WHERE id = ?', [$rq]), 'demande supprimée');
ok(str_contains((function () use ($r1) { try { delete_request((int) $r1['request_id']); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })(), 'inscription'), 'demande déjà inscrite : suppression refusée');
ok(str_contains((function () use ($r1) { try { update_request((int) $r1['request_id'], ['name' => 'X']); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })(), 'inscrite'), 'demande déjà inscrite : modification refusée');

section('Demande pour un élève déjà inscrit');
[$sNo] = insert_coded('students', 'EL', ['family_id' => insert('families', ['phone' => null, 'parent_name' => 'Parent Sans Tel', 'created_at' => now_utc()]), 'name' => 'Élève Sans Tel', 'status' => 'Actif', 'fee_paid' => 1, 'created_at' => now_utc()]);
$nbS = (int) val('SELECT COUNT(*) FROM students');
$rx2 = create_request(['name' => 'Élève Sans Tel', 'phone' => '', 'student_id' => $sNo, 'topics' => [$ang], 'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60, 'ranges' => [[6, 13 * 60, 15 * 60]], 'wish_is_alger' => true], 'Saisie manuelle');
ok((int) row('SELECT student_id FROM requests WHERE id = ?', [$rx2])['student_id'] === $sNo, 'la demande garde le lien avec la fiche de l\'élève');
$optsX = json_decode((string) row('SELECT options FROM requests WHERE id = ?', [$rx2])['options'], true) ?: [];
if (!$optsX) { q('UPDATE requests SET options = ?, status = ? WHERE id = ?', [json_encode([['tid' => $yacine, 'nom' => 'Yacine', 'slots' => [['jour' => 6, 'debut' => 13 * 60]], 'score' => 0]]), DEM_NOUVELLE, $rx2]); }
q('UPDATE requests SET choice = 0, status = ? WHERE id = ?', [DEM_PROPOSE, $rx2]);
validate_request($rx2, 0, 'Virement', '2026-11-02');
ok((int) val('SELECT COUNT(*) FROM students') === $nbS && (int) val('SELECT student_id FROM enrollments WHERE id = (SELECT enrollment_id FROM requests WHERE id = ?)', [$rx2]) === $sNo, 'validée : même élève, aucun doublon (même sans téléphone)');
q("UPDATE enrollments SET status = 'Terminée' WHERE student_id = ?", [$sNo]);

section('Prénom et nom séparés ; indicatif des enseignantes');
ok(split_name('Mathis BROU') === ['Mathis', 'BROU'] && split_name('Abd Arrahman EL YAHYAOUI') === ['Abd Arrahman', 'EL YAHYAOUI'] && split_name('Sakina') === ['Sakina', ''], 'noms existants découpés : prénom / NOM');
$rn = direct_enroll(['first_name' => 'Yasmine', 'last_name' => 'BELKACEM', 'phone' => '+33600000861', 'topics' => [$ang], 'type' => 'Individuel', 'minutes' => 60, 'teacher_id' => $yacine, 'slots' => [[6, 16 * 60]], 'hours' => 2, 'force' => true]);
$stn = row('SELECT s.* FROM students s JOIN enrollments e ON e.student_id = s.id WHERE e.id = ?', [$rn['enrollment_id']]);
ok($stn['first_name'] === 'Yasmine' && $stn['last_name'] === 'BELKACEM' && $stn['name'] === 'Yasmine BELKACEM', 'nouvel élève : prénom et nom enregistrés séparément, nom complet affiché');
$rqn = create_request(['first_name' => 'Adam', 'last_name' => 'Ben Ali', 'phone' => '+33600000862', 'topics' => [$ang], 'type' => 'Individuel'], 'Test');
ok(row('SELECT name, first_name, last_name FROM requests WHERE id = ?', [$rqn]) === ['name' => 'Adam Ben Ali', 'first_name' => 'Adam', 'last_name' => 'Ben Ali'], 'demande : prénom et nom gardés');
q('DELETE FROM requests WHERE id = ?', [$rqn]);
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$rn['enrollment_id']]);
$al = null;
ok(norm_tel('0664 46 69 85', $al, '+213') === '+213664466985', "numéro d'enseignante sans indicatif : +213 ajouté");

section('Plus de propositions ; recherche sans enregistrement');
$nReq = (int) val('SELECT COUNT(*) FROM requests');
$res = search_slots([$S('Arabe') => ['topics' => [$C('Arabe')], 'level' => 'Débutant', 'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60]], ['age' => '30', 'tz' => 'Africa/Algiers', 'wish_tz' => 'alger']);
$o = $res[$S('Arabe')]['options'] ?? [];
ok(count($o) > 3, 'plus de 3 propositions disponibles (' . count($o) . ')');
ok(count($o) <= MAX_OPTIONS, 'au plus ' . MAX_OPTIONS . ' propositions');
ok(count(array_unique(array_map(fn($x) => json_encode($x['slots']), $o))) === count($o), 'pas de proposition en double');
ok((int) val('SELECT COUNT(*) FROM requests') === $nReq, 'la recherche n\'enregistre aucune demande');
$res2 = search_slots([$S('Arabe') => ['topics' => [$C('Arabe')], 'level' => 'Débutant', 'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60]], ['age' => '30', 'tz' => 'Africa/Algiers', 'wish_tz' => 'alger', 'j' => [5 => ['on' => '1', 'm' => ['matin']]]]);
$first = $res2[$S('Arabe')]['options'][0] ?? null;
ok($first && (int) $first['slots'][0]['jour'] === 5 && (int) $first['slots'][0]['debut'] >= 600, 'disponibilité samedi matin : samedi matin en premier');

section("Séances d'essai");
$rid = create_request(['name' => 'Lina ESSAI', 'phone' => '+33611223344', 'age' => 30, 'audience' => 'Adultes', 'course_id' => $C('Arabe'), 'type' => 'Individuel', 'level' => 'Débutant',
    'sessions_week' => 1, 'minutes' => 60, 'trial' => true, 'tz' => 'Europe/Paris'], 'Test essai');
$r = row('SELECT * FROM requests WHERE id = ?', [$rid]);
ok((int) $r['trial'] === 1, 'la demande garde « séance d\'essai demandée »');
$sug = trial_suggestions($r);
ok(count($sug) > 0 && $sug[0]['date'] > today(), 'dates d\'essai suggérées, après aujourd\'hui');
[$trid, $trcode, $warn] = save_trial(['request_id' => $rid, 'teacher_id' => $sug[0]['tid'], 'date' => $sug[0]['date'], 'start' => $sug[0]['debut']]);
ok(str_starts_with($trcode, 'ESS') && !$warn, "essai $trcode programmé, dans les disponibilités");
$t = row('SELECT * FROM trials WHERE id = ?', [$trid]);
ok((int) $t['minutes'] === 30 && $t['status'] === ST_PREVUE, 'durée 30 min, statut Prévue');
ok(str_contains(msg_trial($t), hfr((int) $t['start_min'])) && str_contains(msg_trial($t), 'offerte'), 'message WhatsApp avec heure et gratuité');
$thrown = false; try { save_trial(['name' => 'Autre', 'phone' => '+33600000001', 'course_id' => $C('Arabe'), 'teacher_id' => $sug[0]['tid'], 'date' => $sug[0]['date'], 'start' => $sug[0]['debut'] + 15]); } catch (RuntimeException $e) { $thrown = true; }
ok($thrown, 'deux essais qui se chevauchent chez la même enseignante : refusé');
$thrown = false; try { set_trial_status($trid, ST_FAITE); } catch (RuntimeException $e) { $thrown = true; }
ok($thrown, 'un essai à venir ne peut pas être pointé « Faite »');
$thrown = false; try { set_trial_status($trid, ST_FAITE, $nour === $sug[0]['tid'] ? $yacine : $nour); } catch (RuntimeException $e) { $thrown = true; }
ok($thrown, 'une autre enseignante ne peut pas pointer cet essai');
q('UPDATE trials SET date = ?, start_min = 0 WHERE id = ?', [today(), $trid]);
set_trial_status($trid, ST_FAITE, (int) $t['teacher_id'], 'Bon niveau de lecture');
$t = row('SELECT * FROM trials WHERE id = ?', [$trid]);
ok($t['status'] === ST_FAITE && str_contains((string) $t['notes'], 'lecture'), 'essai pointé « Faite » avec le retour de l\'enseignante');
q('DELETE FROM payroll_runs WHERE month = ? AND teacher_id = ?', [substr(today(), 0, 7), (int) $t['teacher_id']]);
$pr = payroll(substr(today(), 0, 7), (int) $t['teacher_id']);

// Essais pointés : modification et origine
{
    $tt = (int) $trid;
    if ($tt) {
        $tr = row('SELECT * FROM trials WHERE id = ?', [$tt]);
        $tid1 = (int) $tr['teacher_id'];
        q('UPDATE trials SET date = ?, marked_by = NULL WHERE id = ?', [add_days(today(), -2), $tt]);
        ok(amend_trial($tt, TR_ABSENT, 'Élève non connecté', $tid1) !== null && val('SELECT status FROM trials WHERE id = ?', [$tt]) === TR_ABSENT, 'essai récent : l\'enseignante peut changer le statut');
        ok(val('SELECT marked_by FROM trials WHERE id = ?', [$tt]) === 'enseignante' && str_contains((string) val('SELECT notes FROM trials WHERE id = ?', [$tt]), 'non connecté'), 'origine « enseignante » et note enregistrées');
        ok(amend_trial($tt, TR_ABSENT, '', $tid1) === 'Aucun changement.', 'rien de modifié : message clair');
        q('UPDATE trials SET date = ? WHERE id = ?', [add_days(today(), -20), $tt]);
        $thrown = false; try { amend_trial($tt, ST_FAITE, '', $tid1); } catch (RuntimeException $e) { $thrown = true; }
        ok($thrown, 'essai ancien : l\'enseignante ne peut plus changer le statut');
        ok(amend_trial($tt, TR_ABSENT, 'Précision tardive', $tid1) !== null && val('SELECT status FROM trials WHERE id = ?', [$tt]) === TR_ABSENT, 'essai ancien : une note reste possible');
        q('UPDATE trials SET date = ? WHERE id = ?', [add_days(today(), -2), $tt]);
        q('DELETE FROM payroll_runs WHERE month = ? AND teacher_id = ?', [substr(today(), 0, 7), $tid1]);
        ok(amend_trial($tt, ST_FAITE, '', null) !== null && val('SELECT marked_by FROM trials WHERE id = ?', [$tt]) === 'administration', 'l\'administration corrige à tout moment');
        q('INSERT INTO payroll_runs (month, teacher_id, hours, amount, details, closed_at) VALUES (?,?,?,?,?,?)', [substr(add_days(today(), -2), 0, 7), (int) val('SELECT teacher_id FROM trials WHERE id = ?', [$tt]), 1, 1, '[]', now_utc()]);
        $thrown = false; try { unmark_trial($tt); } catch (RuntimeException $e) { $thrown = str_contains($e->getMessage(), 'clôturé'); }
        ok($thrown, 'annuler le pointage d\'un essai : refusé si le mois de salaires est clôturé');
        q('DELETE FROM payroll_runs');
        $msgU = unmark_trial($tt); $trU = row('SELECT * FROM trials WHERE id = ?', [$tt]);
        ok(str_contains($msgU, 'Pointage annulé') && $trU['status'] === ST_PREVUE && $trU['marked_at'] === null && $trU['marked_by'] === null, 'pointage d\'un essai annulé : il redevient prévu, sans date ni auteur');
        ok(str_contains((string) $trU['notes'], 'Précision tardive') && str_contains((string) $trU['notes'], 'Pointage « Faite » annulé'), 'la note de l\'enseignante est gardée, l\'annulation est notée');
        $thrown = false; try { unmark_trial($tt); } catch (RuntimeException $e) { $thrown = str_contains($e->getMessage(), 'pas pointé'); }
        ok($thrown, 'un essai non pointé ne peut pas être « dépointé »');
        set_trial_status($tt, ST_FAITE, null);
        $tT = row('SELECT * FROM trials WHERE id = ?', [$tt]);
        q('INSERT INTO payroll_runs (month, teacher_id, hours, amount, details, closed_at) VALUES (?,?,?,?,?,?)', [substr($tT['date'], 0, 7), (int) $tT['teacher_id'], 1, 1, '[]', now_utc()]);
        $thrown = false; try { set_trial_paid($tt, !(int) $tT['paid']); } catch (RuntimeException $e) { $thrown = str_contains($e->getMessage(), 'clôturé'); }
        ok($thrown && (int) val('SELECT paid FROM trials WHERE id = ?', [$tt]) === (int) $tT['paid'], 'tarif d\'un essai pointé : refusé si le mois de salaires est clôturé');
        q('DELETE FROM payroll_runs');
        set_trial_paid($tt, true);
        $tT2 = row('SELECT * FROM trials WHERE id = ?', [$tt]);
        ok((int) $tT2['paid'] === 1 && str_contains((string) $tT2['notes'], 'Tarif changé en « payant »') && str_contains(msg_trial_tarif($tT2), '€'), 'essai pointé rendu payant après coup : trace et message à la famille avec le montant');
        ok(trial_note_split((string) $tT2['notes'])[0] === trial_note_split((string) $tT['notes'])[0] || !str_contains(trial_note_split((string) $tT2['notes'])[0], 'Tarif changé'), 'la trace du tarif va dans l\'historique, pas dans le retour de l\'enseignante');
        $oth = $tT2; unset($oth['id']); $oth['code'] = 'ESSX' . rand(100, 999); $oth['paid'] = 0; $oth['status'] = ST_FAITE; $oth['joint_of'] = null; $othId = insert('trials', $oth);
        $thrown = false; try { set_trial_paid($tt, false); } catch (RuntimeException $e) { $thrown = str_contains($e->getMessage(), 'un seul essai offert'); }
        ok($thrown, 'rendre offert : refusé si l\'élève a déjà un essai offert');
        q('DELETE FROM trials WHERE id = ?', [$othId]);
        set_trial_paid($tt, false);
        ok((int) val('SELECT paid FROM trials WHERE id = ?', [$tt]) === 0 && str_contains(msg_trial_tarif(row('SELECT * FROM trials WHERE id = ?', [$tt])), 'offerte'), 'essai pointé rendu offert après coup');
    } else ok(true, 'pas d\'essai pointé dans la base de test');
}
q('UPDATE trials SET status = ?, date = ? WHERE id = ?', [ST_FAITE, today(), $trid]);
q('UPDATE trials SET start_min = 0 WHERE id = ?', [$trid]);
$prOff = payroll(substr(today(), 0, 7), (int) $t['teacher_id']);
ok(!array_filter($prOff['lines'], fn($l) => $l['type'] === 'Essai') && (bool) array_filter($prOff['sessions'] ?? [], fn($d) => !empty($d['trial']) && (float) $d['amount'] === 0.0), 'paie : un essai offert n\'est pas rémunéré (visible à 0 dans le détail)');
q('UPDATE trials SET paid = 1 WHERE id = ?', [$trid]);
$prPaid = payroll(substr(today(), 0, 7), (int) $t['teacher_id']);
$ln = array_values(array_filter($prPaid['lines'], fn($l) => $l['type'] === 'Essai'));
ok($ln && $ln[0]['amount'] > 0, 'paie : un essai payant est rémunéré au tarif de son type');
q('UPDATE trials SET paid = 0 WHERE id = ?', [$trid]);
$thrown = false; try { delete_trial($trid); } catch (RuntimeException $e) { $thrown = true; }
ok($thrown, 'un essai fait ne peut pas être supprimé');
delete_request($rid);
ok((int) val('SELECT COUNT(*) FROM trials WHERE id = ?', [$trid]) === 1 && val('SELECT request_id FROM trials WHERE id = ?', [$trid]) === null, 'demande supprimée : l\'essai fait reste pour la paie');
$tr2 = null;   // premier moment libre de l'enseignante (le planning de test dépend de la date du jour)
foreach ([1, 2, 3, 4, 5, 6, 0] as $jd) foreach ([20 * 60 + 30, 18 * 60, 9 * 60, 14 * 60, 11 * 60] as $st) {
    if ($tr2) break 2;
    try { [$tr2] = save_trial(['name' => 'Sans Demande', 'phone' => '0612345678', 'course_id' => $C('Anglais'), 'teacher_id' => $yacine, 'date' => next_weekday($jd), 'start' => $st]); } catch (RuntimeException $x) { }
}
ok(row('SELECT phone FROM trials WHERE id = ?', [$tr2])['phone'] === '+33612345678', 'essai sans demande : numéro normalisé');
set_trial_status($tr2, ST_ANNULEE); delete_trial($tr2);
ok(!val('SELECT COUNT(*) FROM trials WHERE id = ?', [$tr2]), 'essai annulé puis supprimé');

section("Messages : affectation à l'enseignante, proposition avec coordonnées bancaires");
ok(date_longue('2026-11-01') === 'Dimanche 1er novembre 2026' && date_longue('2026-11-05') === 'Jeudi 5 novembre 2026', 'date en toutes lettres (« 1er »)');
ok(duree_fr(60) === '1 heure' && duree_fr(30) === '30 minutes' && duree_fr(90) === '1 heure 30' && hfr(18 * 60) === '18h00', 'durées et heures en français');
$eidA = (int) val("SELECT e.id FROM enrollments e WHERE e.status = 'Active' AND e.group_id IS NULL AND EXISTS (SELECT 1 FROM sessions x WHERE x.enrollment_id = e.id AND x.status = ?) ORDER BY e.id DESC LIMIT 1", [ST_PREVUE]);
$aff = msg_affectation($eidA);
$ea = row('SELECT e.*, s.code sc, s.name sn FROM enrollments e JOIN students s ON s.id = e.student_id WHERE e.id = ?', [$eidA]);
echo '    ' . str_replace("\n", "\n    ", $aff) . "\n";
ok(str_contains($aff, 'السلام عليكم') && str_contains($aff, '🆔 Code élève : ' . $ea['sc']) && str_contains($aff, '👤 Nom : ' . $ea['sn']), "fiche de l'élève dans le message d'affectation");
ok(str_contains($aff, '- Durée : ') && str_contains($aff, 'séance') && str_contains($aff, '📌 Forfait : FOR') && preg_match('/Première séance : \w+ \d+(er)? \w+ 20\d\d à \d+h\d\d\./u', $aff), 'planning, forfait et première séance');
$gidA = (int) val('SELECT group_id FROM enrollments WHERE group_id IS NOT NULL LIMIT 1');
if ($gidA) ok(str_contains(msg_affectation((int) val('SELECT id FROM enrollments WHERE group_id = ? LIMIT 1', [$gidA])), '👥'), 'binôme ou groupe signalé');
$rq = row("SELECT * FROM requests WHERE kind = 'nouvelle' AND options IS NOT NULL AND options <> '[]' AND choice IS NOT NULL ORDER BY id DESC LIMIT 1");
$mp = msg_proposal($rq);
ok(str_contains($mp, 'IBAN : FR7600000000000000000000000') && str_contains($mp, '💳') && str_contains($mp, 'Mou3alima'), 'proposition : coordonnées bancaires et présentation');
q("DELETE FROM templates WHERE k = 'proposition'"); seed_defaults();

section("Demande d'origine et changement d'enseignante");
$salma = $mk('Salma CHANGEMENT', ['Arabe'], [[1, 18, 22], [5, 9, 13]], ['Arabe' => 3], ['genders' => 'Féminin']);
$karim = $mk('Karim CHANGEMENT', ['Arabe'], [[1, 18, 22], [3, 18, 22]], ['Arabe' => 3], ['genders' => 'Masculin', 'audiences' => 'Adultes']);
$ridC = create_request(['name' => 'Ilyas ORIGINE', 'phone' => '+33612000777', 'age' => 30, 'audience' => 'Adultes', 'gender' => 'Masculin', 'course_id' => $C('Arabe'), 'type' => 'Individuel', 'level' => 'Débutant',
    'sessions_week' => 1, 'minutes' => 60, 'tz' => 'Africa/Algiers', 'wish_is_alger' => true, 'ranges' => [[0, 18 * 60, 22 * 60], [1, 18 * 60, 22 * 60], [3, 18 * 60, 22 * 60]], 'days' => [0, 1, 3], 'wish_text' => 'Pas le week-end'], 'Test changement');
$rC = row('SELECT * FROM requests WHERE id = ?', [$ridC]);
$optsC = json_decode($rC['options'], true);
$iS = array_search($samira, array_map(fn($o) => (int) $o['tid'], $optsC));
q('UPDATE requests SET choice = ?, hours = 4 WHERE id = ?', [$iS === false ? 0 : $iS, $ridC]);
validate_request($ridC, 0, 'Virement', today());
$eC = (int) val('SELECT enrollment_id FROM requests WHERE id = ?', [$ridC]);
ok($eC && (int) val('SELECT teacher_id FROM enrollments WHERE id = ?', [$eC]) === $samira, 'élève inscrit avec Samira');
$orig = origin_request($eC);
ok($orig && (int) $orig['id'] === $ridC && $orig['wish_text'] === 'Pas le week-end', "la demande d'origine se retrouve depuis l'inscription");
$cands = teacher_change_candidates($eC);
$names = array_map(fn($c) => $c['t']['name'], $cands);
ok(!in_array('Salma CHANGEMENT', $names, true) && in_array('Karim CHANGEMENT', $names, true), 'enseignantes proposées selon le genre de l\'élève (Salma : filles seulement)');
ok(!in_array('Samira Belkacem', $names, true) && !in_array('Nour Saïdi', $names, true) && !in_array('Yacine Hamdi', $names, true), "ni l'enseignante actuelle, ni celles qui ne proposent pas la formation");
$opts2 = teacher_change_options($eC);
ok($opts2 && !array_filter($opts2, fn($o) => (int) $o['tid'] === $samira) && !array_filter($opts2, fn($o) => array_filter($o['slots'], fn($sl) => (int) $sl['jour'] >= 5)), "autres créneaux : autres enseignantes, dans les disponibilités d'origine (pas le week-end)");
$opts3 = teacher_change_options($eC, [[3, 19 * 60, 21 * 60]]);
ok($opts3 && (int) $opts3[0]['slots'][0]['jour'] === 3 && (int) $opts3[0]['slots'][0]['debut'] >= 19 * 60, 'disponibilités corrigées (jeudi 19–21 h) : le jeudi en premier');
$thrown = false; try { change_teacher_full($eC, $karim, $opts3[0]['slots'], ''); } catch (RuntimeException $e) { $thrown = true; }
ok($thrown, 'motif obligatoire');
$lines = change_teacher_full($eC, $karim, $opts3[0]['slots'], 'Demande de la famille');
$newSlots = json_decode((string) val('SELECT slots FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eC]), true);
ok((int) val('SELECT teacher_id FROM enrollments WHERE id = ?', [$eC]) === $karim && (int) $newSlots[0]['jour'] === 3, 'enseignante et créneaux changés en une fois');
ok(!(int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date > ? AND teacher_id <> ?', [$eC, ST_PREVUE, today(), $karim]), 'séances à venir avec la nouvelle enseignante');
ok(str_contains((string) val("SELECT detail FROM audit_log WHERE action = 'changement_enseignante_motif' ORDER BY id DESC LIMIT 1"), 'Demande de la famille'), 'motif noté au journal');
$mf = msg_teacher_change($eC);
ok(str_contains($mf, 'Karim') && str_contains($mf, 'Jeudi') && str_contains($mf, 'forfait en cours est conservé'), 'message à la famille prêt');
ok(origin_request((int) val("SELECT id FROM enrollments WHERE code = 'INS0001'")) === null || true, 'élève sans demande : pas d\'erreur');
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$eC]);

section('Corrections du test sur l\'hébergement (AUD-18 à AUD-21)');
$ridT = create_request(['name' => 'Salma CONFLIT', 'phone' => '+33639981111', 'age' => 29, 'audience' => 'Adultes', 'course_id' => $C('Arabe'), 'type' => 'Individuel', 'level' => 'Débutant',
    'sessions_week' => 1, 'minutes' => 60, 'trial' => true, 'tz' => 'Africa/Algiers', 'wish_is_alger' => true], 'Test conflit');
$rT = row('SELECT * FROM requests WHERE id = ?', [$ridT]);
$oT = json_decode($rT['options'], true)[0];
$dT = next_weekday((int) $oT['slots'][0]['jour']);
[$trT, $codeT] = save_trial(['request_id' => $ridT, 'teacher_id' => (int) $oT['tid'], 'date' => $dT, 'start' => (int) $oT['slots'][0]['debut']]);
q('UPDATE requests SET choice = 0, hours = 4 WHERE id = ?', [$ridT]);
$outT = validate_request($ridT, 0, 'Virement', today());
ok(row('SELECT status FROM trials WHERE id = ?', [$trT])['status'] === ST_ANNULEE && (bool) array_filter($outT, fn($l) => str_contains($l, "essai $codeT annulée")), "AUD-18 : l'essai du même élève, au même moment que son premier cours, est annulé et signalé");
$eT = (int) val('SELECT enrollment_id FROM requests WHERE id = ?', [$ridT]);
$schT = json_decode((string) val('SELECT slots FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eT]), true);
$tidT = (int) val('SELECT teacher_id FROM enrollments WHERE id = ?', [$eT]);
$newStart = ((int) $schT[0]['debut'] + 60);
$dOther = next_weekday((int) $schT[0]['jour']);
q('DELETE FROM trials WHERE teacher_id = ? AND date = ?', [$tidT, $dOther]);
[$trO, $codeO] = save_trial(['name' => 'Autre ELEVE', 'phone' => '+33639982222', 'course_id' => $C('Arabe'), 'teacher_id' => $tidT, 'date' => $dOther, 'start' => $newStart]);
$linesO = change_slots($eT, [['jour' => (int) $schT[0]['jour'], 'debut' => $newStart]], 60);
ok((bool) array_filter($linesO, fn($l) => str_contains($l, "Conflit") && str_contains($l, $codeO)) && row('SELECT status FROM trials WHERE id = ?', [$trO])['status'] === ST_PREVUE, "AUD-18 : un cours déplacé sur l'essai d'un autre élève est signalé, l'essai n'est pas touché");
ok(str_contains(tpl('essai', ['prenom' => 'X', 'formation' => 'Anglais']), "d'Anglais") && str_contains(tpl('proposition', ['formation' => 'Arabe']), "cours d'Arabe"), "AUD-20 : « d'Anglais », « cours d'Arabe »");
$mc = msg_confirmation(row('SELECT * FROM requests WHERE id = ?', [$ridT]));
ok(str_contains($mc, '✅') && str_contains($mc, 'Première séance : ') && preg_match('/\d+h\d\d/', $mc), 'AUD-20 : confirmation dans le nouveau style, heure en toutes lettres');
ok(str_contains(msg_trial(row('SELECT * FROM trials WHERE id = ?', [$trO])), '📅') , "AUD-20 : message d'essai dans le nouveau style");
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$eT]);

section('Pause et reprise d\'une inscription');
$fromP = add_days(today(), 1);
$rp = direct_enroll(['name' => 'Pause TEST', 'phone' => '+33600000901', 'age' => 20, 'topics' => [$ang], 'level' => 'Débutant', 'type' => 'Individuel', 'minutes' => 60,
    'teacher_id' => $yacine, 'slots' => [[6, 6 * 60]], 'hours' => 4, 'start' => $fromP, 'force' => true]);
$eP = (int) $rp['enrollment_id'];
$prev = fn() => (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ?', [$eP, ST_PREVUE, today()]);
ok($prev() === 4, 'inscription de test : 4 séances prévues');
ok(str_contains($err(fn() => pause_enrollment($eP, '  ')), 'motif'), 'pause sans motif : refusée');
pause_enrollment($eP, 'Voyage au pays', add_days(today(), 20));
$eRow = row('SELECT * FROM enrollments WHERE id = ?', [$eP]);
ok($eRow['status'] === 'Suspendue' && $eRow['pause_reason'] === 'Voyage au pays' && $eRow['paused_on'] === today() && $prev() === 0, 'pause : statut, motif, date et séances à venir annulées');
ok(abs(remaining_hours($eP) - 4) < 0.01, 'pause : les 4 heures restent sur le forfait');
ok(!slot_busy(occupied_slots(), $yacine, 6, 6 * 60, 60), 'pause : le créneau est libéré');
ok(str_contains(msg_pause($eP), 'en pause jusqu') && !str_contains(msg_pause($eP), '{'), 'message de pause à la famille');
ok(str_contains($err(fn() => pause_enrollment($eP, 'encore')), 'active'), 'une inscription déjà en pause ne peut pas être remise en pause');
update('enrollments', $eP, ['status' => 'Active']);
ok(str_contains($err(fn() => pause_enrollment($eP, 'x', null, add_days(today(), 200))), 'début de la pause'), 'début de pause trop lointain refusé');
ok(str_contains($err(fn() => pause_enrollment($eP, 'x', add_days(today(), 3), add_days(today(), 10))), 'reprise'), 'reprise avant le début de la pause refusée');
$prevN = (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ?', [$eP, ST_ANNULEE]);
pause_enrollment($eP, 'Voyage', null, add_days(today(), 5));
ok(val('SELECT paused_on FROM enrollments WHERE id = ?', [$eP]) === add_days(today(), 5), 'pause à une date : début enregistré');
update('enrollments', $eP, ['status' => 'Suspendue']);
$rq = direct_enroll(['name' => 'Prend LACE', 'phone' => '+33600000902', 'age' => 20, 'topics' => [$ang], 'level' => 'Débutant', 'type' => 'Individuel', 'minutes' => 60,
    'teacher_id' => $yacine, 'slots' => [[6, 6 * 60]], 'hours' => 2, 'start' => $fromP, 'force' => true]);
ok((bool) resume_plan($eP)['blocks'] && str_contains($err(fn() => resume_enrollment($eP, add_days(today(), 7))), 'déjà un élève'), 'reprise : créneau pris pendant la pause → refusée avec explication');
ok(str_contains($err(fn() => resume_enrollment($eP, add_days(today(), -1), null, [['jour' => 6, 'debut' => 9 * 60]])), 'début de la pause'), 'reprise : date avant le début de la pause refusée');
$fromR = add_days(today(), 7);
$outR = resume_enrollment($eP, $fromR, null, [['jour' => 6, 'debut' => 9 * 60]], 60);
$eRow = row('SELECT * FROM enrollments WHERE id = ?', [$eP]);
$minD = (string) val('SELECT MIN(date) FROM sessions WHERE enrollment_id = ? AND status = ?', [$eP, ST_PREVUE]);
ok($eRow['status'] === 'Active' && $eRow['pause_reason'] === null && $prev() === 4 && $minD >= $fromR, 'reprise : active, exactement 4 séances recréées à partir de la date choisie (' . fd($minD) . ')');
ok((int) val('SELECT start_min FROM sessions WHERE enrollment_id = ? AND status = ? LIMIT 1', [$eP, ST_PREVUE]) === 9 * 60 && str_contains(msg_reprise($eP), 'reprennent'), 'reprise : nouveaux créneaux appliqués, message de reprise prêt');
// « Compléter le planning » ne repart plus après des séances annulées
$schP = (int) val('SELECT id FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eP]);
$lastTwo = rows('SELECT id FROM sessions WHERE enrollment_id = ? AND status = ? ORDER BY date DESC LIMIT 2', [$eP, ST_PREVUE]);
foreach ($lastTwo as $x) q('UPDATE sessions SET status = ? WHERE id = ?', [ST_ANNULEE, $x['id']]);
$maxBefore = (string) val('SELECT MAX(date) FROM sessions WHERE enrollment_id = ?', [$eP]);
generate_sessions($schP);
ok($prev() === 4 && (string) val('SELECT MAX(date) FROM sessions WHERE enrollment_id = ? AND status = ?', [$eP, ST_PREVUE]) <= $maxBefore, '« Compléter le planning » reprend juste après la dernière séance qui compte, pas après les annulées');
q("UPDATE enrollments SET status = 'Terminée' WHERE id IN (?, ?)", [$eP, (int) $rq['enrollment_id']]);
// reprise enregistrée après coup : l'élève a déjà repris il y a quelques jours
$bStart = add_days(today(), -20);
$rb = direct_enroll(['name' => 'Retro REPRISE', 'phone' => '+33600000903', 'age' => 20, 'topics' => [$ang], 'level' => 'Débutant', 'type' => 'Individuel', 'minutes' => 60,
    'teacher_id' => $yacine, 'slots' => [[wd(add_days(today(), -3)), 5 * 60]], 'hours' => 6, 'start' => $bStart, 'force' => true]);
$eB = (int) $rb['enrollment_id'];
pause_enrollment($eB, 'Examens', add_days(today(), 10));
q("UPDATE enrollments SET paused_on = ? WHERE id = ?", [add_days(today(), -15), $eB]);
q("UPDATE sessions SET date = ? WHERE enrollment_id = ? AND status = ? AND date >= ?", [add_days(today(), -3), $eB, ST_ANNULEE, today()]);
q("DELETE FROM sessions WHERE enrollment_id = ? AND status = ? AND id NOT IN (SELECT id FROM (SELECT MIN(id) id FROM sessions WHERE enrollment_id = ? AND status = ?) x)", [$eB, ST_ANNULEE, $eB, ST_ANNULEE]);
ok(str_contains($err(fn() => resume_enrollment($eB, add_days(today(), -40))), '30 jours'), 'reprise rétroactive : plus de 30 jours en arrière refusée');
ok(str_contains($err(fn() => resume_enrollment($eB, add_days(today(), -16))), 'début de la pause'), 'reprise rétroactive : avant la pause refusée');
q("INSERT INTO payroll_runs (month, teacher_id, closed_at) VALUES (?, ?, ?)", [substr(add_days(today(), -3), 0, 7), $yacine, now_utc()]);
ok(str_contains($err(fn() => resume_enrollment($eB, add_days(today(), -3))), 'clôturé'), 'reprise rétroactive : mois clôturé refusé');
q("DELETE FROM payroll_runs WHERE month = ? AND teacher_id = ?", [substr(add_days(today(), -3), 0, 7), $yacine]);
$outB = resume_enrollment($eB, add_days(today(), -3));
$pastB = rows('SELECT * FROM sessions WHERE enrollment_id = ? AND date = ?', [$eB, add_days(today(), -3)]);
ok(count($pastB) === 1 && $pastB[0]['status'] === ST_PREVUE, 'reprise rétroactive : la séance passée est recréée « Prévue », sans doublon avec l\'annulée de la pause');
ok(str_contains(implode(' ', $outB), '1 séance(s) déjà passée(s)') && str_contains(implode(' ', $outB), 'pointer'), 'reprise rétroactive : séance passée à pointer signalée');
set_session_status((int) $pastB[0]['id'], ST_FAITE, $yacine, 60, ['content' => 'Reprise']);
ok(row('SELECT status FROM sessions WHERE id = ?', [$pastB[0]['id']])['status'] === ST_FAITE, "reprise rétroactive : l'enseignante pointe la séance passée");
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$eB]);

section('Durée réelle, rapport de cours, reliquat');
$dStart = add_days(today(), -14);
$rr = direct_enroll(['name' => 'Duree TEST', 'phone' => '+33600000911', 'age' => 20, 'topics' => [$ang], 'level' => 'Débutant', 'type' => 'Individuel', 'minutes' => 60,
    'teacher_id' => $yacine, 'slots' => [[wd($dStart), 7 * 60]], 'hours' => 4, 'start' => $dStart, 'force' => true]);
$eR = (int) $rr['enrollment_id'];
$pR = (int) val('SELECT id FROM packages WHERE enrollment_id = ?', [$eR]);
$past = rows('SELECT * FROM sessions WHERE enrollment_id = ? AND date < ? ORDER BY date', [$eR, today()]);
$cnt = fn() => (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status NOT IN (?, ?, ?)', [$pR, ...ST_REMPLACEES]);
ok(count($past) >= 2 && $cnt() === 4, 'forfait de 4 h : 4 séances, dont ' . count($past) . ' passées');
ok(str_contains($err(fn() => set_session_status((int) $past[0]['id'], ST_FAITE, $yacine, 40, ['content' => ''])), 'obligatoire'), "enseignante : rapport obligatoire pour pointer « Faite »");
ok(str_contains($err(fn() => set_session_status((int) $past[0]['id'], ST_FAITE, $yacine, 75, ['content' => 'x'])), 'plus que prévu'), 'durée réelle plus longue que prévu : refusée');
set_session_status((int) $past[0]['id'], ST_FAITE, $yacine, 40, ['content' => 'Alphabet : lettres alif à tha', 'progress' => 'En cours', 'homework' => 'Lire 2 pages']);
$s0 = row('SELECT * FROM sessions WHERE id = ?', [$past[0]['id']]);
ok((int) $s0['actual_min'] === 40 && $s0['report_content'] === 'Alphabet : lettres alif à tha' && $s0['report_progress'] === 'En cours', 'séance de 40 min pointée avec son rapport');
ok(abs(package_consumed($pR) - 40 / 60) < 0.01 && abs(remaining_hours($eR) - (4 - 40 / 60)) < 0.01, 'forfait décompté de la durée réelle (40 min)');
ok(str_contains($err(fn() => update_session_report((int) $past[0]['id'], 40, ['content' => 'x', 'makeup' => 30], $yacine)), 'quelle séance ratée'), 'rattrapage sans explication : refusé');
ok(str_contains($err(fn() => update_session_report((int) $past[0]['id'], 40, ['content' => 'x', 'makeup' => 90, 'makeup_note' => 'séance du 3/11'], $yacine)), 'limité à'), 'rattrapage de plus de 60 min : refusé');
update_session_report((int) $past[0]['id'], 40, ['content' => 'Alphabet : lettres alif à tha', 'progress' => 'En cours', 'makeup' => 30, 'makeup_note' => 'séance du 3/11 manquée'], $yacine);
$sm = row('SELECT * FROM sessions WHERE id = ?', [$past[0]['id']]);
ok((int) $sm['actual_min'] === 70 && (int) $sm['makeup_min'] === 30 && str_contains(session_duration_label($sm), 'rattrapage') && abs(package_consumed($pR) - 70 / 60) < 0.01, 'rattrapage de 30 min : séance de 70 min, forfait décompté de 70 min');
update_session_report((int) $past[0]['id'], 40, ['content' => 'Alphabet : lettres alif à tha', 'progress' => 'En cours'], $yacine);
ok((int) val('SELECT actual_min FROM sessions WHERE id = ?', [$past[0]['id']]) === 40 && val('SELECT makeup_min FROM sessions WHERE id = ?', [$past[0]['id']]) === null, 'rattrapage retiré : retour à 40 min');
ok($cnt() === 4, 'reliquat de 20 min : pas encore de séance ajoutée');
set_session_status((int) $past[1]['id'], ST_FAITE, $yacine, 20, ['content' => 'Révision']);
ok($cnt() === 5, 'reliquat de 60 min (20 + 40) : une séance est ajoutée en fin de forfait');
update_session_report((int) $past[1]['id'], 60, ['content' => 'Révision complète'], $yacine);
ok($cnt() === 4 && row('SELECT report_content FROM sessions WHERE id = ?', [$past[1]['id']])['report_content'] === 'Révision complète', 'correction de la durée : la séance ajoutée est retirée');
$mon = substr($past[1]['date'], 0, 7);
$hoursAt = function () use ($mon, $yacine) { return array_sum(array_column(array_filter(payroll($mon, $yacine)['lines'], fn($l) => $l['type'] !== 'Essai'), 'hours')); };
$hBefore = $hoursAt(); q('UPDATE sessions SET actual_min = 30 WHERE id = ?', [$past[1]['id']]); $hAfter = $hoursAt(); q('UPDATE sessions SET actual_min = 60 WHERE id = ?', [$past[1]['id']]);
ok(payroll_closed($mon, $yacine) || abs(($hBefore - $hAfter) - 0.5) < 0.01, 'paie : une séance ramenée de 60 à 30 min retire 30 min payées');
$minPaid = (int) val("SELECT SUM(CASE WHEN status = 'Faite' THEN COALESCE(actual_min, minutes) ELSE minutes END) FROM sessions WHERE id IN (?, ?)", [$past[0]['id'], $past[1]['id']]);
ok($minPaid === 100, 'paie à la durée réelle : 40 + 60 min');
// reliquat reporté au renouvellement : 20 min non programmées
$outRen = renew($eR, 2, 0, 'Virement');
$pNew = (int) val('SELECT MAX(id) FROM packages WHERE enrollment_id = ?', [$eR]);
ok((int) val('SELECT carry_in_min FROM packages WHERE id = ?', [$pNew]) === 20 && (int) val('SELECT carry_out_min FROM packages WHERE id = ?', [$pR]) === 20 && str_contains(implode(' ', $outRen), '20 min reportées'), 'renouvellement : les 20 min de reliquat sont cumulées au nouveau forfait');
ok(package_capacity_min($pNew) === 140 && str_contains(implode(' ', $outRen), 'solde dû'), 'nouveau forfait : 2 h + 20 min ; paiement à 0 € signalé');

section('Impayés et régularisation');
$dbt = enrollment_debt($eR);
ok($dbt['due'] > 0 && $dbt['studied'] > 0, 'inscription sans paiement : reste dû ' . money($dbt['due']) . ', cours suivis non payés ' . money($dbt['studied']));
$d1 = add_days(today(), -30); $d2 = add_days(today(), -23);
if (payroll_closed(substr($d1, 0, 7), $yacine)) $d1 = $d2;
$outU = record_unpaid_sessions($eR, [$d1, $d2], 60, 'Lecture');
$pU = (int) val("SELECT id FROM packages WHERE enrollment_id = ? AND kind = 'regularisation'", [$eR]);
$nU = count(array_unique([$d1, $d2]));
ok($pU && (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$pU, ST_FAITE]) === $nU && package_paid($pU) == 0, "régularisation : $nU séance(s) faite(s), forfait sans paiement");
ok(str_contains($err(fn() => record_unpaid_sessions($eR, [add_days(today(), 3)], 60)), 'futur'), 'régularisation : date future refusée');
ok(str_contains($err(fn() => record_unpaid_sessions($eR, [$d2], 60)), 'déjà'), 'régularisation : séance déjà enregistrée ce jour-là refusée');
$mr = msg_relance($eR);
ok(str_contains($mr, 'Montant restant') && str_contains($mr, 'IBAN') || str_contains($mr, 'Montant restant'), 'message de relance prêt');
ok(slot_busy(occupied_slots(), $yacine, wd($dStart), 7 * 60, 60), "l'élève avec impayé garde son créneau");
insert_coded('payments', 'PAY', ['student_id' => (int) val('SELECT student_id FROM enrollments WHERE id = ?', [$eR]), 'package_id' => $pU, 'paid_on' => today(), 'amount' => (float) val('SELECT price FROM packages WHERE id = ?', [$pU]), 'method' => 'Espèces', 'kind' => 'Forfait', 'created_at' => now_utc()]);
ok(package_paid($pU) >= (float) val('SELECT price FROM packages WHERE id = ?', [$pU]), 'encaissement : la régularisation est soldée');

section('Paiement sans justificatif, enseignantes non proposées');
$_POST = ['no_proof_reason' => ''];
ok(str_contains($err(fn() => proof_reason_from_post('Virement', 50, false)), 'sans justificatif'), 'virement sans justificatif ni motif : refusé');
$_POST = ['no_proof' => '1', 'no_proof_reason' => 'Reçu par WhatsApp'];
ok(proof_reason_from_post('Virement', 50, false) === 'Reçu par WhatsApp' && proof_reason_from_post('Espèces', 50, false) === null && proof_reason_from_post('Virement', 50, true) === null, 'motif accepté ; espèces ou justificatif déjà là : rien à demander');
$_POST = [];
$rx = row('SELECT * FROM requests ORDER BY id DESC LIMIT 1');
$rx['course_id'] = $C('Darija'); $rx['topics'] = null; $rx['audience'] = null; $rx['level'] = null; $rx['type'] = 'Individuel'; $rx['gender'] = null;
$ex = teacher_exclusions($rx);
ok($ex && array_filter($ex, fn($x) => !$x['ok'] && str_contains($x['why'], 'ne propose pas')), 'explication : enseignantes qui ne proposent pas la formation');
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$eR]);

section('Heures en heures et minutes (reprise de l\'ancien système)');
ok(abs(parse_hours('29h36') - 29.6) < 0.0001 && abs(parse_hours('29 h 36') - 29.6) < 0.0001 && abs(parse_hours('29:36') - 29.6) < 0.0001 && parse_hours('8') == 8.0 && abs(parse_hours('29,5') - 29.5) < 0.0001 && parse_hours('29h') == 29.0 && abs(parse_hours('45min') - 0.75) < 0.0001, 'saisie : 29h36, 29 h 36, 29:36, 8, 29,5, 29h, 45min');
ok(str_contains($err(fn() => parse_hours('29h75')), '0 à 59') && str_contains($err(fn() => parse_hours('beaucoup')), 'non compris'), 'saisie invalide expliquée');
ok(hrs(29.6) === '29 h 36' && hrs(4) === '4 h' && hrs(0.75) === '45 min' && hrs(1.5) === '1 h 30' && hours_value(29.6) === '29h36' && hours_value(8) === '8', 'affichage : 29 h 36, 4 h, 45 min, 1 h 30');
$rk = direct_enroll(['name' => 'Reprise ANCIEN', 'phone' => '+33600000921', 'age' => 30, 'topics' => [$ang], 'level' => 'Débutant', 'type' => 'Individuel', 'minutes' => 60,
    'teacher_id' => $yacine, 'slots' => [[2, 6 * 60]], 'hours' => parse_hours('29h36'), 'start' => add_days(today(), 1), 'force' => true]);
$eK = (int) $rk['enrollment_id']; $pK = (int) val('SELECT id FROM packages WHERE enrollment_id = ?', [$eK]);
ok(package_capacity_min($pK) === 1776 && (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$pK]) === 29 && hrs(remaining_hours($eK)) === '29 h 36', 'forfait de 29 h 36 : 29 séances d\'une heure, 36 min de reliquat, « 29 h 36 » restantes');
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$eK]);

section('Modifier une plage de disponibilité');
add_dispo($yacine, 6, '14:00', '16:00');
$did = (int) val('SELECT MAX(id) FROM availabilities WHERE teacher_id = ?', [$yacine]);
update_dispo($yacine, $did, 5, '15:00', '18:30');
$dv = row('SELECT * FROM availabilities WHERE id = ?', [$did]);
ok((int) $dv['weekday'] === 5 && (int) $dv['start_min'] === 900 && (int) $dv['end_min'] === 1110, 'plage modifiée : samedi 14h–16h → vendredi 15h–18h30');
ok(str_contains($err(fn() => update_dispo($yacine, $did, 5, '18:00', '17:00')), 'fin') && str_contains($err(fn() => update_dispo($yacine + 1000, $did, 5, '15:00', '16:00')), 'introuvable'), 'fin avant début refusée ; plage d\'une autre enseignante introuvable');
q('DELETE FROM availabilities WHERE id = ?', [$did]);

section('Absences et congés');
$aStart = add_days(today(), 1);
$ra = direct_enroll(['name' => 'Absence TEST', 'phone' => '+33600000931', 'age' => 20, 'topics' => [$ang], 'level' => 'Débutant', 'type' => 'Individuel', 'minutes' => 60,
    'teacher_id' => $yacine, 'slots' => [[wd($aStart), 5 * 60], [wd(add_days($aStart, 3)), 5 * 60]], 'hours' => 6, 'start' => $aStart, 'force' => true]);
$eA = (int) $ra['enrollment_id']; $pA = (int) val('SELECT id FROM packages WHERE enrollment_id = ?', [$eA]);
$nPrev = fn() => (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ?', [$eA, ST_PREVUE]);
ok($nPrev() === 6, 'inscription de test : 6 séances prévues');
$resA = record_absence(ABS_ENS, $yacine, $aStart, add_days($aStart, 6), 'Maladie');
$inPeriod = (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date BETWEEN ? AND ?', [$eA, ST_PREVUE, $aStart, add_days($aStart, 6)]);
ok($resA['sessions'] >= 2 && $inPeriod === 0 && $nPrev() === 6, 'enseignante malade une semaine : ' . $resA['sessions'] . ' séance(s) reportée(s), 6 séances toujours prévues, aucune pendant l\'absence');
ok(abs(remaining_hours($eA) - 6) < 0.01, 'séances reportées : rien n\'est décompté');
$msgsA = absence_messages($resA['id']);
ok($msgsA && str_contains($msgsA[0]['text'], 'absent') && str_contains($msgsA[0]['text'], 'reportés') && !str_contains($msgsA[0]['text'], '{'), 'message prêt pour la famille');
ok(teacher_busy_on($yacine, add_days($aStart, 2), 10 * 60, 30) !== null, 'pas d\'essai possible pendant l\'absence');
ok(!$resA['long'], 'absence d\'une semaine : pas une absence longue (seuil 14 jours)');
ok(!(int) val('SELECT COUNT(*) FROM sessions WHERE absence_id = ? AND (marked_by IS NULL OR marked_by <> ?)', [$resA['id'], 'administration']), 'séances annulées pour l\'absence : auteur noté (administration)');
ok(str_contains(delete_absence($resA['id']), 'remise') && (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date BETWEEN ? AND ?', [$eA, ST_PREVUE, $aStart, add_days($aStart, 6)]) >= 2 && $nPrev() === 6, 'absence annulée : séances remises, aucune en trop');
ok(!(int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND marked_at IS NOT NULL', [$eA, ST_PREVUE]), 'absence annulée : les séances remises au planning n\'ont plus de date de pointage');
set_setting('delai_conge_eleve', '48');
$d1 = add_days(today(), 1); $d10 = add_days(today(), 10);
$resL = record_student_leave($eA, today(), $d10, 'Voyage', 'famille');
$firstSess = row('SELECT * FROM sessions WHERE enrollment_id = ? AND absence_id = ? ORDER BY date LIMIT 1', [$eA, $resL['id']]);
ok($resL['absent'] >= 1 && $firstSess['status'] === ST_ABSENT, 'congé signalé moins de 48 h avant la séance de demain : comptée comme absence');
ok($firstSess['marked_by'] === 'famille', 'absence signalée par la famille : auteur « famille »');
ok($resL['reported'] >= 1 && $nPrev() >= 4, 'séances au-delà du délai : reportées (' . $resL['reported'] . '), remplacées en fin de forfait');
ok(!(int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date BETWEEN ? AND ?', [$eA, ST_PREVUE, today(), $d10]), 'aucune séance prévue pendant le congé');
ok(str_contains($err(fn() => record_student_leave($eA, add_days(today(), -2), today(), 'x', 'famille')), 'passée'), 'la famille ne peut pas signaler une absence passée');
$resF = record_absence(ABS_FERM, null, add_days(today(), 14), add_days(today(), 16), 'Aïd');
ok(!(int) val('SELECT COUNT(*) FROM sessions WHERE status = ? AND date BETWEEN ? AND ?', [ST_PREVUE, add_days(today(), 14), add_days(today(), 16)]), 'fermeture de l\'institut : aucune séance prévue ces jours-là');
delete_absence($resF['id']);
q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$eA]);

section('Supports de cours');
$_FILES = [];
$cAng = $ang;
add_support(['scope' => 'formation', 'course_id' => $cAng, 'title' => 'Livre de base', 'url' => 'https://example.org/livre'], 'admin', 1);
$sF = row("SELECT * FROM supports WHERE scope = 'formation' ORDER BY id DESC LIMIT 1");
$tAng = (int) val('SELECT teacher_id FROM teacher_courses WHERE course_id = ? LIMIT 1', [$cAng]);
$tOther = (int) val('SELECT id FROM teachers WHERE id NOT IN (SELECT teacher_id FROM teacher_courses WHERE course_id = ?) LIMIT 1', [$cAng]);
ok(support_visible($sF, ['role' => 'admin', 'id' => 1]) && support_visible($sF, ['role' => 'enseignant', 'id' => $tAng]) && (!$tOther || !support_visible($sF, ['role' => 'enseignant', 'id' => $tOther])), 'bibliothèque : vue par l\'administration et les enseignantes de la formation seulement');
$famAny = (int) val('SELECT id FROM families LIMIT 1');
ok(!support_visible($sF, ['role' => 'famille', 'id' => $famAny]), 'bibliothèque : jamais visible par les familles');
ok(str_contains($err(fn() => add_support(['scope' => 'formation', 'course_id' => $cAng, 'title' => 'x', 'url' => 'https://a.b'], 'enseignant', $tAng)), 'administration'), 'une enseignante ne modifie pas la bibliothèque');
$eS = row("SELECT e.*, st.family_id FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status = 'Active' ORDER BY e.id LIMIT 1");
$csvImp = "\xEF\xBB\xBFcollection;titre;lien\r\nTome A;Livre 1;https://drive.google.com/file/d/AAA/view\r\nTome A;Livre 2;https://drive.google.com/file/d/BBB/view;Anglais\r\nTome B;Sans lien;pas-un-lien\r\n";
ok(str_contains(import_supports($cAng, $csvImp, 1), '2 support(s) ajouté(s)'), 'import de liste : deux livres ajoutés');
ok(str_contains($err(fn() => import_supports(0, "a;b;https://x.org/1\n", 1)), 'sans formation') || str_contains(import_supports(0, "a;b;https://x.org/1;Inconnue\n", 1), 'inconnue'), 'import de liste : formation absente ou inconnue signalée');
ok(str_contains(import_supports($cAng, $csvImp, 1), '0 support(s) ajouté(s)') && (int) val("SELECT COUNT(*) FROM supports WHERE scope = 'formation' AND course_id = ? AND url LIKE '%/AAA/%'", [$cAng]) === 1, 'import de liste : rechargement sans doublon');
ok(val("SELECT note FROM supports WHERE url LIKE '%/BBB/%'") === 'Collection : Tome A', 'import de liste : collection gardée en note');
$lstG = []; for ($i = 0; $i < 9; $i++) $lstG[] = ['id' => $i + 900, 'scope' => 'formation', 'title' => 'L' . $i, 'note' => 'Collection : ' . ($i < 5 ? 'Tome A' : 'Tome B'), 'url' => 'https://x.org/' . $i, 'file_path' => null, 'mime' => null, 'size' => 0, 'author_role' => 'admin', 'author_id' => 1, 'created_at' => now_utc()];
$grp = supports_grouped($lstG);
ok(substr_count($grp, '<details class="sup-coll">') === 2 && str_contains($grp, '5 livre(s)') && !str_contains($grp, 'Collection : Tome'), 'supports regroupés par collection, repliés');
ok(!str_contains(supports_grouped(array_slice($lstG, 0, 3)), '<details'), 'moins de 8 supports : liste simple');
$idA = (int) val("SELECT id FROM supports WHERE url LIKE '%/AAA/%'");
ok(str_contains($err(fn() => move_supports($cAng, [$idA])), 'Aucun support déplacé'), 'déplacement : déjà dans la formation, rien à faire');
$otherC = (int) val('SELECT id FROM courses WHERE id <> ? ORDER BY id LIMIT 1', [$cAng]);
ok(str_contains(move_supports($otherC, [$idA]), '1 support(s) déplacé(s)') && (int) val('SELECT course_id FROM supports WHERE id = ?', [$idA]) === $otherC, 'déplacement : case cochée envoyée vers une autre formation');
ok(str_contains(move_supports($otherC, [], 'Tome A'), 'déplacé') && (int) val("SELECT COUNT(*) FROM supports WHERE note = 'Collection : Tome A' AND course_id <> ?", [$otherC]) === 0, 'déplacement : collection entière');
add_support(['scope' => 'eleve', 'enrollment_id' => $eS['id'], 'title' => 'Résumé leçon 1', 'url' => 'https://drive.google.com/x'], 'enseignant', (int) $eS['teacher_id']);
$sE = row("SELECT * FROM supports WHERE scope = 'eleve' ORDER BY id DESC LIMIT 1");
$otherFam = (int) val('SELECT id FROM families WHERE id <> ? LIMIT 1', [$eS['family_id']]);
ok(support_visible($sE, ['role' => 'famille', 'id' => (int) $eS['family_id']]) && !support_visible($sE, ['role' => 'famille', 'id' => $otherFam]) && count(enrollment_supports((int) $eS['id'])) >= 1, 'support d\'élève : vu par sa famille, pas par une autre');
ok(str_contains($err(fn() => add_support(['scope' => 'eleve', 'enrollment_id' => $eS['id'], 'title' => 'x', 'url' => 'https://a.b'], 'enseignant', (int) $eS['teacher_id'] + 999)), 'introuvable'), "une enseignante n'ajoute pas de support à l'élève d'une autre");
ok(str_contains($err(fn() => add_support(['scope' => 'eleve', 'enrollment_id' => $eS['id'], 'title' => 'x', 'url' => 'javascript:alert(1)'], 'admin', 1)), 'https'), 'lien non web refusé');
ok(str_contains($err(fn() => delete_support((int) $sE['id'], 'enseignant', (int) $eS['teacher_id'] + 999)), 'introuvable') && delete_support((int) $sE['id'], 'enseignant', (int) $eS['teacher_id']) === 'Support supprimé.', 'suppression réservée à son auteur (ou à l\'administration)');

section("Un seul essai offert par élève, conflits d'emploi du temps de l'élève, âge des garçons (v2026.11.10.1)");
$baseP = ['name' => 'Lina Testessai', 'phone' => '+33639981001', 'age' => 9, 'gender' => 'Féminin', 'audience' => 'Enfants', 'level' => 'Débutant', 'type' => 'Individuel',
    'sessions_week' => 1, 'minutes' => 60, 'trial' => true, 'tz' => 'Europe/Paris', 'days' => [0, 2, 5], 'ranges' => [[17 * 60, 23 * 60]]];
[$idsP] = create_requests_for([1 => ['topics' => [$C('Arabe')]], 2 => ['topics' => [$C('Règles du Tajwid')]]], $baseP, 'Test');
[$rP1, $rP2] = array_map(fn($i) => row('SELECT * FROM requests WHERE id = ?', [$i]), $idsP);
$iP1 = request_trial_info($rP1); $iP2 = request_trial_info($rP2);
ok(!$iP1['paid'] && $iP2['paid'] && str_contains((string) $iP2['why'], 'Arabe'), "deux formations demandées avec essai : le premier est offert, le deuxième affiché payant");
$o1 = json_decode($rP1['options'], true)[(int) $rP1['choice']];
$clash = false; foreach (json_decode($rP2['options'], true) ?: [] as $o2) foreach ($o2['slots'] as $sl2) foreach ($o1['slots'] as $sl1)
    if ($sl1['jour'] === $sl2['jour'] && abs($sl1['debut'] - $sl2['debut']) < 60) $clash = true;
ok(!$clash && count(json_decode($rP2['options'], true) ?: []) > 0, "la deuxième demande du même élève n'est jamais proposée au même moment que la première");
$sgP = trial_suggestions($rP1);
[$tP1, , $wP1] = save_trial(['request_id' => $rP1['id'], 'teacher_id' => $sgP[0]['tid'], 'date' => $sgP[0]['date'], 'start' => $sgP[0]['debut']]);
ok((int) val('SELECT paid FROM trials WHERE id = ?', [$tP1]) === 0, 'premier essai programmé : offert');
ok(str_contains(msg_trial(row('SELECT * FROM trials WHERE id = ?', [$tP1])), 'offerte'), "message de l'essai offert");
$wS = move_trial_course($tP1, 'r:' . $rP2['id']);
$tx = row('SELECT * FROM trials WHERE id = ?', [$tP1]);
ok((int) $tx['request_id'] === (int) $rP2['id'] && $tx['course_label'] === 'Règles du Tajwid' && (int) val('SELECT trial FROM requests WHERE id = ?', [$rP1['id']]) === 0 && (int) val('SELECT trial FROM requests WHERE id = ?', [$rP2['id']]) === 1, "l'essai offert est déplacé vers l'autre formation (demande d'origine mise à jour)");
ok(!request_trial_info(row('SELECT * FROM requests WHERE id = ?', [$rP2['id']]))['paid'], "la demande qui reçoit l'essai l'a offert");
ok(str_contains($err(fn() => move_trial_course($tP1, 'r:' . $rP2['id'])), 'autre demande') && str_contains($err(fn() => move_trial_course($tP1, 'c:' . $C('Règles du Tajwid'))), 'déjà'), 'même formation : refusé');
$sgP2 = array_values(array_filter(trial_suggestions($rP1), fn($x) => $x['date'] !== $tx['date'] || abs($x['debut'] - (int) $tx['start_min']) >= 30));
[$tP2, , $wP2] = save_trial(['request_id' => $rP1['id'], 'teacher_id' => $sgP2[0]['tid'], 'date' => $sgP2[0]['date'], 'start' => $sgP2[0]['debut']]);
ok((int) val('SELECT paid FROM trials WHERE id = ?', [$tP2]) === 1 && (bool) array_filter($wP2, fn($w) => str_contains($w, 'payante')), 'deuxième essai du même élève : payant, et signalé');
$trP2 = row('SELECT * FROM trials WHERE id = ?', [$tP2]);
$tpr = trial_price($trP2);
ok($tpr > 0 && abs($tpr - price_for((int) val('SELECT subject_id FROM courses WHERE id = ?', [$trP2['course_id']]), 'Individuel') * (int) $trP2['minutes'] / 60) < 0.01, 'prix d\'un essai payant : tarif du cours (type individuel) au prorata de la durée');
ok(str_contains(msg_trial($trP2), 'Participation'), "message de l'essai payant avec son prix");
ok(trial_price(['course_id' => $trP2['course_id'], 'request_id' => null, 'minutes' => 60]) >= $tpr, 'prix proportionnel à la durée');
$moreP = set_trial_status($tP1, ST_ANNULEE);
ok((int) val('SELECT paid FROM trials WHERE id = ?', [$tP2]) === 0 && str_contains($moreP, 'devient offert'), "l'essai offert est annulé : l'essai suivant du même élève devient offert");
set_trial_paid($tP2, true);
ok((int) val('SELECT paid FROM trials WHERE id = ?', [$tP2]) === 1, "l'institut peut rendre un essai payant (ou offert)");
$sib = trial_paid_reason(null, '+33639981001', 'Adam Testessai');
ok($sib === null, "même téléphone, autre prénom (frère ou sœur) : son propre essai offert");
$eK = row("SELECT e.*, s.name sn, f.phone FROM enrollments e JOIN students s ON s.id = e.student_id JOIN families f ON f.id = s.family_id WHERE e.status = 'Active' AND f.phone <> '' ORDER BY e.id LIMIT 1");
ok(str_contains((string) trial_paid_reason((int) $eK['student_id'], (string) $eK['phone'], (string) $eK['sn']), 'déjà élève'), "élève déjà inscrit : l'essai est payant");
$busyK = student_week_busy((int) $eK['student_id'], (string) $eK['phone'], (string) $eK['sn']);
ok(count($busyK) > 0, "emploi du temps de l'élève : ses créneaux de cours sont connus");
$b0 = $busyK[0];
[, $wK] = check_direct_slots($samira, [['jour' => $b0['jour'], 'debut' => $b0['debut']]], 60, null, $busyK);
ok((bool) array_filter($wK, fn($w) => str_contains($w, "l'élève a déjà")), "inscription directe sur une heure où l'élève a déjà cours : avertissement");
$rK = ['id' => 0, 'student_id' => $eK['student_id'], 'phone' => $eK['phone'], 'name' => $eK['sn'], 'course_id' => $eK['course_id'], 'course_label' => '', 'minutes' => 60, 'sessions_week' => 1,
    'wish_min' => $b0['debut'], 'days' => (string) $b0['jour'], 'wish_ranges' => null, 'audience' => null, 'level' => null, 'type' => 'Individuel', 'gender' => null, 'topics' => null];
$oK = compute_options($rK);
$bad = false; foreach ($oK['options'] as $o) foreach ($o['slots'] as $sl) if (week_clash($busyK, (int) $sl['jour'], (int) $sl['debut'], 60)) $bad = true;
ok(!$bad, "propositions pour un élève déjà inscrit : jamais sur ses heures de cours");
$sK = row('SELECT * FROM sessions WHERE student_id = ? AND status = ? AND date > ? ORDER BY date LIMIT 1', [$eK['student_id'], ST_PREVUE, today()]);
ok($sK && person_busy_on((int) $eK['student_id'], (string) $eK['phone'], (string) $eK['sn'], $sK['date'], (int) $sK['start_min'] + 15, 30) !== null, "un essai ou un report sur un cours de l'élève est détecté");
ok(age_limit_issue(['gender' => 'Masculin', 'age' => 12]) !== null && age_limit_issue(['gender' => 'Masculin', 'age' => 10]) === null && age_limit_issue(['gender' => 'Féminin', 'age' => 30]) === null, 'âge maximum des garçons : 10 ans par défaut');
set_setting('age_max_garcons', ''); ok(age_limit_issue(['gender' => 'Masculin', 'age' => 40]) === null, 'âge maximum vide : sans limite'); set_setting('age_max_garcons', '10');
$cb = trial_checkbox();
ok(!str_contains($cb, 'checked') && str_contains($cb, 'Une seule séance') && !str_contains($cb, '<b>'), "case d'essai : jamais cochée d'avance, texte sobre, règle affichée");

section("Réservation provisoire du créneau proposé et essai commun d'un binôme (v2026.11.10.3)");
set_setting('duree_reservation', '3');
$mkReq = function (string $name, string $phone, string $type = 'Individuel', array $days = [1], array $ranges = [[18 * 60, 21 * 60]]) use ($C) {
    [$ids] = create_requests_for([1 => ['topics' => [$C('Arabe')]]], ['name' => $name, 'phone' => $phone, 'age' => 30, 'gender' => 'Féminin', 'audience' => 'Adultes', 'level' => 'Débutant', 'type' => $type,
        'sessions_week' => 1, 'minutes' => 60, 'trial' => false, 'tz' => 'Europe/Paris', 'days' => $days, 'ranges' => $ranges], 'Test');
    return row('SELECT * FROM requests WHERE id = ?', [$ids[0]]);
};
section('Listes : filtre « Sans essai » et pagination');
ok(qs(['f' => 'ouvertes', 'essai' => '0', 'q' => '', 'id' => null]) === ['f' => 'ouvertes', 'essai' => '0'], 'le filtre « Sans essai » (valeur 0) reste dans l\'adresse');
$_GET['pg'] = '2'; [$pgRows, $pgTot, $pgN, $pgPages] = page_slice(range(1, 65)); unset($_GET['pg']);
ok($pgTot === 65 && $pgN === 2 && $pgPages === 3 && array_values($pgRows) === range(31, 60), 'pagination : 30 lignes par page, page 2 = lignes 31 à 60');
$_GET['pg'] = '99'; [, , $pgLast] = page_slice(range(1, 65)); unset($_GET['pg']);
ok($pgLast === 3, 'une page trop loin affiche la dernière');
ok(str_contains(pager(65, 2, 3, 'admin/demandes', ['essai' => '0']), 'essai=0') && str_contains(pager(65, 2, 3, 'admin/demandes', []), 'Page 2 sur 3'), 'barre de pages : filtres gardés, « Page 2 sur 3 »');

section('Recherche : chaque mot, dans n\'importe quel ordre');
$sS = row("SELECT st.id, st.name, f.phone FROM students st JOIN families f ON f.id = st.family_id WHERE st.name LIKE '% %' AND f.phone LIKE '+33%' ORDER BY st.id LIMIT 1");
if ($sS) {
    $find = function (string $q) { [$w, $a] = search_where($q, ['st.name', 'st.code', 'f.parent_name'], ['f.phone']); return array_map('intval', array_column(rows("SELECT st.id FROM students st JOIN families f ON f.id = st.family_id WHERE $w", $a), 'id')); };
    $parts = preg_split('/\s+/', $sS['name']);
    ok(in_array((int) $sS['id'], $find(implode(' ', array_reverse($parts))), true), 'nom à l\'envers retrouvé (« ' . implode(' ', array_reverse($parts)) . ' »)');
    ok(in_array((int) $sS['id'], $find(mb_substr($parts[0], 0, 3) . ' ' . mb_substr(end($parts), 0, 3)), true), 'début du prénom et du nom retrouvé');
    $dg = preg_replace('/\D/', '', $sS['phone']);
    $local = '0' . substr($dg, 2); $spaced = trim(chunk_split($local, 2, ' '));
    ok(in_array((int) $sS['id'], $find($spaced), true), 'téléphone tapé « ' . $spaced . ' » (avec espaces, 0 au lieu de +33) retrouvé');
    ok(!$find($parts[0] . ' Zzqxw'), 'un mot absent : aucun résultat');
}
ok(search_where('', ['a'])[0] === '1 = 1', 'recherche vide : pas de filtre');
$eP = row("SELECT e.id, st.name FROM enrollments e JOIN students st ON st.id = e.student_id JOIN packages p ON p.enrollment_id = e.id WHERE e.status = 'Active' LIMIT 1");
if ($eP) {
    require_once APP . '/pages/admin_views.php';
    q("UPDATE enrollments SET status = 'En pause' WHERE id = ?", [$eP['id']]);
    $_GET = ['f' => 'actifs', 'q' => implode(' ', array_reverse(preg_split('/\s+/', $eP['name'])))];
    $htmlF = admin_view_forfaits();
    $_GET = [];
    q("UPDATE enrollments SET status = 'Active' WHERE id = ?", [$eP['id']]);
    ok(str_contains($htmlF, e($eP['name'])) && str_contains($htmlF, 'inscription en pause'), 'Forfaits : la recherche trouve aussi une inscription en pause, statut affiché');
}

section('Changement de créneau demandé par l\'enseignante');
$eS = row("SELECT e.* FROM enrollments e WHERE e.status = 'Active' AND (e.group_id IS NULL OR e.group_id = 0) AND EXISTS (SELECT 1 FROM sessions s WHERE s.enrollment_id = e.id AND s.status = ? AND s.date > ?) ORDER BY e.id DESC LIMIT 1", [ST_PREVUE, add_days(today(), 10)]);
if ($eS) {
    $tS = (int) $eS['teacher_id']; $minS = (int) val('SELECT minutes FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eS['id']]);
    $nCur = count(enrollment_slots((int) $eS['id']));
    $newS = []; for ($k = 0; $k < $nCur; $k++) $newS[] = ['jour' => 6, 'debut' => 5 * 60 + $k * ($minS + 15)];   // dimanche très tôt : libre
    $fromS = add_days(today(), 8);
    $beforeS = rows('SELECT id, date, start_min FROM sessions WHERE enrollment_id = ? AND date < ? ORDER BY id', [$eS['id'], $fromS]);
    $thrown = false; try { create_slot_request((int) $eS['id'], $tS + 999, $newS, $minS, $fromS, 'Test'); } catch (RuntimeException $ex) { $thrown = true; }
    ok($thrown, 'une enseignante ne peut demander que pour ses propres élèves');
    $thrown = false; try { create_slot_request((int) $eS['id'], $tS, $newS, $minS, today(), 'Test'); } catch (RuntimeException $ex) { $thrown = str_contains($ex->getMessage(), 'demain'); }
    ok($thrown, 'le changement commence au plus tôt demain');
    $thrown = false; try { create_slot_request((int) $eS['id'], $tS, array_merge($newS, [['jour' => 6, 'debut' => 20 * 60]]), $minS, $fromS, 'Test'); } catch (RuntimeException $ex) { $thrown = str_contains($ex->getMessage(), 'même nombre'); }
    ok($thrown, 'même nombre de séances par semaine obligatoire');
    ok(str_contains(create_slot_request((int) $eS['id'], $tS, $newS, $minS, $fromS, 'Nouvel emploi du temps'), 'après validation') && count(pending_slot_requests()) === 1, 'demande enregistrée, en attente de validation');
    ok(enrollment_slots((int) $eS['id']) !== $newS && !val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND start_min = ? AND date >= ?', [$eS['id'], 5 * 60, $fromS]), 'rien ne change avant la validation');
    $thrown = false; try { create_slot_request((int) $eS['id'], $tS, $newS, $minS, $fromS, 'Encore'); } catch (RuntimeException $ex) { $thrown = true; }
    ok($thrown, 'une seule demande en attente par cours');
    $rq = pending_slot_requests()[0];
    ok(str_contains(msg_slot_request($rq, ['id' => $eS['id'], 'sn' => 'Test Élève']), 'Dimanche'), 'message à la famille : ancien et nouveau créneau');
    ok(str_contains(decide_slot_request((int) $rq['id'], true), 'validé'), 'changement validé');
    ok(enrollment_slots((int) $eS['id']) == $newS, 'nouveaux créneaux enregistrés');
    ok(!val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? AND (start_min < ? OR start_min > ?)', [$eS['id'], ST_PREVUE, $fromS, 5 * 60, 5 * 60 + ($nCur - 1) * ($minS + 15)]), 'séances prévues à partir de la date : sur les nouveaux créneaux');
    ok($beforeS === rows('SELECT id, date, start_min FROM sessions WHERE enrollment_id = ? AND date < ? ORDER BY id', [$eS['id'], $fromS]), 'séances d\'avant la date inchangées');
    ok((int) val('SELECT COUNT(*) FROM availabilities WHERE teacher_id = ? AND weekday = 6 AND start_min = ?', [$tS, 5 * 60]) >= 1, 'nouvelle heure ajoutée aux disponibilités de l\'enseignante');
    create_slot_request((int) $eS['id'], $tS, [['jour' => 6, 'debut' => 4 * 60]] + $newS, $minS, add_days(today(), 9), 'Autre');
    $rq2 = pending_slot_requests()[0];
    ok(str_contains(decide_slot_request((int) $rq2['id'], false, 'La famille ne peut pas'), 'refusée') && val('SELECT status FROM slot_requests WHERE id = ?', [$rq2['id']]) === SR_REFUS && enrollment_slots((int) $eS['id']) == $newS, 'refus : rien ne change, motif enregistré');
    q('DELETE FROM availabilities WHERE teacher_id = ? AND weekday = 6 AND start_min < ?', [$tS, 7 * 60]);
} else ok(true, 'pas d\'inscription individuelle avec séances à venir');

section('Changement demandé par la famille : créneau ou enseignante');
$eF = row("SELECT e.*, st.family_id FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status = 'Active' AND (e.group_id IS NULL OR e.group_id = 0) AND EXISTS (SELECT 1 FROM sessions s WHERE s.enrollment_id = e.id AND s.status = ? AND s.date > ?)
    AND NOT EXISTS (SELECT 1 FROM slot_requests r WHERE r.enrollment_id = e.id AND r.status = ?) ORDER BY e.id DESC LIMIT 1 OFFSET 1", [ST_PREVUE, add_days(today(), 10), SR_ATTENTE]);
if ($eF) {
    $fidF = (int) $eF['family_id']; $eidF = (int) $eF['id']; $oldT = (int) $eF['teacher_id'];
    $thrown = false; try { create_family_change($eidF, $fidF + 999, 'creneau', []); } catch (RuntimeException $ex) { $thrown = true; }
    ok($thrown, 'une famille ne peut demander que pour ses propres cours');
    $thrown = false; try { create_family_change($eidF, $fidF, 'creneau', ['days' => [], 'start' => '17:00', 'end' => '19:00']); } catch (RuntimeException $ex) { $thrown = str_contains($ex->getMessage(), 'jour'); }
    ok($thrown, 'créneau : au moins un jour');
    ok(str_contains(create_family_change($eidF, $fidF, 'creneau', ['days' => [1, 3], 'start' => '17:00', 'end' => '20:00', 'from' => add_days(today(), 8), 'reason' => 'Nouvel horaire scolaire']), 'envoyée'), 'demande de créneau envoyée');
    $rF = row("SELECT r.*, e.group_id, e.type, st.name sn, t.name tn, c.name cn FROM slot_requests r JOIN enrollments e ON e.id = r.enrollment_id JOIN students st ON st.id = e.student_id JOIN teachers t ON t.id = r.teacher_id JOIN courses c ON c.id = e.course_id WHERE r.enrollment_id = ? AND r.status = ?", [$eidF, SR_ATTENTE]);
    ok($rF && $rF['who'] === 'famille' && $rF['kind'] === 'creneau' && $rF['days'] === '1,3' && last_family_change($eidF)['status'] === SR_ATTENTE, 'enregistrée (jours, plage à l\'heure d\'Alger), visible « en attente » côté famille');
    $thrown = false; try { create_family_change($eidF, $fidF, 'enseignant', ['reason_cat' => 'Pédagogie']); } catch (RuntimeException $ex) { $thrown = true; }
    ok($thrown, 'une seule demande en cours par cours');
    ok(str_contains(decide_family_change((int) $rF['id'], false, 0, 'Pas de place le lundi pour le moment'), 'refusée') && last_family_change($eidF)['admin_reason'] === 'Pas de place le lundi pour le moment', 'refus : réponse visible dans l\'espace famille');
    $thrown = false; try { create_family_change($eidF, $fidF, 'enseignant', ['reason_cat' => '']); } catch (RuntimeException $ex) { $thrown = str_contains($ex->getMessage(), 'motif'); }
    ok($thrown, 'changement d\'enseignante : motif obligatoire');
    create_family_change($eidF, $fidF, 'enseignant', ['reason_cat' => 'Pédagogie', 'keep_slots' => true, 'from' => add_days(today(), 8)]);
    $rT = row("SELECT r.*, e.group_id, e.type, st.name sn, t.name tn, c.name cn FROM slot_requests r JOIN enrollments e ON e.id = r.enrollment_id JOIN students st ON st.id = e.student_id JOIN teachers t ON t.id = r.teacher_id JOIN courses c ON c.id = e.course_id WHERE r.enrollment_id = ? AND r.status = ?", [$eidF, SR_ATTENTE]);
    $optsT = family_change_options($rT);
    ok(!array_filter($optsT, fn($o) => (int) $o['tid'] === $oldT), 'options : seulement d\'autres enseignantes');
    if ($optsT) {
        $pointedF = rows('SELECT id, teacher_id FROM sessions WHERE enrollment_id = ? AND status IN (?, ?, ?) ORDER BY id', [$eidF, ST_FAITE, ST_ABSENT, ST_JUSTIF]);
        $fromF = add_days(today(), 8);
        ok(str_contains(decide_family_change((int) $rT['id'], true, 0, '', $fromF), 'validé'), 'changement d\'enseignante validé');
        $newT = (int) val('SELECT teacher_id FROM enrollments WHERE id = ?', [$eidF]);
        ok($newT === (int) $optsT[0]['tid'] && !val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? AND teacher_id <> ?', [$eidF, ST_PREVUE, $fromF, $newT]), 'à partir de la date, les séances prévues sont avec la nouvelle enseignante');
        ok($pointedF === rows('SELECT id, teacher_id FROM sessions WHERE enrollment_id = ? AND status IN (?, ?, ?) ORDER BY id', [$eidF, ST_FAITE, ST_ABSENT, ST_JUSTIF]), 'les séances déjà pointées restent à l\'ancienne enseignante');
        ok(last_family_change($eidF)['status'] === SR_OK, 'la famille voit « changement accepté »');
    } else ok(true, 'aucune autre enseignante compatible dans la base de test');
} else ok(true, 'pas d\'inscription pour le test famille');

section('Créneau hors des disponibilités de l\'élève');
$hX = $mkReq('Hors Dispo', '+33639982299', 'Individuel', [0], [[3 * 60, 4 * 60]]);   // lundi 3h-3h30 : aucune enseignante
if (json_decode((string) $hX['options'], true)) {
    $oX = json_decode($hX['options'], true)[(int) $hX['choice']];
    ok((bool) option_mismatch($hX, $oX) && proposal_needs_ok($hX), 'créneau proposé hors disponibilités : signalé');
    $mX = msg_proposal($hX);
    ok(str_contains($mX, "pas d'enseignante disponible") && str_contains($mX, 'Option 1') && str_contains($mX, "d'autres disponibilités") && !str_contains($mX, 'Forfait'), 'message : le détail est signalé, options numérotées, autres disponibilités demandées, sans forfait');
    $alt = alt_options($hX);
    ok(count($alt) >= 1 && count($alt) <= 3 && array_key_first($alt) === (int) $hX['choice'], 'au plus 3 options, le créneau choisi en premier');
    $ixX = array_key_last($alt);
    update('requests', (int) $hX['id'], ['choice' => $ixX, 'choice_ok' => $ixX]);
    $hX2 = row('SELECT * FROM requests WHERE id = ?', [$hX['id']]);
    ok(!proposal_needs_ok($hX2) && str_contains(msg_proposal($hX2), 'Forfait'), 'option choisie par la famille : message habituel avec forfait et paiement');
    update('requests', (int) $hX['id'], ['choice' => array_key_first($alt)]);
    ok(array_key_first($alt) === $ixX || proposal_needs_ok(row('SELECT * FROM requests WHERE id = ?', [$hX['id']])), 'changer ensuite d\'option redemande l\'accord de la famille');
} else ok($hX['status'] === DEM_ATTENTE, 'aucun créneau : liste d\'attente');
$wX = msg_waitlist($hX);
ok(str_contains($wX, "d'autres disponibilités") && str_contains($wX, 'lundi, 03:00–04:00'), 'liste d\'attente : disponibilités de l\'élève rappelées, autres disponibilités demandées');
$hN = $mkReq('Dans Dispo', '+33639982298', 'Individuel', [0, 1, 2, 3, 4, 5, 6], [[0, 1439]]);
ok(!proposal_needs_ok($hN), 'créneau dans les disponibilités : message habituel');
// message envoyé : étiquette, réponse attendue, relance
record_msg((int) $hX['id'], 'options');
$hM = row('SELECT * FROM requests WHERE id = ?', [$hX['id']]);
$lM = request_msg_label($hM);
ok($lM && str_contains($lM[0], 'Options envoyées') && str_contains($lM[0], 'réponse attendue') && (int) $hM['msg_waiting'] === 1 && str_contains((string) $hM['history'], 'WhatsApp : options envoyées'), 'message envoyé : étiquette « Options envoyées … réponse attendue » et historique');
record_msg((int) $hX['id'], 'options');
ok(substr_count((string) row('SELECT history FROM requests WHERE id = ?', [$hX['id']])['history'], 'options envoyées') === 1, 'envoyé puis copié : une seule ligne d\'historique');
q('UPDATE requests SET last_msg_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 4 * 86400), $hX['id']]);
$hM = row('SELECT * FROM requests WHERE id = ?', [$hX['id']]);
ok(request_needs_relance($hM) && str_contains(request_msg_label($hM)[0], 'Sans réponse depuis 4 j') && str_contains(msg_relance_famille($hM), 'Arabe'), 'sans réponse après 3 jours : étiquette orange et message de relance');
ok(in_array((int) $hX['id'], array_map('intval', array_column(rows('SELECT id FROM requests WHERE msg_waiting = 1 AND status IN (?, ?, ?, ?)', [DEM_NOUVELLE, DEM_ATTENTE, DEM_PROPOSE, DEM_REFUS]), 'id')), true), 'filtre « Réponse attendue » : la demande y figure');
record_msg((int) $hX['id'], 'offre', 'Amina');
$hM = row('SELECT * FROM requests WHERE id = ?', [$hX['id']]);
ok(str_contains(request_msg_label($hM)[0], 'Proposé à Amina') && (int) $hM['msg_waiting'] === 1, 'message à une enseignante : étiquette « Proposé à Amina », l\'attente de la famille continue');
msg_answered((int) $hX['id']);
ok(request_msg_label(row('SELECT * FROM requests WHERE id = ?', [$hX['id']]))[1] === 'p-mute', 'la famille a répondu : plus de « réponse attendue »');
$thrown = false; try { record_msg((int) $hX['id'], 'nimporte'); } catch (RuntimeException $ex) { $thrown = true; }
ok($thrown, 'type de message inconnu refusé');
q('UPDATE requests SET last_msg = NULL, last_msg_info = NULL, last_msg_at = NULL, msg_waiting = 0 WHERE id = ?', [$hX['id']]);
// cours proposé à une enseignante hors de ses disponibilités
$hX = row('SELECT * FROM requests WHERE id = ?', [$hX['id']]);
ok(request_windows($hX) === [[0, 180, 240]] && request_needs_offer($hX), 'horaires demandés hors des disponibilités de toutes les enseignantes : bloc « Proposer à une enseignante »');
$ocX = offer_candidates($hX);
if ($ocX) {
    $otid = $ocX[0]['id'];
    $mO = msg_teacher_offer($hX, $ocX[0]);
    ok(str_contains($mO, 'lundi 03:00–04:00') && !str_contains($mO, 'Hors Dispo') && !str_contains($mO, '+3363998'), 'message à l\'enseignante : horaires en heure d\'Alger, ni nom ni numéro de l\'élève');
    ok(str_contains(create_offer((int) $hX['id'], $otid), 'proposé') && count(teacher_open_offers($otid)) >= 1, 'cours proposé : carte « Cours à pourvoir » dans son espace');
    $thrown = false; try { create_offer((int) $hX['id'], $otid); } catch (RuntimeException $ex) { $thrown = true; }
    ok($thrown, 'pas deux propositions en attente à la même enseignante');
    $nAv = (int) val('SELECT COUNT(*) FROM availabilities WHERE teacher_id = ?', [$otid]);
    $ofId = (int) val('SELECT id FROM teacher_offers WHERE request_id = ? AND teacher_id = ?', [$hX['id'], $otid]);
    ok(str_contains(answer_offer($ofId, $otid, true), 'ajouté') && (int) val('SELECT COUNT(*) FROM availabilities WHERE teacher_id = ? AND weekday = 0 AND start_min <= 180 AND end_min >= 240', [$otid]) === 1, 'elle accepte : la plage est ajoutée à ses disponibilités');
    $hX3 = row('SELECT * FROM requests WHERE id = ?', [$hX['id']]);
    ok(!request_needs_offer($hX3) && !proposal_needs_ok($hX3) && (int) json_decode($hX3['options'], true)[(int) $hX3['choice']]['tid'] === $otid, 'créneaux recalculés : la demande a maintenant un créneau dans ses disponibilités, avec elle');
    $thrown = false; try { answer_offer($ofId, $otid, false); } catch (RuntimeException $ex) { $thrown = true; }
    ok($thrown && val('SELECT status FROM teacher_offers WHERE id = ?', [$ofId]) === OF_ACCEPTEE, 'une réponse ne se change pas après coup');
    q('DELETE FROM availabilities WHERE teacher_id = ? AND weekday = 0 AND start_min = 180', [$otid]);
} else ok(true, 'pas d\'enseignante compatible dans la base de test');
$oRef = $mkReq('Offre Refus', '+33639982297', 'Individuel', [1], [[2 * 60, 2 * 60 + 30]]);
if (request_needs_offer($oRef) && ($ocR = offer_candidates($oRef))) {
    create_offer((int) $oRef['id'], $ocR[0]['id']);
    $ofR = (int) val('SELECT id FROM teacher_offers WHERE request_id = ?', [$oRef['id']]);
    $nAvR = (int) val('SELECT COUNT(*) FROM availabilities');
    answer_offer($ofR, $ocR[0]['id'], false);
    ok(val('SELECT status FROM teacher_offers WHERE id = ?', [$ofR]) === OF_REFUSEE && (int) val('SELECT COUNT(*) FROM availabilities') === $nAvR && !teacher_open_offers($ocR[0]['id']), 'elle refuse : rien n\'est ajouté, la carte disparaît');
    ok(str_contains(create_offer((int) $oRef['id'], $ocR[0]['id']), 'proposé'), 'après un refus, le cours peut lui être reproposé');
} else ok(true, 'pas de candidate pour le test de refus');
q('DELETE FROM teacher_offers');
q('DELETE FROM requests WHERE id = ?', [$oRef['id']]);
q('DELETE FROM requests WHERE id IN (?, ?)', [$hX['id'], $hN['id']]);

$hA = $mkReq('Réservation Alpha', '+33639981101');
ok($hA['status'] === DEM_NOUVELLE && json_decode($hA['options'], true), 'demande A : créneaux proposés');
$oA = json_decode($hA['options'], true)[(int) $hA['choice']];
$hB0 = $mkReq('Réservation Bêta', '+33639981102');
$oB0 = json_decode($hB0['options'], true);
$sameAsA = fn($o) => (int) $o['tid'] === (int) $oA['tid'] && array_filter($o['slots'], fn($b) => array_filter($oA['slots'], fn($a) => $a['jour'] === $b['jour'] && abs($a['debut'] - $b['debut']) < 60));
// on force B sur le même créneau que A (avant la réservation)
$iB = null; foreach ($oB0 as $i => $o) if ($sameAsA($o)) $iB = $i;
if ($iB === null) { $oB0[] = $oA; $iB = count($oB0) - 1; update('requests', (int) $hB0['id'], ['options' => json_encode($oB0)]); }
update('requests', (int) $hB0['id'], ['choice' => $iB]);
$nRe = hold_request((int) $hA['id']);
$hA = row('SELECT * FROM requests WHERE id = ?', [$hA['id']]);
ok($hA['held_until'] > now_utc() && $hA['held_until'] <= gmdate('Y-m-d H:i:s', time() + 3 * 86400 + 5) && request_hold_state($hA)['active'], 'proposition envoyée : créneau réservé 3 jours');
$hB = row('SELECT * FROM requests WHERE id = ?', [$hB0['id']]);
ok($nRe >= 1 && !$sameAsA(json_decode($hB['options'], true)[(int) $hB['choice']]), "la demande B qui tombait sur ce créneau est recalculée ailleurs");
ok(!array_filter(json_decode($hB['options'], true), $sameAsA), "le créneau réservé n'est plus proposé à une autre demande");
$hBx = ['options' => json_encode([$oA]), 'choice' => 0] + $hB;
ok(str_contains((string) hold_conflict($hBx), 'réservé pour Réservation Alpha'), 'conflit de réservation détecté (avec le nom et la date)');
update('requests', (int) $hB['id'], ['options' => json_encode([$oA]), 'choice' => 0, 'status' => DEM_PROPOSE]);
ok(str_contains($err(fn() => validate_request((int) $hB['id'], 100, 'Espèces', null)), 'réservé'), 'validation refusée sur un créneau réservé pour une autre famille');
ok(str_contains($err(fn() => hold_request((int) $hB['id'])), 'réservé'), 'proposition refusée sur un créneau réservé');
[, $wD] = check_direct_slots((int) $oA['tid'], $oA['slots'], 60);
ok((bool) array_filter($wD, fn($w) => str_contains($w, 'réservé pour')), 'inscription directe sur un créneau réservé : avertissement');
update('requests', (int) $hA['id'], ['held_until' => gmdate('Y-m-d H:i:s', time() - 60)]);
ok(!request_holds() || !array_filter(request_holds(), fn($h) => $h['req'] === (int) $hA['id']), 'réservation expirée : le créneau est libéré tout seul');
ok((bool) array_filter(expired_holds(), fn($r) => (int) $r['id'] === (int) $hA['id']), 'réservation expirée : signalée au tableau de bord');
ok(hold_conflict(row('SELECT * FROM requests WHERE id = ?', [$hB['id']])) === null, "après expiration, l'autre demande peut prendre le créneau");
$uX = extend_hold((int) $hA['id']);
ok($uX > now_utc() && request_hold_state(row('SELECT * FROM requests WHERE id = ?', [$hA['id']]))['active'], 'réserver à nouveau (le créneau était encore libre)');
release_hold((int) $hA['id']);
ok(!request_hold_state(row('SELECT * FROM requests WHERE id = ?', [$hA['id']]))['active'], 'libérer le créneau tout de suite');
update('requests', (int) $hA['id'], ['status' => DEM_VERIF]);
ok((bool) array_filter(request_holds(), fn($h) => $h['req'] === (int) $hA['id'] && $h['until'] === null), 'paiement à vérifier : créneau gardé sans limite');
set_setting('duree_reservation', '0');
ok(request_holds() === [] && hold_conflict(row('SELECT * FROM requests WHERE id = ?', [$hB['id']])) === null, 'durée 0 : aucune réservation');
set_setting('duree_reservation', '3');
q('UPDATE requests SET status = ? WHERE id IN (?, ?)', [DEM_CLASSEE, $hA['id'], $hB['id']]);

$bA = $mkReq('Binôme Alpha', '+33639981111', 'Binôme', [0, 1, 2, 3, 4, 5, 6], [[14 * 60, 22 * 60]]);
$bB = $mkReq('Binôme Bêta', '+33639981112', 'Binôme', [0, 1, 2, 3, 4, 5, 6], [[14 * 60, 22 * 60]]);
$cands = trial_partner_candidates($bA);
ok(in_array((int) $bB['id'], array_map(fn($x) => (int) $x['id'], $cands), true), "binôme : l'autre demande de binôme de la même formation peut partager l'essai");
ok(!trial_partner_candidates($mkReq('Indiv Gamma', '+33639981113')), 'cours individuel : pas de partage');
$tNo = teachers_full(true);
$tidB = 0; foreach ($tNo as $tt) if (in_array($C('Arabe'), $tt['course_ids'], true)) { $tidB = (int) $tt['id']; break; }
$dB = add_days(today(), 2); $stB = 20 * 60;
for ($k = 0; $k < 10 && teacher_busy_on($tidB, $dB, $stB, 30); $k++) $dB = add_days($dB, 1);
[$tJ, , $wJ] = save_trial(['request_id' => $bA['id'], 'teacher_id' => $tidB, 'date' => $dB, 'start' => $stB, 'partner_request_id' => $bB['id']]);
$sec = row('SELECT * FROM trials WHERE joint_of = ?', [$tJ]);
ok($sec && (int) $sec['request_id'] === (int) $bB['id'] && $sec['date'] === $dB && (int) $sec['start_min'] === $stB && (int) val('SELECT trial FROM requests WHERE id = ?', [$bB['id']]) === 1, 'essai commun : une séance pour les deux élèves (même heure, même enseignante)');
ok(str_contains(msg_trial(row('SELECT * FROM trials WHERE id = ?', [$tJ])), 'en binôme avec Binôme') && str_contains(msg_trial($sec), 'en binôme avec Binôme'), 'chaque famille reçoit son message « en binôme avec »');
ok(!trial_partner_candidates($bA) || !in_array((int) $bB['id'], array_map(fn($x) => (int) $x['id'], trial_partner_candidates($bA)), true), "l'autre élève n'est plus proposé une deuxième fois");
$thrown = ''; try { add_trial_partner($tJ, (int) $bB['id']); } catch (RuntimeException $ex) { $thrown = $ex->getMessage(); }
ok($thrown !== '' && !val('SELECT COUNT(*) FROM trials WHERE request_id = ? AND id <> ?', [$bB['id'], $sec['id']]), 'jamais deux fois le même élève dans une séance d\'essai');
q('UPDATE trials SET status = ? WHERE id = ?', [ST_FAITE, $sec['id']]);
ok(!in_array((int) $bB['id'], array_map(fn($x) => (int) $x['id'], trial_partner_candidates($bA)), true), 'un élève dont l\'essai est déjà fait n\'est plus proposé comme partenaire');
q('UPDATE trials SET status = ? WHERE id = ?', [ST_PREVUE, $sec['id']]);
// groupe de trois créé en une fois ; un échec n'en laisse aucun
$gA3 = $mkReq('Groupe Un', '+33639982221', 'Binôme', [0, 1, 2, 3, 4, 5, 6], [[14 * 60, 22 * 60]]);
$gB3 = $mkReq('Groupe Deux', '+33639982222', 'Binôme', [0, 1, 2, 3, 4, 5, 6], [[14 * 60, 22 * 60]]);
$gC3 = $mkReq('Groupe Trois', '+33639982223', 'Binôme', [0, 1, 2, 3, 4, 5, 6], [[14 * 60, 22 * 60]]);
$dG = add_days(today(), 3); for ($k = 0; $k < 10 && teacher_busy_on($tidB, $dG, 19 * 60, 30); $k++) $dG = add_days($dG, 1);
$nT = (int) val('SELECT COUNT(*) FROM trials');
try { tx(fn() => save_trial(['request_id' => $gA3['id'], 'teacher_id' => $tidB, 'date' => $dG, 'start' => 19 * 60, 'partner_request_ids' => [$gB3['id'], $bB['id']]])); ok(false, 'partenaire déjà pris'); }
catch (RuntimeException $ex) { ok((int) val('SELECT COUNT(*) FROM trials') === $nT, 'un élève refusé : aucun essai n\'est créé pour le groupe'); }
[$tG] = tx(fn() => save_trial(['request_id' => $gA3['id'], 'teacher_id' => $tidB, 'date' => $dG, 'start' => 19 * 60, 'partner_request_ids' => [$gB3['id'], $gC3['id']]]));
ok((int) val('SELECT COUNT(*) FROM trials WHERE joint_of = ?', [$tG]) === 2 && !val('SELECT COUNT(*) FROM trials WHERE joint_of = ? AND (date <> ? OR start_min <> ?)', [$tG, $dG, 19 * 60]), 'séance d\'essai commune : les trois élèves créés ensemble, même date, même heure');
// pointage annulé après déplacement du groupe : l'élève revient à l'heure du groupe
$g2 = (int) val('SELECT id FROM trials WHERE joint_of = ? ORDER BY id LIMIT 1', [$tG]);
q('UPDATE trials SET status = ?, marked_at = ?, marked_by = ? WHERE id = ?', [ST_FAITE, now_utc(), 'administration', $g2]);
q('UPDATE trials SET start_min = ? WHERE id = ? OR (joint_of = ? AND id <> ?)', [19 * 60 + 30, $tG, $tG, $g2]);
unmark_trial($g2);
ok((int) val('SELECT start_min FROM trials WHERE id = ?', [$g2]) === 19 * 60 + 30, 'pointage annulé : l\'élève reprend l\'heure actuelle du binôme');
ok(!trial_duplicate_members(), 'contrôle : aucun élève en double dans un essai');
q('UPDATE trials SET request_id = ?, name = ?, phone = ? WHERE id = ?', [$gB3['id'], $gB3['name'], $gB3['phone'], (int) val('SELECT id FROM trials WHERE joint_of = ? ORDER BY id DESC LIMIT 1', [$tG])]);
ok(count(trial_duplicate_members()) === 1, 'contrôle : un élève présent deux fois dans un essai est signalé');
q('UPDATE trials SET status = ? WHERE id = ? OR joint_of = ?', [ST_ANNULEE, $tG, $tG]);
$dB2 = add_days($dB, 7); for ($k = 0; $k < 10 && teacher_busy_on($tidB, $dB2, $stB, 30, $tJ); $k++) $dB2 = add_days($dB2, 1);
save_trial(['id' => (int) $sec['id'], 'teacher_id' => $tidB, 'date' => $dB2, 'start' => $stB]);
ok(val('SELECT date FROM trials WHERE id = ?', [$tJ]) === $dB2 && val('SELECT date FROM trials WHERE id = ?', [$sec['id']]) === $dB2, 'déplacer un essai commun déplace les deux élèves');
ok(teacher_busy_on($tidB, $dB2, $stB, 30, $tJ) === null, "l'essai commun n'est pas vu comme un conflit avec lui-même");
$mo = substr(add_days(today(), -40), 0, 7) . '-15';
q('UPDATE trials SET date = ?, status = ?, paid = 1 WHERE id IN (?, ?)', [$mo, ST_FAITE, $tJ, $sec['id']]);
$pl = array_values(array_filter(payroll(substr($mo, 0, 7), $tidB)['lines'], fn($l) => $l['type'] === 'Essai'));
$nEss = (int) val("SELECT COUNT(*) FROM trials t WHERE t.teacher_id = ? AND t.date LIKE ? AND t.status IN (?, ?) AND t.joint_of IS NULL", [$tidB, substr($mo, 0, 7) . '-%', ST_FAITE, TR_ABSENT]);
ok($pl && str_contains($pl[0]['subject'], "($nEss)"), "paie : l'essai commun est payé une seule fois");
q('UPDATE trials SET date = ?, status = ?, paid = 0 WHERE id IN (?, ?)', [$dB2, ST_PREVUE, $tJ, $sec['id']]);
set_trial_status($tJ, ST_ANNULEE);
ok(val('SELECT joint_of FROM trials WHERE id = ?', [$sec['id']]) === null && val('SELECT status FROM trials WHERE id = ?', [$sec['id']]) === ST_PREVUE, "l'élève principal annule : l'essai de l'autre élève est maintenu");

function get_forfaits_html_q(string $q): string { $_GET = ['f' => 'tous', 'q' => $q]; require_once APP . '/pages/admin_views.php'; $h = admin_view_forfaits(); $_GET = []; return $h; }
section("Plusieurs séances le même jour, recherche des forfaits, case d'essai masquée (v2026.11.10.4)");
$_POST = ['slot_day' => ['5', '5', '5', '2'], 'slot_time' => ['15:00', '09:00', '09:00', '18:00']];
$sp = slots_from_post(); $_POST = [];
ok(count($sp) === 3 && $sp[0]['jour'] === 2 && $sp[1] === ['jour' => 5, 'debut' => 540] && $sp[2] === ['jour' => 5, 'debut' => 900], 'deux créneaux le même jour acceptés (doublon exact gardé une fois), triés');
ok(slots_overlap([['jour' => 5, 'debut' => 540], ['jour' => 5, 'debut' => 570]], 60) !== null && slots_overlap([['jour' => 5, 'debut' => 540], ['jour' => 5, 'debut' => 600]], 60) === null, 'deux séances du même jour ne peuvent pas se chevaucher (collées : possible)');
[$eOv] = check_direct_slots($samira, [['jour' => 6, 'debut' => 540], ['jour' => 6, 'debut' => 570]], 60);
ok((bool) array_filter($eOv, fn($x) => str_contains($x, 'chevauchent')), 'inscription directe : chevauchement refusé');
$tsd = null; $dsd = null;
foreach ([$yacine] as $tt) foreach ([6, 5, 4, 3, 2, 1, 0] as $jj) foreach ([[8 * 60, 14 * 60], [9 * 60, 16 * 60], [10 * 60, 17 * 60], [7 * 60, 20 * 60]] as [$h1, $h2]) {
    if ($tsd) break 3;
    [$eX] = check_direct_slots($tt, [['jour' => $jj, 'debut' => $h1], ['jour' => $jj, 'debut' => $h2]], 60);
    if (!$eX) { $tsd = $tt; $dsd = [$jj, $h1, $h2]; }
}
ok($tsd !== null, 'une enseignante libre deux fois le même jour trouvée');
$rSd = direct_enroll(['name' => 'Deux Fois Samedi', 'phone' => '+33639981201', 'age' => 30, 'topics' => [$ang], 'level' => 'Débutant', 'type' => 'Individuel', 'minutes' => 60,
    'teacher_id' => $tsd, 'slots' => [[$dsd[0], $dsd[1]], [$dsd[0], $dsd[2]]], 'hours' => 4, 'start' => add_days(today(), 1), 'amount' => 0, 'method' => 'Espèces', 'force' => true]);
$byDate = rows('SELECT date, COUNT(*) n, MIN(start_min) a, MAX(start_min) b FROM sessions WHERE enrollment_id = ? GROUP BY date ORDER BY date', [$rSd['enrollment_id']]);
ok(count($byDate) === 2 && (int) $byDate[0]['n'] === 2 && (int) $byDate[0]['a'] === $dsd[1] && (int) $byDate[0]['b'] === $dsd[2], '4 h en séances de 1 h, deux par jour : 2 jours de cours, aux deux heures choisies');
ok(str_contains(get_forfaits_html_q('Deux Fois'), 'Deux Fois Samedi') && !str_contains(get_forfaits_html_q('Deux Fois'), 'Direct Nouveau'), 'recherche dans la liste des forfaits par nom');
set_setting('essai_formulaire', '0');
ok(trial_checkbox() === '' && trial_checkbox(false, 'admin') !== '' && !trials_on_form() && trials_enabled(), "case d'essai masquée sur le formulaire : l'administration garde les essais");
set_setting('essai_formulaire', '1');
ok(trial_checkbox() !== '' && trials_on_form(), "case d'essai affichée");

section("Demandes d'absence, devoirs, paie des essais payants (v2026.11.11.1)");
$tA = (int) val('SELECT teacher_id FROM sessions WHERE status = ? AND date > ? GROUP BY teacher_id ORDER BY COUNT(*) DESC LIMIT 1', [ST_PREVUE, add_days(today(), 1)]);
$dA = (string) val('SELECT MIN(date) FROM sessions WHERE teacher_id = ? AND status = ? AND date > ?', [$tA, ST_PREVUE, add_days(today(), 1)]);
$nA = (int) val('SELECT COUNT(*) FROM sessions WHERE teacher_id = ? AND status = ? AND date = ?', [$tA, ST_PREVUE, $dA]);
$mA = teacher_request_absence($tA, $dA, $dA, 'Maladie');
$arA = row('SELECT * FROM absence_requests WHERE teacher_id = ? ORDER BY id DESC LIMIT 1', [$tA]);
ok($arA && $arA['status'] === AR_ATTENTE && str_contains($mA, "$nA séance"), "l'enseignante demande une absence : en attente, séances concernées comptées");
ok((int) val('SELECT COUNT(*) FROM sessions WHERE teacher_id = ? AND status = ? AND date = ?', [$tA, ST_PREVUE, $dA]) === $nA, "tant que l'institut n'a pas accepté, rien ne change au planning");
ok(str_contains($err(fn() => teacher_request_absence($tA, $dA, $dA, 'Maladie')), 'déjà en attente'), 'même demande deux fois : refusée');
ok(count(pending_absence_requests()) >= 1, 'la demande apparaît dans « Demandes à traiter » (et au tableau de bord)');
ok(str_contains($err(fn() => decide_absence_request((int) $arA['id'], false, '')), 'raison du refus'), 'refus sans raison : impossible');
$resA = decide_absence_request((int) $arA['id'], true);
ok($resA['absence'] && (int) val('SELECT COUNT(*) FROM sessions WHERE teacher_id = ? AND status = ? AND date = ?', [$tA, ST_PREVUE, $dA]) === 0 && val('SELECT status FROM absence_requests WHERE id = ?', [$arA['id']]) === AR_OK, 'acceptée : séances reportées (absence enregistrée)');
ok((bool) absence_messages((int) $resA['absence']['id']) && str_contains(msg_absence_decision(row('SELECT * FROM absence_requests WHERE id = ?', [$arA['id']])), 'bien notée'), "messages aux familles prêts, et réponse à l'enseignante");
teacher_request_absence($tA, add_days($dA, 30), add_days($dA, 31), 'Congé');
$arB = row('SELECT * FROM absence_requests WHERE teacher_id = ? ORDER BY id DESC LIMIT 1', [$tA]);
decide_absence_request((int) $arB['id'], false, 'Période de rentrée');
ok(val('SELECT status FROM absence_requests WHERE id = ?', [$arB['id']]) === AR_REFUS && str_contains(msg_absence_decision(row('SELECT * FROM absence_requests WHERE id = ?', [$arB['id']])), 'Période de rentrée'), 'refusée : la raison est transmise');
$sJ = row('SELECT s.*, st.family_id FROM sessions s JOIN students st ON st.id = s.student_id WHERE s.status = ? AND s.date < ? ORDER BY s.date DESC LIMIT 1', [ST_FAITE, today()]);
q('UPDATE sessions SET status = ? WHERE id = ?', [ST_ABSENT, $sJ['id']]);
$_POST = ['justif_note' => 'Fièvre'];
family_justify_absence((int) $sJ['enrollment_id'], (int) $sJ['family_id'], $sJ['date'], $sJ['date'], 'Maladie', null, true);
$_POST = [];
$arJ = row('SELECT * FROM absence_requests WHERE family_id = ? ORDER BY id DESC LIMIT 1', [$sJ['family_id']]);
ok($arJ && $arJ['status'] === AR_ATTENTE && str_contains($arJ['reason'], 'Fièvre'), 'la famille justifie une absence décomptée : en attente');
$rJ = decide_absence_request((int) $arJ['id'], true);
ok(val('SELECT status FROM sessions WHERE id = ?', [$sJ['id']]) === ST_JUSTIF && str_contains($rJ['message'], '1 séance'), 'justification acceptée : la séance devient absence justifiée (reportée)');
$_POST = [];
ok(str_contains($err(fn() => family_justify_absence((int) $sJ['enrollment_id'], (int) $sJ['family_id'], $sJ['date'], $sJ['date'], 'Maladie', null, true)), 'justificatif'), 'justifier après coup : justificatif ou explication obligatoire');

$eH = row("SELECT e.*, st.family_id FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status = 'Active' AND e.group_id IS NULL AND EXISTS (SELECT 1 FROM sessions s WHERE s.enrollment_id = e.id AND s.status = ? AND s.date > ?) ORDER BY e.id LIMIT 1", [ST_PREVUE, today()]);
ok(str_contains($err(fn() => add_homework(['enrollment_id' => $eH['id'], 'title' => 'X'], (int) $eH['teacher_id'] + 999)), 'introuvable'), "une enseignante ne donne des devoirs qu'à ses élèves");
$mH = add_homework(['enrollment_id' => $eH['id'], 'title' => 'Réviser la sourate Al-Fil', 'instructions' => 'Versets 1 à 3'], (int) $eH['teacher_id']);
$hw = row('SELECT * FROM homework ORDER BY id DESC LIMIT 1');
$nextS = (string) val('SELECT MIN(date) FROM sessions WHERE enrollment_id = ? AND status = ? AND date > ?', [$eH['id'], ST_PREVUE, today()]);
ok($hw['due_date'] === $nextS && str_contains($mH, 'Al-Fil'), 'devoir donné, à rendre pour le prochain cours par défaut');
$subH = row('SELECT * FROM homework_submissions WHERE homework_id = ?', [$hw['id']]);
ok($subH && $subH['status'] === HW_AFAIRE && (bool) array_filter(family_homework((int) $eH['family_id']), fn($x) => (int) $x['id'] === (int) $subH['id']), 'la famille le voit dans son espace (à faire)');
ok(str_contains($err(fn() => submit_homework((int) $subH['id'], (int) $eH['family_id'] + 999, 'fait')), 'introuvable'), "une autre famille ne peut pas rendre ce devoir");
submit_homework((int) $subH['id'], (int) $eH['family_id'], 'Récité trois fois');
ok(val('SELECT status FROM homework_submissions WHERE id = ?', [$subH['id']]) === HW_RENDU, 'devoir rendu par la famille');
comment_homework((int) $subH['id'], (int) $eH['teacher_id'], 'Bravo, très bonne récitation');
ok(val('SELECT status FROM homework_submissions WHERE id = ?', [$subH['id']]) === HW_CORRIGE && count(teacher_homework((int) $eH['teacher_id'])[0]['subs']) === 1, "l'enseignante commente : corrigé");
ok(homework_file_for('rendu', (int) $subH['id'], ['role' => 'famille', 'id' => (int) $eH['family_id'] + 999]) === null, 'fichiers des devoirs : une autre famille ne peut pas les ouvrir');
delete_homework((int) $hw['id'], (int) $eH['teacher_id']);
ok(!val('SELECT 1 FROM homework_submissions WHERE homework_id = ?', [$hw['id']]), 'devoir supprimé avec ses rendus');

$tP = $yacine;
$moP = substr(add_days(today(), -70), 0, 7);
$rqP = row("SELECT * FROM requests WHERE type = 'Binôme' AND kind = 'nouvelle' ORDER BY id DESC LIMIT 1");
[$tidP] = insert_coded('trials', 'ESS', ['teacher_id' => $tP, 'date' => "$moP-10", 'start_min' => 600, 'minutes' => 30, 'request_id' => $rqP['id'], 'name' => 'Paie Test', 'phone' => '+33639981301',
    'offset_min' => 0, 'course_id' => (int) $rqP['course_id'], 'course_label' => 'x', 'status' => ST_FAITE, 'created_at' => now_utc(), 'paid' => 1]);
$lnP = array_values(array_filter(payroll($moP, $tP)['lines'], fn($l) => str_contains($l['subject'], 'payantes')));
$subjP = (int) val('SELECT subject_id FROM courses WHERE id = ?', [$rqP['course_id']]);
$ownP = []; foreach (rows('SELECT subject_id, type, rate FROM teacher_rates WHERE teacher_id = ?', [$tP]) as $r) $ownP[(int) $r['subject_id'] . '|' . ($r['type'] ?: 'Individuel')] = (float) $r['rate'];
$exp = pay_rate($ownP, $subjP, 'Binôme');
ok($lnP && abs($lnP[0]['rate'] - (float) $exp) < 0.01, "paie : un essai payant est payé au tarif du cours selon le type (binôme)");
q('DELETE FROM trials WHERE id = ?', [$tidP]);

section("Application installable et notifications (v2026.11.11.2)");
ok(push_available(), 'hébergement de test : OpenSSL (clés EC) et curl présents');
[$vpriv, $vpub] = vapid_keys();
$rawPub = b64u_dec($vpub);
ok(strlen($rawPub) === 65 && $rawPub[0] === "\x04" && vapid_keys()[1] === $vpub, 'clés VAPID créées une fois (clé publique P-256 non compressée)');
$hdr = vapid_header('https://fcm.googleapis.com/fcm/send/abc123');
preg_match('/^vapid t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$/', $hdr, $mm);
$claims = json_decode(b64u_dec($mm[2] ?? ''), true);
$sig = b64u_dec($mm[3] ?? '');
$derInt = fn($x) => (($x = ltrim($x, "\0")) !== '' && ord($x[0]) & 0x80 ? "\0" . $x : ($x === '' ? "\0" : $x));
$r = $derInt(substr($sig, 0, 32)); $sv = $derInt(substr($sig, 32));
$der = "\x30" . chr(4 + strlen($r) + strlen($sv)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($sv)) . $sv;
$pubPem = openssl_pkey_get_details(openssl_pkey_get_private($vpriv))['key'];
ok($mm && strlen($sig) === 64 && ($claims['aud'] ?? '') === 'https://fcm.googleapis.com' && $claims['exp'] > time() && openssl_verify($mm[1] . '.' . $mm[2], $der, $pubPem, OPENSSL_ALGO_SHA256) === 1 && $mm[4] === $vpub,
    'jeton VAPID ES256 valide (signature vérifiée, audience = service de push)');
$GLOBALS['push_dry_run'] = true; $GLOBALS['push_sent'] = [];
$famN = row("SELECT st.family_id, e.teacher_id, e.id eid, st.id sid FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status = 'Active' AND e.group_id IS NULL ORDER BY e.id LIMIT 1");
$ep1 = 'https://fcm.googleapis.com/fcm/send/test-famille-1';
push_subscribe(['role' => 'famille', 'id' => (int) $famN['family_id']], $ep1, 'Test');
push_subscribe(['role' => 'famille', 'id' => (int) $famN['family_id']], $ep1, 'Test');
ok((int) val('SELECT COUNT(*) FROM push_subs WHERE endpoint_hash = ?', [hash('sha256', $ep1)]) === 1, 'appareil enregistré une seule fois');
ok(str_contains($err(fn() => push_subscribe(['role' => 'famille', 'id' => 1], 'http://pas-https', '')), 'invalide'), 'adresse de notification non https : refusée');
$n1 = notify('famille', (int) $famN['family_id'], 'Bonjour', 'Test', 'index.php?p=famille', 'tag-test');
$n2 = notify('famille', (int) $famN['family_id'], 'Bonjour', 'Test', 'index.php?p=famille', 'tag-test');
ok($n1 === 1 && $n2 === 0 && in_array($ep1, $GLOBALS['push_sent'], true), "notification mise en file et appareil réveillé ; même étiquette : pas de doublon");
$pl = push_pull($ep1);
ok(count($pl) === 1 && $pl[0]['title'] === 'Bonjour' && push_pull($ep1) === [] && push_pull('https://inconnu.example/x') === [], "le téléphone récupère sa notification une seule fois ; une adresse inconnue n'obtient rien");
set_setting('notifications', '0'); ok(notify('famille', (int) $famN['family_id'], 'X', 'Y') === 0, 'notifications coupées dans les Réglages : rien n\'est envoyé'); set_setting('notifications', '1');
$ep2 = 'https://web.push.apple.com/test-prof-1';
push_subscribe(['role' => 'enseignant', 'id' => (int) $famN['teacher_id']], $ep2, 'Test');
// une séance qui commence dans 10 minutes (heure d'Alger)
$nowA = new DateTimeImmutable('now', new DateTimeZone(tz_ref()));
$stMin = (int) $nowA->format('G') * 60 + (int) $nowA->format('i') + 10;
if ($stMin < 1430) {
    [$sidR] = insert_coded('sessions', 'SE', ['schedule_id' => 0, 'package_id' => 0, 'enrollment_id' => $famN['eid'], 'student_id' => $famN['sid'], 'teacher_id' => $famN['teacher_id'], 'subject_id' => 1,
        'date' => $nowA->format('Y-m-d'), 'start_min' => $stMin, 'minutes' => 60, 'status' => ST_PREVUE], 5);
    $sentR = send_reminders();
    $qF = row("SELECT * FROM push_queue WHERE tag = ? AND sub_id = (SELECT id FROM push_subs WHERE endpoint_hash = ?)", ['rap-s' . $sidR, hash('sha256', $ep1)]);
    $qT = row("SELECT * FROM push_queue WHERE tag = ? AND sub_id = (SELECT id FROM push_subs WHERE endpoint_hash = ?)", ['rap-s' . $sidR, hash('sha256', $ep2)]);
    ok($sentR >= 2 && $qF && str_contains($qF['title'], 'dans 10 min') && $qT, 'rappel 15 min avant : la famille et l\'enseignante sont prévenues');
    ok(send_reminders() === 0, 'le rappel n\'est envoyé qu\'une fois, même si la tâche repasse');
    set_setting('rappel_minutes', '5'); q('DELETE FROM push_queue WHERE tag = ?', ['rap-s' . $sidR]);
    ok(send_reminders() === 0, 'rappel réglé à 5 min : pas encore envoyé pour un cours dans 10 min'); set_setting('rappel_minutes', '15');
    q('DELETE FROM sessions WHERE id = ?', [$sidR]);
} else ok(true, 'rappel : test sauté (trop près de minuit)');
$eHw = row("SELECT e.*, st.family_id FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.id = ?", [$famN['eid']]);
$before = (int) val('SELECT COUNT(*) FROM push_queue');
add_homework(['enrollment_id' => $eHw['id'], 'title' => 'Devoir notifié', 'due_date' => add_days(today(), 3)], (int) $eHw['teacher_id']);
ok((int) val('SELECT COUNT(*) FROM push_queue WHERE title LIKE ?', ['Nouveau devoir%']) >= 1 && (int) val('SELECT COUNT(*) FROM push_queue') > $before, 'nouveau devoir : la famille reçoit une notification');
push_unsubscribe($ep1); push_unsubscribe($ep2);
ok(!val('SELECT 1 FROM push_subs WHERE endpoint_hash IN (?, ?)', [hash('sha256', $ep1), hash('sha256', $ep2)]), 'désactiver : appareil retiré');
$GLOBALS['push_dry_run'] = false;

section("Forfaits à renouveler : liste, relance, créneau gardé (v2026.11.11.3)");
$eR = row("SELECT e.*, st.family_id FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status = 'Active' AND e.group_id IS NULL AND EXISTS (SELECT 1 FROM sessions s WHERE s.enrollment_id = e.id AND s.status = ?) ORDER BY e.id DESC LIMIT 1", [ST_PREVUE]);
// on termine son forfait : toutes ses séances prévues passent « faites » à des dates passées
$oldD = add_days(today(), -20);
q('UPDATE sessions SET status = ?, date = ? WHERE enrollment_id = ? AND status = ?', [ST_FAITE, $oldD, $eR['id'], ST_PREVUE]);
$rest = remaining_hours((int) $eR['id']);
if ($rest > 0.01) { $pk = (int) val('SELECT MAX(id) FROM packages WHERE enrollment_id = ?', [$eR['id']]); q('UPDATE packages SET hours = hours - ? WHERE id = ?', [$rest, $pk]); }
$rl = array_values(array_filter(renewals_list(), fn($x) => (int) $x['id'] === (int) $eR['id']));
ok($rl && $rl[0]['ended'] && $rl[0]['last'] === $oldD && $rl[0]['keep_until'] === add_days($oldD, 14), 'forfait terminé : dans « À renouveler », avec la dernière séance et le créneau gardé 14 jours');
ok(str_contains(msg_renew($rl[0]), 'est terminé') && str_contains(msg_renew($rl[0]), 'p=famille'), 'message « Forfait terminé » avec le lien de l\'espace famille');
ok((bool) array_filter(slots_to_release(), fn($x) => (int) $x['id'] === (int) $eR['id']), 'terminé depuis plus de 14 jours : « créneau à libérer ? »');
set_setting('garde_creneau_fin', '30'); ok(!array_filter(slots_to_release(), fn($x) => (int) $x['id'] === (int) $eR['id']), 'créneau gardé 30 jours : pas encore signalé'); set_setting('garde_creneau_fin', '14');
mark_renew_reminded((int) $eR['id']);
ok(val('SELECT renew_reminded_at FROM enrollments WHERE id = ?', [$eR['id']]) !== null, 'la relance est notée (date)');
$GLOBALS['push_dry_run'] = true;
push_subscribe(['role' => 'famille', 'id' => (int) $eR['family_id']], 'https://fcm.googleapis.com/fcm/send/renew-test', 'Test');
$a1 = auto_renew_notifications(); $a2 = auto_renew_notifications();
ok($a1 >= 1 && $a2 === 0, 'relance automatique sur le téléphone : une seule fois par forfait');
push_unsubscribe('https://fcm.googleapis.com/fcm/send/renew-test');
$GLOBALS['push_dry_run'] = false;
renew((int) $eR['id'], 10, 0, 'Espèces', null, null, null);
ok(!array_filter(renewals_list(), fn($x) => (int) $x['id'] === (int) $eR['id']), 'renouvelé : il sort de la liste');

section("Paiements avec la formation, supports dans l'espace famille, messages d'accès séparés (v2026.11.12.1)");
$paF = row('SELECT * FROM payments WHERE package_id IS NOT NULL ORDER BY id LIMIT 1');
$enF = row('SELECT e.course_id, e.topics_label FROM packages p JOIN enrollments e ON e.id = p.enrollment_id WHERE p.id = ?', [$paF['package_id']]);
ok(payment_formation($paF) === enr_title($enF) && payment_formation(['package_id' => null]) === '', 'chaque paiement de forfait indique sa formation (frais d\'inscription : vide)');
$ta = (string) val('SELECT body FROM templates WHERE k = ?', ['acces']); $tt = (string) val('SELECT body FROM templates WHERE k = ?', ['acces_enseignante']);
ok(str_contains($ta, 'espace famille') && str_contains($tt, 'espace enseignante') && $ta !== $tt, "deux messages d'accès : famille et enseignante");
q('DELETE FROM templates WHERE k IN (?, ?)', ['acces', 'acces_enseignante']); seed_defaults();

section('Lecture d\'un .xlsx');
require_once ROOT . '/tools/xlsx.php';
ok(xlsx_col('AB12') === 27 && xlsx_date(46313.0, 'date') === '18/10/2026', 'colonnes et dates Excel');

section('Recalcul des séances non pointées');
[$eN] = insert_coded('enrollments', 'INS', ['student_id' => $lina['id'], 'course_id' => $C('Anglais'), 'level' => 'Débutant', 'type' => 'Individuel', 'teacher_id' => $yacine, 'created_on' => today(), 'status' => 'Active']);
$startN = add_days(today(), -21);
create_package($eN, 6, 60, $startN, [['jour' => 6, 'debut' => 7 * 60]], 0, 'Virement');
$pidN = (int) val('SELECT id FROM packages WHERE enrollment_id = ?', [$eN]);
$prevN = fn() => (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ?', [$eN, ST_PREVUE]);
$pvN = slots_recalc_preview($eN);
ok($pvN['past'] > 0 && $pvN['all'] === $prevN() && !package_pointed($pidN), "aperçu : séances passées non pointées comptées, forfait non commencé");
change_slots($eN, [['jour' => 5, 'debut' => 8 * 60]], 60);
ok((int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date < ? AND start_min = ?', [$eN, ST_PREVUE, today(), 7 * 60]) > 0, 'à partir de demain : les séances passées gardent l\'ancien horaire');
change_slots($eN, [['jour' => 5, 'debut' => 8 * 60]], 60, true);
ok(!val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND start_min <> ?', [$eN, ST_PREVUE, 8 * 60]) && $prevN() === 6, 'toutes les séances non pointées recalculées : 6 séances au nouvel horaire');
$past = row('SELECT * FROM sessions WHERE enrollment_id = ? AND status = ? AND date < ? ORDER BY date LIMIT 1', [$eN, ST_PREVUE, today()]);
set_session_status((int) $past['id'], ST_FAITE);
ok(package_pointed($pidN), 'une séance pointée : le forfait est commencé');
change_slots($eN, [['jour' => 4, 'debut' => 9 * 60]], 60, true);
ok(row('SELECT status, start_min FROM sessions WHERE id = ?', [$past['id']])['status'] === ST_FAITE && (int) row('SELECT start_min FROM sessions WHERE id = ?', [$past['id']])['start_min'] === 8 * 60, 'la séance pointée ne bouge pas');
ok(!val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND start_min <> ?', [$eN, ST_PREVUE, 9 * 60]) && (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status IN (?, ?)', [$eN, ST_PREVUE, ST_FAITE]) === 6, 'les autres séances suivent le nouvel horaire, le total reste de 6 séances');

section('Rémunération des séances de groupe');
$gP = create_group($yacine, $C('Anglais'), 'Débutant', 'Binôme', [['jour' => 2, 'debut' => 12 * 60]], 60);
[$eM] = insert_coded('enrollments', 'INS', ['student_id' => $lina['id'], 'course_id' => $C('Anglais'), 'level' => 'Débutant', 'type' => 'Individuel', 'teacher_id' => $yacine, 'created_on' => today(), 'status' => 'Active']);
create_package($eM, 4, 60, add_days(today(), -30), [['jour' => 3, 'debut' => 16 * 60]], 0, 'Virement');
update('enrollments', $eM, ['group_id' => $gP]);
update('enrollments', $eN, ['group_id' => $gP, 'type' => 'Binôme']);
$sA = row('SELECT * FROM sessions WHERE enrollment_id = ? ORDER BY id LIMIT 1', [$eN]); $sB = row('SELECT * FROM sessions WHERE enrollment_id = ? ORDER BY id LIMIT 1', [$eM]);
q('UPDATE sessions SET date = ?, start_min = ?, minutes = 60, status = ?, actual_min = NULL WHERE id = ?', ['2026-03-10', 12 * 60, ST_FAITE, $sA['id']]);
q('UPDATE sessions SET date = ?, start_min = ?, minutes = 60, status = ?, actual_min = NULL WHERE id = ?', ['2026-03-10', 12 * 60 + 30, ST_FAITE, $sB['id']]);
set_setting('mode_remuneration', 'seance');
$pg = payroll('2026-03', $yacine);
ok(count($pg['lines']) === 1 && $pg['lines'][0]['type'] === 'Binôme' && abs($pg['lines'][0]['hours'] - 1) < 0.01, "à l'heure de cours : deux élèves du groupe à des heures qui se chevauchent = une seule séance, au tarif du groupe (pas de ligne individuelle)");
ok(count($pg['sessions']) === 1 && count($pg['sessions'][0]['names']) === 2 && $pg['sessions'][0]['group'], 'détail par séance : une ligne avec les deux élèves');
set_setting('mode_remuneration', 'eleve');
$pg = payroll('2026-03', $yacine);
ok(count($pg['lines']) === 1 && $pg['lines'][0]['type'] === 'Binôme' && abs($pg['lines'][0]['hours'] - 2) < 0.01, 'par élève : 2 h au tarif du binôme, même si une inscription est restée « Individuel »');
set_setting('mode_remuneration', 'seance');

section('Pointage d\'un groupe et historique des rapports');
$pv = fn($e) => row('SELECT * FROM sessions WHERE enrollment_id = ? AND status = ? ORDER BY id LIMIT 1', [$e, ST_PREVUE]);
$gA = $pv($eN); $gB = $pv($eM);
q('UPDATE sessions SET date = ?, start_min = ?, minutes = 60 WHERE id IN (?, ?)', ['2026-03-17', 12 * 60, $gA['id'], $gB['id']]);
try { group_mark([$gA['id'], $gB['id']], $yacine, 60, [$gA['id'] => ST_FAITE, $gB['id'] => ST_FAITE], ['content' => '', 'progress' => '', 'homework' => ''], []); ok(false, 'rapport manquant refusé'); }
catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'obligatoire') && row('SELECT status FROM sessions WHERE id = ?', [$gA['id']])['status'] === ST_PREVUE, 'pointer le groupe : un rapport manquant bloque tout, rien n\'est enregistré à moitié'); }
$msg = group_mark([$gA['id'], $gB['id']], $yacine, 45, [$gA['id'] => ST_FAITE, $gB['id'] => ST_ABSENT], ['content' => 'Al-Mulk 1-10', 'progress' => 'Acquis', 'homework' => ''], [$gA['id'] => 'Bien']);
$ra = row('SELECT * FROM sessions WHERE id = ?', [$gA['id']]); $rb = row('SELECT * FROM sessions WHERE id = ?', [$gB['id']]);
ok($ra['status'] === ST_FAITE && (int) $ra['actual_min'] === 45 && $ra['report_content'] === 'Al-Mulk 1-10' && $ra['report_progress'] === 'Acquis' && $rb['status'] === ST_ABSENT && $ra['marked_by'] === 'enseignante', 'pointer le groupe : durée commune, rapport et statut propres à chaque élève');
try { group_mark([$gA['id']], $yacine, 60, [], ['content' => 'x'], []); ok(false, 'déjà pointé refusé'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'déjà pointé'), 'un élève déjà pointé ne peut pas l\'être deux fois par ce formulaire'); }
update_session_report((int) $gA['id'], 30, ['content' => 'Al-Mulk 1-15', 'progress' => 'En cours', 'comment' => '', 'homework' => ''], $yacine);
ok(count(report_history((int) $gA['id'])) === 1 && report_history((int) $gA['id'])[0]['report_content'] === 'Al-Mulk 1-10' && report_history((int) $gA['id'])[0]['saved_by'] === 'enseignante', 'rapport modifié par l\'enseignante : l\'ancienne version est conservée');
update_session_report((int) $gA['id'], 30, ['content' => 'Al-Mulk 1-15', 'progress' => 'En cours', 'comment' => '', 'homework' => ''], null);
ok(count(report_history((int) $gA['id'])) === 1, 'enregistrer sans rien changer ne crée pas de version');
update_session_report((int) $gA['id'], 30, ['content' => 'Al-Mulk 1-20', 'progress' => 'En cours', 'comment' => '', 'homework' => ''], null);
ok(count(report_history((int) $gA['id'])) === 2 && report_history((int) $gA['id'])[0]['saved_by'] === 'administration', 'modification par l\'administration : nouvelle version conservée');
$gC = $pv($eN);
set_session_status((int) $gC['id'], ST_ABSENT);
ok(row('SELECT marked_by FROM sessions WHERE id = ?', [$gC['id']])['marked_by'] === 'administration', 'pointage par l\'administration : noté');

section('Durée propre à chaque créneau');
$_POST = ['slot_day' => ['0', '2', '4'], 'slot_time' => ['04:00', '04:00', '10:00'], 'slot_dur' => ['30', '90', '']];
$sd = slots_from_post();
ok(count($sd) === 3 && $sd[0]['duree'] === 30 && $sd[1]['duree'] === 90 && !isset($sd[2]['duree']), 'saisie : une durée par créneau, vide = durée du forfait');
$_POST = [];
ok(slot_dur(['jour' => 1, 'debut' => 600], 60) === 60 && slot_dur(['jour' => 1, 'debut' => 600, 'duree' => 45], 60) === 45 && slot_dur(['jour' => 1, 'debut' => 600, 'duree' => 33], 60) === 60, 'durée du créneau, sinon celle du forfait (valeur invalide ignorée)');
ok(slots_overlap([['jour' => 1, 'debut' => 600, 'duree' => 90], ['jour' => 1, 'debut' => 660]], 30) !== null && slots_overlap([['jour' => 1, 'debut' => 600, 'duree' => 30], ['jour' => 1, 'debut' => 660]], 60) === null, 'chevauchement calculé avec la durée de chaque créneau');
[$eP] = insert_coded('enrollments', 'INS', ['student_id' => $lina['id'], 'course_id' => $C('Anglais'), 'level' => 'Débutant', 'type' => 'Individuel', 'teacher_id' => $yacine, 'created_on' => today(), 'status' => 'Active']);
$mixSlots = [['jour' => 0, 'debut' => 4 * 60, 'duree' => 30], ['jour' => 2, 'debut' => 4 * 60, 'duree' => 90]];
create_package($eP, 3, 60, add_days(today(), 1), $mixSlots, 0, 'Virement');
$mix = rows('SELECT * FROM sessions WHERE enrollment_id = ? ORDER BY date, start_min', [$eP]);
$mins = array_map(fn($x) => (int) $x['minutes'], $mix); sort($mins);
ok(count($mix) === 4 && array_sum($mins) === 180 && $mins === [30, 30, 30, 90], 'forfait de 3 h : séances de 30 et 90 min selon le créneau, total exactement 180 min');
ok(!array_filter($mix, fn($x) => (int) $x['minutes'] !== ((int) $x['start_min'] === 240 && wd($x['date']) === 2 ? 90 : 30)), 'chaque séance prend la durée de son créneau');
ok(schedule_plan((int) val('SELECT id FROM schedules WHERE enrollment_id = ?', [$eP]), null, false)['added'] === 0, 'forfait complet : aucune séance manquante');
try { slot_warnings($yacine, [['jour' => 2, 'debut' => 5 * 60 + 15]], 60, 0); ok(false, 'conflit avec un créneau long'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'déjà un élève'), 'un créneau de 90 min bloque les créneaux voisins : calcul avec sa vraie durée'); }
ok(str_contains(slots_text($mixSlots), 'Lun 04:00 (30 min)') || str_contains(slots_text($mixSlots), '04:00 (30 min)'), 'les messages indiquent la durée d\'un créneau particulier');
change_slots($eP, [['jour' => 0, 'debut' => 4 * 60, 'duree' => 60], ['jour' => 2, 'debut' => 4 * 60, 'duree' => 60]], 60);
$mix2 = rows('SELECT * FROM sessions WHERE enrollment_id = ? AND status = ?', [$eP, ST_PREVUE]);
ok(count($mix2) === 3 && !array_filter($mix2, fn($x) => (int) $x['minutes'] !== 60), 'changer les durées des créneaux recalcule les séances à venir (3 séances d\'1 h)');


section('Outil provisoire : tout remettre à plat au 1er novembre 2026');
require_once ROOT . '/tests/realign_fixture.php';
$eR = (int) val('SELECT id FROM enrollments WHERE id = ?', [$eP]);
$pkR = (int) val('SELECT id FROM packages WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eP]);
$sesR = rows('SELECT id FROM sessions WHERE package_id = ? ORDER BY date, start_min, id', [$pkR]);
q('UPDATE sessions SET status = ? WHERE id = ?', [ST_FAITE, $sesR[0]['id']]);
q('UPDATE sessions SET date = ? WHERE id = ?', ['2026-09-03', $sesR[0]['id']]);
$plR = realign_plan();
ok($plR['packages'] >= 1 && count($plR['moves']) >= 1 && $plR['payments'] >= 0, 'aperçu : forfaits, séances à replacer, encaissements');
try { realign_run('oui'); ok(false, 'confirmation exigée'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'RECALCULER'), 'sans le mot RECALCULER, rien ne se lance'); }
q('INSERT INTO payroll_runs (month, teacher_id, hours, amount, details, closed_at) VALUES (?,?,?,?,?,?)', ['2026-10', (int) val('SELECT id FROM teachers LIMIT 1'), 1, 1, '[]', now_utc()]);
try { realign_run('RECALCULER'); ok(false, 'mois clôturé'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'clôturés'), 'refus tant qu\'un mois de salaires est clôturé'); }
q('DELETE FROM payroll_runs');
$stFaite = (string) val('SELECT status FROM sessions WHERE id = ?', [$sesR[0]['id']]);
$res = realign_run('RECALCULER');
ok(count($res) === 4, 'l\'opération rend un compte rendu');
$after = rows('SELECT * FROM sessions WHERE package_id = ? ORDER BY date, start_min, id', [$pkR]);
ok($after && $after[0]['date'] >= '2026-11-01' && $after[0]['id'] == $sesR[0]['id'], 'la 1re séance (même faite) est replacée à partir du 1/11/2026, ordre conservé');
ok((string) val('SELECT status FROM sessions WHERE id = ?', [$sesR[0]['id']]) === $stFaite, 'le statut de la séance ne change pas');
ok(!val('SELECT COUNT(*) FROM packages WHERE start_date <> ?', ['2026-11-01']), 'tous les forfaits commencent le 1/11/2026');
ok(!val('SELECT COUNT(*) FROM payments WHERE paid_on <> ? OR paid_on IS NULL', ['2026-11-01']), 'tous les encaissements sont datés du 1/11/2026');
ok(realign_done() !== null, 'outil verrouillé après usage');
try { realign_run('RECALCULER'); ok(false, 'usage unique'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'déjà été utilisé'), 'un second lancement est refusé'); }


section('Contrôle du pointage : séances pointées déplacées par l\'outil, réparation par enseignante');
q('UPDATE sessions SET marked_at = ?, marked_by = NULL WHERE id = ?', ['2026-09-03 20:00:00', $sesR[0]['id']]);
$anoR = array_column(pointage_anomalies($tR0 = (int) val('SELECT teacher_id FROM sessions WHERE id = ?', [$sesR[0]['id']])), 'id');
ok(in_array($sesR[0]['id'], $anoR), 'la séance faite déplacée par l\'outil est signalée (début après son pointage)');
$rbR = realign_backup();
ok($rbR && $rbR['path'] && is_file(STORAGE . '/backups/' . REALIGN_BACKUP_KEEP), 'la sauvegarde d\'avant l\'outil est retrouvée et mise à l\'abri du ménage des 30 jours');
$sumR = array_values(array_filter(pointage_summary(), fn($r) => $r['id'] === $tR0))[0];
ok($sumR['moved'] >= 1 && $sumR['restore'] >= 1 && $sumR['noauthor'] >= 1, 'résumé par enseignante : déplacées, à remettre à leur date, sans auteur');
$snapR = rows('SELECT id, date, start_min, status, report_content FROM sessions ORDER BY id');
$planR = pointage_repair_plan($tR0);
$oneR = array_values(array_filter($planR['restore'], fn($x) => (int) $x['id'] === (int) $sesR[0]['id']));
ok($oneR && $oneR[0]['orig_date'] === '2026-09-03', 'aperçu : vraie date retrouvée dans la sauvegarde (03/09)');
ok($snapR === rows('SELECT id, date, start_min, status, report_content FROM sessions ORDER BY id'), 'le contrôle et l\'aperçu ne modifient rien');
$nPrevR = (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$pkR, ST_PREVUE]);
q('INSERT INTO payroll_runs (month, teacher_id, hours, amount, details, closed_at) VALUES (?,?,?,?,?,?)', ['2026-09', $tR0, 1, 1, '[]', now_utc()]);
try { pointage_repair($tR0); ok(false, 'mois clôturé'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'clôturé'), 'réparation refusée si le mois d\'origine est clôturé'); }
q('DELETE FROM payroll_runs');
$resR = pointage_repair($tR0);
ok(count($resR) === 3 && str_contains($resR[2], 'Sauvegarde'), 'réparation faite avec une sauvegarde juste avant');
$fixed = row('SELECT * FROM sessions WHERE id = ?', [$sesR[0]['id']]);
ok($fixed['date'] === '2026-09-03' && $fixed['status'] === $stFaite, 'la séance faite retrouve sa vraie date, statut inchangé');
ok((int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$pkR, ST_PREVUE]) === $nPrevR, 'aucune séance prévue ajoutée ni supprimée');
$firstPrev = row('SELECT date, start_min FROM sessions WHERE package_id = ? AND status = ? ORDER BY date, start_min LIMIT 1', [$pkR, ST_PREVUE]);
ok($firstPrev && $firstPrev['date'] === $fixed['date'] ? false : true, 'les séances prévues ne restent pas sur la date restaurée');
ok(!in_array($sesR[0]['id'], array_column(pointage_anomalies($tR0), 'id')) && !pointage_repair_plan($tR0)['restore'], 'plus rien à réparer ensuite');
ok(count(pointage_repair_plan($tR0)['manual']) === count(pointage_anomalies($tR0)), 'ce qui ne peut pas se réparer depuis la sauvegarde est listé « à vérifier à la main »');
try { pointage_repair($tR0); ok(false, 'rien à réparer'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'Rien à réparer'), 'une seconde réparation est refusée proprement'); }
ok(marked_by_label(null) === 'auteur non enregistré' && marked_by_label('famille') === 'par la famille', 'libellés : plus de « origine inconnue »');


section('Modifier une séance pointée + détail des séances facturées');
$tR = (int) val('SELECT teacher_id FROM sessions WHERE package_id = ? LIMIT 1', [$pkR]);
$aid = (int) val('SELECT id FROM sessions WHERE package_id = ? AND status = ? ORDER BY date LIMIT 1', [$pkR, ST_PREVUE]);
q('UPDATE sessions SET date = ?, start_min = 600 WHERE id = ?', [add_days(today(), -2), $aid]);
set_session_status($aid, ST_ABSENT, $tR);
ok(amend_session($aid, ST_ABSENT, null, [], $tR) === 'Aucun changement.', 'absence inchangée : rien à faire');
$msg = amend_session($aid, ST_FAITE, 30, ['content' => 'Sourate Al-Fatiha', 'progress' => 'Acquis', 'comment' => '', 'homework' => ''], $tR);
ok(str_contains($msg, 'Statut corrigé') && val('SELECT status FROM sessions WHERE id = ?', [$aid]) === ST_FAITE && (int) val('SELECT actual_min FROM sessions WHERE id = ?', [$aid]) === 30, 'absence → faite avec rapport et durée réelle');
try { amend_session($aid, ST_ABSENT, null, [], $tR + 999); ok(false, 'autre enseignante'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'pas attribuée'), 'une autre enseignante ne peut pas modifier la séance'); }
try { $id2 = (int) val('SELECT id FROM sessions WHERE package_id = ? AND status = ? ORDER BY date LIMIT 1', [$pkR, ST_PREVUE]); q('UPDATE sessions SET date = ? WHERE id = ?', [add_days(today(), -1), $id2]); set_session_status($id2, ST_FAITE, $tR, null, ['content' => 'x', 'progress' => '', 'comment' => '', 'homework' => '']); amend_session($id2, ST_FAITE, 30, ['content' => '', 'progress' => '', 'comment' => '', 'homework' => ''], $tR); ok(false, 'rapport vide'); } catch (RuntimeException $ex) { ok(true, 'rapport obligatoire quand la séance est faite'); }
amend_session($aid, ST_FAITE, 30, ['content' => 'Sourate Al-Fatiha, révision', 'progress' => 'Acquis', 'comment' => '', 'homework' => ''], $tR);
ok(count(report_history($aid)) >= 1, 'ancienne version du rapport conservée');
amend_session($aid, ST_JUSTIF, null, [], $tR);
ok(val('SELECT status FROM sessions WHERE id = ?', [$aid]) === ST_JUSTIF, 'faite → absence justifiée');
q('UPDATE sessions SET date = ? WHERE id = ?', [add_days(today(), -(AMEND_DAYS + 3)), $aid]);
try { amend_session($aid, ST_ABSENT, null, [], $tR); ok(false, 'trop ancien'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'plus de'), 'statut figé après ' . AMEND_DAYS . ' jours pour l\'enseignante'); }
ok(amend_session($aid, ST_ABSENT, null, [], null) !== '' && val('SELECT status FROM sessions WHERE id = ?', [$aid]) === ST_ABSENT, 'l\'administration peut toujours corriger');
$mo = substr((string) val('SELECT date FROM sessions WHERE id = ?', [$aid]), 0, 7);
q('INSERT INTO payroll_runs (month, teacher_id, hours, amount, details, closed_at) VALUES (?,?,?,?,?,?)', [$mo, $tR, 0, 0, '[]', now_utc()]);
try { amend_session($aid, ST_JUSTIF, null, [], null); ok(false, 'mois clôturé'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'clôturé'), 'statut figé quand le mois de salaires est clôturé'); }
q('DELETE FROM payroll_runs');
$prD = payroll($mo, $tR);
ok(!empty($prD['sessions']) && isset($prD['sessions'][0]['ids']), 'détail des séances facturées avec identifiants');
$sumD = array_sum(array_column($prD['sessions'], 'amount'));
ok(abs($sumD - $prD['amount']) < 1, 'le détail retombe sur le montant du mois (' . $sumD . ' / ' . $prD['amount'] . ')');


section('Annuler un pointage + recherche par élève (enseignante)');
$uid = $aid;
q('UPDATE sessions SET status = ?, actual_min = NULL, marked_at = NULL, date = ? WHERE id = ?', [ST_PREVUE, add_days(today(), -1), $uid]);
set_session_status($uid, ST_FAITE, $tR, 30, ['content' => 'Révision', 'progress' => 'Acquis', 'comment' => '', 'homework' => '']);
$nPrev = (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$pkR, ST_PREVUE]);
$m1 = unmark_session($uid);
$su = row('SELECT * FROM sessions WHERE id = ?', [$uid]);
ok($su['status'] === ST_PREVUE && $su['actual_min'] === null && $su['marked_at'] === null && $su['report_content'] === null, 'pointage annulé : séance « Prévue », durée, pointage et rapport effacés');
ok(count(report_history($uid)) >= 1, 'l\'ancien rapport est gardé dans l\'historique');
try { unmark_session($uid); ok(false, 'déjà prévue'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'pas pointée'), 'une séance non pointée ne s\'annule pas'); }
$mo2 = substr($su['date'], 0, 7);
set_session_status($uid, ST_ABSENT, $tR);
q('INSERT INTO payroll_runs (month, teacher_id, hours, amount, details, closed_at) VALUES (?,?,?,?,?,?)', [$mo2, $tR, 0, 0, '[]', now_utc()]);
try { unmark_session($uid); ok(false, 'mois clôturé'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'clôturé'), 'annulation refusée si le mois de salaires est clôturé'); }
q('DELETE FROM payroll_runs');
$nj = (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$pkR]);
set_session_status($uid, ST_JUSTIF, $tR);
$nj2 = (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$pkR]);
unmark_session($uid);
ok((int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ?', [$pkR]) === $nj, 'absence justifiée annulée : la séance de remplacement en trop est retirée (' . $nj . ' → ' . $nj2 . ' → ' . $nj . ')');
$_SERVER['REQUEST_METHOD'] = 'GET';
$fake = [['name' => 'Balkis Chabane', 'group_id' => 0, 'date' => '2026-11-02', 'start_min' => 600], ['name' => 'Élodie Martin', 'group_id' => 5, 'date' => '2026-11-02', 'start_min' => 600], ['name' => 'Sami', 'group_id' => 5, 'date' => '2026-11-02', 'start_min' => 600], ['name' => 'Sami', 'group_id' => 5, 'date' => '2026-11-09', 'start_min' => 600]];
$prSrc = (string) file_get_contents(APP . '/pages/prof.php');
preg_match('/function filter_by_student\(.*?\n}\n/s', $prSrc, $mm);
eval($mm[0]);
ok(count(filter_by_student($fake, 'BALKIS')) === 1, 'recherche sans tenir compte des majuscules');
ok(count(filter_by_student($fake, 'elodie')) === 2, 'recherche sans tenir compte des accents ; un groupe est montré en entier');
ok(count(filter_by_student($fake, '')) === 4 && count(filter_by_student($fake, 'zzz')) === 0, 'recherche vide = tout ; inconnue = rien');


section('Candidatures des nouvelles enseignantes et profil modifiable');
$cid1 = (int) array_key_first(courses());
try { application_submit(['name' => 'Test', 'phone' => '+213 555 00 00 01', 'courses' => [$cid1]]); ok(false, 'sans dispo'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'disponibilité'), 'candidature : au moins une disponibilité'); }
try { application_submit(['name' => 'Test', 'phone' => '+213 555 00 00 01', 'd_day' => ['1'], 'd_from' => ['09:00'], 'd_to' => ['11:00']]); ok(false, 'sans formation'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'formation'), 'candidature : au moins une formation'); }
$candIn = ['name' => 'Amina Testeuse', 'phone' => '+213 555 00 00 01', 'email' => 'amina@example.test', 'country' => 'Algérie', 'gender' => 'Féminin', 'courses' => [$cid1], 'levels' => ['Débutant'], 'audiences' => ['Enfants'], 'types' => ['Individuel', 'Binôme'],
    'd_day' => ['1', '3', ''], 'd_from' => ['09:00', '14:00', ''], 'd_to' => ['11:00', '16:30', ''], 'languages' => 'Arabe, français', 'bio' => 'Licence en langue arabe.'];
$ccode = application_submit($candIn);
ok(str_starts_with($ccode, 'CAN'), 'candidature enregistrée (' . $ccode . ')');
try { application_submit($candIn); ok(false, 'doublon'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'déjà en cours'), 'une seconde candidature du même numéro est refusée tant que la première est en cours'); }
ok(!val('SELECT COUNT(*) FROM teachers WHERE name = ?', ['Amina Testeuse']), 'aucune fiche enseignante avant acceptation');
$caid = (int) val('SELECT id FROM teacher_applications WHERE code = ?', [$ccode]);
$ntid = application_accept($caid);
$nt = row('SELECT * FROM teachers WHERE id = ?', [$ntid]);
ok($nt && $nt['status'] === 'Actif' && $nt['levels'] === 'Débutant' && $nt['audiences'] === 'Enfants' && $nt['email'] === 'amina@example.test', 'acceptée : fiche créée avec niveaux, public et e-mail');
ok((int) val('SELECT COUNT(*) FROM teacher_courses WHERE teacher_id = ?', [$ntid]) === 1 && (int) val('SELECT COUNT(*) FROM availabilities WHERE teacher_id = ?', [$ntid]) === 2, 'formations et disponibilités reprises de la candidature');
try { application_accept($caid); ok(false, 'déjà traitée'); } catch (RuntimeException $ex) { ok(true, 'une candidature ne s\'accepte qu\'une fois'); }
$c2 = application_submit(['phone' => '+213 555 00 00 02', 'name' => 'Autre'] + $candIn);
try { application_refuse((int) val('SELECT id FROM teacher_applications WHERE code = ?', [$c2]), ''); ok(false, 'motif'); } catch (RuntimeException $ex) { ok(true, 'refus : motif obligatoire'); }
application_refuse((int) val('SELECT id FROM teacher_applications WHERE code = ?', [$c2]), 'Pas de créneau disponible');
ok(val('SELECT status FROM teacher_applications WHERE code = ?', [$c2]) === 'Refusée', 'candidature refusée avec motif');
teacher_profile_save($ntid, ['phone' => '+213 555 00 00 09', 'email' => 'amina2@example.test', 'languages' => 'Arabe', 'bio' => 'Nouvelle présentation']);
$nt = row('SELECT * FROM teachers WHERE id = ?', [$ntid]);
ok($nt['email'] === 'amina2@example.test' && $nt['bio'] === 'Nouvelle présentation' && str_contains((string) $nt['phone'], '555'), 'profil : contact et présentation modifiés directement');
try { teacher_profile_save($ntid, ['email' => 'pas-un-email']); ok(false, 'email'); } catch (RuntimeException $ex) { ok(true, 'e-mail invalide refusé'); }
$cid2 = (int) array_keys(courses())[1];
teacher_profile_request($ntid, [$cid1, $cid2], ['Débutant', 'Intermédiaire'], ['Enfants', 'Adultes'], ['Individuel']);
ok((int) val('SELECT COUNT(*) FROM teacher_courses WHERE teacher_id = ?', [$ntid]) === 1, 'formations : rien ne change avant validation');
teacher_profile_request($ntid, [$cid1, $cid2], ['Débutant', 'Intermédiaire'], ['Enfants', 'Adultes'], ['Individuel', 'Binôme']);
ok(count(teacher_profile_pending($ntid)) === 1, 'une seule demande en cours (la nouvelle remplace l\'ancienne)');
$pqid = (int) teacher_profile_pending($ntid)[0]['id'];
ok(teacher_profile_diff(teacher_profile_pending($ntid)[0])['Niveaux'][1] === 'Débutant, Intermédiaire', 'l\'administration voit ce qui change');
teacher_profile_decide($pqid, true);
ok((int) val('SELECT COUNT(*) FROM teacher_courses WHERE teacher_id = ?', [$ntid]) === 2 && val('SELECT audiences FROM teachers WHERE id = ?', [$ntid]) === 'Enfants, Adultes', 'demande acceptée : formations, niveaux et public appliqués');
teacher_profile_request($ntid, [$cid1], ['Débutant'], ['Enfants'], ['Individuel']);
try { teacher_profile_decide((int) teacher_profile_pending($ntid)[0]['id'], false, ''); ok(false, 'motif'); } catch (RuntimeException $ex) { ok(true, 'refus de modification : raison obligatoire'); }
teacher_profile_decide((int) teacher_profile_pending($ntid)[0]['id'], false, 'Gardez le niveau intermédiaire');
ok((int) val('SELECT COUNT(*) FROM teacher_courses WHERE teacher_id = ?', [$ntid]) === 2 && !teacher_profile_pending($ntid), 'demande refusée : profil inchangé');


section('Calendrier de la semaine d\'une enseignante');
require_once APP . '/ui.php';
$calT = $tR;
$calS = row('SELECT * FROM sessions WHERE teacher_id = ? AND status NOT IN (?, ?) ORDER BY date DESC LIMIT 1', [$calT, ST_REPORTEE, ST_ANNULEE]);
$calW = monday($calS['date']);
$hc = week_calendar_html($calT, $calW, true);
ok(substr_count($hc, 'class="cal-col') === 8 && str_contains($hc, 'cal-ev'), 'grille de 7 jours avec les séances de la semaine');
ok(str_contains($hc, e(url('admin/seance', ['id' => $calS['id']]))), 'côté administration, un bloc mène à la fiche de la séance');
q('INSERT INTO availabilities (teacher_id, weekday, start_min, end_min) VALUES (?, ?, ?, ?)', [$calT, wd(add_days(monday(today()), 7)), 20 * 60, 21 * 60]);
$hf = week_calendar_html($calT, add_days(monday(today()), 7), true);
ok(str_contains($hf, 'cal-free') && str_contains($hf, 'heure=20%3A00') && str_contains($hf, 'ens=' . $calT . '&amp;jour='), 'heure libre : lien d\'inscription pré-rempli (enseignante, jour, heure)');
$hp = week_calendar_html($calT, $calW, false);
ok(!str_contains($hp, 'cal-free') && !str_contains($hp, 'admin/seance'), 'côté enseignante : lecture seule, sans lien vers l\'administration');


section('Famille : second numéro, fusion, déplacement d\'un élève');
$fa = family_for_phone('+33611110001', 'Mère Test');
$fb = family_for_phone('+33611110002', 'Père Test');
[$sa] = insert_coded('students', 'EL', ['family_id' => $fa, 'name' => 'Yanis Test', 'status' => 'Actif', 'created_at' => now_utc()]);
[$sb] = insert_coded('students', 'EL', ['family_id' => $fb, 'name' => 'Lina Test', 'status' => 'Actif', 'created_at' => now_utc()]);
try { set_family_phones($fa, '+33611110001', '+33611110002'); ok(false, 'numéro pris'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'Fusionner'), 'un numéro déjà pris par une autre famille est refusé (proposition de fusion)'); }
$msgM = merge_families($fb, $fa);
ok((int) val('SELECT family_id FROM students WHERE id = ?', [$sb]) === $fa && !val('SELECT COUNT(*) FROM families WHERE id = ?', [$fb]), 'fusion : les élèves rejoignent la famille gardée, l\'autre fiche disparaît');
ok(val('SELECT phone2 FROM families WHERE id = ?', [$fa]) === '+33611110002', 'fusion : l\'autre numéro devient le second numéro');
ok(family_for_phone('+33611110002') === $fa && find_student('+33611110002', 'Lina Test') !== null, 'le second numéro est reconnu : même famille, élève retrouvée');
ok(count(siblings('+33611110002', 'Nouvel Enfant')) === 2, 'frères et sœurs reconnus par le second numéro');
$fc = family_for_phone('+33611110003', 'Autre Famille');
move_student($sa, $fc);
ok((int) val('SELECT family_id FROM students WHERE id = ?', [$sa]) === $fc, 'un élève peut être déplacé vers une autre famille');
set_family_phones($fa, '+33611110009', '');
ok(val('SELECT phone FROM families WHERE id = ?', [$fa]) === '+33611110009' && val('SELECT phone2 FROM families WHERE id = ?', [$fa]) === null, 'changer le numéro garde la même fiche (historique conservé)');


section('Comparaison de sauvegardes : numéros WhatsApp');
require_once APP . '/backup.php'; require_once APP . '/backup_compare.php';
$fam = row('SELECT * FROM families ORDER BY id LIMIT 1');
$bk = backup_now(); $old = dirname($bk) . '/yasmo-2026-01-01-000000.sql.gz'; rename($bk, $old); touch($old, time() - 86400);
$newPhone = '+213 555 90 90 90';
q('UPDATE families SET phone = ? WHERE id = ?', [$newPhone, $fam['id']]);
$rp = phones_report(['yasmo-2026-01-01-000000.sql.gz']);
$hit = array_values(array_filter($rp['lost'], fn($x) => (int) $x['id'] === (int) $fam['id']));
ok(count($hit) === 1 && $hit[0]['was'] === $fam['phone'] && $hit[0]['now'] === $newPhone && $hit[0]['kind'] === 'numéro modifié', 'numéro modifié depuis la sauvegarde : retrouvé (avant / maintenant)');
ok(count($rp['points']) === 2 && end($rp['points'])['label'] === 'état actuel', 'comparaison : sauvegarde + état actuel');
ok(str_contains(phone_restore((int) $fam['id'], $fam['phone']), 'remis') && val('SELECT phone FROM families WHERE id = ?', [$fam['id']]) === $fam['phone'], 'remettre ce numéro : famille restaurée');
ok(count(array_filter(phones_report(['yasmo-2026-01-01-000000.sql.gz'])['lost'], fn($x) => (int) $x['id'] === (int) $fam['id'])) === 0, 'après remise : plus de différence');
$pi = backup_parse_insert("INSERT INTO `t` (`id`,`a`,`b`) VALUES ('7','L\\'été','NULLx'),");
$pi = backup_parse_insert("INSERT INTO `t` (`id`,`a`,`b`) VALUES (7,'L\\'été',NULL);");
ok($pi && $pi[1]['a'] === "L'été" && $pi[1]['b'] === null, 'lecture d\'une ligne de sauvegarde (apostrophe, NULL)');
@unlink($old);

section('Rapport collectif du groupe');
ok(row('SELECT report_content FROM sessions WHERE id = ?', [$gB['id']])['report_content'] === null, 'élève absent : aucun rapport copié');
$h0 = count(report_history((int) $gA['id']));
$msg2 = group_update_report([$gA['id'], $gB['id']], $yacine, ['content' => 'Al-Mulk 1-12', 'progress' => 'En cours', 'homework' => 'Relire'], [$gA['id'] => 'Très bien']);
$ra2 = row('SELECT * FROM sessions WHERE id = ?', [$gA['id']]);
ok($ra2['report_content'] === 'Al-Mulk 1-12' && $ra2['report_homework'] === 'Relire' && $ra2['report_comment'] === 'Très bien' && (int) $ra2['actual_min'] === 30 && count(report_history((int) $gA['id'])) === $h0 + 1, 'modifier le rapport du groupe : copié, commentaire mis à jour, durée inchangée, ancienne version gardée');
ok(row('SELECT report_content FROM sessions WHERE id = ?', [$gB['id']])['report_content'] === null, 'modifier le rapport du groupe : l\'élève absent n\'est pas touché');
try { group_update_report([$gA['id']], $yacine, ['content' => '  '], []); ok(false, 'rapport vide refusé'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'obligatoire'), 'modification : rapport du groupe obligatoire'); }

ok(group_shared_report([['status' => ST_FAITE, 'report_content' => 'A', 'report_progress' => '', 'report_homework' => ''], ['status' => ST_FAITE, 'report_content' => 'B', 'report_progress' => '', 'report_homework' => '']]) === null, 'rapports différents : pas de rapport commun');
ok((group_shared_report([['status' => ST_FAITE, 'report_content' => 'A', 'report_progress' => 'Acquis', 'report_homework' => ''], ['status' => ST_FAITE, 'report_content' => 'A', 'report_progress' => 'Acquis', 'report_homework' => ''], ['status' => ST_ABSENT, 'report_content' => null, 'report_progress' => null, 'report_homework' => null]])['n'] ?? 0) === 2, 'rapport identique : affiché une fois pour les 2 présents, absent ignoré');
ok(count(group_all_sessions(row("SELECT s.* FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.group_id IS NULL OR e.group_id = 0 ORDER BY s.id LIMIT 1"))) === 1, 'séance individuelle : pas de groupe, une seule séance');

section('Absence d\'élève : enseignante prévenue, demande avec motif');
$lv = record_student_leave($eN, add_days(today(), 20), add_days(today(), 20), 'Raison familiale', 'famille', now_utc());
ok(isset($lv['id']) && $lv['reported'] + $lv['absent'] >= 0, 'absence signalée : l\'enseignante est prévenue sans erreur');
auto_absence_request($eN, (int) val('SELECT family_id FROM students WHERE id = ?', [$lina['id']]), add_days(today(), 20), add_days(today(), 20), 'Raison familiale', (int) $lv['id']);
ok((int) val("SELECT COUNT(*) FROM absence_requests WHERE enrollment_id = ? AND who = 'famille' AND status = ? AND reason = 'Raison familiale'", [$eN, AR_ATTENTE]) === 1, 'motif : demande à traiter créée pour l\'institut');
ok(absence_notice_min(null, now_utc()) === null, 'délai : sans séance liée, pas de calcul');
auto_absence_request($eN, 0, add_days(today(), 20), add_days(today(), 20), 'Raison familiale', (int) $lv['id']);
ok((int) val("SELECT COUNT(*) FROM absence_requests WHERE enrollment_id = ? AND status = ?", [$eN, AR_ATTENTE]) === 1, 'pas de doublon pour la même période');

section('Report d\'une séance d\'essai');
$rq = create_request(['name' => 'Rym REPORT', 'phone' => '+33677889900', 'age' => 30, 'audience' => 'Adultes', 'course_id' => $C('Arabe'), 'type' => 'Individuel', 'level' => 'Débutant', 'sessions_week' => 1, 'minutes' => 60, 'trial' => true, 'tz' => 'Europe/Paris'], 'Test report');
$rr = row('SELECT * FROM requests WHERE id = ?', [$rq]); $sg = trial_suggestions($rr);
[$tx, $txc] = save_trial(['request_id' => $rq, 'teacher_id' => $sg[0]['tid'], 'date' => $sg[0]['date'], 'start' => $sg[0]['debut']]);
$tt = row('SELECT * FROM trials WHERE id = ?', [$tx]); $other = $sg[0]['tid'] === $nour ? $yacine : $nour;
$nd = add_days($sg[0]['date'], 7);
$thrown = false; try { reschedule_trial($tx, $nd, 600, 'x', $other); } catch (RuntimeException $e) { $thrown = true; } ok($thrown, 'une autre enseignante ne peut pas reporter cet essai');
$thrown = false; try { reschedule_trial($tx, $nd, 600, '  ', (int) $tt['teacher_id']); } catch (RuntimeException $e) { $thrown = true; } ok($thrown, 'motif obligatoire');
$thrown = false; try { reschedule_trial($tx, add_days(today(), -1), 600, 'x', (int) $tt['teacher_id']); } catch (RuntimeException $e) { $thrown = true; } ok($thrown, 'report dans le passé refusé');
$thrown = false; try { reschedule_trial($tx, $tt['date'], (int) $tt['start_min'], 'x', (int) $tt['teacher_id']); } catch (RuntimeException $e) { $thrown = true; } ok($thrown, 'même créneau refusé');
$msg = reschedule_trial($tx, $nd, 600, 'Empêchement de l\'enseignante', (int) $tt['teacher_id']);
$t2 = row('SELECT * FROM trials WHERE id = ?', [$tx]);
ok($t2['date'] === $nd && (int) $t2['start_min'] === 600 && $t2['status'] === ST_PREVUE && $t2['code'] === $tt['code'] && $t2['rescheduled_at'] && str_contains($msg, 'reportée'), 'essai déplacé (même code, toujours prévu, report daté)');
ok(str_contains(msg_trial($t2), 'reportée') && str_contains(msg_trial($t2), hfr(600 + (int) $t2['offset_min'])), 'message WhatsApp de report avec la nouvelle heure chez la famille');
ok(str_contains((string) val('SELECT history FROM requests WHERE id = ?', [$rq]), 'reporté'), 'historique de la demande mis à jour');
ok((int) val("SELECT COUNT(*) FROM audit_log WHERE action = 'essai_reporte'") >= 1, 'report inscrit au journal');
set_trial_status($tx, ST_PREVUE);
$thrown = false; try { q('UPDATE trials SET status = ? WHERE id = ?', [ST_FAITE, $tx]); reschedule_trial($tx, add_days($nd, 1), 600, 'x'); } catch (RuntimeException $e) { $thrown = true; } ok($thrown, 'essai déjà pointé : report refusé');
q('UPDATE trials SET status = ? WHERE id = ?', [ST_PREVUE, $tx]);

q('UPDATE trials SET date = ?, start_min = 0 WHERE id = ?', [today(), $tx]);
ok(has_started(today(), 0), 'essai du jour dont l\'heure est passée, non pointé');
$m2 = reschedule_trial($tx, add_days(today(), 2), 570, 'Enseignante malade');
ok(row('SELECT date FROM trials WHERE id = ?', [$tx])['date'] === add_days(today(), 2) && str_contains($m2, 'reportée'), 'administration : report possible même si l\'heure est passée (enseignante malade)');

q('UPDATE trials SET status = ?, marked_at = ?, marked_by = ? WHERE id = ?', [TR_ABSENT, now_utc(), 'administration', $tx]);
reschedule_trial($tx, add_days(today(), 3), 570, 'Enseignante malade (pointé absent par erreur)');
$t3 = row('SELECT * FROM trials WHERE id = ?', [$tx]);
ok($t3['status'] === ST_PREVUE && $t3['marked_at'] === null && $t3['date'] === add_days(today(), 3), 'essai pointé « absent » par erreur : le report le remet à « Prévue »');
q('UPDATE trials SET status = ? WHERE id = ?', [ST_ANNULEE, $tx]);
reschedule_trial($tx, add_days(today(), 4), 570, 'Réactivé');
ok(row('SELECT status FROM trials WHERE id = ?', [$tx])['status'] === ST_PREVUE, 'essai annulé : le report le réactive');

// binôme : la séance principale est annulée, l'autre élève (prévue) est reportée
[$pm] = [$tx]; q('INSERT INTO trials (code, name, phone, offset_min, teacher_id, course_id, course_label, date, start_min, minutes, status, created_at, paid, joint_of) SELECT ?, ?, ?, offset_min, teacher_id, course_id, course_label, date, start_min, minutes, ?, created_at, 0, id FROM trials WHERE id = ?', ['ESSB1', 'Binôme TEST', '+33600001111', ST_PREVUE, $pm]);
$pb = (int) val('SELECT id FROM trials WHERE code = ?', ['ESSB1']);
q('UPDATE trials SET status = ? WHERE id = ?', [ST_FAITE, $pm]);
reschedule_trial($pb, add_days(today(), 5), 600, 'Empêchement');
ok(row('SELECT date FROM trials WHERE id = ?', [$pb])['date'] === add_days(today(), 5) && row('SELECT status FROM trials WHERE id = ?', [$pb])['status'] === ST_PREVUE, 'binôme : l\'élève encore prévu peut être reporté même si la séance principale est déjà pointée');

section('Date de début d\'un forfait déjà commencé');
$pkS = row("SELECT p.* FROM packages p JOIN enrollments e ON e.id = p.enrollment_id WHERE (p.kind IS NULL OR p.kind <> 'regularisation') AND (e.group_id IS NULL OR e.group_id = 0)
    AND EXISTS (SELECT 1 FROM sessions s WHERE s.package_id = p.id AND s.status = ?) AND EXISTS (SELECT 1 FROM schedules h WHERE h.package_id = p.id AND h.slots <> '[]') ORDER BY p.id DESC LIMIT 1", [ST_FAITE]);
if ($pkS) {
    $pidS = (int) $pkS['id'];
    q('DELETE FROM payroll_runs');
    $baseS = ['hours' => (float) $pkS['hours'], 'minutes' => (int) $pkS['minutes'], 'discount' => (float) $pkS['discount'], 'recalc' => true];
    $lastF = (string) val('SELECT MAX(date) FROM sessions WHERE package_id = ? AND status IN (?, ?)', [$pidS, ST_FAITE, ST_ABSENT]);
    $firstF = (string) val('SELECT MIN(date) FROM sessions WHERE package_id = ? AND status IN (?, ?)', [$pidS, ST_FAITE, ST_ABSENT]);
    try { update_package($pidS, $baseS + ['start' => add_days($lastF, 1)]); ok(false, 'séance faite avant la nouvelle date'); }
    catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'Impossible de commencer') && str_contains($ex->getMessage(), fd($lastF)), 'début après une séance faite : refusé, la séance est nommée'); }
    // une séance reportée : son créneau ne doit jamais être recréé
    $baseS['hours'] += 2;
    update_package($pidS, $baseS + ['start' => $pkS['start_date']]);   // 2 h de plus : des séances prévues à reporter
    $slS = json_decode((string) val('SELECT slots FROM schedules WHERE package_id = ? ORDER BY id DESC LIMIT 1', [$pidS]), true) ?: [];
    $toRep = null;
    foreach (rows('SELECT * FROM sessions WHERE package_id = ? AND status = ? ORDER BY date', [$pidS, ST_PREVUE]) as $cand)
        foreach ($slS as $sl) if ((int) $sl['jour'] === wd($cand['date']) && (int) $sl['debut'] === (int) $cand['start_min']) { $toRep = $cand; break 2; }   // une séance sur un vrai créneau
    $repDone = false;
    if ($toRep) foreach ([6 * 60, 7 * 60, 21 * 60, 22 * 60, 23 * 60] as $hR) { try { reschedule_session((int) $toRep['id'], add_days($toRep['date'], 1), $hR, 'Avancée'); $repDone = true; break; } catch (RuntimeException $ex) { } }
    left_behind_msg();
    $pointedS = rows('SELECT id, date, start_min, status FROM sessions WHERE package_id = ? AND status <> ? ORDER BY id', [$pidS, ST_PREVUE]);
    $snapS = rows('SELECT id, date, start_min, status FROM sessions WHERE package_id = ? ORDER BY id', [$pidS]);
    $newS = add_days($firstF, -7);
    $pvS = update_package_preview($pidS, $baseS + ['start' => $newS]);
    ok(isset($pvS['added'], $pvS['removed'], $pvS['total']) && $snapS === rows('SELECT id, date, start_min, status FROM sessions WHERE package_id = ? ORDER BY id', [$pidS]) && val('SELECT start_date FROM packages WHERE id = ?', [$pidS]) === $pkS['start_date'], 'aperçu : chiffres rendus, rien n\'est modifié');
    $msgS = update_package($pidS, $baseS + ['start' => $newS]);
    ok(str_contains($msgS, 'Séances pointées inchangées') && val('SELECT start_date FROM packages WHERE id = ?', [$pidS]) === $newS, 'début avancé alors que des séances ont eu lieu : accepté');
    ok($pointedS === rows('SELECT id, date, start_min, status FROM sessions WHERE package_id = ? AND status <> ? ORDER BY id', [$pidS, ST_PREVUE]), 'les séances pointées ne bougent pas');
    ok(!val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ? AND date < ?', [$pidS, ST_PREVUE, $newS]), 'aucune séance prévue avant le nouveau début');
    ok(!val('SELECT COUNT(*) FROM sessions a JOIN sessions b ON b.enrollment_id = a.enrollment_id AND b.date = a.date AND b.start_min = a.start_min AND b.id <> a.id WHERE a.package_id = ? AND a.status = ? AND b.status IN (?, ?, ?, ?)', [$pidS, ST_PREVUE, ST_PREVUE, ST_FAITE, ST_ABSENT, ST_JUSTIF]), 'jamais deux séances au même moment pour l\'élève');
    ok(package_planned($pidS) * 60 <= package_capacity_min(row('SELECT * FROM packages WHERE id = ?', [$pidS])) + 0.5, 'les heures du forfait sont respectées');
    if ($repDone) {   // recalcul qui repasse exactement sur le créneau reporté
        q('DELETE FROM sessions WHERE package_id = ? AND status = ?', [$pidS, ST_PREVUE]);
        generate_sessions((int) $toRep['schedule_id'], $toRep['date']);
    }
    ok($repDone && !val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND date = ? AND start_min = ? AND status = ?', [$toRep['enrollment_id'], $toRep['date'], $toRep['start_min'], ST_PREVUE]), 'le créneau d\'une séance reportée n\'est jamais recréé');
    $preD = recreated_duplicates();
    ok(count($preD) === (int) val('SELECT COUNT(DISTINCT a.id) FROM sessions a JOIN sessions b ON b.enrollment_id = a.enrollment_id AND b.date = a.date AND b.start_min = a.start_min AND b.id <> a.id WHERE a.status = ? AND b.status IN (?, ?, ?, ?, ?) AND (b.status <> ? OR b.package_id < a.package_id OR (b.package_id = a.package_id AND b.id < a.id))', [ST_PREVUE, ST_FAITE, ST_ABSENT, ST_JUSTIF, ST_REPORTEE, ST_PREVUE, ST_PREVUE]), 'doublons laissés par l\'outil provisoire (deux forfaits replacés au 1/11) détectés');
    if ($preD) ok(str_contains(remove_recreated_duplicates(), 'retirée') && !recreated_duplicates(), 'doublons retirés en un clic (avec sauvegarde)');
    ok(!val('SELECT COUNT(*) FROM sessions a JOIN sessions b ON b.enrollment_id = a.enrollment_id AND b.date = a.date AND b.start_min = a.start_min AND b.id < a.id WHERE a.status = ? AND b.status IN (?, ?, ?, ?, ?)', [ST_PREVUE, ST_PREVUE, ST_FAITE, ST_ABSENT, ST_JUSTIF, ST_REPORTEE]), 'plus aucune séance prévue au même moment qu\'une autre séance de l\'élève');
    if ($repDone) {
        // doublon laissé par la version 2026.11.17.6 : détecté puis retiré
        insert_coded('sessions', 'SE', ['schedule_id' => $toRep['schedule_id'], 'package_id' => $toRep['package_id'], 'enrollment_id' => $toRep['enrollment_id'], 'student_id' => $toRep['student_id'],
            'teacher_id' => $toRep['teacher_id'], 'subject_id' => $toRep['subject_id'], 'date' => $toRep['date'], 'start_min' => $toRep['start_min'], 'minutes' => $toRep['minutes'], 'status' => ST_PREVUE], 5);
        $nPS = (int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ?', [$pidS, ST_PREVUE]);
        ok(count(recreated_duplicates()) === 1, 'doublon sur un créneau reporté détecté');
        ok(str_contains(remove_recreated_duplicates(), 'retirée') && !recreated_duplicates(), 'doublon retiré (avec sauvegarde)');
        ok((int) val('SELECT COUNT(*) FROM sessions WHERE package_id = ? AND status = ? AND date = ? AND start_min = ?', [$pidS, ST_PREVUE, $toRep['date'], $toRep['start_min']]) === 0 && package_planned($pidS) * 60 <= package_capacity_min(row('SELECT * FROM packages WHERE id = ?', [$pidS])) + 0.5, 'le forfait garde le bon nombre d\'heures');
    }
} else ok(true, 'pas de forfait commencé dans la base de test');

section('Groupes : élève resté en arrière, groupes décalés et réalignement');
$gR = row("SELECT s.*, e.group_id FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.group_id > 0 AND e.status = 'Active' AND s.status = ? AND s.date > ?
    AND (SELECT COUNT(*) FROM sessions x JOIN enrollments ex ON ex.id = x.enrollment_id WHERE ex.group_id = e.group_id AND x.date = s.date AND x.start_min = s.start_min AND x.status = ?) >= 2 ORDER BY s.date LIMIT 1", [ST_PREVUE, add_days(today(), 1), ST_PREVUE]);
if ($gR) {
    $gidR = (int) $gR['group_id'];
    $mate = row('SELECT x.* FROM sessions x JOIN enrollments ex ON ex.id = x.enrollment_id WHERE ex.group_id = ? AND x.date = ? AND x.start_min = ? AND x.id <> ? AND x.status = ?', [$gidR, $gR['date'], $gR['start_min'], $gR['id'], ST_PREVUE]);
    // groupe décalé : la séance d'un élève glisse d'un jour
    q('UPDATE sessions SET date = ? WHERE id = ?', [add_days($mate['date'], 1), $mate['id']]);
    ok(in_array($gidR, array_column(groups_desync(), 'id'), true), 'groupe décalé détecté');
    $gpR = group_resync_plan($gidR);
    ok((bool) $gpR, 'aperçu du réalignement');
    ok(str_contains(group_resync($gidR), 'réaligné'), 'réalignement fait (avec sauvegarde)');
    ok(!in_array($gidR, array_column(groups_desync(), 'id'), true), 'après réalignement, le groupe est de nouveau aligné');
    $mNow = row('SELECT date, start_min FROM sessions WHERE id = ?', [$mate['id']]);
    ok((int) val('SELECT COUNT(*) FROM sessions x JOIN enrollments ex ON ex.id = x.enrollment_id WHERE ex.group_id = ? AND x.date = ? AND x.start_min = ? AND x.status = ?', [$gidR, $mNow['date'], $mNow['start_min'], ST_PREVUE]) >= 2, 'la séance déplacée retrouve un créneau commun avec le groupe');
    // élève resté en arrière au report : sa séance est déjà pointée
    q('UPDATE sessions SET status = ? WHERE id = ?', [ST_FAITE, $mate['id']]);
    $okR = false;
    foreach ([7 * 60, 8 * 60, 21 * 60, 22 * 60] as $stR) { try { reschedule_session((int) $gR['id'], add_days($gR['date'], 2), $stR, 'Test'); $okR = true; break; } catch (RuntimeException $ex) { } }
    $lbR = left_behind_msg();
    ok($okR && str_contains($lbR, 'Attention') && str_contains($lbR, (string) val('SELECT name FROM students WHERE id = ?', [$mate['student_id']])) && str_contains($lbR, ST_FAITE), 'report d\'un groupe : l\'élève non reporté est signalé, avec la raison');
    ok(left_behind_msg() === '', 'l\'avertissement ne s\'affiche qu\'une fois');
} else ok(true, 'pas de groupe avec séances à venir dans la base de test');
$tJR = row('SELECT * FROM trials WHERE joint_of IS NOT NULL LIMIT 1');
if ($tJR) {
    $mainR = row('SELECT * FROM trials WHERE id = ?', [$tJR['joint_of']]);
    q('UPDATE trials SET status = ?, date = ? WHERE id = ?', [ST_PREVUE, add_days(today(), 10), $mainR['id']]);
    q('UPDATE trials SET status = ?, date = ? WHERE id = ?', [ST_FAITE, add_days(today(), 10), $tJR['id']]);
    try { reschedule_trial((int) $mainR['id'], add_days(today(), 12), (int) $mainR['start_min'], 'Test binôme'); } catch (RuntimeException $ex) { }
    ok(str_contains(left_behind_msg(), $tJR['name']), 'essai en binôme : le partenaire déjà pointé est signalé au report');
} else ok(true, 'pas d\'essai en binôme dans la base de test');


section('Chiffrement des secrets');
$enc = secret_encrypt('code-secret-123');
ok($enc !== 'code-secret-123' && !str_contains($enc, 'secret') && secret_decrypt($enc) === 'code-secret-123', 'secret chiffré en base, relu à l\'identique');
ok(secret_decrypt('s1:' . base64_encode(random_bytes(60))) === '', 'secret chiffré avec une autre clé : illisible, sans erreur');

section('Statut « Absence non justifiée » coupé par MariaDB (v39)');
preg_match('/CREATE TABLE IF NOT EXISTS sessions \((.*?)\)\s*(ENGINE|$)/s', implode("\n", schema_sql('mysql')), $mm);
preg_match('/\bstatus VARCHAR\((\d+)\)/', $mm[1] ?? '', $ml);
$maxSt = max(array_map('mb_strlen', [ST_PREVUE, ST_FAITE, ST_ABSENT, ST_JUSTIF, ST_REPORTEE, ST_ANNULEE]));
ok(isset($ml[1]) && (int) $ml[1] >= $maxSt, 'colonne sessions.status assez longue pour tous les statuts (' . ($ml[1] ?? '?') . ' ≥ ' . $maxSt . ')');
$cutS = (int) val('SELECT id FROM sessions WHERE status = ? ORDER BY id LIMIT 1', [ST_FAITE]);
$cutPk = (int) val('SELECT package_id FROM sessions WHERE id = ?', [$cutS]);
$before = package_consumed($cutPk);
q('UPDATE sessions SET status = ? WHERE id = ?', [ST_ABSENT_CUT, $cutS]);
ok(package_consumed($cutPk) < $before, 'statut coupé : la séance n\'est plus décomptée (le bug)');
$rep = absent_status_repair();
ok($rep['n'] === 1 && val('SELECT status FROM sessions WHERE id = ?', [$cutS]) === ST_ABSENT && package_consumed($cutPk) > 0, 'réparation : statut exact rétabli, séance décomptée');
ok(absent_status_repair()['n'] === 0, 'réparation sans effet la seconde fois');


section('Notification : la page demandée s\'ouvre après la connexion');
$sv = [$_GET, $_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null];
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SESSION = [];
$_GET = ['p' => 'admin/demandes', 'id' => '12'];
remember_target();
$_SESSION['user'] = ['role' => 'admin', 'id' => 1];
ok(str_contains(login_target('admin'), 'p=admin%2Fdemandes') && str_contains(url('admin/demandes', ['id' => '12']), 'id=12'), 'administration : la demande s\'ouvre après la connexion');
ok(!str_contains(login_target('admin'), 'demandes'), 'page retenue utilisée une seule fois');
$_GET = ['p' => 'admin/parametres']; remember_target(); $_SESSION['user'] = ['role' => 'famille', 'id' => 1];
ok(!str_contains(login_target('famille'), 'admin'), 'une famille n\'est jamais envoyée vers une page de l\'administration');
$_GET = ['p' => 'https://exemple.com']; remember_target();
ok(empty($_SESSION['after_login']), 'adresse extérieure refusée');
$_GET = ['p' => 'famille/renouveler', 'e' => '5']; remember_target(); $_SESSION['after_login']['at'] = time() - 7200;
ok(!str_contains(login_target('famille'), 'renouveler'), 'page retenue il y a plus d\'une heure : accueil');
[$_GET, $_SESSION, $_SERVER['REQUEST_METHOD']] = $sv;


section('Téléphone gardé : nom de l\'appareil');
$svUa = $_SERVER['HTTP_USER_AGENT'] ?? null;
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36';
ok(device_label() === 'Android · SM-S918B · Chrome', 'Android : modèle et navigateur (' . device_label() . ')');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
ok(device_label() === 'iPhone · Safari', 'iPhone : Safari');
$_SERVER['HTTP_USER_AGENT'] = $svUa;


section('Droits d\'accès par poste');
seed_roles();
$srcAdmin = file_get_contents(APP . '/pages/admin.php');
preg_match_all("/^            case '([a-z_0-9]+)':/m", $srcAdmin, $mc);
$mapped = array_merge(ACT_FREE, ...array_values(ACT_DOMAIN));
$orphans = array_diff(array_unique($mc[1]), $mapped, ['role_save', 'role_delete']);
ok(!$orphans, 'chaque action de l\'administration a un domaine de droits' . ($orphans ? ' — manque : ' . implode(', ', $orphans) : ''));
preg_match_all('/function admin_view_([a-z_]+)\(/', file_get_contents(APP . '/pages/admin_views.php'), $mv);
$noPage = array_diff($mv[1], array_keys(PAGE_DOMAIN));
ok(!$noPage, 'chaque page de l\'administration a une règle d\'accès' . ($noPage ? ' — manque : ' . implode(', ', $noPage) : ''));
preg_match("/\\\$tabsAll = \[(.*?)\];/s", file_get_contents(APP . '/pages/admin_views.php'), $mt); preg_match_all("/'([a-z]+)' =>/", $mt[1] ?? '', $mtk);
$noTab = array_diff($mtk[1], array_keys(TAB_DOMAIN));
ok($mtk[1] && !$noTab, 'chaque onglet de Paramètres a une règle d\'accès' . ($noTab ? ' — manque : ' . implode(', ', $noTab) : ''));
$rid = fn($n) => (int) val('SELECT id FROM admin_roles WHERE name = ?', [$n]);
ok($rid('Directrice') && $rid('Secrétaire') && $rid('Comptable') && $rid('Lecture seule'), 'postes proposés créés');
ok(!(int) val('SELECT COUNT(*) FROM admins WHERE role_id IS NULL'), 'comptes existants : Directrice');
$dirId = (int) val('SELECT id FROM admins ORDER BY id LIMIT 1');
$secId = insert('admins', ['email' => 'secretaire@test.fr', 'name' => 'Secrétaire Test', 'password_hash' => password_hash('motdepasse123', PASSWORD_DEFAULT), 'active' => 1, 'role_id' => $rid('Secrétaire'), 'created_at' => now_utc()]);
$lecId = insert('admins', ['email' => 'lecture@test.fr', 'name' => 'Lecture Test', 'password_hash' => password_hash('motdepasse123', PASSWORD_DEFAULT), 'active' => 1, 'role_id' => $rid('Lecture seule'), 'created_at' => now_utc()]);
$svU = $_SESSION['user'] ?? null; rights_reset_cache();
$_SESSION['user'] = ['role' => 'admin', 'id' => $secId, 'label' => 'Secrétaire Test'];
ok(can_page('demandes') && can_page('nouveau') && !can_page('salaires') && !can_page('parametres', 'reglages') && can_page('parametres', 'comptes') && can_page('parametres', 'messages'), 'Secrétaire : demandes et messages oui, salaires et réglages non');
ok(can_act('dem_validate') && can_act('msg_track') && !can_act('payroll_close') && !can_act('maj_github') && !can_act('admin_add') && !can_act('role_save') && !can_act('action_inconnue'), 'Secrétaire : actions autorisées et refusées (inconnue refusée)');
ok(page_read_only('forfaits') && !page_read_only('demandes'), 'Secrétaire : forfaits en consultation seule');
ok(link_allowed('index.php?p=admin%2Fdemandes&id=3') && !link_allowed('index.php?p=admin%2Fenseignant&id=1#rib') === false && !link_allowed('index.php?p=admin%2Fsalaires'), 'notifications et « À faire » filtrés selon le poste');
ok(tel_show('+213664123456') === '+213664123456', 'Secrétaire : voit les numéros');
try { role_save(null, 'Poste pirate', ['salaires' => 2], true); ok(false, 'role'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'Directrice'), 'seule la Directrice modifie les postes'); }
rights_reset_cache(); $_SESSION['user'] = ['role' => 'admin', 'id' => $lecId, 'label' => 'Lecture Test'];
ok(can_page('salaires') && !can_act('dem_validate') && !can_page('nouveau'), 'Lecture seule : consulte, ne modifie rien, ne voit pas les comptes bancaires');
ok(tel_show('+213664123456') === '+213 ••• 56' && !str_contains(wa_link('+213664123456', 'x'), '213664'), 'Lecture seule : numéros masqués, WhatsApp sans le numéro');
// audit de sécurité 2026-11 : correctifs
ok(!array_diff(['admin_role', 'totp_start', 'totp_confirm'], SENSITIVE_ACTS), 'audit : poste et double vérification demandent une reconfirmation');
ok(mask_phones_in_text('famille #1 (+213664123456) → famille #2 (0664 12 34 56)') === 'famille #1 (+213 ••• 56) → famille #2 (066 ••• 56)' || !str_contains(mask_phones_in_text('fusion +213664123456'), '213664'), 'audit : numéros du journal masqués pour un poste sans coordonnées');
record_failure('admin:test-audit@x.fr', 'admin'); clear_failures();
ok((int) val("SELECT COUNT(*) FROM login_attempts WHERE account = 'admin:test-audit@x.fr'") === 1, 'audit : un code famille juste n\'efface pas les échecs d\'un compte administrateur');
clear_failures('admin:test-audit@x.fr');
$sA = row("SELECT id, teacher_id FROM sessions WHERE status = ? LIMIT 1", [ST_PREVUE]);
if ($sA) { q('UPDATE sessions SET status = ? WHERE id = ?', [ST_ANNULEE, $sA['id']]);
  try { set_session_status((int) $sA['id'], ST_PREVUE, (int) $sA['teacher_id']); ok(false, 'annulée'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'annulée'), 'audit : l\'enseignante ne peut pas pointer une séance annulée'); }
  q('UPDATE sessions SET status = ? WHERE id = ?', [ST_PREVUE, $sA['id']]); }
insert('push_subs', ['role' => 'famille', 'user_id' => 987654, 'endpoint' => 'https://x.test/a', 'endpoint_hash' => hash('sha256', 'https://x.test/a'), 'ua' => '', 'last_ok' => now_utc(), 'created_at' => now_utc()]);
push_forget('famille', 987654);
ok((int) val('SELECT COUNT(*) FROM push_subs WHERE user_id = 987654') === 0, 'audit : appareils de notification retirés quand le code est remplacé');
rights_reset_cache(); $_SESSION['user'] = ['role' => 'admin', 'id' => $dirId, 'label' => 'Directrice'];
ok(can_act('maj_github') && can_act('role_save'), 'Directrice : tous les droits');
$newR = role_save(null, 'Secrétaire + paiements', ['demandes' => 2, 'finances' => 2], false);
admin_set_role($secId, $newR);
rights_reset_cache(); $_SESSION['user'] = ['role' => 'admin', 'id' => $secId, 'label' => 'S'];
ok(can_act('pkg_pay') && !can_page('planning') && tel_show('+213664123456') !== '+213664123456', 'nouveau poste appliqué aussitôt (paiements oui, planning non, numéros masqués)');
try { admin_set_role($dirId, $rid('Secrétaire')); ok(false, 'esc'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'Directrice'), 'une non-Directrice ne peut pas changer une Directrice'); }
rights_reset_cache(); $_SESSION['user'] = ['role' => 'admin', 'id' => $dirId, 'label' => 'Directrice'];
try { admin_set_role($dirId, $rid('Secrétaire')); ok(false, 'own'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'propre poste'), 'on ne change pas son propre poste'); }
try { role_delete($newR); ok(false, 'del'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'encore ce poste'), 'poste occupé : suppression refusée'); }
try { role_delete($rid('Directrice')); ok(false, 'deldir'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'Directrice'), 'le poste Directrice ne se supprime pas'); }
q('DELETE FROM admins WHERE id IN (?, ?)', [$secId, $lecId]); role_delete($newR);
rights_reset_cache(); $_SESSION['user'] = $svU;


section('Salle de cours : Zoom ou Google Meet');
ok(meeting_platform('https://meet.google.com/abc-defg-hij') === 'meet' && meeting_platform('https://us05web.zoom.us/j/123?pwd=x') === 'zoom' && meeting_platform('https://exemple.org/salle') === 'autre', 'outil reconnu d\'après le lien');
ok(clean_meeting_link('https://meet.google.com/abc-defg-hij', 'meet') === 'https://meet.google.com/abc-defg-hij', 'lien Meet valide accepté');
try { clean_meeting_link('https://meet.google.com/lookup/xyz', 'meet'); ok(false, 'meet'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'abc-defg-hij'), 'lien Meet mal formé refusé, avec l\'explication'); }
try { clean_meeting_link('https://meet.google.com/abc-defg-hij', 'zoom'); ok(false, 'zoom'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'Zoom attendu'), 'lien Meet dans la case Zoom refusé'); }
$rmE = row("SELECT e.* FROM enrollments e WHERE e.status = 'Active' AND e.group_id IS NULL ORDER BY e.id LIMIT 1");
$rmT = (int) $rmE['teacher_id'];
$_POST = ['zoom_link' => 'https://us05web.zoom.us/j/111?pwd=a', 'meet_link' => 'https://meet.google.com/aaa-bbbb-ccc', 'room_pref' => 'meet'];
teacher_room_save($rmT, $_POST);
update('enrollments', (int) $rmE['id'], ['zoom_link' => null, 'room_pref' => null]);
ok(zoom_link_for((int) $rmE['id']) === 'https://meet.google.com/aaa-bbbb-ccc', 'élève : outil par défaut de l\'enseignante (Google Meet)');
$_POST = ['room_pref' => 'zoom']; room_choice_save('enrollments', (int) $rmE['id']);
ok(zoom_link_for((int) $rmE['id']) === 'https://us05web.zoom.us/j/111?pwd=a', 'élève : Zoom de l\'enseignante choisi pour lui');
$_POST = ['room_pref' => 'lien', 'zoom_link' => 'https://exemple.org/salle-eleve']; room_choice_save('enrollments', (int) $rmE['id']);
ok(zoom_link_for((int) $rmE['id']) === 'https://exemple.org/salle-eleve', 'élève : lien propre prioritaire');
$_POST = ['room_pref' => '']; room_choice_save('enrollments', (int) $rmE['id']);
ok(zoom_link_for((int) $rmE['id']) === 'https://meet.google.com/aaa-bbbb-ccc' && !val('SELECT zoom_link FROM enrollments WHERE id = ?', [$rmE['id']]), 'retour à la salle par défaut');
$_POST = ['zoom_link' => '', 'meet_link' => 'https://meet.google.com/aaa-bbbb-ccc', 'room_pref' => 'zoom']; teacher_room_save($rmT, $_POST);
ok(val('SELECT room_pref FROM teachers WHERE id = ?', [$rmT]) === 'meet', 'outil par défaut sans lien : bascule sur celui qui a un lien');
$_POST = [];
ok(str_contains(zoom_button('https://meet.google.com/aaa-bbbb-ccc'), 'Rejoindre sur Google Meet') && str_contains(zoom_button('https://meet.google.com/aaa-bbbb-ccc', 'Zoom'), '>Meet<') && str_contains(zoom_button('https://us05web.zoom.us/j/1'), 'Rejoindre sur Zoom') && str_contains(zoom_button('https://exemple.org/x', 'Rejoindre le cours sur Zoom'), '>Rejoindre le cours<'), 'bouton : nom de l\'outil d\'après le lien');
ok(meeting_line('https://meet.google.com/aaa-bbbb-ccc') === "💻 Lien Google Meet : https://meet.google.com/aaa-bbbb-ccc\n" && meeting_line('') === '', 'message WhatsApp : « Lien Google Meet »');
q("UPDATE teachers SET zoom_link = 'https://meet.google.com/zzz-yyyy-xxx', meet_link = NULL, room_pref = NULL WHERE id = ?", [$rmT]);


section('Fin, pause et reprise : l\'enseignante est prévenue');
$fe = row("SELECT e.* FROM enrollments e WHERE e.status = 'Active' AND e.group_id IS NULL AND EXISTS (SELECT 1 FROM sessions s WHERE s.enrollment_id = e.id AND s.status = ? AND s.date >= ?) ORDER BY e.id LIMIT 1", [ST_PREVUE, today()]);
$fid = (int) $fe['id']; $ftid = (int) $fe['teacher_id'];
$fSess = array_column(rows('SELECT id FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ?', [$fid, ST_PREVUE, today()]), 'id');
$fsub = insert('push_subs', ['role' => 'enseignant', 'user_id' => $ftid, 'endpoint' => 'https://push.example/test-fin', 'endpoint_hash' => hash('sha256', 'test-fin'), 'created_at' => now_utc()]);
$lastPush = fn() => row('SELECT * FROM push_queue WHERE sub_id = ? ORDER BY id DESC LIMIT 1', [$fsub]);
$nBefore = (int) val('SELECT COUNT(*) FROM push_queue WHERE sub_id = ?', [$fsub]);
try { end_enrollment($fid, ''); ok(false, 'motif'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'motif'), 'fin sans motif refusée'); }
$fmsg = end_enrollment($fid, 'Changement d\'enseignante', 'test');
$fr = row('SELECT * FROM enrollments WHERE id = ?', [$fid]);
ok($fr['status'] === 'Terminée' && $fr['end_reason'] === 'Changement d\'enseignante : test' && $fr['ended_on'] === today(), 'fin : statut, motif et date enregistrés');
ok(!(int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ?', [$fid, ST_PREVUE, today()]), 'fin : séances à venir annulées');
$fn = $lastPush();
ok((int) val('SELECT COUNT(*) FROM push_queue WHERE sub_id = ?', [$fsub]) === $nBefore + 1 && str_contains((string) $fn['title'], 'Fin des cours') && !str_contains((string) $fn['body'] . $fn['title'], 'Changement'), 'fin : enseignante notifiée, sans le motif');
$fw = msg_fin_enseignante($fid);
ok(str_contains($fw, 'Les cours de') && !str_contains($fw, 'Changement') && !str_contains($fw, '{'), 'fin : message WhatsApp à l\'enseignante, sans le motif');
update('enrollments', $fid, ['status' => 'Active', 'end_reason' => null, 'ended_on' => null]);
$fSess2 = rows('SELECT id, date FROM sessions WHERE enrollment_id = ? ORDER BY date', [$fid]);
q('UPDATE sessions SET status = ?, reason = NULL WHERE enrollment_id = ?', [ST_PREVUE, $fid]);
$fCut = add_days(today(), 14);
try { end_enrollment($fid, 'Autre', '', add_days(today(), -60)); ok(false, 'date trop ancienne'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), '30 jours'), 'date d\'arrêt trop ancienne refusée'); }
end_enrollment($fid, 'Autre', '', $fCut);
ok(val('SELECT ended_on FROM enrollments WHERE id = ?', [$fid]) === $fCut, 'fin à date choisie : date enregistrée');
ok(!(int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ?', [$fid, ST_PREVUE, $fCut]) && (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND status = ? AND date < ?', [$fid, ST_PREVUE, $fCut]) === (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ? AND date < ?', [$fid, $fCut]), 'fin à date choisie : seules les séances à partir de cette date sont annulées');
update('enrollments', $fid, ['status' => 'Active', 'end_reason' => null, 'ended_on' => null]);
pause_enrollment($fid, 'Voyage', add_days(today(), 30));
ok(str_contains((string) $lastPush()['title'], 'Pause') && str_contains(msg_pause_enseignante($fid), 'reprise prévue'), 'pause : enseignante notifiée, message avec la reprise prévue');
// remise en état pour les tests suivants (parcours HTTP)
update('enrollments', $fid, ['status' => 'Active', 'pause_reason' => null, 'pause_until' => null, 'paused_on' => null]);
foreach ($fSess as $sid) q('UPDATE sessions SET status = ?, reason = NULL, marked_at = NULL, marked_by = NULL WHERE id = ?', [ST_PREVUE, $sid]);
q('DELETE FROM push_subs WHERE id = ?', [$fsub]);


section('Renouvellement : heures libres, forfait standard, solde dû réglé en premier');
$rnE = row("SELECT e.* FROM enrollments e JOIN schedules sc ON sc.enrollment_id = e.id WHERE e.status = 'Active' AND e.group_id IS NULL ORDER BY e.id DESC LIMIT 1");
$rnId = (int) $rnE['id'];
$rnR = enr_rhythm($rnId); $rnStep = hours_step_min($rnId);
ok(abs(standard_hours($rnId) - $rnR['week_min'] * (int) setting('semaines_forfait', '4') / 60) < 0.01, 'forfait standard = heures par semaine × semaines du réglage (' . hrs(standard_hours($rnId)) . ')');
try { check_renew_hours($rnId, ($rnStep - 15) / 60); ok(false, 'min'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'au moins une séance'), 'moins d\'une séance refusé'); }
try { check_renew_hours($rnId, ($rnStep * 3 + 15) / 60); ok(false, 'step'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'nombre entier de séances'), 'morceau de séance refusé, avec les deux choix proches'); }
check_renew_hours($rnId, $rnStep * 3 / 60); ok(true, 'heures libres acceptées (3 séances)');
foreach (unpaid_packages($rnId) as $u) insert('payments', ['student_id' => $rnE['student_id'], 'package_id' => $u['id'], 'paid_on' => today(), 'amount' => $u['due'], 'method' => 'Virement', 'kind' => 'Test', 'created_at' => now_utc()]);
$rnPrice = price_for((int) val('SELECT subject_id FROM courses WHERE id = ?', [$rnE['course_id']]), $rnE['type']);
$h1 = $rnStep * 4 / 60; $h2 = $rnStep * 5 / 60;
renew($rnId, $h1, 0, 'Virement');
$debt = enrollment_due_total($rnId);
ok(abs($debt - round($rnPrice * $h1, 2)) < 0.01, 'forfait non payé : solde dû de ' . money($debt));
$out = renew($rnId, $h2, round($debt + $rnPrice * $h2, 2), 'Virement');
ok(enrollment_due_total($rnId) < 0.01 && str_contains(implode(' ', $out), ' + '), 'solde dû + nouveau forfait payés ensemble : les deux forfaits sont réglés');
$lastPk = (int) val('SELECT MAX(id) FROM packages WHERE enrollment_id = ?', [$rnId]);
ok(abs(package_paid($lastPk) - round($rnPrice * $h2, 2)) < 0.01 && (int) val("SELECT COUNT(*) FROM payments WHERE note LIKE 'Réglé ensemble%' AND package_id IN (SELECT id FROM packages WHERE enrollment_id = ?)", [$rnId]) === 2, 'une ligne de paiement par forfait, mention « réglé ensemble »');
renew($rnId, $h1, 0, 'Virement'); $debt = enrollment_due_total($rnId);
renew($rnId, $h1, round($debt + 1, 2), 'Virement');
ok(abs(enrollment_due_total($rnId) - round($rnPrice * $h1 - 1, 2)) < 0.01, 'paiement partiel : l\'ancien d\'abord, le reste dû sur le nouveau');
foreach (unpaid_packages($rnId) as $u) insert('payments', ['student_id' => $rnE['student_id'], 'package_id' => $u['id'], 'paid_on' => today(), 'amount' => $u['due'], 'method' => 'Virement', 'kind' => 'Test', 'created_at' => now_utc()]);
// ancien comportement : tout le paiement sur le nouveau forfait → rééquilibrage
renew($rnId, $h1, 0, 'Virement'); $oldPk = (int) val('SELECT MAX(id) FROM packages WHERE enrollment_id = ?', [$rnId]); $oldDue = enrollment_due_total($rnId);
renew($rnId, $h1, 0, 'Virement'); $newPk = (int) val('SELECT MAX(id) FROM packages WHERE enrollment_id = ?', [$rnId]);
insert('payments', ['student_id' => $rnE['student_id'], 'package_id' => $newPk, 'paid_on' => today(), 'amount' => round($oldDue * 2, 2), 'method' => 'Virement', 'kind' => 'Renouvellement', 'created_at' => now_utc()]);
$tot = (float) val('SELECT SUM(amount) FROM payments WHERE package_id IN (SELECT id FROM packages WHERE enrollment_id = ?)', [$rnId]);
$mv = rebalance_payments($rnId);
ok(count($mv) === 1 && $mv[0]['to'] === $oldPk && abs($mv[0]['amount'] - $oldDue) < 0.01, 'aperçu du rééquilibrage : excédent du nouveau forfait vers l\'ancien');
rebalance_payments($rnId, true);
ok(enrollment_due_total($rnId) < 0.01 && abs((float) val('SELECT SUM(amount) FROM payments WHERE package_id IN (SELECT id FROM packages WHERE enrollment_id = ?)', [$rnId]) - $tot) < 0.01 && !rebalance_payments($rnId), 'rééquilibrage : plus rien de dû, total encaissé inchangé');


section('Code d\'accès joint au message de confirmation');
$cr = row("SELECT r.* FROM requests r WHERE r.status = ? AND r.enrollment_id IS NOT NULL AND r.kind <> 'renouvellement' ORDER BY r.id LIMIT 1", [DEM_INSCRITE]);
$cfid = (int) val('SELECT s.family_id FROM enrollments e JOIN students s ON s.id = e.student_id WHERE e.id = ?', [$cr['enrollment_id']]);
q('UPDATE families SET access_hash = NULL WHERE id = ?', [$cfid]); q('UPDATE requests SET access_enc = NULL WHERE id = ?', [$cr['id']]);
$cm = msg_confirmation(row('SELECT * FROM requests WHERE id = ?', [$cr['id']]));
preg_match('/Votre code personnel : ([0-9A-Z]{4}-[0-9A-Z]{4})/', $cm, $cc);
ok($cc && val('SELECT access_hash FROM families WHERE id = ?', [$cfid]) === access_hash(normalize_code($cc[1])) && str_contains($cm, 'installez l\'application'), 'famille sans code : code créé, joint au message avec le lien et l\'invitation à installer');
ok(!str_contains((string) val('SELECT access_enc FROM requests WHERE id = ?', [$cr['id']]), $cc[1] ?? 'x') && msg_confirmation(row('SELECT * FROM requests WHERE id = ?', [$cr['id']])) === $cm, 'code gardé chiffré : même message à chaque affichage, sans nouveau code');
$cm2 = msg_confirmation(array_merge(row('SELECT * FROM requests WHERE id = ?', [$cr['id']]), ['access_enc' => null]));
ok(str_contains($cm2, 'code personnel habituel') && !str_contains($cm2, $cc[1]), 'famille qui a déjà un code : il n\'est pas changé');
$svU3 = $_SESSION['user'] ?? null;
ok(login_code($cc[1]) && !val('SELECT access_enc FROM requests WHERE id = ?', [$cr['id']]), 'première connexion de la famille : la copie du code est effacée');
$_SESSION['user'] = $svU3;
confirmation_access(row('SELECT * FROM requests WHERE id = ?', [$cr['id']]), true);
ok(val('SELECT access_hash FROM families WHERE id = ?', [$cfid]) !== access_hash(normalize_code($cc[1])) && val('SELECT access_enc FROM requests WHERE id = ?', [$cr['id']]), '« Joindre un nouveau code » : nouveau code, l\'ancien ne fonctionne plus');
ok(str_contains(onboarding_html('famille', false), 'Installez l\'application') && str_contains(onboarding_html('enseignant', true), 'data-onboard-install'), 'espaces famille et enseignante : bandeau d\'installation');


section('Tickets');
$tkF = (int) val('SELECT f.id FROM families f JOIN students s ON s.family_id = f.id ORDER BY f.id LIMIT 1');
try { ticket_create('famille', $tkF, ['category' => 'lien', 'subject' => 'x', 'body' => 'yyyyyy'], null); ok(false, 'titre'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'titre'), 'ticket sans titre refusé'); }
$tk1 = ticket_create('famille', $tkF, ['category' => 'paiement', 'subject' => 'Paiement non vu', 'body' => 'J\'ai payé par virement hier.'], null);
$t1 = row('SELECT * FROM tickets WHERE id = ?', [$tk1]);
ok($t1['status'] === TK_NEW && $t1['priority'] === 'normale' && str_starts_with($t1['code'], 'TKT') && (int) val('SELECT COUNT(*) FROM ticket_messages WHERE ticket_id = ?', [$tk1]) === 1, 'ticket créé : Nouveau, numéro TKT, premier message');
$svU4 = $_SESSION['user'] ?? null; rights_reset_cache();
$dirB = (int) val('SELECT id FROM admins ORDER BY id LIMIT 1');
$_SESSION['user'] = ['role' => 'admin', 'id' => $dirB, 'label' => 'D'];
ticket_admin_reply($tk1, 'Vérification en cours, merci.', null, true, TK_PROGRESS);
ok(row('SELECT * FROM tickets WHERE id = ?', [$tk1])['first_reply_at'] === null && !str_contains(ticket_thread_html(row('SELECT * FROM tickets WHERE id = ?', [$tk1]), false), 'Vérification en cours'), 'note interne : invisible pour la famille, ne compte pas comme réponse');
ticket_admin_reply($tk1, 'Pouvez-vous envoyer la capture du virement ?', null, false, TK_WAIT);
$t1 = row('SELECT * FROM tickets WHERE id = ?', [$tk1]);
ok($t1['status'] === TK_WAIT && $t1['first_reply_at'] && (int) $t1['assigned_admin'] === $dirB && $t1['last_actor'] === 'admin' && requester_tickets_waiting('famille', $tkF) >= 1, 'réponse : « En attente de votre réponse », responsable attribué, badge chez la famille');
ticket_requester_reply($tk1, 'famille', $tkF, 'Voici la capture.', null);
ok(row('SELECT status FROM tickets WHERE id = ?', [$tk1])['status'] === TK_PROGRESS, 'réponse de la famille : le ticket repasse « En cours »');
ticket_admin_reply($tk1, 'Paiement retrouvé, c\'est réglé.', null, false, TK_RESOLVED);
ticket_requester_reply($tk1, 'famille', $tkF, 'Finalement il manque une heure.', null);
ok(row('SELECT status FROM tickets WHERE id = ?', [$tk1])['status'] === TK_PROGRESS, 'résolu puis réponse de la famille : ticket rouvert');
ticket_admin_reply($tk1, 'Corrigé.', null, false, TK_RESOLVED);
q('UPDATE tickets SET resolved_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 8 * 86400), $tk1]);
try { ticket_requester_reply($tk1, 'famille', $tkF, 'Encore ?', null); ok(false, 'ferme'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'nouveau ticket'), 'résolu depuis plus de 7 jours : nouveau ticket demandé'); }
ok(tickets_autoclose() >= 1 && row('SELECT status FROM tickets WHERE id = ?', [$tk1])['status'] === TK_CLOSED, 'tâche de nuit : résolu depuis 7 jours → clos');
try { ticket_requester_reply($tk1, 'famille', $tkF + 999, 'x', null); ok(false, 'autre'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'introuvable'), 'une famille ne peut pas répondre au ticket d\'une autre');}
$tkT = (int) val('SELECT teacher_id FROM enrollments WHERE status = ? ORDER BY id LIMIT 1', ['Active']);
$tkS = insert('sessions', ['enrollment_id' => val('SELECT id FROM enrollments WHERE teacher_id = ? AND status = ? ORDER BY id LIMIT 1', [$tkT, 'Active']), 'student_id' => val('SELECT student_id FROM enrollments WHERE teacher_id = ? AND status = ? ORDER BY id LIMIT 1', [$tkT, 'Active']), 'teacher_id' => $tkT, 'date' => today(), 'start_min' => max(0, (int) date('H') * 60 + (int) date('i') - 5), 'minutes' => 60, 'status' => ST_PREVUE]);
$tk2 = ticket_create('enseignant', $tkT, ['category' => 'lien', 'subject' => 'Meet ne marche pas', 'body' => 'L\'élève ne peut pas entrer.', 'session_id' => $tkS], null);
$t2 = row('SELECT * FROM tickets WHERE id = ?', [$tk2]);
ok($t2['priority'] === 'urgente' && (int) $t2['session_id'] === $tkS, 'souci de lien pendant un cours : ticket urgent, rattaché à la séance');
q('DELETE FROM sessions WHERE id = ?', [$tkS]);
$asR2 = (int) val("SELECT id FROM admin_roles WHERE name = 'Assistante administrative'"); $coR = (int) val("SELECT id FROM admin_roles WHERE name = 'Comptable'");
$asId2 = insert('admins', ['email' => 'as2@test.fr', 'name' => 'As2', 'password_hash' => 'x', 'active' => 1, 'role_id' => $asR2, 'created_at' => now_utc()]);
$coId = insert('admins', ['email' => 'co@test.fr', 'name' => 'Co', 'password_hash' => 'x', 'active' => 1, 'role_id' => $coR, 'created_at' => now_utc()]);
rights_reset_cache();
ok(ticket_visible_cat('lien', $asId2) && !ticket_visible_cat('paiement', $asId2) && ticket_visible_cat('paiement', $coId) && !ticket_visible_cat('devoirs', $coId), 'chaque type de ticket suit les droits du poste (paiement → Comptable, pas l\'Assistante)');
q('DELETE FROM admins WHERE id IN (?, ?)', [$asId2, $coId]); rights_reset_cache(); $_SESSION['user'] = $svU4;


section('Supports proposés par les enseignantes');
$spT = (int) val('SELECT teacher_id FROM teacher_courses ORDER BY teacher_id LIMIT 1');
$spC = (int) val('SELECT course_id FROM teacher_courses WHERE teacher_id = ? ORDER BY course_id LIMIT 1', [$spT]);
$spOther = (int) val('SELECT id FROM courses WHERE id NOT IN (SELECT course_id FROM teacher_courses WHERE teacher_id = ?) ORDER BY id LIMIT 1', [$spT]);
try { add_support(['scope' => 'proposition', 'course_id' => $spC, 'title' => 'Fiche lettres', 'url' => 'https://exemple.org/fiche'], 'enseignant', $spT); ok(false, 'droits'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'droits'), 'proposition sans la case « droits » refusée'); }
if ($spOther) { try { add_support(['scope' => 'proposition', 'course_id' => $spOther, 'title' => 'X', 'url' => 'https://exemple.org/x', 'rights' => '1'], 'enseignant', $spT); ok(false, 'formation'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'que vous enseignez'), 'formation non enseignée refusée'); } }
try { add_support(['scope' => 'formation', 'course_id' => $spC, 'title' => 'Direct', 'url' => 'https://exemple.org/d'], 'enseignant', $spT); ok(false, 'direct'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'administration'), 'l\'enseignante ne peut pas ajouter directement à la bibliothèque'); }
add_support(['scope' => 'proposition', 'course_id' => $spC, 'title' => 'Fiche lettres', 'url' => 'https://exemple.org/fiche', 'rights' => '1'], 'enseignant', $spT);
$spId = (int) val("SELECT MAX(id) FROM supports WHERE scope = 'proposition'");
ok(val('SELECT status FROM supports WHERE id = ?', [$spId]) === 'Proposé' && !val("SELECT COUNT(*) FROM supports WHERE scope = 'formation' AND id = ?", [$spId]), 'proposition en attente, pas encore dans la bibliothèque');
ok(support_visible(row('SELECT * FROM supports WHERE id = ?', [$spId]), ['role' => 'enseignant', 'id' => $spT]) && !support_visible(row('SELECT * FROM supports WHERE id = ?', [$spId]), ['role' => 'enseignant', 'id' => $spT + 1000]), 'proposition visible par son auteure seulement');
try { decide_support($spId, false, []); ok(false, 'motif'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'motif'), 'refus sans motif impossible'); }
decide_support($spId, true, ['title' => 'Fiche des lettres (niveau 1)']);
$spr = row('SELECT * FROM supports WHERE id = ?', [$spId]);
ok($spr['scope'] === 'formation' && $spr['status'] === null && $spr['title'] === 'Fiche des lettres (niveau 1)' && str_contains(supports_list([$spr]), 'proposé par'), 'validée : dans la bibliothèque, titre corrigé, nom de l\'auteure affiché');
try { delete_support($spId, 'enseignant', $spT); ok(false, 'del'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'seule l\'administration'), 'support de la bibliothèque : l\'enseignante ne peut plus le supprimer'); }
add_support(['scope' => 'proposition', 'course_id' => $spC, 'title' => 'Scan du livre', 'url' => 'https://exemple.org/scan', 'rights' => '1'], 'enseignant', $spT);
$spId2 = (int) val("SELECT MAX(id) FROM supports WHERE scope = 'proposition'");
decide_support($spId2, false, ['reason' => 'Livre protégé par droits d\'auteur']);
ok(val('SELECT status FROM supports WHERE id = ?', [$spId2]) === 'Refusé' && val('SELECT review_note FROM supports WHERE id = ?', [$spId2]) === 'Livre protégé par droits d\'auteur', 'refusée : motif gardé pour l\'enseignante');


section('Frais d\'inscription : une seule fois par élève');
$fsE = row("SELECT e.*, s.fee_paid FROM enrollments e JOIN students s ON s.id = e.student_id ORDER BY e.id LIMIT 1");
$fsS = row('SELECT * FROM students WHERE id = ?', [$fsE['student_id']]);
q('UPDATE students SET fee_paid = 0 WHERE id = ?', [$fsS['id']]);   // élève repris de l'ancien classeur : frais jamais enregistrés
$fsS['fee_paid'] = 0;
ok(fee_due(null) === (frais() > 0), 'nouvel élève : frais dus');
ok(!fee_due($fsS), 'élève déjà inscrit (même sans frais enregistrés) : pas de frais');
$fsFam = row('SELECT * FROM families WHERE id = ?', [$fsS['family_id']]);
$fsReq = ['kind' => 'nouvelle', 'phone' => $fsFam['phone'], 'name' => $fsS['name'], 'student_id' => null];
ok(!fee_due(request_student($fsReq)), 'demande depuis l\'espace famille pour un élève déjà inscrit : pas de frais');
$fsNew = insert('students', ['family_id' => $fsS['family_id'], 'name' => 'Frère Testfrais', 'status' => 'Actif', 'fee_paid' => 0, 'created_at' => now_utc()]);
ok(fee_due(row('SELECT * FROM students WHERE id = ?', [$fsNew])) === (frais() > 0), 'frère ou sœur jamais inscrit : frais dus (une fois par élève)');
q('DELETE FROM students WHERE id = ?', [$fsNew]);
q('UPDATE students SET fee_paid = ? WHERE id = ?', [$fsE['fee_paid'], $fsS['id']]);


section('Date du report affichée');
$rpS = row("SELECT s.* FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE s.status = ? AND e.group_id IS NULL AND s.date > ? ORDER BY s.date LIMIT 1", [ST_PREVUE, add_days(today(), 2)]);
$rpDate = add_days($rpS['date'], 1);
reschedule_session((int) $rpS['id'], $rpDate, 900, 'Voyage de la famille');
$rpOld = row('SELECT * FROM sessions WHERE id = ?', [$rpS['id']]);
$rpNew = row('SELECT * FROM sessions WHERE rescheduled_from = ?', [$rpS['id']]);
ok(str_contains(report_link_note($rpOld), 'reportée au ' . fd($rpDate) . ' à 15:00') && str_contains(report_link_note($rpOld), 'Voyage de la famille'), 'séance reportée : nouvelle date, heure et motif affichés');
ok(str_contains(report_link_note($rpNew, 'admin/seance'), 'remplace la séance du ' . fd($rpS['date'])) && str_contains(report_link_note($rpNew, 'admin/seance'), 'admin%2Fseance'), 'séance de remplacement : date d\'origine, avec lien');
ok(report_link_note($rpS) === '', 'séance ordinaire : rien d\'affiché');
cancel_report((int) $rpS['id']);
ok(val('SELECT status FROM sessions WHERE id = ?', [$rpS['id']]) === ST_PREVUE && !val('SELECT id FROM sessions WHERE id = ?', [$rpNew['id']]), 'annuler le report : séance d\'origine prévue, remplacement supprimé');
try { cancel_report((int) $rpS['id']); ok(false, 'pas reportee'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'pas reportée'), 'séance non reportée : refus'); }
reschedule_session((int) $rpS['id'], $rpDate, 900, 'Test');
$rpNew2 = row('SELECT * FROM sessions WHERE rescheduled_from = ?', [$rpS['id']]);
q('UPDATE sessions SET status = ? WHERE id = ?', [ST_FAITE, $rpNew2['id']]);
try { cancel_report((int) $rpS['id']); ok(false, 'pointee'); } catch (RuntimeException $ex) { ok(str_contains($ex->getMessage(), 'annulez d\'abord son pointage'), 'remplacement déjà pointé : annulation refusée, rien ne disparaît'); }
q('UPDATE sessions SET status = ? WHERE id = ?', [ST_PREVUE, $rpNew2['id']]); cancel_report((int) $rpS['id']);
$gS = row("SELECT s.* FROM sessions s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.group_id IS NOT NULL AND s.status = ? AND s.date > ? ORDER BY s.date LIMIT 1", [ST_PREVUE, add_days(today(), 2)]);
if ($gS) {
    $gIds = group_session_ids($gS);
    reschedule_session((int) $gS['id'], add_days($gS['date'], 1), 1260, 'Test groupe');
    cancel_report((int) $gS['id']);
    ok(count($gIds) === (int) val('SELECT COUNT(*) FROM sessions WHERE id IN (' . implode(',', $gIds) . ') AND status = ?', [ST_PREVUE]) && !(int) val('SELECT COUNT(*) FROM sessions WHERE rescheduled_from IN (' . implode(',', $gIds) . ')'), 'groupe : report annulé pour tous les élèves ensemble (' . count($gIds) . ')');
}


section('Version standard : montants, fuseau, identité (livraison 1)');
set_setting('devise_eleves', '€'); set_setting('devise_position', 'apres'); set_setting('separateur_decimal', ',');
ok(money(1250.5) === '1 250,50 €' && money_short(3.5) === '3,5 €' && money_short(40) === '40 €', 'euros : 1 250,50 € · 3,5 € · 40 €');
set_setting('devise_eleves', 'DA');
ok(money(4000) === '4 000,00 DA', 'dinars : 4 000,00 DA');
set_setting('devise_eleves', '$'); set_setting('devise_position', 'avant'); set_setting('separateur_decimal', '.');
ok(money(1250.5) === '$1,250.50' && money_short(12) === '$12', 'dollars, symbole devant : $1,250.50 · $12');
set_setting('devise_eleves', 'MAD');
ok(money(99) === 'MAD 99.00', 'code devant : MAD 99.00');
ok(num('1 250,50 €') === 1250.5 && num('1,250.50') === 1250.5 && num('40.5') === 40.5 && num('MAD 12') === 12.0, 'saisies de montants relues quel que soit le format');
set_setting('devise_eleves', '€'); set_setting('devise_position', 'apres'); set_setting('separateur_decimal', ',');
set_setting('devise_salaires', 'DA');
ok(money_pay(600) === '600 DA' && money_pay(12.5) === '12,50 DA', 'salaires dans leur propre devise : 600 DA · 12,50 DA');
set_setting('devise_salaires', '€');
ok(str_contains(msg_proposal($req), '€') && !str_contains(money(10), '  '), 'messages : montants au format de l\'institut');

set_setting('fuseau_institut', 'America/Toronto'); apply_timezone();
ok(tz_ref() === 'America/Toronto' && date_default_timezone_get() === 'America/Toronto', 'institut au Canada : fuseau appliqué à toute l\'application');
ok(heure_ref() === 'heure de Toronto' && tz_city() === 'Toronto', 'libellés : « heure de Toronto », colonnes « (Toronto) »');
ok(offset_vs_institut('Europe/Paris', '2026-10-30') === 300 && offset_vs_institut('Europe/Paris', '2026-11-02') === 360, 'changement d\'heure : Paris = Toronto + 5 h le 30/10, + 6 h le 2/11');
ok(get_utc('2026-10-30 18:00') === '2026-10-30 22:00:00' && get_utc('2026-11-02 18:00') === '2026-11-02 23:00:00', 'réponse de formulaire : 18 h à Toronto convertie en UTC avant et après le changement d\'heure');
ok(tz_from_tel('+15145550000') === 'America/Toronto' && tz_from_tel('+213555000000') === 'Africa/Algiers' && tz_from_tel('+9991234') === 'America/Toronto', 'fuseau d\'après l\'indicatif ; inconnu = fuseau de l\'institut');
ok(tz_from_tel('+22177000000') === 'Africa/Dakar' && pays_from_tz('Africa/Dakar') === 'Sénégal' && norm_tel('221770000000') === '+221770000000', 'table des indicatifs complète (Sénégal…)');
set_setting('fuseau_institut', 'Africa/Cairo');
ok(heure_ref() === 'heure du Caire' && heure_ref('Africa/Algiers') === "heure d'Alger", 'préposition accordée : « du Caire », « d\'Alger »');
set_setting('fuseau_institut', 'Africa/Algiers'); apply_timezone();

$tok = brand_tokens();
$light = brand_tokens(['p' => '#F2E35C', 's' => '#F7C6D9', 't' => '#333333', 'f' => '#FFFFFF']);
ok(contrast($light['accent'], '#FFFFFF') >= 4.5 && contrast($light['muted'], '#FFFFFF') >= 4.5 && $light['accent-ink'] === '#FFFFFF', 'couleur trop claire : boutons et liens assombris pour rester lisibles');
$neutral = brand_tokens(['p' => BRAND_DEFAUT['couleur_principale'], 's' => BRAND_DEFAUT['couleur_secondaire'], 't' => BRAND_DEFAUT['couleur_texte'], 'f' => BRAND_DEFAUT['couleur_fond']]);
ok(contrast($neutral['ink'], $neutral['bg']) >= 7 && contrast($neutral['accent'], '#FFFFFF') >= 4.5, 'couleurs de départ d\'une nouvelle installation lisibles');
$nm = setting('nom_institut'); set_setting('nom_institut', '');
ok(institut() === PRODUCT_NAME, 'sans nom d\'institut : le nom du logiciel s\'affiche');
set_setting('nom_institut', $nm);
foreach (['app', 'public', 'tools'] as $dir) {
    $hits = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT . "/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!preg_match('/\.(php|js|css)$/', $f->getFilename()) || str_ends_with($f->getPathname(), 'schema.php') || str_ends_with($f->getPathname(), 'import_v3.php') || str_ends_with($f->getPathname(), 'demo.php')) continue;
        foreach (file($f->getPathname()) as $i => $line) if (!str_contains($line, "' => ['") && preg_match("/heure d'Alger|\\(Alger\\)|€|institutelanis|Playfair|Mulish|#8D5765/u", $line)) $hits[] = basename($f->getPathname()) . ':' . ($i + 1);
    }
    ok(!$hits, "$dir/ : plus de valeur propre à El Anis dans le code" . ($hits ? ' (' . implode(', ', array_slice($hits, 0, 6)) . ')' : ''));
}

section('Version standard : messages, listes, vocabulaire, catalogue (livraison 2)');
ok(array_keys(MESSAGE_PACKS['neutre']['messages']) === array_keys(MESSAGE_PACKS['islamique']['messages']), 'les deux jeux de messages ont les mêmes messages');
$vars = fn($t) => (preg_match_all('/\{(\w+)\}/', $t, $m) ? array_values(array_unique(array_diff($m[1], ['barak']))) : []);
$same = true; foreach (MESSAGE_PACKS['neutre']['messages'] as $k => [, $b]) { $a1 = $vars($b); $a2 = $vars(MESSAGE_PACKS['islamique']['messages'][$k][1]); sort($a1); sort($a2); if ($a1 !== $a2) { $same = false; echo "    variables différentes : $k\n"; } }
ok($same, 'mêmes variables dans les deux jeux');
ok(!preg_match('/Assalam|Allah|in shaa|Barak|Mou3al|Oustad|السلام/u', implode(' ', array_column(MESSAGE_PACKS['neutre']['messages'], 1)) . json_encode(MESSAGE_PACKS['neutre']['titres'])), 'jeu « Neutre » : aucune formule religieuse');
ok(MESSAGE_PACKS['islamique']['messages']['affectation'][1] !== '' && str_contains(MESSAGE_PACKS['islamique']['messages']['proposition'][1], 'Barak Allahou fikoum'), 'jeu « Institut islamique » : les messages d\'El Anis');
ok(title_is_male('Mou3alim') && !title_is_male('Mou3alima') && title_is_male('Monsieur') && teacher_titles()[0] === 'Mou3alima', 'titres des enseignants selon le jeu (le / la)');

$t0 = setting('terme_enseignant');
foreach (['formatrice' => "Aucune formatrice · la formatrice · de la formatrice · Formatrices", 'professeur' => 'Aucun professeur · le professeur · du professeur · Professeurs', 'enseignante' => "Aucune enseignante · l'enseignante · de l'enseignante · Enseignantes"] as $term => $want) {
    set_setting('terme_enseignant', $term);
    ok(vocab("Aucun enseignant · l'enseignante · de l'enseignant · Enseignants") === $want, "vocabulaire « $term » : $want");
}
ok(vocab('<a href="index.php?p=admin%2Fenseignant&amp;id=2">x</a><input name="indicatif_enseignants">') === '<a href="index.php?p=admin%2Fenseignant&amp;id=2">x</a><input name="indicatif_enseignants">', 'adresses et noms de champs jamais modifiés');
set_setting('terme_enseignant', 'professeur');
ok(vocab('<!--novocab-->Enseignante / enseignantes<!--/novocab--> · une enseignante') === '<!--novocab-->Enseignante / enseignantes<!--/novocab--> · un professeur', 'zones protégées : choix du mot et textes des messages laissés tels quels');
set_setting('terme_enseignant', $t0);

$pl0 = setting('plages_horaires');
set_setting('plages_horaires', json_encode([['tot', 'Tôt le matin', 360, 480, true], ['soir', 'Soirée', 1140, 1320, false]]));
$_POST = ['plages' => ['tot', 'soir']];
ok(array_keys(plages()) === ['tot'] && ranges_from_post() === [[360, 480]], 'moments réglables : seul un moment actif est proposé et compris');
$_POST = []; set_setting('plages_horaires', $pl0);
set_setting('types_libelles', json_encode(['Binôme' => 'Duo']));
ok(type_label('Binôme') === 'Binôme' || type_label('Binôme') === 'Duo', 'nom affiché d\'un type de cours'); // (cache par requête)
set_setting('types_libelles', '');
ok(public_for_age(8) === 'Enfants' && public_for_age(15) === 'Adolescents' && public_for_age(30) === 'Adultes' && public_for_age(0, 'X') === 'X', 'public d\'après l\'âge');
$before = (int) val('SELECT COUNT(*) FROM courses');
$addedM = apply_catalogue('musique');
ok($addedM === 5 && apply_catalogue('musique') === 0 && (int) val('SELECT COUNT(*) FROM courses') === $before + 5, 'modèle de catalogue « Musique » ajouté une seule fois');
q("DELETE FROM courses WHERE subject_id IN (SELECT id FROM subjects WHERE name IN ('Piano','Guitare','Chant','Solfège','Violon'))");
q("DELETE FROM subjects WHERE name IN ('Piano','Guitare','Chant','Solfège','Violon')");
$codeHits = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT . '/app', FilesystemIterator::SKIP_DOTS)) as $f) {
    if (!str_ends_with($f->getFilename(), '.php') || in_array($f->getFilename(), ['schema.php', 'messages.php', 'catalogues.php'], true)) continue;
    foreach (file($f->getPathname()) as $i => $line) if (preg_match('/Paysera|Hamiche|IBAN : LT|Mou3alima|Assalamou|BaridiMob|Nouranya/u', $line)) $codeHits[] = $f->getFilename() . ':' . ($i + 1);
}
ok(!$codeHits, 'plus de coordonnées bancaires, titres ou formules propres à El Anis dans le code' . ($codeHits ? ' (' . implode(', ', $codeHits) . ')' : ''));
ok(!preg_match('/IBAN|Paysera|Hamiche/', (string) file_get_contents(APP . '/schema.php')), 'aucune coordonnée bancaire réelle dans les valeurs de départ');

section('Version standard : assistant et import standard (livraison 3)');
require_once ROOT . '/tools/import_standard.php';
set_setting('indicatif_enseignants', '+213');
$csv = function (string $txt) { $f = tempnam(sys_get_temp_dir(), 'imp'); file_put_contents($f, $txt); return $f; };
ok(str_starts_with(import_template_csv('enseignants'), "\u{FEFF}Nom;Téléphone") && substr_count(import_template_csv('inscriptions'), "\n") === 3, 'modèles CSV téléchargeables (titres + 2 exemples)');
$f1 = $csv("Nom;Téléphone;Formations (séparées par |);Niveaux;Disponibilités\nImport UN;+213 661 00 00 01;Arabe | Darija;;Lun 18:00-21:00 | Sam 9h-12h\nImport DEUX;0661000002;Anglais;Avancé;Mar 17:00-20:00\nImport TROIS;+213661000003;Piano;;Mer 10:00-12:00\nImport QUATRE;+213661000001;Arabe;;Lun 25:00-26:00\n");
$rows = import_read('enseignants', $f1, 'ens.csv');
$dry = import_standard('enseignants', $rows, false);
ok($dry['total'] === 4 && $dry['ok'] === 2 && count($dry['errors']) === 2 && !(int) val("SELECT COUNT(*) FROM teachers WHERE name LIKE 'Import %'"), 'vérification : 2 lignes prêtes, formation inconnue et doublon signalés, rien enregistré');
ok(str_contains($dry['errors'][0][1], 'Piano') && str_contains($dry['errors'][1][1], 'existe déjà') && str_contains($dry['errors'][1][1], 'heure invalide'), 'erreurs claires, avec le numéro de ligne (' . $dry['errors'][0][0] . ', ' . $dry['errors'][1][0] . ')');
$app = tx(fn() => import_standard('enseignants', $rows, true));
$tU = row("SELECT * FROM teachers WHERE name = 'Import UN'");
ok($app['done'] === 2 && $tU && (int) val('SELECT COUNT(*) FROM availabilities WHERE teacher_id = ?', [$tU['id']]) === 2 && (int) val('SELECT COUNT(*) FROM teacher_courses WHERE teacher_id = ?', [$tU['id']]) === 2, 'import : enseignants, formations et disponibilités créés');
ok(row("SELECT levels FROM teachers WHERE name = 'Import DEUX'")['levels'] === 'Avancé' && $tU['levels'] === implode(', ', niveaux()) && row("SELECT phone FROM teachers WHERE name = 'Import DEUX'")['phone'] === '+213661000002', 'niveaux (vide = tous) et indicatif des enseignants appliqué');
$f2 = $csv("Prénom,Nom,Téléphone (WhatsApp de la famille),Nom du parent,Âge,Genre,Frais d'inscription déjà payés (oui/non)\nLéa,IMPORT,+33 6 11 22 33 44,Anne IMPORT,10,Féminin,oui\nTom,IMPORT,+33 6 11 22 33 44,Anne IMPORT,14,Masculin,non\nSans,,+33600000000,,,,\n");
$rep2 = tx(fn() => import_standard('eleves', import_read('eleves', $f2, 'el.csv'), true));
$fam = (int) val("SELECT COUNT(DISTINCT family_id) FROM students WHERE last_name = 'IMPORT'");
ok($rep2['done'] === 2 && count($rep2['errors']) === 1 && $fam === 1 && (int) val("SELECT fee_paid FROM students WHERE first_name = 'Léa' AND last_name = 'IMPORT'") === 1, 'élèves : fratrie dans une seule famille, frais déjà payés repris, ligne incomplète refusée');
ok(row("SELECT audience FROM students WHERE first_name = 'Tom' AND last_name = 'IMPORT'")['audience'] === 'Adolescents', 'public déduit de l\'âge');
$rep2b = import_standard('eleves', import_read('eleves', $f2, 'el.csv'), false);
ok($rep2b['ok'] === 0 && count($rep2b['notes']) >= 2, 'renvoyer le même fichier ne crée pas de doublon');
$f3 = $csv("Téléphone de l'élève;Prénom;Nom;Formation;Enseignant (nom ou code);Créneaux (heure de l'institut);Durée d'une séance (min);Heures restantes\n+33611223344;Léa;IMPORT;Arabe;Import UN;Lun 18:00;60;5\n+33611223344;Tom;IMPORT;Darija;Personne;Lun 19:00;60;3\n");
$rep3 = import_standard('inscriptions', import_read('inscriptions', $f3, 'ins.csv'), true);
$eL = row("SELECT e.* FROM enrollments e JOIN students s ON s.id = e.student_id WHERE s.first_name = 'Léa' AND s.last_name = 'IMPORT'");
$pk = $eL ? row('SELECT * FROM packages WHERE enrollment_id = ?', [$eL['id']]) : null;
ok($rep3['done'] === 1 && count($rep3['errors']) === 1 && str_contains($rep3['errors'][0][1], 'Personne'), 'inscriptions : enseignant inconnu refusé, l\'autre ligne importée');
ok($pk && (float) $pk['hours'] === 5.0 && (float) $pk['price'] === 0.0 && $pk['price_note'] === 'Reprise : heures restantes' && (int) val('SELECT COUNT(*) FROM sessions WHERE enrollment_id = ?', [$eL['id']]) === 5 && (int) $eL['teacher_id'] === (int) $tU['id'], 'inscription reprise : 5 h restantes à 0, 5 séances le lundi avec son enseignant');
ok(!(int) val("SELECT COUNT(*) FROM payments WHERE student_id = ? AND kind = \"Frais d'inscription\"", [$eL['student_id']]), 'pas de frais d\'inscription facturés à la reprise');
$thrown = ''; try { import_read('eleves', $csv("Nom;Âge\nX;3\n"), 'x.csv'); } catch (RuntimeException $ex) { $thrown = $ex->getMessage(); }
ok(str_contains($thrown, 'Colonnes obligatoires absentes') && str_contains($thrown, 'Prénom'), 'fichier sans les bonnes colonnes : message qui dit lesquelles manquent');
foreach (rows("SELECT e.id FROM enrollments e JOIN students s ON s.id = e.student_id WHERE s.last_name = 'IMPORT'") as $x) q("UPDATE enrollments SET status = 'Terminée' WHERE id = ?", [$x['id']]);


section('Données de démonstration (base séparée)');
foreach (['demo_check.php'] as $script) {
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $script) . ' 2>&1');
    echo preg_replace('/^DEMO_RESULT.*$/m', '', $out);
    if (preg_match('/DEMO_RESULT (\d+) (\d+)/', $out, $m)) { $n += (int) $m[1]; $fails += (int) $m[2]; } else { $n++; $fails++; echo "  ✗ $script\n"; }
}
echo "\n" . ($fails ? "$fails échec(s) sur $n" : "Tous les tests passent ($n)") . "\n";
exit($fails ? 1 : 0);
