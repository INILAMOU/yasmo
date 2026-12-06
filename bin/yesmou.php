#!/usr/bin/env php
<?php
/* Gestion des instituts en ligne de commande (mode « plusieurs instituts »). Voir docs/multi-instituts.md. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/central.php';
require_once APP . '/provision.php';
require_once APP . '/backup.php';

function out(string $s = ''): void { echo $s . "\n"; }
function fail(string $s, int $code = 1): never { fwrite(STDERR, $s . "\n"); exit($code); }
function opts(array $argv): array
{
    $o = ['_' => []];
    foreach ($argv as $a) {
        if (preg_match('/^--([a-z0-9-]+)(?:=(.*))?$/s', (string) $a, $m)) $o[$m[1]] = $m[2] ?? '1';
        else $o['_'][] = $a;
    }
    return $o;
}
function ask_secret(string $prompt): string
{
    if (function_exists('posix_isatty') && posix_isatty(STDIN)) {
        fwrite(STDERR, $prompt);
        @shell_exec('stty -echo');
        $v = trim((string) fgets(STDIN));
        @shell_exec('stty echo');
        fwrite(STDERR, "\n");
        return $v;
    }
    return trim((string) fgets(STDIN));
}
function need(array $o, string $k): string { $v = trim((string) ($o[$k] ?? '')); if ($v === '') fail("Option manquante : --$k"); return $v; }

$cmd = $argv[1] ?? 'aide';
$o = opts(array_slice($argv, 2));

try {
    if ($cmd === 'aide' || $cmd === '--help') {
        out("Commandes (mode « plusieurs instituts ») :");
        out("  central:cle                       affiche une nouvelle clé maître à copier dans central.php");
        out("  central:installer                 crée les tables de la base centrale");
        out("  central:recoder                   re-chiffre les clés des instituts au format openssl (lisible partout)");
        out("  institut:lister                   liste les instituts");
        out("  institut:creer --slug=nom --nom=\"Nom de l'institut\" --db-name=… --db-user=… [--db-host=localhost] [--db-pass-env=VARIABLE]");
        out("                 --admin-email=… --admin-nom=… --devise=… [--fuseau=Europe/Paris] [--catalogue=vide] [--pack=neutre]");
        out("                 (--db-driver=sqlite --db-name=/chemin/fichier.sqlite pour les essais)");
        out("  institut:suspendre nom            l'institut affiche « service indisponible »");
        out("  institut:reactiver nom            le remet en service");
        out("  migrer [--institut=nom] [--continuer]   met à jour la base de chaque institut, un par un");
        out("  sauvegarde:etat                   dernière sauvegarde de chaque institut (alerte si trop ancienne)");
        out("  sauvegarde:lister nom             sauvegardes d'un institut");
        out("  sauvegarde:creer nom|--tous       fait une sauvegarde maintenant (base + fichiers)");
        out("  sauvegarde:voir nom fichier       décrit une sauvegarde sans rien changer (contrôle, nombre de lignes par table)");
        out("  sauvegarde:restaurer nom fichier [--sans-fichiers] [--oui]   remet UN institut dans l'état d'une sauvegarde");
        out("  institut:exporter nom             crée un zip complet (données + fichiers) pour la direction de l'institut");
        out("  institut:supprimer nom [--sans-export] [--oui]   retire l'institut du service (données gardées 30 jours)");
        out("  institut:purger nom --oui [--sans-delai]   efface définitivement les données d'un institut supprimé");
        out("  institut:verifier [nom] [--reparer]   contrôle un institut (ou tous) et répare ce qui peut l'être");
        exit(0);
    }
    if ($cmd === 'central:cle') { out(bin2hex(random_bytes(32))); exit(0); }
    if (tenant_mode() !== 'multi') fail("Le mode « plusieurs instituts » n'est pas configuré : copiez central.sample.php en central.php et remplissez-le.", 2);

    if ($cmd === 'central:installer') {
        central_install();
        out('Base centrale prête.');
        exit(0);
    }

    if ($cmd === 'central:recoder') {              // clés enregistrées au format sodium → format openssl, lisible aussi par le PHP du site web
        $mk = central_master_key(); $n = 0; $bad = 0;
        foreach (central_instituts() as $r) {
            if (in_array($r['status'], ['purge'], true)) continue;
            $upd = [];
            foreach (['db_pass_enc', 'app_key_enc'] as $col) {
                $enc = (string) $r[$col];
                if ($enc === '' || !str_starts_with($enc, 's1:')) continue;
                $plain = unseal($enc, $mk);
                if ($plain === '') { out("ÉCHEC  {$r['slug']} : $col illisible (clé maître modifiée, ou sodium absent ici)"); $bad++; continue 2; }
                $upd[$col] = seal($plain, $mk);
            }
            foreach ($upd as $col => $val) cq("UPDATE instituts SET $col = ?, updated_at = ? WHERE slug = ?", [$val, gmdate('Y-m-d H:i:s'), $r['slug']]);
            if ($upd) { $n++; out("OK     {$r['slug']} : " . implode(', ', array_keys($upd)) . ' re-chiffré(s)'); central_audit('recodage', $r['slug'], implode(',', array_keys($upd))); }
        }
        out($bad ? "$bad institut(s) en échec." : ($n ? "$n institut(s) recodé(s)." : 'Rien à recoder : tout est déjà au format openssl.'));
        exit($bad ? 1 : 0);
    }

    if ($cmd === 'institut:lister') {
        $rows = central_instituts();
        if (!$rows) { out('Aucun institut.'); exit(0); }
        foreach ($rows as $r) out(sprintf('%-20s %-10s base %-7s schéma %-3s %s', $r['slug'], $r['status'], $r['db_driver'], (string) $r['schema_version'], $r['nom']));
        exit(0);
    }

    if ($cmd === 'institut:suspendre' || $cmd === 'institut:reactiver') {
        $slug = (string) ($o['_'][0] ?? '');
        $r = $slug !== '' ? tenant_row($slug) : null;
        if (!$r || $r['status'] === 'purge' || ($r['status'] === 'supprime' && $cmd === 'institut:suspendre')) fail("Institut inconnu : $slug");
        $to = $cmd === 'institut:suspendre' ? 'suspendu' : 'actif';
        cq('UPDATE instituts SET status = ?, updated_at = ? WHERE slug = ?', [$to, gmdate('Y-m-d H:i:s'), $slug]);
        central_audit($to === 'suspendu' ? 'suspension' : 'reactivation', $slug);
        out("$slug : $to.");
        exit(0);
    }

    if ($cmd === 'institut:creer') {
        $slug = need($o, 'slug');
        if ($err = valid_slug($slug)) fail($err);
        if (tenant_row($slug)) fail("Un institut « $slug » existe déjà.");
        $nom = need($o, 'nom');
        $adminEmail = need($o, 'admin-email');
        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) fail('E-mail administrateur invalide.');
        $adminNom = need($o, 'admin-nom');
        $devise = need($o, 'devise');
        $driver = ($o['db-driver'] ?? 'mysql') === 'sqlite' ? 'sqlite' : 'mysql';
        $host = (string) ($o['db-host'] ?? 'localhost'); $dbName = need($o, 'db-name'); $dbUser = $driver === 'sqlite' ? '' : need($o, 'db-user');
        $dbPass = '';
        if ($driver === 'mysql') $dbPass = isset($o['db-pass-env']) ? (string) getenv((string) $o['db-pass-env']) : ask_secret('Mot de passe de la base (saisie masquée) : ');
        // La base doit exister et être vide : on ne mélange jamais deux instituts dans une même base.
        try {
            $pdo = $driver === 'sqlite' ? new PDO('sqlite:' . $dbName) : new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $dbName), $dbUser, $dbPass);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $tables = $driver === 'sqlite' ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll() : $pdo->query('SHOW TABLES')->fetchAll();
        } catch (PDOException $e) {
            fail('Connexion à la base impossible : vérifiez le nom, l\'utilisateur et le mot de passe (cPanel → Bases de données MySQL). Détail : ' . $e->getMessage());
        }
        if ($tables) fail('Cette base contient déjà des tables : utilisez une base vide, créée pour cet institut seulement.');
        unset($pdo);
        $mk = central_master_key();
        $appKey = bin2hex(random_bytes(32));
        $adminPass = rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Aa'), '=');
        $now = gmdate('Y-m-d H:i:s');
        cq('INSERT INTO instituts (slug, nom, status, db_driver, db_host, db_name, db_user, db_pass_enc, app_key_enc, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$slug, mb_substr($nom, 0, 120), 'creation', $driver, $host, $dbName, $dbUser, $dbPass !== '' ? seal($dbPass, $mk) : '', seal($appKey, $mk), $now, $now]);
        $res = spawn_php([__FILE__, 'installer-institut', '--institut=' . $slug, '--nom=' . $nom, '--admin-email=' . $adminEmail, '--admin-nom=' . $adminNom,
            '--devise=' . $devise, '--fuseau=' . ($o['fuseau'] ?? 'Europe/Paris'), '--catalogue=' . ($o['catalogue'] ?? 'vide'), '--pack=' . ($o['pack'] ?? 'neutre')], ['YESMOU_ADMIN_PASS' => $adminPass]);
        if ($res['code'] !== 0) {
            cq('DELETE FROM instituts WHERE slug = ?', [$slug]);
            fail("La création a échoué, rien n'a été enregistré. Videz la base avant de recommencer.\n" . trim($res['err'] . "\n" . $res['out']));
        }
        cq('UPDATE instituts SET status = ?, schema_version = ?, updated_at = ? WHERE slug = ?', ['actif', SCHEMA_VERSION, gmdate('Y-m-d H:i:s'), $slug]);
        central_audit('creation', $slug, $nom);
        out("Institut créé : $slug");
        out('  Adresse        : ' . (central_config('scheme') ?: 'https') . '://' . $slug . '.' . central_config('domain'));
        out("  Administratrice : $adminEmail");
        out("  Mot de passe provisoire (affiché une seule fois) : $adminPass");
        exit(0);
    }

    if ($cmd === 'installer-institut') {          // interne : exécuté dans le processus de l'institut tout juste enregistré
        if (!tenant()) fail('Aucun institut ouvert.', 2);
        provision_install(['nom' => need($o, 'nom'), 'admin_email' => need($o, 'admin-email'), 'admin_nom' => need($o, 'admin-nom'), 'admin_pass' => (string) getenv('YESMOU_ADMIN_PASS'),
            'devise' => need($o, 'devise'), 'fuseau' => (string) ($o['fuseau'] ?? ''), 'catalogue' => (string) ($o['catalogue'] ?? ''), 'pack' => (string) ($o['pack'] ?? '')]);
        out('OK');
        exit(0);
    }

    if ($cmd === 'migrer') {
        if (tenant()) {                           // exécuté pour UN institut (directement, ou par la boucle ci-dessous)
            $from = (int) setting('schema_version', '1');
            migrate();
            $to = (int) setting('schema_version', '1');
            cq('UPDATE instituts SET schema_version = ?, updated_at = ? WHERE slug = ?', [$to, gmdate('Y-m-d H:i:s'), tenant()['slug']]);
            out("schéma $from → $to");
            exit(0);
        }
        $rep = for_each_institut(__FILE__, ['migrer'], 'migrer', isset($o['continuer']));
        $bad = 0;
        foreach ($rep as $r) { out(($r['ok'] ? 'OK     ' : 'ÉCHEC  ') . $r['slug'] . ' : ' . str_replace("\n", ' | ', $r['detail'])); if (!$r['ok']) $bad++; }
        if (!$rep) out('Aucun institut actif.');
        out($bad ? "$bad institut(s) en échec. Corrigez puis relancez : php bin/yesmou.php migrer --institut=NOM" : 'Tous les instituts sont à jour.');
        exit($bad ? 1 : 0);
    }


    /* ---------- sauvegardes, restauration, export, suppression, vérification (phase 4b) ---------- */
    $slugArg = fn() => (string) ($o['_'][0] ?? '');
    $rowOf = function (string $slug, array $allowed = ['actif', 'suspendu', 'creation']): array {
        $r = $slug !== '' ? tenant_row($slug) : null;
        if (!$r || !in_array($r['status'], $allowed, true)) fail("Institut inconnu ou dans un état qui ne le permet pas : $slug");
        return $r;
    };
    $backupsDir = fn(string $slug) => tenant_storage_root() . '/instituts/' . $slug . '/backups';

    if ($cmd === 'sauvegarde:etat') {
        $bad = 0;
        foreach (central_instituts() as $r) {
            if (in_array($r['status'], ['supprime', 'purge'], true)) continue;
            $man = backup_manifests($backupsDir($r['slug']));
            $last = $man ? reset($man) : null;
            $age = $last ? (time() - $last['mtime']) / 3600 : null;
            $flag = $last === null ? 'AUCUNE SAUVEGARDE' : ($age > 36 ? sprintf('TROP ANCIENNE (%.0f h)', $age) : (!empty($last['files_error']) ? 'FICHIERS NON SAUVEGARDÉS' : 'ok'));
            if ($flag !== 'ok') $bad++;
            out(sprintf('%-20s %-10s %s  %s', $r['slug'], $r['status'], $last ? date('Y-m-d H:i', $last['mtime']) : '-', $flag));
        }
        out($bad ? "$bad institut(s) à surveiller." : 'Toutes les sauvegardes sont récentes.');
        exit($bad ? 1 : 0);
    }

    if ($cmd === 'sauvegarde:lister') {
        $r = $rowOf($slugArg(), ['actif', 'suspendu', 'creation', 'supprime']);
        $man = backup_manifests($backupsDir($r['slug']));
        if (!$man) { out('Aucune sauvegarde.'); exit(0); }
        foreach ($man as $name => $m) out(sprintf('%-34s %s  %6s Ko  fichiers : %s%s', $name, date('Y-m-d H:i', $m['mtime']), round($m['sql_bytes'] / 1024),
            !$m['has_manifest'] ? 'non suivis (ancienne sauvegarde)' : (($m['files_count'] ?? 0) ? $m['files_count'] : 'aucun'), ($m['motif'] ?? '') === 'avant-restauration' ? '  [avant restauration]' : ''));
        exit(0);
    }

    // commandes exécutées DANS un institut (un processus par institut) : sauvegarde, restauration, export, vérification, description
    if (in_array($cmd, ['sauvegarde-interne', 'restaurer-interne', 'exporter-interne', 'verifier-interne', 'voir-interne', 'controle-restauration-interne'], true)) {
        if (!tenant()) fail('Aucun institut ouvert.', 2);
        require_once APP . '/backup.php';
        if ($cmd === 'sauvegarde-interne') {
            $m = backup_set((string) ($o['motif'] ?? 'manuelle'));
            out('Sauvegarde : ' . $m['sql'] . ' (' . round(filesize($m['sql_path']) / 1024) . ' Ko), ' . ($m['files_count'] ? $m['files_count'] . ' fichier(s)' : 'aucun fichier'));
            if (!empty($m['files_error'])) fail('ATTENTION : fichiers non sauvegardés : ' . $m['files_error']);
            exit(0);
        }
        if ($cmd === 'voir-interne') {
            $name = need($o, 'fichier');
            if (!backup_valid_name($name) || !is_file(STORAGE . '/backups/' . $name)) fail('Sauvegarde introuvable.');
            $i = backup_inspect(STORAGE . '/backups/' . $name);
            out('Fichier        : ' . $i['file']);
            out('Date           : ' . ($i['manifest']['at'] ?? 'inconnue (ancienne sauvegarde)'));
            out('Schéma         : ' . ($i['schema'] ?? '?') . ' (version actuelle ' . SCHEMA_VERSION . ')');
            out('Contrôle       : ' . ($i['error'] ? 'ÉCHEC — ' . $i['error'] : ($i['complete'] ? 'complète' : 'incomplète') . ($i['sha_ok'] === true ? ', somme de contrôle correcte' : '')));
            $f = $i['manifest']['files'] ?? null;
            out('Fichiers       : ' . ($f ? $f . ' (' . ($i['manifest']['files_count'] ?? '?') . ' fichier(s))' : (($i['manifest']['has_manifest'] ?? false) ? 'aucun' : 'non suivis (ancienne sauvegarde)')));
            out('Lignes par table (sauvegarde → état actuel) :');
            foreach (array_keys(schema()) as $t) {
                $now = (int) val("SELECT COUNT(*) FROM `$t`");
                $then = $i['tables'][$t] ?? 0;
                if ($then || $now) out(sprintf('  %-26s %6d → %6d%s', $t, $then, $now, $then !== $now ? '   (différent)' : ''));
            }
            out('Aucun contenu personnel n\'est affiché ici : seule la direction de l\'institut consulte les données, depuis son administration.');
            exit($i['error'] || !$i['complete'] ? 1 : 0);
        }
        if ($cmd === 'controle-restauration-interne') {
            $name = need($o, 'fichier');
            if (!backup_valid_name($name) || !is_file(STORAGE . '/backups/' . $name)) fail('Sauvegarde introuvable.');
            try { backup_restore_check(STORAGE . '/backups/' . $name, !isset($o['sans-fichiers'])); } catch (Throwable $e) { fail($e->getMessage()); }
            out('Sauvegarde saine.');
            exit(0);
        }
        if ($cmd === 'restaurer-interne') {
            $name = need($o, 'fichier');
            if (!backup_valid_name($name) || !is_file(STORAGE . '/backups/' . $name)) fail('Sauvegarde introuvable.');
            try { $res = backup_restore(STORAGE . '/backups/' . $name, !isset($o['sans-fichiers'])); }
            catch (RestoreUnchanged $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(3); }   // rien n'a été modifié
            $from = (int) setting('schema_version', '1');
            migrate();
            $to = (int) setting('schema_version', '1');
            cq('UPDATE instituts SET schema_version = ?, updated_at = ? WHERE slug = ?', [$to, gmdate('Y-m-d H:i:s'), tenant()['slug']]);
            out("Base restaurée : {$res['rows']} ligne(s), schéma $from → $to.");
            out($res['files'] !== null ? "Fichiers restaurés : {$res['files']} (anciens dossiers gardés dans « {$res['kept_dir']} » pendant 30 jours)." : 'Fichiers non touchés.');
            out('État d\'avant sauvegardé : ' . $res['safety']);
            exit(0);
        }
        if ($cmd === 'exporter-interne') {
            $dir = tenant_storage_root() . '/exports';
            if (!is_dir($dir)) mkdir($dir, 0750, true);
            $res = backup_export($dir . '/' . tenant()['slug'] . '-' . date('Ymd-His') . '.zip');
            out('Export : ' . $res['path']);
            out('Taille : ' . round($res['bytes'] / 1024) . ' Ko, ' . $res['files'] . ' fichier(s) ; empreinte SHA-256 : ' . $res['sha256']);
            exit(0);
        }
        if ($cmd === 'verifier-interne') {
            $repair = isset($o['reparer']); $bad = 0;
            $say = function (string $k, string $msg) use (&$bad) { if ($k === 'PROBLÈME') $bad++; out(sprintf('  %-9s %s', $k, $msg)); };
            $driver = config('db')['driver'] ?? 'mysql';
            $have = array_map(fn($r) => (string) array_values($r)[0], db()->query($driver === 'sqlite' ? "SELECT name FROM sqlite_master WHERE type='table'" : 'SHOW TABLES')->fetchAll(PDO::FETCH_ASSOC));
            $miss = array_values(array_diff(array_keys(schema()), $have));
            if ($miss && $repair) {
                foreach (schema_sql($driver) as $sql) { try { db()->exec($sql); } catch (PDOException $e) { if (!str_contains($e->getMessage(), 'Duplicate key name') && !str_contains($e->getMessage(), 'already exists')) throw $e; } }
                $say('RÉPARÉ', 'tables recréées VIDES : ' . implode(', ', $miss) . ' — si elles contenaient des données, restaurez une sauvegarde (sauvegarde:restaurer)');
                $miss = [];
            }
            $miss ? $say('PROBLÈME', 'tables manquantes : ' . implode(', ', $miss) . ' (--reparer les recrée vides ; sinon restaurez une sauvegarde)') : $say('ok', 'toutes les tables sont là');
            $dbv = (int) setting('schema_version', '1');
            $dbv < SCHEMA_VERSION ? $say('PROBLÈME', "base au schéma $dbv, le code attend " . SCHEMA_VERSION . ' → php bin/yesmou.php migrer --institut=' . tenant()['slug']) : $say('ok', "schéma à jour ($dbv)");
            $cv = (int) (tenant_row(tenant()['slug'])['schema_version'] ?? 0);
            if ($cv !== $dbv) { if ($repair) { cq('UPDATE instituts SET schema_version = ?, updated_at = ? WHERE slug = ?', [$dbv, gmdate('Y-m-d H:i:s'), tenant()['slug']]); $say('RÉPARÉ', "version de schéma de la liste centrale corrigée ($cv → $dbv)"); } else $say('PROBLÈME', "la liste centrale dit schéma $cv, la base dit $dbv (--reparer corrige)"); }
            else $say('ok', 'liste centrale et base d\'accord');
            if (!is_file(STORAGE . '/installed.lock')) { if ($repair && !$miss && (int) val('SELECT COUNT(*) FROM admins') > 0) { file_put_contents(STORAGE . '/installed.lock', date('c')); $say('RÉPARÉ', 'verrou d\'installation recréé'); } else $say('PROBLÈME', 'verrou d\'installation absent'); }
            else $say('ok', 'verrou d\'installation présent');
            if (!$miss && !(int) val('SELECT COUNT(*) FROM admins')) $say('PROBLÈME', 'aucun compte administrateur');
            $parts = glob(STORAGE . '/backups/*.part') ?: [];
            if ($parts) { if ($repair) { foreach ($parts as $p) @unlink($p); $say('RÉPARÉ', count($parts) . ' fichier(s) de sauvegarde interrompue supprimé(s)'); } else $say('PROBLÈME', count($parts) . ' fichier(s) de sauvegarde interrompue (--reparer les supprime)'); }
            foreach (['sessions', 'logs', 'backups', 'justificatifs'] as $d) if (!is_dir(STORAGE . "/$d")) { if ($repair) { mkdir(STORAGE . "/$d", 0750, true); $say('RÉPARÉ', "dossier $d recréé"); } else $say('PROBLÈME', "dossier $d absent"); }
            $man = backup_manifests();
            $last = $man ? reset($man) : null;
            if (!$last) $say('PROBLÈME', 'aucune sauvegarde');
            elseif (time() - $last['mtime'] > 36 * 3600) $say('PROBLÈME', 'dernière sauvegarde trop ancienne (' . date('Y-m-d H:i', $last['mtime']) . ') : la tâche de nuit tourne-t-elle ?');
            else $say('ok', 'dernière sauvegarde : ' . date('Y-m-d H:i', $last['mtime']));
            if ($last && !empty($last['files_error'])) $say('PROBLÈME', 'fichiers non sauvegardés : ' . $last['files_error']);
            out($bad ? "  → $bad problème(s) à traiter." : '  → tout est en ordre.');
            exit($bad ? 1 : 0);
        }
    }

    // ---- côté « centre » : un processus par institut ----
    $run = function (string $slug, array $args, array $env = []): array {
        $res = spawn_php(array_merge([__FILE__], $args, ['--institut=' . $slug]), $env);
        return $res;
    };
    $show = function (array $res) { echo $res['out']; if ($res['err'] !== '') fwrite(STDERR, $res['err']); };

    if ($cmd === 'sauvegarde:creer') {
        $targets = isset($o['tous']) ? array_column(central_instituts('actif'), 'slug') : [$rowOf($slugArg())['slug']];
        $bad = 0;
        foreach ($targets as $s) {
            $res = $run($s, ['sauvegarde-interne', '--motif=manuelle']);
            central_run_log('sauvegarde', $s, $res['code'] === 0, trim($res['out'] . $res['err']));
            out(($res['code'] === 0 ? 'OK     ' : 'ÉCHEC  ') . $s . ' : ' . str_replace("\n", ' | ', trim($res['err'] !== '' ? $res['err'] : $res['out'])));
            if ($res['code'] !== 0) $bad++;
        }
        exit($bad ? 1 : 0);
    }

    if ($cmd === 'sauvegarde:voir') {
        $r = $rowOf($slugArg());
        $res = $run($r['slug'], ['voir-interne', '--fichier=' . (string) ($o['_'][1] ?? '')]);
        $show($res);
        exit($res['code']);
    }

    if ($cmd === 'sauvegarde:restaurer') {
        $r = $rowOf($slugArg(), ['actif', 'suspendu']);
        $file = (string) ($o['_'][1] ?? '');
        if ($file === '' || !backup_valid_name($file) || !is_file($backupsDir($r['slug']) . '/' . $file)) fail("Sauvegarde introuvable. Voir : php bin/yesmou.php sauvegarde:lister {$r['slug']}");
        if (!isset($o['oui'])) {
            fwrite(STDERR, "Cette opération REMPLACE toutes les données de « {$r['slug']} » par celles de $file.\nL'état actuel est d'abord sauvegardé. Les autres instituts ne sont pas touchés.\nPour confirmer, tapez le nom de l'institut ({$r['slug']}) : ");
            if (trim((string) fgets(STDIN)) !== $r['slug']) fail('Annulé.');
        }
        $pre = $run($r['slug'], array_merge(['controle-restauration-interne', '--fichier=' . $file], isset($o['sans-fichiers']) ? ['--sans-fichiers'] : []));      // lecture seule : on ne suspend l'institut que si la sauvegarde est saine
        if ($pre['code'] !== 0) { $show($pre); fail("Restauration refusée, rien n'a été touché."); }
        $before = $r['status'];
        cq('UPDATE instituts SET status = ?, updated_at = ? WHERE slug = ?', ['suspendu', gmdate('Y-m-d H:i:s'), $r['slug']]);   // pendant la restauration, l'institut affiche « indisponible »
        try {
            $res = $run($r['slug'], array_merge(['restaurer-interne', '--fichier=' . $file], isset($o['sans-fichiers']) ? ['--sans-fichiers'] : []));
        } finally {
            if ($before === 'actif' && isset($res) && in_array($res['code'], [0, 3], true)) cq('UPDATE instituts SET status = ?, updated_at = ? WHERE slug = ?', ['actif', gmdate('Y-m-d H:i:s'), $r['slug']]);
        }
        $ok = $res['code'] === 0;
        central_run_log('restauration', $r['slug'], $ok, trim($res['out'] . $res['err']));
        central_audit('restauration', $r['slug'], $file . ($ok ? '' : ' (échec)'));
        $show($res);
        if ($ok) out($before === 'actif' ? "{$r['slug']} : de nouveau en service." : "{$r['slug']} : reste suspendu comme avant.");
        elseif ($res['code'] === 3) out("{$r['slug']} : rien n'a été modifié" . ($before === 'actif' ? ', de nouveau en service.' : '.'));
        else out("{$r['slug']} : laissé SUSPENDU par précaution. Vérifiez puis : php bin/yesmou.php institut:reactiver {$r['slug']}");
        exit($ok ? 0 : 1);
    }

    if ($cmd === 'institut:exporter') {
        $r = $rowOf($slugArg(), ['actif', 'suspendu']);
        $res = $run($r['slug'], ['exporter-interne']);
        central_run_log('export', $r['slug'], $res['code'] === 0, trim($res['out'] . $res['err']));
        if ($res['code'] === 0) central_audit('export', $r['slug']);
        $show($res);
        if ($res['code'] === 0) out('Ce fichier contient des données personnelles : à remettre à la direction, puis à supprimer du serveur.');
        exit($res['code']);
    }

    if ($cmd === 'institut:supprimer') {
        $r = $rowOf($slugArg(), ['actif', 'suspendu']);
        if (!isset($o['oui'])) {
            fwrite(STDERR, "« {$r['slug']} » ne sera plus accessible (adresse introuvable). Ses données restent sur le serveur 30 jours au moins ; on peut le remettre en service avec institut:reactiver.\nPour confirmer, tapez le nom de l'institut ({$r['slug']}) : ");
            if (trim((string) fgets(STDIN)) !== $r['slug']) fail('Annulé.');
        }
        if (!isset($o['sans-export'])) {
            $res = $run($r['slug'], ['exporter-interne']);
            if ($res['code'] !== 0) fail("L'export final a échoué, l'institut n'est PAS supprimé. " . trim($res['err'] . $res['out']) . "\nCorrigez, ou utilisez --sans-export si vous acceptez de ne pas garder d'export.");
            $show($res);
        }
        cq('UPDATE instituts SET status = ?, updated_at = ? WHERE slug = ?', ['supprime', gmdate('Y-m-d H:i:s'), $r['slug']]);
        central_audit('suppression', $r['slug'], isset($o['sans-export']) ? 'sans export' : 'avec export final');
        out("{$r['slug']} : supprimé du service. Données gardées jusqu'à la purge (php bin/yesmou.php institut:purger {$r['slug']} --oui, possible après 30 jours).");
        exit(0);
    }

    if ($cmd === 'institut:purger') {
        $r = $rowOf($slugArg(), ['supprime']);
        $days = (time() - strtotime($r['updated_at'] . ' UTC')) / 86400;
        if ($days < 30 && !isset($o['sans-delai'])) fail(sprintf("« %s » est supprimé depuis %.0f jour(s). La purge est possible après 30 jours (ou avec --sans-delai si vous êtes sûre).", $r['slug'], $days));
        if (!isset($o['oui'])) fail("La purge efface DÉFINITIVEMENT la base et les fichiers de « {$r['slug']} ». Relancez avec --oui pour confirmer.");
        $mk = central_master_key();
        $pdo = $r['db_driver'] === 'sqlite' ? new PDO('sqlite:' . $r['db_name'])
            : new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $r['db_host'] ?: 'localhost', $r['db_name']), $r['db_user'], unseal((string) $r['db_pass_enc'], $mk));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $names = array_map(fn($x) => (string) array_values($x)[0], $pdo->query($r['db_driver'] === 'sqlite' ? "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'" : 'SHOW TABLES')->fetchAll(PDO::FETCH_ASSOC));
        if ($r['db_driver'] === 'sqlite') $pdo->exec('PRAGMA foreign_keys = OFF'); else $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($names as $t) $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $t) . '`');
        unset($pdo);
        require_once APP . '/backup.php';
        rm_tree(tenant_storage_root() . '/instituts/' . $r['slug']);
        cq('UPDATE instituts SET status = ?, db_pass_enc = ?, app_key_enc = ?, updated_at = ? WHERE slug = ?', ['purge', '', '', gmdate('Y-m-d H:i:s'), $r['slug']]);
        central_audit('purge', $r['slug'], count($names) . ' table(s) supprimée(s)');
        out("{$r['slug']} : " . count($names) . ' table(s) et tous les fichiers effacés ; mot de passe de base et clé oubliés.');
        out('Il reste à supprimer la base vide et son utilisateur dans cPanel → Bases de données MySQL, et le sous-domaine dans cPanel → Domaines. Le nom d\'adresse reste réservé (jamais réattribué).');
        exit(0);
    }

    if ($cmd === 'institut:verifier') {
        $targets = $slugArg() !== '' ? [$rowOf($slugArg(), ['actif', 'suspendu', 'creation'])['slug']] : array_column(array_filter(central_instituts(), fn($r) => in_array($r['status'], ['actif', 'suspendu', 'creation'], true)), 'slug');
        $bad = 0;
        foreach ($targets as $s) {
            out($s . ' :');
            $res = $run($s, array_merge(['verifier-interne'], isset($o['reparer']) ? ['--reparer'] : []));
            echo $res['out'];
            if ($res['err'] !== '') fwrite(STDERR, '  ERREUR : ' . trim($res['err']) . "\n");
            central_run_log('verification', $s, $res['code'] === 0, trim($res['out'] . $res['err']));
            if ($res['code'] !== 0) $bad++;
        }
        out($bad ? "$bad institut(s) avec problème." : 'Tous les instituts sont en ordre.');
        exit($bad ? 1 : 0);
    }

    fail("Commande inconnue : $cmd (php bin/yesmou.php aide)", 2);
} catch (Throwable $e) {
    fail('Erreur : ' . $e->getMessage());
}
