<?php
/* Installation en une page : vérifie l'hébergement, crée config.php, les tables et le premier compte administrateur. */
declare(strict_types=1);
$root = is_file(__DIR__ . '/../app/bootstrap.php') ? dirname(__DIR__) : __DIR__;
require $root . '/app/bootstrap.php';
header('Content-Type: text/html; charset=utf-8');
if (tenant_mode() === 'multi') { http_response_code(404); exit; }   // plusieurs instituts : ils se créent avec bin/yesmou.php

if (installed()) { echo 'Application déjà installée. Pour réinstaller, supprimez storage/installed.lock (vos données restent dans la base).'; exit; }

$checks = [
    ['PHP 8.1 ou plus', version_compare(PHP_VERSION, '8.1.0', '>='), 'Version actuelle : ' . PHP_VERSION],
    ['Extension PDO MySQL', extension_loaded('pdo_mysql'), ''],
    ['Extension mbstring', extension_loaded('mbstring'), ''],
    ['Extension fileinfo', extension_loaded('fileinfo'), 'Nécessaire pour vérifier les justificatifs'],
    ['Extension zip', class_exists('ZipArchive'), 'Nécessaire pour importer un fichier .xlsx'],
    ['Extension intl (conseillée)', class_exists('Normalizer'), 'Améliore la comparaison des noms accentués'],
    ['Dossier storage accessible en écriture', is_writable(STORAGE), STORAGE],
];
$blocking = array_filter($checks, fn($c) => !$c[1] && !str_contains($c[0], 'conseillée'));
$msg = '';
$configText = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$blocking) {
    $cfg = [
        'db' => ['driver' => 'mysql', 'host' => trim($_POST['db_host'] ?: 'localhost'), 'name' => trim($_POST['db_name']), 'user' => trim($_POST['db_user']), 'password' => (string) $_POST['db_pass']],
        'url' => rtrim(trim($_POST['url']), '/'), 'app_key' => bin2hex(random_bytes(32)), 'debug' => false,
    ];
    try {
        if (trim((string) ($_POST['nom_institut'] ?? '')) === '') throw new RuntimeException("Indiquez le nom de l'institut.");
        if (strlen((string) $_POST['admin_pass']) < 10) throw new RuntimeException('Le mot de passe administrateur doit faire au moins 10 caractères.');
        if (!filter_var($_POST['admin_email'], FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail administrateur invalide.');
        $pdo = new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db']['host'], $cfg['db']['name']), $cfg['db']['user'], $cfg['db']['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $configText = "<?php\nreturn " . var_export($cfg, true) . ";\n";
        $file = ROOT . '/config.php';
        if (!@file_put_contents($file, $configText)) throw new RuntimeException('config.php n\'a pas pu être écrit : copiez le texte ci-dessous dans un fichier config.php à la racine de l\'application, puis rechargez cette page.');
        @chmod($file, 0640);
        $GLOBALS['__cfg'] = $cfg;
        foreach (schema_sql('mysql') as $sql) {
            try { $pdo->exec($sql); } catch (PDOException $e) { if (!str_contains($e->getMessage(), 'Duplicate key name')) throw $e; }
        }
        $packChoice = isset(MESSAGE_PACKS[$_POST['pack'] ?? '']) ? (string) $_POST['pack'] : 'neutre';
        set_setting('pack_messages', $packChoice);
        seed_defaults();
        if (isset(CATALOGUES[$_POST['catalogue'] ?? '']) && !val('SELECT COUNT(*) FROM subjects')) apply_catalogue((string) $_POST['catalogue']);
        // Premiers réglages de l'institut (modifiables ensuite dans Paramètres → Identité).
        set_setting('nom_institut', mb_substr(trim((string) ($_POST['nom_institut'] ?? '')), 0, 120));
        if (isset(TZ_VILLES[$_POST['fuseau'] ?? ''])) set_setting('fuseau_institut', (string) $_POST['fuseau']);
        set_setting('devise_eleves', mb_substr(trim((string) ($_POST['devise'] ?? '')), 0, 8));
        foreach (BRAND_DEFAUT as $k => $v) set_setting($k, $v);
        if (!val('SELECT COUNT(*) FROM admins WHERE email = ?', [mb_strtolower($_POST['admin_email'])]))
            insert('admins', ['email' => mb_strtolower(trim($_POST['admin_email'])), 'name' => trim($_POST['admin_name']), 'password_hash' => password_hash((string) $_POST['admin_pass'], PASSWORD_DEFAULT), 'created_at' => now_utc()]);
            seed_roles();   // premier compte : Directeur
        foreach (['justificatifs', 'backups', 'logs', 'sessions'] as $d) if (!is_dir(STORAGE . "/$d")) mkdir(STORAGE . "/$d", 0750, true);
        file_put_contents(STORAGE . '/installed.lock', date('c'));
        header('Location: index.php?p=login&mode=admin');
        exit;
    } catch (Throwable $e) {
        $msg = $e instanceof PDOException ? 'Connexion à la base impossible : vérifiez le nom de la base, l\'utilisateur et le mot de passe (cPanel → Bases de données MySQL). Détail : ' . $e->getMessage() : $e->getMessage();
    }
}
$guessUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Installation · <?= PRODUCT_NAME ?></title>
<link rel="icon" href="assets/yesmou/yesmou-icone-app-32.png">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@600;700&family=Inter:wght@400;600;700;800&display=swap"><link rel="stylesheet" href="assets/app.css">
<style>:root{--brun:#0F4C45;--accent:#0F4C45;--accent-ink:#FAF8F3;--brun-2:#147A5A;--sable:#1FA37A;--sable-clair:#E3F2EC;--bg:#FAF8F3;--ink:#0F4C45;--muted:#58665F;--line:#E4DFD3;--focus:#178A66;
--f-display:"Poppins",system-ui,sans-serif;--f-body:"Inter",system-ui,sans-serif}</style></head>
<body><div class="login" style="place-items:start center"><div class="box" style="max-width:760px;text-align:left">
<img src="assets/yesmou/yesmou-logo-horizontal-clair.svg" alt="<?= PRODUCT_NAME ?>" style="width:200px">
<h2>Installation de <?= PRODUCT_NAME ?></h2>
<div class="tbl-wrap"><table><tbody><?php foreach ($checks as [$l, $ok, $d]): ?><tr><td><?= e($l) ?><br><span class="muted small"><?= e($d) ?></span></td><td class="r"><?= $ok ? '<span class="pill p-ok">OK</span>' : '<span class="pill p-bad">À corriger</span>' ?></td></tr><?php endforeach ?></tbody></table></div>
<?php if ($blocking): ?><div class="flash bad">Corrigez les points en rouge (cPanel → Sélectionner une version de PHP → Extensions), puis rechargez la page.</div><?php else: ?>
<?php if ($msg): ?><div class="flash bad"><?= e($msg) ?></div><?php endif ?>
<?php if ($configText && $msg): ?><textarea readonly style="min-height:200px;font-family:monospace"><?= e($configText) ?></textarea><?php endif ?>
<form method="post" class="form" style="grid-template-columns:repeat(auto-fill,minmax(220px,1fr))">
  <div class="wide eyebrow">Base de données (cPanel → Bases de données MySQL)</div>
  <label class="f">Serveur<input name="db_host" value="<?= e($_POST['db_host'] ?? 'localhost') ?>"></label>
  <label class="f">Nom de la base<input name="db_name" required value="<?= e($_POST['db_name'] ?? '') ?>" placeholder="moncompte_yesmou"></label>
  <label class="f">Utilisateur<input name="db_user" required value="<?= e($_POST['db_user'] ?? '') ?>"></label>
  <label class="f">Mot de passe<input name="db_pass" type="password"></label>
  <div class="wide eyebrow">Votre institut</div>
  <label class="f">Nom de l'institut<input name="nom_institut" required value="<?= e($_POST['nom_institut'] ?? '') ?>"></label>
  <label class="f">Fuseau horaire de l'institut<select name="fuseau"><?php $tzs = TZ_VILLES; uasort($tzs, fn($a, $b) => strcoll($a[0], $b[0])); foreach ($tzs as $z => [$city]): ?><option value="<?= e($z) ?>" <?= ($_POST['fuseau'] ?? 'Europe/Paris') === $z ? 'selected' : '' ?>><?= e($city) ?></option><?php endforeach ?></select></label>
  <label class="f">Devise des élèves<input name="devise" maxlength="8" required value="<?= e($_POST['devise'] ?? '') ?>" placeholder="symbole ou code : EUR, USD, DA, MAD…"></label>
  <label class="f">Catalogue de départ<select name="catalogue"><?php foreach (CATALOGUES as $k => $c): ?><option value="<?= e($k) ?>" <?= ($_POST['catalogue'] ?? 'vide') === $k ? 'selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach ?></select></label>
  <label class="f">Messages WhatsApp<select name="pack"><?php foreach (MESSAGE_PACKS as $k => $pk): ?><option value="<?= e($k) ?>" <?= ($_POST['pack'] ?? 'neutre') === $k ? 'selected' : '' ?>><?= e($pk['label']) ?></option><?php endforeach ?></select></label>
  <p class="wide muted small" style="margin:0">Logo, couleurs, polices et format des montants se règlent ensuite dans Paramètres → Identité ; matières, tarifs, listes et messages dans les autres onglets.</p>
  <div class="wide eyebrow">Adresse de l'application</div>
  <label class="f wide">Adresse publique<input name="url" required value="<?= e($_POST['url'] ?? $guessUrl) ?>"></label>
  <div class="wide eyebrow">Premier compte administrateur</div>
  <label class="f">Votre nom<input name="admin_name" required value="<?= e($_POST['admin_name'] ?? '') ?>"></label>
  <label class="f">E-mail<input name="admin_email" type="email" required value="<?= e($_POST['admin_email'] ?? '') ?>"></label>
  <label class="f">Mot de passe (10 caractères min.)<input name="admin_pass" type="password" required minlength="10"></label>
  <div class="wide"><button class="btn primary">Installer</button></div>
</form><?php endif ?>
</div></div></body></html>
