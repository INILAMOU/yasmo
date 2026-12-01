#!/usr/bin/env php
<?php
/* Gestion des instituts en ligne de commande (mode « plusieurs instituts »). Voir docs/multi-instituts.md. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/central.php';
require_once APP . '/provision.php';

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
        out("  institut:lister                   liste les instituts");
        out("  institut:creer --slug=nom --nom=\"Nom de l'institut\" --db-name=… --db-user=… [--db-host=localhost] [--db-pass-env=VARIABLE]");
        out("                 --admin-email=… --admin-nom=… --devise=… [--fuseau=Europe/Paris] [--catalogue=vide] [--pack=neutre]");
        out("                 (--db-driver=sqlite --db-name=/chemin/fichier.sqlite pour les essais)");
        out("  institut:suspendre nom            l'institut affiche « service indisponible »");
        out("  institut:reactiver nom            le remet en service");
        out("  migrer [--institut=nom] [--continuer]   met à jour la base de chaque institut, un par un");
        exit(0);
    }
    if ($cmd === 'central:cle') { out(bin2hex(random_bytes(32))); exit(0); }
    if (tenant_mode() !== 'multi') fail("Le mode « plusieurs instituts » n'est pas configuré : copiez central.sample.php en central.php et remplissez-le.", 2);

    if ($cmd === 'central:installer') {
        central_install();
        out('Base centrale prête.');
        exit(0);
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
        if (!$r || $r['status'] === 'supprime') fail("Institut inconnu : $slug");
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

    fail("Commande inconnue : $cmd (php bin/yesmou.php aide)", 2);
} catch (Throwable $e) {
    fail('Erreur : ' . $e->getMessage());
}
