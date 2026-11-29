<?php
/** Bouton et fenêtre « Changer de créneau » d'un élève (un seul formulaire pour tout un groupe). */
function slot_request_widget(array $e): string
{
    static $groupsDone = [];
    $gid = (int) ($e['group_id'] ?? 0);
    if ($gid && isset($groupsDone[$gid])) return '<br><span class="muted small">Créneau du groupe : voir l\'autre élève</span>';
    if ($gid) $groupsDone[$gid] = true;
    $ids = $gid ? array_map(fn($m) => (int) $m['id'], group_members($gid)) : [(int) $e['id']];
    $pend = row('SELECT * FROM slot_requests WHERE enrollment_id IN (' . implode(',', $ids) . ') ORDER BY id DESC LIMIT 1');
    if ($pend && $pend['status'] === SR_ATTENTE) return '<br><span class="pill p-info">Changement demandé : ' . e(slots_text(json_decode($pend['slots'], true) ?: [])) . ' dès le ' . fd($pend['from_date']) . ' · en attente de validation</span>';
    $last = $pend && $pend['status'] === SR_REFUS && $pend['decided_at'] && strtotime($pend['decided_at'] . ' UTC') > time() - 14 * 86400 ? '<br><span class="pill p-bad">Dernière demande refusée' . ($pend['admin_reason'] ? ' : ' . e($pend['admin_reason']) : '') . '</span>' : '';
    $min = (int) (val('SELECT minutes FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [(int) $e['id']]) ?: 60);
    $cur = enrollment_slots((int) $e['id']);
    $dlg = 'slr' . (int) $e['id'];
    return $last . '<br><button type="button" class="btn small ghost" data-open="' . $dlg . '">Changer de créneau' . ($gid ? ' (groupe)' : '') . '</button>'
        . '<dialog id="' . $dlg . '"><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="slot_request"><input type="hidden" name="id" value="' . (int) $e['id'] . '"><input type="hidden" name="minutes" value="' . $min . '">'
        . '<h3 class="wide">Changer de créneau · ' . e($e['name']) . ($gid ? ' et son groupe' : '') . '</h3>'
        . '<p class="small muted wide" style="margin:0">Actuellement : ' . e(slots_text($cur) ?: '—') . '. Même nombre de séances (' . count($cur) . ' par semaine) et même durée. Rien ne change avant la validation par l\'administration.</p>'
        . '<div class="wide">' . slot_rows_html($cur) . '</div>'
        . '<label class="f">À partir du<input type="date" name="from" min="' . add_days(today(), 1) . '" value="' . add_days(today(), 7) . '" required></label>'
        . '<label class="f wide">Motif<input name="reason" required maxlength="300" placeholder="Ex. : nouvel emploi du temps le mardi"></label>'
        . '<div class="row wide"><button class="btn primary">Envoyer la demande</button><button type="button" class="btn ghost" data-close>Annuler</button></div></form></dialog>';
}
$u = require_role('enseignant');
$tid = (int) $u['id'];
$sub = explode('/', $p)[1] ?? '';
$sub = $sub ?: 'semaine';
if ($sub === 'tester') {   // test du lien enregistré : noté au journal, puis ouverture de la salle
    try { header('Location: ' . room_test_link($tid, (string) get('k'))); exit; }
    catch (RuntimeException $ex) { flash($ex->getMessage(), 'bad'); redirect(url('prof/profil') . '#salle'); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $id = (int) post('id');
        switch (post('act')) {
            case 'ticket_new':
                ticket_daily_check('enseignant', $tid, true, !empty($_FILES['file']['name']));
                $tkid = ticket_create('enseignant', $tid, $_POST, save_upload('file'));
                flash('Ticket envoyé : l\'administration vous répond ici. Vous serez prévenue par notification.');
                redirect(url('prof/tickets', ['id' => $tkid]));
            case 'ticket_reply':
                ticket_daily_check('enseignant', $tid, false, !empty($_FILES['file']['name']));
                ticket_requester_reply((int) post('id'), 'enseignant', $tid, (string) post('body'), save_upload('file'));
                flash('Message envoyé.');
                redirect(url('prof/tickets', ['id' => (int) post('id')]));
            case 'sess_status':
                if (!in_array(post('status'), [ST_FAITE, ST_ABSENT, ST_JUSTIF], true)) throw new RuntimeException('Statut invalide.');
                if (post('status') === ST_FAITE) set_session_status($id, ST_FAITE, $tid, (int) post('actual_min') ?: null, report_from_post());
                else set_session_status($id, (string) post('status'), $tid);
                flash(post('status') === ST_FAITE ? 'Séance pointée avec son rapport. Merci !' : (post('status') === ST_JUSTIF ? 'Absence justifiée : une séance de remplacement est ajoutée en fin de forfait.' : 'Absence non justifiée enregistrée : l\'heure est décomptée et payée.'));
                break;
            case 'sess_report_edit':
                update_session_report($id, (int) post('actual_min') ?: null, report_from_post(), $tid);
                flash('Rapport enregistré.');
                break;
            case 'trial_amend':
                flash(amend_trial($id, (string) post('status'), (string) post('notes', ''), $tid) ?: 'Séance d\'essai mise à jour.');
                break;
            case 'sess_amend':
                flash(amend_session($id, (string) post('status'), (int) post('actual_min') ?: null, report_from_post(), $tid));
                break;
            case 'group_mark':
                flash(group_mark((array) ($_POST['ids'] ?? []), $tid, (int) post('actual_min') ?: null, (array) ($_POST['status'] ?? []), (array) ($_POST['collectif'] ?? []), (array) ($_POST['comment'] ?? [])));
                break;
            case 'group_report':
                flash(group_update_report((array) ($_POST['ids'] ?? []), $tid, (array) ($_POST['collectif'] ?? []), (array) ($_POST['comment'] ?? [])));
                break;
            case 'sess_report':
                $code = reschedule_session($id, (string) post('date'), (int) to_min((string) post('time')), (string) post('reason'), $tid);
                flash("Séance reportée ($code).");
                if ($lb = left_behind_msg()) flash($lb, 'bad');
                break;
            case 'slot_request':
                flash(create_slot_request($id, $tid, slots_from_post(), (int) post('minutes', 60), (string) post('from'), (string) post('reason')));
                break;
            case 'offer_answer':
                flash(answer_offer($id, $tid, post('answer') === 'oui'));
                break;
            case 'trial_status':
                if (!in_array(post('status'), [ST_FAITE, TR_ABSENT], true)) throw new RuntimeException('Statut invalide.');
                set_trial_status($id, (string) post('status'), $tid, (string) post('notes', ''));
                flash(post('status') === ST_FAITE ? "Séance d'essai pointée. Merci pour votre retour." : "Absence à la séance d'essai enregistrée.");
                break;
            case 'trial_report':
                flash(reschedule_trial($id, (string) post('date'), (int) to_min((string) post('time')), (string) post('reason'), $tid));
                if ($lb = left_behind_msg()) flash($lb, 'bad');
                break;
            case 'dispo_add':
                add_dispo($tid, (int) post('weekday'), (string) post('from'), (string) post('to'));
                $n = refresh_waiting();
                flash('Plage ajoutée.' . ($n ? ' Merci : de nouveaux élèves pourront vous être proposés.' : ''));
                break;
            case 'support_add':
                flash(add_support($_POST, 'enseignant', $tid));
                break;
            case 'support_del':
                flash(delete_support((int) post('support_id'), 'enseignant', $tid));
                break;
            case 'support_propose_existing':
                flash(propose_existing_support((int) post('support_id'), $tid, (int) post('course_id'), (bool) post('rights')));
                redirect(url('prof/supports') . '#proposer');
            case 'enr_zoom':
                if (!val("SELECT id FROM enrollments WHERE id = ? AND teacher_id = ? AND status = 'Active'", [$id, $tid])) throw new RuntimeException('Élève introuvable.');
                $m = room_choice_save('enrollments', $id);
                audit('salle_eleve', "INS #$id · " . (string) post('room_pref'));
                flash($m . ' L\'élève le retrouve dans son espace.');
                break;
            case 'profile_save':
                teacher_profile_save($tid, $_POST);
                flash('Profil enregistré.');
                break;
            case 'profile_request':
                flash(teacher_profile_request($tid, (array) ($_POST['courses'] ?? []), (array) ($_POST['levels'] ?? []), (array) ($_POST['audiences'] ?? []), (array) ($_POST['types'] ?? [])));
                break;
            case 'zoom_save':
            case 'room_save':
                flash(teacher_room_save($tid, $_POST));
                redirect(url('prof/profil') . '#salle');
            case 'dispo_edit':
                update_dispo($tid, (int) post('dispo_id'), (int) post('weekday'), (string) post('from'), (string) post('to'));
                $n = refresh_waiting();
                flash('Plage modifiée. Les cours déjà programmés ne changent pas.' . ($n ? ' Merci : de nouveaux élèves pourront vous être proposés.' : ''));
                break;
            case 'dispo_del':
                q('DELETE FROM availabilities WHERE id = ? AND teacher_id = ?', [(int) post('dispo_id'), $tid]);
                flash('Plage supprimée. Les cours déjà programmés ne changent pas.');
                break;
            case 'abs_request':
                flash(teacher_request_absence($tid, (string) post('from'), (string) post('to'), (string) post('reason')));
                break;
            case 'hw_add':
                flash(add_homework($_POST, $tid));
                break;
            case 'hw_del':
                flash(delete_homework($id, $tid));
                break;
            case 'hw_comment':
                flash(comment_homework($id, $tid, (string) post('comment')));
                break;
            default: throw new RuntimeException('Action inconnue.');
        }
    } catch (RuntimeException $ex) { flash($ex->getMessage(), 'bad'); }
    redirect($_SERVER['HTTP_REFERER'] ?? url('prof'));
}

$late = (int) val('SELECT COUNT(*) FROM sessions WHERE teacher_id = ? AND status = ? AND date <= ?', [$tid, ST_PREVUE, today()])
    + (int) val('SELECT COUNT(*) FROM trials WHERE teacher_id = ? AND status = ? AND date <= ?', [$tid, ST_PREVUE, today()]);
$toCorrect = (int) val('SELECT COUNT(*) FROM homework_submissions hs JOIN homework h ON h.id = hs.homework_id WHERE h.teacher_id = ? AND hs.status = ?', [$tid, HW_RENDU]);
$nav = [['prof', 'Ma semaine', $late], ['prof/calendrier', 'Mon calendrier', 0], ['prof/pointees', 'Mes séances pointées', 0], ['prof/eleves', 'Mes élèves', 0], ['prof/devoirs', 'Devoirs', $toCorrect], ['prof/supports', 'Supports de cours', 0], ['prof/disponibilites', 'Mes disponibilités', 0], ['prof/absences', 'Mes absences', 0], ['prof/heures', 'Mes heures', 0], ['prof/profil', 'Mon profil', 0], ['prof/tickets', 'Mes tickets', requester_tickets_waiting('enseignant', $tid)]];
$me = row('SELECT * FROM teachers WHERE id = ?', [$tid]);
$current = $sub === 'semaine' ? 'prof' : 'prof/' . $sub;

/** Fenêtre « Reporter » (pour toute la séance du groupe s'il y en a un). */
function session_report_dialog(array $s): string
{
    return '<dialog id="rep' . $s['id'] . '"><form method="post">' . csrf_field() . '<input type="hidden" name="act" value="sess_report"><input type="hidden" name="id" value="' . $s['id'] . '"><h3>Reporter la séance de ' . e($s['group_id'] ? 'groupe ' . $s['gcode'] : $s['name']) . '</h3><p class="muted small" style="margin:0">Prévue ' . fd($s['date']) . ' à ' . hm((int) $s['start_min']) . ($s['group_id'] ? ' · <b>la séance est reportée pour tout le groupe</b>' : '') . '</p><div class="form"><label class="f">Nouvelle date<input type="date" name="date" required value="' . add_days($s['date'], 1) . '"></label><label class="f">Heure (Alger)<input type="time" name="time" required value="' . hm((int) $s['start_min']) . '"></label><label class="f wide">Motif<input name="reason" required></label></div><div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Reporter</button></div></form></dialog>';
}
/** Boutons et fenêtres d'une séance. $single = false : séance d'un élève dans un bloc de groupe (le report et le lien Zoom sont proposés une fois pour tout le groupe). */
function session_actions(array $s, bool $actions = true, bool $single = true): string
{
    $h = '';
    if ($actions && $s['status'] === ST_PREVUE) {
        $btn = '';
        if (has_started($s['date'], (int) $s['start_min'])) $btn .= '<input type="hidden" name="act" value="sess_status"><button type="button" class="btn small primary" data-open="fait' . $s['id'] . '">Faite…</button><button class="btn small" name="status" value="' . e(ST_JUSTIF) . '" title="La séance sera remplacée en fin de forfait, sans paiement">Absence justifiée</button><button class="btn small" name="status" value="' . e(ST_ABSENT) . '" title="L\'heure est décomptée et payée">Absence non justifiée</button>';
        if ($single) $btn .= '<button type="button" class="btn small ghost" data-open="rep' . $s['id'] . '">Reporter</button>';
        if ($btn !== '') $h .= '<form method="post" class="row right">' . csrf_field() . '<input type="hidden" name="id" value="' . $s['id'] . '">' . $btn . '</form>';
        if (has_started($s['date'], (int) $s['start_min'])) $h .= '<dialog id="fait' . $s['id'] . '"><form method="post" class="report-form">' . csrf_field() . '<input type="hidden" name="act" value="sess_status"><input type="hidden" name="status" value="' . ST_FAITE . '"><input type="hidden" name="id" value="' . $s['id'] . '"><h3>Séance faite · ' . e($s['name']) . '</h3><p class="muted small" style="margin:0">' . fd($s['date']) . ' à ' . hm((int) $s['start_min']) . ' · prévue ' . (int) $s['minutes'] . ' min. Si le cours a été plus court, indiquez la durée réelle : c\'est elle qui est décomptée du forfait et payée.</p>' . report_fields_html($s) . '<div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Enregistrer la séance</button></div></form></dialog>';
        if ($single) $h .= session_report_dialog($s);
    }
    if ($actions && in_array($s['status'], [ST_FAITE, ST_ABSENT, ST_JUSTIF], true)) {
        $recent = $s['date'] >= add_days(today(), -AMEND_DAYS);
        $h .= ($s['status'] === ST_FAITE && !trim((string) ($s['report_content'] ?? '')) ? '<span class="pill p-warn">rapport manquant</span> ' : '') . '<button type="button" class="btn small ghost" data-open="mod' . $s['id'] . '">Modifier</button>';
        $opts = [ST_FAITE => 'Faite (présent)', ST_JUSTIF => 'Absence justifiée', ST_ABSENT => 'Absence non justifiée'];
        $h .= '<dialog id="mod' . $s['id'] . '"><form method="post" class="report-form">' . csrf_field() . '<input type="hidden" name="act" value="sess_amend"><input type="hidden" name="id" value="' . $s['id'] . '"><h3>Modifier · ' . e($s['name']) . ' · ' . fd($s['date']) . '</h3>'
            . ($recent ? '<div class="form"><label class="f">Statut<select name="status">' . options_html($opts, $s['status']) . '</select></label></div>'
                       : '<input type="hidden" name="status" value="' . e($s['status']) . '"><p class="muted small" style="margin:0">Statut : <b>' . e($s['status']) . '</b>. Cette séance date de plus de ' . AMEND_DAYS . ' jours : pour changer son statut, contactez l\'institut.</p>')
            . ($s['status'] === ST_FAITE || $recent ? '<p class="muted small" style="margin:0">Le rapport est obligatoire si la séance est faite.</p>' . report_fields_html($s, false) : '')
            . '<div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Enregistrer</button></div></form></dialog>';
    }
    if ($single && in_array($s['status'], [ST_PREVUE], true) && $s['date'] >= today() && ($link = ($GLOBALS['roomFor'][(int) $s['enrollment_id']] ??= zoom_link_for((int) $s['enrollment_id'])))) $h .= ' ' . zoom_button($link, 'Zoom', 'btn small ghost');
    return $h;
}
function session_row(array $s, bool $actions = true): string
{
    return '<tr id="se' . $s['id'] . '"><td class="num">' . fd($s['date']) . '</td><td class="num">' . hm((int) $s['start_min']) . '</td><td>' . e($s['name']) . '<br><span class="muted small">' . e($s['cn']) . ' · ' . e($s['type']) . ($s['gcode'] ? ' · groupe ' . e($s['gcode']) : '') . '</span></td><td>' . pill($s['status']) . report_link_note($s) . '</td><td class="r">' . session_actions($s, $actions) . '</td></tr>';
}
/** Une séance de groupe = un seul bloc : chaque élève a son statut et son rapport ; un seul report et un seul lien Zoom pour le groupe ; « Pointer tout le groupe » pour tout faire d'un coup. */
function session_group_row(array $rows, bool $actions = true): string
{
    $f = $rows[0];
    $prev = array_values(array_filter($rows, fn($x) => $x['status'] === ST_PREVUE));
    $due = array_values(array_filter($prev, fn($x) => has_started($x['date'], (int) $x['start_min'])));
    $h = '<tr class="grp"><td class="num">' . implode('', array_map(fn($x) => '<span id="se' . (int) $x['id'] . '"></span>', $rows)) . fd($f['date']) . '</td><td class="num">' . hm((int) $f['start_min']) . '</td><td colspan="3"><div class="grp-head"><b>Groupe ' . e($f['gcode']) . '</b> <span class="muted small">' . e($f['cn']) . ' · ' . e($f['gtype'] ?: $f['type']) . ' · ' . count($rows) . ' élève' . (count($rows) > 1 ? 's' : '') . '</span></div>';
    if ($sh = group_shared_report($rows)) $h .= '<div class="grp-report small" style="margin:6px 0 10px"><p style="margin:0 0 4px"><b>Rapport du groupe</b> <span class="muted">(' . (int) $sh['n'] . ' élève(s) présent(s))</span></p>' . ($sh['report_progress'] ? '<p style="margin:0 0 4px">Avancement : ' . pill_progress((string) $sh['report_progress']) . '</p>' : '') . '<p style="margin:0 0 4px">' . nl2br(e((string) $sh['report_content'])) . '</p>' . ($sh['report_homework'] ? '<p style="margin:0"><b>Devoirs :</b> ' . e((string) $sh['report_homework']) . '</p>' : '') . '</div>';
    foreach ($rows as $x) $h .= '<div class="grp-stu" id="se' . $x['id'] . '"><span class="grp-name">' . e($x['name']) . '</span>' . pill($x['status']) . ($x === $f ? report_link_note($x) : '') . '<span class="grp-act">' . session_actions($x, $actions, false) . '</span></div>';
    if ($actions && $prev) {
        $h .= '<div class="grp-foot row">';
        if (count($due) > 1) $h .= '<button type="button" class="btn small primary" data-open="grp' . $due[0]['id'] . '">Pointer tout le groupe…</button>';
        $h .= '<button type="button" class="btn small ghost" data-open="rep' . $prev[0]['id'] . '">Reporter pour tout le groupe</button>';
        if ($prev[0]['date'] >= today() && ($link = ($GLOBALS['roomFor'][(int) $prev[0]['enrollment_id']] ??= zoom_link_for((int) $prev[0]['enrollment_id'])))) $h .= zoom_button($link, 'Zoom', 'btn small ghost');
        $h .= '</div>' . session_report_dialog($prev[0]);
        $faites = array_values(array_filter($rows, fn($x) => $x['status'] === ST_FAITE));
        if ($faites && $actions) {
            $ref = $faites[0];
            $h = str_replace('<div class="grp-foot row">', '<div class="grp-foot row"><button type="button" class="btn small ghost" data-open="grpr' . $ref['id'] . '">Modifier le rapport du groupe…</button>', $h);
            $h .= '<dialog id="grpr' . $ref['id'] . '"><form method="post" class="report-form">' . csrf_field() . '<input type="hidden" name="act" value="group_report"><h3>Rapport du groupe ' . e($f['gcode']) . ' · ' . fd($f['date']) . '</h3><p class="muted small" style="margin:0">Le rapport est copié sur chaque élève présent. Le commentaire de chacun reste le sien.</p>'
                . '<fieldset class="fset"><legend>Rapport du groupe</legend><div class="form">'
                . '<label class="f">État d\'avancement<select name="collectif[progress]"><option value="">—</option>' . options_html(PROGRESSIONS, (string) ($ref['report_progress'] ?? '')) . '</select></label>'
                . '<label class="f wide">Contenu travaillé (obligatoire)<textarea name="collectif[content]" rows="3" maxlength="2000">' . e((string) $ref['report_content']) . '</textarea></label>'
                . '<label class="f wide">Devoirs pour la prochaine fois (facultatif)<input name="collectif[homework]" maxlength="1000" value="' . e((string) $ref['report_homework']) . '"></label></div></fieldset>';
            foreach ($faites as $x) $h .= '<fieldset class="fset"><legend>' . e($x['name']) . ' · commentaire</legend><input type="hidden" name="ids[]" value="' . $x['id'] . '"><label class="f wide">Commentaire individuel (facultatif)<textarea name="comment[' . $x['id'] . ']" rows="2" maxlength="1000">' . e((string) $x['report_comment']) . '</textarea></label></fieldset>';
            $h .= '<div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Enregistrer le rapport du groupe</button></div></form></dialog>';
        }
        if (count($due) > 1) {
            $planned = (int) $due[0]['minutes']; $opts = [];
            for ($m = $planned; $m >= 5; $m -= 5) $opts[$m] = $m === $planned ? "$m min (durée prévue)" : "$m min";
            $h .= '<dialog id="grp' . $due[0]['id'] . '"><form method="post" class="report-form grp-form">' . csrf_field() . '<input type="hidden" name="act" value="group_mark"><h3>Pointer le groupe ' . e($f['gcode']) . ' · ' . fd($f['date']) . ' à ' . hm((int) $f['start_min']) . '</h3><p class="muted small" style="margin:0">Une durée et un rapport pour tout le groupe, puis le statut de chaque élève. Le rapport est obligatoire dès qu\'un élève est présent ; le commentaire individuel est facultatif.</p>'
                . '<div class="form"><label class="f">Durée réelle (tout le groupe)<select name="actual_min">' . options_html($opts, $planned) . '</select></label></div>'
                . '<fieldset class="fset"><legend>Rapport du groupe</legend><div class="form">'
                . '<label class="f">État d\'avancement<select name="collectif[progress]"><option value="">—</option>' . options_html(PROGRESSIONS, '') . '</select></label>'
                . '<label class="f wide">Contenu travaillé (obligatoire si un élève est présent)<textarea name="collectif[content]" rows="3" maxlength="2000" placeholder="Ex. : sourate Al-Mulk v. 1 à 10, règle du idgham"></textarea></label>'
                . '<label class="f wide">Devoirs pour la prochaine fois (facultatif)<input name="collectif[homework]" maxlength="1000"></label></div></fieldset>';
            foreach ($due as $x) $h .= '<fieldset class="fset"><legend>' . e($x['name']) . '</legend><input type="hidden" name="ids[]" value="' . $x['id'] . '"><div class="form">'
                . '<label class="f">Statut<select name="status[' . $x['id'] . ']"><option value="' . e(ST_FAITE) . '">Faite (présent)</option><option value="' . e(ST_JUSTIF) . '">Absence justifiée</option><option value="' . e(ST_ABSENT) . '">Absence non justifiée</option></select></label>'
                . '<label class="f wide">Commentaire individuel (facultatif)<textarea name="comment[' . $x['id'] . ']" rows="2" maxlength="1000"></textarea></label></div></fieldset>';
            $h .= '<div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Enregistrer le groupe</button></div></form></dialog>';
        }
    }
    return $h . '</td></tr>';
}
/** Liste de séances : les élèves d'une même séance de groupe sont regroupés en un bloc. */
function session_rows_html(array $rows, bool $actions = true): string
{
    $order = []; $groups = [];
    foreach ($rows as $r) {
        if (!$r['group_id']) { $order[] = ['row', $r]; continue; }
        $k = $r['group_id'] . '|' . $r['date'] . '|' . $r['start_min'];
        if (!isset($groups[$k])) { $groups[$k] = []; $order[] = ['grp', $k]; }
        $groups[$k][] = $r;
    }
    $h = '';
    foreach ($order as [$t, $v]) $h .= $t === 'row' ? session_row($v, $actions) : session_group_row($groups[$v], $actions);
    return $h;
}
/** Une séance d'essai déjà pointée : statut, note pour l'institut, et bouton « Modifier ». */
function trial_done_row(array $t): string
{
    $recent = $t['date'] >= add_days(today(), -AMEND_DAYS);
    $opts = [ST_FAITE => 'Faite (l\'élève était là)', TR_ABSENT => 'Élève absent (l\'enseignante était présente)'];
    return '<tr id="es' . $t['id'] . '"><td class="num">' . fd($t['date']) . '</td><td class="num">' . hm((int) $t['start_min']) . '</td><td><b>' . e($t['name']) . '</b><br><span class="muted small">' . e($t['course_label']) . ' · <span class="pill p-info">Séance d\'essai</span></span>'
        . (trim((string) $t['notes']) !== '' ? '<br><span class="small" style="white-space:pre-line">' . e($t['notes']) . '</span>' : '') . '</td><td>' . pill($t['status']) . '</td><td class="r"><button type="button" class="btn small ghost" data-open="tmod' . $t['id'] . '">Modifier</button>'
        . '<dialog id="tmod' . $t['id'] . '"><form method="post" class="report-form">' . csrf_field() . '<input type="hidden" name="act" value="trial_amend"><input type="hidden" name="id" value="' . $t['id'] . '"><h3>Séance d\'essai · ' . e($t['name']) . ' · ' . fd($t['date']) . '</h3>'
        . ($recent ? '<div class="form"><label class="f">Statut<select name="status">' . options_html($opts, $t['status']) . '</select></label></div>'
                   : '<input type="hidden" name="status" value="' . e($t['status']) . '"><p class="muted small" style="margin:0">Statut : <b>' . e($t['status']) . '</b>. Cet essai date de plus de ' . AMEND_DAYS . ' jours : pour changer son statut, contactez l\'institut.</p>')
        . '<label class="f wide">Ajouter un mot pour l\'institut (niveau, attentes de l\'élève…)<textarea name="notes" rows="3" maxlength="500"></textarea></label>'
        . '<div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Enregistrer</button></div></form></dialog></td></tr>';
}
/** Profil de l'enseignante : contact et présentation (modifiables directement) ; formations, niveaux, public, types (demande validée par l'institut). */
function profile_panels_html(int $tid, array $t): string
{
    $cur = array_map('intval', array_column(rows('SELECT course_id FROM teacher_courses WHERE teacher_id = ?', [$tid]), 'course_id'));
    $pend = teacher_profile_pending($tid)[0] ?? null;
    $last = row('SELECT * FROM teacher_profile_requests WHERE teacher_id = ? AND status <> ? ORDER BY id DESC LIMIT 1', [$tid, 'En attente']);
    $want = $pend ? (json_decode((string) $pend['payload'], true) ?: []) : ['courses' => $cur, 'levels' => csv_list($t['levels']), 'audiences' => csv_list($t['audiences']), 'types' => csv_list($t['types'])];
    $cb = fn($name, $all, $sel) => implode('', array_map(fn($v) => '<label class="c"><input type="checkbox" name="' . $name . '[]" value="' . e($v) . '"' . (in_array($v, $sel, true) ? ' checked' : '') . '> ' . e($v) . '</label>', $all));
    $h = '<div class="panel"><h3>Mon profil</h3><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="profile_save">'
        . '<label class="f">WhatsApp<input name="phone" type="tel" value="' . e($t['phone']) . '"></label><label class="f">E-mail<input name="email" type="email" value="' . e($t['email'] ?? '') . '"></label>'
        . '<label class="f">Langues parlées<input name="languages" maxlength="120" placeholder="Arabe, français…" value="' . e($t['languages'] ?? '') . '"></label>'
        . '<label class="f wide">Présentation (parcours, diplômes, expérience)<textarea name="bio" rows="3" maxlength="1500">' . e($t['bio'] ?? '') . '</textarea></label>'
        . '<div class="wide"><button class="btn primary">Enregistrer</button></div></form></div>';
    $by = [];
    foreach (courses() as $c) $by[$c['subject']][] = $c;
    $h .= '<div class="panel"><h3>Mes formations, niveaux et public</h3><p class="muted small" style="margin:0 0 8px">Ces choix servent à vous proposer de nouveaux élèves : toute modification est validée par l\'institut avant d\'être appliquée.</p>';
    if ($pend) $h .= '<p class="flash info" style="margin:0 0 8px">Demande envoyée le ' . e(fdt($pend['created_at'])) . ' : en attente de validation. Vous pouvez la corriger ci-dessous.</p>';
    elseif ($last && $last['status'] === 'Refusée') $h .= '<p class="flash bad" style="margin:0 0 8px">Votre dernière demande a été refusée' . ($last['reason'] ? ' : ' . e($last['reason']) : '') . '.</p>';
    elseif ($last && $last['status'] === 'Acceptée') $h .= '<p class="small" style="margin:0 0 8px"><span class="pill p-ok">Acceptée</span> Votre dernière demande a été appliquée le ' . e(fdt($last['decided_at'])) . '.</p>';
    $h .= '<form method="post">' . csrf_field() . '<input type="hidden" name="act" value="profile_request">';
    foreach ($by as $sn => $cs) $h .= '<div style="margin-top:6px"><b class="small">' . e($sn) . '</b><div class="checks">' . implode('', array_map(fn($c) => '<label class="c"><input type="checkbox" name="courses[]" value="' . $c['id'] . '"' . (in_array((int) $c['id'], array_map('intval', $want['courses'] ?? []), true) ? ' checked' : '') . '> ' . e($c['name']) . '</label>', $cs)) . '</div></div>';
    $h .= '<div class="grid2" style="margin-top:10px"><div><div class="eyebrow">Niveaux</div><div class="checks">' . $cb('levels', niveaux(), $want['levels'] ?? []) . '</div></div><div><div class="eyebrow">Public</div><div class="checks">' . $cb('audiences', publics(), $want['audiences'] ?? []) . '</div></div>'
        . '<div><div class="eyebrow">Types de cours</div><div class="checks">' . $cb('types', TYPES, $want['types'] ?? []) . '</div></div><div><div class="eyebrow">Élèves max</div><b>' . (int) $t['max_students'] . '</b> <span class="muted small">(réglé par l\'institut)</span></div></div>'
        . '<div style="margin-top:10px"><button class="btn">' . ($pend ? 'Mettre à jour ma demande' : 'Envoyer la demande de modification') . '</button></div></form></div>';
    return $h;
}
/** Garde les séances de l'élève cherché (sans tenir compte des majuscules ni des accents) ; pour un groupe, tout le bloc de la séance. */
function filter_by_student(array $rows, string $q): array
{
    $q = norm($q);
    if ($q === '') return $rows;
    $keys = [];
    foreach ($rows as $r) if (str_contains(norm((string) $r['name']), $q) && $r['group_id']) $keys[$r['group_id'] . '|' . $r['date'] . '|' . $r['start_min']] = 1;
    return array_values(array_filter($rows, fn($r) => str_contains(norm((string) $r['name']), $q) || ($r['group_id'] && isset($keys[$r['group_id'] . '|' . $r['date'] . '|' . $r['start_min']]))));
}
function student_search_form(string $page, string $q, array $extra = []): string
{
    $h = '<form method="get" class="row" role="search"><input type="hidden" name="p" value="' . e($page) . '">';
    foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return $h . '<input type="search" name="q" value="' . e($q) . '" placeholder="Chercher un élève" aria-label="Chercher un élève" style="min-width:200px"><button class="btn small">Chercher</button>' . ($q !== '' ? '<a class="btn small ghost" href="' . url($page, $extra) . '">Effacer</a>' : '') . '</form>';
}
$GLOBALS['myZoom'] = teacher_room($tid);
$base = 'SELECT s.*, st.name, c.name cn, e.type, e.group_id, g.code gcode, g.type gtype, g.zoom_link gz, e.zoom_link ez FROM sessions s JOIN students st ON st.id = s.student_id JOIN enrollments e ON e.id = s.enrollment_id JOIN courses c ON c.id = e.course_id LEFT JOIN class_groups g ON g.id = e.group_id WHERE s.teacher_id = ?';

ob_start();
echo onboarding_html('enseignant', $sub === 'semaine');
switch ($sub) {
    case 'tickets':
        echo requester_tickets_page('enseignant', $tid, 'prof/tickets');
        break;
    case 'profil':
        echo head_block('Mon profil', 'Votre salle de cours.');
        echo '<div class="panel" id="salle"><h3>Ma salle de cours</h3><p class="small" style="margin:0 0 8px">Le lien que vos élèves utilisent pour rejoindre le cours (bouton « Rejoindre » dans leur espace et messages de l\'institut). Choisissez Zoom ou Google Meet ; vous pouvez enregistrer les deux.</p>' . teacher_room_form($me) . '</div>';
        break;
    case 'eleves':
        $list = rows("SELECT e.*, st.name, st.age, st.audience, f.phone, f.parent_name, c.name cn, (SELECT code FROM class_groups g WHERE g.id = e.group_id) gcode FROM enrollments e JOIN students st ON st.id = e.student_id JOIN families f ON f.id = st.family_id JOIN courses c ON c.id = e.course_id WHERE e.teacher_id = ? AND e.status = 'Active' ORDER BY gcode, st.name", [$tid]);
        echo head_block('Mes élèves', 'Élèves actifs qui vous sont attribués. « Changer de créneau » : vous proposez de nouveaux jours et heures ; le changement prend effet après validation par l\'administration (et accord de la famille).');
        echo '<div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Élève</th><th>Cours</th><th>Créneaux (Alger)</th><th>Contact</th><th class="r">Heures restantes</th><th>Lien du cours</th></tr></thead><tbody>';
        foreach ($list as $e) {
            $sch = row('SELECT slots FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$e['id']]);
            echo '<tr><td><b>' . e($e['name']) . '</b><br><span class="muted small">' . e($e['audience']) . ($e['age'] ? ' · ' . (int) $e['age'] . ' ans' : '') . '</span></td><td>' . e($e['cn']) . '<br><span class="muted small">' . e($e['level']) . ' · ' . e($e['type']) . ($e['gcode'] ? ' · groupe ' . e($e['gcode']) : '') . '</span></td><td class="num">' . e(slots_text(json_decode($sch['slots'] ?? '[]', true) ?: [])) . '</td><td class="num">' . e($e['phone']) . ($e['parent_name'] ? '<br><span class="muted small">' . e($e['parent_name']) . '</span>' : '') . '</td><td class="r num">' . hrs(remaining_hours((int) $e['id'])) . '</td><td style="min-width:240px">' . enr_zoom_form($e) . '<a class="small" href="' . url('prof/supports', ['e' => $e['id']]) . '">Supports de l\'élève</a>' . slot_request_widget($e) . '</td></tr>';
        }
        if (!$list) echo '<tr><td class="muted" colspan="6">Aucun élève actif.</td></tr>';
        echo '</tbody></table></div></div>';
        break;
    case 'supports':
        $mine = rows("SELECT e.*, st.name sn, c.name cn FROM enrollments e JOIN students st ON st.id = e.student_id JOIN courses c ON c.id = e.course_id WHERE e.teacher_id = ? AND e.status = 'Active' ORDER BY st.name", [$tid]);
        $sel = (int) get('e');
        $cur = null; foreach ($mine as $m) if ((int) $m['id'] === $sel) $cur = $m;
        echo head_block('Supports de cours', "La bibliothèque de l'institut pour vos formations, et les supports que vous donnez à chaque élève (résumé, fiche, audio…). L'élève voit dans son espace les supports que vous lui ajoutez.");
        echo '<div class="grid2"><div class="panel"><h3>Supports pour un élève</h3><form method="get" class="row" style="margin-bottom:10px"><input type="hidden" name="p" value="prof/supports"><select name="e" data-autosubmit aria-label="Élève" style="flex:1"><option value="">— choisir un élève —</option>';
        foreach ($mine as $m) echo '<option value="' . $m['id'] . '"' . ($sel === (int) $m['id'] ? ' selected' : '') . '>' . e($m['sn'] . ' · ' . $m['cn']) . '</option>';
        echo '</select></form>';
        $myCourses = array_intersect_key(array_map(fn($c) => $c['name'], courses()), array_flip(array_map('intval', array_column(rows('SELECT course_id FROM teacher_courses WHERE teacher_id = ?', [$tid]), 'course_id'))));
        $proposeBtn = fn($x) => ($x['author_role'] === 'enseignant' && (int) $x['author_id'] === $tid && in_array($x['scope'], ['eleve', 'groupe'], true) && $myCourses)
            ? '<details class="small" style="margin-top:2px"><summary class="muted" style="cursor:pointer">Proposer à la bibliothèque de l\'institut</summary><form method="post" class="form" style="margin-top:4px">' . csrf_field() . '<input type="hidden" name="act" value="support_propose_existing"><input type="hidden" name="support_id" value="' . (int) $x['id'] . '">'
              . '<label class="f wide">Formation<select name="course_id">' . options_html($myCourses, (int) $x['course_id']) . '</select></label><label class="c wide"><input type="checkbox" name="rights" value="1" required> <span>J\'ai créé ce document, ou il est libre de droits, et j\'accepte que l\'institut l\'utilise.</span></label><div class="wide"><button class="btn small primary">Proposer</button></div></form></details>' : '';
        if ($cur) echo supports_list(enrollment_supports((int) $cur['id']), fn($x) => $x['author_role'] === 'enseignant' && (int) $x['author_id'] === $tid, 'Aucun support pour cet élève.', $proposeBtn) . '<h3 style="margin-top:14px">Ajouter un support pour ' . e($cur['sn']) . '</h3>' . support_form(['scope' => 'eleve', 'enrollment_id' => $cur['id']], (bool) $cur['group_id']);
        else echo '<p class="muted small" style="margin:0">Choisissez un élève pour voir ou ajouter ses supports.</p>';
        echo '</div><div class="panel"><h3>Bibliothèque de l\'institut</h3>';
        $lib = rows("SELECT s.*, c.name cn FROM supports s JOIN courses c ON c.id = s.course_id JOIN teacher_courses tc ON tc.course_id = s.course_id AND tc.teacher_id = ? WHERE s.scope = 'formation' ORDER BY c.name, s.created_at DESC", [$tid]);
        $byC = []; foreach ($lib as $x) $byC[$x['cn']][] = $x;
        foreach ($byC as $cn => $xs) echo '<h4 style="margin:10px 0 4px">' . e($cn) . '</h4>' . supports_grouped($xs);
        if (!$lib) echo '<p class="muted small" style="margin:0">L\'institut n\'a pas encore ajouté de support pour vos formations.</p>';
        echo '</div></div>';
        // proposer un support à la bibliothèque de l'institut
        $props = rows("SELECT s.*, c.name cn FROM supports s JOIN courses c ON c.id = s.course_id WHERE s.scope = 'proposition' AND s.author_role = 'enseignant' AND s.author_id = ? ORDER BY s.id DESC", [$tid]);
        $accepted = (int) val("SELECT COUNT(*) FROM supports WHERE scope = 'formation' AND author_role = 'enseignant' AND author_id = ?", [$tid]);
        echo '<div class="panel" id="proposer"><h3>Proposer un support à l\'institut</h3><p class="small" style="margin:0 0 8px">Un document que vous avez préparé peut servir à toutes les enseignantes de la formation. L\'administration le relit et, si elle le valide, il entre dans la bibliothèque avec votre nom.' . ($accepted ? ' <b>' . $accepted . ' de vos supports</b> sont déjà dans la bibliothèque, merci !' : '') . '</p>';
        if ($myCourses) {
            $f = support_form(['scope' => 'proposition']);
            $f = str_replace('<label class="f wide">Titre', '<label class="f wide">Formation<select name="course_id" required><option value="">— choisir —</option>' . options_html($myCourses, null) . '</select></label><label class="f wide">Titre', $f);
            $f = str_replace('<div class="wide"><button class="btn primary">Ajouter le support</button></div>', '<label class="c wide"><input type="checkbox" name="rights" value="1" required> <span>J\'ai créé ce document, ou il est libre de droits, et j\'accepte que l\'institut l\'utilise et le partage avec ses enseignantes.</span></label><p class="small muted wide" style="margin:0">Un livre scanné ou un fichier acheté ne peut pas être partagé sans l\'accord de son éditeur.</p><div class="wide"><button class="btn primary">Proposer à l\'institut</button></div>', $f);
            echo $f;
        } else echo '<p class="muted small" style="margin:0">Aucune formation n\'est associée à votre profil.</p>';
        if ($props) {
            echo '<h4 style="margin:14px 0 4px">Mes propositions</h4>';
            echo supports_list($props, fn($x) => true, '', fn($x) => '<small>' . ($x['status'] === 'Refusé' ? '<span class="pill p-warn">non retenu</span> ' . e((string) $x['review_note']) : '<span class="pill p-info">en attente de validation</span>') . ' · ' . e($x['cn']) . '</small>');
        }
        echo '</div>';
        break;
    case 'devoirs':
        $mine = rows("SELECT e.*, st.name sn, c.name cn FROM enrollments e JOIN students st ON st.id = e.student_id JOIN courses c ON c.id = e.course_id WHERE e.teacher_id = ? AND e.status = 'Active' ORDER BY st.name", [$tid]);
        echo head_block('Devoirs', "Donnez un devoir à un élève (ou à tout son groupe) : la famille le voit dans son espace, peut le marquer fait et rendre son travail (photo, PDF, ou récitation enregistrée au micro). Vous voyez les rendus ici et laissez un commentaire.");
        echo '<div class="grid2"><div class="panel"><h3>Donner un devoir</h3><form method="post" enctype="multipart/form-data" class="form">' . csrf_field() . '<input type="hidden" name="act" value="hw_add">'
            . '<label class="f wide">Élève<select name="enrollment_id" required><option value="">— choisir —</option>';
        foreach ($mine as $m) echo '<option value="' . $m['id'] . '"' . ((int) get('e') === (int) $m['id'] ? ' selected' : '') . '>' . e($m['sn'] . ' · ' . $m['cn'] . ($m['group_id'] ? ' (groupe)' : '')) . '</option>';
        echo '</select></label>'
            . '<label class="c wide"><input type="checkbox" name="for_group" value="1"> Pour tout le groupe (si l\'élève est en binôme ou en groupe)</label>'
            . '<label class="f wide">Titre<input name="title" required maxlength="255" placeholder="Ex. : Réviser la sourate Al-Fil (versets 1 à 3)"></label>'
            . '<label class="f wide">Consigne <span class="muted small">(facultatif)</span><textarea name="instructions" rows="3" placeholder="Ce qu\'il faut faire, comment le rendre…"></textarea></label>'
            . '<label class="f">À rendre pour le <span class="muted small">(vide = prochain cours)</span><input type="date" name="due_date" min="' . today() . '"></label>'
            . '<label class="f">Lien <span class="muted small">(facultatif)</span><input name="url" type="url" placeholder="https://"></label>'
            . '<label class="f wide">Fichier <span class="muted small">(fiche, audio… 10 Mo)</span><input type="file" name="file" accept="image/*,application/pdf,audio/*,.doc,.docx,.ppt,.pptx"></label>'
            . '<div class="wide"><button class="btn primary">Donner le devoir</button></div></form></div>';
        echo '<div class="panel"><h3>Devoirs donnés</h3>';
        $hws = teacher_homework($tid);
        if (!$hws) echo '<p class="muted small" style="margin:0">Aucun devoir pour le moment.</p>';
        foreach ($hws as $h) {
            echo '<div class="hw"><div class="row" style="justify-content:space-between"><div><span class="meta">' . e($h['cn']) . ' · à rendre pour le ' . fd($h['due_date']) . '</span><h3>' . e($h['title']) . '</h3></div>'
                . '<form method="post">' . csrf_field() . '<input type="hidden" name="act" value="hw_del"><input type="hidden" name="id" value="' . $h['id'] . '"><button class="btn small ghost" data-confirm="Supprimer ce devoir et les rendus des élèves ?">Supprimer</button></form></div>';
            if ($h['instructions']) echo '<div class="consigne small">' . e($h['instructions']) . '</div>';
            if ($h['file_path']) echo hw_file_html('dev', (int) $h['id'], $h['mime'], 'Fichier joint');
            if ($h['url']) echo ' <a href="' . e($h['url']) . '" target="_blank" rel="noopener">Lien</a>';
            foreach ($h['subs'] as $sb) {
                echo '<div class="hw-sub"><b>' . e($sb['sn']) . '</b> ' . hw_pill($sb + ['due_date' => $h['due_date']]) . ($sb['submitted_at'] ? ' <span class="muted small">rendu le ' . fd(substr((string) $sb['submitted_at'], 0, 10)) . '</span>' : '');
                if ($sb['note']) echo '<div class="consigne small">' . e($sb['note']) . '</div>';
                if ($sb['file_path']) echo hw_file_html('rendu', (int) $sb['id'], $sb['mime'], 'Voir le travail rendu');
                if ($sb['comment']) echo '<div class="comment small">' . e($sb['comment']) . '</div>';
                echo '<form method="post" class="row" style="margin-top:4px">' . csrf_field() . '<input type="hidden" name="act" value="hw_comment"><input type="hidden" name="id" value="' . $sb['id'] . '"><input name="comment" placeholder="' . ($sb['comment'] ? 'Modifier le commentaire' : 'Commentaire pour la famille (bravo, à revoir…)') . '" style="flex:1;min-width:180px" maxlength="2000" required><button class="btn small">' . ($sb['comment'] ? 'Modifier' : 'Commenter') . '</button></form></div>';
            }
            echo '</div>';
        }
        echo '</div></div>';
        break;
    case 'absences':
        echo head_block('Mes absences', "Malade, en congé, une raison familiale ? Demandez votre absence ici, avec un justificatif si vous en avez un. Dès que l'institut l'accepte, vos séances de la période sont reportées en fin de forfait et les familles sont prévenues.");
        echo '<div class="grid2"><form method="post" enctype="multipart/form-data" class="panel form">' . csrf_field() . '<input type="hidden" name="act" value="abs_request"><h3 class="wide">Demander une absence</h3>'
            . '<label class="f">Du<input type="date" name="from" min="' . today() . '" value="' . today() . '" required></label><label class="f">Au<input type="date" name="to" min="' . today() . '" value="' . today() . '" required></label>'
            . '<label class="f wide">Motif<input name="reason" required maxlength="500" placeholder="Ex. : maladie, congé, raison familiale"></label>'
            . '<label class="f wide">Justificatif <span class="muted small">(facultatif : certificat, photo ou PDF)</span><input type="file" name="proof" accept="image/*,application/pdf"></label>'
            . '<p class="wide muted small" style="margin:0">Pour une absence le jour même, envoyez la demande puis prévenez aussi l\'institut par WhatsApp.</p>'
            . '<div class="wide"><button class="btn primary">Envoyer la demande</button></div></form>';
        echo '<div class="panel"><h3>Mes demandes</h3>';
        $ars = rows('SELECT * FROM absence_requests WHERE teacher_id = ? ORDER BY id DESC LIMIT 20', [$tid]);
        if (!$ars) echo '<p class="muted small" style="margin:0">Aucune demande.</p>';
        foreach ($ars as $r) echo '<div class="absreq"><b>' . ($r['start_date'] === $r['end_date'] ? fdl($r['start_date']) : 'Du ' . fd($r['start_date']) . ' au ' . fd($r['end_date'])) . '</b> <span class="pill ' . ($r['status'] === AR_OK ? 'p-ok' : ($r['status'] === AR_REFUS ? 'p-bad' : 'p-warn')) . '">' . e($r['status']) . '</span><br><span class="small">' . e($r['reason']) . '</span>'
            . ($r['decision_note'] ? '<br><span class="small muted">Réponse de l\'institut : ' . e($r['decision_note']) . '</span>' : '') . ($r['proof_path'] ? '<br><a class="small" href="' . url('fichier', ['ar' => $r['id']]) . '" target="_blank" rel="noopener">Justificatif</a>' : '') . '</div>';
        echo '</div></div>';
        break;
    case 'disponibilites':
        $t = row('SELECT * FROM teachers WHERE id = ?', [$tid]);
        $ds = rows('SELECT * FROM availabilities WHERE teacher_id = ? ORDER BY weekday, start_min', [$tid]);
        echo head_block('Mes disponibilités', "Heure d'Alger. L'institut cherche les créneaux des nouveaux élèves dans ces plages.");
        echo '<div class="panel">' . dispo_editor($ds, '', 'btn primary') . '</div>';
        $courses = array_column(rows('SELECT c.name FROM teacher_courses tc JOIN courses c ON c.id = tc.course_id WHERE tc.teacher_id = ?', [$tid]), 'name');
        echo '<div class="panel"><h3>Ma salle de cours</h3><p class="small" style="margin:0">' . (($t['zoom_link'] || $t['meet_link']) ? 'Vos élèves rejoignent le cours sur <b>' . ROOM_PLATFORMS[$t['room_pref'] === 'meet' ? 'meet' : 'zoom'] . '</b> par défaut.' : '<span class="pill p-warn">Aucun lien</span> Vos élèves n\'ont pas de bouton « Rejoindre ».') . ' <a class="btn small" href="' . url('prof/profil') . '#salle">Zoom ou Google Meet</a></p></div>';
        echo profile_panels_html($tid, $t);
        break;
    case 'calendrier':
        $w = monday(get('w', today()));
        echo head_block('Mon calendrier', "Votre semaine d'un coup d'œil : disponibilités, cours, séances d'essai et créneaux réservés par l'institut. Heure d'Alger.");
        echo '<div class="row"><a class="btn" href="' . url('prof/calendrier', ['w' => add_days($w, -7)]) . '" aria-label="Semaine précédente">‹</a><b class="num">' . fd($w) . ' – ' . fd(add_days($w, 6)) . '</b><a class="btn" href="' . url('prof/calendrier', ['w' => add_days($w, 7)]) . '" aria-label="Semaine suivante">›</a><a class="btn small" href="' . url('prof/calendrier') . '">Cette semaine</a></div>';
        echo week_calendar_html($tid, $w, false);
        echo '<p class="muted small" style="margin:6px 0 0">Pour changer vos disponibilités : <a href="' . url('prof/disponibilites') . '">Mes disponibilités</a>. Pour pointer une séance : <a href="' . url('prof') . '">Ma semaine</a>.</p>';
        break;
    case 'pointees':
        $m = get('m', substr(today(), 0, 7));
        $months = array_column(rows('SELECT DISTINCT substr(date,1,7) m FROM sessions WHERE teacher_id = ? AND status IN (?, ?, ?) ORDER BY m DESC LIMIT 12', [$tid, ST_FAITE, ST_ABSENT, ST_JUSTIF]), 'm');
        if (!in_array($m, $months, true)) array_unshift($months, $m);
        $qs = trim((string) get('q', ''));
        if ($qs !== '') $rs = filter_by_student(rows("$base AND s.status IN (?, ?, ?) ORDER BY s.date DESC, s.start_min DESC, st.name LIMIT 2000", [$tid, ST_FAITE, ST_ABSENT, ST_JUSTIF]), $qs);
        else $rs = rows("$base AND s.status IN (?, ?, ?) AND s.date LIKE ? ORDER BY s.date DESC, s.start_min DESC, st.name", [$tid, ST_FAITE, ST_ABSENT, ST_JUSTIF, "$m-%"]);
        $trs = rows('SELECT * FROM trials WHERE teacher_id = ? AND status IN (?, ?)' . ($qs !== '' ? '' : ' AND date LIKE ?') . ' ORDER BY date DESC, start_min DESC LIMIT 500', $qs !== '' ? [$tid, ST_FAITE, TR_ABSENT] : [$tid, ST_FAITE, TR_ABSENT, "$m-%"]);
        if ($qs !== '') $trs = array_values(array_filter($trs, fn($x) => str_contains(norm((string) $x['name']), norm($qs))));
        $nF = count(array_filter($rs, fn($x) => $x['status'] === ST_FAITE));
        $nMiss = count(array_filter($rs, fn($x) => $x['status'] === ST_FAITE && !trim((string) $x['report_content'])));
        echo head_block('Mes séances pointées', 'Les séances que vous avez déjà pointées. Vous pouvez corriger un rapport à tout moment ; chaque élève d\'un groupe a le sien.');
        echo '<form class="row" method="get"><input type="hidden" name="p" value="prof/pointees"><select name="m" data-autosubmit aria-label="Mois">';
        foreach ($months as $mm) echo '<option value="' . $mm . '"' . ($mm === $m ? ' selected' : '') . '>' . month_label($mm) . '</option>';
        echo '</select></form>' . student_search_form('prof/pointees', $qs, ['m' => $m]) . '<p class="small" style="margin:0"><b>' . count($rs) . '</b> séance(s) pointée(s)' . ($trs ? ' + <b>' . count($trs) . '</b> essai(s)' : '') . ' ' . ($qs !== '' ? 'pour « ' . e($qs) . ' », tous mois confondus' : 'ce mois-ci') . ' · <b>' . $nF . '</b> faite(s)' . ($nMiss ? ' · <span class="pill p-warn">' . $nMiss . ' rapport(s) manquant(s)</span>' : '') . '</p>';
        echo '<div class="panel"><div class="tbl-wrap"><table class="stack"><thead><tr><th>Date</th><th>Heure</th><th>Élève</th><th>Statut</th><th></th></tr></thead><tbody>';
        echo ($rs || $trs) ? session_rows_html($rs) . implode('', array_map('trial_done_row', $trs)) : '<tr><td class="muted" colspan="5">Aucune séance pointée ce mois-ci.</td></tr>';
        echo '</tbody></table></div></div>';
        break;
    case 'heures':
        $m = get('m', substr(today(), 0, 7));
        $pr = payroll($m, $tid);
        $months = array_column(rows('SELECT DISTINCT substr(date,1,7) m FROM sessions WHERE teacher_id = ? ORDER BY m DESC LIMIT 12', [$tid]), 'm') ?: [$m];
        echo head_block('Mes heures', 'Mises à jour à chaque séance pointée.');
        echo '<form class="row" method="get"><input type="hidden" name="p" value="prof/heures"><select name="m" data-autosubmit aria-label="Mois">';
        foreach ($months as $mm) echo '<option value="' . $mm . '"' . ($mm === $m ? ' selected' : '') . '>' . month_label($mm) . '</option>';
        echo '</select></form><div class="kpis" style="grid-template-columns:repeat(3,minmax(0,1fr))"><div class="kpi"><div class="eyebrow">Heures réalisées</div><div class="v">' . hrs($pr['hours']) . '</div></div><div class="kpi"><div class="eyebrow">Encore prévues</div><div class="v">' . hrs($pr['planned']) . '</div></div><div class="kpi"><div class="eyebrow">' . ($pr['closed'] ? 'Montant validé' : 'Montant estimé') . '</div><div class="v">' . money_pay($pr['amount']) . '</div></div></div>';
        echo '<div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Matière</th><th class="r">Heures</th><th class="r">Tarif</th><th class="r">Montant</th></tr></thead><tbody>';
        foreach ($pr['lines'] as $l) echo '<tr><td>' . e($l['subject']) . '</td><td class="r num">' . hrs($l['hours']) . '</td><td class="r num">' . money_pay($l['rate']) . '</td><td class="r num">' . money_pay($l['amount']) . '</td></tr>';
        if (!$pr['lines']) echo '<tr><td class="muted" colspan="4">Aucune heure pointée ce mois-ci.</td></tr>';
        echo '</tbody></table></div></div>';
        $det = $pr['sessions'] ?? [];
        echo '<div class="panel"><h3>Détail des séances facturées</h3>';
        if ($pr['closed'] && !$det) echo '<p class="muted small" style="margin:0">Mois clôturé : le relevé ci-dessus a été validé par l\'institut.</p>';
        elseif (!$det) echo '<p class="muted small" style="margin:0">Aucune séance facturée ce mois-ci.</p>';
        else {
            echo '<div class="tbl-wrap"><table><thead><tr><th>Date</th><th>Heure</th><th>Élève</th><th>Type</th><th class="r">Durée</th><th class="r">Tarif</th><th class="r">Montant</th></tr></thead><tbody>';
            $sum = 0;
            foreach ($det as $d) {
                $sum += $d['amount'];
                $lnk = !empty($d['ids']) ? ' <a class="small" href="' . url('prof/pointees', ['m' => $m]) . '#se' . (int) $d['ids'][0] . '">Rapport</a>' : '';
                echo '<tr><td class="num">' . fd($d['date']) . '</td><td class="num">' . hm((int) $d['start']) . '</td><td>' . e(implode(', ', array_unique($d['names']))) . $lnk . '</td><td>' . e($d['type']) . (!empty($d['group']) ? ' <span class="muted small">(groupe, payé une fois)</span>' : '') . '</td><td class="r num">' . hrs($d['min'] / 60) . '</td><td class="r num">' . ($d['rate'] === null ? '—' : money_pay($d['rate'])) . '</td><td class="r num">' . money_pay($d['amount']) . '</td></tr>';
            }
            echo '<tr class="total"><td colspan="6">Total du détail</td><td class="r num">' . money_pay($sum) . '</td></tr></tbody></table></div>';
        }
        echo '<p class="muted small" style="margin:8px 0 0">Les absences justifiées et les séances reportées ne sont pas payées. Une absence non justifiée est payée comme une séance faite.</p></div>';
        break;
    default:
        $w = monday(today());
        $toMark = rows("$base AND s.status = ? AND s.date <= ? ORDER BY s.date, s.start_min", [$tid, ST_PREVUE, today()]);
        $up = rows("$base AND s.date > ? AND s.date <= ? ORDER BY s.date, s.start_min", [$tid, today(), add_days($w, 13)]);
        $qs = trim((string) get('q', ''));
        if ($qs !== '') { $toMark = filter_by_student($toMark, $qs); $up = filter_by_student($up, $qs); }
        if (!val('SELECT 1 FROM teachers WHERE id = ? AND (zoom_link IS NOT NULL OR meet_link IS NOT NULL)', [$tid])) echo '<div class="flash info">Ajoutez votre lien Zoom ou Google Meet dans <a href="' . url('prof/profil') . '#salle">Mon profil</a> : vos élèves le retrouveront dans leur espace.</div>';
        echo head_block('Ma semaine', "Pointez chaque séance après le cours. Absence justifiée : la séance est reportée en fin de forfait, sans paiement. Absence non justifiée : l'heure est décomptée et payée. Heure d'Alger.", ' <a class="btn small ghost" href="' . url('prof/tickets') . '#nouveau">Signaler un problème</a>');
        // cours à pourvoir : l'institut propose un cours hors de ses disponibilités
        foreach (teacher_open_offers($tid) as $of) {
            $d = offer_detail($of);
            echo '<div class="panel" id="offres" style="border-color:var(--accent,#8a5a6a)"><h3>Cours à pourvoir</h3><p style="margin:0 0 6px"><b>' . e($of['course_label']) . '</b> · ' . e($d['detail']) . '<br>' . e($d['rythme']) . '<br>Horaires demandés : <b>' . e(windows_label(json_decode((string) $of['windows'], true) ?: [])) . '</b> (heure d\'Alger)</p>'
                . '<p class="muted small" style="margin:0 0 8px">Ces horaires ne sont pas dans vos disponibilités. Si vous acceptez, ils y sont ajoutés et l\'institut prépare la proposition pour la famille.</p>'
                . '<form method="post" class="row" style="gap:6px">' . csrf_field() . '<input type="hidden" name="act" value="offer_answer"><input type="hidden" name="id" value="' . (int) $of['id'] . '">'
                . '<button class="btn primary" name="answer" value="oui">J\'accepte ce cours</button><button class="btn" name="answer" value="non">Je ne peux pas</button></form></div>';
        }
        echo '<div class="panel">' . student_search_form('prof', $qs) . ($qs !== '' ? '<p class="muted small" style="margin:6px 0 0">Séances de « ' . e($qs) . ' » : à pointer, pointées récemment et à venir. Pour les anciennes séances : <a href="' . url('prof/pointees', ['q' => $qs]) . '">chercher dans mes séances pointées</a>.</p>' : '') . '</div>';
        echo '<div class="panel"><h3>À pointer ' . ($toMark ? '<span class="pill p-bad">' . count($toMark) . '</span>' : '') . '</h3>';
        echo $toMark ? '<div class="tbl-wrap"><table class="stack"><tbody>' . session_rows_html($toMark) . '</tbody></table></div>' : '<p class="muted" style="margin:0">Toutes vos séances passées sont pointées.</p>';
        $recentDone = rows("$base AND s.status IN (?, ?, ?) AND s.date <= ? AND s.date >= ? ORDER BY s.date DESC, s.start_min DESC, st.name", [$tid, ST_FAITE, ST_ABSENT, ST_JUSTIF, today(), add_days(today(), -AMEND_DAYS)]);
        if ($qs !== '') $recentDone = filter_by_student($recentDone, $qs);
        $recentTr = rows('SELECT * FROM trials WHERE teacher_id = ? AND status IN (?, ?) AND date <= ? AND date >= ? ORDER BY date DESC, start_min DESC', [$tid, ST_FAITE, TR_ABSENT, today(), add_days(today(), -AMEND_DAYS)]);
        if ($qs !== '') $recentTr = array_values(array_filter($recentTr, fn($x) => str_contains(norm((string) $x['name']), norm($qs))));
        if ($recentDone || $recentTr) echo '</div><div class="panel"><h3>Pointées récemment</h3><p class="muted small" style="margin:0 0 8px">Les ' . AMEND_DAYS . ' derniers jours : « Modifier » permet de corriger le rapport, la durée ou le statut. <a href="' . url('prof/pointees') . '">Toutes mes séances pointées</a></p><div class="tbl-wrap"><table class="stack"><tbody>' . session_rows_html($recentDone) . implode('', array_map('trial_done_row', $recentTr)) . '</tbody></table></div>';
        $trials = rows('SELECT * FROM trials WHERE teacher_id = ? AND status = ? AND date <= ? ORDER BY date, start_min', [$tid, ST_PREVUE, add_days($w, 13)]);
        if ($trials) {
            echo '</div><div class="panel"><h3>Séances d\'essai (' . trial_minutes() . ' min)</h3><p class="muted small" style="margin:0 0 8px">Un premier contact avant l\'inscription. Après la séance, pointez-la et laissez un mot pour l\'institut (niveau, attentes de l\'élève…).</p><div class="tbl-wrap"><table class="stack"><tbody>';
            $markForm = fn($t) => '<form method="post" class="row right">' . csrf_field() . '<input type="hidden" name="act" value="trial_status"><input type="hidden" name="id" value="' . $t['id'] . '"><input name="notes" maxlength="500" placeholder="Votre retour (niveau, attentes…)" aria-label="Votre retour" style="min-width:200px"><button class="btn small primary" name="status" value="' . ST_FAITE . '">Faite</button><button class="btn small" name="status" value="' . e(TR_ABSENT) . '">Élève absent</button></form>';
            $repDialog = fn($t) => '<dialog id="trep' . $t['id'] . '"><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="trial_report"><input type="hidden" name="id" value="' . $t['id'] . '"><h3 class="wide">Reporter l\'essai de ' . e($t['name']) . '</h3>'
                    . '<label class="f">Nouvelle date<input type="date" name="date" required min="' . today() . '" value="' . e($t['date']) . '"></label><label class="f">Heure (Alger)<input type="time" name="time" required step="900" value="' . hm((int) $t['start_min']) . '"></label>'
                    . '<label class="f wide">Motif<input name="reason" maxlength="250" required placeholder="Ex. : empêchement, problème de connexion…"></label>'
                    . '<p class="wide muted small" style="margin:0">L\'institut est prévenu et informe la famille du nouveau rendez-vous. L\'essai n\'est rémunéré qu\'une fois fait.</p>'
                    . '<div class="wide row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Reporter l\'essai</button></div></form></dialog>';
            $sets = [];   // les élèves d'un essai commun (binôme, groupe) sur une seule ligne
            foreach ($trials as $t) $sets[(int) ($t['joint_of'] ?: $t['id'])][] = $t;
            foreach ($sets as $grp) {
                $t = $grp[0];
                $started = has_started($t['date'], (int) $t['start_min']);
                if (count($grp) === 1) {
                    echo '<tr><td class="num">' . fd($t['date']) . '</td><td class="num">' . hm((int) $t['start_min']) . '</td><td><b>' . e($t['name']) . '</b><br><span class="muted small">' . e($t['course_label']) . (($tp = trial_partners($t)) ? ' · en binôme avec ' . e(implode(' et ', array_column($tp, 'name'))) : '') . '</span></td><td class="r">';
                    echo $started ? $markForm($t) : pill(ST_PREVUE) . ($GLOBALS['myZoom'] ? ' ' . zoom_button($GLOBALS['myZoom'], 'Zoom', 'btn small ghost') : '');
                    echo ($started ? '<br>' : ' ') . '<button type="button" class="btn small ghost" data-open="trep' . $t['id'] . '">Reporter</button>' . ($t['rescheduled_at'] ? '<br><span class="muted small">Déjà reportée</span>' : '');
                    echo $repDialog($t) . '</td></tr>';
                    continue;
                }
                echo '<tr><td class="num">' . fd($t['date']) . '</td><td class="num">' . hm((int) $t['start_min']) . '</td><td><b>Essai en ' . (count($grp) > 2 ? 'groupe' : 'binôme') . '</b> <span class="muted small">· ' . e($t['course_label']) . '</span>';
                foreach ($grp as $m) echo '<div class="trial-stu" style="margin-top:8px"><b>' . e($m['name']) . '</b>' . ($started ? '<br>' . $markForm($m) : '') . '</div>';
                echo '</td><td class="r">' . ($started ? '' : pill(ST_PREVUE) . ($GLOBALS['myZoom'] ? ' ' . zoom_button($GLOBALS['myZoom'], 'Zoom', 'btn small ghost') : '') . ' ')
                    . '<button type="button" class="btn small ghost" data-open="trep' . $t['id'] . '">Reporter le ' . (count($grp) > 2 ? 'groupe' : 'binôme') . '</button>' . ($t['rescheduled_at'] ? '<br><span class="muted small">Déjà reportée</span>' : '') . $repDialog($t) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div><div class="panel"><h3>À venir (2 semaines)</h3><div class="tbl-wrap"><table class="stack"><thead><tr><th>Date</th><th>Heure</th><th>Élève</th><th>Statut</th><th></th></tr></thead><tbody>';
        echo $up ? session_rows_html($up) : '<tr><td class="muted" colspan="5">Aucune séance prévue.</td></tr>';
        echo '</tbody></table></div></div>';
}
layout('Espace enseignant', ob_get_clean(), $nav, $current);
