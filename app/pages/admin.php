<?php
require_once APP . '/intake.php';
$u = require_role('admin');
$sub = explode('/', $p)[1] ?? '';
$sub = $sub ?: 'dash';
// Paramètres sans onglet : premier onglet autorisé pour ce poste
if ($sub === 'parametres' && get('t', '') === '' && $_SERVER['REQUEST_METHOD'] !== 'POST' && !can_page('parametres', 'catalogue')) {
    foreach (array_keys(TAB_DOMAIN) as $tk) if (can_page('parametres', $tk)) redirect(url('admin/parametres', ['t' => $tk]));
}
$pageOk = can_page($sub, $sub === 'parametres' ? (string) get('t', 'catalogue') : '');
if ($sub === 'tester') {   // test du lien de salle d'une enseignante : noté au journal, puis ouverture de la salle
    if (!can_page('tester')) { http_response_code(403); exit('Accès non autorisé pour votre poste.'); }
    try { header('Location: ' . room_test_link((int) get('id'), (string) get('k'))); exit; }
    catch (RuntimeException $ex) { flash($ex->getMessage(), 'bad'); redirect(url('admin/enseignant', ['id' => (int) get('id')])); }
}
$back = $_SERVER['HTTP_REFERER'] ?? url('admin/' . $sub);

/* =================== actions =================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    posted_full_name();   // « Prénom » + « Nom » → nom complet
    $act = (string) post('act');
    if (!can_act($act)) {   // droits du poste : vérifiés côté serveur, quel que soit le bouton affiché
        audit('acces_refuse', $act . ' · ' . admin_role()['name']);
        if ($act === 'msg_track') { http_response_code(403); exit; }
        flash('Votre poste (' . admin_role()['name'] . ') ne permet pas cette action. Demandez à la Directrice si vous en avez besoin.', 'bad');
        redirect($back);
    }
    if (in_array($act, SENSITIVE_ACTS, true)) require_recent_auth();
    if (!can_contacts()) {   // poste sans coordonnées : les numéros ne sont ni affichés ni modifiables, on garde ceux enregistrés
        if ($act === 'family_save' && ($fx = row('SELECT phone, phone2 FROM families WHERE id = ?', [(int) post('id')]))) { $_POST['phone'] = $fx['phone']; $_POST['phone2'] = $fx['phone2']; }
        if ($act === 'teacher_save' && ($tx = row('SELECT phone FROM teachers WHERE id = ?', [(int) post('id')]))) { $_POST['phone'] = $tx['phone']; $_POST['phone_prefix'] = ''; }
    }   // téléphone gardé : mot de passe ou code redemandé
    try {
        $id = (int) post('id');
        switch ($act) {
            case 'reauth':
                reauth_check((string) ($_POST['secret'] ?? ''));
                $r = (string) post('r');
                parse_str($r, $rq);
                $rp = (string) ($rq['p'] ?? 'admin'); unset($rq['p']);
                flash('Identité confirmée pour ' . REAUTH_MINUTES . ' minutes. Vous pouvez reprendre votre action.');
                redirect(preg_match('#^admin(/[a-z0-9_-]+)?$#', $rp) ? url($rp, $rq) : url('admin'));
            case 'ticket_reply':
                flash(ticket_admin_reply($id, (string) post('body'), save_upload('file'), (bool) post('internal'), (string) post('status')));
                redirect(url('admin/tickets', ['id' => $id]));
            case 'ticket_assign':
                flash(ticket_assign($id, (int) post('admin_id')));
                redirect(url('admin/tickets', ['id' => $id]));
            case 'role_save':
                $rid = role_save((int) post('id') ?: null, (string) post('name'), (array) ($_POST['lvl'] ?? []), (bool) post('contacts'));
                flash('Poste enregistré.');
                redirect(url('admin/parametres', ['t' => 'comptes']) . '#postes');
            case 'role_delete':
                role_delete($id);
                flash('Poste supprimé.', 'info');
                redirect(url('admin/parametres', ['t' => 'comptes']) . '#postes');
            case 'admin_role':
                admin_set_role($id, (int) post('role_id'));
                flash('Poste attribué : il s\'applique dès sa prochaine page.');
                redirect(url('admin/parametres', ['t' => 'comptes']));
            case 'device_revoke':
                revoke_device($id, (int) $u['id']);
                flash('Appareil déconnecté : il devra se reconnecter avec le mot de passe.');
                redirect(url('admin/parametres', ['t' => 'comptes']) . '#appareils');
            case 'devices_revoke_others':
                $n = revoke_devices((int) $u['id'], (int) ($_SESSION['trusted'] ?? 0));
                flash($n ? "$n appareil(s) déconnecté(s)." : 'Aucun autre appareil connecté.');
                redirect(url('admin/parametres', ['t' => 'comptes']) . '#appareils');
            case 'msg_track':   // appelé en arrière-plan au clic sur « Envoyer sur WhatsApp » / « Copier le message »
                record_msg($id, (string) post('kind'), (string) post('info', ''));
                http_response_code(204); exit;
            case 'msg_untrack':
                q('UPDATE requests SET last_msg = NULL, last_msg_info = NULL, last_msg_at = NULL, msg_waiting = 0 WHERE id = ?', [$id]);
                flash('Étiquette retirée.');
                break;
            case 'dem_choice':
                $r = row('SELECT * FROM requests WHERE id = ?', [$id]);
                if (post('accept') !== null && post('accept') !== '') {   // créneau hors disponibilités : la famille a choisi une option
                    $ix = (int) post('accept');
                    if (!isset((json_decode((string) $r['options'], true) ?: [])[$ix])) throw new RuntimeException('Option introuvable : recalculez les créneaux.');
                    update('requests', $id, ['choice' => $ix, 'choice_ok' => $ix, 'history' => trim((string) $r['history'] . "\n" . date('d/m H:i') . ' horaire hors disponibilités accepté par la famille')]);
                    msg_answered($id);
                    flash('Option retenue. Le message contient maintenant le forfait et le paiement : envoyez-le, puis « Marquer comme envoyé ».');
                    break;
                }
                $upd = ['choice' => (int) post('choice', $r['choice'] ?? 0)];
                if (post('hours') !== null && post('hours') !== '') $upd['hours'] = max(0.25, parse_hours(post('hours')));
                if (post('discount') !== null) $upd['discount'] = min(100, max(0, num(post('discount'))));
                if (isset($upd['choice']) && in_array($r['status'], [DEM_PROPOSE, DEM_REFUS], true) && ($c = hold_conflict(['choice' => $upd['choice']] + $r)))
                    throw new RuntimeException('Impossible de choisir ce créneau : ' . $c . '.');
                update('requests', $id, $upd);
                if (post('go') === 'propose') {
                    $n = hold_request($id);
                    record_msg($id, 'proposition');
                    $h = (string) val('SELECT held_until FROM requests WHERE id = ?', [$id]);
                    flash('Proposition marquée comme envoyée : en attente du paiement.' . (hold_days() > 0 ? ' Créneau réservé jusqu\'au ' . hold_until_label($h) . '.' : '') . ($n ? " $n autre" . ($n > 1 ? 's demandes recalculées' : ' demande recalculée') . ' (elles tombaient sur ce créneau).' : ''));
                }
                break;
            case 'famchg_decide':
                flash(decide_family_change($id, post('ok') === '1', (int) post('opt'), (string) post('why'), (string) post('from')));
                redirect(url('admin/creneaux'));
            case 'slotreq_decide':
                flash(decide_slot_request($id, post('ok') === '1', (string) post('why')));
                redirect(url('admin/creneaux'));
            case 'offer_create':
                flash(create_offer($id, (int) post('teacher_id')));
                redirect(url('admin/demandes', ['id' => $id]) . '#offres');
            case 'dem_hold_extend':
                $u = extend_hold($id);
                flash('Réservation prolongée jusqu\'au ' . hold_until_label($u) . '.');
                break;
            case 'dem_hold_release':
                release_hold($id);
                flash('Créneau libéré : il peut être proposé à une autre famille. La demande reste « Créneau proposé ».', 'info');
                break;
            case 'dem_back':
                update('requests', $id, ['status' => DEM_NOUVELLE]);
                refresh_request($id);
                break;
            case 'dem_recalc':
                if (!in_array(val('SELECT status FROM requests WHERE id = ?', [$id]), [DEM_NOUVELLE, DEM_ATTENTE], true)) throw new RuntimeException('Cette demande a déjà un créneau proposé : revenez au choix du créneau pour recalculer.');
                update('requests', $id, ['status' => DEM_NOUVELLE]);
                $r = refresh_request($id);
                flash($r['status'] === DEM_NOUVELLE ? 'Créneaux recalculés.' : 'Toujours aucun créneau : la demande reste en liste d\'attente.', $r['status'] === DEM_NOUVELLE ? 'ok' : 'info');
                break;
            case 'dem_group_new':
                update('requests', $id, ['group_new' => 1, 'status' => DEM_NOUVELLE]);
                $r = refresh_request($id);
                flash($r['status'] === DEM_NOUVELLE ? 'Créneaux de nouveau groupe calculés.' : 'Aucun créneau libre pour un nouveau groupe : la demande reste en attente.', $r['status'] === DEM_NOUVELLE ? 'ok' : 'info');
                break;
            case 'dem_to_indiv':
                if (!in_array(val('SELECT status FROM requests WHERE id = ?', [$id]), [DEM_NOUVELLE, DEM_ATTENTE], true)) throw new RuntimeException('Cette demande a déjà un créneau proposé.');
                $rr = row('SELECT type, history FROM requests WHERE id = ?', [$id]);
                update('requests', $id, ['type' => 'Individuel', 'group_new' => null, 'status' => DEM_NOUVELLE, 'history' => trim($rr['history'] . "\n" . date('d/m H:i') . ' passée en individuel (pas de groupe ' . mb_strtolower($rr['type']) . ')')]);
                $r = refresh_request($id);
                flash($r['status'] === DEM_NOUVELLE ? 'Demande passée en individuel : créneaux calculés.' : 'Demande passée en individuel, mais aucun créneau libre pour le moment.', $r['status'] === DEM_NOUVELLE ? 'ok' : 'info');
                break;
            case 'dem_validate':
                $why = proof_reason_from_post((string) post('method'), num(post('amount')), (bool) val('SELECT proof_path FROM requests WHERE id = ?', [$id]));
                $before = (int) val('SELECT COALESCE(MAX(id), 0) FROM payments');
                $proof = save_upload('proof');
                $out = validate_request($id, num(post('amount')), (string) post('method'), post('start') ?: null, $proof[0] ?? null, $proof[1] ?? null, !post('fee_field') || (bool) post('fee'));
                tag_no_proof($before, $why);
                flash('Validé : ' . implode(' · ', $out));
                break;
            case 'dem_refuse':
                update('requests', $id, ['status' => DEM_REFUS]);
                audit('justificatif_refuse', "DEM #$id");
                flash('Justificatif refusé : envoyez le message à la famille.', 'info');
                break;
            case 'dem_classer':
                update('requests', $id, ['status' => DEM_CLASSEE]);
                flash('Demande classée.');
                break;
            case 'dem_reopen':
                update('requests', $id, ['status' => DEM_NOUVELLE]);
                refresh_request($id);
                break;
            case 'trial_save':
                $pick = (string) post('pick', '');
                $d = ['id' => (int) post('trial_id'), 'request_id' => (int) post('request_id') ?: null, 'name' => post('name'), 'phone' => post('phone'), 'course_id' => (int) post('course_id'), 'partner_request_ids' => array_map('intval', (array) ($_POST['partner_request_ids'] ?? []))];
                if ($pick !== '' && $pick !== 'autre') { [$tid0, $date0, $st0] = explode('|', $pick) + [0, '', 0]; $d += ['teacher_id' => (int) $tid0, 'date' => $date0, 'start' => (int) $st0]; }
                else $d += ['teacher_id' => (int) post('teacher_id'), 'date' => (string) post('date'), 'start' => to_min((string) post('time'))];
                try { [$tid1, $tcode, $warn] = tx(fn() => save_trial($d)); }   // tous les élèves de la séance ou aucun
                catch (RuntimeException $ex) { flash($ex->getMessage(), 'bad'); redirect($back); }
                flash("Séance d'essai $tcode " . ($d['id'] ? 'déplacée' : 'programmée') . '. Envoyez le message WhatsApp à la famille.' . ($warn ? ' Attention : ' . implode(', ', $warn) . '.' : ''), $warn ? 'info' : 'ok');
                if ($lb = left_behind_msg()) flash($lb, 'bad');
                redirect($d['request_id'] ? url('admin/demandes', ['id' => $d['request_id']]) . '#essai' : url('admin/essais', ['id' => $tid1]));
            case 'trial_report':
                flash(reschedule_trial((int) post('id'), (string) post('date'), (int) to_min((string) post('time')), (string) post('reason')) . ' Envoyez le message WhatsApp à la famille.');
                if ($lb = left_behind_msg()) flash($lb, 'bad');
                redirect(url('admin/essais', ['id' => (int) post('id')]) . '#ess' . (int) post('id'));
            case 'trial_unmark':
                flash(unmark_trial($id));
                redirect(post('back') === 'pointees' ? url('admin/pointees', ['k' => 'essais', 'm' => (string) post('m')]) : url('admin/essais', ['id' => $id]) . '#ess' . $id);
            case 'trial_status':
                $more = set_trial_status($id, (string) post('status'), null, (string) post('notes', ''));
                flash("Séance d'essai : " . mb_strtolower((string) post('status')) . '.' . $more);
                break;
            case 'trial_partner':
                $warn = add_trial_partner($id, (int) post('partner_request_id'));
                flash("Élève ajouté à la séance d'essai (même heure, même enseignante). Envoyez le message aux deux familles." . ($warn ? ' Attention : ' . implode(', ', $warn) . '.' : ''), $warn ? 'info' : 'ok');
                break;
            case 'trial_paid':
                set_trial_paid($id, post('paid') === '1');
                flash(post('paid') === '1' ? "Séance d'essai payante : renvoyez le message à la famille." : "Séance d'essai offerte : renvoyez le message à la famille.");
                break;
            case 'trial_course':
                $warn = move_trial_course($id, (string) post('target'));
                flash("Séance d'essai déplacée vers l'autre formation. Renvoyez le message à la famille." . ($warn ? ' Attention : ' . implode(', ', $warn) . '.' : ''), $warn ? 'info' : 'ok');
                break;
            case 'trial_delete':
                $more = delete_trial($id);
                flash("Séance d'essai supprimée." . $more);
                redirect(str_contains($back, 'admin/essais') ? url('admin/essais') : $back);
            case 'search_run':
                $forms = posted_formations();
                if (!$forms) { $_SESSION['recherche'] = ['post' => $_POST, 'results' => []]; flash('Cochez au moins une formation.', 'bad'); redirect(url('admin/recherche')); }
                $_SESSION['recherche'] = ['post' => $_POST, 'results' => search_slots($forms, $_POST), 'at' => now_utc()];
                redirect(url('admin/recherche') . '#resultats');
            case 'search_clear':
                unset($_SESSION['recherche']);
                redirect(url('admin/recherche'));
            case 'search_use':
                $s = $_SESSION['recherche'] ?? null;
                $sid = (int) post('sid');
                if (!$s || !isset($s['results'][$sid])) { flash('Recherche expirée : relancez-la.', 'bad'); redirect(url('admin/recherche')); }
                $sp = $s['post'];
                $old = ['f' => [$sid => $sp['f'][$sid] ?? []], 'j' => $sp['j'] ?? [], 'age' => $sp['age'] ?? '', 'gender' => $sp['gender'] ?? '', 'audience' => $sp['audience'] ?? '', 'who' => 'new'];
                if (post('go') === 'inscrire') {
                    $o = $s['results'][$sid]['options'][(int) post('choice')] ?? null;
                    if (!$o) { flash('Cochez un créneau.', 'bad'); redirect(url('admin/recherche') . '#resultats'); }
                    if (!empty($o['groupe'])) $old['group_id'] = (int) $o['groupe'];
                    else { $old['teacher_id'] = (int) $o['tid']; $old['slot_day'] = array_map(fn($x) => (string) $x['jour'], $o['slots']); $old['slot_time'] = array_map(fn($x) => hm((int) $x['debut']), $o['slots']); }
                    $_SESSION['old_post'] = $old;
                    flash('Créneau repris de la recherche (heure d\'Alger) : complétez l\'élève et le forfait.');
                    redirect(url('admin/inscrire'));
                }
                $_SESSION['old_post'] = $old + ['wish_tz' => $sp['wish_tz'] ?? 'local'];
                flash('Critères repris de la recherche : complétez l\'élève puis ajoutez la demande.');
                redirect(url('admin/saisie'));
            case 'enr_direct':
                $forms = posted_formations();
                $back = url('admin/inscrire', array_filter(['eleve' => post('who') === 'existing' ? (int) post('student_id') : null]));
                try {
                    if (count($forms) !== 1) throw new RuntimeException(count($forms) ? 'Une seule formation à la fois : pour une deuxième formation, faites une seconde inscription.' : 'Choisissez la formation.');
                    $f = reset($forms);
                    $slots = array_map(fn($x) => [$x['jour'], $x['debut'], $x['duree'] ?? 0], slots_from_post());
                    $res = direct_enroll(['student_id' => post('who') === 'existing' ? (int) post('student_id') : null,
                        'name' => post('name'), 'first_name' => post('first_name', ''), 'last_name' => post('last_name', ''), 'phone' => post('phone'), 'parent_name' => post('parent_name'), 'email' => post('email'), 'age' => post('age'), 'gender' => post('gender'), 'audience' => post('audience'),
                        'topics' => $f['topics'], 'level' => $f['level'], 'type' => $f['type'], 'minutes' => $f['minutes'],
                        'teacher_id' => (int) post('teacher_id'), 'slots' => $slots, 'group_id' => (int) post('group_id') ?: null,
                        'hours' => parse_hours(post('hours')), 'start' => post('start'), 'discount' => num(post('discount', '0')), 'amount' => num(post('amount', '0')), 'method' => post('method'), 'force' => (bool) post('force'), 'fee' => !post('fee_field') || (bool) post('fee')]);
                } catch (RuntimeException $ex) {
                    $_SESSION['old_post'] = $_POST;
                    flash($ex->getMessage(), 'bad');
                    redirect($back);
                }
                flash('Inscription créée : ' . implode(' · ', $res['lines']) . ". Pensez au message d'affectation à l'enseignante (cadre plus bas).");
                redirect(url('admin/inscription', ['id' => $res['enrollment_id']]));
            case 'dem_delete':
                flash(delete_request($id));
                redirect(url('admin/demandes'));
            case 'dem_update':
            case 'dem_new':
                $isUpd = post('act') === 'dem_update';
                $forms = posted_formations();
                if (!$isUpd && post('who') === 'existing') {
                    $st = row('SELECT s.*, f.phone fphone, f.parent_name fparent, f.email femail FROM students s JOIN families f ON f.id = s.family_id WHERE s.id = ?', [(int) post('student_id')]);
                    if (!$st) { $_SESSION['old_post'] = $_POST; flash("Choisissez l'élève dans la liste.", 'bad'); redirect(url('admin/saisie')); }
                    $_POST['name'] = $st['name']; $_POST['first_name'] = (string) ($st['first_name'] ?? split_name($st['name'])[0]); $_POST['last_name'] = (string) ($st['last_name'] ?? split_name($st['name'])[1]); $_POST['phone'] = (string) $st['fphone']; $_POST['parent_name'] = (string) $st['fparent']; $_POST['email'] = (string) ($st['email'] ?: $st['femail']);
                    $_POST['age'] = (string) ($st['age'] ?? ''); $_POST['gender'] = (string) $st['gender']; $_POST['audience'] = (string) $st['audience'];
                    $existing = $st;
                }
                $err = trim((string) post('name')) === '' || (trim((string) post('phone')) === '' && empty($existing)) ? "Le prénom, le nom de l'élève et son numéro WhatsApp sont obligatoires."
                    : (!$forms ? 'Cochez au moins une formation.' : ($isUpd && count($forms) > 1 ? 'Une demande porte sur une seule formation : pour une autre formation, saisissez une nouvelle demande.' : ''));
                if ($err) { $_SESSION['old_post'] = $_POST; flash($err, 'bad'); redirect(url('admin/saisie', $isUpd ? ['id' => $id] : [])); }
                $age = (int) post('age') ?: null;
                $base = ['name' => (string) post('name'), 'first_name' => (string) post('first_name', ''), 'last_name' => (string) post('last_name', ''), 'phone' => (string) post('phone'), 'email' => (string) post('email', ''), 'parent_name' => (string) post('parent_name', ''),
                    'age' => $age, 'audience' => in_array(post('audience'), publics(), true) ? post('audience') : audience_for_age($age, 'Adultes'),
                    'gender' => in_array(post('gender'), GENRES, true) ? post('gender') : null, 'wish_is_alger' => post('wish_tz') === 'alger',
                    'wish_text' => (string) post('wish_text', ''), 'trial' => (bool) post('trial')] + dispos_base(posted_dispos());
                if (!$base['ranges']) $base['wish_min'] = 18 * 60;
                if (!empty($existing)) $base += ['student_id' => (int) $existing['id'], 'family_id' => (int) $existing['family_id']];
                if ($isUpd) {
                    $f = reset($forms);
                    flash(update_request($id, ['topics' => $f['topics'], 'course_id' => $f['topics'][0]] + $f + $base));
                    msg_answered($id);   // nouvelles disponibilités saisies : la famille a répondu
                    redirect(url('admin/demandes', ['id' => $id]));
                }
                [$ids] = create_requests_for($forms, $base, 'Saisie manuelle');
                flash(count($ids) > 1 ? count($ids) . ' demandes ajoutées (une par formation), créneaux calculés.' : 'Demande ajoutée, créneaux calculés.');
                redirect(url('admin/demandes', ['id' => $ids[0] ?? 0]));
            case 'pkg_pay':
                $pk = row('SELECT p.*, e.student_id FROM packages p JOIN enrollments e ON e.id = p.enrollment_id WHERE p.id = ?', [$id]);
                $why = proof_reason_from_post((string) post('method'), num(post('amount')), false);
                $proof = save_upload('proof');
                insert_coded('payments', 'PAY', ['student_id' => $pk['student_id'], 'package_id' => $id, 'paid_on' => post('date') ?: today(), 'amount' => num(post('amount')),
                    'method' => post('method'), 'kind' => 'Forfait', 'proof_path' => $proof[0] ?? null, 'proof_mime' => $proof[1] ?? null, 'created_at' => now_utc(), 'no_proof_reason' => $proof ? null : $why]);
                audit('paiement', $pk['code'] . ' ' . post('amount'));
                flash('Paiement enregistré.');
                break;
            case 'pkg_price':
                update('packages', $id, ['price' => num(post('price')), 'price_note' => (string) post('price_note')]);
                audit('prix_impose', "FOR #$id " . post('price') . ' ' . post('price_note'));
                flash('Prix du forfait modifié.');
                break;
            case 'enr_renew':
                $why = proof_reason_from_post((string) post('method'), num(post('amount')), false);
                $before = (int) val('SELECT COALESCE(MAX(id), 0) FROM payments');
                $proof = save_upload('proof');
                $out = renew($id, parse_hours(post('hours')), num(post('amount')), (string) post('method'), $proof[0] ?? null, $proof[1] ?? null);
                tag_no_proof($before, $why);
                flash('Renouvelé : ' . implode(' · ', $out));
                break;
            case 'enr_package':
                $enr = row('SELECT * FROM enrollments WHERE id = ?', [$id]);
                $gj = (int) post('join_group', 0);
                if ($gj) {
                    $g = group_row($gj);
                    if (!$g || (int) $g['course_id'] !== (int) $enr['course_id'] || $g['type'] !== $enr['type']) throw new RuntimeException('Groupe incompatible.');
                    if (count(group_members($gj)) >= group_capacity($g['type'])) throw new RuntimeException('Ce groupe est complet.');
                    update('enrollments', $id, ['group_id' => $gj, 'teacher_id' => $g['teacher_id']]);
                }
                $out = create_package($id, parse_hours(post('hours')), (int) post('minutes', 60), (string) (post('start') ?: add_days(today(), 1)), slots_from_post(), num(post('amount')),
                    (string) post('method'), post('price') !== '' && post('price') !== null ? num(post('price')) : null, (string) post('price_note', ''));
                if (!$gj && is_group_type($enr['type'])) $out[] = 'Groupe ' . start_group($id) . ' créé : les autres élèves peuvent le rejoindre';
                elseif ($gj) $out[] = 'Ajouté(e) au groupe ' . $g['code'];
                flash('Créé : ' . implode(' · ', $out));
                break;
            case 'enr_slots':
                $out = change_slots($id, slots_from_post(), (int) post('minutes', 60), post('from') === 'unpointed');
                flash(implode(' · ', $out));
                break;
            case 'enr_group_join':
                $out = join_group($id, (int) post('group_id'));
                $n = refresh_waiting();
                flash(implode(' · ', $out));
                break;
            case 'enr_group_start':
                $code = start_group($id);
                $n = refresh_waiting();
                flash("Groupe $code créé avec cette inscription." . ($n ? " $n demande(s) en attente ont maintenant un créneau." : ''));
                break;
            case 'group_zoom':
                $m = room_choice_save('class_groups', $id);
                audit('salle_groupe', "GRP #$id · " . (string) post('room_pref'));
                flash($m);
                break;
            case 'group_status':
                update('class_groups', $id, ['status' => post('status') === 'Fermé' ? 'Fermé' : 'Actif']);
                audit('groupe_statut', "GRP #$id " . post('status'));
                flash(post('status') === 'Fermé' ? 'Groupe fermé aux nouvelles inscriptions.' : 'Groupe rouvert aux nouvelles inscriptions.');
                break;
            case 'enr_teacher':
            case 'enr_teacher_new':
                $slotsNew = null; $tidNew = (int) post('teacher_id');
                if ($act === 'enr_teacher_new') {
                    $o = ($_SESSION['tchange_opts'][$id] ?? [])[(int) post('opt', -1)] ?? null;
                    if (!$o) throw new RuntimeException('Choisissez une des propositions (la page était peut-être restée ouverte trop longtemps : rechargez-la).');
                    $tidNew = (int) $o['tid']; $slotsNew = $o['slots'];
                } elseif (!array_filter(teacher_change_candidates($id), fn($c) => $c['free'] && $c['t']['id'] === $tidNew)) throw new RuntimeException("Cette enseignante n'est pas libre aux créneaux actuels (ou ne convient plus) : rechargez la page.");
                $lines = change_teacher_full($id, $tidNew, $slotsNew, (string) post('reason'), (string) post('from') ?: null);
                unset($_SESSION['tchange'][$id], $_SESSION['tchange_opts'][$id]);
                $_SESSION['after_change'][$id] = true;
                flash(implode(' · ', $lines) . '. Envoyez les deux messages ci-dessous.');
                redirect(url('admin/inscription', ['id' => $id]));
            case 'enr_teacher_search':
                $_SESSION['tchange'][$id] = ['post' => ['j' => $_POST['j'] ?? []], 'options' => teacher_change_options($id, posted_dispos())];
                redirect(url('admin/inscription', ['id' => $id]) . '#changer');
            case 'student_delete':
                $r = delete_student($id);
                flash($r['msg']);
                redirect($r['family_id'] ? url('admin/famille', ['id' => $r['family_id']]) : url('admin/eleves'));
            case 'teacher_delete':
                flash(delete_teacher($id));
                redirect(url('admin/parametres'));
            case 'group_leave':
                $eid = (int) post('enrollment_id');
                $back = post('back') === 'inscription' ? url('admin/inscription', ['id' => $eid]) : url('admin/groupes');
                flash(leave_group($eid, post('mode') === 'arreter' ? 'arreter' : 'replanifier'));
                redirect($back);
            case 'group_add':
                $eid = (int) post('enrollment_id');
                if (!$eid) throw new RuntimeException('Choisissez l\'élève à ajouter.');
                flash(implode(' · ', join_group($eid, $id)));
                break;
            case 'pkg_edit':
                $pkd = ['hours' => parse_hours(post('hours')), 'minutes' => (int) post('minutes'), 'start' => post('start'), 'discount' => num(post('discount', '0')),
                    'recalc' => post('recalc') === '1', 'price' => num(post('price')), 'price_note' => post('price_note')];
                // changement de date de début : aperçu d'abord, puis confirmation
                if (post('confirm') !== '1' && (string) post('start') !== '' && (string) post('start') !== (string) val('SELECT start_date FROM packages WHERE id = ?', [$id])) {
                    $_SESSION['pkg_preview'] = ['id' => $id, 'post' => array_intersect_key($_POST, array_flip(['hours', 'minutes', 'start', 'discount', 'recalc', 'price', 'price_note'])), 'res' => update_package_preview($id, $pkd)];
                    break;
                }
                flash(update_package($id, $pkd));
                break;
            case 'pkg_delete':
                flash(delete_package($id));
                break;
            case 'pay_edit':
                $proof = save_upload('proof');
                flash(update_payment((int) post('payment_id'), ['amount' => num(post('amount')), 'date' => post('date'), 'method' => post('method'), 'note' => post('note')], $proof));
                break;
            case 'pay_delete':
                flash(delete_payment((int) post('payment_id')));
                break;
            case 'enr_delete':
                $sid = (int) val('SELECT student_id FROM enrollments WHERE id = ?', [$id]);
                $fid = (int) val('SELECT family_id FROM students WHERE id = ?', [$sid]);
                flash(delete_enrollment($id));
                redirect($fid ? url('admin/famille', ['id' => $fid]) : url('admin/eleves'));
            case 'support_move':
                flash(move_supports((int) post('course_id'), (array) ($_POST['move'] ?? []), (string) post('collection', ''), (int) post('from_course') ?: null));
                redirect(url('admin/parametres', ['t' => 'supports']));
            case 'support_import':
                $f = $_FILES['list'] ?? null;
                if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $f['size'] > 2 * 1048576) throw new RuntimeException('Joignez le fichier de liste (CSV, 2 Mo au plus).');
                flash(import_supports((int) post('course_id'), (string) file_get_contents($f['tmp_name']), (int) user()['id']));
                redirect(url('admin/parametres', ['t' => 'supports']));
            case 'support_add':
                flash(add_support($_POST, 'admin', (int) user()['id']));
                break;
            case 'support_del':
                flash(delete_support((int) post('support_id'), 'admin', (int) user()['id']));
                break;
            case 'support_decide':
                flash(decide_support($id, post('decision') === 'ok', $_POST), post('decision') === 'ok' ? 'ok' : 'info');
                redirect(url('admin/parametres', ['t' => 'supports']) . '#propositions');
            case 'abs_teacher':
            case 'abs_closure':
                $res = record_absence(post('act') === 'abs_teacher' ? ABS_ENS : ABS_FERM, (int) post('teacher_id') ?: null, (string) post('from'), (string) post('to'), (string) post('reason'));
                $_SESSION['abs_last'] = $res;
                flash($res['sessions'] . ' séance(s) reportée(s) en fin de forfait (non payées, non décomptées). Les messages aux familles sont prêts ci-dessous.');
                break;
            case 'enr_renew_remind':
                $x = null;
                foreach (renewals_list() as $rw) if ((int) $rw['id'] === $id) $x = $rw;
                if (!$x || !$x['phone']) throw new RuntimeException('Inscription introuvable ou sans téléphone.');
                mark_renew_reminded($id);
                redirect(wa_link((string) $x['phone'], msg_renew($x)));
            case 'absreq_accept':
            case 'absreq_refuse':
                $res = decide_absence_request($id, post('act') === 'absreq_accept', (string) post('note', ''));
                if ($res['absence']) $_SESSION['abs_last'] = $res['absence'];
                $_SESSION['ar_last'] = $id;
                flash($res['message'], post('act') === 'absreq_accept' ? 'ok' : 'info');
                break;
            case 'abs_student':
                flash(record_student_leave((int) post('enrollment_id'), (string) post('from'), (string) post('to'), (string) post('reason'), 'admin', post('notice') ? str_replace('T', ' ', (string) post('notice')) . ':00' : null)['message']);
                break;
            case 'abs_delete':
                flash(delete_absence($id));
                break;
            case 'enr_zoom':
                $m = room_choice_save('enrollments', $id);
                audit('salle_eleve', "INS #$id · " . (string) post('room_pref'));
                flash($m);
                break;
            case 'req_newcode':
                $rq = row('SELECT * FROM requests WHERE id = ?', [$id]);
                if (!$rq || !$rq['enrollment_id']) throw new RuntimeException('Demande introuvable.');
                confirmation_access($rq, true);
                flash('Nouveau code créé et joint au message de confirmation. L\'ancien ne fonctionne plus.');
                break;
            case 'enr_rebalance':
                $mv = rebalance_payments($id, true);
                flash($mv ? 'Paiements rééquilibrés : ' . implode(' · ', array_map(fn($m) => money($m['amount']) . ' de ' . $m['from_code'] . ' vers ' . $m['to_code'], $mv)) . '.' : 'Rien à rééquilibrer.');
                break;
            case 'enr_pause':
                flash(pause_enrollment($id, (string) post('reason'), (string) post('until'), (string) post('pause_from') ?: null));
                $_SESSION['after_status'][$id] = 'pause';
                break;
            case 'enr_resume':
                $tidR = (int) post('teacher_id') ?: null;
                $slotsR = isset($_POST['slot_day']) ? slots_from_post() : null;
                $tidBefore = (int) val('SELECT teacher_id FROM enrollments WHERE id = ?', [$id]);
                $msgs = resume_enrollment($id, (string) post('from'), $tidR, $slotsR, (int) post('minutes') ?: null);
                $_SESSION['after_resume'][$id] = ['new_teacher' => (int) val('SELECT teacher_id FROM enrollments WHERE id = ?', [$id]) !== $tidBefore];
                flash(implode(' ', $msgs));
                break;
            case 'enr_status':
                $curSt = (string) val('SELECT status FROM enrollments WHERE id = ?', [$id]);
                if (post('status') === 'Suspendue' && $curSt === 'Active') { flash(pause_enrollment($id, (string) post('reason') ?: 'Sans motif précisé')); break; }
                if (post('status') === 'Active' && $curSt === 'Suspendue') throw new RuntimeException('Pour reprendre les cours, utilisez le cadre « Reprendre les cours » : il vérifie que le créneau est encore libre et recrée les séances.');
                if (post('status') === 'Terminée') { flash(end_enrollment($id, (string) post('end_reason'), (string) post('end_note'), (string) post('end_date') ?: null)); $_SESSION['after_status'][$id] = 'fin'; break; }
                update('enrollments', $id, ['status' => in_array(post('status'), ['Active', 'Suspendue', 'Terminée'], true) ? post('status') : 'Active'] + (post('status') === 'Active' ? ['end_reason' => null, 'ended_on' => null] : []));
                if (post('status') !== 'Active') q('UPDATE sessions SET status = ?, marked_at = ?, marked_by = ? WHERE enrollment_id = ? AND status = ? AND date >= ?', [ST_ANNULEE, now_utc(), 'administration', $id, ST_PREVUE, today()]);
                audit('inscription_statut', "INS #$id " . post('status'));
                flash('Statut de l\'inscription mis à jour.');
                break;
            case 'sched_generate':
                $n = generate_sessions($id);
                flash("$n séance(s) ajoutée(s) au planning.");
                break;
            case 'sess_status':
                $withReport = post('status') === ST_FAITE && isset($_POST['actual_min']);
                set_session_status($id, (string) post('status'), null, $withReport ? (int) post('actual_min') : null, $withReport ? report_from_post() : null);
                flash('Séance mise à jour.');
                break;
            case 'cand_accept':
                $ntid = application_accept($id);
                flash('Candidature acceptée : la fiche enseignante est créée avec ses formations et disponibilités. Vérifiez-la, puis créez son code d\'accès en bas de page.');
                redirect(url('admin/enseignant', ['id' => $ntid]));
            case 'phone_restore':
                require_once APP . '/backup_compare.php';
                flash(phone_restore($id, (string) post('phone'), (string) post('phone2', '')));
                redirect(url('admin/parametres', ['t' => 'numeros']) . '&' . http_build_query(['b' => array_filter(explode(',', (string) post('back')))]));
            case 'cand_note':
                q('UPDATE teacher_applications SET admin_notes = ? WHERE id = ?', [mb_substr(trim((string) post('notes')), 0, 2000) ?: null, $id]);
                flash('Note enregistrée.');
                break;
            case 'cand_refuse':
                application_refuse($id, (string) post('reason'));
                flash('Candidature refusée.');
                break;
            case 'profreq_accept':
                flash(teacher_profile_decide($id, true));
                break;
            case 'profreq_refuse':
                flash(teacher_profile_decide($id, false, (string) post('reason')));
                break;
            case 'sess_unreport':
                flash(cancel_report($id));
                break;
            case 'sess_unmark':
                flash(unmark_session($id));
                break;
            case 'sess_report_edit':
                update_session_report($id, (int) post('actual_min') ?: null, report_from_post());
                flash('Durée et rapport enregistrés.');
                break;
            case 'enr_unpaid':
                flash(implode(' ', record_unpaid_sessions($id, array_filter((array) ($_POST['dates'] ?? [])), (int) post('minutes', 60), (string) post('content', ''))));
                break;
            case 'sess_report':
                $code = reschedule_session($id, (string) post('date'), (int) to_min((string) post('time')), (string) post('reason'));
                flash("Séance reportée ($code).");
                if ($lb = left_behind_msg()) flash($lb, 'bad');
                break;
            case 'dups_remove':
                flash(remove_recreated_duplicates());
                redirect(url('admin/parametres', ['t' => 'controle']));
            case 'group_resync':
                flash(group_resync($id));
                redirect(url('admin/parametres', ['t' => 'controle', 'grp' => $id]) . '#groupes');
            case 'pointage_repair':
                flash(implode(' · ', pointage_repair((int) post('teacher_id'))));
                redirect(url('admin/parametres', ['t' => 'controle', 'ens' => (int) post('teacher_id')]));
            case 'sess_fix':
                $code = correct_session($id, (string) post('date'), (int) to_min((string) post('time')));
                flash("Date et heure corrigées ($code).");
                break;
            case 'student_add':
                if (trim((string) post('first_name')) === '') throw new RuntimeException("Indiquez au moins le prénom du nouveau membre.");
                $fam = row('SELECT * FROM families WHERE id = ?', [$id]);
                if (!$fam) throw new RuntimeException('Famille introuvable.');
                $age = (int) post('age') ?: null;
                [$nsid, $ncode] = insert_coded('students', 'EL', ['family_id' => $id, 'name' => post('name'), 'first_name' => post('first_name'), 'last_name' => post('last_name', ''),
                    'age' => $age, 'gender' => in_array(post('gender'), GENRES, true) ? post('gender') : null, 'audience' => in_array(post('audience'), publics(), true) ? post('audience') : audience_for_age($age, 'Adultes'),
                    'email' => post('email', ''), 'fee_paid' => post('fee_paid') ? 1 : 0, 'status' => 'Actif', 'tz' => tz_from_tel((string) $fam['phone']), 'country' => pays_from_tz(tz_from_tel((string) $fam['phone'])), 'created_at' => now_utc()]);
                audit('eleve_ajoute', "$ncode " . post('name') . " (famille #$id)");
                flash("$ncode " . post('name') . ' ajouté(e) à la famille.');
                redirect(url('admin/famille', ['id' => $id]) . "#el-$nsid");
            case 'student_save':
                if (trim((string) post('first_name')) === '') throw new RuntimeException("Le prénom de l'élève est obligatoire.");
                update('students', $id, ['name' => post('name'), 'first_name' => post('first_name'), 'last_name' => post('last_name', ''), 'age' => post('age') !== '' ? (int) post('age') : null, 'audience' => post('audience'), 'gender' => post('gender'),
                    'email' => post('email'), 'status' => post('status'), 'notes' => post('notes'), 'fee_paid' => post('fee_paid') ? 1 : 0]);
                audit('eleve_modifie', "EL #$id");
                flash('Fiche élève enregistrée.');
                break;
            case 'family_save':
                tx(function () use ($id) { set_family_phones($id, (string) post('phone'), (string) post('phone2', '')); update('families', $id, ['parent_name' => post('parent_name'), 'email' => post('email')]); });
                flash('Famille enregistrée.');
                break;
            case 'family_merge':
                $other = family_by_phone(norm_tel((string) post('other_phone')));
                if (!$other) throw new RuntimeException('Aucune famille avec ce numéro.');
                // la famille gardée est celle de la fiche ouverte ; l'autre y est réunie
                flash(merge_families((int) $other['id'], $id));
                redirect(url('admin/famille', ['id' => $id]));
            case 'student_move':
                $other = family_by_phone(norm_tel((string) post('other_phone')));
                if (!$other) throw new RuntimeException('Aucune famille avec ce numéro : créez-la d\'abord, ou corrigez le numéro.');
                flash(move_student($id, (int) $other['id']));
                redirect(url('admin/famille', ['id' => $other['id']]));
            case 'family_code':
                $code = new_access_code('famille', $id);
                $f = row('SELECT * FROM families WHERE id = ?', [$id]);
                $_SESSION['shown_code'] = ['tel' => $f['phone'], 'text' => tpl('acces', ['prenom' => first_name(['parent_name' => $f['parent_name'], 'name' => (string) val('SELECT name FROM students WHERE family_id = ? ORDER BY id LIMIT 1', [$id])]), 'url' => base_url(), 'code' => $code])];
                flash('Nouveau code créé. L\'ancien ne fonctionne plus.');
                break;
            case 'teacher_save':
                $tid = save_teacher($id ?: null);
                $n = refresh_waiting();
                flash('Enseignant enregistré.' . ($n ? " $n demande(s) en attente ont maintenant un créneau." : ''));
                redirect(url('admin/enseignant', ['id' => $tid]));
            case 'teacher_code':
                $code = new_access_code('enseignant', $id);
                $t = row('SELECT * FROM teachers WHERE id = ?', [$id]);
                $_SESSION['shown_code'] = ['tel' => $t['phone'], 'text' => tpl('acces_enseignante', ['prenom' => explode(' ', $t['name'])[0], 'url' => base_url(), 'code' => $code])];
                flash('Nouveau code créé. L\'ancien ne fonctionne plus.');
                break;
            case 'dispo_add':
                add_dispo($id, (int) post('weekday'), (string) post('from'), (string) post('to'));
                $n = refresh_waiting();
                flash('Plage ajoutée.' . ($n ? " $n demande(s) en attente ont maintenant un créneau." : ''));
                break;
            case 'dispo_edit':
                update_dispo($id, (int) post('dispo_id'), (int) post('weekday'), (string) post('from'), (string) post('to'));
                $n = refresh_waiting();
                flash('Plage modifiée. Les cours déjà programmés ne changent pas.' . ($n ? " $n demande(s) en attente ont maintenant un créneau." : ''));
                break;
            case 'dispo_del':
                q('DELETE FROM availabilities WHERE id = ? AND teacher_id = ?', [(int) post('dispo_id'), $id]);
                flash('Plage supprimée.');
                break;
            case 'course_add':
                $sid = (int) post('subject_id');
                if (post('new_subject')) $sid = insert('subjects', ['name' => post('new_subject'), 'price_ind' => 0, 'price_bin' => 0, 'price_col' => 0, 'sort' => 99]);
                if (!post('name')) throw new RuntimeException('Indiquez le nom de la formation.');
                if (course_by_label((string) post('name'))) throw new RuntimeException('Cette formation existe déjà.');
                insert('courses', ['subject_id' => $sid, 'name' => post('name'), 'sort' => 99]);
                flash('Formation ajoutée. Cochez-la chez les enseignants qui la proposent.');
                break;
            case 'prices_save':
                foreach ((array) ($_POST['price'] ?? []) as $sid => $pr) update('subjects', (int) $sid, ['price_ind' => num($pr['ind'] ?? 0), 'price_bin' => num($pr['bin'] ?? 0), 'price_col' => num($pr['col'] ?? 0)]);
                audit('tarifs');
                flash('Tarifs enregistrés.');
                break;
            case 'pay_save':
                set_setting('devise_salaires', mb_substr(trim((string) post('devise_salaires')), 0, 8) ?: '€');
                set_setting('mode_remuneration', post('mode_remuneration') === 'eleve' ? 'eleve' : 'seance');
                foreach (PAY_KEYS as $type => $k) set_setting($k, post($k) === '' || post($k) === null ? '' : (string) max(0, num(post($k))));
                audit('remuneration', pay_mode() . ' ' . json_encode(common_rates(), JSON_UNESCAPED_UNICODE) . ' ' . pay_currency());
                flash('Rémunération enregistrée.');
                break;
            case 'pay_apply_all':
                $n = (int) val('SELECT COUNT(DISTINCT teacher_id) FROM teacher_rates');
                q('DELETE FROM teacher_rates');
                audit('remuneration_commune', "$n enseignante(s) passées au tarif commun");
                flash("$n enseignante(s) passée(s) au tarif commun.");
                break;
            case 'settings_save':
                foreach (['max_binome', 'max_collectif'] as $k) if (isset($_POST[$k]) && (int) post($k) < 2) throw new RuntimeException('Un groupe compte au moins 2 élèves.');
                if (isset($_POST['lien_cours'])) $_POST['lien_cours'] = clean_meeting_link(post('lien_cours'));
                if (isset($_POST['site_web'])) {
                    $sw = rtrim((string) post('site_web'), '/');
                    if ($sw !== '' && !preg_match('#^https://[a-z0-9.-]+\.[a-z]{2,}$#i', $sw)) throw new RuntimeException("Adresse du site : indiquez seulement le début, par exemple https://www.institutelanis.com");
                    $_POST['site_web'] = $sw;
                }
                foreach (['indicatif_defaut', 'indicatif_enseignants'] as $k) if (isset($_POST[$k]) && !preg_match('/^\+\d{1,4}$/', (string) post($k))) throw new RuntimeException('Indicatif invalide : écrivez par exemple +213 ou +33.');
                if (isset($_POST['form_options'])) { $_POST['afficher_tarifs'] = post('afficher_tarifs') ? '1' : '0'; $_POST['essai_actif'] = post('essai_actif') ? '1' : '0'; $_POST['essai_formulaire'] = post('essai_formulaire') ? '1' : '0'; $_POST['notifications'] = post('notifications') ? '1' : '0';
                if (isset($_POST['garde_creneau_fin'])) $_POST['garde_creneau_fin'] = (string) min(120, max(0, (int) post('garde_creneau_fin')));
                if (isset($_POST['rappel_minutes'])) $_POST['rappel_minutes'] = (string) min(120, max(0, (int) post('rappel_minutes'))); $_POST['rapports_famille'] = post('rapports_famille') ? '1' : '0'; }
                if (isset($_POST['duree_essai'])) $_POST['duree_essai'] = (string) min(120, max(15, (int) post('duree_essai')));
                if (isset($_POST['prix_essai'])) $_POST['prix_essai'] = (string) max(0, num(post('prix_essai')));
                if (isset($_POST['prix_essai_supp'])) $_POST['prix_essai_supp'] = trim((string) post('prix_essai_supp')) === '' ? '' : (string) max(0, num(post('prix_essai_supp')));
                if (isset($_POST['duree_reservation'])) $_POST['duree_reservation'] = (string) min(30, max(0, (int) post('duree_reservation')));
                if (isset($_POST['relance_jours'])) $_POST['relance_jours'] = (string) min(30, max(1, (int) post('relance_jours')));
                if (isset($_POST['age_max_garcons'])) $_POST['age_max_garcons'] = trim((string) post('age_max_garcons')) === '' ? '' : (string) min(99, max(3, (int) post('age_max_garcons')));
        foreach (['nom_institut', 'relance_jours', 'frais_inscription', 'seuil_renouvellement', 'semaines_forfait', 'indicatif_defaut', 'indicatif_enseignants', 'modalites_paiement', 'coordonnees_paiement', 'lien_cours', 'date_demarrage', 'max_binome', 'max_collectif', 'site_web', 'afficher_tarifs', 'essai_actif', 'essai_formulaire', 'notifications', 'rappel_minutes', 'garde_creneau_fin', 'duree_essai', 'prix_essai', 'prix_essai_supp', 'age_max_garcons', 'duree_reservation', 'rapports_famille', 'delai_conge_eleve', 'seuil_absence_longue'] as $k)
                    if (isset($_POST[$k])) set_setting($k, (string) post($k));
                audit('reglages');
                flash('Réglages enregistrés.');
                break;
            case 'template_save':
                q('UPDATE templates SET body = ? WHERE k = ?', [(string) ($_POST['body'] ?? ''), (string) post('k')]);
                flash('Message enregistré.');
                break;
            case 'admin_add':
                if (strlen((string) ($_POST['password'] ?? '')) < 10) throw new RuntimeException('Le mot de passe doit faire au moins 10 caractères.');
                if (!filter_var(post('email'), FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Adresse e-mail invalide.');
                if (val('SELECT COUNT(*) FROM admins WHERE email = ?', [mb_strtolower((string) post('email'))])) throw new RuntimeException('Un compte existe déjà avec cet e-mail.');
                $newRole = row('SELECT * FROM admin_roles WHERE id = ?', [(int) post('role_id')]);
                if (!$newRole) throw new RuntimeException('Choisissez le poste de la personne.');
                if ((int) $newRole['is_director'] && !is_director()) throw new RuntimeException('Seule une Directrice peut créer une autre Directrice.');
                insert('admins', ['email' => mb_strtolower((string) post('email')), 'name' => post('name'), 'password_hash' => password_hash((string) $_POST['password'], PASSWORD_DEFAULT), 'active' => 1, 'role_id' => (int) $newRole['id'], 'created_at' => now_utc()]);
                audit('admin_ajoute', (string) post('email'));
                flash('Compte administrateur ajouté.');
                break;
            case 'admin_toggle':
                if ($id === (int) $u['id']) throw new RuntimeException('Vous ne pouvez pas désactiver votre propre compte.');
                if (is_director($id) && !is_director()) throw new RuntimeException('Seule une Directrice peut désactiver une Directrice.');
                if (is_director($id) && (int) val('SELECT active FROM admins WHERE id = ?', [$id]) && (int) val('SELECT COUNT(*) FROM admins a JOIN admin_roles r ON r.id = a.role_id WHERE r.is_director = 1 AND a.active = 1 AND a.id <> ?', [$id]) < 1) throw new RuntimeException('Il doit rester au moins une Directrice active.');
                $a = row('SELECT * FROM admins WHERE id = ?', [$id]);
                if (!$a) throw new RuntimeException('Compte introuvable.');
                $on = (int) $a['active'] ? 0 : 1;
                if (!$on && (int) val('SELECT COUNT(*) FROM admins WHERE active = 1') <= 1) throw new RuntimeException('Il doit rester au moins un administrateur actif.');
                update('admins', $id, ['active' => $on]);
                if (!$on) { revoke_devices($id); push_forget('admin', $id); }
                audit($on ? 'admin_reactive' : 'admin_desactive', $a['email']);
                flash($on ? 'Compte réactivé.' : 'Compte désactivé : la personne est déconnectée et ne peut plus se connecter.');
                break;
            case 'admin_2fa_reset':
                if (is_director($id) && !is_director()) throw new RuntimeException('Seule une Directrice peut réinitialiser une Directrice.');
                if ($id === (int) $u['id']) throw new RuntimeException('Pour votre propre compte, utilisez « Désactiver la double vérification » ci-dessous.');
                $a = row('SELECT email FROM admins WHERE id = ?', [$id]);
                update('admins', $id, ['totp_enabled' => 0, 'totp_secret' => null, 'recovery_codes' => null]);
                audit('admin_2fa_reinitialisee', (string) ($a['email'] ?? $id));
                flash('Double vérification réinitialisée : la personne devra la réactiver à sa prochaine connexion.');
                break;
            case 'totp_start':
                $_SESSION['totp_setup'] = totp_new_secret();
                break;
            case 'totp_confirm':
                $sec = (string) ($_SESSION['totp_setup'] ?? '');
                if ($sec === '' || !totp_verify($sec, preg_replace('/\D/', '', (string) post('otp')))) { record_failure('admin:' . $u['email'], 'admin2fa'); throw new RuntimeException('Code incorrect : vérifiez que l\'heure de votre téléphone est automatique, puis réessayez avec le code affiché.'); }
                update('admins', (int) $u['id'], ['totp_secret' => $sec, 'totp_enabled' => 1]);
                unset($_SESSION['totp_setup']);
                $_SESSION['shown_recovery'] = new_recovery_codes((int) $u['id']);
                audit('admin_2fa_activee');
                flash('Double vérification activée. Notez vos codes de secours maintenant.');
                break;
            case 'totp_cancel':
                unset($_SESSION['totp_setup']);
                break;
            case 'totp_disable':
            case 'totp_recovery':
                $a = row('SELECT * FROM admins WHERE id = ?', [$u['id']]);
                if (!password_verify((string) ($_POST['current'] ?? ''), $a['password_hash'])) throw new RuntimeException('Mot de passe incorrect.');
                if ($act === 'totp_disable') {
                    update('admins', (int) $u['id'], ['totp_enabled' => 0, 'totp_secret' => null, 'recovery_codes' => null]);
                    audit('admin_2fa_desactivee');
                    flash('Double vérification désactivée.', 'info');
                } else {
                    $_SESSION['shown_recovery'] = new_recovery_codes((int) $u['id']);
                    audit('admin_codes_secours_regeneres');
                    flash('Nouveaux codes de secours créés : les anciens ne fonctionnent plus.');
                }
                break;
            case 'admin_password':
                $a = row('SELECT * FROM admins WHERE id = ?', [$u['id']]);
                if (!password_verify((string) ($_POST['current'] ?? ''), $a['password_hash'])) throw new RuntimeException('Mot de passe actuel incorrect.');
                if (strlen((string) ($_POST['password'] ?? '')) < 10) throw new RuntimeException('Le nouveau mot de passe doit faire au moins 10 caractères.');
                update('admins', (int) $u['id'], ['password_hash' => password_hash((string) $_POST['password'], PASSWORD_DEFAULT)]);
                $nDev = revoke_devices((int) $u['id'], (int) ($_SESSION['trusted'] ?? 0));
                flash('Mot de passe modifié.' . ($nDev ? " $nDev autre(s) appareil(s) déconnecté(s)." : ''));
                break;
            case 'payroll_close':
                $m = (string) post('month');
                $pr = payroll($m, $id);
                if (!$pr['closed']) insert('payroll_runs', ['month' => $m, 'teacher_id' => $id, 'hours' => $pr['hours'], 'amount' => $pr['amount'], 'details' => json_encode($pr['lines'], JSON_UNESCAPED_UNICODE), 'closed_at' => now_utc()]);
                audit('salaire_cloture', "$m ENS #$id " . $pr['amount']);
                flash('Mois clôturé pour cet enseignant : les séances de ce mois ne peuvent plus changer.');
                break;
            case 'payroll_reopen':
                q('DELETE FROM payroll_runs WHERE month = ? AND teacher_id = ?', [(string) post('month'), $id]);
                audit('salaire_reouverture', post('month') . " ENS #$id");
                flash('Mois rouvert.');
                break;
            case 'identity_logos':
                $done = [];
                foreach (['logo' => 'Logo', 'logo_carre' => 'Icône'] as $k => $l) {
                    if (post($k . '_remove')) { brand_remove($k); $done[] = "$l retiré"; continue; }
                    if (brand_store_upload($k, $k)) $done[] = "$l enregistré";
                }
                audit('identite_images', implode(', ', $done));
                flash($done ? implode(' · ', $done) . '.' : 'Aucune image choisie.', $done ? 'ok' : 'info');
                break;
            case 'identity_colors':
                $changed = false;
                foreach (['couleur_principale', 'couleur_secondaire', 'couleur_texte', 'couleur_fond'] as $k) {
                    $v = strtoupper((string) post($k));
                    if (!hex_ok($v)) throw new RuntimeException('Couleur invalide : écrivez-la sous la forme #1F6F5C.');
                    if ($v !== brand_setting($k)) { set_setting($k, $v); $changed = true; }
                }
                foreach (['police_titres', 'police_texte'] as $k) if (isset(POLICES[(string) post($k)])) set_setting($k, (string) post($k));
                if ($changed) set_setting('couleurs_avancees', '');   // les nuances sont recalculées à partir des nouvelles couleurs
                audit('identite_couleurs', json_encode(array_map('brand_setting', ['couleur_principale', 'couleur_secondaire', 'couleur_texte', 'couleur_fond', 'police_titres', 'police_texte'])));
                flash('Couleurs et polices enregistrées.');
                break;
            case 'identity_region':
                if (!isset(TZ_VILLES[(string) post('fuseau_institut')]) && !in_array((string) post('fuseau_institut'), timezone_identifiers_list(), true)) throw new RuntimeException('Fuseau horaire inconnu.');
                $dev = mb_substr(trim((string) post('devise_eleves')), 0, 8);
                if ($dev === '') throw new RuntimeException('Indiquez la devise des élèves (symbole ou code, par exemple EUR ou MAD).');
                $oldTz = tz_ref();
                set_setting('fuseau_institut', (string) post('fuseau_institut'));
                set_setting('devise_eleves', $dev);
                set_setting('devise_position', post('devise_position') === 'avant' ? 'avant' : 'apres');
                set_setting('separateur_decimal', post('separateur_decimal') === '.' ? '.' : ',');
                audit('identite_region', tz_ref() . ' ' . $dev);
                flash($oldTz !== tz_ref() ? 'Région enregistrée. Fuseau changé : les heures déjà enregistrées gardent leur valeur et sont maintenant lues en ' . heure_ref() . '.' : 'Région enregistrée.', $oldTz !== tz_ref() ? 'info' : 'ok');
                break;
            case 'wizard_save':
                $st = max(1, min(6, (int) post('step')));
                $lim = fn($k, $n = 120) => mb_substr(trim((string) post($k, '')), 0, $n);
                switch ($st) {
                    case 1:
                        if ($lim('nom_institut') === '') throw new RuntimeException("Indiquez le nom de l'institut.");
                        set_setting('nom_institut', $lim('nom_institut'));
                        $sw = rtrim($lim('site_web', 190), '/');
                        if ($sw !== '' && !preg_match('#^https://[a-z0-9.-]+\.[a-z]{2,}$#i', $sw)) throw new RuntimeException('Site web : indiquez seulement le début, par exemple https://www.mon-institut.com');
                        set_setting('site_web', $sw);
                        foreach (['logo', 'logo_carre'] as $k) brand_store_upload($k, $k);
                        $changed = false;
                        foreach (['couleur_principale', 'couleur_secondaire', 'couleur_texte', 'couleur_fond'] as $k) { $v = strtoupper((string) post($k)); if (hex_ok($v) && $v !== brand_setting($k)) { set_setting($k, $v); $changed = true; } }
                        if ($changed) set_setting('couleurs_avancees', '');
                        foreach (['police_titres', 'police_texte'] as $k) if (isset(POLICES[(string) post($k)])) set_setting($k, (string) post($k));
                        break;
                    case 2:
                        if (!in_array((string) post('fuseau_institut'), timezone_identifiers_list(), true)) throw new RuntimeException('Fuseau horaire inconnu.');
                        if ($lim('devise_eleves', 8) === '') throw new RuntimeException('Indiquez la devise des élèves.');
                        foreach (['indicatif_defaut', 'indicatif_enseignants'] as $k) if ($lim($k) !== '' && !preg_match('/^\+\d{1,4}$/', $lim($k))) throw new RuntimeException('Indicatif invalide : écrivez par exemple +213 ou +33.');
                        set_setting('fuseau_institut', (string) post('fuseau_institut'));
                        set_setting('devise_eleves', $lim('devise_eleves', 8));
                        set_setting('devise_position', post('devise_position') === 'avant' ? 'avant' : 'apres');
                        set_setting('separateur_decimal', post('separateur_decimal') === '.' ? '.' : ',');
                        foreach (['indicatif_defaut', 'indicatif_enseignants'] as $k) set_setting($k, $lim($k));
                        if (trim((string) setting('devise_salaires', '')) === '') set_setting('devise_salaires', $lim('devise_eleves', 8));
                        break;
                    case 3:
                        if (!(int) val('SELECT COUNT(*) FROM subjects')) {
                            $ck = (string) post('catalogue');
                            if (!isset(CATALOGUES[$ck])) throw new RuntimeException('Choisissez un modèle de catalogue.');
                            apply_catalogue($ck);
                            audit('configuration', "catalogue $ck");
                            if ((int) val('SELECT COUNT(*) FROM subjects')) { flash('Catalogue créé. Indiquez maintenant vos tarifs.'); redirect(url('admin/configuration', ['e' => 3])); }
                        }
                        foreach ((array) ($_POST['price'] ?? []) as $sid => $pr) update('subjects', (int) $sid, ['price_ind' => num($pr['ind'] ?? 0), 'price_bin' => num($pr['bin'] ?? 0), 'price_col' => num($pr['col'] ?? 0)]);
                        break;
                    case 4:
                        foreach (['max_binome', 'max_collectif'] as $k) if ((int) post($k) < 2) throw new RuntimeException('Un groupe compte au moins 2 élèves.');
                        set_setting('frais_inscription', (string) max(0, num(post('frais_inscription'))));
                        set_setting('semaines_forfait', (string) max(1, (int) post('semaines_forfait')));
                        set_setting('seuil_renouvellement', (string) max(0, num(post('seuil_renouvellement'))));
                        foreach (['max_binome', 'max_collectif'] as $k) set_setting($k, (string) (int) post($k));
                        if (isset(TERMES_ENSEIGNANT[(string) post('terme_enseignant')])) set_setting('terme_enseignant', (string) post('terme_enseignant'));
                        set_setting('essai_actif', post('essai_actif') ? '1' : '0');
                        set_setting('duree_essai', (string) min(120, max(15, (int) post('duree_essai'))));
                        set_setting('prix_essai', (string) max(0, num(post('prix_essai'))));
                        break;
                    case 5:
                        $lines = array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 40), preg_split('/\R/', (string) ($_POST['moyens_paiement'] ?? ''))), fn($x) => $x !== '')));
                        if (!$lines) throw new RuntimeException('Indiquez au moins un moyen de paiement.');
                        set_setting('moyens_paiement', json_encode($lines, JSON_UNESCAPED_UNICODE));
                        set_setting('coordonnees_paiement', mb_substr((string) ($_POST['coordonnees_paiement'] ?? ''), 0, 2000));
                        set_setting('modalites_paiement', $lim('modalites_paiement', 190));
                        $pk = (string) post('pack');
                        if (isset(MESSAGE_PACKS[$pk]) && $pk !== (string) setting('pack_messages', '')) tx(function () use ($pk) {
                            set_setting('pack_messages', $pk);
                            q('DELETE FROM templates');
                            foreach (MESSAGE_PACKS[$pk]['messages'] as $k => [$label, $body]) insert('templates', ['k' => $k, 'label' => $label, 'body' => $body]);
                        });
                        break;
                    case 6:
                        set_setting('devise_salaires', $lim('devise_salaires', 8) ?: devise_eleves());
                        set_setting('mode_remuneration', post('mode_remuneration') === 'eleve' ? 'eleve' : 'seance');
                        foreach (PAY_KEYS + ['Essai' => 'remu_essai'] as $k) set_setting($k, post($k) === '' || post($k) === null ? '' : (string) max(0, num(post($k))));
                        break;
                }
                $cur = (string) setting('config_etape', 'fini');
                if ($cur !== 'fini') set_setting('config_etape', $st >= 6 ? 'fini' : (string) max((int) $cur, $st + 1));
                audit('configuration', "étape $st");
                if ($st >= 6) { flash('Configuration terminée. Ajoutez maintenant vos enseignants, ou importez-les avec vos élèves.'); redirect(url('admin')); }
                redirect(url('admin/configuration', ['e' => $st + 1]));
            case 'lists_save':
                if (isset(TERMES_ENSEIGNANT[(string) post('terme_enseignant')])) set_setting('terme_enseignant', (string) post('terme_enseignant'));
                $tl = [];
                foreach (TYPES as $t) { $v = mb_substr(trim((string) ($_POST['types_libelles'][$t] ?? '')), 0, 40); if ($v !== '' && $v !== $t) $tl[$t] = $v; }
                set_setting('types_libelles', $tl ? json_encode($tl, JSON_UNESCAPED_UNICODE) : '');
                $pl = []; $used = [];
                foreach ((array) ($_POST['plages'] ?? []) as $x) {
                    $l = mb_substr(trim((string) ($x['l'] ?? '')), 0, 40);
                    if ($l === '') continue;
                    $a = to_min((string) ($x['a'] ?? '')); $b = to_min((string) ($x['b'] ?? ''));
                    if ($a === null || $b === null || $b <= $a) throw new RuntimeException("Moment « $l » : indiquez une heure de début et une heure de fin après le début.");
                    $k = preg_replace('/[^a-z0-9]/', '', (string) ($x['k'] ?? '')) ?: substr(preg_replace('/[^a-z0-9]/', '', norm($l)), 0, 12) ?: 'm';
                    while (isset($used[$k])) $k .= '2';
                    $used[$k] = true;
                    $pl[] = [$k, $l, $a, $b, !empty($x['on'])];
                }
                if (!array_filter($pl, fn($x) => $x[4])) throw new RuntimeException('Gardez au moins un moment actif.');
                usort($pl, fn($x, $y) => $x[2] <=> $y[2]);
                set_setting('plages_horaires', json_encode($pl, JSON_UNESCAPED_UNICODE));
                foreach (['moyens_paiement' => 'un moyen de paiement', 'niveaux' => 'un niveau', 'publics' => 'un public'] as $k => $what) {
                    $lines = array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 40), preg_split('/\R/', (string) ($_POST[$k] ?? ''))), fn($x) => $x !== '')));
                    if (!$lines) throw new RuntimeException("Indiquez au moins $what.");
                    set_setting($k, json_encode($lines, JSON_UNESCAPED_UNICODE));
                }
                $jd = to_min((string) post('journee_debut')); $jf = to_min((string) post('journee_fin'));
                if ($jd === null || $jf === null || $jf <= $jd) throw new RuntimeException('Journée entière : la fin doit être après le début.');
                set_setting('journee_debut', (string) $jd); set_setting('journee_fin', (string) $jf);
                if (($hd = to_min((string) post('heure_souhaitee_defaut'))) !== null) set_setting('heure_souhaitee_defaut', (string) $hd);
                audit('listes', (string) setting('terme_enseignant') . ' · ' . count($pl) . ' moments');
                flash('Listes enregistrées.');
                break;
            case 'catalogue_apply':
                $ck = (string) post('catalogue');
                if (!isset(CATALOGUES[$ck])) throw new RuntimeException('Modèle de catalogue inconnu.');
                $nAdded = apply_catalogue($ck);
                audit('catalogue_modele', "$ck : $nAdded formation(s)");
                flash($nAdded ? "$nAdded formation(s) ajoutée(s). Fixez leurs tarifs dans Tarifs élèves et cochez-les chez les enseignants qui les proposent." : 'Toutes ces formations existent déjà.', $nAdded ? 'ok' : 'info');
                break;
            case 'pack_apply':
                $pk = (string) post('pack');
                if (!isset(MESSAGE_PACKS[$pk])) throw new RuntimeException('Jeu de messages inconnu.');
                if (post('confirm') !== 'REMPLACER') throw new RuntimeException('Tapez REMPLACER en majuscules pour confirmer : tous les messages seront remplacés.');
                tx(function () use ($pk) {
                    set_setting('pack_messages', $pk);
                    q('DELETE FROM templates');
                    foreach (MESSAGE_PACKS[$pk]['messages'] as $k => [$label, $body]) insert('templates', ['k' => $k, 'label' => $label, 'body' => $body]);
                });
                audit('messages_jeu', $pk);
                flash('Messages remplacés par le jeu « ' . MESSAGE_PACKS[$pk]['label'] . ' ».');
                break;
            case 'import_std':
                require_once ROOT . '/tools/import_standard.php';
                $typ = (string) post('type');
                if (!isset(import_models()[$typ])) throw new RuntimeException('Choisissez le type de données.');
                $f = $_FILES['fichier'] ?? null;
                if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Choisissez le fichier rempli (.xlsx ou .csv).');
                if ($f['size'] > 5 * 1048576) throw new RuntimeException('Fichier trop lourd (5 Mo au maximum).');
                $rowsIn = import_read($typ, $f['tmp_name'], (string) $f['name']);
                $apply = post('mode') === 'apply';
                $rep = $typ === 'inscriptions' || !$apply ? import_standard($typ, $rowsIn, $apply) : tx(fn() => import_standard($typ, $rowsIn, true));
                $_SESSION['import_std_report'] = $rep + ['file' => (string) $f['name']];
                redirect(url('admin/importer') . '#rapport');
            case 'data_reset':
                // Vide les données de travail (essai) : élèves, familles, enseignants, inscriptions, forfaits, séances, paiements, demandes, groupes.
                // Garde les comptes administrateurs, les réglages, le catalogue, les tarifs et les messages.
                if (post('confirm') !== 'VIDER') throw new RuntimeException('Tapez VIDER en majuscules pour confirmer.');
                $me = row('SELECT * FROM admins WHERE id = ?', [user()['id']]);
                if (!$me || !password_verify((string) ($_POST['password'] ?? ''), $me['password_hash'])) throw new RuntimeException('Mot de passe incorrect.');
                tx(function () {
                    foreach (['trials', 'sessions', 'schedules', 'payments', 'packages', 'requests', 'enrollments', 'class_groups', 'students', 'families', 'availabilities', 'teacher_rates', 'teacher_courses', 'payroll_runs', 'teachers'] as $t) q("DELETE FROM $t");
                    q("DELETE FROM settings WHERE k LIKE 'seq!_%' ESCAPE '!'");   // les codes repartent de 1 sur une base vide
                    set_setting('donnees_demo', '0');
                });
                audit('donnees_videes', 'base vidée avant reprise');
                flash('Données vidées. Vous pouvez importer vos données.');
                redirect(url('admin/importer'));
            case 'demo_fill':
                require_once ROOT . '/tools/demo.php';
                $res = demo_fill();
                flash('Données de démonstration créées : ' . implode(', ', array_map(fn($k, $v) => "$v $k", array_keys($res), $res)) . '.');
                redirect(url('admin'));
            default:
                throw new RuntimeException('Action inconnue.');
        }
    } catch (RuntimeException $ex) {
        flash($ex->getMessage(), 'bad');
    }
    redirect($back);
}

/* =================== helpers d'écriture =================== */
function save_teacher(?int $id): int
{
    $name = trim((string) post('name'));
    if ($name === '') throw new RuntimeException('Indiquez le nom de l\'enseignant.');
    $courseIds = array_map('intval', (array) ($_POST['courses'] ?? []));
    if (!$courseIds) throw new RuntimeException('Cochez au moins une formation.');
    $data = ['name' => $name, 'phone' => norm_tel((string) post('phone'), $al, preg_match('/^\+\d{1,4}$/', (string) post('phone_prefix')) ? (string) post('phone_prefix') : (string) setting('indicatif_enseignants', '+213')), 'status' => post('status') === 'Inactif' ? 'Inactif' : 'Actif', 'max_students' => (int) post('max_students', 8),
        'levels' => implode(', ', (array) ($_POST['levels'] ?? [])), 'audiences' => implode(', ', (array) ($_POST['audiences'] ?? [])),
        'types' => implode(', ', (array) ($_POST['types'] ?? [])), 'genders' => implode(', ', (array) ($_POST['genders'] ?? [])), 'country' => post('country'), 'notes' => post('notes'), 'zoom_link' => clean_meeting_link(post('zoom_link'), 'zoom') ?: null, 'meet_link' => clean_meeting_link(post('meet_link'), 'meet') ?: null, 'room_pref' => post('room_pref') === 'meet' && post('meet_link') ? 'meet' : (post('zoom_link') || !post('meet_link') ? 'zoom' : 'meet'),
        'title' => in_array(post('title'), teacher_titles(), true) ? post('title') : teacher_titles()[0]];
    return tx(function () use ($id, $data, $courseIds) {
        if ($id) update('teachers', $id, $data);
        else [$id] = insert_coded('teachers', 'ENS', $data + ['created_at' => now_utc()]);
        q('DELETE FROM teacher_courses WHERE teacher_id = ?', [$id]);
        foreach (array_unique($courseIds) as $c) insert('teacher_courses', ['teacher_id' => $id, 'course_id' => $c]);
        if (can('salaires', 2)) {   // les taux appartiennent à la rubrique Salaires
            q('DELETE FROM teacher_rates WHERE teacher_id = ?', [$id]);
            foreach ((array) ($_POST['rate'] ?? []) as $sid => $byType) foreach ((array) $byType as $type => $v)
                if ($v !== '' && in_array($type, TYPES, true)) insert('teacher_rates', ['teacher_id' => $id, 'subject_id' => (int) $sid, 'type' => $type, 'rate' => num($v)]);
        }
        if ($data['status'] === 'Inactif') push_forget('enseignant', $id);
        audit('enseignant', "ENS #$id " . $data['name']);
        return $id;
    });
}

/* =================== modèles d'import à télécharger =================== */
if ($sub === 'importer' && get('modele')) {
    require_once ROOT . '/tools/import_standard.php';
    $csv = import_template_csv((string) get('modele'));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modele-' . preg_replace('/[^a-z]/', '', (string) get('modele')) . '.csv"');
    echo $csv;
    exit;
}

/* =================== données d'en-tête =================== */
$counts = [
    'demandes' => (int) val('SELECT COUNT(*) FROM requests WHERE status IN (?, ?, ?)', [DEM_NOUVELLE, DEM_PROPOSE, DEM_VERIF]),
    'late' => (int) val('SELECT COUNT(*) FROM sessions WHERE status = ? AND date < ?', [ST_PREVUE, today()]),
    'absreq' => count(pending_absence_requests()),
    'slotreq' => count(pending_slot_requests()),
    'cand' => (int) val('SELECT COUNT(*) FROM teacher_applications WHERE status = ?', [APP_PENDING]) + (int) val('SELECT COUNT(*) FROM teacher_profile_requests WHERE status = ?', ['En attente']),
    'essais' => (int) val('SELECT COUNT(*) FROM trials WHERE status = ? AND date <= ?', [ST_PREVUE, today()]) + (int) val('SELECT COUNT(*) FROM requests WHERE trial = 1 AND status = ? AND NOT EXISTS (SELECT 1 FROM trials t WHERE t.request_id = requests.id)', [DEM_NOUVELLE]),
];
$nav = [['admin', 'Tableau de bord', 0], ['admin/nouveau', '+ Nouvelle inscription', 0], ['admin/demandes', 'Demandes', $counts['demandes']], ['admin/essais', "Séances d'essai", $counts['essais']], ['admin/planning', 'Planning', $counts['late']], ['admin/pointees', 'Séances pointées', 0], ['admin/tickets', 'Tickets', can('tickets') ? tickets_todo_count() : 0], ['admin/absences', 'Absences et congés', $counts['absreq']], ['admin/creneaux', 'Changements', $counts['slotreq']], ['admin/eleves', 'Élèves', 0], ['admin/groupes', 'Groupes', 0],
    ['admin/forfaits', 'Forfaits et paiements', 0], ['admin/salaires', 'Salaires', 0], ['admin/enseignantes', 'Enseignantes', $counts['cand']], ['admin/parametres', 'Paramètres', 0]];
$current = 'admin' . ($sub === 'dash' ? '' : '/' . $sub);
$current = ['admin/saisie' => get('id') ? 'admin/demandes' : 'admin/nouveau', 'admin/inscrire' => 'admin/nouveau', 'admin/recherche' => 'admin/nouveau', 'admin/seance' => 'admin/planning', 'admin/inscription' => 'admin/eleves', 'admin/famille' => 'admin/eleves', 'admin/enseignant' => 'admin/enseignantes', 'admin/candidatures' => 'admin/enseignantes', 'admin/import' => 'admin/parametres'][$current] ?? $current;

require APP . '/pages/admin_views.php';
$fn = 'admin_view_' . str_replace('-', '_', $sub);
if (!function_exists($fn)) { http_response_code(404); $fn = 'admin_view_dash'; }
// menu : seulement les rubriques autorisées pour ce poste
$nav = array_values(array_filter($nav, fn($n) => $n[0] === 'admin/parametres' || can_page(substr($n[0], 6) ?: 'dash')));   // Paramètres : toujours (sa propre sécurité dans Comptes)
if (!$pageOk) { http_response_code(403); audit('acces_refuse', 'page ' . $sub . ' · ' . admin_role()['name']); $html = denied_html(); }
else $html = $fn();
if ($pageOk && page_read_only($sub, $sub === 'parametres' ? (string) get('t', 'catalogue') : '')) $html = '<div class="flash info ro-note" role="note">Consultation seule : votre poste (' . e(admin_role()['name']) . ') ne permet pas de modifier cette rubrique.</div><div data-readonly>' . $html . '</div>';
layout($titles[$sub] ?? 'Administration', $html, $nav, $current);
