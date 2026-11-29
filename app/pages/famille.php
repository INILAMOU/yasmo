<?php
require_once APP . '/intake.php';
$u = require_role('famille');
$fid = (int) $u['id'];
$fam = row('SELECT * FROM families WHERE id = ?', [$fid]);
$sub = explode('/', $p)[1] ?? '';
$sub = $sub ?: 'accueil';
$members = rows('SELECT * FROM students WHERE family_id = ? ORDER BY name', [$fid]);
$memberIds = array_map(fn($s) => (int) $s['id'], $members);
$in = $memberIds ? implode(',', $memberIds) : '0';

/** Bouton « Justifier » d'une séance décomptée comme absence (30 derniers jours), ou l'état de la justification envoyée. */
function justify_button(array $s, array $sent): string
{
    if ($s['status'] !== ST_ABSENT || $s['date'] < add_days(today(), -30)) return '';
    foreach ($sent as $r) if ((int) $r['enrollment_id'] === (int) $s['eid'] && $r['start_date'] <= $s['date'] && $r['end_date'] >= $s['date'])
        return ' <span class="pill ' . ($r['status'] === AR_OK ? 'p-ok' : ($r['status'] === AR_REFUS ? 'p-bad' : 'p-warn')) . '" title="' . e((string) $r['decision_note']) . '">Justification ' . mb_strtolower($r['status']) . '</span>';
    return ' <button type="button" class="btn small ghost" data-open="just' . $s['id'] . '">Justifier</button><dialog id="just' . $s['id'] . '"><form method="post" class="form" enctype="multipart/form-data">' . csrf_field()
        . '<input type="hidden" name="act" value="justify"><input type="hidden" name="id" value="' . $s['id'] . '"><h3 class="wide">Justifier l\'absence du ' . fd($s['date']) . '</h3>'
        . '<label class="f wide">Motif<select name="reason">' . options_html(ABS_MOTIFS, 'Maladie') . '</select></label>'
        . '<label class="f wide">Explication<input name="justif_note" maxlength="300" placeholder="Ex. : fièvre, certificat joint"></label>'
        . '<label class="f wide">Justificatif <span class="muted small">(photo ou PDF)</span><input type="file" name="proof" accept="image/*,application/pdf"></label>'
        . '<p class="wide muted small" style="margin:0">Si l\'institut accepte, la séance est reportée en fin de forfait au lieu d\'être décomptée.</p>'
        . '<div class="wide row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Envoyer</button></div></form></dialog>';
}
/** « Demander un changement » d'un cours (créneau ou enseignante), ou l'état de la dernière demande. */
function family_change_widget(array $e, int $fid = 0): string
{
    $last = last_family_change((int) $e['id']);
    $recent = $last && $last['decided_at'] && strtotime($last['decided_at'] . ' UTC') > time() - 14 * 86400;
    if ($last && $last['status'] === SR_ATTENTE) return '<p class="pill p-info wrap" style="margin:0">Demande de changement ' . ($last['kind'] === 'enseignant' ? "d'enseignante" : 'de créneau') . ' envoyée le ' . e(fdt($last['created_at'])) . ' : en attente de réponse</p>';
    $h = '';
    if ($recent && $last['status'] === SR_OK) $h .= '<p class="pill p-ok wrap" style="margin:0">Changement accepté : ' . e(slots_text(json_decode((string) $last['slots'], true) ?: [])) . ' à partir du ' . fd((string) $last['from_date']) . '</p>';
    if ($recent && $last['status'] === SR_REFUS) $h .= '<p class="pill p-bad wrap" style="margin:0">Réponse de l\'institut à votre demande : ' . e(($last['admin_reason'] && (int) $last['family_id'] === $fid) ? $last['admin_reason'] : 'demande non acceptée') . '</p>';   // la réponse écrite à une famille n'est pas montrée à l'autre famille du binôme
    $d = 'chg' . (int) $e['id'];
    $days = ''; foreach (JOURS as $j => $lbl) $days .= '<label class="c"><input type="checkbox" name="days[]" value="' . $j . '"> ' . e($lbl) . '</label>';
    return $h . '<div><button type="button" class="btn small ghost" data-open="' . $d . '">Demander un changement</button></div>'
        . '<dialog id="' . $d . '"><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="change_req"><input type="hidden" name="id" value="' . (int) $e['id'] . '">'
        . '<h3 class="wide">Demander un changement · ' . e($e['sn']) . '</h3>'
        . ($e['group_id'] ? '<p class="wide small muted" style="margin:0">Ce cours est partagé avec un autre élève : l\'institut demandera aussi l\'accord de l\'autre famille.</p>' : '')
        . '<fieldset class="wide" style="border:0;padding:0;margin:0"><legend class="small"><b>Que souhaitez-vous changer ?</b></legend>'
        . '<label class="c"><input type="radio" name="kind" value="creneau" checked> Les jours et heures du cours</label><label class="c"><input type="radio" name="kind" value="enseignant"> L\'enseignante</label></fieldset>'
        . '<fieldset class="wide" style="border:1px solid var(--line);border-radius:10px;padding:8px 12px"><legend class="small">Nouveaux jours et heures (à votre heure)</legend><div class="row" style="flex-wrap:wrap;gap:8px">' . $days . '</div>'
        . '<div class="row" style="gap:8px;margin-top:6px"><label class="f">Entre<input type="time" name="start" value="17:00"></label><label class="f">et<input type="time" name="end" value="20:00"></label></div></fieldset>'
        . '<fieldset class="wide" style="border:1px solid var(--line);border-radius:10px;padding:8px 12px"><legend class="small">Changement d\'enseignante</legend>'
        . '<label class="f">Motif<select name="reason_cat"><option value="">— choisir —</option>' . options_html(CH_MOTIFS, '') . '</select></label>'
        . '<label class="c"><input type="checkbox" name="keep_slots" value="1" checked> Garder les mêmes jours et heures si possible</label>'
        . '<p class="small muted" style="margin:4px 0 0">Votre motif reste confidentiel : il n\'est pas transmis à l\'enseignante.</p></fieldset>'
        . '<label class="f">À partir du<input type="date" name="from" min="' . add_days(today(), 1) . '" value="' . add_days(today(), 7) . '"></label>'
        . '<label class="f wide">Précisions <span class="muted small">(facultatif)</span><input name="reason" maxlength="300"></label>'
        . '<div class="wide row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Envoyer la demande</button></div></form></dialog>';
}
function family_enrollment(int $eid, string $in): ?array
{
    return row("SELECT e.*, c.name cn, c.subject_id, t.name tn, st.name sn FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = e.teacher_id JOIN students st ON st.id = e.student_id WHERE e.id = ? AND e.student_id IN ($in)", [$eid]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    posted_full_name();   // « Prénom » + « Nom » → nom complet
    try {
        switch (post('act')) {
            case 'ticket_new':
                if (!module_on('tickets')) throw new RuntimeException('Les tickets ne sont pas activés.');
                ticket_daily_check('famille', $fid, true, !empty($_FILES['file']['name']));
                $tkid = ticket_create('famille', $fid, $_POST, save_upload('file'));
                flash('Ticket envoyé : nous vous répondons ici. Vous serez prévenu par notification.');
                redirect(url('famille/tickets', ['id' => $tkid]));
            case 'ticket_reply':
                if (!module_on('tickets')) throw new RuntimeException('Les tickets ne sont pas activés.');
                ticket_daily_check('famille', $fid, false, !empty($_FILES['file']['name']));
                ticket_requester_reply((int) post('id'), 'famille', $fid, (string) post('body'), save_upload('file'));
                flash('Message envoyé.');
                redirect(url('famille/tickets', ['id' => (int) post('id')]));
            case 'leave':
                $e = family_enrollment((int) post('id'), $in);
                if (!$e || $e['status'] !== 'Active') throw new RuntimeException('Inscription introuvable.');
                $res = record_student_leave((int) $e['id'], (string) post('from'), (string) post('to'), (string) post('reason'), 'famille');
                $more = '';
                // prévenu trop tard mais absence justifiée (certificat…) : demande à l'institut de reporter quand même
                if ($res['absent'] > 0 && (post('justified') || (($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)))
                    $more = ' ' . family_justify_absence((int) $e['id'], $fid, (string) post('from'), (string) post('to'), (string) post('reason'), (int) $res['id']);
                elseif ($res['absent'] > 0 && trim((string) post('reason')) !== '') {
                    auto_absence_request((int) $e['id'], $fid, (string) post('from'), (string) post('to'), (string) post('reason'), (int) $res['id']);
                    $more = ' Le motif a été transmis à l\'institut, qui décide de reporter ou non la séance.';
                }
                flash($res['message'] . ' L\'institut et l\'enseignante sont prévenus.' . $more);
                break;
            case 'justify':
                $se = row("SELECT s.* FROM sessions s WHERE s.id = ? AND s.student_id IN ($in) AND s.status = ?", [(int) post('id'), ST_ABSENT]);
                if (!$se) throw new RuntimeException('Séance introuvable.');
                if (val('SELECT 1 FROM absence_requests WHERE enrollment_id = ? AND status = ? AND start_date <= ? AND end_date >= ?', [$se['enrollment_id'], AR_ATTENTE, $se['date'], $se['date']])) throw new RuntimeException('Une justification pour cette séance est déjà en attente.');
                flash(family_justify_absence((int) $se['enrollment_id'], $fid, $se['date'], $se['date'], (string) post('reason', 'Absence justifiée'), null, true));
                break;
            case 'hw_submit':
                flash(submit_homework((int) post('id'), $fid, (string) post('note', '')));
                break;
            case 'change_req':
                flash(create_family_change((int) post('id'), $fid, (string) post('kind'), ['days' => (array) ($_POST['days'] ?? []), 'start' => post('start'), 'end' => post('end'),
                    'from' => post('from'), 'reason' => post('reason'), 'reason_cat' => post('reason_cat'), 'keep_slots' => post('keep_slots') === '1']));
                break;
            case 'renew':
                $e = family_enrollment((int) post('id'), $in);
                if (!$e || $e['status'] !== 'Active') throw new RuntimeException('Inscription introuvable.');
                $pending = val("SELECT COUNT(*) FROM requests WHERE kind = 'renouvellement' AND enrollment_id = ? AND status IN (?, ?)", [$e['id'], DEM_VERIF, DEM_PROPOSE]);
                if ($pending) throw new RuntimeException('Un renouvellement est déjà en cours de vérification.');
                $hours = round((float) str_replace(',', '.', (string) post('hours')), 2);
                check_renew_hours((int) $e['id'], $hours);
                $proof = save_upload('proof');
                if (!$proof) throw new RuntimeException('Joignez le justificatif de paiement (photo ou PDF) pour envoyer la demande.');
                $amount = round(price_for((int) $e['subject_id'], $e['type']) * $hours + enrollment_due_total((int) $e['id']), 2);   // solde dû des forfaits précédents réglé avec
                $sch = row('SELECT minutes FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$e['id']]);
                // Une demande refusée précédemment est remplacée par la nouvelle.
                q("UPDATE requests SET status = ? WHERE kind = 'renouvellement' AND enrollment_id = ? AND status = ?", [DEM_CLASSEE, $e['id'], DEM_REFUS]);
                insert_coded('requests', 'DEM', ['kind' => 'renouvellement', 'source' => 'Espace famille', 'received_at' => now_utc(), 'status' => DEM_VERIF,
                    'name' => $e['sn'], 'phone' => $fam['phone'], 'parent_name' => $fam['parent_name'], 'course_id' => $e['course_id'], 'course_label' => enr_title($e),
                    'type' => $e['type'], 'level' => $e['level'], 'sessions_week' => 1, 'minutes' => $sch['minutes'] ?? 60, 'hours' => $hours, 'discount' => 0,
                    'amount' => $amount, 'method' => in_array(post('method'), modes_paiement(), true) ? post('method') : 'Autre', 'proof_path' => $proof[0], 'proof_mime' => $proof[1],
                    'enrollment_id' => $e['id'], 'student_id' => $e['student_id'], 'family_id' => $fid, 'history' => date('d/m H:i') . ' renouvellement demandé']);
                audit('renouvellement_demande', $e['code']);
                flash("Demande et justificatif envoyés à l'institut. Vous serez prévenu(e) par WhatsApp après vérification.");
                redirect(url('famille'));
            case 'renew_multi':
                $picked = array_filter((array) ($_POST['pick'] ?? []));
                if (count($picked) < 2) throw new RuntimeException('Cochez au moins deux inscriptions, ou utilisez « Renouveler le forfait » pour une seule.');
                $items = []; $total = 0.0;
                foreach (array_keys($picked) as $eid) {
                    $e = family_enrollment((int) $eid, $in);
                    if (!$e || $e['status'] !== 'Active') throw new RuntimeException('Inscription introuvable.');
                    if (val("SELECT COUNT(*) FROM requests WHERE kind = 'renouvellement' AND enrollment_id = ? AND status IN (?, ?)", [$e['id'], DEM_VERIF, DEM_PROPOSE])) throw new RuntimeException('Un renouvellement est déjà en cours de vérification pour ' . $e['sn'] . ' (' . enr_title($e) . ').');
                    $hours = round((float) str_replace(',', '.', (string) ($_POST['hours'][$eid] ?? '')), 2);
                    check_renew_hours((int) $e['id'], $hours);
                    $amount = round(price_for((int) $e['subject_id'], $e['type']) * $hours + enrollment_due_total((int) $e['id']), 2);
                    $items[] = [$e, $hours, $amount]; $total += $amount;
                }
                $proof = save_upload('proof');
                if (!$proof) throw new RuntimeException('Joignez le justificatif de paiement (photo ou PDF) pour envoyer les demandes.');
                q("UPDATE requests SET status = ? WHERE kind = 'renouvellement' AND enrollment_id IN (" . implode(',', array_map(fn($i) => (int) $i[0]['id'], $items)) . ") AND status = ?", [DEM_CLASSEE, DEM_REFUS]);
                $codes = [];
                foreach ($items as [$e, $hours, $amount]) {
                    $sch = row('SELECT minutes FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$e['id']]);
                    $rid = insert_coded('requests', 'DEM', ['kind' => 'renouvellement', 'source' => 'Espace famille', 'received_at' => now_utc(), 'status' => DEM_VERIF,
                        'name' => $e['sn'], 'phone' => $fam['phone'], 'parent_name' => $fam['parent_name'], 'course_id' => $e['course_id'], 'course_label' => enr_title($e),
                        'type' => $e['type'], 'level' => $e['level'], 'sessions_week' => 1, 'minutes' => $sch['minutes'] ?? 60, 'hours' => $hours, 'discount' => 0,
                        'amount' => $amount, 'method' => in_array(post('method'), modes_paiement(), true) ? post('method') : 'Autre', 'proof_path' => $proof[0], 'proof_mime' => $proof[1],
                        'enrollment_id' => $e['id'], 'student_id' => $e['student_id'], 'family_id' => $fid,
                        'history' => date('d/m H:i') . ' renouvellement demandé · paiement groupé de ' . count($items) . ' inscriptions, total ' . money($total) . ' (un seul justificatif)']);
                    $codes[] = $e['code'];
                }
                audit('renouvellement_groupe', implode(', ', $codes) . ' · ' . money($total));
                flash('Demandes et justificatif envoyés à l\'institut pour ' . count($items) . ' inscriptions (total ' . money($total) . '). Vous serez prévenu(e) par WhatsApp après vérification.');
                redirect(url('famille'));
            case 'new_request':
                $forms = posted_formations();
                $dispos = posted_dispos();
                $sel = post('student');
                $base = ['name' => (string) post('name'), 'first_name' => (string) post('first_name', ''), 'last_name' => (string) post('last_name', ''), 'age' => (int) post('age') ?: null, 'gender' => in_array(post('gender'), GENRES, true) ? post('gender') : null];
                if ($sel !== 'new') {
                    $st = row("SELECT * FROM students WHERE id = ? AND id IN ($in)", [(int) $sel]);
                    if (!$st) throw new RuntimeException('Élève introuvable.');
                    $base = ['name' => $st['name'], 'first_name' => $st['first_name'], 'last_name' => $st['last_name'], 'age' => $st['age'] ?: null, 'gender' => $st['gender'] ?: null, 'audience' => $st['audience'] ?: null];
                }
                $err = trim((string) $base['name']) === '' ? "Indiquez le prénom et le nom de l'élève." : (!$forms ? 'Cochez au moins une formation.' : (!$dispos ? 'Cochez au moins un jour de disponibilité.' : ''));
                if ($err) { $_SESSION['old_post'] = $_POST; throw new RuntimeException($err); }
                $base['audience'] ??= audience_for_age($base['age'], 'Adultes');
                $base += ['phone' => $fam['phone'], 'parent_name' => $fam['parent_name'], 'email' => $fam['email'], 'family_id' => $fid,
                    'wish_text' => (string) post('wish_text', ''), 'tz' => (string) post('tz'), 'trial' => trials_on_form() && post('trial')] + dispos_base($dispos);
                [$ids] = create_requests_for($forms, $base, 'Espace famille');
                flash((count($ids) > 1 ? count($ids) . ' demandes envoyées.' : 'Demande envoyée.') . " L'institut vous propose un créneau par WhatsApp.");
                redirect(url('famille'));
            default: throw new RuntimeException('Action inconnue.');
        }
    } catch (RuntimeException $ex) { flash($ex->getMessage(), 'bad'); }
    redirect($_SERVER['HTTP_REFERER'] ?? url('famille'));
}

$hwTodo = (int) val("SELECT COUNT(*) FROM homework_submissions hs JOIN students st ON st.id = hs.student_id WHERE st.family_id = ? AND hs.status = ?", [$fid, HW_AFAIRE]);
$nav = [['famille', 'Mon espace', 0], ['famille/devoirs', 'Devoirs', $hwTodo], ['famille/supports', 'Supports', 0], ['famille/seances', 'Séances', 0], ['famille/paiements', 'Paiements', 0], ['famille/inscrire', 'Nouvelle inscription', 0], ['famille/tickets', 'Mes tickets', requester_tickets_waiting('famille', $fid)]];
$nav = array_values(array_filter($nav, fn($n) => ($n[0] !== 'famille/tickets' || module_on('tickets'))));
$current = $sub === 'accueil' ? 'famille' : 'famille/' . $sub;
$hello = explode(' ', trim((string) ($fam['parent_name'] ?: ($members[0]['name'] ?? ''))))[0];

ob_start();
echo onboarding_html('famille', $sub === '' || $sub === 'accueil');
switch ($sub) {
    case 'tickets':
        if (!module_on('tickets')) redirect(url('famille'));
        echo requester_tickets_page('famille', $fid, 'famille/tickets');
        break;
    case 'renouveler':
        $e = family_enrollment((int) get('e'), $in);
        if (!$e) { echo '<p>Inscription introuvable.</p>'; break; }
        $price = price_for((int) $e['subject_id'], $e['type']);
        $cur = current_package((int) $e['id']);
        $def = standard_hours((int) $e['id']); $stepM = hours_step_min((int) $e['id']); $dueT = enrollment_due_total((int) $e['id']);
        echo head_block('Renouveler · ' . enr_title($e), e($e['sn']) . ' · avec ' . e($e['tn']) . ', mêmes jours et horaires.');
        ?><form method="post" enctype="multipart/form-data" class="panel" style="max-width:640px;display:flex;flex-direction:column;gap:12px" data-renew data-price="<?= $price ?>" data-due="<?= $dueT ?>" data-step="<?= $stepM ?>"><?= csrf_field() ?><input type="hidden" name="act" value="renew"><input type="hidden" name="id" value="<?= $e['id'] ?>">
          <div class="form"><label class="f">Nombre d'heures<input name="hours" type="number" inputmode="decimal" min="<?= round($stepM / 60, 2) ?>" step="<?= round($stepM / 60, 2) ?>" value="<?= round($def, 2) ?>" required data-price="<?= $price ?>"></label>
            <label class="f">Prix des heures<input disabled data-amount value="<?= money($price * $def) ?>"></label>
            <p class="small muted" style="margin:0;grid-column:1/-1">Choisissez le nombre d'heures que vous souhaitez (par séances de <?= hrs($stepM / 60) ?>). Proposé : <?= hrs($def) ?>, soit environ <?= (int) setting('semaines_forfait', '4') ?> semaines de cours. <?= money($price) ?> de l'heure.</p>
            <?php if ($dueT > 0.004): ?><p class="small" style="margin:0;grid-column:1/-1"><span class="pill p-warn">Reste à régler sur les forfaits précédents : <?= money($dueT) ?></span> Il est ajouté au montant à payer.</p><?php endif ?>
            <p style="margin:0;grid-column:1/-1">Montant à payer : <b data-total><?= money($dueT + $price * $def) ?></b> <span class="small" data-partial></span></p>
            <label class="f">Payé par<select name="method"><?= options_html(modes_paiement()) ?></select></label></div>
          <?= pay_coords_html(e2ref($e)) ?>
          <label class="f">Justificatif de paiement (photo ou PDF, 8 Mo max.) — obligatoire<input type="file" name="proof" accept="image/*,application/pdf" required data-preview="prev"></label>
          <div id="prev" class="muted small">Aucun fichier joint.</div>
          <div class="row"><button class="btn primary">Envoyer la demande</button><a class="btn ghost" href="<?= url('famille') ?>">Annuler</a></div></form><?php
        break;
    case 'renouveler_groupe':
        $list = [];
        $enrG = rows("SELECT e.*, c.name cn, c.subject_id, t.name tn, st.name sn FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = e.teacher_id JOIN students st ON st.id = e.student_id WHERE e.student_id IN ($in) AND e.status = 'Active' ORDER BY st.name");
        foreach ($enrG as $e) {
            if (val("SELECT COUNT(*) FROM requests WHERE kind = 'renouvellement' AND enrollment_id = ? AND status IN (?, ?)", [$e['id'], DEM_VERIF, DEM_PROPOSE])) continue;
            $list[] = $e;
        }
        echo head_block('Renouveler plusieurs forfaits', 'Un seul paiement, un seul justificatif : cochez les inscriptions à renouveler.');
        if (count($list) < 2) { echo '<div class="panel"><p style="margin:0">Il faut au moins deux inscriptions à renouveler. <a href="' . url('famille') . '">Retour</a></p></div>'; break; }
        ?><form method="post" enctype="multipart/form-data" class="panel" style="max-width:720px;display:flex;flex-direction:column;gap:12px" data-renew-multi><?= csrf_field() ?><input type="hidden" name="act" value="renew_multi">
          <?php foreach ($list as $e): $price = price_for((int) $e['subject_id'], $e['type']); $def = standard_hours((int) $e['id']); $stepM = hours_step_min((int) $e['id']); $dueT = enrollment_due_total((int) $e['id']); ?>
          <div class="panel" style="margin:0" data-line data-price="<?= $price ?>" data-due="<?= $dueT ?>">
            <label class="row" style="gap:8px;align-items:center"><input type="checkbox" name="pick[<?= $e['id'] ?>]" value="1" data-pick><b><?= e($e['sn']) ?></b> · <?= e(enr_title($e)) ?></label>
            <div class="form" style="margin-top:8px"><label class="f">Nombre d'heures<input name="hours[<?= $e['id'] ?>]" type="number" inputmode="decimal" min="<?= round($stepM / 60, 2) ?>" step="<?= round($stepM / 60, 2) ?>" value="<?= round($def, 2) ?>" data-hours></label>
              <p class="small muted" style="margin:0;align-self:end"><?= money($price) ?> de l'heure<?= $dueT > 0.004 ? ' · reste dû sur les forfaits précédents : ' . money($dueT) . ' (ajouté)' : '' ?><br>Montant : <b data-line-total><?= e(money(0)) ?></b></p></div>
          </div>
          <?php endforeach ?>
          <p style="margin:0">Total à payer : <b data-grand><?= e(money(0)) ?></b></p>
          <div class="form"><label class="f">Payé par<select name="method"><?= options_html(modes_paiement()) ?></select></label></div>
          <?= pay_coords_html('Plusieurs inscriptions · ' . ($fam['parent_name'] ?? '')) ?>
          <label class="f">Justificatif de paiement (photo ou PDF, 8 Mo max.) — obligatoire<input type="file" name="proof" accept="image/*,application/pdf" required data-preview="prev"></label>
          <div id="prev" class="muted small">Aucun fichier joint.</div>
          <div class="row"><button class="btn primary">Envoyer les demandes</button><a class="btn ghost" href="<?= url('famille') ?>">Annuler</a></div></form><?php
        break;
    case 'inscrire':
        $old = $_SESSION['old_post'] ?? [];
        unset($_SESSION['old_post']);
        echo head_block('Nouvelle inscription', "Votre demande arrive directement à l'institut, qui vous propose un créneau par WhatsApp. Vos coordonnées sont déjà connues.");
        $selOld = (string) ($old['student'] ?? '');
        ?><form method="post" class="dispo-form" data-dispo-form style="max-width:860px"><?= csrf_field() ?><input type="hidden" name="act" value="new_request"><input type="hidden" name="tz" data-tz>
          <div class="panel"><h3>L'élève</h3><div class="form">
            <label class="f">Pour qui ?<select name="student" data-toggle="newStudent"><?php foreach ($members as $s): ?><option value="<?= $s['id'] ?>" <?= $selOld === (string) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach ?><option value="new" <?= $selOld === 'new' || !$members ? 'selected' : '' ?>>Un autre membre de la famille</option></select></label>
          </div>
          <div class="form" id="newStudent" <?= $selOld === 'new' || !$members ? '' : 'hidden' ?> style="margin-top:12px">
            <label class="f">Prénom<input name="first_name" maxlength="80" value="<?= e((string) ($old['first_name'] ?? '')) ?>"></label>
            <label class="f">Nom<input name="last_name" maxlength="80" value="<?= e((string) ($old['last_name'] ?? '')) ?>"></label>
            <label class="f">Âge<input type="number" name="age" min="3" max="99" value="<?= e((string) ($old['age'] ?? '')) ?>"></label>
            <label class="f">Genre<select name="gender"><?= options_html(GENRES, $old['gender'] ?? null, true) ?></select></label>
          </div></div>
          <div class="panel"><h3>Formations</h3><p class="muted small" style="margin:0 0 10px">Cochez une ou plusieurs formations. Plusieurs parties d'une même formation sont travaillées ensemble, dans les mêmes séances.</p><?= formations_fields($old) ?></div>
          <div class="panel"><h3>Disponibilités</h3><p class="muted small" style="margin:0 0 10px">Cochez chaque jour possible, puis ses moments ou des heures précises, à votre heure locale.</p><?= dispos_fields($old) ?>
            <label class="f" style="margin-top:12px">Précisions (facultatif)<input name="wish_text" maxlength="250" value="<?= e((string) ($old['wish_text'] ?? '')) ?>"></label></div>
          <?php if ($tcb = trial_checkbox(!empty($old['trial']))): ?><div class="panel"><?= $tcb ?></div><?php endif ?>
          <div class="row"><button class="btn primary">Envoyer la demande</button></div>
        </form><?php
        break;
    case 'seances':
        $se = rows("SELECT s.*, st.name, su.name sub, t.name tn, s.enrollment_id eid FROM sessions s JOIN students st ON st.id = s.student_id JOIN subjects su ON su.id = s.subject_id JOIN teachers t ON t.id = s.teacher_id WHERE s.student_id IN ($in) AND s.date >= ? ORDER BY s.date DESC, s.start_min LIMIT 200", [add_days(today(), -60)]);
        $showReports = setting('rapports_famille', '0') === '1';
        // justifications déjà envoyées : on montre leur état au lieu d'un deuxième bouton
        $pendingJ = rows("SELECT * FROM absence_requests WHERE family_id = ? AND who = 'famille'", [$fid]);
        echo head_block('Séances', ucfirst(heure_ref()) . ". Pour un report, prévenez l'enseignant au moins 24 h à l'avance." . ($showReports ? ' Sous chaque séance faite : le rapport de l\'enseignante (contenu, avancement, devoirs).' : ''));
        echo '<div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Date</th><th>Heure</th><th>Élève</th><th>Cours</th><th>Statut</th><th></th></tr></thead><tbody>';
        $zl = [];
        foreach ($se as $s) {
            $link = $s['status'] === ST_PREVUE && $s['date'] >= today() ? ($zl[$s['eid']] ??= zoom_link_for((int) $s['eid'])) : '';
            echo '<tr><td>' . fd($s['date']) . '</td><td class="num">' . hm((int) $s['start_min']) . ($s['status'] === ST_FAITE && $s['actual_min'] !== null && (int) $s['actual_min'] !== (int) $s['minutes'] ? '<br><span class="muted small">' . (int) $s['actual_min'] . ' min</span>' : '') . '</td><td>' . e($s['name']) . '</td><td>' . e($s['sub']) . ' · ' . e($s['tn']) . '</td><td>' . pill($s['status']) . report_link_note($s) . '</td><td class="r">' . zoom_button($link, 'Zoom', 'btn small ghost') . justify_button($s, $pendingJ) . (module_on('tickets') ? ' <a class="btn small ghost" href="' . url('famille/tickets', ['seance' => $s['id']]) . '#nouveau" title="Signaler un problème sur cette séance">Signaler</a>' : '') . '</td></tr>';
            if ($showReports && $s['status'] === ST_FAITE && trim((string) $s['report_content'] . $s['report_comment'] . $s['report_homework']) !== '') echo '<tr><td></td><td colspan="5">' . report_view($s) . '</td></tr>';
        }
        if (!$se) echo '<tr><td class="muted" colspan="6">Aucune séance.</td></tr>';
        echo '</tbody></table></div></div>';
        break;
    case 'devoirs':
        echo head_block('Devoirs', "Les devoirs donnés par l'enseignante. Marquez-les faits et rendez le travail : un message, une photo, un PDF, ou une récitation enregistrée directement au micro.");
        $hws = family_homework($fid);
        if (!$hws) echo '<div class="panel"><p class="muted" style="margin:0">Aucun devoir pour le moment.</p></div>';
        foreach ($hws as $h) {
            echo '<div class="hw"><span class="meta">' . e($h['sn']) . ' · ' . e($h['cn']) . ' · ' . e($h['tn']) . ' · à rendre pour le ' . fd($h['due_date']) . '</span> ' . hw_pill($h) . '<h3>' . e($h['title']) . '</h3>';
            if ($h['instructions']) echo '<div class="consigne">' . e($h['instructions']) . '</div>';
            if ($h['hfile']) echo hw_file_html('dev', (int) $h['hid'], $h['hmime'], 'Fichier de l\'enseignante');
            if ($h['url']) echo '<p style="margin:4px 0"><a href="' . e($h['url']) . '" target="_blank" rel="noopener">Ouvrir le lien</a></p>';
            if ($h['status'] !== HW_AFAIRE) {
                echo '<p class="small" style="margin:6px 0 0"><b>Votre rendu</b>' . ($h['submitted_at'] ? ' · le ' . fd(substr((string) $h['submitted_at'], 0, 10)) : '') . '</p>';
                if ($h['note']) echo '<div class="consigne small">' . e($h['note']) . '</div>';
                if ($h['file_path']) echo hw_file_html('rendu', (int) $h['id'], $h['mime'], 'Votre fichier');
            }
            if ($h['comment']) echo '<div class="comment"><b class="small">Commentaire de l\'enseignante</b><br>' . nl2br(e($h['comment'])) . '</div>';
            if ($h['status'] === HW_AFAIRE) echo hw_submit_form($h);
            else echo '<details class="small"><summary>Modifier mon rendu</summary>' . hw_submit_form($h) . '</details>';
            echo '</div>';
        }
        break;
    case 'supports':
        echo head_block('Supports de cours', "Les documents, fiches, enregistrements et liens que l'enseignante a partagés pour chaque élève.");
        $any = false;
        foreach (rows("SELECT e.*, c.name cn, t.name tn, st.name sn FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = e.teacher_id JOIN students st ON st.id = e.student_id WHERE e.student_id IN ($in) ORDER BY e.status = 'Active' DESC, st.name, e.id DESC") as $e) {
            $sups = enrollment_supports((int) $e['id']);
            if (!$sups) continue;
            $any = true;
            echo '<div class="panel"><span class="eyebrow">' . e($e['sn']) . '</span><h3>' . e(enr_title($e)) . ' <span class="muted small">· ' . e($e['tn']) . ($e['status'] !== 'Active' ? ' · ' . e(mb_strtolower($e['status'])) : '') . '</span></h3>' . supports_list($sups) . '</div>';
        }
        if (!$any) echo '<div class="panel"><p class="muted" style="margin:0">Aucun support pour le moment. Quand l\'enseignante partage un document ou un lien pour un élève, il apparaît ici.</p></div>';
        break;
    case 'paiements':
        $ps = rows("SELECT pa.*, st.name FROM payments pa JOIN students st ON st.id = pa.student_id WHERE pa.student_id IN ($in) ORDER BY pa.paid_on DESC");
        echo head_block('Paiements', 'Vos paiements enregistrés et les coordonnées de l\'institut pour payer un renouvellement.');
        echo '<div class="panel" id="payer">' . pay_coords_html() . '</div>';
        echo '<div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Date</th><th>Élève · formation</th><th class="r">Montant</th></tr></thead><tbody>';
        foreach ($ps as $pa) echo '<tr><td>' . fd($pa['paid_on']) . '</td><td><b>' . e($pa['name']) . '</b><br><span class="small">' . (($fo = payment_formation($pa)) !== '' ? e($fo) . ' · ' : '') . '<span class="muted">' . e($pa['kind']) . '</span></span></td><td class="r num">' . money($pa['amount']) . '</td></tr>';
        if (!$ps) echo '<tr><td class="muted" colspan="3">Aucun paiement enregistré.</td></tr>';
        echo '</tbody></table></div></div>';
        break;
    default:
        echo head_block('Bonjour ' . $hello, count($members) > 1 ? 'Toute la famille sur un seul accès.' : 'Votre suivi de cours.');
        $enr = rows("SELECT e.*, c.name cn, t.name tn, st.name sn FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = e.teacher_id JOIN students st ON st.id = e.student_id WHERE e.student_id IN ($in) AND e.status = 'Active' ORDER BY st.name");
        $pendingNew = rows("SELECT * FROM requests WHERE family_id = ? AND kind = 'nouvelle' AND status NOT IN (?, ?)", [$fid, DEM_INSCRITE, DEM_CLASSEE]);
        $famTrials = rows('SELECT * FROM trials WHERE phone = ? AND status = ? AND date >= ? ORDER BY date, start_min', [$fam['phone'], ST_PREVUE, today()]);
        // Enseignante absente ou institut fermé : les familles concernées le voient en tête de leur espace.
        foreach (rows("SELECT DISTINCT a.*, t.name tn FROM absences a JOIN sessions s ON s.absence_id = a.id LEFT JOIN teachers t ON t.id = a.teacher_id WHERE a.kind IN ('enseignante', 'fermeture') AND a.end_date >= ? AND s.student_id IN ($in)", [today()]) as $ab)
            echo '<div class="flash info">' . ($ab['kind'] === 'fermeture' ? "L'institut est fermé" : e(explode(' ', (string) $ab['tn'])[0]) . ' est absente') . ' du ' . fd($ab['start_date']) . ' au ' . fd($ab['end_date']) . ' (' . e(mb_strtolower($ab['reason'])) . ') : les séances de cette période sont reportées à la fin du forfait, sans être décomptées.</div>';
        foreach ($famTrials as $t) {
            $link = teacher_room((int) $t['teacher_id']);
            $off = (int) $t['offset_min'];
            echo '<div class="panel"><span class="eyebrow">Séance d\'essai</span><h3>' . e($t['name']) . ' · ' . e($t['course_label']) . '</h3><p style="margin:0">' . fdl($t['date']) . ' à <b class="num">' . hm((int) $t['start_min'] + $off) . '</b> (votre heure), ' . (int) $t['minutes'] . ' min avec ' . e(teacher_name((int) $t['teacher_id'])) . '</p>' . ($link ? '<div class="row" style="margin-top:8px">' . zoom_button($link) . '</div>' : '') . '</div>';
        }
        if (count($enr) >= 2) echo '<p style="margin:0 0 10px"><a class="btn small" href="' . url('famille/renouveler_groupe') . '">Renouveler plusieurs forfaits en un seul paiement</a></p>';
        echo '<div class="cards">';
        foreach ($enr as $e) {
            $tot = (float) val('SELECT COALESCE(SUM(hours),0) FROM packages WHERE enrollment_id = ?', [$e['id']]);
            $rest = remaining_hours((int) $e['id']);
            $cur = current_package((int) $e['id']);
            $sol = enrollment_debt((int) $e['id'])['due'];
            $hcur = 0; // heures des forfaits pas encore épuisés : la barre montre ce qui reste sur ce total
            foreach (rows('SELECT * FROM packages WHERE enrollment_id = ?', [$e['id']]) as $pk) if (package_consumed((int) $pk['id']) < package_capacity_min($pk) / 60 - 0.001) $hcur += package_capacity_min($pk) / 60;
            $next = rows('SELECT * FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? ORDER BY date, start_min LIMIT 3', [$e['id'], ST_PREVUE, today()]);
            $dem = row("SELECT * FROM requests WHERE kind = 'renouvellement' AND enrollment_id = ? AND status NOT IN (?, ?) ORDER BY id DESC LIMIT 1", [$e['id'], DEM_INSCRITE, DEM_CLASSEE]);
            echo '<div class="panel card"><div><div class="eyebrow">' . e($e['sn']) . '</div><h3>' . e(enr_title($e)) . '</h3><span class="muted">' . e($e['type']) . ' · avec ' . e($e['tn']) . '</span></div>';
            echo '<div><div class="row" style="justify-content:space-between;font-size:.88rem"><span>Heures restantes</span><b class="num">' . hrs($rest) . '</b></div><div class="bar" style="margin-top:4px"><i class="' . ($rest <= seuil_renouvellement() ? 'low' : '') . '" style="width:' . ($tot > 0 ? max(0, min(100, $rest / max($hcur, $rest, 0.01) * 100)) : 0) . '%"></i></div></div>';
            $zl = zoom_link_for((int) $e['id']);
            if ($zl && $next) echo '<div>' . zoom_button($zl, 'Rejoindre le cours sur Zoom', 'btn primary') . '</div>';
            echo '<div class="small">' . ($next ? '<span class="muted">Prochaines séances</span><br>' . implode('<br>', array_map(fn($s) => fd($s['date']) . ' · ' . hm((int) $s['start_min']), $next)) : '<span class="muted">Pas de séance prévue.</span>') . '</div>';
            if ($sol > 0.01) echo '<p class="pill p-bad wrap" style="margin:0">Reste à régler : ' . money($sol) . '</p><a class="btn small" href="' . url('famille/paiements') . '#payer">Coordonnées de paiement</a>';
            if ($dem && $dem['status'] === DEM_REFUS) echo '<p class="pill p-bad wrap" style="margin:0">Justificatif refusé par l\'institut</p><a class="btn primary" href="' . url('famille/renouveler', ['e' => $e['id']]) . '">Renvoyer un justificatif</a>';
            elseif ($dem) echo '<p class="pill p-warn wrap" style="margin:0">Justificatif envoyé : paiement en cours de vérification</p>';
            elseif ($rest <= seuil_renouvellement()) echo '<a class="btn primary" href="' . url('famille/renouveler', ['e' => $e['id']]) . '">Renouveler le forfait</a>';
            echo family_change_widget($e, (int) $fid);
            if ($nh = (int) val('SELECT COUNT(*) FROM homework_submissions WHERE enrollment_id = ? AND status = ?', [$e['id'], HW_AFAIRE])) echo '<a class="btn small" href="' . url('famille/devoirs') . '">Devoirs à faire : ' . $nh . '</a>';
            if ($sups = enrollment_supports((int) $e['id'])) echo '<details class="small"><summary><b>Supports de cours (' . count($sups) . ')</b></summary><div style="margin-top:6px">' . supports_list($sups) . '</div></details>';
            if ($next) {
                $dl = (int) setting('delai_conge_eleve', '48');
                echo '<div><button type="button" class="btn small ghost" data-open="leave' . $e['id'] . '">Signaler une absence</button></div>';
                echo '<dialog id="leave' . $e['id'] . '"><form method="post" class="form" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="act" value="leave"><input type="hidden" name="id" value="' . $e['id'] . '"><h3 class="wide">Absence de ' . e($e['sn']) . '</h3>'
                    . '<label class="f">Du<input type="date" name="from" min="' . today() . '" value="' . today() . '" required></label><label class="f">Au<input type="date" name="to" min="' . today() . '" value="' . today() . '" required></label>'
                    . '<label class="f wide">Motif<select name="reason">' . options_html(ABS_MOTIFS, 'Maladie') . '</select></label>'
                    . '<p class="wide muted small" style="margin:0">Prévenu au moins ' . $dl . ' h avant le cours, la séance est reportée à la fin du forfait. Plus tard, elle est décomptée comme une absence, sauf absence justifiée acceptée par l\'institut.</p>'
                    . '<label class="c wide"><input type="checkbox" name="justified" value="1"> Absence justifiée (maladie avec certificat, urgence…)</label>'
                    . '<label class="f wide">Justificatif <span class="muted small">(facultatif : photo ou PDF)</span><input type="file" name="proof" accept="image/*,application/pdf"></label>'
                    . '<div class="wide row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Envoyer</button></div></form></dialog>';
            }
            echo '</div>';
        }
        foreach ($pendingNew as $r) echo '<div class="panel card"><div><div class="eyebrow">' . e($r['name']) . '</div><h3>' . e($r['course_label']) . '</h3></div><p class="pill p-info wrap" style="margin:0">Demande reçue : l\'institut vous propose un créneau par WhatsApp.</p></div>';
        if (!$enr && !$pendingNew) echo '<div class="panel"><p class="muted" style="margin:0">Aucun cours actif pour le moment. <a href="' . url('famille/inscrire') . '">Faire une demande</a></p></div>';
        echo '</div>';
}
layout('Espace famille', ob_get_clean(), $nav, $current);

/** Référence de virement pour un renouvellement : élève et formation. */
function e2ref(array $e): string { return trim(($e['sn'] ?? '') . ' · ' . ($e['code'] ?? '')); }
