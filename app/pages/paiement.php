<?php
/* Page publique « Envoyer mon justificatif de paiement » : lien personnel reçu avec la proposition de créneau (sans compte ni code).
   Elle ne montre que la formation, le créneau, le montant et les coordonnées de paiement de la demande, jamais de numéro de téléphone. */
$t = (string) get('t', '');
$r = pay_request($t);
$err = '';
$sent = false;
if ($r && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        pay_submit($r, (string) post('method'));
        $sent = true;
        $r = pay_request($t);
    } catch (RuntimeException $e) { $err = $e->getMessage(); }
}
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex');
$o = $r ? ((json_decode((string) $r['options'], true) ?: [])[(int) $r['choice']] ?? null) : null;
$off = $r ? (int) $r['offset_min'] : 0;
$frais = $r && fee_due(request_student($r)) ? frais() : 0;
$total = $r ? request_amount($r) + $frais : 0;
$expired = $r && hold_days() > 0 && !request_hold_state($r)['active'];
$pay = $r ? (trim((string) setting('coordonnees_paiement', '')) ?: (string) setting('modalites_paiement', '')) : '';
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<title>Justificatif de paiement · <?= e(institut()) ?></title>
<link rel="icon" href="assets/favicon.png">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Mulish:wght@400;600;700;800&display=swap">
<link rel="stylesheet" href="assets/app.css?v=46">
<script src="assets/app.js?v=25" defer></script>
</head>
<body class="wiz-page">
<main class="wiz-wrap">
  <header class="wiz-brand">
    <img class="logo-light" src="assets/logo.png" alt="<?= e(institut()) ?>"><img class="logo-dark" src="assets/logo-mark-light.png" alt="<?= e(institut()) ?>">
  </header>
  <section class="wiz-card">
  <?php if (!$r): ?>
    <h1>Lien non valable</h1>
    <p class="wiz-lead">Ce lien n'est plus actif : l'inscription est peut-être déjà validée. Écrivez-nous sur WhatsApp si vous avez un doute.</p>
  <?php elseif ($sent || $r['status'] === DEM_VERIF): ?>
    <h1>Justificatif bien reçu</h1>
    <p class="wiz-lead">Merci <?= e(first_name($r)) ?>, barak Allahou fikoum. Nous vérifions le paiement et vous écrivons sur WhatsApp pour confirmer l'inscription, in shaa Allah.</p>
  <?php elseif ($expired): ?>
    <h1>Proposition expirée</h1>
    <p class="wiz-lead">Le créneau n'est plus réservé. Écrivez-nous sur WhatsApp : nous vous en proposons un nouveau.</p>
  <?php else: ?>
    <h1>Envoyer mon justificatif</h1>
    <p class="wiz-lead">Demande <b><?= e($r['code']) ?></b> · <?= e($r['course_label']) ?> (<?= e(mb_strtolower($r['type'])) ?>)</p>
    <?php if ($r['status'] === DEM_REFUS): ?><div class="flash bad" role="alert">Le justificatif précédent n'a pas pu être validé (montant ou paiement introuvable). Envoyez-en un nouveau.</div><?php endif ?>
    <?php if ($err): ?><div class="flash bad" role="alert"><?= e($err) ?></div><?php endif ?>
    <?php if ($o): ?>
    <div>
      <b><?= e($o['nom'] ?? '') ?></b>
      <ul style="margin:6px 0 0;padding-left:18px">
        <?php foreach (($o['slots'] ?? []) as $s): ?><li><?= e(JOURS[(int) $s['jour']] . ' à ' . hfr((int) $s['debut'] + $off)) ?><?= $off ? ' (votre heure)' : '' ?></li><?php endforeach ?>
      </ul>
    </div>
    <?php endif ?>
    <p style="margin:0">Montant à régler : <b><?= e(money($total)) ?></b><?= $frais ? ' (dont ' . e(money($frais)) . " de frais d'inscription)" : '' ?></p>
    <?php if ($pay !== ''): ?>
    <div>
      <b>Coordonnées de paiement</b>
      <div style="display:flex;flex-direction:column;gap:8px;margin-top:8px">
      <?php foreach (array_values(array_filter(array_map('trim', preg_split('/\R/u', $pay)), fn($l) => $l !== '')) as $line):
          $lab = ''; $val = $line;
          if (preg_match('/^([^:]{1,40}):\s*(.+)$/u', $line, $m)) { $lab = trim($m[1]); $val = $m[2]; } ?>
        <div><?= $lab !== '' ? '<span class="muted">' . e($lab) . ' :</span> ' : '' ?><b style="word-break:break-all"><?= e($val) ?></b></div>
      <?php endforeach ?>
      </div>
    </div>
    <?php endif ?>
    <form method="post" enctype="multipart/form-data" class="form">
      <?= csrf_field() ?>
      <label class="f">Mode de paiement<select name="method"><?= options_html(modes_paiement(), $r['method'] ?: 'Virement') ?></select></label>
      <label class="f">Justificatif (photo ou PDF, 8 Mo maximum)<input type="file" name="proof" accept="image/*,application/pdf" required></label>
      <button class="btn primary big">Envoyer le justificatif</button>
    </form>
  <?php endif ?>
  </section>
</main>
</body>
</html>
