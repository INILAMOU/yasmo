<?php
/* Données de démonstration sur une base neuve séparée : php tests/demo_check.php (lancé aussi par run.php) */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/yasmo-demo-' . getmypid();
@unlink("$tmp/db.sqlite"); @mkdir("$tmp/storage/logs", 0777, true);
file_put_contents("$tmp/config.php", "<?php return " . var_export(['db' => ['driver' => 'sqlite', 'path' => "$tmp/db.sqlite"], 'url' => 'http://localhost', 'app_key' => 'k', 'intake_secret' => 's', 'debug' => true], true) . ';');
file_put_contents("$tmp/storage/installed.lock", 'test');
putenv("YASMO_CONFIG=$tmp/config.php"); putenv("YASMO_STORAGE=$tmp/storage");
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/intake.php';
require_once ROOT . '/tools/demo.php';
$fails = 0; $n = 0;
function ok($cond, string $label) { global $fails, $n; $n++; if ($cond) echo "  ✓ $label\n"; else { $fails++; echo "  ✗ $label\n"; } }
function section(string $s) { echo "\n$s\n"; }
foreach (schema_sql('sqlite') as $sql) db()->exec($sql);
seed_defaults();
insert_coded('teachers', 'ENS', ['name' => 'Existante', 'status' => 'Actif', 'created_at' => now_utc()]);
$thrown = false; try { demo_fill(); } catch (RuntimeException $e) { $thrown = true; }
q('DELETE FROM teachers'); q("DELETE FROM settings WHERE k LIKE 'seq!_%' ESCAPE '!'");
section('Données de démonstration');
$res = demo_fill();
echo '    ' . json_encode($res, JSON_UNESCAPED_UNICODE) . "\n";
ok($res['enseignants'] === 5 && $res['élèves'] >= 9 && $res['inscriptions'] >= 9, 'enseignantes, élèves et inscriptions créés');
ok((int) val('SELECT COUNT(*) FROM sessions WHERE status = ? AND date < ?', [ST_FAITE, today()]) > 5 && !(int) val('SELECT COUNT(*) FROM sessions WHERE status = ? AND date < ?', [ST_PREVUE, today()]), 'séances passées pointées');
ok((int) val('SELECT COUNT(*) FROM class_groups') >= 1 && (int) val('SELECT COUNT(*) FROM enrollments WHERE group_id IS NOT NULL') === 2, 'un binôme de deux élèves');
ok((int) val('SELECT COUNT(DISTINCT family_id) FROM students') < (int) val('SELECT COUNT(*) FROM students'), 'une fratrie (même numéro)');
ok($res["séances d'essai"] >= 2 && (int) val('SELECT COUNT(*) FROM trials WHERE status = ?', [ST_FAITE]) === 1, "séances d'essai prévues et faites");
ok(count(array_unique(array_column(rows('SELECT status FROM requests'), 'status'))) >= 3, 'demandes à plusieurs étapes');
ok(!(int) val("SELECT COUNT(*) FROM families WHERE phone NOT LIKE '+3363998%'") && !(int) val("SELECT COUNT(*) FROM teachers WHERE phone NOT LIKE '+3363998%'"), 'tous les numéros dans la plage fictive');
ok(demo_is_on(), 'bandeau « données de démonstration » activé');
ok(!(int) val("SELECT COUNT(*) FROM courses WHERE name = 'Règles du Tajwid'") && (int) val("SELECT COUNT(*) FROM courses WHERE name = 'Anglais général'") === 1 && (float) val("SELECT price_ind FROM subjects WHERE name = 'Anglais'") > 0, 'nouvelle installation : démo neutre (institut de langues, tarifs de démonstration)');
foreach (array_keys(teachers_full(true)) as $tid) payroll(substr(today(), 0, 7), (int) $tid);
ok(true, 'salaires calculables');


ok($thrown, 'refusé sur une base qui contient déjà des données');
ok(setting('config_etape') === '1' && setting('cookie_session') === 'yasmo' && setting('pack_messages') === 'neutre', 'nouvelle installation : assistant à l\'étape 1, cookie « yasmo », messages neutres');
echo "DEMO_RESULT $n $fails\n";
exit($fails ? 1 : 0);
