<?php
/* Éléments d'interface partagés. */

function pill(string $s): string
{
    $map = [ST_PREVUE => 'p-info', ST_FAITE => 'p-ok', ST_ABSENT => 'p-warn', ST_JUSTIF => 'p-mute', ST_REPORTEE => 'p-mute', ST_ANNULEE => 'p-mute', TR_ABSENT => 'p-warn',
        DEM_NOUVELLE => 'p-info', DEM_PROPOSE => 'p-warn', DEM_VERIF => 'p-warn', DEM_REFUS => 'p-bad', DEM_ATTENTE => 'p-bad', DEM_INSCRITE => 'p-ok', DEM_CLASSEE => 'p-mute',
        'Payé' => 'p-ok', 'Partiel' => 'p-warn', 'Impayé' => 'p-bad', 'Actif' => 'p-ok', 'Active' => 'p-ok', 'Inactif' => 'p-mute', 'Terminée' => 'p-mute', 'Suspendue' => 'p-warn', 'Clôturé' => 'p-mute'];
    return '<span class="pill ' . ($map[$s] ?? 'p-mute') . '">' . e($s) . '</span>';
}
function chip_class(string $status): string
{
    return 's-' . ([ST_PREVUE => 'prevue', ST_FAITE => 'faite', ST_ABSENT => 'absence', ST_JUSTIF => 'reportee', ST_REPORTEE => 'reportee', ST_ANNULEE => 'annulee', TR_ABSENT => 'absence'][$status] ?? 'prevue');
}
/** Jours de la semaine pour une liste déroulante : la valeur envoyée est le numéro du jour (0 = lundi … 6 = dimanche). */
function jours_options($selected = null): string
{
    $h = '';
    foreach (JOURS as $i => $j) $h .= '<option value="' . $i . '"' . ($selected !== null && $selected !== '' && (int) $selected === $i ? ' selected' : '') . '>' . e($j) . '</option>';
    return $h;
}
function options_html(array $values, $selected = null, bool $blank = false): string
{
    $h = $blank ? '<option value="">—</option>' : '';
    foreach ($values as $k => $v) {
        $key = is_int($k) && array_is_list($values) ? $v : $k;
        $h .= '<option value="' . e($key) . '"' . ((string) $selected === (string) $key ? ' selected' : '') . '>' . e($v) . '</option>';
    }
    return $h;
}
/** Sépare le retour écrit par l'enseignante des traces ajoutées par l'application (annulation de pointage…). */
function trial_note_split(string $notes): array
{
    $mine = []; $sys = [];
    foreach (preg_split('/\R/', $notes) as $l) {
        if (trim($l) === '') continue;
        if (preg_match('/^(Pointage « .+ » annulé le |Tarif changé en « )/u', trim($l))) $sys[] = trim($l); else $mine[] = $l;
    }
    return [trim(implode("\n", $mine)), implode("\n", $sys)];
}
/* ---------- pagination des listes ---------- */
const PAGE_SIZE = 30;
/** Paramètres d'adresse sans les valeurs vides, mais en gardant « 0 » (filtre « Sans essai », enseignante 0…). */
function qs(array $p): array { return array_filter($p, fn($v) => $v !== null && $v !== '' && $v !== false); }
/** Découpe une liste en pages : [lignes de la page, total, page, nombre de pages]. Page lue dans ?pg=. */
function page_slice(array $list, int $size = PAGE_SIZE, string $key = 'pg'): array
{
    $total = count($list);
    $pages = max(1, (int) ceil($total / $size));
    $pg = min($pages, max(1, (int) get($key, 1)));
    return [array_slice($list, ($pg - 1) * $size, $size, true), $total, $pg, $pages];
}
/** Barre « Précédent · Page 2 sur 7 · Suivant » ; les filtres de la page sont gardés. */
function pager(int $total, int $pg, int $pages, string $route, array $params, string $noun = 'éléments', string $key = 'pg'): string
{
    $h = '<nav class="pager" aria-label="Pages"><span class="muted small">' . $total . ' ' . e($noun) . '</span>';
    if ($pages > 1) {
        $link = fn($n, $lbl, $on) => $on ? '<a class="btn small" href="' . url($route, qs([$key => $n] + $params)) . '">' . $lbl . '</a>' : '<span class="btn small" aria-disabled="true">' . $lbl . '</span>';
        $h .= $link($pg - 1, '‹ Précédent', $pg > 1) . '<span class="small">Page ' . $pg . ' sur ' . $pages . '</span>' . $link($pg + 1, 'Suivant ›', $pg < $pages);
    }
    return $h . '</nav>';
}
function copy_box(string $id, string $text, string $tel = '', array $track = []): string
{
    // message masqué : on l'envoie ou on le copie ; « Voir le message » le déplie au besoin
    // $track = ['rid' => demande, 'kind' => type, 'info' => …] : l'envoi est noté sur la demande (étiquette, réponse attendue)
    $tr = $track && !empty($track['rid']) ? ' data-track="' . e($track['kind']) . '" data-rid="' . (int) $track['rid'] . '" data-info="' . e((string) ($track['info'] ?? '')) . '" data-csrf="' . e(csrf_token()) . '"' : '';
    $h = '<div class="msgbox"' . $tr . '><div class="row">';
    if ($tel && function_exists('can_contacts') && !can_contacts()) $tel = '';
    if ($tel) $h .= '<a class="btn primary small" href="' . e(wa_link($tel, $text)) . '" target="_blank" rel="noopener">Envoyer sur WhatsApp</a>';
    $h .= '<button type="button" class="btn small" data-copy="' . e($id) . '">Copier le message</button></div>';
    return $h . '<details class="msgview"><summary>Voir le message</summary><pre class="msg" id="' . e($id) . '">' . e($text) . '</pre></details></div>';
}

function layout(string $title, string $content, array $nav = [], string $current = ''): void
{
    $u = user();
    $flash = flash();
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($title) ?> · <?= e(institut()) ?></title>
<link rel="icon" href="assets/favicon.png">
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#6E4757">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="El Anis">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:wght@500;600;700&family=Mulish:wght@400;500;600;700;800&family=Amiri:wght@400;700&display=swap">
<link rel="stylesheet" href="assets/app.css?v=46">
<script src="assets/app.js?v=25" defer></script>
<script src="assets/dispo.js?v=1" defer></script>
</head>
<body>
<header class="top">
  <a class="brand" href="index.php"><img class="logo-light" src="assets/logo-mark.png" alt=""><img class="logo-dark" src="assets/logo-mark-light.png" alt=""><span><b><?= e(institut()) ?></b><small><?= e(['admin' => 'Administration', 'enseignant' => 'Espace enseignant', 'famille' => 'Espace famille'][$u['role'] ?? ''] ?? '') ?></small></span></a>
  <?php if ($nav):
      $curLabel = '';
      foreach ($nav as [$key, $label, $badge]) if ($current === $key) $curLabel = $label;
      $badges = array_sum(array_map(fn($n) => (int) $n[2], $nav)); ?>
    <button type="button" class="menu-btn" data-menu aria-controls="rail" aria-expanded="false"><span class="menu-ico" aria-hidden="true"></span>Menu<?= $curLabel ? '<span class="menu-cur"> · ' . e($curLabel) . '</span>' : '' ?><?= $badges ? '<span class="badge">' . $badges . '</span>' : '' ?></button>
  <?php endif ?>
  <?php if ($u): ?><div class="who"><span class="muted"><?= e($u['label']) ?><?= ($u['role'] ?? '') === 'admin' && function_exists('admin_role') && !is_director() ? ' · ' . e(admin_role()['name']) : '' ?></span><form method="post" action="<?= url('logout') ?>" class="inline"><?= csrf_field() ?><button class="btn small">Se déconnecter</button></form></div><?php endif ?>
</header>
<div class="shell">
  <nav class="rail" id="rail" aria-label="Modules">
    <?php foreach ($nav as [$key, $label, $badge]): ?>
      <a href="<?= url($key) ?>" <?= $current === $key ? 'aria-current="page"' : '' ?>><span class="lbl"><?= e($label) ?></span><?php if ($badge): ?><span class="badge"><?= (int) $badge ?></span><?php elseif (isset(NAV_AR[$key])): ?><span class="ar" lang="ar"><?= NAV_AR[$key] ?></span><?php endif ?></a>
    <?php endforeach ?>
    <div class="rail-foot"><img src="assets/logo-mark-light.png" alt=""><span><?= e(institut()) ?></span></div>
  </nav>
  <main><div class="wrap">
    <?php if (setting('donnees_demo', '0') === '1'): ?><div class="flash demo" role="note"><b>Données de démonstration.</b> Tout est fictif<?= ($u['role'] ?? '') === 'admin' ? ' : avant la mise en service, videz-les dans <a href="' . url('admin/import') . '">Paramètres → Sources des demandes → Ouvrir la reprise</a>' : '' ?>.</div><?php endif ?>
    <?php foreach ($flash as [$k, $m]): ?><div class="flash <?= e($k) ?>" role="status"><?= e($m) ?></div><?php endforeach ?>
    <?= $content ?>
  </div></main>
</div>
</body>
</html>
<?php
}

/** Noms arabes discrets des rubriques principales (menu). */
const NAV_AR = ['prof/aide' => 'مساعدة', 'admin' => 'الرئيسية', 'admin/demandes' => 'الطلبات', 'admin/planning' => 'الجدول', 'admin/absences' => 'الغياب', 'admin/eleves' => 'الطلاب', 'admin/groupes' => 'المجموعات', 'admin/salaires' => 'الأجور',
    'prof' => 'أسبوعي', 'prof/eleves' => 'طلابي', 'prof/supports' => 'الدروس', 'prof/disponibilites' => 'أوقاتي', 'prof/heures' => 'ساعاتي', 'prof/devoirs' => 'الواجبات', 'prof/absences' => 'غياباتي', 'famille/devoirs' => 'الواجبات', 'famille/supports' => 'الدروس', 'famille' => 'فضائي', 'famille/seances' => 'الحصص', 'famille/paiements' => 'المدفوعات'];

function head_block(string $title, string $intro = '', string $actions = ''): string
{
    return '<div class="head"><div><span class="ornament"></span><h2>' . e($title) . '</h2>' . ($intro ? '<p>' . $intro . '</p>' : '') . '</div>' . ($actions ? '<div class="row">' . $actions . '</div>' : '') . '</div>';
}

/** Date et heure locales (Alger) d'un horodatage enregistré en UTC. */
function fdt(?string $utc): string { if (!$utc) return '—'; $t = strtotime($utc . ' UTC'); return date('j/m', $t) . ' à ' . date('H:i', $t); }
/* ---------- durée réelle et rapport de cours ---------- */
function session_duration_label(array $x): string
{
    $planned = (int) $x['minutes'];
    if ($x['status'] === ST_FAITE && (int) ($x['makeup_min'] ?? 0) > 0) return '<b>' . (int) $x['actual_min'] . '</b> min <span class="pill p-info" title="' . e((string) ($x['makeup_note'] ?? '')) . '">dont ' . (int) $x['makeup_min'] . ' de rattrapage</span>';
    if ($x['status'] === ST_FAITE && $x['actual_min'] !== null && (int) $x['actual_min'] !== $planned) return '<b>' . (int) $x['actual_min'] . '</b> / ' . $planned . ' min';
    return $planned . ' min';
}
function report_summary(array $x): string
{
    if ($x['status'] !== ST_FAITE) return '';
    if (!trim((string) ($x['report_content'] ?? ''))) return '<span class="pill p-warn">rapport manquant</span>';
    $t = (string) $x['report_content'];
    return ($x['report_progress'] ? pill_progress((string) $x['report_progress']) . ' ' : '') . '<span class="muted">' . e(mb_strlen($t) > 70 ? mb_substr($t, 0, 70) . '…' : $t) . '</span>';
}
function pill_progress(string $p): string
{
    return '<span class="pill ' . (['Acquis' => 'p-ok', 'En cours' => 'p-info', 'À revoir' => 'p-warn'][$p] ?? 'p-mute') . '">' . e($p) . '</span>';
}
/** Champs « durée réelle + rapport de cours » (pointage « Faite » ou correction). */
function report_fields_html(array $s, bool $required = true): string
{
    $planned = (int) $s['minutes'];
    $mk = (int) ($s['makeup_min'] ?? 0);
    $cur = (int) ($s['actual_min'] ?? $planned) - $mk;
    $opts = [];
    for ($m = $planned; $m >= 5; $m -= 5) $opts[$m] = $m === $planned ? "$m min (durée prévue)" : "$m min";
    if (!isset($opts[$cur])) $opts[$cur] = "$cur min";
    return '<div class="form">'
        . '<label class="f">Durée réelle<select name="actual_min">' . options_html($opts, $cur) . '</select></label>'
        . '<label class="f">Rattrapage en plus<select name="makeup_min">' . options_html([0 => 'Aucun', 15 => '+ 15 min', 30 => '+ 30 min', 45 => '+ 45 min', 60 => '+ 60 min'], $mk) . '</select></label>'
        . '<label class="f wide">Si rattrapage : quelle séance ratée récupérez-vous ?<input name="makeup_note" maxlength="250" value="' . e((string) ($s['makeup_note'] ?? '')) . '" placeholder="Ex. : séance du 3 novembre manquée (absence de l\'enseignante)"></label>'
        . '<label class="f">État d\'avancement<select name="progress"><option value="">—</option>' . options_html(PROGRESSIONS, (string) ($s['report_progress'] ?? '')) . '</select></label>'
        . '<label class="f wide">Contenu travaillé' . ($required ? ' (obligatoire)' : '') . '<textarea name="content" rows="3" maxlength="2000"' . ($required ? ' required' : '') . ' placeholder="Ex. : sourate Al-Mulk v. 1 à 10, règle du idgham">' . e((string) ($s['report_content'] ?? '')) . '</textarea></label>'
        . '<label class="f wide">Commentaire sur l\'avancement<textarea name="comment" rows="2" maxlength="1000" placeholder="Points forts, difficultés…">' . e((string) ($s['report_comment'] ?? '')) . '</textarea></label>'
        . '<label class="f wide">Devoirs pour la prochaine fois (facultatif)<input name="homework" maxlength="1000" value="' . e((string) ($s['report_homework'] ?? '')) . '"></label>'
        . '</div>';
}
function report_from_post(): array
{
    return ['content' => post('content', ''), 'progress' => post('progress', ''), 'comment' => post('comment', ''), 'homework' => post('homework', ''), 'makeup' => (int) post('makeup_min', 0), 'makeup_note' => post('makeup_note', '')];
}
/** Rapport commun à un groupe : ses champs si tous les élèves présents ont le même contenu, avancement et devoirs ; sinon null. */
function group_shared_report(array $rows): ?array
{
    $f = array_values(array_filter($rows, fn($x) => $x['status'] === ST_FAITE));
    if (!$f || !trim((string) $f[0]['report_content'])) return null;
    $key = fn($x) => [(string) $x['report_content'], (string) $x['report_progress'], (string) $x['report_homework']];
    foreach ($f as $x) if ($key($x) !== $key($f[0])) return null;
    return ['report_content' => $f[0]['report_content'], 'report_progress' => $f[0]['report_progress'], 'report_homework' => $f[0]['report_homework'], 'n' => count($f)];
}
/** Rapport du groupe affiché une fois, avec le commentaire individuel de l'élève dessous (s'il y en a un). */
function report_group_view(array $sh, array $x): string
{
    return '<div class="small"><p style="margin:0 0 4px"><b>Rapport du groupe</b> <span class="muted">(' . (int) $sh['n'] . ' élève(s) présent(s))</span></p>'
        . ($sh['report_progress'] ? '<p style="margin:0 0 4px">Avancement : ' . pill_progress((string) $sh['report_progress']) . '</p>' : '')
        . '<p style="margin:0 0 4px"><b>Contenu :</b> ' . nl2br(e((string) $sh['report_content'])) . '</p>'
        . ($sh['report_homework'] ? '<p style="margin:0 0 4px"><b>Devoirs :</b> ' . e((string) $sh['report_homework']) . '</p>' : '')
        . ($x['report_comment'] ? '<p style="margin:6px 0 0"><b>Commentaire individuel :</b> ' . nl2br(e((string) $x['report_comment'])) . '</p>' : '') . '</div>';
}
/** Rapport complet en lecture (fiche de la séance, espace famille). */
function report_view(array $x): string
{
    if (!trim((string) ($x['report_content'] ?? '')) && !$x['report_comment'] && !$x['report_homework']) return '<p class="muted small" style="margin:0">Pas de rapport.</p>';
    return '<div class="small">' . ($x['report_progress'] ? '<p style="margin:0 0 4px">Avancement : ' . pill_progress((string) $x['report_progress']) . '</p>' : '')
        . ($x['report_content'] ? '<p style="margin:0 0 4px"><b>Contenu :</b> ' . nl2br(e((string) $x['report_content'])) . '</p>' : '')
        . ($x['report_comment'] ? '<p style="margin:0 0 4px"><b>Commentaire :</b> ' . nl2br(e((string) $x['report_comment'])) . '</p>' : '')
        . ($x['report_homework'] ? '<p style="margin:0"><b>Devoirs :</b> ' . e((string) $x['report_homework']) . '</p>' : '') . '</div>';
}
/** Case « Valider sans justificatif » + motif (exigés pour un paiement à distance enregistré sans justificatif). */
function no_proof_fields(): string
{
    return '<div class="f wide no-proof"><label class="c"><input type="checkbox" name="no_proof" value="1"> Valider sans justificatif</label>'
        . '<input name="no_proof_reason" maxlength="255" placeholder="Motif, ex. : reçu par WhatsApp, famille de confiance" aria-label="Motif sans justificatif">'
        . '<small class="muted">Pour un paiement non espèces sans justificatif. Le motif est noté.</small></div>';
}

/** Liste des plages de disponibilité par jour, avec modifier (✎) et supprimer (×) ; $hidden : champs cachés communs (ex. id de l'enseignante). */
function dispo_editor(array $rows, string $hidden = '', string $addBtnClass = 'btn'): string
{
    $h = '<div class="dispo-list" id="dispo">';
    foreach (JOURS as $i => $j) {
        $h .= '<div><b>' . $j . '</b>';
        foreach ($rows as $d) if ((int) $d['weekday'] === $i) {
            $did = (int) $d['id'];
            $h .= '<span class="slot">' . hm((int) $d['start_min']) . '–' . hm((int) $d['end_min'])
                . '<button type="button" title="Modifier" aria-label="Modifier la plage" data-open="dispoEd' . $did . '">✎</button>'
                . '<form method="post" class="inline" data-keep-scroll>' . csrf_field() . $hidden . '<input type="hidden" name="act" value="dispo_del"><input type="hidden" name="dispo_id" value="' . $did . '"><button title="Supprimer" aria-label="Supprimer la plage" data-confirm="Supprimer la plage ' . JOURS[$i] . ' ' . hm((int) $d['start_min']) . '–' . hm((int) $d['end_min']) . ' ?">×</button></form></span>'
                . '<dialog id="dispoEd' . $did . '"><form method="post" data-keep-scroll>' . csrf_field() . $hidden . '<input type="hidden" name="act" value="dispo_edit"><input type="hidden" name="dispo_id" value="' . $did . '"><h3>Modifier la plage</h3>'
                . '<div class="form"><label class="f">Jour<select name="weekday">' . jours_options($i) . '</select></label><label class="f">De<input type="time" name="from" step="900" value="' . hm((int) $d['start_min']) . '" required></label><label class="f">À<input type="time" name="to" step="900" value="' . hm((int) $d['end_min']) . '" required></label></div>'
                . '<p class="muted small">Heure d\'Alger. Les cours déjà programmés ne changent pas.</p><div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Enregistrer</button></div></form></dialog>';
        }
        $h .= '</div>';
    }
    return $h . '</div><form method="post" class="form" style="margin-top:12px" data-keep-scroll>' . csrf_field() . $hidden . '<input type="hidden" name="act" value="dispo_add"><label class="f">Jour<select name="weekday">' . jours_options() . '</select></label><label class="f">De<input type="time" name="from" step="900" value="18:00" required></label><label class="f">À<input type="time" name="to" step="900" value="21:00" required></label><div class="wide"><button class="' . $addBtnClass . '">Ajouter la plage</button></div></form>';
}

/** Salle de cours d'un élève (ou d'un groupe) : outil de l'enseignante par défaut, Zoom, Google Meet, ou un autre lien. */
function room_choice_html(string $act, int $id, string $pref, string $own, string $who, string $eff, string $defaultLabel = 'Salle par défaut de l\'enseignante'): string
{
    $mode = $own !== '' ? 'lien' : (isset(ROOM_PLATFORMS[$pref]) ? $pref : '');
    $opts = ['' => $defaultLabel, 'zoom' => 'Zoom de l\'enseignante', 'meet' => 'Google Meet de l\'enseignante', 'lien' => 'Autre lien (propre à ' . $who . ')'];
    $uid = 'rl' . $act . $id;
    return '<form method="post" class="room-choice">' . csrf_field() . '<input type="hidden" name="act" value="' . e($act) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<div class="row" style="gap:6px;flex-wrap:nowrap"><select name="room_pref" aria-label="Salle de cours de ' . e($who) . '" data-room-mode="' . $uid . '" style="flex:1;min-width:0">' . options_html($opts, $mode) . '</select>'
        . '<button class="btn small">OK</button></div>'
        . '<input name="zoom_link" id="' . $uid . '" type="url" value="' . e($own) . '" placeholder="Collez le lien : https://…" aria-label="Lien propre à ' . e($who) . '" style="width:100%;margin-top:6px"' . ($mode === 'lien' ? '' : ' hidden') . '></form>'
        . ($eff ? '<div style="margin-top:4px">' . zoom_button($eff, 'Rejoindre sur Zoom', 'btn small primary') . '</div>' : '<p class="small muted" style="margin:4px 0 0">Aucun lien : l\'enseignante doit renseigner sa salle de cours.</p>');
}
/** Enregistre le choix de salle d'un élève ou d'un groupe. */
function room_choice_save(string $table, int $id): string
{
    $mode = (string) post('room_pref');
    if ($mode === 'lien') {
        $link = clean_meeting_link((string) post('zoom_link'));
        if ($link === '') throw new RuntimeException('Collez le lien à utiliser, ou choisissez la salle de l\'enseignante.');
        update($table, $id, ['zoom_link' => $link, 'room_pref' => null]);
        return 'Lien propre enregistré (' . platform_name($link) . ').';
    }
    update($table, $id, ['zoom_link' => null, 'room_pref' => isset(ROOM_PLATFORMS[$mode]) ? $mode : null]);
    return isset(ROOM_PLATFORMS[$mode]) ? 'Cours sur ' . ROOM_PLATFORMS[$mode] . ', avec le lien de l\'enseignante.' : 'Salle par défaut de l\'enseignante.';
}
/** Salle de cours d'un élève (enseignante et administration). */
function enr_zoom_form(array $e, string $hiddenId = ''): string
{
    return room_choice_html('enr_zoom', (int) $e['id'], (string) ($e['room_pref'] ?? ''), (string) ($e['zoom_link'] ?? ''), 'cet élève', zoom_link_for((int) $e['id']), ($e['group_id'] ?? null) ? 'Salle du groupe' : 'Salle par défaut de l\'enseignante');
}
/** « Ma salle de cours » : liens Zoom et Google Meet de l'enseignante et outil par défaut. */
function teacher_room_form(array $t, string $act = 'room_save'): string
{
    $pref = (string) ($t['room_pref'] ?? '') === 'meet' ? 'meet' : 'zoom';
    return '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="' . e($act) . '">' . ($act !== 'room_save' ? '<input type="hidden" name="id" value="' . (int) $t['id'] . '">' : '')
        . '<label class="f wide">Lien Zoom <small class="muted">(Zoom → Réunions → Salle de réunion personnelle → Copier l\'invitation)</small><input name="zoom_link" type="url" value="' . e((string) ($t['zoom_link'] ?? '')) . '" placeholder="https://us05web.zoom.us/j/1234567890?pwd=…"></label>'
        . '<div class="wide">' . room_test_button($act === 'room_save' ? url('prof/tester', ['k' => 'zoom']) : url('admin/tester', ['id' => (int) $t['id'], 'k' => 'zoom']), (string) ($t['zoom_link'] ?? '')) . '</div>'
        . '<label class="f wide">Lien Google Meet <small class="muted">(Google Agenda → événement récurrent → « Ajouter la visioconférence Google Meet »)</small><input name="meet_link" type="url" value="' . e((string) ($t['meet_link'] ?? '')) . '" placeholder="https://meet.google.com/abc-defg-hij"></label>'
        . '<div class="wide">' . room_test_button($act === 'room_save' ? url('prof/tester', ['k' => 'meet']) : url('admin/tester', ['id' => (int) $t['id'], 'k' => 'meet']), (string) ($t['meet_link'] ?? '')) . '</div>'
        . '<div class="wide"><span class="small"><b>Outil par défaut pour mes élèves</b></span><div class="row" style="gap:16px;margin-top:4px">'
        . implode('', array_map(fn($k, $l) => '<label class="c"><input type="radio" name="room_pref" value="' . $k . '"' . ($pref === $k ? ' checked' : '') . '> <span>' . $l . '</span></label>', array_keys(ROOM_PLATFORMS), ROOM_PLATFORMS)) . '</div>'
        . '<p class="small muted" style="margin:6px 0 0">Bon à savoir : Zoom gratuit coupe chaque réunion à 40 minutes ; Google Meet gratuit laisse un cours à deux durer jusqu\'à 24 h (60 minutes à partir de 3 personnes). Vous pouvez choisir un autre outil pour un élève ou un groupe précis dans « Mes élèves ».</p></div>'
        . '<div class="wide"><button class="btn primary">Enregistrer ma salle de cours</button></div></form>';
}
/** Enregistre la salle d'une enseignante (par elle-même ou par l'administration). */
function teacher_room_save(int $tid, array $in): string
{
    $z = clean_meeting_link((string) ($in['zoom_link'] ?? ''), 'zoom');
    $m = clean_meeting_link((string) ($in['meet_link'] ?? ''), 'meet');
    $pref = ($in['room_pref'] ?? '') === 'meet' ? 'meet' : 'zoom';
    if ($pref === 'meet' && $m === '' && $z !== '') $pref = 'zoom';
    if ($pref === 'zoom' && $z === '' && $m !== '') $pref = 'meet';
    update('teachers', $tid, ['zoom_link' => $z ?: null, 'meet_link' => $m ?: null, 'room_pref' => $pref]);
    audit('salle_cours', teacher_name($tid) . ' · ' . ROOM_PLATFORMS[$pref]);
    return ($z || $m) ? 'Salle de cours enregistrée : vos élèves rejoignent le cours sur ' . ROOM_PLATFORMS[$pref] . ' par défaut.' : 'Liens retirés : vos élèves n\'ont plus de bouton « Rejoindre ».';
}

/** Liste de supports (fichier ou lien) ; $delAct : action de suppression si l'utilisateur peut supprimer. */
/** Supports regroupés par collection (note « Collection : … ») : chaque collection est repliée ; sans collection ou moins de 8 supports : liste simple. */
function supports_grouped(array $list, ?callable $canDelete = null, string $empty = 'Aucun support pour le moment.', ?callable $extra = null): string
{
    $groups = []; $other = [];
    foreach ($list as $s) {
        if (str_starts_with((string) $s['note'], 'Collection : ')) $groups[substr($s['note'], 13)][] = $s; else $other[] = $s;
    }
    if (!$groups || count($list) < 8) return supports_list($list, $canDelete, $empty, $extra);
    ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
    $h = '';
    foreach ($groups as $name => $xs) {
        $xs = array_map(fn($s) => ['note' => null] + $s, $xs);   // la collection est déjà dans l'en-tête du groupe
        $h .= '<details class="sup-coll"><summary><b>' . e((string) $name) . '</b> <span class="muted small">' . count($xs) . ' livre(s)</span></summary>' . supports_list($xs, $canDelete, $empty, $extra) . '</details>';
    }
    if ($other) $h .= '<details class="sup-coll"><summary><b>Autres supports</b> <span class="muted small">' . count($other) . '</span></summary>' . supports_list($other, $canDelete, $empty, $extra) . '</details>';
    return $h;
}
function supports_list(array $list, ?callable $canDelete = null, string $empty = 'Aucun support pour le moment.', ?callable $extra = null): string
{
    if (!$list) return '<p class="muted small" style="margin:0">' . e($empty) . '</p>';
    $ico = fn($s) => $s['file_path'] ? (str_starts_with((string) $s['mime'], 'audio/') ? '🎧' : (str_starts_with((string) $s['mime'], 'image/') ? '🖼️' : '📄')) : '🔗';
    $h = '<ul class="sup-list">';
    foreach ($list as $s) {
        $href = $s['file_path'] ? url('fichier', ['sup' => $s['id']]) : (string) $s['url'];
        $h .= '<li><span class="sup-ico" aria-hidden="true">' . $ico($s) . '</span><span><a href="' . e($href) . '" target="_blank" rel="noopener">' . e($s['title']) . '</a>'
            . ($s['note'] ? '<small>' . e($s['note']) . '</small>' : '') . '<small class="muted">' . ($s['scope'] === 'groupe' ? 'pour le groupe · ' : '') . e(date('d/m/Y', strtotime($s['created_at'] . ' UTC'))) . ($s['size'] ? ' · ' . round($s['size'] / 1048576, 1) . ' Mo' : '') . '</small></span>';
        if ($s['scope'] === 'formation' && $s['author_role'] === 'enseignant' && $s['author_id']) $h .= '<small class="muted">proposé par ' . e(teacher_title((int) $s['author_id']) . ' ' . explode(' ', trim(teacher_name((int) $s['author_id'])))[0]) . '</small>';
        if ($extra) $h .= $extra($s);
        if ($canDelete && $canDelete($s)) $h .= '<form method="post" class="inline" data-keep-scroll>' . csrf_field() . '<input type="hidden" name="act" value="support_del"><input type="hidden" name="support_id" value="' . (int) $s['id'] . '"><button class="btn small ghost danger" data-confirm="Supprimer « ' . e($s['title']) . ' » ?">Supprimer</button></form>';
        $h .= '</li>';
    }
    return $h . '</ul>';
}
/** Formulaire d'ajout d'un support (fichier ou lien). */
function support_form(array $hidden, bool $groupChoice = false): string
{
    $h = '<form method="post" enctype="multipart/form-data" class="form" data-keep-scroll>' . csrf_field() . '<input type="hidden" name="act" value="support_add">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    return $h . '<label class="f wide">Titre<input name="title" maxlength="255" required placeholder="Ex. : Résumé de la leçon, fiche d\'exercices, livre…"></label>'
        . '<label class="f">Fichier (10 Mo max.)<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.mp3,.m4a,.ogg,.wav,.doc,.docx,.pptx"></label>'
        . '<label class="f">ou lien (Google Drive, YouTube…)<input name="url" type="url" placeholder="https://…"></label>'
        . '<label class="f wide">Note (facultatif)<input name="note" maxlength="500" placeholder="Ex. : pages 4 à 9, à revoir avant le prochain cours"></label>'
        . ($groupChoice ? '<label class="c wide"><input type="checkbox" name="for_group" value="1"> Pour tout le groupe</label>' : '')
        . '<div class="wide"><button class="btn primary">Ajouter le support</button></div></form>';
}

/* ---------- devoirs ---------- */
function hw_pill(array $s): string
{
    if ($s['status'] === HW_AFAIRE && !empty($s['due_date']) && $s['due_date'] < today()) return '<span class="pill p-bad">En retard</span>';
    return '<span class="pill ' . ($s['status'] === HW_AFAIRE ? 'p-warn' : ($s['status'] === HW_RENDU ? 'p-info' : 'p-ok')) . '">' . e($s['status']) . '</span>';
}
/** Fichier d'un devoir ou d'un rendu : lecteur audio pour un enregistrement, lien sinon. */
function hw_file_html(string $kind, int $id, ?string $mime, string $label = 'Ouvrir le fichier'): string
{
    $u = url('fichier', [$kind => $id]);
    if ($mime && (str_starts_with($mime, 'audio/') || $mime === 'video/webm')) return '<audio controls preload="none" src="' . $u . '" style="width:100%;max-width:360px;display:block;margin:4px 0"></audio>';
    if ($mime && str_starts_with($mime, 'image/')) return '<a href="' . $u . '" target="_blank" rel="noopener"><img src="' . $u . '" alt="" style="max-width:220px;max-height:160px;border-radius:8px;display:block;margin:4px 0"></a>';
    return '<a href="' . $u . '" target="_blank" rel="noopener">' . e($label) . '</a>';
}
/** Formulaire de rendu (famille) : texte, fichier, ou enregistrement direct au micro (récitation). */
function hw_submit_form(array $s): string
{
    return '<form method="post" enctype="multipart/form-data" class="form hw-submit">' . csrf_field() . '<input type="hidden" name="act" value="hw_submit"><input type="hidden" name="id" value="' . (int) $s['id'] . '">'
        . '<label class="f wide">Message pour l\'enseignante <span class="muted small">(facultatif)</span><textarea name="note" rows="2" maxlength="2000">' . e((string) $s['note']) . '</textarea></label>'
        . '<div class="wide rec" data-recorder><button type="button" class="btn small" data-rec-start>🎙 Enregistrer au micro</button><button type="button" class="btn small primary" data-rec-stop hidden>■ Arrêter</button><span class="muted small" data-rec-status></span><audio controls hidden data-rec-audio style="width:100%;max-width:360px"></audio></div>'
        . '<label class="f wide">Ou joindre un fichier <span class="muted small">(photo, PDF, audio · 10 Mo)</span><input type="file" name="file" accept="image/*,application/pdf,audio/*,.m4a,.mp3,.ogg,.webm"></label>'
        . '<div class="wide row"><button class="btn primary">' . ($s['status'] === HW_AFAIRE ? 'Rendre le devoir' : 'Rendre à nouveau') . '</button></div></form>';
}

/* ---------- notifications sur cet appareil ---------- */
/** Encadré « Notifications » : activer / tester / désactiver sur l'appareil utilisé, avec l'aide pour l'iPhone. Le script (app.js) l'affiche selon l'état de l'appareil. */
/** Bandeau en haut de l'espace famille ou enseignante : installer l'application, puis activer les notifications. */
function onboarding_html(string $who, bool $home): string
{
    $video = $who === 'famille' ? url('famille/aide') : url('prof/aide');
    return '<div class="panel onboard" data-onboard-install data-csrf="' . e(csrf_token()) . '" hidden>'
        . '<div class="ob-android" hidden><h3>📲 Installez l\'application</h3><p class="small" style="margin:0 0 8px">Une icône sur votre téléphone, l\'espace s\'ouvre directement, et vous recevez les rappels avant chaque cours.</p><div class="row"><button type="button" class="btn primary small" data-ob-install>Installer l\'application</button><button type="button" class="btn small ghost" data-ob-later>Plus tard</button></div></div>'
        . '<div class="ob-ios" hidden><h3>📲 Installez l\'application sur votre iPhone</h3><ol class="small" style="margin:0 0 8px;padding-left:20px"><li>Dans <b>Safari</b>, touchez <b>Partager</b> (le carré avec une flèche vers le haut).</li><li>Choisissez <b>Sur l\'écran d\'accueil</b>, puis <b>Ajouter</b>.</li><li>Ouvrez l\'application depuis la nouvelle icône, puis activez les notifications.</li></ol><div class="row"><a class="btn small" href="' . $video . '">Voir la vidéo d\'aide</a><button type="button" class="btn small ghost" data-ob-later>Plus tard</button></div></div>'
        . '<div class="ob-other" hidden><h3>📲 Installez l\'application</h3><p class="small" style="margin:0 0 8px">Ouvrez le menu du navigateur (⋮ ou ⋯) puis choisissez <b>Installer l\'application</b> ou <b>Ajouter à l\'écran d\'accueil</b>. Ensuite, ouvrez l\'application depuis son icône.</p><div class="row"><a class="btn small" href="' . $video . '">Voir la vidéo d\'aide</a><button type="button" class="btn small ghost" data-ob-later>Plus tard</button></div></div>'
        . '</div>' . notif_card($who, !$home);
}
function notif_card(string $who, bool $onboard = false): string
{
    if (!push_available() || setting('notifications', '1') !== '1') return '';
    try { [, $pub] = vapid_keys(); } catch (Throwable $e) { return ''; }
    $min = reminder_minutes();
    $what = match ($who) {
        'famille' => ($min ? "un rappel $min minutes avant chaque cours, " : '') . 'les nouveaux devoirs, les commentaires de l\'enseignante et les absences',
        'enseignant' => ($min ? "un rappel $min minutes avant chaque cours, " : '') . 'les devoirs rendus et la réponse à vos demandes d\'absence',
        default => 'les nouvelles demandes d\'inscription, les demandes d\'absence et les justificatifs reçus',
    };
    return '<div class="panel notif-card' . ($onboard ? ' onboard' : '') . '" data-notif' . ($onboard ? ' data-onboard' : '') . ' data-vapid="' . e($pub) . '" data-csrf="' . e(csrf_token()) . '" hidden>'
        . '<div class="notif-off"><h3>Notifications sur ce téléphone</h3><p class="small" style="margin:0 0 8px">Recevez ' . e($what) . '.</p>'
        . '<div class="row"><button type="button" class="btn primary small" data-notif-on>Activer les notifications</button><span class="muted small" data-notif-msg></span></div></div>'
        . '<div class="notif-ios" hidden><h3>Notifications sur iPhone</h3><p class="small" style="margin:0">Installez d\'abord l\'application : dans Safari, touchez <b>Partager</b> (le carré avec une flèche), puis <b>Sur l\'écran d\'accueil</b>. Ouvrez ensuite l\'application depuis la nouvelle icône et revenez ici pour activer les notifications.</p></div>'
        . '<div class="notif-on" hidden><p class="small" style="margin:0">🔔 Notifications activées sur cet appareil. <button type="button" class="linklike" data-notif-test>Envoyer un test</button> · <button type="button" class="linklike" data-notif-off>Désactiver</button> <span class="muted" data-notif-msg2></span></p></div>'
        . '<div class="notif-denied" hidden><p class="small" style="margin:0">Les notifications sont bloquées pour ce site. Autorisez-les dans les réglages du navigateur (cadenas à côté de l\'adresse), puis rechargez la page.</p></div>'
        . '</div>';
}

/** Semaine d'une enseignante en grille (heures × jours) : disponibilités, séances, essais, créneaux réservés, absences.
 *  $admin : les blocs mènent aux fiches et chaque demi-heure libre propose une inscription directe pré-remplie. Heure d'Alger. */
function week_calendar_html(int $tid, string $monday, bool $admin): string
{
    $days = array_map(fn($i) => add_days($monday, $i), range(0, 6));
    $av = rows('SELECT weekday, start_min, end_min FROM availabilities WHERE teacher_id = ? ORDER BY weekday, start_min', [$tid]);
    $ses = rows('SELECT s.id, s.date, s.start_min, s.minutes, s.status, st.name, e.group_id, g.code gcode, c.name cn FROM sessions s JOIN students st ON st.id = s.student_id JOIN enrollments e ON e.id = s.enrollment_id JOIN courses c ON c.id = e.course_id LEFT JOIN class_groups g ON g.id = e.group_id
        WHERE s.teacher_id = ? AND s.date BETWEEN ? AND ? AND s.status NOT IN (?, ?) ORDER BY s.date, s.start_min, st.name', [$tid, $monday, $days[6], ST_REPORTEE, ST_ANNULEE]);
    $tr = rows('SELECT id, date, start_min, minutes, status, name FROM trials WHERE teacher_id = ? AND date BETWEEN ? AND ? AND status <> ?', [$tid, $monday, $days[6], ST_ANNULEE]);
    $abs = rows('SELECT start_date, end_date, reason, kind FROM absences WHERE ((kind = ? AND teacher_id = ?) OR kind = ?) AND start_date <= ? AND end_date >= ?', [ABS_ENS, $tid, ABS_FERM, $days[6], $monday]);
    $holds = array_values(array_filter(request_holds(), fn($h) => $h['tid'] === $tid));
    $items = array_fill(0, 7, []);
    $grp = [];
    foreach ($ses as $s) {
        $i = (int) round((strtotime($s['date']) - strtotime($monday)) / 86400);
        $k = $s['group_id'] && $s['status'] !== ST_JUSTIF ? 'g' . $s['group_id'] . '|' . $s['date'] . '|' . $s['start_min'] : 's' . $s['id'];
        if (isset($grp[$k])) { $items[$i][$grp[$k]]['who'][] = $s['name']; if ($s['status'] === ST_PREVUE) $items[$i][$grp[$k]]['cls'] = chip_class(ST_PREVUE); continue; }
        $items[$i][] = ['start' => (int) $s['start_min'], 'len' => (int) $s['minutes'], 'who' => [$s['name']], 'what' => $s['cn'] . ($s['gcode'] ? ' · ' . $s['gcode'] : ''),
            'cls' => chip_class($s['status']) . ($s['status'] === ST_PREVUE && $s['date'] < today() ? ' late' : ''), 'href' => $admin ? url('admin/seance', ['id' => $s['id']]) : '', 'st' => $s['status']];
        $grp[$k] = array_key_last($items[$i]);
    }
    foreach ($tr as $t) { $i = (int) round((strtotime($t['date']) - strtotime($monday)) / 86400); $items[$i][] = ['start' => (int) $t['start_min'], 'len' => (int) $t['minutes'], 'who' => [$t['name']], 'what' => 'Séance d\'essai', 'cls' => 'essai ' . chip_class($t['status']), 'href' => $admin ? url('admin/essais') . '#ess' . $t['id'] : '', 'st' => $t['status']]; }
    foreach ($holds as $h) foreach ($h['slots'] as $sl) {
        $j = (int) ($sl['jour'] ?? $sl[0] ?? -1); $st = (int) ($sl['debut'] ?? $sl[1] ?? 0);
        if ($j < 0 || $j > 6) continue;
        $dup = array_filter($items[$j], fn($x) => $x['start'] === $st);
        if (!$dup) $items[$j][] = ['start' => $st, 'len' => (int) ($sl['duree'] ?? $h['min']), 'who' => [$h['name']], 'what' => 'Réservé (' . $h['code'] . ')', 'cls' => 'hold', 'href' => $admin ? url('admin/demandes', ['id' => $h['req']]) : '', 'st' => 'Réservé'];
    }
    // plage horaire affichée : des disponibilités et des séances, arrondie à l'heure
    $mins = array_merge(array_column($av, 'start_min'), ...array_map(fn($d) => array_column($d, 'start'), $items));
    $maxs = array_merge(array_column($av, 'end_min'), ...array_map(fn($d) => array_map(fn($x) => $x['start'] + $x['len'], $d), $items));
    $from = $mins ? (int) floor(min($mins) / 60) * 60 : 8 * 60;
    $to = $maxs ? (int) ceil(max($maxs) / 60) * 60 : 20 * 60;
    if ($to - $from < 4 * 60) $to = min(24 * 60, $from + 4 * 60);
    $k = 1.1; $H = (int) round(($to - $from) * $k);
    $px = fn(int $m) => round(($m - $from) * $k, 1);
    $h = '<div class="cal-wrap"><div class="cal" style="--cal-h:' . $H . 'px"><div class="cal-col cal-hours"><div class="cal-head"></div><div class="cal-body">';
    for ($m = $from; $m < $to; $m += 60) $h .= '<span style="top:' . $px($m) . 'px">' . hm($m) . '</span>';
    $h .= '</div></div>';
    foreach ($days as $i => $d) {
        $off = array_filter($abs, fn($a) => $a['start_date'] <= $d && $a['end_date'] >= $d);
        $h .= '<div class="cal-col' . ($d === today() ? ' today' : '') . '"><div class="cal-head"><b>' . J3[$i] . '</b> ' . (int) substr($d, 8) . '/' . (int) substr($d, 5, 2) . '</div><div class="cal-body">';
        for ($m = $from; $m < $to; $m += 60) $h .= '<i class="cal-line" style="top:' . $px($m) . 'px"></i>';
        foreach ($av as $a) if ((int) $a['weekday'] === $i) {
            $h .= '<div class="cal-av" style="top:' . $px((int) $a['start_min']) . 'px;height:' . round(((int) $a['end_min'] - (int) $a['start_min']) * $k, 1) . 'px" title="Disponible ' . hm((int) $a['start_min']) . '–' . hm((int) $a['end_min']) . '"></div>';
            if ($admin && !$off && $d >= today()) for ($m = (int) $a['start_min']; $m + 30 <= (int) $a['end_min']; $m += 30) {
                $busy = array_filter($items[$i], fn($x) => $m < $x['start'] + $x['len'] && $x['start'] < $m + 30);
                if (!$busy) $h .= '<a class="cal-free" style="top:' . $px($m) . 'px;height:' . round(30 * $k, 1) . 'px" href="' . e(url('admin/inscrire', ['ens' => $tid, 'jour' => $i, 'heure' => hm($m)])) . '" title="Libre le ' . mb_strtolower(JOURS[$i]) . ' à ' . hm($m) . ' : inscrire un élève à cette heure"><span>+ ' . hm($m) . '</span></a>';
            }
        }
        if ($off) $h .= '<div class="cal-off" title="' . e(implode(' · ', array_column($off, 'reason'))) . '"><span>' . e(reset($off)['kind'] === ABS_FERM ? 'Institut fermé' : 'Absente') . '</span></div>';
        usort($items[$i], fn($a, $b) => $a['start'] <=> $b['start']);
        foreach ($items[$i] as $x) {
            $tag = $x['href'] ? 'a' : 'div';
            $h .= '<' . $tag . ($x['href'] ? ' href="' . e($x['href']) . '"' : '') . ' class="cal-ev ' . e($x['cls']) . '" style="top:' . $px($x['start']) . 'px;height:' . max(18, round($x['len'] * $k, 1) - 2) . 'px" title="' . e(hm($x['start']) . '–' . hm($x['start'] + $x['len']) . ' · ' . implode(', ', $x['who']) . ' · ' . $x['what'] . ' · ' . $x['st']) . '">'
                . '<b>' . hm($x['start']) . '</b> ' . e(implode(', ', $x['who'])) . '<small>' . e($x['what']) . '</small></' . $tag . '>';
        }
        $h .= '</div></div>';
    }
    $h .= '</div></div><div class="legend cal-legend"><span><i class="lg cal-l-av"></i>disponible</span><span><i class="lg prevue"></i>prévue</span><span><i class="lg fait"></i>faite</span><span><i class="lg abs"></i>absence</span><span><i class="lg essai"></i>essai</span><span><i class="lg cal-l-hold"></i>réservé (proposition envoyée)</span>'
        . ($admin ? '<span>« + » : heure libre, cliquez pour inscrire</span>' : '') . '</div>';
    return $h;
}

/** Coordonnées de paiement de l'institut (Paramètres → Réglages) pour l'espace famille, chaque valeur avec « Copier ». */
function pay_coords_html(string $ref = ''): string
{
    $raw = trim((string) setting('coordonnees_paiement', ''));
    if ($raw === '') return '<p class="small" style="margin:0">Paiement : ' . e((string) setting('modalites_paiement', '')) . '. Demandez les coordonnées à l\'institut sur WhatsApp.</p>';
    $h = '<div class="pay-coords"><b>Coordonnées pour le paiement</b><dl>'; $i = 0;
    foreach (preg_split('/\R/', $raw) as $l) {
        $l = trim(ltrim(trim($l), '-•* '));
        if ($l === '') continue;
        $i++;
        if (preg_match('/^([^:]{1,40}):\s*(.+)$/u', $l, $m)) $h .= '<dt>' . e(trim($m[1])) . '</dt><dd><span id="pc' . $i . '" class="num">' . e(trim($m[2])) . '</span> <button type="button" class="btn small ghost" data-copy="pc' . $i . '">Copier</button></dd>';
        else $h .= '<dd class="full">' . e($l) . '</dd>';
    }
    if ($ref !== '') $h .= '<dt>Référence à indiquer</dt><dd><span id="pcref" class="num">' . e($ref) . '</span> <button type="button" class="btn small ghost" data-copy="pcref">Copier</button></dd>';
    return $h . '</dl><p class="small muted" style="margin:6px 0 0">Après le paiement, joignez la capture ou le reçu : l\'institut vérifie et confirme.</p></div>';
}

/** Lien entre une séance reportée et sa séance de remplacement : « reportée au … » ou « remplace la séance du … ». $link : page de fiche (admin/seance) ou null. */
function report_link_note(array $s, ?string $link = null): string
{
    if (($s['status'] ?? '') === ST_REPORTEE) {
        $r = row('SELECT id, date, start_min FROM sessions WHERE rescheduled_from = ? ORDER BY id LIMIT 1', [(int) $s['id']]);
        $t = $r ? 'reportée au ' . fd($r['date']) . ' à ' . hm((int) $r['start_min']) : 'reportée (nouvelle date non enregistrée)';
        if ($r && $link) $t = '<a href="' . url($link, ['id' => $r['id']]) . '">' . $t . '</a>';
    } elseif (!empty($s['rescheduled_from'])) {
        $o = row('SELECT id, date, start_min FROM sessions WHERE id = ?', [(int) $s['rescheduled_from']]);
        if (!$o) return '';
        $t = 'remplace la séance du ' . fd($o['date']) . ' à ' . hm((int) $o['start_min']);
        if ($link) $t = '<a href="' . url($link, ['id' => $o['id']]) . '">' . $t . '</a>';
    } else return '';
    $reason = ($s['status'] ?? '') === ST_REPORTEE && !empty($s['reason']) ? ' · ' . e((string) $s['reason']) : '';
    return '<br><span class="small muted">↪ ' . (str_starts_with($t, '<a') ? $t : e($t)) . $reason . '</span>';
}
