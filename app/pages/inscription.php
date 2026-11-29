<?php
/* Formulaire public d'inscription, en 4 étapes.
   Lien direct (site, WhatsApp, réseaux, QR code) ou affiché dans une page du site (?embed=1).
   Une demande par formation (matière) ; plusieurs parties d'une même formation = une seule demande.
   Disponibilités jour par jour : moments (après el Fajr… soirée) et/ou heures précises. */
require_once APP . '/intake.php';

$embed = (string) get('embed') === '1';
$done = null;
$error = '';
$contact = $_SESSION['inscr_contact'] ?? [];
$old = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : (get('encore') ? ['phone' => $contact['phone'] ?? '', 'email' => $contact['email'] ?? '', 'parent_name' => $contact['parent_name'] ?? '', 'pour' => ($contact['parent_name'] ?? '') !== '' ? 'enfant' : ''] : []);
$v = fn(string $k, $d = '') => is_string($old[$k] ?? null) ? trim($old[$k]) : $d;
$is = fn(string $k, string $val) => (is_array($old[$k] ?? null) ? in_array($val, $old[$k], true) : (string) ($old[$k] ?? '') === $val);


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    posted_full_name();
    $forms = posted_formations();
    $dispos = posted_dispos();
    $age = (int) post('age');
    if ((string) post('website', '') !== '') {
        $done = ['name' => '', 'courses' => []];                                    // piège à robots : on fait semblant
    } elseif (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['_csrf'] ?? ''))) {
        $error = "La page était restée ouverte trop longtemps. Vos réponses sont conservées : vérifiez-les et cliquez à nouveau sur « Envoyer ma demande ».";
    } elseif (too_many_attempts()) {
        $error = 'Trop de demandes envoyées depuis cette connexion. Réessayez dans un moment ou écrivez-nous sur WhatsApp.';
    } elseif (trim((string) post('name')) === '' || trim((string) post('phone')) === '') {
        $error = "Le prénom, le nom de l'élève et le numéro WhatsApp sont obligatoires.";
    } elseif (!preg_match('/\d{6,}/', preg_replace('/\D/', '', (string) post('phone')))) {
        $error = 'Le numéro WhatsApp semble incomplet. Indiquez-le avec l\'indicatif du pays, par exemple +33 6 12 34 56 78.';
    } elseif ($age < 3 || $age > 99) {
        $error = "Merci d'indiquer l'âge de l'élève.";
    } elseif (post('gender') === 'Masculin' && age_limit() > 0 && $age > age_limit()) {
        $error = "Pour les garçons, nos cours sont ouverts jusqu'à " . age_limit() . " ans. Pour un élève plus âgé, écrivez-nous sur WhatsApp : nous vous orienterons.";
    } elseif (!$forms) {
        $error = 'Choisissez au moins une formation.';
    } elseif (!$dispos) {
        $error = 'Indiquez au moins un jour de disponibilité.';
    } elseif (!post('accept')) {
        $error = "Merci d'accepter les conditions d'inscription.";
    } else {
        $base = [
            'name' => (string) post('name'), 'first_name' => (string) post('first_name', ''), 'last_name' => (string) post('last_name', ''), 'phone' => (string) post('phone'), 'email' => (string) post('email', ''),
            'parent_name' => post('pour') === 'enfant' ? (string) post('parent_name', '') : '', 'age' => $age,
            'audience' => audience_for_age($age), 'gender' => in_array(post('gender'), GENRES, true) ? post('gender') : null,
            'wish_text' => (string) post('wish_text', ''), 'tz' => (string) post('tz'), 'trial' => trials_on_form() && post('trial'),
        ] + dispos_base($dispos);
        [, $labels] = create_requests_for($forms, $base, 'Inscription en ligne');
        record_failure(null, 'inscription');                                         // compte les envois (limite par connexion)
        $_SESSION['inscr_contact'] = ['phone' => $base['phone'], 'email' => $base['email'], 'parent_name' => $base['parent_name']];
        $done = ['name' => $base['name'], 'courses' => $labels];
        $old = [];
    }
}



header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Inscription · <?= e(institut()) ?></title>
<meta name="description" content="Demande d'inscription aux cours en ligne de <?= e(institut()) ?> : arabe, Coran, sciences islamiques, anglais, darija.">
<link rel="icon" href="assets/favicon.png">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Mulish:wght@400;600;700;800&display=swap">
<link rel="stylesheet" href="assets/app.css?v=31">
<script src="assets/dispo.js?v=1" defer></script>
<script src="assets/inscription.js?v=6" defer></script>
</head>
<body class="wiz-page<?= $embed ? ' is-embed' : '' ?>">
<main class="wiz-wrap">
  <?php if (!$embed): ?>
  <header class="wiz-brand">
    <img class="logo-light" src="assets/logo.png" alt="<?= e(institut()) ?>"><img class="logo-dark" src="assets/logo-mark-light.png" alt="<?= e(institut()) ?>">
  </header>
  <?php endif ?>

  <?php if ($done !== null): ?>
  <section class="wiz-card wiz-done" aria-live="polite">
    <div class="wiz-check" aria-hidden="true"><svg viewBox="0 0 24 24" width="30" height="30"><path d="M5 12.5l4.2 4.2L19 7" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
    <h1>Demande bien reçue<?= $done['name'] !== '' ? ', ' . e(explode(' ', $done['name'])[0]) : '' ?></h1>
    <?php if ($done['courses']): ?><p class="wiz-lead">Formation<?= count($done['courses']) > 1 ? 's' : '' ?> demandée<?= count($done['courses']) > 1 ? 's' : '' ?> : <b><?= e(implode(' · ', $done['courses'])) ?></b>.</p><?php endif ?>
    <ol class="wiz-next">
      <li><b>Nous cherchons l'enseignant(e)</b> et le créneau qui correspondent à vos disponibilités.</li>
      <li><b>Vous recevez une proposition sur WhatsApp</b>, avec le montant du forfait, très bientôt in shaa Allah.</li>
      <li><b>Vous confirmez par le paiement</b>, et les cours commencent en visio (Zoom ou Google Meet).</li>
    </ol>
    <div class="wiz-actions center">
      <a class="btn primary big" href="<?= e(url('inscription', ['encore' => 1] + ($embed ? ['embed' => 1] : []))) ?>">Inscrire une autre personne</a>
    </div>
    <p class="small muted center" style="margin:0">Frère, sœur, parent : vos coordonnées seront déjà remplies.</p>
  </section>

  <?php else: ?>
  <section class="wiz-card">
    <div class="wiz-intro">
      <span class="ornament" aria-hidden="true"></span>
      <h1>Demande d'inscription</h1>
      <p class="wiz-lead">Cours en ligne (Zoom ou Google Meet), avec des enseignant(e)s diplômé(e)s. Répondez en quelques minutes : nous vous proposons un créneau sur WhatsApp.</p>
    </div>

    <ol class="wiz-steps" aria-label="Étapes">
      <li data-step-dot="1"><span>1</span><b>L'élève</b></li>
      <li data-step-dot="2"><span>2</span><b>Formations</b></li>
      <li data-step-dot="3"><span>3</span><b>Disponibilités</b></li>
      <li data-step-dot="4"><span>4</span><b>Contact</b></li>
    </ol>

    <?php if ($error): ?><div class="flash bad" role="alert" id="wizError"><?= e($error) ?></div><?php endif ?>

    <form method="post" class="wiz" id="wiz" novalidate data-age-max-garcons="<?= age_limit() ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="tz" id="tz" value="<?= e($v('tz')) ?>">
      <div hidden><label>Ne pas remplir<input name="website" tabindex="-1" autocomplete="off"></label></div>

      <fieldset class="wiz-step" data-step="1">
        <legend>L'élève</legend>
        <div class="wiz-q">
          <div class="wiz-label" id="lblPour">L'inscription est pour</div>
          <div class="chs two" role="radiogroup" aria-labelledby="lblPour">
            <?= chip_input('radio', 'pour', 'moi', '<b>Moi-même</b><small>Je suis l\'élève</small>', !$is('pour', 'enfant'), ' required') ?>
            <?= chip_input('radio', 'pour', 'enfant', '<b>Mon enfant</b><small>ou un proche dont je m\'occupe</small>', $is('pour', 'enfant')) ?>
          </div>
        </div>
        <div class="wiz-row even">
          <label class="f">Prénom de l'élève<input name="first_name" required maxlength="80" autocomplete="given-name" value="<?= e($v('first_name')) ?>"></label>
          <label class="f">Nom de l'élève<input name="last_name" required maxlength="80" autocomplete="family-name" value="<?= e($v('last_name')) ?>"></label>
        </div>
        <div class="wiz-row">
          <label class="f">Âge<input type="number" name="age" min="3" max="99" required inputmode="numeric" value="<?= e($v('age')) ?>"></label>
          <div class="wiz-q">
            <div class="wiz-label" id="lblGenre">Genre</div>
            <div class="chs two compact" role="radiogroup" aria-labelledby="lblGenre">
              <?php foreach (GENRES as $g) echo chip_input('radio', 'gender', $g, $g, $is('gender', $g), ' required') ?>
            </div>
          </div>
        </div>
        <p class="wiz-hint">Le genre nous permet de proposer une enseignante ou un enseignant adapté.</p>
      </fieldset>

      <fieldset class="wiz-step" data-step="2">
        <legend>Formations</legend>
        <p class="wiz-hint" style="margin:0">Cochez une ou plusieurs formations. Dans une même formation, vous pouvez cocher plusieurs parties : elles sont travaillées <b>ensemble, dans les mêmes séances</b>.</p>
        <?= formations_fields($old) ?>
      </fieldset>

      <fieldset class="wiz-step" data-step="3">
        <legend>Disponibilités</legend>
        <p class="wiz-hint" style="margin:0">Cochez chaque jour possible, puis ses moments <b>ou</b> des heures précises. Heures <b>chez vous</b> : nous faisons la conversion. Plus vous donnez de possibilités, plus vite nous trouvons un créneau.</p>
        <?= dispos_fields($old) ?>
        <label class="f">Précisions <small class="muted">(facultatif)</small><textarea name="wish_text" maxlength="250" rows="2" placeholder="Ex. : juste après la prière du Fajr, pas pendant les vacances scolaires…"><?= e($v('wish_text')) ?></textarea></label>
      </fieldset>

      <fieldset class="wiz-step" data-step="4">
        <legend>Contact</legend>
        <label class="f" data-parent-field>Nom du parent<input name="parent_name" maxlength="120" autocomplete="name" value="<?= e($v('parent_name')) ?>"></label>
        <label class="f">Numéro WhatsApp, avec l'indicatif du pays<input name="phone" required type="tel" inputmode="tel" autocomplete="tel" placeholder="+33 6 12 34 56 78" value="<?= e($v('phone')) ?>"></label>
        <p class="wiz-hint">Toutes nos propositions et confirmations passent par WhatsApp.</p>
        <label class="f">E-mail <small class="muted">(facultatif)</small><input type="email" name="email" autocomplete="email" value="<?= e($v('email')) ?>"></label>
        <?= trial_checkbox($is('trial', '1')) ?>
        <div class="wiz-recap" id="recap" hidden></div>
        <label class="c accept"><input type="checkbox" name="accept" value="1" required<?= $is('accept', '1') ? ' checked' : '' ?>> <span>J'accepte les conditions d'inscription<?= frais() > 0 ? ', dont les frais d\'inscription de ' . money_short(frais()) . ' payés une seule fois par élève' : '' ?>.</span></label>
      </fieldset>

      <div class="wiz-actions">
        <button type="button" class="btn big" data-prev hidden>Retour</button>
        <button type="button" class="btn primary big" data-next hidden>Continuer</button>
        <button type="submit" class="btn primary big" data-submit>Envoyer ma demande</button>
      </div>
    </form>
  </section>
  <?php endif ?>

  <p class="wiz-foot small muted">Vos informations servent uniquement à organiser vos cours avec <?= e(institut()) ?>.</p>
</main>
</body>
</html>
