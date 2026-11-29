<?php
/* Formulaire public de candidature des nouvelles enseignantes. Lien direct, QR code ou page du site (?embed=1).
   Rien n'est créé tant que l'administration n'a pas accepté la candidature (Administration → Candidatures). */
$embed = (string) get('embed') === '1';
$done = null; $error = '';
$old = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
$v = fn(string $k, $d = '') => is_string($old[$k] ?? null) ? trim($old[$k]) : $d;
$has = fn(string $k, string $val) => in_array($val, (array) ($old[$k] ?? []), true);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ((string) post('website', '') !== '') $done = '';                                  // piège à robots
    elseif (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['_csrf'] ?? ''))) $error = 'La page était restée ouverte trop longtemps. Vos réponses sont conservées : cliquez à nouveau sur « Envoyer ma candidature ».';
    elseif (too_many_attempts()) $error = 'Trop d\'envois depuis cette connexion. Réessayez dans un moment.';
    elseif (!post('accept')) $error = 'Merci d\'accepter que l\'institut vous contacte sur WhatsApp au sujet de votre candidature.';
    else {
        try {
            $file = save_upload('file');
            application_submit($_POST, $file);
            record_failure(null, 'candidature');                                         // limite le nombre d'envois par connexion
            $done = trim((string) post('name'));
        } catch (RuntimeException $ex) { $error = $ex->getMessage(); }
    }
}
$by = [];
foreach (courses() as $c) $by[$c['subject']][] = $c;
$cb = fn(string $name, array $all, array $def = []) => implode('', array_map(fn($x) => '<label class="c"><input type="checkbox" name="' . $name . '[]" value="' . e($x) . '"' . (($old ? $has($name, (string) $x) : in_array($x, $def, true)) ? ' checked' : '') . '> <span>' . e($x) . '</span></label>', $all));
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Enseigner avec nous · <?= e(institut()) ?></title>
<link rel="icon" href="assets/favicon.png">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Mulish:wght@400;600;700;800&display=swap">
<link rel="stylesheet" href="assets/app.css?v=37">
<script src="assets/candidature.js?v=2" defer></script>
</head>
<body class="wiz-page<?= $embed ? ' is-embed' : '' ?>">
<main class="wiz-wrap">
  <?php if (!$embed): ?><header class="wiz-brand"><img class="logo-light" src="assets/logo.png" alt="<?= e(institut()) ?>"><img class="logo-dark" src="assets/logo-mark-light.png" alt="<?= e(institut()) ?>"></header><?php endif ?>
  <?php if ($done !== null): ?>
  <section class="wiz-card wiz-done" aria-live="polite">
    <h1>Candidature bien reçue<?= $done !== '' ? ', ' . e(explode(' ', $done)[0]) : '' ?></h1>
    <p class="wiz-lead">Merci de votre intérêt pour <?= e(institut()) ?>. Nous étudions votre profil et revenons vers vous sur WhatsApp, in shaa Allah. Si votre candidature est retenue, vous recevrez votre code d'accès à l'espace enseignante.</p>
  </section>
  <?php else: ?>
  <section class="wiz-card">
    <div class="wiz-head"><h1>Enseigner avec nous</h1>
      <p class="wiz-lead">Cours en ligne sur Zoom ou Google Meet : arabe, Coran, sciences islamiques… Présentez-vous en quelques minutes. Votre candidature est étudiée par l'institut avant toute création de compte.</p></div>
    <?php if ($error): ?><div class="flash bad" role="alert"><?= e($error) ?></div><?php endif ?>
    <ol class="wiz-steps" aria-label="Étapes">
      <li data-step-dot="1"><span>1</span><b>Vous</b></li>
      <li data-step-dot="2"><span>2</span><b>Enseignement</b></li>
      <li data-step-dot="3"><span>3</span><b>Disponibilités</b></li>
      <li data-step-dot="4"><span>4</span><b>Présentation</b></li>
      <li data-step-dot="5"><span>5</span><b>Contrat</b></li>
    </ol>
    <form method="post" enctype="multipart/form-data" class="wiz cand-form" id="candForm">
      <?= csrf_field() ?><div hidden><label>Ne pas remplir<input name="website" tabindex="-1" autocomplete="off"></label></div>
      <fieldset class="wiz-step"><legend>Vous</legend>
        <div class="wiz-row even"><label class="f">Prénom et nom<input name="name" required maxlength="120" autocomplete="name" value="<?= e($v('name')) ?>"></label>
          <label class="f">Pays de résidence<input name="country" maxlength="60" value="<?= e($v('country', 'Algérie')) ?>"></label></div>
        <div class="wiz-row even"><label class="f">Numéro WhatsApp, avec l'indicatif<input name="phone" required type="tel" inputmode="tel" autocomplete="tel" placeholder="+213 664 12 34 56" value="<?= e($v('phone')) ?>"></label>
          <label class="f">E-mail <small class="muted">(facultatif)</small><input type="email" name="email" autocomplete="email" value="<?= e($v('email')) ?>"></label></div>
        <div class="wiz-row even"><label class="f">Vous êtes<select name="gender"><?= options_html(['Féminin' => 'Une enseignante', 'Masculin' => 'Un enseignant'], $v('gender', 'Féminin')) ?></select></label>
          <label class="f">Langues parlées<input name="languages" maxlength="120" placeholder="Arabe, français…" value="<?= e($v('languages')) ?>"></label></div>
      </fieldset>
      <fieldset class="wiz-step"><legend>Ce que vous enseignez</legend>
        <?php foreach ($by as $s => $cs): ?><div class="wiz-q"><div class="wiz-label"><?= e($s) ?></div><div class="checks"><?php foreach ($cs as $c): ?><label class="c"><input type="checkbox" name="courses[]" value="<?= $c['id'] ?>"<?= $has('courses', (string) $c['id']) ? ' checked' : '' ?>> <span><?= e($c['name']) ?></span></label><?php endforeach ?></div></div><?php endforeach ?>
        <div class="wiz-q"><div class="wiz-label">Niveaux</div><div class="checks"><?= $cb('levels', niveaux(), niveaux()) ?></div></div>
        <div class="wiz-q"><div class="wiz-label">Public</div><div class="checks"><?= $cb('audiences', publics(), publics()) ?></div></div>
        <div class="wiz-q"><div class="wiz-label">Types de cours</div><div class="checks"><?= $cb('types', TYPES, TYPES) ?></div></div>
      </fieldset>
      <fieldset class="wiz-step"><legend>Vos disponibilités <small class="muted">(heure de l'institut)</small></legend>
        <p class="wiz-hint" style="margin:0">Touchez un raccourci pour remplir la plage, ou saisissez vos heures. Une deuxième plage est possible par jour. Les jours sans plage sont ignorés.</p>
        <div class="cd-list"><?php foreach (JOURS as $jx => $jn): ?><div class="cd" data-cd>
          <div class="cd-name"><?= e($jn) ?></div>
          <div class="cd-presets" data-presets hidden><button type="button" data-p="08:00-12:00">Matin</button><button type="button" data-p="14:00-18:00">Après-midi</button><button type="button" data-p="18:00-22:00">Soir</button></div>
          <div class="cd-slots"><?php for ($k = 0; $k < 2; $k++): $i = $jx * 2 + $k; ?><div class="cd-slot"><input type="hidden" name="d_day[]" value="<?= $jx ?>">
            <input type="time" name="d_from[]" step="900" aria-label="<?= e($jn) ?> : de" value="<?= e((string) ($old['d_from'][$i] ?? '')) ?>"><span>à</span><input type="time" name="d_to[]" step="900" aria-label="<?= e($jn) ?> : à" value="<?= e((string) ($old['d_to'][$i] ?? '')) ?>"></div><?php endfor ?></div>
        </div><?php endforeach ?></div>
      </fieldset>
      <fieldset class="wiz-step"><legend>Présentation</legend>
        <label class="f">Votre parcours, vos diplômes, votre expérience<textarea name="bio" rows="5" maxlength="2000"><?= e($v('bio')) ?></textarea></label>
        <label class="f">Diplôme ou CV <small class="muted">(facultatif · PDF ou photo, 8 Mo max.)</small><input type="file" name="file" accept=".pdf,image/jpeg,image/png,image/webp"></label>
        <label class="c accept"><input type="checkbox" name="accept" value="1" required<?= $v('accept') ? ' checked' : '' ?>> <span>J'accepte que <?= e(institut()) ?> me contacte sur WhatsApp au sujet de ma candidature.</span></label>
      </fieldset>
      <div class="wiz-actions"><button type="button" class="btn big" data-prev hidden>Retour</button><button type="button" class="btn primary big" data-next hidden>Continuer</button><button type="submit" class="btn primary big" data-submit>Envoyer ma candidature</button></div>
    </form>
  </section>
  <?php endif ?>
  <p class="wiz-foot small muted">Vos informations servent uniquement à étudier votre candidature.</p>
</main>
</body>
</html>
