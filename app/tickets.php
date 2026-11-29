<?php
/*
 * Tickets : problèmes signalés par les familles et les enseignantes, avec suivi de l'état de traitement.
 * Nouveau → En cours → En attente de votre réponse → Résolu (réouverture possible 7 jours) → Clos.
 */
const TK_NEW = 'Nouveau', TK_PROGRESS = 'En cours', TK_WAIT = 'En attente de votre réponse', TK_RESOLVED = 'Résolu', TK_CLOSED = 'Clos';
const TK_OPEN = [TK_NEW, TK_PROGRESS, TK_WAIT];
const TK_REOPEN_DAYS = 7;
/** Catégorie → [libellé, domaine de droits qui la traite (null = tout poste ayant « Tickets »)]. */
const TICKET_CATEGORIES = [
    'connexion' => ['Connexion ou application', null], 'lien' => ['Lien du cours (Zoom ou Meet)', 'planning'], 'seance' => ['Séance (retard, absence, pointage)', 'planning'],
    'paiement' => ['Paiement ou forfait', 'finances'], 'devoirs' => ['Devoirs et supports', 'supports'], 'autre' => ['Autre', null],
];
function ticket_cat_label(string $c): string { return TICKET_CATEGORIES[$c][0] ?? 'Autre'; }
/** Un administrateur voit-il cette catégorie ? Droit « Tickets » + droit de la rubrique concernée (consultation). */
function ticket_visible_cat(string $cat, ?int $adminId = null): bool
{
    if (is_director($adminId)) return true;
    if (!can('tickets', 1, $adminId)) return false;
    $d = TICKET_CATEGORIES[$cat][1] ?? null;
    return $d === null || can($d, 1, $adminId);
}
function ticket_visible_cats(): array { return array_values(array_filter(array_keys(TICKET_CATEGORIES), fn($c) => ticket_visible_cat($c))); }
function requester_name(string $who, int $id): string
{
    return $who === 'enseignant' ? teacher_name($id) : (string) (val('SELECT COALESCE(NULLIF(parent_name, \'\'), phone) FROM families WHERE id = ?', [$id]) ?: 'Famille');
}
/** Le demandeur a-t-il un cours en ce moment (ou dans l'heure) ? Un souci de lien ou de connexion devient alors urgent. */
function requester_in_class(string $who, int $id): bool
{
    $now = (int) date('H') * 60 + (int) date('i');
    $sql = $who === 'enseignant' ? 'SELECT start_min, minutes FROM sessions WHERE teacher_id = ? AND date = ? AND status = ?'
        : 'SELECT s.start_min, s.minutes FROM sessions s JOIN students st ON st.id = s.student_id WHERE st.family_id = ? AND s.date = ? AND s.status = ?';
    foreach (rows($sql, [$id, today(), ST_PREVUE]) as $s) if ($now >= (int) $s['start_min'] - 15 && $now <= (int) $s['start_min'] + (int) $s['minutes']) return true;
    return false;
}
/** Notifie les administrateurs qui traitent cette catégorie (ou la responsable si le ticket est attribué). */
function ticket_notify_admins(array $t, string $title, string $body): void
{
    $link = url('admin/tickets', ['id' => $t['id']]);
    if ($t['assigned_admin']) { notify('admin', (int) $t['assigned_admin'], $title, $body, $link, 'tk' . $t['id']); return; }
    foreach (rows("SELECT DISTINCT user_id FROM push_subs WHERE role = 'admin'") as $a)
        if (ticket_visible_cat((string) $t['category'], (int) $a['user_id'])) notify('admin', (int) $a['user_id'], $title, $body, $link, 'tk' . $t['id']);
}
function ticket_notify_requester(array $t, string $title, string $body): void
{
    notify($t['who'], (int) $t['user_id'], $title, $body, url($t['who'] === 'enseignant' ? 'prof/tickets' : 'famille/tickets', ['id' => $t['id']]), 'tk' . $t['id']);
}
const TICKET_MAX_PER_DAY = 10;      // nouveaux tickets par compte et par jour
const TICKET_MAX_FILES_PER_DAY = 30;   // pièces jointes (nouveaux tickets et réponses) par compte et par jour
/** Limites quotidiennes d'un compte connecté, vérifiées avant d'enregistrer un fichier. */
function ticket_daily_check(string $who, int $uid, bool $newTicket, bool $hasFile): void
{
    $since = gmdate('Y-m-d H:i:s', time() - 86400);
    if ($newTicket && (int) val('SELECT COUNT(*) FROM tickets WHERE who = ? AND user_id = ? AND created_at > ?', [$who, $uid, $since]) >= TICKET_MAX_PER_DAY) throw new RuntimeException('Vous avez atteint le nombre de tickets possibles par jour (' . TICKET_MAX_PER_DAY . '). Répondez dans un ticket déjà ouvert, ou réessayez demain.');
    if ($hasFile && (int) val('SELECT COUNT(*) FROM ticket_messages WHERE author = ? AND author_id = ? AND file_path IS NOT NULL AND created_at > ?', [$who, $uid, $since]) >= TICKET_MAX_FILES_PER_DAY) throw new RuntimeException('Vous avez envoyé beaucoup de fichiers aujourd\'hui (' . TICKET_MAX_FILES_PER_DAY . ' au maximum par jour) : réessayez demain.');
}
function ticket_create(string $who, int $uid, array $in, ?array $file): int
{
    $cat = (string) ($in['category'] ?? '');
    if (!isset(TICKET_CATEGORIES[$cat])) throw new RuntimeException('Choisissez le type de problème.');
    $subject = trim((string) ($in['subject'] ?? ''));
    $body = trim((string) ($in['body'] ?? ''));
    if (mb_strlen($subject) < 3) throw new RuntimeException('Donnez un titre court au problème.');
    if (mb_strlen($body) < 5) throw new RuntimeException('Décrivez le problème en quelques mots.');
    if ((int) val('SELECT COUNT(*) FROM tickets WHERE who = ? AND user_id = ? AND created_at > ?', [$who, $uid, gmdate('Y-m-d H:i:s', time() - 3600)]) >= 5) throw new RuntimeException('Vous avez déjà envoyé plusieurs tickets cette heure-ci : nous les traitons, merci de patienter.');
    $sid = (int) ($in['session_id'] ?? 0) ?: null;
    if ($sid) {   // la séance doit appartenir au demandeur
        $ok = $who === 'enseignant' ? val('SELECT 1 FROM sessions WHERE id = ? AND teacher_id = ?', [$sid, $uid]) : val('SELECT 1 FROM sessions s JOIN students st ON st.id = s.student_id WHERE s.id = ? AND st.family_id = ?', [$sid, $uid]);
        if (!$ok) $sid = null;
    }
    $urgent = in_array($cat, ['lien', 'connexion'], true) && requester_in_class($who, $uid);
    $id = tx(function () use ($who, $uid, $cat, $subject, $body, $file, $sid, $urgent) {
        [$id] = insert_coded('tickets', 'TKT', ['who' => $who, 'user_id' => $uid, 'category' => $cat, 'subject' => mb_substr($subject, 0, 150), 'status' => TK_NEW, 'priority' => $urgent ? 'urgente' : 'normale',
            'session_id' => $sid, 'device' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), 'created_at' => now_utc(), 'updated_at' => now_utc(), 'last_actor' => 'demandeur']);
        insert('ticket_messages', ['ticket_id' => $id, 'author' => $who, 'author_id' => $uid, 'body' => mb_substr($body, 0, 4000), 'internal' => 0, 'file_path' => $file[0] ?? null, 'file_mime' => $file[1] ?? null, 'created_at' => now_utc()]);
        return $id;
    });
    $t = row('SELECT * FROM tickets WHERE id = ?', [$id]);
    audit('ticket_cree', $t['code'] . ' · ' . requester_name($who, $uid) . ' · ' . ticket_cat_label($cat) . ($urgent ? ' · urgent' : ''));
    ticket_notify_admins($t, ($urgent ? '🔴 Urgent : ' : 'Nouveau ticket : ') . ticket_cat_label($cat), requester_name($who, $uid) . ' — ' . $subject);
    return $id;
}
/** Réponse du demandeur (famille ou enseignante) : le ticket repasse « En cours ». Résolu depuis plus de 7 jours ou clos : nouveau ticket. */
function ticket_requester_reply(int $tid, string $who, int $uid, string $body, ?array $file): void
{
    $t = row('SELECT * FROM tickets WHERE id = ? AND who = ? AND user_id = ?', [$tid, $who, $uid]);
    if (!$t) throw new RuntimeException('Ticket introuvable.');
    if (trim($body) === '' && !$file) throw new RuntimeException('Écrivez votre message.');
    if ($t['status'] === TK_CLOSED || ($t['status'] === TK_RESOLVED && $t['resolved_at'] < gmdate('Y-m-d H:i:s', time() - TK_REOPEN_DAYS * 86400)))
        throw new RuntimeException('Ce ticket est fermé : créez un nouveau ticket si le problème revient.');
    insert('ticket_messages', ['ticket_id' => $tid, 'author' => $who, 'author_id' => $uid, 'body' => mb_substr(trim($body), 0, 4000), 'internal' => 0, 'file_path' => $file[0] ?? null, 'file_mime' => $file[1] ?? null, 'created_at' => now_utc()]);
    $reopen = $t['status'] === TK_RESOLVED;
    update('tickets', $tid, ['status' => $t['status'] === TK_NEW ? TK_NEW : TK_PROGRESS, 'resolved_at' => null, 'updated_at' => now_utc(), 'last_actor' => 'demandeur']);
    if ($reopen) audit('ticket_rouvert', $t['code']);
    ticket_notify_admins($t, ($reopen ? 'Ticket rouvert : ' : 'Réponse au ticket ') . $t['code'], requester_name($who, $uid) . ' — ' . mb_substr(trim($body), 0, 120));
}
/** Réponse de l'administration (ou note interne), avec changement d'état éventuel. */
function ticket_admin_reply(int $tid, string $body, ?array $file, bool $internal, string $status): string
{
    $t = row('SELECT * FROM tickets WHERE id = ?', [$tid]);
    if (!$t || !ticket_visible_cat((string) $t['category'])) throw new RuntimeException('Ticket introuvable.');
    if (!in_array($status, [TK_PROGRESS, TK_WAIT, TK_RESOLVED, TK_CLOSED], true)) $status = $t['status'] === TK_NEW ? TK_PROGRESS : $t['status'];
    if (trim($body) === '' && !$file && $status === $t['status']) throw new RuntimeException('Écrivez une réponse ou changez l\'état du ticket.');
    $me = (int) user()['id'];
    if (trim($body) !== '' || $file) insert('ticket_messages', ['ticket_id' => $tid, 'author' => 'admin', 'author_id' => $me, 'body' => mb_substr(trim($body), 0, 4000), 'internal' => $internal ? 1 : 0, 'file_path' => $file[0] ?? null, 'file_mime' => $file[1] ?? null, 'created_at' => now_utc()]);
    $d = ['status' => $status, 'updated_at' => now_utc()];
    if (!$internal && trim($body) !== '') { $d['last_actor'] = 'admin'; if (!$t['first_reply_at']) $d['first_reply_at'] = now_utc(); }
    if (!$t['assigned_admin']) $d['assigned_admin'] = $me;
    if ($status === TK_RESOLVED && $t['status'] !== TK_RESOLVED) $d['resolved_at'] = now_utc();
    if ($status === TK_CLOSED) $d['closed_at'] = now_utc();
    update('tickets', $tid, $d);
    audit('ticket_reponse', $t['code'] . ' · ' . $status . ($internal ? ' · note interne' : ''));
    if (!$internal && (trim($body) !== '' || $status !== $t['status'])) {
        $what = ['En cours' => 'est pris en charge', TK_WAIT => 'attend votre réponse', TK_RESOLVED => 'est résolu', TK_CLOSED => 'est clos'][$status] ?? 'a une réponse';
        ticket_notify_requester($t, 'Ticket ' . $t['code'] . ' : ' . $t['subject'], 'Votre ticket ' . $what . '.' . (trim($body) !== '' ? ' « ' . mb_substr(trim($body), 0, 120) . ' »' : ''));
    }
    return $internal ? 'Note interne ajoutée.' : 'Réponse envoyée : le demandeur est prévenu.';
}
function ticket_assign(int $tid, int $adminId): string
{
    $t = row('SELECT * FROM tickets WHERE id = ?', [$tid]);
    if (!$t || !ticket_visible_cat((string) $t['category'])) throw new RuntimeException('Ticket introuvable.');
    if ($adminId && !ticket_visible_cat((string) $t['category'], $adminId)) throw new RuntimeException('Cette personne n\'a pas accès à ce type de ticket.');
    update('tickets', $tid, ['assigned_admin' => $adminId ?: null, 'status' => $t['status'] === TK_NEW && $adminId ? TK_PROGRESS : $t['status'], 'updated_at' => now_utc()]);
    audit('ticket_attribue', $t['code'] . ' → ' . ($adminId ? (string) val('SELECT name FROM admins WHERE id = ?', [$adminId]) : 'personne'));
    if ($adminId && $adminId !== (int) user()['id']) notify('admin', $adminId, 'Ticket attribué : ' . $t['code'], $t['subject'], url('admin/tickets', ['id' => $tid]), 'tk' . $tid);
    if ($t['status'] === TK_NEW && $adminId) ticket_notify_requester($t, 'Ticket ' . $t['code'] . ' pris en charge', 'Votre ticket « ' . $t['subject'] . ' » est en cours de traitement.');
    return $adminId ? 'Ticket attribué.' : 'Ticket sans responsable.';
}
/** Résolu depuis plus de 7 jours sans réponse : clos (tâche de nuit). */
function tickets_autoclose(): int
{
    $lim = gmdate('Y-m-d H:i:s', time() - TK_REOPEN_DAYS * 86400);
    $n = (int) val('SELECT COUNT(*) FROM tickets WHERE status = ? AND resolved_at < ?', [TK_RESOLVED, $lim]);
    q('UPDATE tickets SET status = ?, closed_at = ? WHERE status = ? AND resolved_at < ?', [TK_CLOSED, now_utc(), TK_RESOLVED, $lim]);
    return $n;
}
/** Sans réponse de l'administration depuis 24 h (nouveau, ou dernier message du demandeur). */
function ticket_overdue(array $t): bool
{
    return in_array($t['status'], [TK_NEW, TK_PROGRESS], true) && $t['last_actor'] === 'demandeur' && $t['updated_at'] < gmdate('Y-m-d H:i:s', time() - 86400);
}
/** Tickets à traiter par l'administrateur connecté (badge du menu). */
function tickets_todo_count(): int
{
    $cats = ticket_visible_cats();
    if (!$cats) return 0;
    return (int) val('SELECT COUNT(*) FROM tickets WHERE status IN (?, ?) AND last_actor = ? AND category IN (' . implode(',', array_fill(0, count($cats), '?')) . ')', array_merge([TK_NEW, TK_PROGRESS, 'demandeur'], $cats));
}
/** Statistiques des 90 derniers jours : par catégorie, délai moyen de première réponse et de résolution (heures). */
function tickets_stats(): array
{
    $since = gmdate('Y-m-d H:i:s', time() - 90 * 86400);
    $rows = rows('SELECT category, created_at, first_reply_at, resolved_at FROM tickets WHERE created_at >= ?', [$since]);
    $by = []; $fr = []; $rs = [];
    foreach ($rows as $r) {
        $by[$r['category']] = ($by[$r['category']] ?? 0) + 1;
        if ($r['first_reply_at']) $fr[] = (strtotime($r['first_reply_at']) - strtotime($r['created_at'])) / 3600;
        if ($r['resolved_at']) $rs[] = (strtotime($r['resolved_at']) - strtotime($r['created_at'])) / 3600;
    }
    arsort($by);
    return ['n' => count($rows), 'by' => $by, 'first' => $fr ? array_sum($fr) / count($fr) : null, 'resolve' => $rs ? array_sum($rs) / count($rs) : null];
}
/** Pièce jointe visible par l'utilisateur ? (demandeur du ticket, ou administration qui voit la catégorie ; jamais une note interne pour le demandeur) */
function ticket_file_for(int $mid, array $u): ?array
{
    $m = row('SELECT m.*, t.who, t.user_id, t.category FROM ticket_messages m JOIN tickets t ON t.id = m.ticket_id WHERE m.id = ?', [$mid]);
    if (!$m || !$m['file_path']) return null;
    if ($u['role'] === 'admin') return ticket_visible_cat((string) $m['category']) ? [$m['file_path'], $m['file_mime']] : null;
    return ($u['role'] === $m['who'] && (int) $u['id'] === (int) $m['user_id'] && !(int) $m['internal']) ? [$m['file_path'], $m['file_mime']] : null;
}

/* ---------- affichage ---------- */
function ticket_status_pill(array $t): string
{
    $cls = [TK_NEW => 'p-info', TK_PROGRESS => 'p-info', TK_WAIT => 'p-warn', TK_RESOLVED => 'p-ok', TK_CLOSED => ''][$t['status']] ?? '';
    return '<span class="pill ' . $cls . '">' . e($t['status']) . '</span>' . ($t['priority'] === 'urgente' && in_array($t['status'], TK_OPEN, true) ? ' <span class="pill p-bad">urgent</span>' : '');
}
/** Fil des messages. $admin : notes internes visibles et auteurs nommés. */
function ticket_thread_html(array $t, bool $admin): string
{
    $h = '<div class="tk-thread">';
    foreach (rows('SELECT * FROM ticket_messages WHERE ticket_id = ? ORDER BY id', [$t['id']]) as $m) {
        if ((int) $m['internal'] && !$admin) continue;
        $mine = $m['author'] !== 'admin';
        $who = $m['author'] === 'admin' ? ($admin ? (string) val('SELECT name FROM admins WHERE id = ?', [$m['author_id']]) : 'Institut') : requester_name($m['author'], (int) $m['author_id']);
        $h .= '<div class="tk-msg ' . ($mine ? 'req' : 'adm') . ((int) $m['internal'] ? ' internal' : '') . '"><div class="small muted">' . e($who) . ' · ' . e(fdt((string) $m['created_at'])) . ((int) $m['internal'] ? ' · <b>note interne</b>' : '') . '</div>'
            . ($m['body'] !== '' ? '<div>' . nl2br(e((string) $m['body'])) . '</div>' : '')
            . ($m['file_path'] ? '<div><a class="btn small" href="' . url('fichier', ['tk' => $m['id']]) . '" target="_blank" rel="noopener">Voir la pièce jointe</a></div>' : '') . '</div>';
    }
    return $h . '</div>';
}
/** Page « Mes tickets » d'une famille ou d'une enseignante. */
function requester_tickets_page(string $who, int $uid, string $base): string
{
    $id = (int) get('id');
    if ($id && ($t = row('SELECT * FROM tickets WHERE id = ? AND who = ? AND user_id = ?', [$id, $who, $uid]))) {
        $canReply = $t['status'] !== TK_CLOSED && !($t['status'] === TK_RESOLVED && $t['resolved_at'] < gmdate('Y-m-d H:i:s', time() - TK_REOPEN_DAYS * 86400));
        return head_block($t['code'] . ' · ' . $t['subject'], ticket_cat_label((string) $t['category']) . ' · envoyé le ' . fdt((string) $t['created_at']) . ' · ' . ticket_status_pill($t), '<a class="btn" href="' . url($base) . '">← Mes tickets</a>')
            . '<div class="panel">' . ticket_thread_html($t, false) . '</div>'
            . ($canReply ? '<form method="post" enctype="multipart/form-data" class="panel form">' . csrf_field() . '<input type="hidden" name="act" value="ticket_reply"><input type="hidden" name="id" value="' . $t['id'] . '">'
                . '<label class="f wide">' . ($t['status'] === TK_RESOLVED ? 'Le problème n\'est pas réglé ? Écrivez-nous (le ticket sera rouvert)' : ($t['status'] === TK_WAIT ? 'Votre réponse (l\'institut l\'attend)' : 'Ajouter un message')) . '<textarea name="body" rows="3" maxlength="4000"></textarea></label>'
                . '<label class="f">Capture ou photo (facultatif)<input type="file" name="file" accept="image/*,application/pdf"></label><div class="wide"><button class="btn primary">Envoyer</button></div></form>'
                : '<p class="muted small">Ce ticket est fermé. Si le problème revient, créez un nouveau ticket.</p>');
    }
    $mine = rows('SELECT * FROM tickets WHERE who = ? AND user_id = ? ORDER BY (status IN (?, ?, ?)) DESC, id DESC LIMIT 50', [$who, $uid, TK_NEW, TK_PROGRESS, TK_WAIT]);
    $sid = (int) get('seance');
    $h = head_block('Mes tickets', 'Un problème avec l\'application, un lien de cours, une séance ou un paiement ? Signalez-le ici : vous suivez son traitement et l\'institut vous répond dans ce fil.');
    $h .= '<form method="post" enctype="multipart/form-data" class="panel form" id="nouveau">' . csrf_field() . '<input type="hidden" name="act" value="ticket_new">' . ($sid ? '<input type="hidden" name="session_id" value="' . $sid . '">' : '')
        . '<h3 class="wide" style="margin:0">Signaler un problème</h3>'
        . '<label class="f">Type de problème<select name="category" required><option value="">Choisir…</option>' . options_html(array_map(fn($x) => $x[0], TICKET_CATEGORIES), (string) get('cat', $sid ? 'seance' : '')) . '</select></label>'
        . '<label class="f">Titre<input name="subject" required maxlength="150" placeholder="Ex. : le lien du cours ne s\'ouvre pas"></label>'
        . '<label class="f wide">Description<textarea name="body" rows="4" required maxlength="4000" placeholder="Que s\'est-il passé ? Quand ? Quel message s\'affiche ?"></textarea></label>'
        . '<label class="f">Capture d\'écran ou photo (facultatif)<input type="file" name="file" accept="image/*,application/pdf"></label>'
        . ($sid ? '<p class="small muted wide" style="margin:0">Ticket rattaché à la séance choisie.</p>' : '')
        . '<div class="wide"><button class="btn primary">Envoyer le ticket</button></div></form>';
    $h .= '<div class="panel">' . ($mine ? '' : '<p class="muted small" style="margin:0">Aucun ticket pour le moment.</p>');
    foreach ($mine as $t) $h .= '<p style="margin:0 0 10px"><a href="' . url($base, ['id' => $t['id']]) . '"><b>' . e($t['code']) . '</b> · ' . e($t['subject']) . '</a><br><span class="small">' . ticket_status_pill($t) . ' <span class="muted">' . e(ticket_cat_label((string) $t['category'])) . ' · ' . e(fdt((string) $t['updated_at'])) . '</span></span></p>';
    return $h . '</div>';
}
function requester_tickets_waiting(string $who, int $uid): int
{
    return (int) val('SELECT COUNT(*) FROM tickets WHERE who = ? AND user_id = ? AND status = ?', [$who, $uid, TK_WAIT]);
}
