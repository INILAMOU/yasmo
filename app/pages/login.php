<?php
if ($p === 'logout') {
    $wasAdmin = role() === 'admin';
    device_forget();   // « Se déconnecter » : ce téléphone n'est plus gardé
    logout();
    redirect(url('login', $wasAdmin ? ['mode' => 'admin'] : []));
}

$error = '';
$mode = get('mode', 'code');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !user() && device_restore()) redirect(login_target('admin'));   // téléphone gardé
if (get('expire') && $_SERVER['REQUEST_METHOD'] !== 'POST') $error = $mode === 'admin' ? 'Session fermée après ' . ADMIN_IDLE_MINUTES . ' minutes sans activité (ou ' . ADMIN_MAX_HOURS . ' h après la connexion), pour protéger les données. Reconnectez-vous.' : 'Votre session a expiré. Entrez de nouveau votre code personnel.';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $m = (string) post('mode');
    if (too_many_attempts()) {
        $error = 'Trop d\'essais depuis cette connexion. Réessayez dans ' . LOCK_MINUTES . ' minutes.';
        $mode = $m === 'code' ? 'code' : 'admin';
        if ($m === 'admin2fa') $mode = 'admin2fa';
    } elseif ($m === 'admin') {
        $mode = 'admin';
        $r = login_admin((string) post('email'), (string) ($_POST['password'] ?? ''));
        if ($r === 'ok') { audit('connexion'); redirect(login_target('admin')); }
        if ($r === '2fa') $mode = 'admin2fa';
        elseif ($r === 'locked') $error = 'Ce compte est bloqué ' . LOCK_MINUTES . ' minutes après plusieurs essais ratés.';
        else $error = 'E-mail ou mot de passe incorrect.';
    } elseif ($m === 'admin2fa') {
        $mode = 'admin2fa';
        $r = login_admin_2fa((string) post('otp'));
        if ($r === 'ok') { audit('connexion', 'avec double vérification'); redirect(login_target('admin')); }
        if ($r === 'expired') { $mode = 'admin'; $error = 'Délai dépassé : reprenez la connexion.'; }
        elseif ($r === 'locked') { $mode = 'admin'; unset($_SESSION['pending_admin']); $error = 'Ce compte est bloqué ' . LOCK_MINUTES . ' minutes après plusieurs essais ratés.'; }
        else $error = 'Code incorrect. Vérifiez l\'heure de votre téléphone, ou utilisez un code de secours.';
    } else {
        if (login_code((string) post('code'))) { clear_failures(); audit('connexion'); redirect(login_target(role() === 'enseignant' ? 'prof' : 'famille')); }
        record_failure(null, 'code');
        $error = 'Code incorrect. Vérifiez les 8 caractères reçus par WhatsApp.';
    }
}
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Connexion · <?= e(institut()) ?></title>
<link rel="icon" href="assets/favicon.png">
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#6E4757">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="El Anis">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Mulish:wght@400;600;700;800&display=swap">
<link rel="stylesheet" href="assets/app.css?v=31">
<script src="assets/print.js" defer></script>
</head>
<body>
<div class="login">
  <div class="box">
    <img class="logo-light" src="assets/logo.png" alt="<?= e(institut()) ?>">
    <img class="logo-dark" src="assets/logo-mark-light.png" alt="<?= e(institut()) ?>">
    <?php if ($error): ?><div class="flash bad" role="alert"><?= e($error) ?></div><?php endif ?>
    <?php if ($mode === 'admin2fa'): ?>
      <h2>Double vérification</h2>
      <p class="muted" style="margin:0">Entrez le code à 6 chiffres affiché par votre application d'authentification, ou un code de secours.</p>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="mode" value="admin2fa">
        <label class="f">Code<input class="code-input" name="otp" id="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="11" required autofocus></label>
        <button class="btn primary">Valider</button>
      </form>
      <a href="<?= url('login', ['mode' => 'admin']) ?>" class="small">Recommencer</a>
    <?php elseif ($mode === 'admin'): ?>
      <h2>Administration</h2>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="mode" value="admin">
        <label class="f">E-mail<input type="email" name="email" id="email" autocomplete="username" required value="<?= e(post('email', '')) ?>"></label>
        <label class="f">Mot de passe<input type="password" name="password" id="password" autocomplete="current-password" required></label>
        <label class="c" style="margin:4px 0 10px"><input type="checkbox" name="trust" value="1"> <span>Garder ma session sur ce téléphone (<?= TRUST_DAYS ?> jours)<br><small class="muted">Seulement sur votre téléphone personnel, protégé par un code ou une empreinte. Pas sur un ordinateur partagé.</small></span></label>
        <button class="btn primary">Se connecter</button>
      </form>
      <a href="<?= url('login') ?>" class="small">Je suis enseignant(e) ou élève</a>
    <?php else: ?>
      <h2>Votre espace</h2>
      <p class="muted" style="margin:0">Entrez le code personnel reçu par WhatsApp (8 caractères, par exemple K7MP-4XQ9).</p>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="mode" value="code">
        <label class="f">Code personnel<input class="code-input" name="code" id="code" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" maxlength="9" required autofocus></label>
        <button class="btn primary">Entrer</button>
      </form>
      <p class="small muted" style="margin:0">Pas de code ? Demandez-le à l'institut sur WhatsApp.<br><a href="<?= url('inscription') ?>">Nouvelle inscription</a> · <a href="<?= url('login', ['mode' => 'admin']) ?>">Administration</a></p>
    <?php endif ?>
  </div>
</div>
</body>
</html>
