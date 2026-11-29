<?php
$titles = ['tickets' => 'Tickets', 'confirmer' => 'Confirmer votre identité', 'absences' => 'Absences et congés', 'essais' => "Séances d'essai", 'recherche' => 'Rechercher un créneau', 'groupes' => 'Groupes', 'dash' => 'Tableau de bord', 'demandes' => 'Demandes', 'planning' => 'Planning', 'seance' => 'Séance', 'eleves' => 'Élèves', 'famille' => 'Famille',
    'inscription' => 'Inscription', 'saisie' => 'Saisir une demande', 'inscrire' => 'Inscription directe', 'nouveau' => 'Nouvelle inscription', 'forfaits' => 'Forfaits et paiements', 'salaires' => 'Salaires', 'parametres' => 'Paramètres', 'enseignant' => 'Enseignant', 'configuration' => 'Configuration', 'importer' => 'Importer des données', 'candidatures' => 'Enseignantes', 'enseignantes' => 'Enseignantes'];

function student_line(int $sid): array { return row('SELECT s.*, f.phone, f.parent_name FROM students s LEFT JOIN families f ON f.id = s.family_id WHERE s.id = ?', [$sid]) ?? []; }
function pay_status(float $price, float $paid): string { return $paid >= $price - 0.01 ? 'Payé' : ($paid > 0 ? 'Partiel' : 'Impayé'); }

/* ---------------- tableau de bord ---------------- */
function admin_view_dash(): string
{
    $t = today();
    $todo = [];
    $ver = rows('SELECT * FROM requests WHERE status = ?', [DEM_VERIF]);
    if ($ver) $todo[] = ['var(--warn)', count($ver) . ' justificatif(s) de paiement à vérifier', implode(' · ', array_map(fn($r) => $r['name'] . ' — ' . money($r['amount']), $ver)), url('admin/demandes', ['f' => 'ouvertes'])];
    $new = rows('SELECT name FROM requests WHERE status = ?', [DEM_NOUVELLE]);
    if (can('tickets') && ($tkCats = ticket_visible_cats())) {
        $tkOpen = rows('SELECT * FROM tickets WHERE status IN (?, ?) AND category IN (' . implode(',', array_fill(0, count($tkCats), '?')) . ')', array_merge([TK_NEW, TK_PROGRESS], $tkCats));
        $tkUrg = array_filter($tkOpen, fn($x) => $x['priority'] === 'urgente' && $x['last_actor'] === 'demandeur');
        $tkLate = array_filter($tkOpen, 'ticket_overdue');
        if ($tkUrg) $todo[] = ['var(--bad)', count($tkUrg) . ' ticket(s) urgent(s)', 'Problème de lien ou de connexion signalé pendant un cours.', url('admin/tickets')];
        if ($tkLate) $todo[] = ['var(--warn)', count($tkLate) . ' ticket(s) sans réponse depuis 24 h', implode(' · ', array_map(fn($x) => $x['code'], array_slice($tkLate, 0, 5))), url('admin/tickets')];
    }
    if (can('supports', 2) && ($nProp = (int) val("SELECT COUNT(*) FROM supports WHERE scope = 'proposition' AND status = 'Proposé'"))) $todo[] = ['var(--info)', $nProp . ' support(s) proposé(s) par les enseignantes', 'À valider pour la bibliothèque de l\'institut.', url('admin/parametres', ['t' => 'supports']) . '#propositions'];
    $noRoom = rows("SELECT DISTINCT t.id, t.name FROM teachers t JOIN enrollments e ON e.teacher_id = t.id AND e.status = 'Active' WHERE t.status = 'Actif' AND (t.zoom_link IS NULL OR t.zoom_link = '') AND (t.meet_link IS NULL OR t.meet_link = '') ORDER BY t.name");
    if ($noRoom) $todo[] = ['var(--warn)', count($noRoom) . ' enseignante(s) sans salle de cours', 'Ni lien Zoom ni lien Google Meet : leurs élèves n\'ont pas de bouton « Rejoindre ». ' . implode(' · ', array_column(array_slice($noRoom, 0, 5), 'name')), url('admin/enseignant', ['id' => $noRoom[0]['id']])];
    if ($new) $todo[] = ['var(--info)', count($new) . ' demande(s) à traiter', 'Créneaux déjà calculés : il reste à choisir et envoyer.', url('admin/demandes')];
    $prop = rows('SELECT name FROM requests WHERE status = ?', [DEM_PROPOSE]);
    if ($prop) $todo[] = ['var(--info)', count($prop) . ' proposition(s) en attente de paiement', implode(', ', array_column($prop, 'name')), url('admin/demandes')];
    $areq = pending_absence_requests();
    if ($areq) $todo[] = ['var(--bad)', count($areq) . " demande(s) d'absence à traiter", implode(' · ', array_map(fn($r) => ($r['who'] === 'enseignante' ? $r['tn'] : $r['sn']) . ' (' . fd($r['start_date']) . ')', array_slice($areq, 0, 4))), url('admin/absences') . '#demandes'];
    $exp = expired_holds();
    if ($exp) $todo[] = ['var(--warn)', count($exp) . ' réservation(s) de créneau expirée(s)', 'Relancez la famille (et prolongez), ou classez : ' . implode(' · ', array_map(fn($r) => $r['name'] . ' (' . $r['code'] . ')', array_slice($exp, 0, 4))), url('admin/demandes', ['id' => $exp[0]['id']])];
    $att = rows('SELECT name, alert FROM requests WHERE status = ?', [DEM_ATTENTE]);
    if ($att) $todo[] = ['var(--warn)', count($att) . " demande(s) en liste d'attente", implode(' · ', array_map(fn($r) => $r['name'] . ' : ' . $r['alert'], array_slice($att, 0, 4))), url('admin/demandes', ['f' => 'attente'])];
    $late = rows('SELECT s.date, st.name, t.name tn FROM sessions s JOIN students st ON st.id = s.student_id JOIN teachers t ON t.id = s.teacher_id WHERE s.status = ? AND s.date < ? ORDER BY s.date', [ST_PREVUE, $t]);
    if ($late) $todo[] = ['var(--bad)', count($late) . ' séance(s) passée(s) non pointée(s)', implode(' · ', array_map(fn($r) => $r['name'] . ' ' . fd($r['date']) . ' (' . $r['tn'] . ')', array_slice($late, 0, 5))), url('admin/planning', ['w' => monday($late[0]['date'])])];
    $due = [];
    $low = [];
    foreach (rows("SELECT p.*, e.id eid, st.name FROM packages p JOIN enrollments e ON e.id = p.enrollment_id JOIN students st ON st.id = e.student_id WHERE e.status = 'Active'") as $pk) {
        $sol = (float) $pk['price'] - package_paid((int) $pk['id']);
        if ($sol > 0.01 && $pk['start_date'] <= add_days($t, 7)) $due[] = $pk['name'] . ' : ' . money($sol);
    }
    foreach (rows("SELECT e.id, st.name FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status = 'Active'") as $e) {
        $rest = remaining_hours((int) $e['id']);
        $pending = val("SELECT COUNT(*) FROM requests WHERE kind = 'renouvellement' AND enrollment_id = ? AND status NOT IN (?, ?)", [$e['id'], DEM_INSCRITE, DEM_CLASSEE]);
        if ($rest <= seuil_renouvellement() && !$pending) $low[] = $e['name'] . ' — ' . hrs($rest) . ' restantes';
    }
    if ($due) $todo[] = ['var(--bad)', count($due) . ' forfait(s) avec un solde dû', implode(' · ', array_slice($due, 0, 5)), url('admin/forfaits', ['f' => 'du'])];
    if ($low) { $nEnd = count(array_filter($low, fn($x) => str_contains($x, '— 0 '))); $todo[] = ['var(--warn)', count($low) . ' forfait(s) à renouveler' . ($nEnd ? " (dont $nEnd terminé" . ($nEnd > 1 ? 's' : '') . ')' : ''), implode(' · ', array_slice($low, 0, 5)), url('admin/forfaits', ['f' => 'renouveler'])]; }
    if ($rel = slots_to_release()) $todo[] = ['var(--bad)', count($rel) . ' créneau(x) à libérer ?', 'Forfait terminé depuis plus de ' . keep_slot_days() . ' jours sans renouvellement : ' . implode(' · ', array_map(fn($e) => $e['sn'] . ' (' . $e['tn'] . ')', array_slice($rel, 0, 4))), url('admin/forfaits', ['f' => 'renouveler'])];
    $unpaid = [];
    foreach (rows("SELECT e.id, st.name FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status IN ('Active', 'Suspendue')") as $x) { $dx = enrollment_debt((int) $x['id']); if ($dx['studied'] > 0.01) $unpaid[] = $x['name'] . ' : ' . money($dx['studied']) . ' (' . hrs($dx['hours']) . ')'; }
    if ($unpaid) $todo[] = ['var(--bad)', count($unpaid) . ' élève(s) avec des cours suivis non payés', implode(' · ', array_slice($unpaid, 0, 5)), url('admin/eleves', ['st' => 'impayes'])];
    $np2 = rows("SELECT pa.amount, pa.method, st.name FROM payments pa JOIN students st ON st.id = pa.student_id WHERE pa.proof_path IS NULL AND pa.no_proof_reason IS NULL AND pa.amount > 0 AND pa.paid_on >= ? AND pa.method IN (" . implode(',', array_map(fn($m) => db()->quote($m), modes_a_justificatif() ?: ['-'])) . ")  ORDER BY pa.paid_on DESC", [add_days($t, -60)]);
    if ($np2) $todo[] = ['var(--warn)', count($np2) . ' paiement(s) à distance sans justificatif ni motif (60 derniers jours)', implode(' · ', array_map(fn($r) => $r['name'] . ' : ' . money($r['amount']) . ' (' . $r['method'] . ')', array_slice($np2, 0, 5))) . ' — ajoutez le justificatif depuis « Modifier » le paiement.', url('admin/forfaits')];
    $fl = rows("SELECT a.*, st.name sn FROM absences a JOIN enrollments e ON e.id = a.enrollment_id JOIN students st ON st.id = e.student_id WHERE a.kind = 'eleve' AND a.declared_by = 'famille' AND a.declared_at >= ? ORDER BY a.declared_at DESC", [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
    if ($fl) $todo[] = ['var(--info)', count($fl) . ' absence(s) signalée(s) par les familles (7 derniers jours)', implode(' · ', array_map(fn($r) => $r['sn'] . ' : ' . fd($r['start_date']) . ($r['end_date'] !== $r['start_date'] ? ' → ' . fd($r['end_date']) : '') . ' (' . $r['reason'] . ')', array_slice($fl, 0, 5))), url('admin/absences')];
    $ta = rows("SELECT a.*, t.name tn FROM absences a JOIN teachers t ON t.id = a.teacher_id WHERE a.kind = 'enseignante' AND a.end_date >= ? AND a.start_date <= ?", [$t, add_days($t, 7)]);
    if ($ta) $todo[] = ['var(--warn)', count($ta) . ' enseignante(s) absente(s) cette semaine', implode(' · ', array_map(fn($r) => $r['tn'] . ' : ' . fd($r['start_date']) . ' → ' . fd($r['end_date']) . ' (' . $r['reason'] . ')', $ta)), url('admin/absences')];
    $paus = rows("SELECT st.name, e.pause_until FROM enrollments e JOIN students st ON st.id = e.student_id WHERE e.status = 'Suspendue' ORDER BY e.pause_until");
    $recon = array_filter($paus, fn($r) => $r['pause_until'] && $r['pause_until'] <= $t);
    if ($recon) $todo[] = ['var(--warn)', count($recon) . ' élève(s) en pause à recontacter', 'Date de reprise prévue atteinte : ' . implode(' · ', array_map(fn($r) => $r['name'] . ' (' . fd($r['pause_until']) . ')', array_slice($recon, 0, 5))), url('admin/eleves', ['st' => 'pause'])];
    elseif ($paus) $todo[] = ['var(--info)', count($paus) . ' élève(s) en pause', implode(' · ', array_map(fn($r) => $r['name'] . ($r['pause_until'] ? ' (reprise ' . fd($r['pause_until']) . ')' : ''), array_slice($paus, 0, 5))), url('admin/eleves', ['st' => 'pause'])];
    $np = rows('SELECT s.code FROM schedules s JOIN enrollments e ON e.id = s.enrollment_id WHERE e.status = \'Active\' AND NOT EXISTS (SELECT 1 FROM sessions x WHERE x.package_id = s.package_id)');
    if ($np) $todo[] = ['var(--warn)', count($np) . ' programmation(s) sans séances au planning', implode(', ', array_column($np, 'code')), url('admin/planning')];

    $mois = substr($t, 0, 7);
    $encaisse = (float) val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE paid_on LIKE ?', ["$mois-%"]);
    $resteDu = array_sum(array_map(fn($pk) => max(0, (float) $pk['price'] - package_paid((int) $pk['id'])), rows("SELECT p.* FROM packages p JOIN enrollments e ON e.id = p.enrollment_id WHERE e.status IN ('Active', 'Suspendue')")));
    $actifs = (int) val("SELECT COUNT(DISTINCT student_id) FROM enrollments WHERE status = 'Active'");
    $today = rows('SELECT s.*, st.name, t.name tn, su.name sub, e.type, e.group_id FROM sessions s JOIN students st ON st.id = s.student_id JOIN teachers t ON t.id = s.teacher_id JOIN subjects su ON su.id = s.subject_id JOIN enrollments e ON e.id = s.enrollment_id WHERE s.date = ? AND s.status <> ? ORDER BY s.start_min', [$t, ST_ANNULEE]);
    $trialsToday = rows('SELECT * FROM trials WHERE date = ? AND status <> ? ORDER BY start_min', [$t, ST_ANNULEE]);
    $done = count(array_filter($today, fn($x) => $x['status'] === ST_FAITE));
    $lastReq = rows('SELECT * FROM requests WHERE status NOT IN (?, ?) ORDER BY received_at DESC LIMIT 4', [DEM_INSCRITE, DEM_CLASSEE]);
    $me2fa = (int) val('SELECT totp_enabled FROM admins WHERE id = ?', [user()['id']]);
    $todo = array_values(array_filter($todo, fn($x) => link_allowed((string) $x[3])));   // « À faire » : selon le poste
    $seeMoney = can('finances'); $seeReq = can('demandes'); $seePlan = can('planning');
    ob_start(); ?>
    <?php if (!$me2fa): ?><div class="flash info">Protégez votre compte : activez la double vérification dans <a href="<?= url('admin/parametres', ['t' => 'comptes']) ?>">Paramètres → Comptes</a>.</div><?php endif ?>
    <?php if (config_step() <= 6): ?><div class="panel cfg-banner"><div><b>Terminez la configuration de l'institut</b> · étape <?= config_step() ?> sur 6 : <?= e(WIZ_STEPS[config_step()]) ?><br><span class="muted small">Identité, région, catalogue et tarifs, règles, paiements et messages, rémunération.</span></div><a class="btn primary" href="<?= url('admin/configuration') ?>">Continuer</a></div><?php endif ?>
    <section class="day-head">
      <div><h1><?= e(fdl($t)) ?></h1><p class="hijri" data-hijri="<?= e($t) ?>"></p></div>
      <div class="day-sum"><div><b class="num"><?= count($today) ?></b><span>séance<?= count($today) > 1 ? 's' : '' ?> aujourd'hui</span></div><div><b class="num"><?= $done ?></b><span>déjà faite<?= $done > 1 ? 's' : '' ?></span></div><div><b class="num"><?= count($trialsToday) ?></b><span>essai<?= count($trialsToday) > 1 ? 's' : '' ?><?= $trialsToday ? ' dès ' . hm((int) $trialsToday[0]['start_min']) : '' ?></span></div></div>
    </section>
    <?= notif_card('admin') ?>
    <?= $seePlan ? day_ribbon($t, $today, $trialsToday) : '' ?>
    <div class="dash-grid">
      <div><h2 class="sec">À faire <small><?= count($todo) ?: 'rien en attente' ?></small></h2>
        <div class="ledger"><?php foreach ($todo as [$c, $ti, $d, $href]): ?><a href="<?= e($href) ?>"><i style="background:<?= $c ?>"></i><span><b><?= e($ti) ?></b><small><?= e($d) ?></small></span><span class="go"><?= e(todo_verb($ti)) ?></span></a><?php endforeach ?>
        <?php if (!$todo): ?><p class="empty">Tout est à jour. Les nouvelles demandes et les séances à pointer apparaîtront ici.</p><?php endif ?></div></div>
      <div class="dash-side">
        <?php if ($seeMoney): ?><div><h2 class="sec">Ce mois-ci <small><?= e(MOIS[(int) substr($mois, 5) - 1]) ?></small></h2><div class="box money">
          <p><span>Encaissé</span><b class="num"><?= money($encaisse) ?></b></p>
          <p><span>Reste à encaisser</span><b class="num<?= $resteDu > 0.01 ? ' red' : '' ?>"><?= money($resteDu) ?></b></p>
          <p><span>Élèves actifs</span><b class="num"><?= $actifs ?></b></p></div></div><?php endif ?>
        <?php if ($seeReq): ?><div class="box"><h3>Dernières demandes</h3><?php foreach ($lastReq as $r): ?><a class="req" href="<?= url('admin/demandes', ['id' => $r['id']]) ?>"><span><b><?= e($r['name']) ?></b><?= $r['trial'] ? ' <span class="pill p-info">Essai demandé' . (request_trial_info($r)['paid'] ? ' (payant)' : '') . '</span>' : '' ?><small><?= e($r['course_label']) ?></small></span><?= pill($r['status']) ?></a><?php endforeach ?>
          <?php if (!$lastReq): ?><p class="muted small" style="margin:0">Aucune demande ouverte.</p><?php endif ?></div><?php endif ?>
      </div>
    </div>
    <?php return ob_get_clean();
}

/** Verbe d'action d'une ligne « À faire ». */
function todo_verb(string $t): string
{
    foreach (['absente' => 'Voir', 'signalée' => 'Voir', 'non pointée' => 'Pointer', 'non payés' => 'Relancer', 'solde dû' => 'Encaisser', 'justificatif' => 'Vérifier', 'bientôt épuisé' => 'Renouveler', 'à traiter' => 'Traiter', 'proposition' => 'Suivre', 'recontacter' => 'Contacter', "liste d'attente" => 'Voir'] as $k => $v) if (str_contains($t, $k)) return $v;
    return 'Ouvrir';
}
/** Le ruban de la journée : une ligne par enseignante (heure d'Alger), séances et essais du jour, disponibilités libres en fond, trait de l'heure actuelle. Sur téléphone : agenda vertical. */
function day_ribbon(string $d, array $sessions, array $trials): string
{
    $wdN = wd($d);
    $byT = [];
    foreach ($sessions as $s) $byT[(int) $s['teacher_id']]['s'][] = $s;
    foreach ($trials as $tr) $byT[(int) $tr['teacher_id']]['t'][] = $tr;
    foreach (rows("SELECT a.* FROM availabilities a JOIN teachers t ON t.id = a.teacher_id WHERE a.weekday = ? AND t.status = 'Actif'", [$wdN]) as $a) $byT[(int) $a['teacher_id']]['a'][] = $a;
    $names = array_column(rows('SELECT id, name FROM teachers'), 'name', 'id');
    $byT = array_filter($byT, fn($v, $k) => isset($names[$k]) && (!empty($v['s']) || !empty($v['t']) || !empty($v['a'])), ARRAY_FILTER_USE_BOTH);
    if (!$byT) return '<h2 class="sec">La journée</h2><p class="empty box">Aucune séance ni disponibilité aujourd\'hui.</p>';
    $min = 8 * 60; $max = 22 * 60;
    foreach ($byT as $v) {
        foreach ($v['s'] ?? [] as $s) { $min = min($min, (int) $s['start_min']); $max = max($max, (int) $s['start_min'] + (int) $s['minutes']); }
        foreach ($v['t'] ?? [] as $s) { $min = min($min, (int) $s['start_min']); $max = max($max, (int) $s['start_min'] + (int) $s['minutes']); }
        foreach ($v['a'] ?? [] as $a) { $min = min($min, (int) $a['start_min']); $max = max($max, (int) $a['end_min']); }
    }
    $min = intdiv($min, 60) * 60; $max = (int) ceil($max / 60) * 60; $span = max(60, $max - $min);
    $pos = fn(int $a, int $len) => 'left:' . round(($a - $min) / $span * 100, 3) . '%;width:' . round($len / $span * 100, 3) . '%';
    uksort($byT, fn($a, $b) => strcmp($names[$a], $names[$b]));
    $cls = [ST_FAITE => 'fait', ST_PREVUE => 'prevue', ST_ABSENT => 'abs', ST_JUSTIF => 'just', ST_REPORTEE => 'just'];
    $hours = '';
    for ($h = $min; $h < $max; $h += 60) $hours .= '<span>' . intdiv($h, 60) . 'h</span>';
    $lanes = ''; $agenda = [];
    foreach ($byT as $tid => $v) {
        $n = count($v['s'] ?? []) + count($v['t'] ?? []);
        $lane = '';
        foreach ($v['a'] ?? [] as $a) $lane .= '<i class="av" style="' . $pos((int) $a['start_min'], (int) $a['end_min'] - (int) $a['start_min']) . '" title="Disponible ' . hm((int) $a['start_min']) . '–' . hm((int) $a['end_min']) . '"></i>';
        $seenGrp = [];
        foreach ($v['s'] ?? [] as $s) {
            $g = $s['group_id'] ? $s['group_id'] . '-' . $s['start_min'] : null;
            $who = explode(' ', trim($s['name']))[0] . ' ' . mb_substr((string) (explode(' ', trim($s['name']))[1] ?? ''), 0, 1) . '.';
            if ($g && isset($seenGrp[$g])) { $seenGrp[$g]['who'] .= ' · ' . $who; continue; }
            $item = ['start' => (int) $s['start_min'], 'len' => (int) $s['minutes'], 'cls' => $cls[$s['status']] ?? 'prevue', 'who' => $who, 'what' => $s['sub'] . ($s['type'] !== 'Individuel' ? ' · ' . mb_strtolower($s['type']) : ''), 'href' => url('admin/seance', ['id' => $s['id']]), 'status' => $s['status'], 'tn' => $names[$tid]];
            if ($g) $seenGrp[$g] = &$item;
            $list[] = &$item; unset($item);
        }
        foreach ($v['t'] ?? [] as $tr) { $item = ['start' => (int) $tr['start_min'], 'len' => (int) $tr['minutes'], 'cls' => 'essai', 'who' => 'Essai', 'what' => explode(' ', trim((string) $tr['name']))[0], 'href' => url('admin/essais') . '#ess' . (int) $tr['id'], 'status' => 'Essai', 'tn' => $names[$tid]]; $list[] = &$item; unset($item); }
        foreach ($list ?? [] as $it) {
            $lane .= '<a class="blk ' . $it['cls'] . '" style="' . $pos($it['start'], $it['len']) . '" href="' . e($it['href']) . '" title="' . e(hm($it['start']) . ' · ' . $it['who'] . ' · ' . $it['what'] . ' · ' . $it['status']) . '"><b>' . e($it['who']) . '</b>' . e($it['what']) . '</a>';
            $agenda[] = $it;
        }
        unset($list, $seenGrp);
        $lanes .= '<div class="who"><b>' . e($names[$tid]) . '</b><small>' . ($n ? $n . ' séance' . ($n > 1 ? 's' : '') : 'disponible') . '</small></div><div class="lane">' . $lane . '</div>';
    }
    $nowMin = (int) date('G') * 60 + (int) date('i');
    $isToday = $d === today();
    $now = $isToday && $nowMin >= $min && $nowMin <= $max ? '<i class="now" style="--x:' . round(($nowMin - $min) / $span, 4) . '" data-time="' . hm($nowMin) . '"></i>' : '';
    usort($agenda, fn($a, $b) => $a['start'] <=> $b['start']);
    $ag = ''; $nowDone = !$isToday;
    foreach ($agenda as $it) {
        if (!$nowDone && $it['start'] > $nowMin) { $ag .= '<div class="nowline"><span>maintenant · ' . hm($nowMin) . '</span></div>'; $nowDone = true; }
        $ag .= '<a class="it" href="' . e($it['href']) . '"><span class="t num">' . hm($it['start']) . '</span><span><b>' . e($it['who']) . '</b> · ' . e($it['tn']) . '<small>' . e($it['what']) . ' · ' . $it['len'] . ' min</small></span>' . ($it['cls'] === 'essai' ? '<span class="pill p-ess">essai</span>' : pill($it['status'])) . '</a>';
    }
    if ($agenda && !$nowDone) $ag .= '<div class="nowline"><span>maintenant · ' . hm($nowMin) . '</span></div>';
    if (!$agenda) $ag = '<p class="empty">Aucune séance aujourd\'hui.</p>';
    return '<h2 class="sec">La journée <small>heure d\'Alger · une ligne par enseignante</small></h2>'
        . '<div class="ribbon"><div class="rb" style="--cols:' . intdiv($span, 60) . '"><div></div><div class="hours">' . $hours . '</div>' . $lanes . $now . '</div>'
        . '<div class="legend"><span><i class="lg fait"></i>faite</span><span><i class="lg prevue"></i>prévue</span><span><i class="lg abs"></i>absence</span><span><i class="lg essai"></i>essai</span><span><i class="lg av"></i>disponibilité</span></div></div>'
        . '<div class="agenda">' . $ag . '</div>';
}

/* ---------------- absences et congés ---------------- */
/** Demande d'une famille : nouvelles disponibilités ou changement d'enseignante, options calculées, accord des autres familles du groupe. */
function family_change_block(array $r): string
{
    $opts = family_change_options($r);
    $mem = $r['group_id'] ? rows('SELECT e.id, st.name sn, f.phone, st.family_id FROM enrollments e JOIN students st ON st.id = e.student_id LEFT JOIN families f ON f.id = st.family_id WHERE e.group_id = ? AND e.status = ? ORDER BY st.name', [(int) $r['group_id'], 'Active']) : [];
    $isT = $r['kind'] === 'enseignant';
    $cur = enrollment_slots((int) $r['enrollment_id']);
    ob_start(); ?>
    <div class="panel" id="sr<?= (int) $r['id'] ?>">
      <div class="row" style="justify-content:space-between"><h3 style="margin:0"><?= e($r['sn']) ?> <span class="muted small">· <?= e($r['cn']) ?> · <?= e($r['type']) ?> · <?= e($r['tn']) ?></span></h3>
        <span><span class="pill <?= $isT ? 'p-warn' : 'p-info' ?>"><?= $isT ? "Changement d'enseignante" : 'Changement de créneau' ?></span> <span class="small muted">demandé par la famille le <?= e(fdt($r['created_at'])) ?></span></span></div>
      <div class="facts" style="margin-top:8px">
        <div><span>Actuellement</span><b><?= e(slots_text($cur) ?: '—') ?> avec <?= e($r['tn']) ?></b></div>
        <?php if ($isT): ?><div><span>Motif (confidentiel)</span><b><?= e((string) $r['reason_cat']) ?></b></div><div><span>Horaires</span><b><?= $r['keep_slots'] ? 'garder les mêmes si possible' : 'peuvent changer' ?></b></div>
        <?php else: ?><div><span>Nouvelles disponibilités (Alger)</span><b><?= e(windows_label(request_windows(['days' => $r['days'], 'wish_ranges' => $r['wish_ranges'], 'wish_min' => null, 'minutes' => $r['minutes']]))) ?></b></div><?php endif ?>
        <div><span>À partir du</span><b><?= fdl((string) $r['from_date']) ?></b></div>
        <?php if (trim((string) $r['reason']) !== ''): ?><div><span>Précisions</span><b><?= e((string) $r['reason']) ?></b></div><?php endif ?>
      </div>
      <?php if (count($mem) > 1): ?><h4 style="margin:10px 0 4px">Accord des autres familles du groupe</h4>
        <?php foreach ($mem as $m): if ((int) $m['family_id'] === (int) $r['family_id']) continue; ?><div style="margin-bottom:6px"><b class="small"><?= e($m['sn']) ?></b><?= copy_box('msgFg' . $r['id'] . '_' . $m['id'], tpl('changement_groupe', ['prenom' => first_name(['name' => $m['sn']]), 'formation' => $r['cn'], 'objet' => $isT ? "un changement d'enseignante" : 'un changement de jours et heures', 'date' => fdl((string) $r['from_date']), 'detail' => $isT ? '' : 'Disponibilités proposées : ' . windows_label(request_windows(['days' => $r['days'], 'wish_ranges' => $r['wish_ranges'], 'wish_min' => null, 'minutes' => $r['minutes']])) . " (heure d'Alger)."]), (string) $m['phone']) ?></div><?php endforeach ?>
      <?php endif ?>
      <form method="post" class="form" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="famchg_decide"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="ok" value="1">
        <fieldset class="wide" style="border:0;padding:0;margin:0"><legend class="small"><b>Options possibles</b></legend>
          <?php foreach ($opts as $i => $o): ?><label class="c" style="display:block"><input type="radio" name="opt" value="<?= $i ?>" <?= $i === 0 ? 'checked' : '' ?>> <?= e(slots_text($o['slots'])) ?> avec <b><?= e($o['nom']) ?></b><?= (int) $o['tid'] === (int) $r['teacher_id'] ? ' <span class="pill p-ok">même enseignante</span>' : '' ?><?= !$isT && option_mismatch(['days' => $r['days'], 'wish_ranges' => $r['wish_ranges'], 'wish_min' => null, 'minutes' => $r['minutes'], 'offset_min' => 0], $o) ? ' <span class="pill p-warn">hors disponibilités</span>' : '' ?></label><?php endforeach ?>
          <?php if (!$opts): ?><p class="muted small" style="margin:0">Aucune enseignante compatible n'a de créneau libre : refusez avec un message, ou contactez la famille pour d'autres disponibilités.</p><?php endif ?>
        </fieldset>
        <label class="f">À partir du<input type="date" name="from" min="<?= add_days(today(), 1) ?>" value="<?= e(max((string) $r['from_date'], add_days(today(), 1))) ?>"></label>
        <div class="row wide"><button class="btn primary" <?= $opts ? '' : 'disabled' ?> data-confirm="Valider ce changement ? Les séances prévues à partir de la date choisie seront recalculées.">Valider le changement</button></div></form>
      <form method="post" class="row" style="gap:6px;margin-top:6px"><?= csrf_field() ?><input type="hidden" name="act" value="famchg_decide"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="ok" value="0">
        <input name="why" placeholder="Réponse à la famille (visible dans son espace)" maxlength="300" style="min-width:280px"><button class="btn">Refuser</button></form>
    </div>
    <?php return ob_get_clean();
}
/** Changements de créneau demandés par les enseignantes : comparaison, contrôles, accord des familles, validation. */
function admin_view_creneaux(): string
{
    $list = pending_slot_requests();
    $done = rows('SELECT r.*, e.code ecode, st.name sn, t.name tn FROM slot_requests r JOIN enrollments e ON e.id = r.enrollment_id JOIN students st ON st.id = e.student_id JOIN teachers t ON t.id = r.teacher_id WHERE r.status <> ? ORDER BY r.id DESC LIMIT 20', [SR_ATTENTE]);
    ob_start(); ?>
    <?= head_block('Changements', "Changements de créneau ou d'enseignante demandés par les enseignantes ou les familles. Rien ne change avant votre validation. Les séances prévues sont alors recalculées à partir de la date choisie ; les séances pointées et les rapports ne bougent pas.") ?>
    <?php foreach ($list as $r): if (($r['who'] ?? '') === 'famille') { echo family_change_block($r); continue; } $slots = json_decode((string) $r['slots'], true) ?: []; [$err, $warn] = slot_request_check((int) $r['enrollment_id'], $slots, (int) $r['minutes'], max((string) $r['from_date'], add_days(today(), 1)));
        $mem = $r['group_id'] ? rows('SELECT e.id, st.name sn, f.phone FROM enrollments e JOIN students st ON st.id = e.student_id LEFT JOIN families f ON f.id = st.family_id WHERE e.group_id = ? AND e.status = ? ORDER BY st.name', [(int) $r['group_id'], 'Active'])
            : rows('SELECT e.id, st.name sn, f.phone FROM enrollments e JOIN students st ON st.id = e.student_id LEFT JOIN families f ON f.id = st.family_id WHERE e.id = ?', [(int) $r['enrollment_id']]); ?>
    <div class="panel" id="sr<?= (int) $r['id'] ?>">
      <div class="row" style="justify-content:space-between"><h3 style="margin:0"><?= e(implode(', ', array_column($mem, 'sn'))) ?> <span class="muted small">· <?= e($r['cn']) ?> · <?= e($r['type']) ?> · <?= e($r['tn']) ?></span></h3><span class="small muted">demandé le <?= e(fdt($r['created_at'])) ?></span></div>
      <div class="facts" style="margin-top:8px">
        <div><span>Actuellement</span><b><?= e(slots_text(enrollment_slots((int) $r['enrollment_id'])) ?: '—') ?></b></div>
        <div><span>Nouveau créneau</span><b><?= e(slots_text($slots)) ?></b></div>
        <div><span>À partir du</span><b><?= fdl((string) $r['from_date']) ?></b></div>
        <div><span>Motif</span><b><?= e((string) $r['reason']) ?></b></div>
      </div>
      <?php foreach ($err as $x): ?><p class="flash bad" style="margin:6px 0"><?= e($x) ?></p><?php endforeach ?>
      <?php foreach ($warn as $x): ?><p class="small" style="margin:4px 0"><span class="pill p-warn">À savoir</span> <?= e($x) ?><?= str_contains($x, 'hors des disponibilités') ? ' (ajouté à ses disponibilités si vous validez)' : '' ?></p><?php endforeach ?>
      <h4 style="margin:10px 0 4px">Accord de la famille<?= count($mem) > 1 ? ' (chaque famille du groupe)' : '' ?></h4>
      <?php foreach ($mem as $m): ?><div style="margin-bottom:6px"><b class="small"><?= e($m['sn']) ?></b><?= copy_box('msgSr' . $r['id'] . '_' . $m['id'], msg_slot_request($r, $m), (string) $m['phone']) ?></div><?php endforeach ?>
      <div class="row" style="gap:6px;margin-top:8px">
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="slotreq_decide"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="ok" value="1">
          <button class="btn primary" <?= $err ? 'disabled' : '' ?> data-confirm="Valider le changement de créneau ? Les séances prévues à partir du <?= fd((string) $r['from_date']) ?> seront recalculées.">Valider le changement</button></form>
        <form method="post" class="row" style="gap:6px"><?= csrf_field() ?><input type="hidden" name="act" value="slotreq_decide"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="ok" value="0">
          <input name="why" placeholder="Motif du refus (vu par l'enseignante)" maxlength="300" style="min-width:240px"><button class="btn">Refuser</button></form>
      </div>
    </div>
    <?php endforeach ?>
    <?php if (!$list): ?><div class="panel"><p class="muted" style="margin:0">Aucune demande en attente.</p></div><?php endif ?>
    <?php if ($done): ?><div class="panel"><h3>Dernières décisions</h3><div class="tbl-wrap"><table><thead><tr><th>Élève</th><th>Enseignante</th><th>Nouveau créneau</th><th>Décision</th></tr></thead><tbody>
      <?php foreach ($done as $r): ?><tr><td><?= e($r['sn']) ?> <span class="muted small"><?= e($r['ecode']) ?></span></td><td><?= e($r['tn']) ?></td><td class="small"><?= e(slots_text(json_decode((string) $r['slots'], true) ?: [])) ?> dès le <?= fd((string) $r['from_date']) ?></td>
        <td><span class="pill <?= $r['status'] === SR_OK ? 'p-ok' : 'p-bad' ?>"><?= e($r['status']) ?></span> <span class="small muted"><?= e(fdt($r['decided_at'])) ?><?= $r['admin_reason'] ? ' · ' . e($r['admin_reason']) : '' ?></span></td></tr><?php endforeach ?>
    </tbody></table></div></div><?php endif ?>
    <?php return ob_get_clean();
}
function admin_view_absences(): string
{
    $teachers = rows("SELECT id, name FROM teachers WHERE status = 'Actif' ORDER BY name");
    $enrs = rows("SELECT e.id, e.code, st.name sn, c.name cn FROM enrollments e JOIN students st ON st.id = e.student_id JOIN courses c ON c.id = e.course_id WHERE e.status = 'Active' ORDER BY st.name");
    $last = $_SESSION['abs_last'] ?? null; unset($_SESSION['abs_last']);
    $msgId = (int) get('msg') ?: ($last['id'] ?? 0);
    $list = rows('SELECT a.*, t.name tn, st.name sn, (SELECT COUNT(*) FROM sessions s WHERE s.absence_id = a.id) n FROM absences a LEFT JOIN teachers t ON t.id = a.teacher_id LEFT JOIN enrollments e ON e.id = a.enrollment_id LEFT JOIN students st ON st.id = e.student_id WHERE a.end_date >= ? ORDER BY a.start_date DESC', [add_days(today(), -45)]);
    $delay = (int) setting('delai_conge_eleve', '48'); $long = (int) setting('seuil_absence_longue', '14');
    $motifs = fn() => options_html(ABS_MOTIFS, 'Maladie');
    ob_start(); ?>
    <?= head_block('Absences et congés', "Enseignante malade ou en congé, élève absent, institut fermé : les séances concernées sont reportées en fin de forfait et les messages aux familles sont préparés. Délai de prévenance d'un élève : $delay h · absence longue d'une enseignante : à partir de $long jours (Paramètres → Réglages).") ?>
    <?php $areqs = pending_absence_requests(); ?>
    <div class="panel" id="demandes"><h3>Demandes d'absence à traiter <?= $areqs ? '<span class="pill p-bad">' . count($areqs) . '</span>' : '' ?></h3>
      <?php if (!$areqs): ?><p class="muted small" style="margin:0">Aucune demande en attente. Les enseignantes demandent leurs absences depuis leur espace ; les familles y justifient une absence décomptée.</p><?php endif ?>
      <?php foreach ($areqs as $r):
        $isT = $r['who'] === 'enseignante';
        $n = $isT ? (int) val('SELECT COUNT(*) FROM sessions WHERE teacher_id = ? AND status = ? AND date BETWEEN ? AND ?', [$r['teacher_id'], ST_PREVUE, $r['start_date'], $r['end_date']]) : count(justifiable_sessions((int) $r['enrollment_id'], $r['start_date'], $r['end_date'])); ?>
        <div class="absreq">
          <div><span class="mono muted small"><?= e($r['code']) ?></span> <b><?= e($isT ? $r['tn'] : $r['sn']) ?></b> <span class="pill <?= $isT ? 'p-warn' : 'p-info' ?>"><?= $isT ? "Absence de l'enseignante" : "Justification d'une absence d'élève" ?></span>
            <br><?= $r['start_date'] === $r['end_date'] ? fdl($r['start_date']) : 'du ' . fd($r['start_date']) . ' au ' . fd($r['end_date']) ?> · <?= e($r['reason']) ?><?php $mn = absence_notice_min($r['absence_id'] ? (int) $r['absence_id'] : null, (string) $r['created_at']); if ($mn !== null && $mn < ABS_URGENT_MIN): ?> <span class="pill p-bad">URGENT : <?= $mn < 0 ? 'séance déjà commencée' : 'séance dans ' . $mn . ' min' ?></span><?php endif ?>
            <br><span class="muted small"><?= $isT ? "$n séance(s) prévue(s) seront reportées en fin de forfait et les familles prévenues" : "$n séance(s) comptée(s) absente(s) passeront en absence justifiée (reportées)" ?> · envoyée le <?= fd(substr((string) $r['created_at'], 0, 10)) ?></span>
            <?php if ($r['proof_path']): ?><br><a href="<?= url('fichier', ['ar' => $r['id']]) ?>" target="_blank" rel="noopener">Voir le justificatif</a><?php else: ?><br><span class="muted small">Sans justificatif</span><?php endif ?></div>
          <form method="post" class="row" style="margin-top:6px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>">
            <input name="note" placeholder="Note (obligatoire pour refuser)" style="flex:1;min-width:200px" maxlength="500">
            <button class="btn small primary" name="act" value="absreq_accept">Accepter</button><button class="btn small ghost" name="act" value="absreq_refuse">Refuser</button></form>
        </div>
      <?php endforeach ?>
    </div>
    <?php $arLast = !empty($_SESSION['ar_last']) ? row('SELECT ar.*, t.phone tphone, f.phone fphone FROM absence_requests ar LEFT JOIN teachers t ON t.id = ar.teacher_id LEFT JOIN families f ON f.id = ar.family_id WHERE ar.id = ?', [(int) $_SESSION['ar_last']]) : null; unset($_SESSION['ar_last']);
    if ($arLast): ?>
    <div class="panel" style="border-color:var(--info)"><h3>Réponse à envoyer <?= $arLast['who'] === 'enseignante' ? "à l'enseignante" : 'à la famille' ?></h3>
      <?= copy_box('arm' . $arLast['id'], msg_absence_decision($arLast), (string) ($arLast['who'] === 'enseignante' ? $arLast['tphone'] : $arLast['fphone'])) ?></div>
    <?php endif ?>
    <?php if ($msgId && ($msgs = absence_messages($msgId))): $ab = row('SELECT * FROM absences WHERE id = ?', [$msgId]); ?>
    <div class="panel" style="border-color:var(--ok)"><h3>Messages à envoyer aux familles (<?= count($msgs) ?>)</h3>
      <?php if ($last && $last['long']): ?><div class="flash warn" style="margin:0 0 10px"><b>Absence longue (<?= (int) $last['days'] ?> jours).</b> Pensez à réaffecter ses élèves à une autre enseignante : ouvrez chaque inscription ci-dessous, cadre « Changer d'enseignante » (les enseignantes libres sur le même créneau sont proposées).</div><?php endif ?>
      <?php foreach ($msgs as $i => $m): ?><details <?= $i === 0 ? 'open' : '' ?> style="margin:0 0 8px"><summary><b><?= e($m['name']) ?></b><?php if ($ab && $ab['kind'] === ABS_ENS && $last && $last['long']): ?> · <a href="<?= url('admin/inscription', ['id' => $m['eid']]) ?>#changer">Réaffecter</a><?php endif ?></summary><div style="margin-top:8px"><?= copy_box('absMsg' . $i, $m['text'], (string) $m['phone']) ?></div></details><?php endforeach ?>
    </div>
    <?php endif ?>
    <div class="grid3 abs-forms">
      <form method="post" class="panel form"><?= csrf_field() ?><input type="hidden" name="act" value="abs_teacher"><h3 class="wide">Enseignante absente</h3>
        <label class="f wide">Enseignante<select name="teacher_id" required><option value="">—</option><?= options_html(array_column($teachers, 'name', 'id'), null) ?></select></label>
        <label class="f">Du<input type="date" name="from" required value="<?= today() ?>"></label><label class="f">Au<input type="date" name="to" required value="<?= today() ?>"></label>
        <label class="f wide">Motif<select name="reason"><?= $motifs() ?></select></label>
        <p class="wide muted small" style="margin:0">Ses séances de la période sont reportées en fin de forfait, non payées et non décomptées. Aucun essai ne peut lui être placé pendant ce temps.</p>
        <div class="wide"><button class="btn primary" data-confirm="Reporter toutes ses séances de cette période ?">Enregistrer l'absence</button></div></form>
      <form method="post" class="panel form"><?= csrf_field() ?><input type="hidden" name="act" value="abs_student"><h3 class="wide">Élève absent ou en congé</h3>
        <label class="f wide">Élève<select name="enrollment_id" required><option value="">—</option><?php foreach ($enrs as $x): ?><option value="<?= $x['id'] ?>"><?= e($x['sn'] . ' · ' . $x['cn']) ?></option><?php endforeach ?></select></label>
        <label class="f">Du<input type="date" name="from" required value="<?= today() ?>"></label><label class="f">Au<input type="date" name="to" required value="<?= today() ?>"></label>
        <label class="f">Motif<select name="reason"><?= options_html(ABS_MOTIFS, 'Congé') ?></select></label>
        <label class="f">Prévenu le<input type="datetime-local" name="notice" value="<?= date('Y-m-d\TH:i') ?>"></label>
        <p class="wide muted small" style="margin:0">Prévenu au moins <?= $delay ?> h avant : séance reportée (ni payée ni décomptée). Plus tard : comptée comme absence non justifiée. Plus de 3 semaines : préférez la pause (fiche de l'inscription), qui libère le créneau.</p>
        <div class="wide"><button class="btn primary">Enregistrer</button></div></form>
      <form method="post" class="panel form"><?= csrf_field() ?><input type="hidden" name="act" value="abs_closure"><h3 class="wide">Fermeture de l'institut</h3>
        <label class="f">Du<input type="date" name="from" required></label><label class="f">Au<input type="date" name="to" required></label>
        <label class="f wide">Motif<input name="reason" maxlength="120" placeholder="Ex. : Aïd al-Adha, vacances d'été" required></label>
        <p class="wide muted small" style="margin:0">Toutes les séances de ces dates sont reportées en fin de forfait, pour toutes les enseignantes.</p>
        <div class="wide"><button class="btn primary" data-confirm="Reporter toutes les séances de l'institut sur ces dates ?">Enregistrer la fermeture</button></div></form>
    </div>
    <div class="panel"><h3>Absences en cours et à venir</h3><div class="tbl-wrap"><table><thead><tr><th>Qui</th><th>Période</th><th>Motif</th><th class="r">Séances</th><th>Signalé par</th><th></th></tr></thead><tbody>
      <?php foreach ($list as $a): $who = $a['kind'] === ABS_ENS ? $a['tn'] : ($a['kind'] === ABS_ELEVE ? $a['sn'] : "L'institut (fermeture)"); ?>
      <tr><td><b><?= e((string) $who) ?></b><br><span class="muted small"><?= ['enseignante' => 'Enseignante', 'eleve' => 'Élève', 'fermeture' => 'Fermeture'][$a['kind']] ?? '' ?></span></td><td class="num"><?= fd($a['start_date']) ?> → <?= fd($a['end_date']) ?></td><td><?= e($a['reason']) ?></td><td class="r num"><?= (int) $a['n'] ?></td><td class="small"><?= e($a['declared_by'] === 'famille' ? 'la famille' : 'administration') ?><br><span class="muted"><?= e(date('d/m H:i', strtotime($a['declared_at'] . ' UTC'))) ?></span></td>
        <td class="r"><?php if ($a['kind'] !== ABS_ELEVE && $a['n']): ?><a class="btn small ghost" href="<?= url('admin/absences', ['msg' => $a['id']]) ?>">Messages</a><?php endif ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="abs_delete"><input type="hidden" name="id" value="<?= $a['id'] ?>"><button class="btn small danger" data-confirm="Annuler cette absence ? Les séances à venir redeviennent prévues.">Annuler</button></form></td></tr>
      <?php endforeach ?><?php if (!$list): ?><tr><td colspan="6" class="muted">Aucune absence en cours ni à venir.</td></tr><?php endif ?></tbody></table></div></div>
    <?php return ob_get_clean();
}

/* ---------------- demandes ---------------- */
function admin_view_demandes(): string
{
    $f = get('f', 'ouvertes');
    [$where, $wp] = match ($f) {
        'ouvertes' => ['status NOT IN (?, ?, ?)', [DEM_INSCRITE, DEM_CLASSEE, DEM_ATTENTE]],
        'attente' => ['status = ?', [DEM_ATTENTE]],
        'reponse' => ['msg_waiting = 1 AND status IN (?, ?, ?, ?)', [DEM_NOUVELLE, DEM_ATTENTE, DEM_PROPOSE, DEM_REFUS]],
        'inscrites' => ['status = ?', [DEM_INSCRITE]],
        'classees' => ['status = ?', [DEM_CLASSEE]],
        default => ['1=1', []],
    };
    $ess = (string) get('essai', '');
    if ($ess === '1') $where = "($where) AND trial = 1"; elseif ($ess === '0') $where = "($where) AND (trial = 0 OR trial IS NULL)";
    elseif ($ess === 'aprog') $where = "($where) AND trial = 1 AND NOT EXISTS (SELECT 1 FROM trials t WHERE t.request_id = requests.id AND t.status <> '" . ST_ANNULEE . "')";
    $q = trim((string) get('q', ''));
    $kd = get('k') === 'ren' ? 'ren' : (get('k') === 'ins' ? 'ins' : (($di = (int) get('id', 0)) && val("SELECT kind FROM requests WHERE id = ?", [$di]) === 'renouvellement' ? 'ren' : 'ins'));   // inscriptions et renouvellements ne se traitent pas pareil : deux listes
    $kdSql = $kd === 'ren' ? "kind = 'renouvellement'" : "(kind IS NULL OR kind <> 'renouvellement')";
    $where = "($where) AND $kdSql";
    if ($q !== '') {   // d'abord les personnes (nom, code, e-mail, parent, téléphone) ; la formation seulement si personne ne correspond (« Amel » ne doit pas ramener toutes les « Amélioration de la récitation »)
        [$where, $wp] = search_where($q, ['name', 'code', 'email', 'parent_name'], ['phone']); $kd = 'ins';
        if (!val("SELECT COUNT(*) FROM requests WHERE $where", $wp)) [$where, $wp] = search_where($q, ['name', 'code', 'email', 'parent_name', 'course_label'], ['phone']);
    }
    $nOpenBy = ['ins' => (int) val("SELECT COUNT(*) FROM requests WHERE status NOT IN (?, ?, ?) AND (kind IS NULL OR kind <> 'renouvellement')", [DEM_INSCRITE, DEM_CLASSEE, DEM_ATTENTE]), 'ren' => (int) val("SELECT COUNT(*) FROM requests WHERE status NOT IN (?, ?, ?) AND kind = 'renouvellement'", [DEM_INSCRITE, DEM_CLASSEE, DEM_ATTENTE])];
    $order = 'CASE status WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 WHEN ? THEN 3 ELSE 4 END, received_at DESC';
    $all = rows("SELECT * FROM requests WHERE ($where) ORDER BY $order", [...$wp, DEM_VERIF, DEM_NOUVELLE, DEM_PROPOSE, DEM_REFUS]);
    [$list, $nAll, $pg, $pages] = page_slice($all);
    $id = (int) get('id', reset($list)['id'] ?? 0);
    $keep = ['f' => $f, 'q' => $q, 'essai' => $ess, 'k' => $kd];
    $d = $id ? row('SELECT * FROM requests WHERE id = ?', [$id]) : null;
    $tabs = ['ouvertes' => 'À traiter', 'reponse' => 'Réponse attendue', 'attente' => "Liste d'attente", 'inscrites' => 'Inscrites', 'classees' => 'Classées', 'toutes' => 'Toutes'];
    ob_start(); ?>
    <?= head_block("Demandes d'inscription", 'Formulaires Google, inscription en ligne, espace famille ou saisie manuelle : tout arrive ici, avec les créneaux déjà calculés.', '<a class="btn" href="' . url('admin/recherche') . '">Rechercher un créneau</a> <a class="btn" href="' . url('admin/inscrire') . '">Inscription directe</a> <a class="btn primary" href="' . url('admin/saisie') . '">Saisir une demande</a>') ?>
    <div class="split">
      <div id="dem-list"><form method="get" action="index.php" class="row" style="margin-bottom:8px"><input type="hidden" name="p" value="admin/demandes"><input type="search" name="q" value="<?= e($q) ?>" placeholder="Nom, téléphone, code DEM, e-mail…" aria-label="Rechercher une demande" style="flex:1;min-width:0"><button class="btn small">Rechercher</button><?= $q !== '' ? '<a class="btn small ghost" href="' . url('admin/demandes') . '">Effacer</a>' : '' ?></form>
        <div class="filters"><?php foreach (['ins' => 'Inscriptions', 'ren' => 'Renouvellements'] as $kk => $kl): ?><a href="<?= url('admin/demandes', qs(['k' => $kk])) ?>" aria-current="<?= $kd === $kk ? 'true' : 'false' ?>"><?= e($kl) ?> (<?= $nOpenBy[$kk] ?>)</a><?php endforeach ?></div>
        <?php if ($q !== ''): ?><p class="small muted" style="margin:0 0 6px"><?= $nAll ?> demande(s) pour « <?= e($q) ?> », tous statuts confondus.</p><?php else: ?>
        <div class="filters"><?php foreach ($tabs as $k => $l): ?><a href="<?= url('admin/demandes', qs(['f' => $k, 'essai' => $ess, 'k' => $kd])) ?>" aria-current="<?= $f === $k ? 'true' : 'false' ?>"><?= e($l) ?></a><?php endforeach ?></div>
        <div class="filters"><?php foreach (['' => 'Toutes', '1' => 'Avec essai', 'aprog' => 'Essai à programmer', '0' => 'Sans essai'] as $ek => $el): ?><a href="<?= url('admin/demandes', qs(['f' => $f, 'essai' => $ek, 'k' => $kd])) ?>" aria-current="<?= $ess === (string) $ek ? 'true' : 'false' ?>"><?= e($el) ?></a><?php endforeach ?></div><?php endif ?>
        <div class="dlist"><?php foreach ($list as $x): ?>
          <a href="<?= url('admin/demandes', qs($keep + ['pg' => $pg, 'id' => $x['id']])) ?>#dem-detail" aria-current="<?= $d && $x['id'] == $d['id'] ? 'true' : 'false' ?>">
            <?php $hs = request_hold_state($x); ?>
            <span class="l1"><span><?= e($x['name']) ?><?= !empty($x['trial']) ? ' <span class="pill p-info">Essai demandé</span>' : '' ?></span><?= pill($x['status']) ?></span>
            <?php if ($hs['until'] && !$hs['active'] && in_array($x['status'], [DEM_PROPOSE, DEM_REFUS], true)): ?><span class="l2"><span class="pill p-bad">réservation expirée</span></span><?php endif ?>
            <span class="l2"><?= $x['kind'] === 'renouvellement' ? 'Renouvellement · ' : '' ?><?= e($x['course_label']) ?> · <?= e($x['type']) ?> · <?= e(date('d/m', strtotime($x['received_at'] . ' UTC'))) ?></span>
            <?php if ($ml = request_msg_label($x)): ?><span class="l2"><span class="pill <?= $ml[1] ?>"><?= e($ml[0]) ?></span></span><?php endif ?></a>
        <?php endforeach ?><?php if (!$list): ?><p class="muted">Aucune demande ici.</p><?php endif ?></div>
        <?= pager($nAll, $pg, $pages, 'admin/demandes', $keep + ($id ? ['id' => $id] : []), 'demandes') ?></div>
      <div class="panel" id="dem-detail"><p class="only-mobile" style="margin:0 0 8px"><a href="#dem-list">↑ Retour à la liste</a></p><?= $d ? request_detail($d) : '<p class="muted">Sélectionnez une demande.</p>' ?></div>
    </div>
    <?php return ob_get_clean();
}

/** Nouvelle inscription : choisir entre l'inscription directe (tout est convenu) et la demande (l'application cherche le créneau). */
function admin_view_nouveau(): string
{
    $eleve = (int) get('eleve', 0);
    $q = $eleve ? ['eleve' => $eleve] : [];
    ob_start(); ?>
    <?= head_block('Nouvelle inscription', "Pour un nouvel élève ou un élève déjà inscrit. Choisissez selon ce qui est déjà décidé avec la famille.") ?>
    <div class="cards">
      <a class="panel card choice" href="<?= url('admin/inscrire', $q) ?>"><span class="eyebrow">L'enseignante et l'horaire sont convenus</span><h3>Inscription directe</h3>
        <span class="muted">Vous choisissez l'enseignante et les créneaux (ou un groupe). L'inscription, le forfait, les séances et le paiement sont créés tout de suite.</span><span class="btn primary">Inscrire maintenant</span></a>
      <a class="panel card choice" href="<?= url('admin/saisie', $q) ?>"><span class="eyebrow">Il faut trouver un créneau</span><h3>Saisir une demande</h3>
        <span class="muted">Vous notez les formations et les disponibilités. L'application propose les meilleurs créneaux (3 en avant, d'autres sur demande), vous envoyez la proposition sur WhatsApp, puis vous validez au paiement.</span><span class="btn">Saisir la demande</span></a>
      <a class="panel card choice" href="<?= url('admin/recherche') ?>"><span class="eyebrow">Juste regarder</span><h3>Rechercher un créneau</h3>
        <span class="muted">Vous indiquez une formation et des disponibilités : l'application montre les enseignantes et horaires libres, sans rien enregistrer. Vous pouvez ensuite inscrire ou créer la demande en un clic.</span><span class="btn">Rechercher</span></a>
    </div>
    <?php return ob_get_clean();
}

/** Recherche de disponibilités sans rien enregistrer. */
const FUSEAUX = ['Europe/Paris' => 'France / Belgique', 'Africa/Algiers' => 'Algérie (heure d\'Alger)', 'Europe/London' => 'Royaume-Uni', 'Africa/Casablanca' => 'Maroc', 'Africa/Tunis' => 'Tunisie',
    'Asia/Dubai' => 'Émirats', 'Asia/Riyadh' => 'Arabie saoudite', 'America/Toronto' => 'Canada (Est)'];
function admin_view_recherche(): string
{
    $search = $_SESSION['recherche'] ?? null;
    $old = $search['post'] ?? [];
    $tz = $old['tz'] ?? 'Europe/Paris';
    ob_start(); ?>
    <?= head_block('Rechercher un créneau', "Rien n'est enregistré : c'est une simple consultation des enseignantes et horaires libres. Vous pouvez ensuite inscrire directement ou créer la demande avec ces critères.", '<a class="btn" href="' . url('admin/nouveau') . '">Retour</a>') ?>
    <?php if ($search): ?>
      <div class="panel" id="resultats"><h3>Résultats</h3>
      <?php foreach ($search['results'] as $sid => $res): $off = (int) $res['offset']; ?>
        <form method="post" class="sect"><?= csrf_field() ?><input type="hidden" name="act" value="search_use"><input type="hidden" name="sid" value="<?= (int) $sid ?>">
          <h3><?= e($res['label']) ?> <span class="muted small">· <?= e($res['type']) ?> · <?= (int) $res['sessions'] ?> × <?= (int) $res['minutes'] ?> min</span></h3>
          <?php if ($res['alert']): ?><p class="pill <?= $res['options'] ? 'p-warn' : 'p-bad' ?> wrap"><?= e($res['alert']) ?></p><?php endif ?>
          <?php if ($res['options']): ?>
            <p class="muted small" style="margin:0">Horaires affichés : heure d'Alger<?= $off ? ', puis heure de l\'élève (' . e(FUSEAUX[$tz] ?? $tz) . ')' : '' ?>.</p>
            <?= options_list($res['options'], $off, (int) $res['minutes'], 0) ?>
            <div class="row"><button class="btn primary" name="go" value="inscrire">Inscrire directement avec le créneau coché</button><button class="btn" name="go" value="demande">Créer une demande avec ces critères</button></div>
          <?php else: ?>
            <div class="row"><button class="btn" name="go" value="demande">Créer quand même la demande (elle restera en attente)</button></div>
          <?php endif ?>
        </form>
      <?php endforeach ?>
      </div>
    <?php endif ?>
    <form method="post" class="dispo-form" data-dispo-form data-days-optional><?= csrf_field() ?><input type="hidden" name="act" value="search_run">
      <div class="panel"><h3>L'élève <span class="muted small">(pour trouver une enseignante adaptée)</span></h3><div class="form">
        <label class="f">Âge<input type="number" name="age" min="3" max="99" value="<?= e((string) ($old['age'] ?? '')) ?>"></label>
        <label class="f">Genre<select name="gender"><?= options_html(GENRES, $old['gender'] ?? null, true) ?></select></label>
        <label class="f">Public<select name="audience"><option value="">D'après l'âge</option><?= options_html(publics(), $old['audience'] ?? null) ?></select></label>
        <label class="f">Pays de l'élève (fuseau horaire)<select name="tz"><?php foreach (FUSEAUX as $k => $l): ?><option value="<?= e($k) ?>" <?= $tz === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach ?></select></label>
      </div></div>
      <div class="panel"><h3>Formations</h3><?= formations_fields($old) ?></div>
      <div class="panel"><h3>Disponibilités</h3>
        <div class="row" style="margin:0 0 10px"><span class="small">Heures données en</span>
          <label class="c"><input type="radio" name="wish_tz" value="local" <?= ($old['wish_tz'] ?? 'local') !== 'alger' ? 'checked' : '' ?>> heure de l'élève</label>
          <label class="c"><input type="radio" name="wish_tz" value="alger" <?= ($old['wish_tz'] ?? '') === 'alger' ? 'checked' : '' ?>> heure d'Alger</label></div>
        <?= dispos_fields($old) ?></div>
      <div class="row"><button class="btn primary">Rechercher</button><?php if ($search): ?><button class="btn ghost" name="act" value="search_clear" formnovalidate>Effacer</button><?php endif ?></div>
    </form>
    <?php return ob_get_clean();
}

/** Inscription directe : l'administration choisit elle-même l'enseignante et les créneaux (ou un groupe), sans passer par une demande. */
function admin_view_inscrire(): string
{
    $old = $_SESSION['old_post'] ?? [];
    unset($_SESSION['old_post']);
    $v = fn(string $k, $d = '') => e(is_string($old[$k] ?? null) ? $old[$k] : $d);
    $pre = (int) ($old['student_id'] ?? get('eleve', 0));
    $who = $old['who'] ?? ($pre ? 'existing' : 'new');
    $students = rows("SELECT s.id, s.code, s.name, f.phone FROM students s JOIN families f ON f.id = s.family_id WHERE s.status = 'Actif' ORDER BY s.name");
    $teachers = array_filter(teachers_full(true), fn($t) => true);
    $groups = rows("SELECT g.*, t.name tn, c.name cn FROM class_groups g JOIN teachers t ON t.id = g.teacher_id JOIN courses c ON c.id = g.course_id WHERE g.status = 'Actif' ORDER BY c.name, t.name");
    if (!$old && get('ens')) { $old['teacher_id'] = (int) get('ens'); $old['slot_day'] = [(string) (int) get('jour')]; $old['slot_time'] = [(string) get('heure')]; }
    $days = $old['slot_day'] ?? []; $times = $old['slot_time'] ?? []; $durs = $old['slot_dur'] ?? [];
    $jsData = ['prices' => array_map(fn($x) => ['Individuel' => (float) $x['price_ind'], 'Binôme' => (float) $x['price_bin'], 'Collectif' => (float) $x['price_col']], subjects()),
        'feePaid' => array_column(rows("SELECT id, CASE WHEN fee_paid = 1 OR EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id = students.id) THEN 1 ELSE 0 END fee_paid FROM students WHERE status = 'Actif'"), 'fee_paid', 'id'), 'fee' => frais()];
    ob_start(); ?>
    <script type="application/json" id="directData"><?= json_encode($jsData, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <?= head_block('Inscription directe', "Vous avez déjà convenu de l'enseignante et de l'horaire : l'inscription, le forfait, les séances et le paiement sont créés en une fois. L'application vérifie que l'enseignante est libre.", '<a class="btn" href="' . url('admin/eleves') . '">Retour aux élèves</a>') ?>
    <form method="post" class="dispo-form direct" data-dispo-form data-days-optional id="directForm"><?= csrf_field() ?><input type="hidden" name="act" value="enr_direct">
      <div class="panel"><h3>L'élève</h3>
        <div class="row" style="margin-bottom:10px"><label class="c"><input type="radio" name="who" value="existing" data-who <?= $who === 'existing' ? 'checked' : '' ?>> Élève déjà inscrit(e)</label><label class="c"><input type="radio" name="who" value="new" data-who <?= $who !== 'existing' ? 'checked' : '' ?>> Nouvel élève</label></div>
        <div data-who-existing <?= $who === 'existing' ? '' : 'hidden' ?>><label class="f">Élève<input type="search" data-filter-select="student_id" placeholder="Rechercher par prénom, nom ou code…" aria-label="Rechercher un élève" style="margin-bottom:6px"><select name="student_id" size="7" data-filterable><option value="">—</option><?php foreach ($students as $s): ?><option value="<?= $s['id'] ?>" <?= $pre === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name'] . ' — ' . $s['code'] . ($s['phone'] ? ' — ' . tel_show($s['phone']) : '')) ?></option><?php endforeach ?></select></label></div>
        <div class="form" data-who-new <?= $who !== 'existing' ? '' : 'hidden' ?>>
          <label class="f">Prénom<input name="first_name" maxlength="80" autocomplete="given-name" value="<?= $v('first_name') ?>"></label>
          <label class="f">Nom<input name="last_name" maxlength="80" autocomplete="family-name" value="<?= $v('last_name') ?>"></label>
          <label class="f">WhatsApp (avec indicatif)<input name="phone" inputmode="tel" value="<?= $v('phone') ?>" placeholder="+33 6 12 34 56 78"></label>
          <label class="f">Parent<input name="parent_name" value="<?= $v('parent_name') ?>"></label>
          <label class="f">E-mail<input type="email" name="email" value="<?= $v('email') ?>"></label>
          <label class="f">Âge<input type="number" name="age" min="3" max="99" value="<?= $v('age') ?>"></label>
          <label class="f">Genre<select name="gender"><?= options_html(GENRES, $old['gender'] ?? null, true) ?></select></label>
          <label class="f">Public<select name="audience"><option value="">D'après l'âge</option><?= options_html(publics(), $old['audience'] ?? null) ?></select></label>
        </div></div>
      <div class="panel"><h3>Formation</h3><p class="muted small" style="margin:0 0 10px">Une seule formation par inscription (une ou plusieurs parties). Le nombre de séances par semaine vient des créneaux indiqués plus bas.</p><?= formations_fields($old) ?></div>
      <div class="panel"><h3>Enseignante et créneaux</h3>
        <?php if ($groups): ?><label class="f" style="margin-bottom:12px">Rejoindre un groupe existant (binôme ou collectif)<select name="group_id"><option value="">Non : enseignante et créneaux ci-dessous</option><?php foreach ($groups as $g): $m = group_members((int) $g['id']); ?><option value="<?= $g['id'] ?>" <?= (int) ($old['group_id'] ?? 0) === (int) $g['id'] ? 'selected' : '' ?>><?= e($g['code'] . ' · ' . $g['cn'] . ' · ' . $g['type'] . ' · ' . $g['tn'] . ' · ' . slots_text(json_decode($g['slots'], true) ?: []) . ' · ' . count($m) . '/' . group_capacity($g['type'])) ?></option><?php endforeach ?></select></label><?php endif ?>
        <div class="form">
          <div class="f"><span>Enseignante</span>
            <input type="search" placeholder="Rechercher par nom…" data-teacher-search aria-label="Rechercher une enseignante" style="margin-bottom:6px">
            <select name="teacher_id" data-teacher-select size="6" aria-label="Enseignante"><?php foreach ($teachers as $t): ?><option value="<?= $t['id'] ?>" data-courses="<?= e(implode(',', $t['course_ids'])) ?>" <?= (int) ($old['teacher_id'] ?? 0) === (int) $t['id'] ? 'selected' : '' ?>><?= e($t['name'] . ' (' . $t['students'] . ' élèves)') ?></option><?php endforeach ?></select>
            <label class="c small" style="margin-top:4px"><input type="checkbox" data-teacher-only checked> Seulement celles qui proposent la formation choisie</label>
            <span class="muted small" data-teacher-count></span></div>
          <div class="f wide"><span>Créneaux (heure d'Alger) : un par séance de la semaine</span>
            <?php $preset = []; foreach ($days as $k => $d) if ($d !== '' && ($m = to_min((string) ($times[$k] ?? ''))) !== null) $preset[] = ['jour' => (int) $d, 'debut' => $m] + (in_array((int) ($durs[$k] ?? 0), SLOT_DURATIONS, true) ? ['duree' => (int) $durs[$k]] : []); ?><?= slot_rows_html($preset) ?>
            <p class="muted small" style="margin:6px 0 0">La durée des séances est celle choisie dans la formation. Pour un groupe existant, ses créneaux et son enseignante sont repris.</p></div>
        </div></div>
      <div class="panel"><h3>Forfait et paiement</h3><div class="form">
        <label class="f">Nombre d'heures<input name="hours" inputmode="decimal" pattern="\s*\d+([.,]\d+)?\s*([hH:]\s*\d{0,2}\s*(min)?)?\s*" title="Par exemple 8, 29h36 ou 29,5" autocomplete="off" required value="<?= $v('hours', '4') ?>"><small class="muted">ex. 8 ou 29h36</small></label>
        <label class="f">Date de la première semaine<input type="date" name="start" value="<?= $v('start', add_days(today(), 1)) ?>"></label>
        <label class="f">Remise (%)<input type="number" name="discount" min="0" max="100" step="1" value="<?= $v('discount', '0') ?>"></label>
        <label class="f">Montant reçu (€)<input type="number" name="amount" min="0" step="0.01" value="<?= $v('amount', '0') ?>" data-amount-input<?= isset($old['amount']) ? ' data-touched="1"' : '' ?>></label>
        <label class="f">Payé par<select name="method"><?= options_html(modes_paiement(), $old['method'] ?? null) ?></select></label>
        <div class="wide" data-fee-box><input type="hidden" name="fee_field" value="1"><label class="c"><input type="checkbox" name="fee" value="1" <?= ($old ? !empty($old['fee']) : true) ? 'checked' : '' ?>> Demander les frais d'inscription (<?= money(frais()) ?>) — décochez si l'élève était déjà inscrit(e) à l'institut avant l'application</label></div>
        <p class="wide small" style="margin:0" data-fee-paid hidden><span class="pill p-ok">Frais d'inscription déjà payés</span></p>
        <p class="wide small" style="margin:0">À régler : <b class="num" data-total>—</b> <span class="muted" data-total-detail></span></p>
        <p class="wide muted small" style="margin:0">Le montant reçu se remplit tout seul (forfait = tarif de la formule × heures − remise, + frais d'inscription s'ils sont demandés). Vous pouvez le modifier ; 0 = pas encore payé.</p>
        <label class="c wide"><input type="checkbox" name="force" value="1" <?= !empty($old['force']) ? 'checked' : '' ?>> Créer quand même si un créneau est en dehors des disponibilités de l'enseignante ou si elle a atteint son maximum d'élèves</label>
      </div></div>
      <div class="row"><button class="btn primary">Créer l'inscription</button><a class="btn ghost" href="<?= url('admin/eleves') ?>">Annuler</a></div>
    </form>
    <script src="assets/direct.js?v=2" defer></script>
    <?php return ob_get_clean();
}

/** Saisie d'une demande reçue par WhatsApp ou par téléphone : mêmes formations et disponibilités que le formulaire en ligne. */
function admin_view_saisie(): string
{
    $edit = (int) get('id', 0) ? row('SELECT * FROM requests WHERE id = ?', [(int) get('id')]) : null;
    if ($edit && !request_editable($edit)) return '<p>Cette demande ne peut plus être modifiée (' . e($edit['status']) . ').</p>';
    $old = $_SESSION['old_post'] ?? ($edit ? request_to_form($edit) : []);
    unset($_SESSION['old_post']);
    $v = fn(string $k, $d = '') => e(is_string($old[$k] ?? null) ? $old[$k] : $d);
    ob_start(); ?>
    <?= $edit ? head_block('Modifier la demande ' . $edit['code'], "Une seule formation par demande. Les disponibilités sont affichées en heure d'Alger. À l'enregistrement, les créneaux sont recalculés et le créneau déjà choisi est oublié.", '<a class="btn" href="' . url('admin/demandes', ['id' => $edit['id']]) . '">Retour à la demande</a>')
        : head_block('Saisir une demande', "Pour une demande reçue par WhatsApp ou par téléphone. Une demande est créée par formation cochée ; plusieurs parties d'une même formation forment une seule demande.", '<a class="btn" href="' . url('admin/demandes') . '">Retour aux demandes</a>') ?>
    <form method="post" class="dispo-form" data-dispo-form data-days-optional><?= csrf_field() ?><input type="hidden" name="act" value="<?= $edit ? 'dem_update' : 'dem_new' ?>"><?php if ($edit): ?><input type="hidden" name="id" value="<?= $edit['id'] ?>"><?php endif ?>
      <?php $whoS = $old['who'] ?? ((int) get('eleve', 0) ? 'existing' : 'new'); $preS = (int) ($old['student_id'] ?? get('eleve', 0)); ?>
      <div class="panel"><h3>L'élève</h3>
        <?php if (!$edit): ?>
        <div class="row" style="margin-bottom:10px"><label class="c"><input type="radio" name="who" value="existing" data-who <?= $whoS === 'existing' ? 'checked' : '' ?>> Élève déjà inscrit(e)</label><label class="c"><input type="radio" name="who" value="new" data-who <?= $whoS !== 'existing' ? 'checked' : '' ?>> Nouvel élève</label></div>
        <div data-who-existing <?= $whoS === 'existing' ? '' : 'hidden' ?>><label class="f">Élève<input type="search" data-filter-select="student_id" placeholder="Rechercher par prénom, nom ou code…" aria-label="Rechercher un élève" style="margin-bottom:6px"><select name="student_id" size="7" data-filterable><option value="">—</option><?php foreach (rows("SELECT s.id, s.code, s.name, f.phone FROM students s JOIN families f ON f.id = s.family_id WHERE s.status = 'Actif' ORDER BY s.name") as $st): ?><option value="<?= $st['id'] ?>" <?= $preS === (int) $st['id'] ? 'selected' : '' ?>><?= e($st['name'] . ' — ' . $st['code'] . ($st['phone'] ? ' — ' . tel_show($st['phone']) : '')) ?></option><?php endforeach ?></select></label>
          <p class="muted small" style="margin:6px 0 0">Ses coordonnées (WhatsApp, parent, âge, genre) sont reprises de sa fiche.</p></div>
        <?php endif ?>
        <div class="form" data-who-new <?= !$edit && $whoS === 'existing' ? 'hidden' : '' ?>>
        <label class="f">Prénom de l'élève<input name="first_name" maxlength="80" value="<?= $v('first_name') ?>"></label>
        <label class="f">Nom de l'élève<input name="last_name" maxlength="80" value="<?= $v('last_name') ?>"></label>
        <label class="f">WhatsApp (avec indicatif)<input name="phone" inputmode="tel" placeholder="+33 6 12 34 56 78" value="<?= $v('phone') ?>"></label>
        <label class="f">Parent (si l'élève est un enfant)<input name="parent_name" value="<?= $v('parent_name') ?>"></label>
        <label class="f">E-mail<input type="email" name="email" value="<?= $v('email') ?>"></label>
        <label class="f">Âge<input type="number" name="age" min="3" max="99" value="<?= $v('age') ?>"></label>
        <label class="f">Genre<select name="gender"><?= options_html(GENRES, $old['gender'] ?? null, true) ?></select></label>
        <label class="f">Public<select name="audience"><option value="">D'après l'âge</option><?= options_html(publics(), $old['audience'] ?? null) ?></select></label>
      </div></div>
      <div class="panel"><h3>Formations</h3><?= formations_fields($old) ?></div>
      <div class="panel"><h3>Disponibilités <span class="muted small">(facultatif)</span></h3>
        <div class="row" style="margin:0 0 10px"><span class="small">Heures données en</span>
          <label class="c"><input type="radio" name="wish_tz" value="local" <?= ($old['wish_tz'] ?? 'local') !== 'alger' ? 'checked' : '' ?>> heure de l'élève</label>
          <label class="c"><input type="radio" name="wish_tz" value="alger" <?= ($old['wish_tz'] ?? '') === 'alger' ? 'checked' : '' ?>> heure d'Alger</label></div>
        <?= dispos_fields($old) ?>
        <label class="f" style="margin-top:12px">Précisions<input name="wish_text" maxlength="250" value="<?= $v('wish_text') ?>"></label>
        <p class="muted small" style="margin:6px 0 0">Sans jour coché, les créneaux sont cherchés vers 18 h, tous les jours.</p></div>
      <?php if (trials_enabled()): ?><div class="panel"><?= trial_checkbox(!empty($old['trial']), 'admin') ?></div><?php endif ?>
      <div class="row"><button class="btn primary"><?= $edit ? 'Enregistrer les modifications' : 'Ajouter la demande' ?></button><a class="btn ghost" href="<?= url('admin/demandes', $edit ? ['id' => $edit['id']] : []) ?>">Annuler</a></div>
    </form>
    <?php return ob_get_clean();
}

/** Propositions de créneaux : les 3 premières, puis les autres dans « Voir d'autres propositions ». */
function options_list(array $opts, int $off, int $minutes, ?int $checked, string $attr = '', string $name = 'choice', ?array $req = null): string
{
    if (!$opts) return '<p class="muted" style="margin:0">Aucun créneau trouvé.</p>';
    $row = function (int $i, array $o) use ($off, $minutes, $checked, $attr, $name, $req) {
        return '<label class="opt"><input type="radio" name="' . e($name) . '" value="' . $i . '"' . ($checked === $i ? ' checked' : '') . ' ' . $attr . '>'
            . '<span><b>' . e($o['nom']) . '</b>' . (option_label($o) ? ' <span class="pill ' . (!empty($o['groupe']) ? 'p-ok' : 'p-info') . '">' . e(option_label($o)) . '</span>' : '')
            . '<br><span class="num">' . e(slots_text($o['slots'], $off)) . '</span> <span class="muted">· ' . $minutes . ' min</span>'
            . (!empty($o['autre_jour']) ? ' <span class="pill p-warn">autre jour</span>' : '') . ($req && ($mm = option_mismatch($req, $o)) ? ' <span class="pill p-warn" title="' . e(implode(' · ', $mm)) . '">hors disponibilités</span>' : '') . '</span>'
            . '<span class="sc">score ' . (int) $o['score'] . '</span></label>';
    };
    $h = '<div class="opts">';
    foreach (array_slice($opts, 0, 3, true) as $i => $o) $h .= $row($i, $o);
    $h .= '</div>';
    $more = array_slice($opts, 3, null, true);
    if (!$more) $h .= '<p class="muted small" style="margin:6px 0 0">Pas d\'autre créneau libre pour l\'instant (enseignantes compatibles et leurs disponibilités). Élargissez les disponibilités de la demande avec « Modifier », ou ajoutez des disponibilités aux enseignantes.</p>';
    if ($more) {
        $h .= '<details class="more-opts"' . ($checked !== null && $checked >= 3 ? ' open' : '') . '><summary>Voir ' . count($more) . ' autre' . (count($more) > 1 ? 's' : '') . ' proposition' . (count($more) > 1 ? 's' : '') . ' (autres horaires, autres jours, autres enseignant(e)s)</summary><div class="opts">';
        foreach ($more as $i => $o) $h .= $row($i, $o);
        $h .= '</div></details>';
    }
    return $h;
}

/** « Proposer ce cours à une enseignante » : quand aucune proposition ne tient dans les disponibilités de l'élève. */
function offer_panel(array $d): string
{
    if (!request_needs_offer($d)) return '';
    $cands = offer_candidates($d);
    $offers = [];
    foreach (rows('SELECT * FROM teacher_offers WHERE request_id = ? ORDER BY id', [(int) $d['id']]) as $o) $offers[(int) $o['teacher_id']] = $o;
    ob_start(); ?>
    <div class="sect" id="offres"><h3>Proposer ce cours à une enseignante</h3>
      <p class="small" style="margin:0 0 8px">Aucune enseignante n'a de disponibilité sur les horaires de l'élève (<?= e(windows_label(request_windows($d))) ?>, heure d'Alger). Ces enseignantes sont compatibles et n'ont pas cours sur ces horaires : proposez-leur le cours. Si elle accepte dans son espace, le créneau est ajouté à ses disponibilités et les créneaux de la demande sont recalculés.</p>
      <?php if (!$cands): ?><p class="muted small" style="margin:0">Aucune enseignante compatible et libre sur ces horaires.</p><?php endif ?>
      <?php foreach (array_slice($cands, 0, 6) as $c): $o = $offers[$c['id']] ?? null; ?>
        <div class="trial member" style="margin-bottom:8px"><div class="row" style="justify-content:space-between"><b><?= e($c['name']) ?></b>
          <span class="small muted"><?= $c['students'] ?> élève(s) · libre <?= $c['free_days'] ?> jour(s) sur les horaires demandés</span>
          <?php if ($o): ?><span class="pill <?= $o['status'] === OF_ACCEPTEE ? 'p-ok' : ($o['status'] === OF_REFUSEE ? 'p-bad' : 'p-info') ?>"><?= e($o['status']) ?> · <?= e(fdt($o['answered_at'] ?: $o['created_at'])) ?></span><?php endif ?></div>
          <div class="row" style="gap:6px;margin-top:6px">
            <?php if (!$o || $o['status'] === OF_REFUSEE): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="offer_create"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="teacher_id" value="<?= $c['id'] ?>"><button class="btn small primary">Proposer dans son espace</button></form><?php endif ?>
          </div>
          <?= copy_box('msgOff' . $d['id'] . '_' . $c['id'], msg_teacher_offer($d, $c), $c['phone'], ['rid' => $d['id'], 'kind' => 'offre', 'info' => explode(' ', trim($c['name']))[0]]) ?></div>
      <?php endforeach ?>
    </div>
    <?php return ob_get_clean();
}
function request_detail(array $d): string
{
    $opts = json_decode((string) $d['options'], true) ?: [];
    $isRenew = $d['kind'] === 'renouvellement';
    $sib = $isRenew ? [] : siblings($d['phone'], $d['name']);
    $known = $isRenew ? null : request_student($d);
    $off = (int) $d['offset_min'];
    $wish = $d['wish_min'] !== null ? hm((int) $d['wish_min']) . " (Alger)" . ($off ? ' · ' . hm((int) $d['wish_min'] + $off) . ' chez l\'élève' : '') : 'non précisée';
    $days = $d['days'] !== '' && $d['days'] !== null ? implode(', ', array_map(fn($j) => J3[(int) $j], explode(',', $d['days']))) : 'tous';
    if ($isRenew) $steps = ['Justificatif reçu', 'Vérification du paiement', 'Forfait renouvelé'];
    else $steps = ['Choisir le créneau', 'Proposer par WhatsApp', 'Paiement et validation'];
    $k = match ($d['status']) { DEM_NOUVELLE => 0, DEM_PROPOSE => $isRenew ? 1 : 2, DEM_VERIF => $isRenew ? 1 : 2, DEM_INSCRITE => 3, default => 0 };
    $act = url('admin/demandes', ['f' => get('f', 'ouvertes'), 'id' => $d['id']]);
    ob_start(); ?>
    <div class="row" style="justify-content:space-between"><div><div class="eyebrow mono"><?= e($d['code']) ?> · <?= e($d['source']) ?></div><h3 style="font-size:1.35rem"><?= e($d['name']) ?><?= !empty($d['trial']) ? ' <span class="pill p-info">Essai demandé</span>' : '' ?></h3>
      </div>
      <div class="row" style="gap:6px"><?= pill($d['status']) ?>
        <?php if (request_editable($d)): ?><a class="btn small" href="<?= url('admin/saisie', ['id' => $d['id']]) ?>">Modifier</a><?php endif ?>
        <?php if ($d['status'] !== DEM_INSCRITE && !($d['kind'] === 'nouvelle' && $d['enrollment_id'])): ?><form method="post" action="<?= url('admin/demandes') ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $d['id'] ?>"><button class="btn small ghost danger" name="act" value="dem_delete" data-confirm="Supprimer définitivement la demande <?= e($d['code']) ?> de <?= e($d['name']) ?> ? (Pour un doublon, « Classer » garde une trace.)">Supprimer</button></form><?php endif ?></div></div>
    <?php if (!in_array($d['status'], [DEM_ATTENTE, DEM_CLASSEE, DEM_REFUS], true)): ?><div class="steps"><?php foreach ($steps as $i => $l): ?><span class="<?= $i < $k ? 'done' : ($i === $k ? 'on' : '') ?>"><?= $i + 1 ?>. <?= e($l) ?></span><?php endforeach ?></div><?php endif ?>
    <?php if ($ml = request_msg_label($d)): ?>
    <div class="row" style="gap:6px;margin:6px 0"><span class="pill <?= $ml[1] ?>"><?= e($ml[0]) ?></span>
      <form method="post" action="<?= url('admin/demandes') ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="msg_untrack"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button class="btn small ghost" title="Retirer l'étiquette (clic par erreur)">Annuler</button></form></div>
    <?php if (request_needs_relance($d)): ?><div class="sect" style="margin-top:0"><p class="small" style="margin:0 0 4px">La famille n'a pas répondu depuis <?= relance_days() ?> jours ou plus : relancez-la.</p><?= copy_box('msgRel' . $d['id'], msg_relance_famille($d), $d['phone'], ['rid' => $d['id'], 'kind' => 'relance']) ?></div><?php endif ?>
    <?php endif ?>
    <div class="facts">
      <div><span>Formation</span><b><?= e($d['course_label']) ?></b></div>
      <?php if (!$isRenew): ?>
      <div><span>Type · rythme</span><b><?= e($d['type']) ?> · <?= (int) $d['sessions_week'] ?> × <?= (int) $d['minutes'] ?> min</b></div>
      <?php if (!empty($d['wish_ranges'])): ?><div><span>Disponibilités (Alger)</span><b><?= e(ranges_label($d['wish_ranges'])) ?></b></div>
      <?php else: ?><div><span>Heure souhaitée</span><b><?= e($wish) ?></b></div><?php endif ?>
      <?php endif ?>
    </div>
    <?php if ($d['alert'] && $d['status'] === DEM_ATTENTE): ?><p class="pill p-bad wrap"><?= e($d['alert']) ?></p><?php endif ?>
    <?php if (!$isRenew && ($ag = age_limit_issue($d))): ?><p class="pill p-bad wrap"><?= e($ag) ?></p><?php endif ?>
    <details class="fold"><summary>Coordonnées et détails</summary>
      <div class="facts">
        <div><span>WhatsApp</span><b class="num"><?= e(tel_show($d['phone'])) ?></b></div>
        <?php if ($d['parent_name']): ?><div><span>Parent</span><b><?= e($d['parent_name']) ?></b></div><?php endif ?>
        <?php if ($d['email']): ?><div><span>E-mail</span><b><?= e($d['email']) ?></b></div><?php endif ?>
        <?php if (!$isRenew): ?>
        <div><span>Public · âge</span><b><?= e($d['audience']) ?><?= $d['age'] ? ' · ' . (int) $d['age'] . ' ans' : '' ?></b></div>
        <div><span>Niveau · genre</span><b><?= e($d['level']) ?><?= $d['gender'] ? ' · ' . e($d['gender']) : '' ?></b></div>
        <div><span>Jours souhaités</span><b><?= e($days) ?></b></div>
        <?php if (!empty($d['wish_ranges']) && $off): ?><div><span>Chez l'élève</span><b><?= e(ranges_label($d['wish_ranges'], $off)) ?></b></div><?php endif ?>
        <?php endif ?>
      </div>
      <?php if ($d['wish_text']): ?><p class="small" style="margin:0"><span class="muted">Disponibilités écrites :</span> <?= nl2br(e($d['wish_text'])) ?></p><?php endif ?>
      <?php if ($d['status'] === DEM_INSCRITE): ?>
      <?php elseif ($known): ?><p class="small" style="margin:4px 0 0">Élève déjà connu (<?= e($known['code']) ?>) : pas de nouveaux frais d'inscription.</p>
      <?php elseif ($sib): ?><p class="small" style="margin:4px 0 0">Même téléphone que <?= e(implode(', ', array_column($sib, 'name'))) ?> : fratrie, ce n'est pas un doublon.</p><?php endif ?>
      <?php if ($d['alert'] && $d['status'] !== DEM_ATTENTE): ?><p class="small muted" style="margin:4px 0 0"><?= e($d['alert']) ?></p><?php endif ?>
      <?php if (!empty($d['history'])): ?><p class="small muted" style="margin:6px 0 0;white-space:pre-line"><b>Historique</b>
<?= e($d['history']) ?></p><?php endif ?>
    </details>
    <?php if (!$isRenew): $trials = rows('SELECT * FROM trials WHERE request_id = ? ORDER BY id DESC', [$d['id']]);
      $canTrial = in_array($d['status'], [DEM_NOUVELLE, DEM_ATTENTE, DEM_PROPOSE], true) && !array_filter($trials, fn($t) => $t['status'] === ST_PREVUE);
      if ($trials || ($d['trial'] && $canTrial)): ?>
      <?php $ti = request_trial_info($d); ?>
      <div class="sect" id="essai"><h3>Séance d'essai</h3>
        <?php if ($ti['why']): ?><p class="small" style="margin:0">Un seul essai offert par élève : celui-ci sera <b>payant</b>, car <?= e($ti['why']) ?>. Pour offrir l'essai sur cette formation plutôt que sur l'autre, ouvrez l'essai déjà programmé et utilisez « Changer de formation ».</p><?php endif ?>
        <?= trial_cards($trials, false, true) ?>
        <?php $done = array_filter($trials, fn($t) => $t['status'] === ST_FAITE); if ($done && $d['status'] === DEM_NOUVELLE): ?><p class="small" style="margin:0">Essai fait avec <b><?= e(teacher_name((int) reset($done)['teacher_id'])) ?></b> : son créneau est présélectionné ci-dessous. Envoyez la proposition pour inscrire l'élève.</p><?php endif ?>
        <?php if ($canTrial): ?><?= $trials ? '<h3>Nouvelle séance d\'essai</h3>' : '' ?><?= trial_form($d) ?><?php endif ?>
      </div>
    <?php elseif ($canTrial): ?><details class="sect"><summary class="small" style="cursor:pointer">Programmer une séance d'essai (<?= trial_minutes() ?> min)</summary><div id="essai"><?= trial_form($d) ?></div></details><?php endif; endif ?>

    <?php if ($d['status'] === DEM_INSCRITE): ?>
      <?php if ($d['enrollment_id']): ?><div class="row"><a class="btn primary" href="<?= url('admin/inscription', ['id' => $d['enrollment_id']]) ?>">Ouvrir la fiche de l'inscription</a></div><?php endif ?>
      <div class="sect"><h3>Créé automatiquement</h3><ul style="margin:0;padding-left:18px"><?php foreach (json_decode((string) $d['result'], true) ?: [] as $l): ?><li><?= e($l) ?></li><?php endforeach ?></ul>
      <h3>1. Message de confirmation à la famille</h3>
      <?= copy_box('msgConf', msg_confirmation($d), $d['phone']) ?>
      <?php if ($d['kind'] !== 'renouvellement' && $d['enrollment_id']): ?><form method="post" class="row" style="margin:4px 0 0"><?= csrf_field() ?><input type="hidden" name="act" value="req_newcode"><input type="hidden" name="id" value="<?= $d['id'] ?>"><button class="btn small ghost" data-confirm="Créer un nouveau code d'accès pour cette famille ? L'ancien ne fonctionnera plus.">Joindre un nouveau code d'accès</button><span class="muted small"><?= $d['access_enc'] ? 'Code créé pour cette famille et joint au message (effacé à sa première connexion).' : 'La famille a déjà un code : il n\'est pas changé.' ?></span></form><?php endif ?>
      <?php if ($d['kind'] === 'nouvelle' && $d['enrollment_id'] && ($aff = msg_affectation((int) $d['enrollment_id']))): $tph = (string) val('SELECT t.phone FROM enrollments e JOIN teachers t ON t.id = e.teacher_id WHERE e.id = ?', [$d['enrollment_id']]); ?>
      <h3>2. Message d'affectation à l'enseignante <span class="muted small">(fiche de l'élève)</span></h3>
      <?= copy_box('msgAff', $aff, $tph) ?><?php if (!$tph): ?><p class="muted small" style="margin:0">Numéro WhatsApp de l'enseignante absent de sa fiche : copiez le message.</p><?php endif ?>
      <?php endif ?></div>
      <?php return ob_get_clean(); endif ?>

    <?php if ($d['status'] === DEM_ATTENTE && is_group_type($d['type']) && str_starts_with((string) $d['alert'], NOGROUP_ALERT)): ?>
      <div class="sect"><h3>Pas de groupe <?= e(mb_strtolower($d['type'])) ?> existant</h3>
      <p class="muted" style="margin:0">Aucun groupe de cette formation n'a de place avec ce niveau et ces disponibilités. Si une autre demande compatible existe, créez le groupe puis utilisez « Traiter ensemble ».</p>
      <div class="row"><form method="post" action="<?= $act ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $d['id'] ?>"><button class="btn" name="act" value="dem_group_new">Créer un groupe</button> <button class="btn primary" name="act" value="dem_to_indiv" data-confirm="Passer cette demande en cours individuel (tarif individuel) ?">Proposer l'individuel</button> <button class="btn ghost" name="act" value="dem_recalc">Relancer la recherche</button> <button class="btn ghost" name="act" value="dem_classer">Classer</button></form></div>
      <h3>Message WhatsApp : individuel ou liste d'attente</h3>
      <?= copy_box('msgNoGrp', msg_no_group($d), $d['phone'], ['rid' => $d['id'], 'kind' => 'pas_groupe']) ?></div>
      <?= offer_panel($d) ?>
      <?php return ob_get_clean(); endif ?>

    <?php if ($d['status'] === DEM_ATTENTE): ?>
      <div class="sect"><p class="muted" style="margin:0">La recherche est relancée automatiquement quand un enseignant ajoute des disponibilités ou une formation.</p>
      <div class="row"><form method="post" action="<?= $act ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $d['id'] ?>"><button class="btn" name="act" value="dem_recalc">Relancer la recherche</button> <button class="btn ghost" name="act" value="dem_classer">Classer</button></form></div>
      <h3>Message WhatsApp : demander d'autres disponibilités</h3>
      <?= copy_box('msgAtt', msg_waitlist($d), $d['phone'], ['rid' => $d['id'], 'kind' => 'dispos']) ?></div>
      <?= offer_panel($d) ?>
      <?php return ob_get_clean(); endif ?>

    <?php if ($d['status'] === DEM_CLASSEE): ?>
      <div class="sect"><form method="post" action="<?= $act ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $d['id'] ?>"><button class="btn" name="act" value="dem_reopen">Rouvrir la demande</button></form></div>
      <?php return ob_get_clean(); endif ?>

    <?php if ($d['proof_path']): ?>
      <div class="sect proof"><h3>Justificatif de paiement joint par la famille</h3>
        <p style="margin:0">Montant déclaré : <b class="num"><?= money($d['amount']) ?></b> · <?= e($d['method']) ?></p>
        <?php if (str_starts_with((string) $d['proof_mime'], 'image/')): ?><a href="<?= url('fichier', ['r' => $d['id']]) ?>" target="_blank"><img src="<?= url('fichier', ['r' => $d['id']]) ?>" alt="Justificatif de <?= e($d['name']) ?>"></a>
        <?php else: ?><a class="btn" href="<?= url('fichier', ['r' => $d['id']]) ?>" target="_blank">Ouvrir le justificatif (PDF)</a><?php endif ?>
      </div>
      <?php if ($d['status'] === DEM_REFUS): ?><div class="sect"><?= copy_box('msgRef', tpl('refus', ['prenom' => first_name($d)]), $d['phone'], ['rid' => $d['id'], 'kind' => 'refus']) ?><p class="muted small" style="margin:0">La famille peut renvoyer un justificatif depuis son espace.</p></div><?php return ob_get_clean(); endif ?>
    <?php endif ?>

    <?php if ($isRenew):
        $e = row('SELECT e.*, t.name tn FROM enrollments e JOIN teachers t ON t.id = e.teacher_id WHERE e.id = ?', [$d['enrollment_id']]);
        $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$d['enrollment_id']]); ?>
      <div class="sect"><h3>Même enseignant, mêmes créneaux</h3><p style="margin:0"><?= e($e['tn']) ?> · <?= e(slots_text(json_decode($sch['slots'] ?? '[]', true) ?: [])) ?> · reprise après le <?= fd(last_session_date((int) $e['id'])) ?></p></div>
    <?php else: ?>
      <?php if ($d['status'] === DEM_NOUVELLE && is_group_type($d['type'])): ?>
      <div class="sect"><h3>Pas de groupe pour cette famille ?</h3>
        <p class="muted small" style="margin:0">Si aucun groupe ne convient, passez la demande en individuel puis envoyez ce message à la famille.</p>
        <div class="row"><form method="post" action="<?= $act ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $d['id'] ?>"><button class="btn primary" name="act" value="dem_to_indiv" data-confirm="Passer cette demande en cours individuel (tarif individuel) ?">Proposer l'individuel</button></form></div>
        <?= copy_box('msgNoGrp', msg_no_group($d), $d['phone'], ['rid' => $d['id'], 'kind' => 'pas_groupe']) ?></div>
      <?php endif ?>
      <form method="post" action="<?= $act ?>" class="sect"><?= csrf_field() ?><input type="hidden" name="act" value="dem_choice"><input type="hidden" name="id" value="<?= $d['id'] ?>">
        <h3>Créneaux proposés</h3>
        <?= options_list($opts, $off, (int) $d['minutes'], (int) $d['choice'], $d['status'] === DEM_NOUVELLE ? 'data-autosubmit' : 'disabled', 'choice', $d) ?>
        <?php $exc = teacher_exclusions($d); $nOut = count(array_filter($exc, fn($x) => !$x['ok'])); if ($exc): ?>
        <details class="why-teachers" <?= !$opts ? 'open' : '' ?>><summary class="small"><b>Pourquoi ces enseignantes<?= $nOut ? " ($nOut non proposée" . ($nOut > 1 ? 's' : '') . ')' : '' ?></b></summary>
          <ul class="small" style="margin:6px 0 0;padding-left:18px"><?php foreach ($exc as $x): ?><li><b><?= e($x['name']) ?></b> : <?= $x['ok'] ? '<span style="color:var(--ok)">' . e($x['why']) . '</span>' : e($x['why']) ?></li><?php endforeach ?></ul>
          <p class="muted small" style="margin:4px 0 0">Après avoir corrigé une fiche, cliquez sur « Recalculer les créneaux ».</p></details>
        <?php endif ?>
        <h3>Forfait</h3>
        <div class="form">
          <label class="f">Heures achetées<input name="hours" inputmode="decimal" pattern="\s*\d+([.,]\d+)?\s*([hH:]\s*\d{0,2}\s*(min)?)?\s*" title="Par exemple 8, 29h36 ou 29,5" autocomplete="off" value="<?= e(hours_value(request_hours($d))) ?>" <?= $d['status'] !== DEM_NOUVELLE ? 'disabled' : '' ?>></label>
          <label class="f">Remise (%)<input name="discount" type="number" min="0" max="100" value="<?= e((float) $d['discount']) ?>" <?= $d['status'] !== DEM_NOUVELLE ? 'disabled' : '' ?>></label>
          <label class="f">Tarif horaire<input disabled value="<?= e(money(price_for((int) (courses()[(int) $d['course_id']]['subject_id'] ?? 0), $d['type']))) ?>"></label>
          <label class="f">Montant du forfait<input disabled class="num" value="<?= e(money(request_amount($d))) ?>"></label>
        </div>
        <?php if ($d['status'] === DEM_NOUVELLE): ?>
          <div class="row"><button class="btn" name="go" value="save">Mettre à jour le message</button><button class="btn ghost" name="act" value="dem_recalc" formnovalidate title="Utile après l'ajout d'une enseignante ou de disponibilités">Recalculer les créneaux</button></div>
          <?php $needOk = proposal_needs_ok($d); if ($needOk): $chosen = $opts[(int) $d['choice']]; ?>
          <div class="flash bad" style="margin:10px 0"><b>Créneau hors des disponibilités de l'élève</b> (<?= e(wish_text($d) ?: 'non précisées') ?>) : <?= e(implode(' · ', option_mismatch($d, $chosen))) ?>.
            Le message propose des options numérotées, sans forfait ni paiement. Quand la famille répond, cliquez sur l'option choisie.</div>
          <div class="row" style="gap:6px;margin-bottom:8px"><?php $nn = 0; foreach (alt_options($d) as $ai => $ao): $nn++; ?><button class="btn small" name="accept" value="<?= $ai ?>" formnovalidate>La famille choisit l'option <?= $nn ?> (<?= e(explode(' ', trim($ao['nom']))[0]) ?>, <?= e(slots_text($ao['slots'], $off)) ?>)</button><?php endforeach ?></div>
          <?php endif ?>
          <h3>Message WhatsApp<?= $needOk ? ' : proposer d\'autres horaires' : '' ?></h3>
          <?= copy_box('msgProp', msg_proposal($d), $d['phone'], ['rid' => $d['id'], 'kind' => $needOk ? 'options' : 'proposition']) ?>
          <?php if (hold_days() > 0 && !$needOk): ?><p class="muted small" style="margin:0">En marquant la proposition comme envoyée, le créneau est réservé <?= hold_days() ?> jour<?= hold_days() > 1 ? 's' : '' ?> pour cette famille : il n'est plus proposé à personne d'autre.</p><?php endif ?>
          <div class="row"><?php if (!$needOk): ?><button class="btn primary" name="go" value="propose">Marquer comme envoyé</button><?php else: ?><span class="muted small">« Marquer comme envoyé » apparaîtra quand la famille aura choisi une option (le forfait et le paiement partent alors).</span><?php endif ?><button class="btn ghost" name="act" value="dem_classer" formnovalidate>Classer (doublon, annulée…)</button></div>
        <?php endif ?>
      </form>
      <?= offer_panel($d) ?>
    <?php endif ?>

    <?php $hs = request_hold_state($d); if (!$isRenew && hold_days() > 0 && in_array($d['status'], [DEM_PROPOSE, DEM_REFUS, DEM_VERIF], true)): ?>
      <div class="sect hold <?= $hs['active'] ? 'on' : 'off' ?>">
        <?php if ($hs['unlimited']): ?><p style="margin:0"><b>Créneau réservé</b> tant que le paiement est à vérifier.</p>
        <?php elseif ($hs['active']): ?><p style="margin:0"><b>Créneau réservé jusqu'au <?= e(hold_until_label($hs['until'])) ?></b> : il n'est proposé à personne d'autre. Sans réponse, il se libère tout seul.</p>
        <?php else: ?><p style="margin:0"><b>Réservation <?= $hs['until'] ? 'expirée depuis le ' . e(hold_until_label($hs['until'])) : 'non active' ?></b> : le créneau peut être proposé à une autre famille. Relancez la famille et prolongez si elle confirme.</p><?php endif ?>
        <?php if (!$hs['unlimited']): ?><form method="post" action="<?= $act ?>" class="row" style="margin-top:6px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $d['id'] ?>">
          <button class="btn small" name="act" value="dem_hold_extend"><?= $hs['active'] ? 'Prolonger de ' . hold_days() . ' j' : 'Réserver à nouveau ' . hold_days() . ' j' ?></button>
          <?php if ($hs['active']): ?><button class="btn small ghost" name="act" value="dem_hold_release" data-confirm="Libérer le créneau de <?= e($d['name']) ?> ? Il pourra être proposé à une autre famille.">Libérer le créneau</button><?php endif ?></form><?php endif ?>
      </div>
    <?php endif ?>
    <?php if (in_array($d['status'], [DEM_PROPOSE, DEM_VERIF], true)):
        $frais = !$isRenew && fee_due($known ?: null) ? frais() : 0;
        $tot = request_amount($d) + $frais; ?>
      <?php $dups = $isRenew ? [] : request_duplicates($d); ?><form method="post" action="<?= $act ?>" enctype="multipart/form-data" class="sect" data-zero-warn<?= $dups ? ' data-dup-warn="' . e('Cet élève a déjà ' . implode(' et ', $dups) . ' pour cette formation. Valider quand même ?') . '"' : '' ?> data-autoamount data-base="<?= e(request_amount($d)) ?>" data-fee="<?= e($frais) ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $d['id'] ?>">
        <h3>Paiement reçu</h3>
        <p class="muted" style="margin:0">Forfait : <?= money(request_amount($d)) ?><?= $frais ? " + frais d'inscription " . money($frais) : '' ?> = <b class="num" style="color:var(--ink)" data-total><?= money($tot) ?></b></p>
        <?php if ($frais): ?><input type="hidden" name="fee_field" value="1"><label class="c" style="margin:6px 0"><input type="checkbox" name="fee" value="1" checked> Demander les frais d'inscription (<?= money($frais) ?>) — décochez si l'élève était déjà inscrit(e) à l'institut avant l'application</label><?php endif ?>
        <div class="form">
          <label class="f">Montant reçu (€)<input name="amount" type="number" step="0.01" min="0" required value="<?= e($d['amount'] ?? $tot) ?>" data-amount-input></label>
          <label class="f">Mode<select name="method"><?= options_html(modes_paiement(), $d['method']) ?></select></label>
          <?php if (!$isRenew): ?><label class="f">Première séance à partir du<input name="start" type="date" value="<?= add_days(today(), 1) ?>"></label>
          <label class="f">Justificatif (facultatif)<input type="file" name="proof" accept="image/*,application/pdf"></label><?php endif ?>
          <?php if (!$d['proof_path']): ?><?= no_proof_fields() ?><?php endif ?>
        </div>
        <p class="muted small" style="margin:0">La validation crée en une fois l'élève, l'inscription, le forfait, la programmation, les séances et le paiement.</p>
        <div class="row"><button class="btn primary" name="act" value="dem_validate"><?= $isRenew ? 'Paiement conforme : renouveler' : "Valider l'inscription" ?></button>
          <?php if ($d['proof_path']): ?><button class="btn danger" name="act" value="dem_refuse" formnovalidate>Justificatif non conforme</button>
          <?php elseif (!$isRenew): ?><button class="btn ghost" name="act" value="dem_back" formnovalidate>Revenir au choix du créneau</button><?php endif ?></div>
      </form>
    <?php endif ?>
    <?php return ob_get_clean();
}

/* ---------------- séances d'essai ---------------- */
/** Une séance d'essai : quand, avec qui, message WhatsApp et boutons. */
/** Fenêtre « Reporter » d'une séance d'essai (administration). */
function trial_report_dialog(array $t): string
{
    ob_start(); ?>
        <dialog id="dlgRep<?= (int) $t['id'] ?>"><form method="post" action="<?= url('admin/essais') ?>" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="trial_report"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
          <h3 class="wide">Reporter l'essai de <?= e($t['name']) ?></h3><p class="wide muted small" style="margin:0">Même enseignante, même essai. Possible même si l'heure est passée (enseignante malade…). La famille est notifiée ; vous envoyez ensuite le message WhatsApp de report.</p>
          <label class="f">Nouvelle date<input type="date" name="date" required min="<?= today() ?>" value="<?= e($t['date']) ?>"></label><label class="f">Heure (Alger)<input type="time" name="time" required step="900" value="<?= hm((int) $t['start_min']) ?>"></label>
          <label class="f wide">Motif<input name="reason" maxlength="250" required value="Enseignante malade"></label>
          <div class="wide row right"><button type="button" class="btn" data-close>Fermer</button><button class="btn primary">Reporter l'essai</button></div></form></dialog>
<?php return ob_get_clean();
}
/** Cartes d'essais : les élèves d'une même séance commune (binôme, groupe) sont réunis dans une seule carte.
 * $expand : la carte montre tous les élèves de la séance, même ceux absents de la liste (fiche d'une demande). */
function trial_cards(array $list, bool $withRequestLink = false, bool $expand = false): string
{
    $sets = [];
    foreach ($list as $t) {
        $k = (int) ($t['joint_of'] ?: $t['id']);
        if (isset($sets[$k])) { if (!$expand) $sets[$k][(int) $t['id']] = $t; continue; }
        $sets[$k] = [];
        if ($expand) foreach (rows('SELECT * FROM trials WHERE (id = ? OR joint_of = ?) AND (status <> ? OR id = ?) ORDER BY id', [$k, $k, ST_ANNULEE, (int) $t['id']]) as $m) $sets[$k][(int) $m['id']] = $m;
        else $sets[$k][(int) $t['id']] = $t;
    }
    $h = '';
    foreach ($sets as $k => $ms) $h .= count($ms) > 1 ? trial_group_card($k, array_values($ms), $withRequestLink) : trial_card(reset($ms), $withRequestLink);
    return $h;
}
/** Une séance d'essai commune : en-tête commun (date, enseignante, reporter, déplacer), puis une ligne par élève. */
function trial_group_card(int $mainId, array $ms, bool $withRequestLink): string
{
    $main = row('SELECT * FROM trials WHERE id = ?', [$mainId]) ?: $ms[0];
    $canRep = (bool) array_filter($ms, fn($m) => in_array($m['status'], [ST_PREVUE, TR_ABSENT, ST_ANNULEE], true));
    $canMove = $main['status'] === ST_PREVUE;
    ob_start(); ?>
    <div class="trial trial-group" id="essg<?= $mainId ?>">
      <div class="row" style="justify-content:space-between;align-items:flex-start"><div>
        <b>Essai en <?= count($ms) > 2 ? 'groupe' : 'binôme' ?></b> <span class="muted">· <?= e($main['course_label']) ?></span>
        <br><span class="num"><?= fdl($main['date']) ?> à <?= hm((int) $main['start_min']) ?></span> <span class="muted">· <?= e(teacher_name((int) $main['teacher_id'])) ?> · <?= (int) $main['minutes'] ?> min</span></div>
        <div class="row" style="gap:6px"><span class="pill p-info"><?= count($ms) ?> élèves</span></div></div>
      <?php if ($canRep || $canMove): ?><div class="row" style="margin-top:8px;gap:6px">
        <?php if ($canRep): ?><button type="button" class="btn small" data-open="dlgRep<?= $mainId ?>">Reporter le <?= count($ms) > 2 ? 'groupe' : 'binôme' ?></button><?php endif ?>
        <?php if ($canMove): ?><button type="button" class="btn small" data-open="dlgMove<?= $mainId ?>">Déplacer</button><?php endif ?></div>
        <?= $canRep ? trial_report_dialog($main) : '' ?><?= $canMove ? trial_move_dialog($main) : '' ?><?php endif ?>
      <div class="trial-members"><?php foreach ($ms as $m) echo trial_card($m, $withRequestLink, true) ?></div>
    </div>
    <?php return ob_get_clean();
}
function trial_card(array $t, bool $withRequestLink = false, bool $inGroup = false): string
{
    $off = (int) $t['offset_min'];
    $past = has_started($t['date'], (int) $t['start_min']);
    ob_start(); ?>
    <?php [$teacherNote, $sysNote] = trial_note_split((string) $t['notes']); $tp = trial_partners($t); ?>
    <div class="trial<?= $inGroup ? ' member' : '' ?>" id="ess<?= (int) $t['id'] ?>">
      <div class="row" style="justify-content:space-between;align-items:flex-start"><div>
        <b><?= e($t['name']) ?></b><?php if (!$inGroup || (int) $t['course_id'] !== (int) val('SELECT course_id FROM trials WHERE id = ?', [(int) ($t['joint_of'] ?: $t['id'])])): ?> <span class="muted">· <?= e($t['course_label']) ?></span><?php endif ?>
        <?php if (!$inGroup): ?><br><span class="num"><?= fdl($t['date']) ?> à <?= hm((int) $t['start_min']) ?></span> <span class="muted">· <?= e(teacher_name((int) $t['teacher_id'])) ?> · <?= (int) $t['minutes'] ?> min</span>
<?php endif ?>
        <?php if ($tp && !$inGroup): ?><br><span class="small">En binôme avec <?= e(implode(', ', array_map(fn($x) => first_name(['name' => $x['name']]), $tp))) ?></span><?php endif ?>
        <?php if ($withRequestLink && $t['request_id']): ?><br><a class="small" href="<?= url('admin/demandes', ['id' => $t['request_id']]) ?>">voir la demande</a><?php endif ?></div>
        <div class="row" style="gap:6px"><?= pill($t['status']) ?><span class="pill <?= (int) $t['paid'] ? 'p-warn' : 'p-ok' ?>"><?= (int) $t['paid'] ? 'payant' : 'offert' ?></span></div></div>
      <?php if ($teacherNote !== ''): ?><p class="small" style="margin:6px 0 0"><span class="muted">Retour de l'enseignante :</span> <?= nl2br(e($teacherNote)) ?></p><?php endif ?>
      <?php $more = []; // actions rares, rangées dans « Plus »
      if ($t['status'] === ST_PREVUE) {
          $more[] = '<button type="button" class="btn small ghost" data-open="dlgCourse' . (int) $t['id'] . '">Changer de formation</button>';
          $more[] = '<form method="post" action="' . url('admin/essais') . '">' . csrf_field() . '<input type="hidden" name="act" value="trial_paid"><input type="hidden" name="id" value="' . (int) $t['id'] . '"><input type="hidden" name="paid" value="' . ((int) $t['paid'] ? '0' : '1') . '"><button class="btn small ghost">' . ((int) $t['paid'] ? 'Rendre cet essai offert' : 'Rendre cet essai payant') . '</button></form>';
          $more[] = '<form method="post" action="' . url('admin/essais') . '">' . csrf_field() . '<input type="hidden" name="act" value="trial_status"><input type="hidden" name="id" value="' . (int) $t['id'] . '"><button class="btn small ghost danger" name="status" value="' . ST_ANNULEE . '" data-confirm="Annuler la séance d\'essai de ' . e($t['name']) . ' ?">Annuler l\'essai</button></form>';
      }
      if (in_array($t['status'], [ST_FAITE, TR_ABSENT], true))
          $more[] = '<form method="post" action="' . url('admin/essais') . '">' . csrf_field() . '<input type="hidden" name="act" value="trial_paid"><input type="hidden" name="id" value="' . (int) $t['id'] . '"><input type="hidden" name="paid" value="' . ((int) $t['paid'] ? '0' : '1') . '"><button class="btn small ghost" data-confirm="' . e(((int) $t['paid'] ? 'Rendre cet essai offert' : 'Rendre cet essai payant') . ' après son pointage ? La paie de ' . teacher_name((int) $t['teacher_id']) . ' pour ' . month_label(substr($t['date'], 0, 7)) . ((int) $t['paid'] ? ' ne comptera plus cet essai.' : ' comptera cet essai au tarif du cours.')) . '">' . ((int) $t['paid'] ? 'Rendre cet essai offert' : 'Rendre cet essai payant') . '</button></form>';
      if (!in_array($t['status'], [ST_PREVUE, ST_FAITE], true))
          $more[] = '<form method="post" action="' . url('admin/essais') . '">' . csrf_field() . '<input type="hidden" name="id" value="' . (int) $t['id'] . '"><button class="btn small ghost danger" name="act" value="trial_delete" data-confirm="Supprimer cette séance d\'essai ?">Supprimer</button></form>';
      if (in_array($t['status'], [ST_FAITE, TR_ABSENT], true))
          $more[] = '<form method="post" action="' . url('admin/essais') . '">' . csrf_field() . '<input type="hidden" name="act" value="trial_unmark"><input type="hidden" name="id" value="' . (int) $t['id'] . '"><button class="btn small ghost" data-confirm="Annuler le pointage de l\'essai de ' . e($t['name']) . ' (' . fd($t['date']) . ') ? Il redeviendra « Prévu ».">Annuler le pointage</button></form>'; ?>
      <div class="row" style="margin-top:8px;gap:6px">
        <?php if ($t['status'] === ST_PREVUE): ?>
          <form method="post" action="<?= url('admin/essais') ?>" class="row" style="gap:6px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><input type="hidden" name="act" value="trial_status">
            <?php if ($past): ?><button class="btn small primary" name="status" value="<?= ST_FAITE ?>">Faite</button><button class="btn small" name="status" value="<?= e(TR_ABSENT) ?>">Élève absent</button><?php endif ?></form>
          <?php if (!$inGroup): ?><button type="button" class="btn small" data-open="dlgRep<?= (int) $t['id'] ?>">Reporter</button>
          <button type="button" class="btn small" data-open="dlgMove<?= (int) $t['id'] ?>">Déplacer</button><?php endif ?>
        <?php elseif (!$inGroup && in_array($t['status'], [TR_ABSENT, ST_ANNULEE], true)): ?>
          <button type="button" class="btn small" data-open="dlgRep<?= (int) $t['id'] ?>">Reporter à une nouvelle date</button>
        <?php endif ?>
        <?php if ($more): ?><details class="more-menu"><summary class="btn small ghost">Plus ▾</summary><div class="more-list"><?= implode('', $more) ?></div></details><?php endif ?>
      </div>
      <?php if (!$inGroup && in_array($t['status'], [TR_ABSENT, ST_ANNULEE], true)) echo trial_report_dialog($t); ?>
      <?php if ($t['status'] === ST_PREVUE): ?><?= copy_box('msgEss' . $t['id'], msg_trial($t), $t['phone'], ['rid' => (int) $t['request_id'], 'kind' => 'essai']) ?><?php endif ?>
      <?php if (in_array($t['status'], [ST_FAITE, TR_ABSENT], true) && str_contains((string) $t['notes'], 'Tarif changé en « ')): ?><p class="small muted" style="margin:6px 0 0">Tarif changé après le pointage : prévenez la famille.</p><?= copy_box('msgTar' . $t['id'], msg_trial_tarif($t), $t['phone']) ?><?php endif ?>
      <?php $hist = array_filter([$t['code'] . ($tp ? ' · binôme : ' . implode(', ', array_map(fn($x) => $x['name'] . ' (' . $x['code'] . ')', $tp)) : ''),
          $off ? 'Heure chez l\'élève : ' . hm((int) $t['start_min'] + $off) : '',
          !empty($t['rescheduled_at']) ? 'Reportée le ' . fdt($t['rescheduled_at']) . ' : ' . $t['reschedule_reason'] : '',
          $sysNote, !empty($t['marked_at']) ? 'Pointée le ' . fdt($t['marked_at']) . ($t['marked_by'] ? ' ' . marked_by_label($t['marked_by']) : '') : '']); ?>
      <details class="fold"><summary>Historique</summary><p class="small muted" style="margin:0;white-space:pre-line"><?= e(implode("\n", $hist)) ?></p></details>
      <?php if ($t['status'] === ST_PREVUE): ?>
        <?php $others = trial_other_requests($t); ?>
        <dialog id="dlgCourse<?= (int) $t['id'] ?>"><form method="post" action="<?= url('admin/essais') ?>"><?= csrf_field() ?><input type="hidden" name="act" value="trial_course"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
          <h3>Changer la formation de l'essai de <?= e($t['name']) ?></h3>
          <p class="muted small">Aujourd'hui : <?= e($t['course_label']) ?>. Même date, même heure, même enseignante ; l'essai garde son tarif (<?= (int) $t['paid'] ? 'payant' : 'offert' ?>).</p>
          <div class="form"><label class="f wide">Nouvelle formation<select name="target" required><option value="">—</option>
            <?php if ($others): ?><optgroup label="Autres demandes de <?= e($t['name']) ?>"><?php foreach ($others as $o): ?><option value="r:<?= (int) $o['id'] ?>"><?= e($o['course_label'] . ' (' . $o['code'] . ')') ?></option><?php endforeach ?></optgroup><?php endif ?>
            <?php foreach (courses_by_subject() as $sid => $cs): ?><optgroup label="<?= e(subjects()[$sid]['name'] ?? '') ?>"><?php foreach ($cs as $c): if ((int) $c['id'] === (int) $t['course_id']) continue; ?><option value="c:<?= $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach ?></optgroup><?php endforeach ?>
          </select></label></div>
          <div class="row right"><button type="button" class="btn" data-close>Fermer</button><button class="btn primary">Changer de formation</button></div></form></dialog>
        <?php if (!$inGroup): ?><?= trial_report_dialog($t) ?><?= trial_move_dialog($t) ?><?php endif ?>
      <?php endif ?>
    </div>
    <?php return ob_get_clean();
}
/** Fenêtre « Déplacer » d'une séance d'essai (les élèves d'un binôme suivent). */
function trial_move_dialog(array $t): string
{
    ob_start(); ?>
        <dialog id="dlgMove<?= (int) $t['id'] ?>"><form method="post" action="<?= url('admin/essais') ?>"><?= csrf_field() ?><input type="hidden" name="act" value="trial_save"><input type="hidden" name="trial_id" value="<?= (int) $t['id'] ?>"><input type="hidden" name="request_id" value="<?= (int) $t['request_id'] ?>">
          <h3>Déplacer la séance d'essai de <?= e($t['name']) ?></h3>
          <div class="form"><label class="f">Enseignante<select name="teacher_id"><?php foreach (teachers_full(true) as $tt): ?><option value="<?= $tt['id'] ?>" <?= (int) $tt['id'] === (int) $t['teacher_id'] ? 'selected' : '' ?>><?= e($tt['name']) ?></option><?php endforeach ?></select></label>
            <label class="f">Date<input type="date" name="date" required min="<?= today() ?>" value="<?= e($t['date']) ?>"></label>
            <label class="f">Heure (Alger)<input type="time" name="time" required step="900" value="<?= hm((int) $t['start_min']) ?>"></label></div>
          <div class="row right"><button type="button" class="btn" data-close>Fermer</button><button class="btn primary">Déplacer</button></div></form></dialog>
    <?php return ob_get_clean();
}
/** Formulaire « Programmer une séance d'essai » : dates suggérées (demande) ou choix libre. */
function trial_form(?array $r = null, array $precheck = []): string
{
    $sug = $r ? trial_suggestions($r) : [];
    $teachers = teachers_full(true);
    ob_start(); ?>
    <form method="post" action="<?= url('admin/essais') ?>" class="form trial-form"><?= csrf_field() ?><input type="hidden" name="act" value="trial_save"><?php if ($r): ?><input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>"><?php endif ?>
      <?php if (!$r): ?>
        <label class="f">Prénom et nom de l'élève<input name="name" required maxlength="120"></label>
        <label class="f">WhatsApp (avec indicatif)<input name="phone" required inputmode="tel" placeholder="+33 6 12 34 56 78"></label>
        <label class="f">Formation<select name="course_id" required><option value="">—</option><?php foreach (courses_by_subject() as $sid => $cs): ?><optgroup label="<?= e(subjects()[$sid]['name'] ?? '') ?>"><?php foreach ($cs as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach ?></optgroup><?php endforeach ?></select></label>
      <?php endif ?>
      <?php if ($sug): ?>
        <label class="f wide">Date proposée <span class="muted small">(d'après les créneaux proposés, enseignante libre)</span><select name="pick" data-trial-pick>
          <?php foreach ($sug as $x): ?><option value="<?= $x['tid'] . '|' . $x['date'] . '|' . $x['debut'] ?>"><?= e(fdl($x['date']) . ' à ' . hm($x['debut']) . ' (Alger)' . ((int) $r['offset_min'] ? ' · ' . hm($x['debut'] + (int) $r['offset_min']) . " chez l'élève" : '') . ' — ' . $x['nom']) ?></option><?php endforeach ?>
          <option value="autre">Autre date, heure ou enseignante…</option></select></label>
      <?php else: ?><input type="hidden" name="pick" value="autre"><?php endif ?>
      <div class="wide form" data-trial-manual <?= $sug ? 'hidden' : '' ?> style="margin:0">
        <label class="f">Enseignante<select name="teacher_id"><option value="">—</option><?php foreach ($teachers as $t): ?><option value="<?= $t['id'] ?>" <?= $r && in_array((int) $r['course_id'], $t['course_ids'], true) ? '' : 'data-other' ?>><?= e($t['name']) ?></option><?php endforeach ?></select></label>
        <label class="f">Date<input type="date" name="date" min="<?= today() ?>" value="<?= add_days(today(), 1) ?>"></label>
        <label class="f">Heure (Alger)<input type="time" name="time" step="900" value="18:00"></label>
      </div>
      <?php $pc = $r ? trial_partner_candidates($r) : [];
      if ($pc): $fam = family_phones((string) $r['phone']); usort($pc, fn($a, $b) => (int) !in_array($a['phone'], $fam, true) <=> (int) !in_array($b['phone'], $fam, true)); ?>
        <fieldset class="f wide" style="border:1px solid var(--line);border-radius:10px;padding:8px 12px"><legend class="small">Élèves de la même séance d'essai <span class="muted">(binôme ou groupe : cochez-les tous maintenant, une seule séance payée une fois à l'enseignante)</span></legend>
          <?php foreach ($pc as $x): $same = in_array($x['phone'], $fam, true); ?><label class="small" style="display:block"><input type="checkbox" name="partner_request_ids[]" value="<?= (int) $x['id'] ?>" <?= in_array((int) $x['id'], $precheck, true) ? 'checked' : '' ?>> <?= e($x['name']) ?> · <?= e($x['code']) ?> <?= $same ? '<span class="pill p-info">même famille</span>' : '<span class="muted">autre famille</span>' ?></label><?php endforeach ?>
        </fieldset>
      <?php endif ?>
      <div class="wide"><button class="btn primary">Programmer la séance d'essai (<?= trial_minutes() ?> min)</button></div>
    </form>
    <?php return ob_get_clean();
}
function admin_view_essais(): string
{
    $up = rows('SELECT * FROM trials WHERE status = ? ORDER BY date, start_min', [ST_PREVUE]);
    $hm = (string) get('m', substr(today(), 0, 7));
    $hmonths = array_unique(array_merge([substr(today(), 0, 7)], array_column(rows('SELECT DISTINCT substr(date,1,7) m FROM trials WHERE status <> ? ORDER BY m DESC LIMIT 24', [ST_PREVUE]), 'm')));
    rsort($hmonths);
    $past = $hm === 'tous' ? rows('SELECT * FROM trials WHERE status <> ? ORDER BY date DESC, start_min DESC', [ST_PREVUE]) : rows('SELECT * FROM trials WHERE status <> ? AND date LIKE ? ORDER BY date DESC, start_min DESC', [ST_PREVUE, "$hm-%"]);
    $asked = rows('SELECT * FROM requests WHERE trial = 1 AND status IN (?, ?) AND NOT EXISTS (SELECT 1 FROM trials t WHERE t.request_id = requests.id) ORDER BY received_at', [DEM_NOUVELLE, DEM_ATTENTE]);
    ob_start(); ?>
    <?= head_block("Séances d'essai", 'Une séance courte (' . trial_minutes() . " min) avant de s'engager. L'enseignante la pointe dans son espace ; elle est payée si elle est faite ou si l'élève ne s'est pas connecté. Heure d'Alger.") ?>
    <?php if ($asked): ?><div class="panel"><h3>Demandes qui attendent leur essai <span class="pill p-info"><?= count($asked) ?></span></h3><div class="tbl-wrap"><table><tbody>
      <?php foreach ($asked as $r): $ti = request_trial_info($r); ?><tr><td class="mono small"><?= e($r['code']) ?></td><td><b><?= e($r['name']) ?></b> <?= $ti['paid'] ? '<span class="pill p-warn" title="' . e((string) $ti['why']) . '">payant</span>' : '' ?><br><span class="muted small"><?= e($r['course_label']) ?></span></td><td><?= pill($r['status']) ?></td><td class="r"><a class="btn small primary" href="<?= url('admin/demandes', ['id' => $r['id']]) ?>#essai">Programmer l'essai</a></td></tr><?php endforeach ?>
    </tbody></table></div></div><?php endif ?>
    <div class="panel"><h3>Prévues <?= $up ? '<span class="pill p-info">' . count($up) . '</span>' : '' ?></h3>
      <?= $up ? trial_cards($up, true) : '<p class="muted" style="margin:0">Aucune séance d\'essai prévue.</p>' ?></div>
    <div class="panel"><h3>Programmer une séance d'essai sans demande</h3><p class="muted small" style="margin:0 0 8px">Pour un essai convenu par WhatsApp ou par téléphone. Pour un essai lié à une demande, ouvrez la demande.</p><?= trial_form() ?></div>
    <div class="panel"><div class="row" style="justify-content:space-between"><h3>Historique <span class="pill p-mute"><?= count($past) ?></span></h3>
      <form method="get" class="row"><input type="hidden" name="p" value="admin/essais"><select name="m" data-autosubmit aria-label="Mois"><option value="tous" <?= $hm === 'tous' ? 'selected' : '' ?>>Tous les mois</option><?php foreach ($hmonths as $mm): ?><option value="<?= $mm ?>" <?= $mm === $hm ? 'selected' : '' ?>><?= month_label($mm) ?></option><?php endforeach ?></select></form></div>
      <?php [$pastP, $nPast, $pgE, $pagesE] = page_slice($past); ?><?= $past ? trial_cards($pastP, true) . pager($nPast, $pgE, $pagesE, 'admin/essais', ['m' => $hm], 'essais') : '<p class="muted" style="margin:0">Aucun essai pointé ce mois-ci.</p>' ?></div>
    <?php return ob_get_clean();
}

/* ---------------- planning ---------------- */
function admin_view_planning(): string
{
    $w = monday(get('w', today()));
    $ens = (int) get('ens', 0);
    $view = get('v', 'liste') === 'cal' ? 'cal' : 'liste';
    $days = array_map(fn($i) => add_days($w, $i), range(0, 6));
    $sql = 'SELECT s.*, st.name, t.name tn, su.name sub, e.group_id, g.code gcode FROM sessions s JOIN students st ON st.id = s.student_id JOIN teachers t ON t.id = s.teacher_id JOIN subjects su ON su.id = s.subject_id
        JOIN enrollments e ON e.id = s.enrollment_id LEFT JOIN class_groups g ON g.id = e.group_id WHERE s.date BETWEEN ? AND ?' . ($ens ? ' AND s.teacher_id = ?' : '') . ' ORDER BY s.date, s.start_min, st.name';
    // Les élèves d'un groupe au même moment forment une seule séance à l'écran.
    $se = [];
    foreach (rows($sql, $ens ? [$w, $days[6], $ens] : [$w, $days[6]]) as $r) {
        $k = $r['group_id'] && !in_array($r['status'], ST_REMPLACEES, true) ? 'g' . $r['group_id'] . '|' . $r['date'] . '|' . $r['start_min'] : 's' . $r['id'];
        if (isset($se[$k])) { $se[$k]['names'][] = $r['name']; if ($r['status'] === ST_PREVUE) $se[$k]['status'] = ST_PREVUE; continue; }
        $r['names'] = [$r['name']];
        $se[$k] = $r;
    }
    $np = rows("SELECT s.*, p.hours, p.start_date, st.name, c.name cn, t.name tn FROM schedules s JOIN packages p ON p.id = s.package_id JOIN enrollments e ON e.id = s.enrollment_id
        JOIN students st ON st.id = e.student_id JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = s.teacher_id
        WHERE e.status = 'Active' AND NOT EXISTS (SELECT 1 FROM sessions x WHERE x.package_id = s.package_id)" . ($ens ? ' AND s.teacher_id = ' . $ens : ''));
    $late = rows('SELECT s.*, st.name, t.name tn FROM sessions s JOIN students st ON st.id = s.student_id JOIN teachers t ON t.id = s.teacher_id WHERE s.status = ? AND s.date < ?' . ($ens ? ' AND s.teacher_id = ' . $ens : '') . ' ORDER BY s.date LIMIT 50', [ST_PREVUE, today()]);
    $teachers = rows('SELECT id, name FROM teachers ORDER BY name');
    $trials = rows('SELECT tr.*, t.name tn FROM trials tr JOIN teachers t ON t.id = tr.teacher_id WHERE tr.date BETWEEN ? AND ? AND tr.status <> ?' . ($ens ? ' AND tr.teacher_id = ?' : '') . ' ORDER BY tr.start_min', $ens ? [$w, $days[6], ST_ANNULEE, $ens] : [$w, $days[6], ST_ANNULEE]);
    ob_start(); ?>
    <?= head_block('Planning', "Les séances sont générées depuis chaque programmation jusqu'à épuisement des heures du forfait. Heure d'Alger.") ?>
    <form class="row" method="get"><input type="hidden" name="p" value="admin/planning"><input type="hidden" name="w" value="<?= $w ?>">
      <select name="ens" data-autosubmit aria-label="Enseignant"><option value="0">Tous les enseignants</option><?php foreach ($teachers as $t): ?><option value="<?= $t['id'] ?>" <?= $ens == $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach ?></select>
      <input type="hidden" name="v" value="<?= $view ?>">
      <a class="btn" href="<?= url('admin/planning', ['w' => add_days($w, -7), 'ens' => $ens, 'v' => $view]) ?>" aria-label="Semaine précédente">‹</a>
      <b class="num"><?= fd($w) ?> – <?= fd($days[6]) ?></b>
      <a class="btn" href="<?= url('admin/planning', ['w' => add_days($w, 7), 'ens' => $ens, 'v' => $view]) ?>" aria-label="Semaine suivante">›</a>
      <a class="btn small" href="<?= url('admin/planning', ['ens' => $ens, 'v' => $view]) ?>">Cette semaine</a>
      <span class="view-switch"><a href="<?= url('admin/planning', ['w' => $w, 'ens' => $ens]) ?>" aria-current="<?= $view === 'liste' ? 'true' : 'false' ?>">Liste</a><a href="<?= url('admin/planning', ['w' => $w, 'ens' => $ens, 'v' => 'cal']) ?>" aria-current="<?= $view === 'cal' ? 'true' : 'false' ?>">Calendrier</a></span></form>
    <?php if ($np): ?><div class="panel"><h3>Programmations sans séances</h3><div class="tbl-wrap"><table><tbody>
      <?php foreach ($np as $s): ?><tr><td class="mono"><?= e($s['code']) ?></td><td><?= e($s['name']) ?> · <?= e($s['cn']) ?></td><td><?= e($s['tn']) ?></td><td class="num"><?= e(slots_text(json_decode($s['slots'], true) ?: [])) ?></td><td>dès le <?= fd($s['start_date']) ?></td>
        <td class="r"><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="sched_generate"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button class="btn primary small">Générer <?= (int) round($s['hours'] * 60 / max(1, $s['minutes'])) ?> séances</button></form></td></tr><?php endforeach ?>
    </tbody></table></div></div><?php endif ?>
    <?php if ($late): ?><div class="panel"><h3>Séances passées non pointées <span class="pill p-bad"><?= count($late) ?></span></h3><p class="muted small" style="margin:0 0 8px">Les enseignants les pointent depuis leur espace ; vous pouvez aussi le faire ici.</p><div class="tbl-wrap"><table><tbody>
      <?php foreach ($late as $s): ?><tr><td><?= fd($s['date']) ?> <?= hm((int) $s['start_min']) ?></td><td><?= e($s['name']) ?></td><td><?= e($s['tn']) ?></td><td class="r"><form method="post" class="row right"><?= csrf_field() ?><input type="hidden" name="act" value="sess_status"><input type="hidden" name="id" value="<?= $s['id'] ?>"><a class="btn small primary" href="<?= url('admin/seance', ['id' => $s['id']]) ?>#rapport">Faite…</a><button class="btn small" name="status" value="<?= e(ST_JUSTIF) ?>">Absence justifiée</button><button class="btn small" name="status" value="<?= e(ST_ABSENT) ?>">Absence non justifiée</button><a class="btn small ghost" href="<?= url('admin/seance', ['id' => $s['id']]) ?>">Autre…</a></form></td></tr><?php endforeach ?>
    </tbody></table></div></div><?php endif ?>
    <?php if ($view === 'cal'): ?>
      <?php if (!$ens): ?><div class="panel"><p style="margin:0">Choisissez une enseignante dans la liste ci-dessus pour voir sa semaine en calendrier.</p></div>
      <?php else: ?><?= week_calendar_html($ens, $w, true) ?><?php endif ?>
    <?php return ob_get_clean(); endif ?>
    <div class="week"><?php foreach ($days as $i => $dd): $ds = array_filter($se, fn($s) => $s['date'] === $dd); ?>
      <div class="day <?= $dd === today() ? 'today' : '' ?>"><h4><span><?= J3[$i] ?> <?= (int) substr($dd, 8) ?></span><span class="muted"><?= count(array_filter($ds, fn($s) => !in_array($s['status'], ST_REMPLACEES, true))) ?: '' ?></span></h4>
        <?php foreach (array_filter($trials, fn($t) => $t['date'] === $dd) as $t): ?><a class="chip trial-chip <?= chip_class($t['status']) ?> <?= $t['status'] === ST_PREVUE && $t['date'] < today() ? 'late' : '' ?>" href="<?= url('admin/essais') ?>#ess<?= $t['id'] ?>"><b><?= hm((int) $t['start_min']) ?>–<?= hm((int) $t['start_min'] + (int) $t['minutes']) ?></b><span class="pill p-warn">Essai</span><br><?= e($t['name']) ?><br><span class="muted"><?= e($t['course_label']) ?> · <?= e(explode(' ', $t['tn'])[0]) ?></span></a><?php endforeach ?>
        <?php foreach ($ds as $s): ?><a class="chip <?= chip_class($s['status']) ?> <?= $s['status'] === ST_PREVUE && $s['date'] < today() ? 'late' : '' ?>" href="<?= url('admin/seance', ['id' => $s['id']]) ?>"><b><?= hm((int) $s['start_min']) ?>–<?= hm((int) $s['start_min'] + (int) $s['minutes']) ?></b><?= count($s['names']) > 1 || $s['group_id'] ? '<span class="pill p-mute">' . e($s['gcode'] ?? 'Groupe') . ' · ' . count($s['names']) . '</span><br>' . e(implode(', ', $s['names'])) : e($s['name']) ?><br><span class="muted"><?= e($s['sub']) ?> · <?= e(explode(' ', $s['tn'])[0]) ?></span></a><?php endforeach ?>
        <?php if (!$ds && !array_filter($trials, fn($t) => $t['date'] === $dd)): ?><span class="muted small">—</span><?php endif ?></div>
    <?php endforeach ?></div>
    <p class="muted small" style="margin:0">Cliquez sur une séance pour la pointer, la reporter ou l'annuler. Rouge : séance passée non pointée. « Essai » : séance d'essai.</p>
    <?php return ob_get_clean();
}

/** Séances pointées : qui a pointé quoi, quand, avec quelle durée, et si le rapport est rempli ou a été modifié. */
function admin_view_pointees(): string
{
    $m = get('m', substr(today(), 0, 7));
    $ens = (int) get('ens', 0);
    $st = (string) get('st', '');
    $by = (string) get('by', '');
    $kind = (string) get('k', 'tous');
    if (!in_array($kind, ['cours', 'essais', 'tous'], true)) $kind = 'tous';
    $months = array_unique(array_merge([substr(today(), 0, 7)], array_column(rows('SELECT DISTINCT substr(date,1,7) m FROM sessions WHERE status IN (?, ?, ?) ORDER BY m DESC LIMIT 18', [ST_FAITE, ST_ABSENT, ST_JUSTIF]), 'm')));
    rsort($months);
    $teachers = rows('SELECT id, name FROM teachers ORDER BY name');
    $w = 's.status IN (?, ?, ?) AND s.date LIKE ?'; $args = [ST_FAITE, ST_ABSENT, ST_JUSTIF, "$m-%"];
    if ($ens) { $w .= ' AND s.teacher_id = ?'; $args[] = $ens; }
    if (in_array($st, [ST_FAITE, ST_ABSENT, ST_JUSTIF], true)) { $w .= ' AND s.status = ?'; $args[] = $st; }
    if ($st === 'manquant') $w .= " AND s.status = 'Faite' AND (s.report_content IS NULL OR s.report_content = '')";
    if ($by === 'enseignante') $w .= " AND s.marked_by = 'enseignante'";
    if ($by === 'administration') $w .= " AND s.marked_by = 'administration'";
    if ($by === 'autre') $w .= " AND (s.marked_by IS NULL OR s.marked_by NOT IN ('enseignante', 'administration'))";
    $rs = rows("SELECT s.*, st.name, t.name tn, g.code gcode, e.group_id gid, (SELECT COUNT(*) FROM session_report_history h WHERE h.session_id = s.id) hist
        FROM sessions s JOIN students st ON st.id = s.student_id JOIN teachers t ON t.id = s.teacher_id JOIN enrollments e ON e.id = s.enrollment_id LEFT JOIN class_groups g ON g.id = e.group_id
        WHERE $w ORDER BY s.date DESC, s.start_min DESC, t.name, st.name", $args);
    if ($kind === 'essais') $rs = [];
    $trs = [];
    if ($kind !== 'cours' && !in_array($st, [ST_JUSTIF, 'manquant'], true)) {
        $tw = 'tr.status IN (?, ?) AND tr.date LIKE ?'; $ta = [ST_FAITE, TR_ABSENT, "$m-%"];
        if ($ens) { $tw .= ' AND tr.teacher_id = ?'; $ta[] = $ens; }
        if ($st === ST_FAITE) { $tw .= ' AND tr.status = ?'; $ta[] = ST_FAITE; }
        if ($st === ST_ABSENT) { $tw .= ' AND tr.status = ?'; $ta[] = TR_ABSENT; }
        if ($by === 'enseignante') $tw .= " AND tr.marked_by = 'enseignante'";
        if ($by === 'administration') $tw .= " AND tr.marked_by = 'administration'";
        if ($by === 'autre') $tw .= " AND (tr.marked_by IS NULL OR tr.marked_by NOT IN ('enseignante', 'administration'))";
        $trs = rows("SELECT tr.*, t.name tn FROM trials tr JOIN teachers t ON t.id = tr.teacher_id WHERE $tw ORDER BY tr.date DESC, tr.start_min DESC LIMIT 300", $ta);
    }
    $nF = count(array_filter($rs, fn($x) => $x['status'] === ST_FAITE));
    $nMiss = count(array_filter($rs, fn($x) => $x['status'] === ST_FAITE && !trim((string) $x['report_content'])));
    $nEd = count(array_filter($rs, fn($x) => (int) $x['hist'] > 0));
    ob_start(); ?>
    <?= head_block('Séances pointées', "Les séances déjà pointées (faites ou absences) : par qui, quand, et l'état du rapport. Une séance de binôme ou de groupe tient sur une ligne : chaque élève avec son statut, le rapport du groupe une seule fois.") ?>
    <?php $nAno = count(pointage_anomalies()); if ($nAno): ?><p class="flash bad"><b><?= $nAno ?></b> séance(s) pointée(s) portent une date postérieure à leur pointage (déplacées après coup). <a href="<?= url('admin/parametres', ['t' => 'controle']) ?>">Ouvrir le contrôle du pointage</a></p><?php endif ?>
    <form class="row" method="get"><input type="hidden" name="p" value="admin/pointees">
      <select name="m" data-autosubmit aria-label="Mois"><?php foreach ($months as $mm): ?><option value="<?= $mm ?>" <?= $mm === $m ? 'selected' : '' ?>><?= month_label($mm) ?></option><?php endforeach ?></select>
      <select name="k" data-autosubmit aria-label="Type de séance"><?= options_html(['tous' => 'Cours et essais', 'cours' => 'Cours seulement', 'essais' => "Essais seulement"], $kind) ?></select>
      <select name="ens" data-autosubmit aria-label="Enseignante"><option value="0">Toutes les enseignantes</option><?php foreach ($teachers as $t): ?><option value="<?= $t['id'] ?>" <?= $ens == $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach ?></select>
      <select name="st" data-autosubmit aria-label="Statut"><?= options_html(['' => 'Tous les statuts', ST_FAITE => 'Faites', ST_ABSENT => 'Absences non justifiées', ST_JUSTIF => 'Absences justifiées', 'manquant' => 'Rapport manquant'], $st) ?></select>
      <select name="by" data-autosubmit aria-label="Pointée par"><?= options_html(['' => 'Pointées par tous', 'enseignante' => "Pointées par l'enseignante", 'administration' => "Pointées par l'administration", 'autre' => 'Famille, automatique ou auteur non enregistré'], $by) ?></select></form>
    <p class="small" style="margin:0"><b><?= count($rs) ?></b> séance(s)<?= $trs ? ' + <b>' . count($trs) . "</b> essai(s)" : '' ?> · <b><?= $nF ?></b> faite(s)<?= $nMiss ? ' · <span class="pill p-warn">' . $nMiss . ' rapport(s) manquant(s)</span>' : '' ?><?= $nEd ? ' · <span class="pill p-info">' . $nEd . ' rapport(s) modifié(s) après coup</span>' : '' ?></p>
    <div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Séance</th><th>Élève</th><th>Enseignante</th><th>Statut</th><th>Durée</th><th>Pointée</th><th>Rapport</th><th></th></tr></thead><tbody>
    <?php
    $unmarkS = fn($x) => '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="act" value="sess_unmark"><input type="hidden" name="id" value="' . $x['id'] . '"><button class="btn small ghost" data-confirm="Annuler le pointage de ' . e($x['name']) . ' (' . fd($x['date']) . ') ?">Annuler le pointage</button></form>';
    $unmarkT = fn($x) => '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="act" value="trial_unmark"><input type="hidden" name="id" value="' . $x['id'] . '"><input type="hidden" name="back" value="pointees"><input type="hidden" name="m" value="' . e($m) . '"><button class="btn small ghost" data-confirm="Annuler le pointage de l\'essai de ' . e($x['name']) . ' (' . fd($x['date']) . ') ?">Annuler le pointage</button></form>';
    // une séance de groupe (ou un essai commun) = une ligne
    $rows = [];
    foreach ($rs as $x) { $k = $x['gid'] ? 'g' . $x['gid'] . '|' . $x['date'] . '|' . $x['start_min'] . '|' . $x['teacher_id'] : 's' . $x['id']; $rows[$k][] = $x; }
    foreach ($trs as $x) { $rows['t' . ($x['joint_of'] ?: $x['id'])][] = $x + ['_trial' => 1]; }
    uksort($rows, fn($a, $b) => [$rows[$b][0]['date'], (int) $rows[$b][0]['start_min']] <=> [$rows[$a][0]['date'], (int) $rows[$a][0]['start_min']]);
    [$rows, $nRows, $pgR, $pagesR] = page_slice($rows);
    foreach ($rows as $grp): $x = $grp[0]; $isT = !empty($x['_trial']); $multi = count($grp) > 1; ?><tr>
      <td class="num"><a href="<?= $isT ? url('admin/essais', ['m' => substr($x['date'], 0, 7)]) . '#ess' . $x['id'] : url('admin/seance', ['id' => $x['id']]) ?>"><?= fd($x['date']) ?> <?= hm((int) $x['start_min']) ?></a></td>
      <?php if (!$multi): ?>
      <td><?= e($x['name']) ?><?= $isT ? '<br><span class="pill p-info">Séance d\'essai</span>' : ($x['gcode'] ? '<br><span class="pill p-mute">' . e($x['gcode']) . '</span>' : '') ?></td>
      <td><?= e($x['tn']) ?></td><td><?= pill($x['status']) ?><?= $isT ? '' : report_link_note($x, 'admin/seance') ?></td><td class="num"><?= $isT ? (int) $x['minutes'] . ' min' : session_duration_label($x) ?></td>
      <td class="small"><?= $x['marked_at'] ? e(fdt($x['marked_at'])) : '—' ?><br><span class="muted"><?= e(marked_by_label($x['marked_by'])) ?></span></td>
      <td class="small"><?php if ($isT): $tn = trial_note_split((string) $x['notes'])[0]; ?><?= $tn !== '' ? e(mb_strimwidth($tn, 0, 120, '…')) : '<span class="muted">—</span>' ?><?php else: ?><?= report_summary($x) ?><?= (int) $x['hist'] > 0 ? ' <span class="pill p-info" title="Une ancienne version du rapport est conservée">modifié ×' . (int) $x['hist'] . '</span>' : '' ?><?php endif ?></td>
      <td class="r"><?= $isT ? $unmarkT($x) : $unmarkS($x) ?></td>
      <?php else: $sh = $isT ? null : group_shared_report($grp); ?>
      <td><span class="pill <?= $isT ? 'p-info' : 'p-mute' ?>"><?= $isT ? 'Essai en ' . (count($grp) > 2 ? 'groupe' : 'binôme') : e((string) $x['gcode']) ?></span>
        <?php foreach ($grp as $y): ?><div class="row" style="gap:6px;margin-top:4px;align-items:center"><span><?= e($y['name']) ?></span> <?= pill($y['status']) ?> <details class="more-menu"><summary class="btn small ghost" title="Actions pour cet élève">Actions ▾</summary><div class="more-list"><?= $isT ? $unmarkT($y) : $unmarkS($y) ?><?= $isT ? '' : '<a class="btn small ghost" href="' . url('admin/seance', ['id' => $y['id']]) . '">Ouvrir sa séance</a>' ?></div></details></div><?php endforeach ?></td>
      <td><?= e($x['tn']) ?></td>
      <td class="small"><?php $cnt = array_count_values(array_column($grp, 'status')); foreach ($cnt as $stt => $n) echo e($stt) . ($n > 1 ? ' ×' . $n : '') . '<br>'; ?></td>
      <td class="num"><?= $isT ? (int) $x['minutes'] . ' min' : session_duration_label($x) ?></td>
      <td class="small"><?= $x['marked_at'] ? e(fdt($x['marked_at'])) : '—' ?><br><span class="muted"><?= e(marked_by_label($x['marked_by'])) ?></span></td>
      <td class="small"><?php if ($isT): ?><?php foreach ($grp as $y): $tn = trial_note_split((string) $y['notes'])[0]; if ($tn !== '') echo '<div><b>' . e(first_name(['name' => $y['name']])) . '</b> : ' . e(mb_strimwidth($tn, 0, 90, '…')) . '</div>'; endforeach ?>
        <?php elseif ($sh): ?><b>Rapport du groupe</b> · <?= report_summary($grp[array_key_first(array_filter($grp, fn($y) => $y['status'] === ST_FAITE))] ?? $x) ?>
        <?php else: foreach ($grp as $y) echo '<div><b>' . e(first_name(['name' => $y['name']])) . '</b> : ' . report_summary($y) . '</div>'; endif ?>
        <?php $hs = array_sum(array_map(fn($y) => (int) ($y['hist'] ?? 0), $grp)); if ($hs): ?> <span class="pill p-info">modifié ×<?= $hs ?></span><?php endif ?></td>
      <td></td>
      <?php endif ?></tr>
    <?php endforeach ?>
    <?php if (!$rs && !$trs): ?><tr><td colspan="8" class="muted">Aucune séance pointée avec ces filtres.</td></tr><?php endif ?>
    </tbody></table></div><?= pager($nRows, $pgR, $pagesR, 'admin/pointees', ['m' => $m, 'k' => $kind, 'ens' => $ens ?: null, 'st' => $st, 'by' => $by], 'lignes') ?></div>
    <?php return ob_get_clean();
}

function admin_view_seance(): string
{
    $s = row('SELECT s.*, st.name, t.name tn, su.name sub, e.code ecode, p.code pcode FROM sessions s JOIN students st ON st.id = s.student_id JOIN teachers t ON t.id = s.teacher_id JOIN subjects su ON su.id = s.subject_id JOIN enrollments e ON e.id = s.enrollment_id JOIN packages p ON p.id = s.package_id WHERE s.id = ?', [(int) get('id')]);
    if (!$s) return '<p>Séance introuvable.</p>';
    ob_start(); ?>
    <?= head_block($s['name'] . ' · ' . fdl($s['date']) . ' à ' . hm((int) $s['start_min']), e($s['sub']) . ' avec ' . e($s['tn']) . ' · ' . (int) $s['minutes'] . ' min · ' . e($s['code']) . ' · forfait ' . e($s['pcode'])) ?>
    <div class="grid2">
      <div class="panel"><h3>Statut : <?= pill($s['status']) ?></h3><?php if ($rn = report_link_note($s, 'admin/seance')): ?><p style="margin:-6px 0 8px"><?= substr($rn, 4) ?></p><?php endif ?>
        <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="act" value="sess_status"><input type="hidden" name="id" value="<?= $s['id'] ?>">
          <?php foreach ([ST_PREVUE, ST_ABSENT, ST_JUSTIF, ST_ANNULEE] as $st): if ($st === $s['status']) continue; ?><button class="btn" name="status" value="<?= e($st) ?>" <?= $st === ST_ANNULEE ? 'data-confirm="Annuler cette séance ? Elle sera replanifiée à la fin du forfait."' : '' ?>><?= e($st === ST_PREVUE ? 'Remettre en prévue' : $st) ?></button><?php endforeach ?>
        </form>
        <p class="muted small">Absence non justifiée : l'heure est décomptée et payée. Absence justifiée ou annulation : la séance est remplacée par une nouvelle en fin de forfait, sans paiement.</p>
        <?php if ($s['reason']): ?><p class="small">Motif : <?= e($s['reason']) ?></p><?php endif ?>
        <?php $gids = group_session_ids($s); if (count($gids) > 1): ?><div class="sect"><h3>Autres élèves du groupe à cette séance</h3>
          <?php foreach (rows('SELECT x.id, x.status, st.name FROM sessions x JOIN students st ON st.id = x.student_id WHERE x.id IN (' . implode(',', $gids) . ') AND x.id <> ? ORDER BY st.name', [$s['id']]) as $o): ?><div><a href="<?= url('admin/seance', ['id' => $o['id']]) ?>"><?= e($o['name']) ?></a> <?= pill($o['status']) ?></div><?php endforeach ?>
          <p class="muted small" style="margin:0">Chaque élève est pointé séparément. Un report déplace la séance de tout le groupe.</p></div><?php endif ?>
      </div>
      <?php if ($s['marked_at'] && $s['status'] !== ST_PREVUE): ?><p class="muted small wide" style="grid-column:1/-1;margin:0">Pointée le <?= e(fdt($s['marked_at'])) ?><?= $s['marked_by'] ? ' ' . e(marked_by_label($s['marked_by'])) : '' ?>.</p><?php endif ?>
      <div class="panel"><h3><?= $s['status'] === ST_FAITE ? 'Durée réelle et rapport de cours' : 'Pointer « Faite » avec le rapport' ?></h3>
        <?php if ($s['status'] === ST_FAITE): $gsh = group_shared_report(group_all_sessions($s)); ?><div style="margin:0 0 10px"><?= $gsh ? report_group_view($gsh, $s) : report_view($s) ?></div><?php endif ?>
        <?php if (has_started($s['date'], (int) $s['start_min'])): ?><form method="post" id="rapport"><?= csrf_field() ?><input type="hidden" name="act" value="<?= $s['status'] === ST_FAITE ? 'sess_report_edit' : 'sess_status' ?>"><input type="hidden" name="id" value="<?= $s['id'] ?>"><input type="hidden" name="status" value="<?= ST_FAITE ?>">
          <?= report_fields_html($s, false) ?>
          <p class="muted small" style="margin:6px 0">Le forfait est décompté de la durée réelle et l'enseignante est payée à la durée réelle. Une séance plus courte libère des minutes : une séance est ajoutée en fin de forfait dès qu'elles couvrent une séance entière, sinon elles sont reportées au forfait suivant.</p>
          <button class="btn primary"><?= $s['status'] === ST_FAITE ? 'Enregistrer' : 'Pointer « Faite »' ?></button></form>
        <?php else: ?><p class="muted small" style="margin:0">La séance n'a pas encore eu lieu.</p><?php endif ?></div>
      <?php if ($s['status'] === ST_REPORTEE): ?><div class="panel"><h3>Annuler le report</h3>
        <p class="small muted" style="margin:0 0 8px">La séance revient à sa date d'origine (« Prévue ») et la séance de remplacement est supprimée<?= (int) val('SELECT group_id FROM enrollments WHERE id = ?', [$s['enrollment_id']]) ? ', pour tout le binôme ou le groupe' : '' ?>. Impossible si la séance de remplacement est déjà pointée.</p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="sess_unreport"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button class="btn" data-confirm="Annuler ce report ? La séance de remplacement sera supprimée et l'enseignante prévenue.">Annuler le report</button></form></div><?php endif ?>
      <?php if (in_array($s['status'], [ST_FAITE, ST_ABSENT, ST_JUSTIF], true)): ?><div class="panel"><h3>Annuler le pointage</h3>
        <p class="muted small" style="margin:0 0 8px">La séance redevient « Prévue » et l'enseignante la retrouve dans « À pointer ». Le rapport est gardé dans les versions précédentes. Refusé si le mois de salaires est clôturé.</p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="sess_unmark"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button class="btn" data-confirm="Annuler le pointage de cette séance ?">Annuler le pointage</button></form></div><?php endif ?>
      <?php $hist = report_history((int) $s['id']); if ($hist): ?><div class="panel"><h3>Versions précédentes du rapport <span class="pill p-info"><?= count($hist) ?></span></h3>
        <p class="muted small" style="margin:0 0 8px">Chaque fois que le rapport ou la durée est modifié après le pointage, l'ancienne version est conservée ici.</p>
        <?php foreach ($hist as $hx): ?><div class="sect"><div class="small muted">Remplacée le <?= e(fdt($hx['saved_at'])) ?> par <?= $hx['saved_by'] === 'enseignante' ? "l'enseignante" : "l'administration" ?><?= $hx['actual_min'] !== null ? ' · durée réelle ' . (int) $hx['actual_min'] . ' min' : '' ?></div>
          <?= report_view(['report_content' => $hx['report_content'], 'report_progress' => $hx['report_progress'], 'report_comment' => $hx['report_comment'], 'report_homework' => $hx['report_homework']]) ?></div><?php endforeach ?></div><?php endif ?>
      <?php if ($s['status'] === ST_PREVUE): ?><div class="panel"><h3>Corriger la date ou l'heure</h3>
        <p class="muted small" style="margin:0 0 8px">Pour une erreur de saisie : la séance est déplacée telle quelle, sans être marquée « Reportée »<?= count(group_session_ids($s)) > 1 ? ' (pour tout le groupe)' : '' ?>. Pour un vrai report à la demande de l'élève ou de l'enseignante, utilisez « Reporter ».</p>
        <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="sess_fix"><input type="hidden" name="id" value="<?= $s['id'] ?>">
          <label class="f">Date<input type="date" name="date" required value="<?= e($s['date']) ?>"></label>
          <label class="f">Heure (Alger)<input type="time" name="time" required value="<?= hm((int) $s['start_min']) ?>"></label>
          <div class="wide"><button class="btn primary">Corriger</button></div></form></div><?php endif ?>
      <?php if ($s['status'] === ST_PREVUE): ?><div class="panel"><h3>Reporter à une date précise</h3>
        <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="sess_report"><input type="hidden" name="id" value="<?= $s['id'] ?>">
          <label class="f">Nouvelle date<input type="date" name="date" required value="<?= add_days($s['date'], 1) ?>"></label>
          <label class="f">Heure (Alger)<input type="time" name="time" required value="<?= hm((int) $s['start_min']) ?>"></label>
          <label class="f wide">Motif<input name="reason" placeholder="Ex. : demande de l'élève"></label>
          <div class="wide"><button class="btn primary">Reporter</button></div></form></div><?php endif ?>
    </div>
    <p><a href="<?= url('admin/planning', ['w' => monday($s['date'])]) ?>">← Retour au planning</a> · <a href="<?= url('admin/inscription', ['id' => $s['enrollment_id']]) ?>">Voir l'inscription <?= e($s['ecode']) ?></a></p>
    <?php return ob_get_clean();
}

/* ---------------- élèves, familles, inscriptions ---------------- */
/** Dernière liste d'élèves consultée (recherche et filtres), pour y revenir depuis une fiche sans perdre le filtre. */
function eleves_back_url(): string
{
    return url('admin/eleves', $_SESSION['eleves_filtre'] ?? []);
}
function eleves_back_link(): string
{
    return !empty($_SESSION['eleves_filtre']) ? '<p class="small" style="margin:0 0 8px"><a href="' . eleves_back_url() . '">← Retour à la liste des élèves (filtre conservé)</a></p>' : '';
}
function admin_view_eleves(): string
{
    // on garde la recherche et les filtres ; en revenant sur « Élèves » sans filtre, on les retrouve (« Effacer les filtres » pour repartir de zéro)
    $keys = ['q', 'st', 'ens'];
    if (get('reset')) unset($_SESSION['eleves_filtre']);
    elseif (!array_filter(array_map(fn($k) => isset($_GET[$k]), $keys)) && !empty($_SESSION['eleves_filtre'])) foreach ($_SESSION['eleves_filtre'] as $k => $v) $_GET[$k] = $v;
    $saved = [];
    foreach ($keys as $k) if (($v = (string) get($k, '')) !== '' && !($k === 'st' && $v === 'actifs') && !($k === 'ens' && $v === '0')) $saved[$k] = $v;
    if ($saved) $_SESSION['eleves_filtre'] = $saved; else unset($_SESSION['eleves_filtre']);
    $q = trim((string) get('q', ''));
    $st = get('st', 'actifs');
    $params = [];
    $where = $st === 'actifs' ? "WHERE s.status = 'Actif'" : ($st === 'pause' ? "WHERE s.id IN (SELECT student_id FROM enrollments WHERE status = 'Suspendue')" : ($st === 'sansnotif' ? "WHERE s.status = 'Actif' AND f.id NOT IN (SELECT user_id FROM push_subs WHERE role = 'famille')" : 'WHERE 1=1'));
    if ($q !== '') { [$sw, $params] = search_where($q, ['s.name', 'f.parent_name', 's.code', 'f.email'], ['f.phone']); $where .= ' AND ' . $sw; }
    $ens = (int) get('ens', 0);
    if ($ens) { $where .= " AND s.id IN (SELECT student_id FROM enrollments WHERE teacher_id = ? AND status = 'Active')"; $params[] = $ens; }
    if ($st === 'impayes') {
        $ids = [];
        foreach (rows("SELECT id, student_id FROM enrollments WHERE status IN ('Active', 'Suspendue')") as $x) if (enrollment_debt((int) $x['id'])['studied'] > 0.01) $ids[] = (int) $x['student_id'];
        $where = 'WHERE s.id IN (' . ($ids ? implode(',', array_unique($ids)) : '0') . ')' . substr($where, strlen('WHERE 1=1'));
    }
    $students = rows("SELECT s.*, f.phone, f.parent_name, f.id fid, f.access_hash FROM students s JOIN families f ON f.id = s.family_id $where ORDER BY f.phone, s.name", $params);
    $enr = [];
    foreach (rows('SELECT e.*, c.name cn, t.name tn FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = e.teacher_id ORDER BY e.id') as $e) $enr[$e['student_id']][] = $e;
    $cren = [];   // créneaux actuels (dernière programmation de chaque inscription), heure d'Alger
    foreach (rows('SELECT enrollment_id, slots, minutes FROM schedules ORDER BY id') as $sc) if ($sl = json_decode((string) $sc['slots'], true)) $cren[$sc['enrollment_id']] = slots_text($sl) . ' (' . (int) $sc['minutes'] . ' min)';
    $fam = [];
    foreach ($students as $s) $fam[$s['fid']][] = $s;
    [$fam, $nFam, $pgF, $pagesF] = page_slice($fam);   // pagination par famille (les frères et sœurs restent ensemble)
    ob_start(); ?>
    <?= head_block('Élèves et familles', "Une famille = un numéro WhatsApp = un accès. Les frères et sœurs partagent le numéro sans être des doublons. Cliquez sur un élève pour ouvrir sa fiche (modifier, supprimer, inscrire).", '<a class="btn primary" href="' . url('admin/nouveau') . '">Nouvelle inscription</a>') ?>
    <form class="row" method="get"><input type="hidden" name="p" value="admin/eleves"><input name="q" value="<?= e($q) ?>" placeholder="Nom, téléphone, code…" aria-label="Rechercher"><select name="st" data-autosubmit aria-label="Filtre"><option value="actifs">Élèves actifs</option><option value="pause" <?= $st === 'pause' ? 'selected' : '' ?>>En pause</option><option value="impayes" <?= $st === 'impayes' ? 'selected' : '' ?>>Avec impayé</option><option value="sansnotif" <?= $st === 'sansnotif' ? 'selected' : '' ?>>Sans notifications</option><option value="tous" <?= $st === 'tous' ? 'selected' : '' ?>>Tous</option></select><select name="ens" data-autosubmit aria-label="Enseignante"><option value="0">Toutes les enseignantes</option><?php foreach (rows('SELECT id, name FROM teachers ORDER BY name') as $tt): ?><option value="<?= $tt['id'] ?>" <?= $ens === (int) $tt['id'] ? 'selected' : '' ?>><?= e($tt['name']) ?></option><?php endforeach ?></select><button class="btn">Rechercher</button><?php if (!empty($_SESSION['eleves_filtre'])): ?><a class="btn ghost" href="<?= url('admin/eleves', ['reset' => 1]) ?>">Effacer les filtres</a><?php endif ?></form>
    <div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Famille</th><th>Élève</th><th>Inscriptions</th></tr></thead><tbody>
    <?php foreach ($fam as $fid => $members): $f = $members[0]; ?>
      <?php foreach ($members as $i => $s): ?><tr>
        <?php if ($i === 0): ?><td rowspan="<?= count($members) ?>"><b><?= e($f['parent_name'] ?: '—') ?></b><br><span class="num"><?= e(tel_show($f['phone'])) ?></span><br><a class="btn small" href="<?= url('admin/famille', ['id' => $fid]) ?>">Fiche famille<?= $f['access_hash'] ? '' : ' · accès à envoyer' ?></a></td><?php endif ?>
        <td><a href="<?= url('admin/famille', ['id' => $fid]) ?>#el-<?= $s['id'] ?>" title="Ouvrir la fiche de l'élève (modifier, supprimer, inscrire)"><span class="mono muted"><?= e($s['code']) ?></span> <?= trim((string) $s['name']) !== '' ? '<b>' . e($s['name']) . '</b>' : '<span class="pill p-bad">sans nom</span>' ?></a><br><span class="muted small"><?= e($s['audience']) ?><?= $s['age'] ? ' · ' . (int) $s['age'] . ' ans' : '' ?><?= $s['country'] ? ' · ' . e($s['country']) : '' ?></span> <?= $s['status'] !== 'Actif' ? pill($s['status']) : '' ?></td>
        <td><?php foreach ($enr[$s['id']] ?? [] as $e): ?><div style="margin-bottom:6px"><a href="<?= url('admin/inscription', ['id' => $e['id']]) ?>"><span class="mono"><?= e($e['code']) ?></span> <?= e(enr_title($e)) ?></a> · <?= e($e['type']) ?> · <span class="muted"><?= e($e['tn']) ?></span> <?= $e['status'] !== 'Active' ? pill($e['status']) : '' ?><?php if ($e['status'] === 'Suspendue'): ?><br><span class="small muted"><?= e(trim(($e['pause_reason'] ?: '') . ($e['pause_until'] ? ' · reprise prévue le ' . fd($e['pause_until']) : ''), ' ·')) ?></span><?= $e['pause_until'] && $e['pause_until'] <= today() ? ' <span class="pill p-warn">à recontacter</span>' : '' ?><?php endif ?><?php $dbt = enrollment_debt((int) $e['id']); if ($dbt['studied'] > 0.01): ?> <span class="pill p-bad" title="Cours déjà suivis non payés">impayé <?= money($dbt['studied']) ?></span><?php endif ?><?php if ($e['status'] === 'Active'): ?><br><span class="small num"><?= isset($cren[$e['id']]) ? e($cren[$e['id']]) : '<span class="muted">sans créneau</span>' ?></span><?php endif ?></div><?php endforeach ?><?php if (empty($enr[$s['id']])): ?><span class="muted">—</span><?php endif ?></td>
      </tr><?php endforeach ?>
    <?php endforeach ?>
    <?php if (!$fam): ?><tr><td class="muted" colspan="3">Aucun élève.</td></tr><?php endif ?>
    </tbody></table></div><?= pager($nFam, $pgF, $pagesF, 'admin/eleves', ['q' => $q, 'st' => $st, 'ens' => $ens ?: null], 'familles · ' . count($students) . ' élèves') ?></div>
    <?php return ob_get_clean();
}

function shown_code_box(): string
{
    if (empty($_SESSION['shown_code'])) return '';
    $c = $_SESSION['shown_code'];
    unset($_SESSION['shown_code']);
    return '<div class="panel"><h3>Message d\'accès à envoyer maintenant</h3><p class="muted small" style="margin:0 0 8px">Le code n\'est affiché qu\'une fois. Envoyez-le par WhatsApp.</p>' . copy_box('msgCode', $c['text'], $c['tel']) . '</div>';
}

function admin_view_famille(): string
{
    $f = row('SELECT * FROM families WHERE id = ?', [(int) get('id')]);
    if (!$f) return '<p>Famille introuvable.</p>';
    $members = rows('SELECT * FROM students WHERE family_id = ? ORDER BY name', [$f['id']]);
    ob_start(); ?>
    <?= eleves_back_link() ?>
    <?= head_block('Famille ' . ($f['parent_name'] ?: tel_show($f['phone'])), 'Un seul accès pour tous les membres de la famille. ' . app_status_html('famille', (int) $f['id'], $f['app_installed_at'] ?? null)) ?>
    <?= shown_code_box() ?>
    <div class="grid2">
      <div class="panel"><h3>Coordonnées</h3><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="family_save"><input type="hidden" name="id" value="<?= $f['id'] ?>">
        <label class="f">Parent<input name="parent_name" value="<?= e($f['parent_name']) ?>"></label><label class="f">WhatsApp<?php if (can_contacts()): ?><input name="phone" value="<?= e($f['phone']) ?>" required><?php else: ?><input value="<?= e(tel_show($f['phone'])) ?>" disabled><?php endif ?></label>
        <label class="f">Second numéro <small class="muted">(autre parent, facultatif)</small><?php if (can_contacts()): ?><input name="phone2" value="<?= e($f['phone2'] ?? '') ?>" placeholder="Reconnu comme le premier"><?php else: ?><input value="<?= e(tel_show($f['phone2'] ?? '')) ?>" disabled><?php endif ?></label>
        <label class="f wide">E-mail<input type="email" name="email" value="<?= e($f['email']) ?>"></label><div class="wide"><button class="btn primary">Enregistrer</button></div></form></div>
      <div class="panel"><h3>Accès à l'espace famille</h3><p class="muted small"><?= $f['access_hash'] ? 'Un code est actif. En créer un nouveau désactive l\'ancien.' : 'Aucun code pour l\'instant.' ?></p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="family_code"><input type="hidden" name="id" value="<?= $f['id'] ?>"><button class="btn primary"><?= $f['access_hash'] ? 'Créer un nouveau code' : 'Créer le code et le message' ?></button></form></div>
    </div>
    <details class="panel"><summary><b>Fusionner avec une autre famille</b> <span class="muted small">— deux fiches pour la même famille (deux parents, numéro changé)</span></summary>
      <form method="post" class="row" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="family_merge"><input type="hidden" name="id" value="<?= $f['id'] ?>">
        <input name="other_phone" required placeholder="Numéro WhatsApp de l'autre fiche famille" style="min-width:240px"><button class="btn" data-confirm="Réunir l'autre famille dans celle-ci ? Ses élèves, demandes et appareils passent ici, et l'autre fiche est supprimée.">Réunir ici</button></form>
      <p class="muted small" style="margin:6px 0 0">Les élèves de l'autre fiche rejoignent celle-ci. Son numéro devient le second numéro de cette famille (si la place est libre). Le code d'accès de cette fiche est conservé.</p></details>
    <?php $enrBy = []; foreach (rows('SELECT e.*, c.name cn, t.name tn FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = e.teacher_id JOIN students st ON st.id = e.student_id WHERE st.family_id = ? ORDER BY e.status, e.id DESC', [$f['id']]) as $en) $enrBy[$en['student_id']][] = $en; ?>
    <?php foreach ($members as $s): ?><div class="panel" id="el-<?= $s['id'] ?>"><div class="row panel-head"><h3><?= trim((string) $s['name']) !== '' ? e($s['name']) : '<span class="pill p-bad">sans nom</span>' ?> <span class="mono muted"><?= e($s['code']) ?></span></h3><a class="btn small" href="<?= url('admin/nouveau', ['eleve' => $s['id']]) ?>">Inscrire à une formation</a></div>
      <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="student_save"><input type="hidden" name="id" value="<?= $s['id'] ?>">
        <?php [$sfn, $sln] = $s['first_name'] !== null || $s['last_name'] !== null ? [(string) $s['first_name'], (string) $s['last_name']] : split_name((string) $s['name']); ?>
        <label class="f">Prénom<input name="first_name" value="<?= e($sfn) ?>" required></label><label class="f">Nom<input name="last_name" value="<?= e($sln) ?>"></label><label class="f">Âge<input type="number" name="age" value="<?= e($s['age']) ?>"></label>
        <label class="f">Public<select name="audience"><?= options_html(publics(), $s['audience']) ?></select></label><label class="f">Genre<select name="gender"><?= options_html(GENRES, $s['gender'], true) ?></select></label>
        <label class="f">E-mail<input name="email" value="<?= e($s['email']) ?>"></label><label class="f">Statut<select name="status"><?= options_html(['Actif', 'Inactif'], $s['status']) ?></select></label>
        <label class="c"><input type="checkbox" name="fee_paid" value="1" <?= $s['fee_paid'] ? 'checked' : '' ?>> Frais d'inscription payés</label>
        <label class="f wide">Observation<input name="notes" value="<?= e($s['notes']) ?>"></label><div class="wide"><button class="btn primary">Enregistrer</button></div></form>
      <div style="margin-top:12px"><div class="eyebrow">Formations</div>
        <?php foreach ($enrBy[$s['id']] ?? [] as $en): ?><div class="row" style="justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--line)"><a href="<?= url('admin/inscription', ['id' => $en['id']]) ?>"><span class="mono muted"><?= e($en['code']) ?></span> <b><?= e(enr_title($en)) ?></b></a><span class="small muted"><?= e($en['type']) ?> · <?= e($en['tn']) ?> <?= pill($en['status']) ?></span></div><?php endforeach ?>
        <?php if (empty($enrBy[$s['id']])): ?><p class="muted small" style="margin:4px 0 0">Aucune inscription.</p><?php endif ?></div>
      <details style="margin-top:10px"><summary class="small muted" style="cursor:pointer">Déplacer vers une autre famille</summary>
        <form method="post" class="row" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="student_move"><input type="hidden" name="id" value="<?= $s['id'] ?>"><input name="other_phone" required placeholder="Numéro WhatsApp de l'autre famille" style="min-width:220px"><button class="btn small" data-confirm="Déplacer <?= e($s['name']) ?> vers l'autre famille ? Ses inscriptions et paiements le suivent.">Déplacer</button></form></details>
      <?php $sdi = student_delete_info((int) $s['id']); ?>
      <details style="margin-top:10px"><summary class="small muted" style="cursor:pointer">Supprimer cet élève</summary>
      <?php if ($sdi['allowed']): ?><form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="student_delete"><input type="hidden" name="id" value="<?= $s['id'] ?>">
        <p class="small" style="margin:0 0 6px">Pour un doublon ou une erreur de saisie. <?= $sdi['payments'] ? 'Ses ' . $sdi['payments'] . ' paiement(s) (' . money($sdi['paid']) . ') seront supprimés aussi. ' : '' ?><?= count($members) === 1 ? "C'est le seul membre : la famille et son accès seront supprimés aussi. " : '' ?><b>Action définitive.</b></p>
        <button class="btn danger small" data-confirm="Supprimer définitivement <?= e($s['name']) ?> ?">Supprimer l'élève</button></form>
      <?php else: ?><p class="small muted" style="margin:8px 0 0"><?= $sdi['enrollments'] ?> inscription(s) : supprimez-les d'abord depuis leur fiche (si aucune séance n'a eu lieu), ou passez l'élève en « Inactif » pour garder son historique.</p><?php endif ?></details></div><?php endforeach ?>
    <div class="panel"><h3>Ajouter un membre de la famille</h3><p class="muted small" style="margin:0 0 8px">Frère, sœur ou parent qui suivra des cours : il partage le WhatsApp et l'accès de la famille. Inscrivez-le ensuite avec « Inscrire à une formation ».</p>
      <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="student_add"><input type="hidden" name="id" value="<?= $f['id'] ?>">
        <label class="f">Prénom<input name="first_name" required maxlength="80"></label><label class="f">Nom<input name="last_name" maxlength="80" value="<?= e(split_name((string) ($members[0]['name'] ?? ''))[1]) ?>"></label>
        <label class="f">Âge<input type="number" name="age" min="3" max="99"></label><label class="f">Genre<select name="gender"><?= options_html(GENRES, null, true) ?></select></label>
        <label class="f">Public<select name="audience"><option value="">D'après l'âge</option><?= options_html(publics()) ?></select></label>
        <label class="c"><input type="checkbox" name="fee_paid" value="1"> Frais d'inscription déjà payés</label>
        <div class="wide"><button class="btn primary">Ajouter à la famille</button></div></form></div>
    <?php return ob_get_clean();
}

/** Demande d'origine, consultable depuis la fiche de l'inscription. */
function origin_request_panel(?array $req): string
{
    if (!$req) return '<details class="panel"><summary><b>Demande d\'origine</b> <span class="muted small">— aucune : élève repris de l\'ancien classeur</span></summary><p class="muted small" style="margin:8px 0 0">Ses critères sont ceux de l\'inscription ci-dessous ; en cas de changement d\'enseignante, on garde son créneau actuel.</p></details>';
    $off = (int) $req['offset_min'];
    $days = $req['days'] !== '' && $req['days'] !== null ? implode(', ', array_map(fn($j) => JOURS[(int) $j], explode(',', $req['days']))) : 'tous';
    ob_start(); ?>
    <details class="panel"><summary><b>Demande d'origine</b> <span class="mono small"><?= e($req['code']) ?></span> <span class="muted small">— reçue le <?= e(date('d/m/Y', strtotime($req['received_at'] . ' UTC'))) ?> · <?= e($req['source']) ?></span></summary>
      <div class="facts" style="margin-top:10px">
        <div><span>Formation</span><b><?= e($req['course_label']) ?></b></div>
        <div><span>Type · niveau</span><b><?= e($req['type']) ?> · <?= e($req['level']) ?></b></div>
        <div><span>Rythme demandé</span><b><?= (int) $req['sessions_week'] ?> × <?= (int) $req['minutes'] ?> min / sem.</b></div>
        <div><span>Public · âge · genre</span><b><?= e($req['audience']) ?><?= $req['age'] ? ' · ' . (int) $req['age'] . ' ans' : '' ?><?= $req['gender'] ? ' · ' . e($req['gender']) : '' ?></b></div>
        <div><span>Jours souhaités</span><b><?= e($days) ?></b></div>
        <?php if (!empty($req['wish_ranges'])): ?><div><span>Disponibilités</span><b><?= e(ranges_label($req['wish_ranges'])) ?> (Alger)<?= $off ? ' · ' . e(ranges_label($req['wish_ranges'], $off)) . " chez l'élève" : '' ?></b></div><?php endif ?>
        <?php if ($req['parent_name']): ?><div><span>Parent</span><b><?= e($req['parent_name']) ?></b></div><?php endif ?>
        <?php if ($req['email']): ?><div><span>E-mail</span><b><?= e($req['email']) ?></b></div><?php endif ?>
        <?php if (!empty($req['trial'])): ?><div><span>Séance d'essai</span><b>demandée</b></div><?php endif ?>
      </div>
      <?php if ($req['wish_text']): ?><p class="small" style="margin:8px 0 0"><span class="muted">Précisions de la famille :</span> <?= nl2br(e($req['wish_text'])) ?></p><?php endif ?>
      <?php if ($req['history']): ?><details class="fold"><summary>Historique</summary><p class="small muted" style="margin:0;white-space:pre-line"><?= e($req['history']) ?></p></details><?php endif ?>
      <div class="row" style="margin-top:8px"><a class="btn small" href="<?= url('admin/demandes', ['f' => 'toutes', 'id' => $req['id']]) ?>">Ouvrir la demande complète</a></div>
    </details>
    <?php return ob_get_clean();
}
/** Changer d'enseignante : 1) mêmes créneaux, 2) autres créneaux selon la demande d'origine. */
/** Impayés d'une inscription : solde, cours suivis non payés, relance WhatsApp, et saisie des séances faites jamais enregistrées. */
function enrollment_debt_panel(array $e): string
{
    $eid = (int) $e['id'];
    $d = enrollment_debt($eid);
    $phone = (string) val('SELECT f.phone FROM students s JOIN families f ON f.id = s.family_id WHERE s.id = ?', [$e['student_id']]);
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
    $min = (int) ($sch['minutes'] ?? 60);
    $h = '';
    if ($d['due'] > 0.01) {
        $h .= '<div class="panel" style="border-color:' . ($d['studied'] > 0.01 ? 'var(--bad)' : 'var(--warn)') . '"><h3>Paiement en attente ' . ($d['studied'] > 0.01 ? '<span class="pill p-bad">−' . e(hrs($d['hours'])) . ' non payées</span>' : '') . '</h3>'
            . '<p style="margin:0 0 6px">Reste à régler : <b>' . money($d['due']) . '</b>' . ($d['studied'] > 0.01 ? ' · dont <b style="color:var(--bad)">' . money($d['studied']) . '</b> de cours déjà suivis (' . e(hrs($d['hours'])) . ')' : '') . '.</p>'
            . '<p class="muted small" style="margin:0 0 8px">L\'élève continue ses cours et garde son créneau. Encaissez avec le bouton « Encaisser » du forfait concerné, plus bas.</p>'
            . '<details><summary class="small"><b>Message de relance à la famille</b></summary><div style="margin-top:8px">' . copy_box('msgRelance', msg_relance($eid), $phone) . '</div></details></div>';
    }
    $dates = '';
    for ($i = 0; $i < 8; $i++) $dates .= '<input type="date" name="dates[]" max="' . today() . '" aria-label="Date de la séance ' . ($i + 1) . '"' . ($i >= 2 ? ' class="opt-date"' : '') . '>';
    $h .= '<details class="panel"><summary><b>Enregistrer des séances faites non payées</b> <span class="muted small">— cours déjà suivis mais jamais enregistrés (« solde négatif »)</span></summary>'
        . '<form method="post" class="form" style="margin-top:10px">' . csrf_field() . '<input type="hidden" name="act" value="enr_unpaid"><input type="hidden" name="id" value="' . $eid . '">'
        . '<div class="f wide"><span>Dates des séances faites (jusqu\'à 8)</span><div class="row" style="gap:6px;flex-wrap:wrap">' . $dates . '</div></div>'
        . '<label class="f">Durée de chaque séance<select name="minutes">' . options_html([30 => '30 min', 45 => '45 min', 60 => '1 h', 75 => '1 h 15', 90 => '1 h 30', 120 => '2 h'], $min) . '</select></label>'
        . '<label class="f">Contenu travaillé (facultatif)<input name="content" maxlength="500" placeholder="Ex. : révision des règles du tajwid"></label>'
        . '<p class="wide muted small" style="margin:0">Un forfait de régularisation est créé au tarif normal, avec un solde dû. Les séances sont pointées « Faite » à ces dates et comptent dans la paie de l\'enseignante. Le créneau reste réservé.</p>'
        . '<div class="wide"><button class="btn primary" data-confirm="Enregistrer ces séances comme faites et non payées ?">Enregistrer</button></div></form></details>';
    return $h;
}

/** Inscription en pause : rappel du motif, message à la famille et formulaire de reprise (vérifie le créneau avant de recréer les séances). */
function enrollment_pause_panel(array $e): string
{
    $eid = (int) $e['id'];
    $phone = (string) val('SELECT f.phone FROM students s JOIN families f ON f.id = s.family_id WHERE s.id = ?', [$e['student_id']]);
    $plan = resume_plan($eid);
    $from = max(today(), (string) ($e['pause_until'] ?: today()));
    $due = $e['pause_until'] && $e['pause_until'] <= today();
    $h = '<div class="panel pause-panel"><h3>En pause ' . pill('Suspendue') . '</h3><p style="margin:0 0 6px">'
        . ($e['paused_on'] ? 'Depuis le <b>' . fd($e['paused_on']) . '</b>' : 'En pause') . ($e['pause_reason'] ? ' · motif : <b>' . e($e['pause_reason']) . '</b>' : '')
        . ($e['pause_until'] ? ' · reprise prévue le <b>' . fd($e['pause_until']) . '</b>' . ($due ? ' <span class="pill p-warn">à recontacter</span>' : '') : '')
        . '<br><span class="muted small">Il reste ' . e(hrs(remaining_hours($eid))) . ' sur le forfait. Le créneau est libéré pour les autres élèves pendant la pause.</span></p>';
    $h .= '<details style="margin:0 0 12px"><summary class="small"><b>Message de pause à la famille</b></summary><div style="margin-top:8px">' . copy_box('msgPause', msg_pause($eid), $phone) . '</div></details>';
    $h .= '<h3>Reprendre les cours</h3><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="enr_resume"><input type="hidden" name="id" value="' . $eid . '">'
        . '<label class="f">Date de reprise<input type="date" name="from" min="' . e(resume_min_date($e)) . '" max="' . e(add_days(today(), 365)) . '" value="' . e($from) . '" required>'
        . '<span class="muted small">L\'élève a déjà repris ? Choisissez la vraie date (jusqu\'à ' . RESUME_BACK_DAYS . ' jours en arrière) : les séances passées seront à pointer par l\'enseignante.</span></label>';
    if ($plan['group']) {
        $g = $plan['group'];
        $h .= '<p class="wide small" style="margin:0">Reprise dans le groupe <b>' . e($g['code']) . '</b> avec ' . e($g['tn']) . ' : ' . e(slots_text($plan['slots'])) . ' (' . (int) $plan['minutes'] . ' min).</p>';
    } else {
        $opts = '<option value="' . (int) $e['teacher_id'] . '">' . e(teacher_name((int) $e['teacher_id'])) . ' (son enseignante)</option>';
        foreach (teacher_change_candidates($eid) as $c) $opts .= '<option value="' . $c['t']['id'] . '">' . e($c['t']['name']) . ($c['free'] ? ' — libre sur l\'ancien créneau' : ($c['why'] ? ' — ' . $c['why'] : '')) . '</option>';
        $h .= '<label class="f">Enseignante<select name="teacher_id">' . $opts . '</select></label>'
            . '<label class="f">Durée d\'une séance<select name="minutes">' . options_html([30 => '30 min', 45 => '45 min', 60 => '1 h', 90 => '1 h 30', 120 => '2 h'], (int) $plan['minutes']) . '</select></label>';
        $h .= slot_rows_html($plan['slots'], "Heure d'Alger. Pré-rempli avec ses créneaux d'avant la pause. Deux séances le même jour possibles si elles ne se chevauchent pas.");
    }
    if ($plan['blocks']) {
        $h .= '<div class="wide flash bad" style="margin:0"><b>L\'ancien créneau n\'est plus libre.</b> ' . e(implode(' ', $plan['blocks']));
        if (!$plan['group'] && ($free = free_slots_for((int) $e['teacher_id'], (int) $plan['minutes'], $eid))) $h .= '<br>Créneaux encore libres de ' . e(teacher_name((int) $e['teacher_id'])) . ' : <b>' . e(slots_text($free)) . '</b>. Vous pouvez aussi choisir une autre enseignante ci-dessus.';
        $h .= '</div>';
    } elseif ($plan['slots']) {
        $h .= '<p class="wide small" style="margin:0;color:var(--ok)">✓ Son créneau d\'avant la pause (' . e(slots_text($plan['slots'])) . ') est toujours libre.</p>';
    }
    foreach ($plan['warnings'] as $w) $h .= '<p class="wide small muted" style="margin:0">' . e($w) . '</p>';
    $h .= '<div class="wide"><button class="btn primary" data-confirm="Reprendre les cours et recréer les séances restantes à partir de cette date ?">Reprendre les cours</button></div></form></div>';
    return $h;
}

function teacher_change_panel(array $e, ?array $req, ?array $grp): string
{
    $cands = teacher_change_candidates((int) $e['id']);
    $free = array_values(array_filter($cands, fn($c) => $c['free']));
    $busy = array_values(array_filter($cands, fn($c) => !$c['free']));
    $canOther = $req && !$grp && $req['source'] !== 'Inscription directe';
    $search = $_SESSION['tchange'][$e['id']] ?? null;
    $opts = $search['options'] ?? ($canOther ? teacher_change_options((int) $e['id']) : []);
    $fromF = '<label class="f">Changement à partir du<input type="date" name="from" value="' . e(today()) . '" min="' . e(add_days(today(), -30)) . '" max="' . e(add_days(today(), 90)) . '"></label>';
    $reason = $fromF . '<label class="f wide">Motif du changement (noté au journal)<input name="reason" required maxlength="200" placeholder="Ex. : demande de la famille, absences répétées, départ de l\'enseignante…"></label>';
    ob_start(); ?>
    <div class="panel" id="changer"><h3>Changer d'enseignante<?= $grp ? ' du groupe' : '' ?></h3>
      <p class="muted small" style="margin:0 0 8px"><?= $grp ? 'Tout le groupe change d\'enseignante, sur les créneaux du groupe. ' : '' ?>Seules les enseignantes qui conviennent à <?= $grp ? 'tous les élèves du groupe' : 'l\'élève' ?> sont proposées : formation et toutes ses parties, type de cours, niveau, public et genre<?= $req ? ' (selon la demande d\'origine)' : '' ?>. Le forfait est gardé ; les séances passées restent payées à l'ancienne enseignante.</p>
      <h3 style="font-size:1rem">1. Mêmes jours et heures <span class="muted small">(rien ne change pour la famille)</span></h3>
      <?php if ($free): ?><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="enr_teacher"><input type="hidden" name="id" value="<?= $e['id'] ?>">
        <label class="f wide">Nouvelle enseignante<select name="teacher_id"><?php foreach ($free as $c): ?><option value="<?= $c['t']['id'] ?>"><?= e($c['t']['name'] . ' (' . $c['t']['students'] . ' élèves)') ?></option><?php endforeach ?></select></label>
        <?= $reason ?><div class="wide"><button class="btn primary" data-confirm="Transférer les séances à venir à la nouvelle enseignante, aux mêmes créneaux ?">Changer d'enseignante</button></div></form>
      <?php else: ?><p class="small" style="margin:0 0 6px">Aucune enseignante compatible n'est libre à ces créneaux.</p><?php endif ?>
      <?php if ($busy): ?><details style="margin-top:6px"><summary class="small">Compatibles mais pas libres à ces créneaux (<?= count($busy) ?>)</summary><ul class="small" style="margin:6px 0 0;padding-left:18px"><?php foreach ($busy as $c): ?><li><?= e($c['t']['name']) ?> — <span class="muted"><?= e($c['why']) ?></span></li><?php endforeach ?></ul></details><?php endif ?>
      <h3 style="font-size:1rem;margin-top:14px">2. Autre enseignante et autres créneaux <span class="muted small">(selon la demande d'origine, à convenir avec la famille)</span></h3>
      <?php if (!$canOther): ?><p class="muted small" style="margin:0"><?= $grp ? 'Pour un groupe, on garde les créneaux du groupe.' : ($req ? 'Inscription directe : pas de disponibilités notées, on garde le créneau actuel.' : 'Élève repris de l\'ancien classeur : on garde son créneau actuel.') ?></p>
      <?php else: ?>
        <details <?= $search ? 'open' : '' ?>><summary class="small">Les disponibilités ont changé ? Les corriger avant de chercher</summary>
          <form method="post" class="dispo-form" data-dispo-form style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="enr_teacher_search"><input type="hidden" name="id" value="<?= $e['id'] ?>">
            <p class="muted small" style="margin:0 0 6px">Heures d'Alger. Rien n'est modifié dans la demande d'origine.</p>
            <?= dispos_fields($search['post'] ?? request_to_form($req)) ?>
            <div class="row" style="margin-top:8px"><button class="btn">Chercher avec ces disponibilités</button></div></form></details>
        <?php if ($opts): $_SESSION['tchange_opts'][$e['id']] = $opts; ?>
          <form method="post" class="form" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="enr_teacher_new"><input type="hidden" name="id" value="<?= $e['id'] ?>">
            <div class="wide"><?= options_list($opts, (int) $req['offset_min'], (int) (row('SELECT minutes FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$e['id']])['minutes'] ?? 60), 0, 'required', 'opt') ?></div>
            <?= $reason ?><div class="wide"><button class="btn primary" data-confirm="Changer d'enseignante ET de créneaux ? Les séances à venir sont recalculées. Prévenez la famille.">Changer d'enseignante et de créneaux</button></div></form>
        <?php else: ?><p class="small" style="margin:8px 0 0">Aucune autre enseignante libre dans ces disponibilités.</p><?php endif ?>
      <?php endif ?>
    </div>
    <?php return ob_get_clean();
}

function admin_view_inscription(): string
{
    $e = row('SELECT e.*, c.name cn, c.subject_id, t.name tn, st.name sn, st.family_id FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN teachers t ON t.id = e.teacher_id JOIN students st ON st.id = e.student_id WHERE e.id = ?', [(int) get('id')]);
    if (!$e) return '<p>Inscription introuvable.</p>';
    $pkgs = rows('SELECT * FROM packages WHERE enrollment_id = ? ORDER BY id DESC', [$e['id']]);
    $sch = row('SELECT * FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$e['id']]);
    $slots = json_decode($sch['slots'] ?? '[]', true) ?: [];
    $occ = occupied_slots();
    $req = origin_request((int) $e['id']);
    $next = rows('SELECT * FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? ORDER BY date, start_min LIMIT 6', [$e['id'], ST_PREVUE, today()]);
    $price = price_for((int) $e['subject_id'], $e['type']);
    $cur = current_package((int) $e['id']);
    $grp = $e['group_id'] ? group_row((int) $e['group_id']) : null;
    ob_start(); ?>
    <?= eleves_back_link() ?>
    <?= head_block($e['sn'] . ' · ' . enr_title($e), e($e['code']) . ' · ' . e($e['type']) . ' · ' . e($e['level']) . ' · avec ' . e($e['tn']) . ' · ' . e(slots_text($slots)) . ' ' . pill($e['status']), zoom_button(zoom_link_for((int) $e['id']), 'Salle Zoom', 'btn') . '<a class="btn" href="' . url('admin/famille', ['id' => $e['family_id']]) . '">Fiche famille</a>') ?>
    <?php if (!empty($_SESSION['after_change'][$e['id']])): unset($_SESSION['after_change'][$e['id']]); ?>
    <div class="panel" style="border-color:var(--ok)"><h3>Changement fait : messages à envoyer</h3>
      <h3>1. À la famille</h3><?= copy_box('msgChg', msg_teacher_change((int) $e['id']), (string) val('SELECT f.phone FROM students s JOIN families f ON f.id = s.family_id WHERE s.id = ?', [$e['student_id']])) ?>
      <h3>2. À la nouvelle enseignante (fiche de l'élève)</h3><?= copy_box('msgAffN', msg_affectation((int) $e['id']), (string) val('SELECT phone FROM teachers WHERE id = ?', [$e['teacher_id']])) ?></div>
    <?php endif ?>
    <?php if (!empty($_SESSION['after_resume'][$e['id']])): $newT = !empty($_SESSION['after_resume'][$e['id']]['new_teacher']); unset($_SESSION['after_resume'][$e['id']]); ?>
    <div class="panel" style="border-color:var(--ok)"><h3>Reprise faite : messages à envoyer</h3>
      <h3>1. À la famille</h3><?= copy_box('msgRep', msg_reprise((int) $e['id']), (string) val('SELECT f.phone FROM students s JOIN families f ON f.id = s.family_id WHERE s.id = ?', [$e['student_id']])) ?>
      <h3>2. À <?= $newT ? 'la nouvelle enseignante (fiche de l\'élève)' : 'l\'enseignante' ?></h3><?= copy_box('msgAffR', $newT ? msg_affectation((int) $e['id']) : msg_reprise_enseignante((int) $e['id']), (string) val('SELECT phone FROM teachers WHERE id = ?', [$e['teacher_id']])) ?></div>
    <?php endif ?>
    <?php $after = $_SESSION['after_status'][$e['id']] ?? null; unset($_SESSION['after_status'][$e['id']]);
    if ($after): $tph = (string) val('SELECT phone FROM teachers WHERE id = ?', [$e['teacher_id']]); ?>
    <div class="panel" style="border-color:var(--ok)"><h3><?= $after === 'fin' ? 'Fin des cours' : 'Pause' ?> : message à l'enseignante</h3>
      <p class="small muted" style="margin:0 0 6px">Elle a reçu une notification dans son espace. Envoyez aussi ce message si elle ne consulte pas souvent l'application<?= $after === 'fin' ? ' (le motif n\'y figure pas)' : '' ?>.</p>
      <?= copy_box('msgEnsSt', $after === 'fin' ? msg_fin_enseignante((int) $e['id']) : msg_pause_enseignante((int) $e['id']), $tph) ?></div>
    <?php endif ?>
    <?= $e['status'] === 'Suspendue' ? enrollment_pause_panel($e) : '' ?>
    <?php if ($mvs = rebalance_payments((int) $e['id'])): ?>
    <div class="panel" style="border-color:var(--warn)"><h3>Paiements à rééquilibrer</h3>
      <p class="small" style="margin:0 0 6px">Un forfait a été payé plus que son prix alors qu'un forfait plus ancien reste dû (paiement d'un renouvellement qui couvrait aussi le solde). Proposition :</p>
      <ul class="small" style="margin:0 0 8px"><?php foreach ($mvs as $m): ?><li><?= money($m['amount']) ?> passent de <?= e($m['from_code']) ?> (payé en trop) à <?= e($m['to_code']) ?> (dû)</li><?php endforeach ?></ul>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="enr_rebalance"><input type="hidden" name="id" value="<?= $e['id'] ?>"><button class="btn primary small" data-confirm="Rééquilibrer ces paiements ? Le total encaissé ne change pas.">Rééquilibrer les paiements</button></form></div>
    <?php endif ?>
    <?= enrollment_debt_panel($e) ?>
    <?= origin_request_panel($req) ?>
    <?php $pv = $_SESSION['pkg_preview'] ?? null; if ($pv && ($pvp = row('SELECT * FROM packages WHERE id = ? AND enrollment_id = ?', [(int) $pv['id'], (int) $e['id']]))): unset($_SESSION['pkg_preview']); $r = $pv['res']; ?>
    <div class="panel" style="border-color:var(--warn,#c9a227)" id="pkgPreview"><h3>Changer le début du forfait <?= e($pvp['code']) ?> : <?= fd($pvp['start_date']) ?> → <?= fd((string) $pv['post']['start']) ?></h3>
      <p style="margin:0 0 6px">Les séances pointées ne bougent pas. Séances prévues : <b><?= $r['removed'] ?></b> retirée(s), <b><?= $r['added'] ?></b> ajoutée(s), soit <b><?= $r['total'] ?></b> au total<?= $r['first'] ? ', du ' . fd($r['first']) . ' au ' . fd($r['last']) : '' ?>.</p>
      <?php if ($r['past']): ?><p class="small" style="margin:0 0 6px"><span class="pill p-warn"><?= $r['past'] ?> séance(s) dans le passé</span> elles apparaîtront dans « Séances passées non pointées » : pointez-les si elles ont eu lieu.</p><?php endif ?>
      <?php if ($e['group_id']): ?><p class="small muted" style="margin:0 0 6px">Élève en groupe : seul son forfait change, ses séances restent sur les créneaux du groupe.</p><?php endif ?>
      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="act" value="pkg_edit"><input type="hidden" name="id" value="<?= (int) $pvp['id'] ?>"><input type="hidden" name="confirm" value="1">
        <?php foreach ($pv['post'] as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string) $v) ?>"><?php endforeach ?>
        <button class="btn primary">Confirmer le changement</button><a class="btn" href="<?= url('admin/inscription', ['id' => $e['id']]) ?>">Ne rien changer</a></form></div>
    <?php endif ?>
    <div class="panel"><h3>Forfaits</h3><div class="tbl-wrap"><table><thead><tr><th>Forfait</th><th>Début</th><th>Heures</th><th class="r">Prix</th><th class="r">Encaissé</th><th class="r">Solde</th><th></th></tr></thead><tbody>
      <?php foreach ($pkgs as $pk): $c = package_consumed((int) $pk['id']); $pd = package_paid((int) $pk['id']); $sol = (float) $pk['price'] - $pd; ?>
        <tr><td class="mono"><?= e($pk['code']) ?></td><td><?= fd($pk['start_date']) ?></td><?php $capH = package_capacity_min($pk) / 60; ?><td style="min-width:120px"><span class="num small"><?= hrs($c) ?> / <?= hrs($capH) ?></span><?= ($pk['kind'] ?? '') === 'regularisation' ? ' <span class="pill p-warn">régularisation</span>' : '' ?><?= (int) ($pk['carry_in_min'] ?? 0) ? '<br><span class="muted small">+ ' . (int) $pk['carry_in_min'] . ' min reportées</span>' : '' ?><?= (int) ($pk['carry_out_min'] ?? 0) ? '<br><span class="muted small">' . (int) $pk['carry_out_min'] . ' min reportées au forfait suivant</span>' : '' ?><div class="bar"><i style="width:<?= min(100, $c / max(0.01, $capH) * 100) ?>%"></i></div></td>
          <td class="r num"><?= money($pk['price']) ?><?= $pk['price_note'] ? '<br><span class="muted small">' . e($pk['price_note']) . '</span>' : '' ?></td><td class="r num"><?= money($pd) ?></td><td class="r num" style="<?= $sol > 0.01 ? 'color:var(--bad);font-weight:800' : '' ?>"><?= money(max(0, $sol)) ?></td>
          <td class="r"><?php if ($sol > 0.01): ?><button class="btn small" type="button" data-open="dlgPay<?= $pk['id'] ?>">Encaisser</button><?php else: ?><span class="pill p-ok">Payé</span><?php endif ?> <button class="btn small ghost" type="button" data-open="dlgEdit<?= $pk['id'] ?>">Modifier</button>
            <?php $pdi = package_delete_info((int) $pk['id']); if ($pdi['allowed']): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="pkg_delete"><input type="hidden" name="id" value="<?= $pk['id'] ?>"><button class="btn small ghost danger" data-confirm="Supprimer le forfait <?= e($pk['code']) ?> (<?= e(hrs($pk['hours'])) ?>) ? <?= $pdi['sessions'] ?> séance(s) prévue(s) seront retirées du planning<?= $pdi['payments'] ? ' et ' . $pdi['payments'] . ' encaissement(s) (' . e(money($pdi['paid'])) . ') supprimés' : '' ?>.">Supprimer</button></form>
            <?php else: ?><span class="muted small" title="Des séances ont déjà eu lieu : ce forfait ne peut plus être supprimé.">séances faites</span><?php endif ?>
        <dialog id="dlgPay<?= $pk['id'] ?>"><form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="act" value="pkg_pay"><input type="hidden" name="id" value="<?= $pk['id'] ?>"><h3>Encaisser · <?= e($pk['code']) ?></h3>
          <div class="form"><label class="f">Montant (€)<input name="amount" type="number" step="0.01" min="0.01" required value="<?= max(0, round($sol, 2)) ?>"></label><label class="f">Mode<select name="method"><?= options_html(modes_paiement()) ?></select></label><label class="f">Date<input type="date" name="date" value="<?= today() ?>"></label><label class="f">Justificatif<input type="file" name="proof" accept="image/*,application/pdf"></label><?= no_proof_fields() ?></div>
          <div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Encaisser</button></div></form></dialog>
        <?php $pkStarted = package_pointed((int) $pk['id']); $rate = price_for((int) $e['subject_id'], $e['type']); $auto = round($rate * (float) $pk['hours'] * (1 - (float) $pk['discount'] / 100), 2); $manual = abs((float) $pk['price'] - $auto) >= 0.01; ?>
        <dialog id="dlgEdit<?= $pk['id'] ?>"><form method="post" data-pkg-form data-rate="<?= e($rate) ?>"><?= csrf_field() ?><input type="hidden" name="act" value="pkg_edit"><input type="hidden" name="id" value="<?= $pk['id'] ?>"><h3>Modifier le forfait <?= e($pk['code']) ?></h3>
          <p class="muted small" style="margin:0">Déjà consommé : <?= hrs($c) ?>. <?= $pkStarted ? 'Les séances pointées ne bougent pas ; les séances prévues à venir sont recalculées.' : "Aucune séance n'est encore pointée : toutes les séances prévues sont recalculées, même passées." ?></p>
          <div class="form">
            <label class="f">Nombre d'heures<input name="hours" inputmode="decimal" pattern="\s*\d+([.,]\d+)?\s*([hH:]\s*\d{0,2}\s*(min)?)?\s*" title="Par exemple 8, 29h36 ou 29,5" autocomplete="off" required value="<?= e(hours_value($pk['hours'])) ?>"><small class="muted">au moins <?= hrs($c) ?> (déjà consommé) · ex. 29h36</small></label>
            <label class="f">Durée d'une séance<?php if ($e['group_id']): ?><input disabled value="<?= (int) $pk['minutes'] ?> min (groupe : « Changer les créneaux »)"><input type="hidden" name="minutes" value="<?= (int) $pk['minutes'] ?>"><?php else: ?><select name="minutes"><?= options_html([30 => '30 min', 45 => '45 min', 60 => '1 h', 75 => '1 h 15', 90 => '1 h 30', 105 => '1 h 45', 120 => '2 h'], (int) $pk['minutes']) ?></select><?php endif ?></label>
            <label class="f">Date de début<input name="start" type="date" value="<?= e($pk['start_date']) ?>"><?php if ($pkStarted): ?><small class="muted">les séances pointées restent ; un aperçu s'affiche avant d'enregistrer</small><?php endif ?></label>
            <label class="f">Remise (%)<input name="discount" type="number" min="0" max="100" step="1" value="<?= e((float) $pk['discount']) ?>"></label>
            <label class="c wide"><input type="radio" name="recalc" value="1" <?= !$manual ? 'checked' : '' ?>> Prix calculé : <?= money($rate) ?> × heures − remise = <b data-pkg-auto><?= money($auto) ?></b></label>
            <label class="c wide"><input type="radio" name="recalc" value="0" <?= $manual ? 'checked' : '' ?>> Prix fixé à la main</label>
            <label class="f">Prix (€)<input name="price" type="number" step="0.01" min="0" value="<?= e($pk['price']) ?>"></label>
            <label class="f">Justification (si prix à la main)<input name="price_note" value="<?= e($pk['price_note']) ?>"></label>
          </div>
          <div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Enregistrer</button></div></form></dialog></td></tr>
      <?php endforeach ?>
      <?php if (!$pkgs): ?><tr><td colspan="7" class="muted">Aucun forfait pour l'instant : créez-le plus bas, dans « Créer le forfait et les créneaux ».</td></tr><?php endif ?>
    </tbody></table></div></div>
    <?php $epays = rows("SELECT pa.* FROM payments pa WHERE pa.package_id IN (SELECT id FROM packages WHERE enrollment_id = ?) OR (pa.student_id = ? AND pa.kind = ?) ORDER BY pa.paid_on DESC, pa.id DESC", [$e['id'], $e['student_id'], "Frais d'inscription"]); ?>
    <div class="panel"><h3>Encaissements</h3><?php if ($epays): ?><div class="tbl-wrap"><table><thead><tr><th>Date</th><th>Objet</th><th>Mode</th><th class="r">Montant</th><th></th></tr></thead><tbody>
      <?php foreach ($epays as $pa): ?><tr><td><?= fd($pa['paid_on']) ?></td><td><?= e($pa['kind']) ?> <span class="mono muted"><?= e($pa['code']) ?></span><?= $pa['note'] ? '<br><span class="muted small">' . e($pa['note']) . '</span>' : '' ?><?= !$pa['proof_path'] && needs_proof_reason((string) $pa['method'], (float) $pa['amount'], false) ? '<br><span class="pill p-warn">sans justificatif</span>' . ($pa['no_proof_reason'] ? ' <span class="muted small">' . e($pa['no_proof_reason']) . '</span>' : '') : '' ?></td><td><?= e($pa['method']) ?></td><td class="r num"><?= money($pa['amount']) ?></td>
        <td class="r"><?= $pa['proof_path'] ? '<a class="small" href="' . url('fichier', ['pay' => $pa['id']]) . '" target="_blank">Justificatif</a> ' : '' ?><?= pay_actions($pa) ?></td></tr><?php endforeach ?>
    </tbody></table></div><?php else: ?><p class="muted small" style="margin:0">Aucun encaissement.</p><?php endif ?></div>
    <?php if ($sch && ($aff = msg_affectation((int) $e['id']))): ?>
    <details class="panel"><summary><b>Message d'affectation à l'enseignante</b> <span class="muted small">— fiche de l'élève, planning et première séance, à envoyer sur WhatsApp</span></summary>
      <div style="margin-top:10px"><?= copy_box('msgAffE', $aff, (string) val('SELECT phone FROM teachers WHERE id = ?', [$e['teacher_id']])) ?></div></details>
    <?php endif ?>
    <?php $slotRows = fn(array $cur) => slot_rows_html($cur); ?>
    <?php if ($grp): $mem = group_members((int) $grp['id']); ?>
    <div class="panel"><h3>Groupe <?= e($grp['code']) ?> <span class="pill <?= count($mem) >= group_capacity($grp['type']) ? 'p-warn' : 'p-ok' ?>"><?= count($mem) ?> / <?= group_capacity($grp['type']) ?> élèves</span></h3>
      <p style="margin:0 0 6px"><?php foreach ($mem as $m): ?><a href="<?= url('admin/inscription', ['id' => $m['id']]) ?>"><?= e($m['sn']) ?></a><?= (int) $m['id'] === (int) $e['id'] ? ' (cette inscription)' : '' ?><br><?php endforeach ?></p>
      <p class="muted small" style="margin:0">Chaque élève a son propre forfait. Un changement de créneaux ou d'enseignant, ou un report de séance, s'applique à tout le groupe. <a href="<?= url('admin/groupes') ?>">Tous les groupes</a></p>
      <form method="post" class="row" style="margin-top:10px;gap:6px"><?= csrf_field() ?><input type="hidden" name="act" value="group_leave"><input type="hidden" name="enrollment_id" value="<?= $e['id'] ?>"><input type="hidden" name="back" value="inscription">
        <button class="btn small" name="mode" value="replanifier" data-confirm="Retirer cet élève du groupe ? Ses séances à venir sont retirées ; ses heures restent sur son forfait.">Retirer du groupe (continue ailleurs)</button>
        <button class="btn small danger" name="mode" value="arreter" data-confirm="Retirer cet élève du groupe et terminer son inscription ?">Retirer et arrêter</button></form></div>
    <?php elseif (is_group_type($e['type'])): $og = array_filter(open_groups((int) $e['course_id'], $e['type'], $e['level'], null, (int) $e['id']), fn($g) => (int) $g['id'] !== (int) $e['group_id']); ?>
    <div class="panel"><h3>Groupe</h3><p class="muted small" style="margin:0 0 8px">Cette inscription en <?= e(mb_strtolower($e['type'])) ?> n'est dans aucun groupe : ses créneaux bloquent l'enseignante comme un cours individuel.</p>
      <?php if ($og): ?><form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="act" value="enr_group_join"><input type="hidden" name="id" value="<?= $e['id'] ?>">
        <select name="group_id" aria-label="Groupe"><?php foreach ($og as $g): ?><option value="<?= $g['id'] ?>"><?= e($g['code'] . ' · ' . $g['tn'] . ' · ' . slots_text(json_decode($g['slots'], true) ?: []) . ' · ' . count($g['members']) . '/' . group_capacity($g['type'])) ?></option><?php endforeach ?></select>
        <button class="btn" data-confirm="Rejoindre ce groupe ? Les séances à venir prennent l'enseignante et les créneaux du groupe.">Rejoindre ce groupe</button></form><?php endif ?>
      <?php if ($sch): ?><form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="enr_group_start"><input type="hidden" name="id" value="<?= $e['id'] ?>"><button class="btn primary">Créer un groupe avec ses créneaux actuels</button></form><?php endif ?>
    </div>
    <?php endif ?>
    <?php if (!$sch): ?>
    <div class="panel"><h3>Créer le forfait et les créneaux</h3><p class="muted small" style="margin:0 0 8px">Cette inscription n'a pas encore de forfait (par exemple après la reprise de la V3). Les séances seront générées à partir de la date de début.</p>
      <form method="post" class="pkg-form"><?= csrf_field() ?><input type="hidden" name="act" value="enr_package"><input type="hidden" name="id" value="<?= $e['id'] ?>">
        <fieldset class="fset"><legend>1. Forfait</legend><div class="form">
          <label class="f">Heures achetées<input name="hours" inputmode="decimal" pattern="\s*\d+([.,]\d+)?\s*([hH:]\s*\d{0,2}\s*(min)?)?\s*" title="Par exemple 8, 29h36 ou 29,5" autocomplete="off" value="8" required><small class="muted">ex. 8 ou 29h36 (heures restantes pour une reprise)</small></label>
          <label class="f">Durée d'une séance<select name="minutes"><?= options_html([30 => '30 min', 45 => '45 min', 60 => '1 h', 90 => '1 h 30', 120 => '2 h'], 60) ?></select></label>
          <label class="f">Première semaine à partir du<input type="date" name="start" value="<?= add_days(today(), 1) ?>"></label>
        </div></fieldset>
        <fieldset class="fset"><legend>2. Créneaux de la semaine</legend><div class="form">
        <?php if ($grp): ?><p class="wide muted small" style="margin:0">Créneaux du groupe : <?= e(slots_text(json_decode($grp['slots'], true) ?: [])) ?></p>
        <?php else: $og2 = is_group_type($e['type']) ? open_groups((int) $e['course_id'], $e['type'], $e['level'], null, (int) $e['id']) : []; ?>
          <?php if ($og2): ?><label class="f wide">Groupe<select name="join_group"><option value="0">Nouveaux créneaux (saisis ci-dessous) : nouveau groupe</option><?php foreach ($og2 as $g): ?><option value="<?= $g['id'] ?>">Rejoindre <?= e($g['code'] . ' · ' . $g['tn'] . ' · ' . slots_text(json_decode($g['slots'], true) ?: []) . ' · ' . count($g['members']) . '/' . group_capacity($g['type'])) ?></option><?php endforeach ?></select></label><?php endif ?>
          <?= $slotRows([]) ?>
          <?php if (is_group_type($e['type'])): ?><p class="wide muted small" style="margin:0"><?= $og2 ? 'Si vous rejoignez un groupe, ses créneaux et son enseignante remplacent ceux saisis.' : 'Un groupe sera créé avec ces créneaux ; les autres élèves du binôme ou du collectif pourront le rejoindre.' ?></p><?php endif ?>
        <?php endif ?>
        </div></fieldset>
        <fieldset class="fset"><legend>3. Prix et paiement</legend><div class="form">
          <label class="f">Prix du forfait (€)<input name="price" type="number" step="0.01" min="0" placeholder="<?= e(money($price * 8)) ?> au tarif"><small class="muted">Vide = tarif normal</small></label>
          <label class="f">Raison du prix imposé<input name="price_note" placeholder="Ex. : tarif fratrie, reprise V3…"></label>
          <label class="f">Déjà payé (€)<input name="amount" type="number" step="0.01" min="0" value="0"></label>
          <label class="f">Mode de paiement<select name="method"><?= options_html(modes_paiement()) ?></select></label>
        </div></fieldset>
        <div class="row"><button class="btn primary">Créer le forfait et les séances</button></div></form></div>
    <?php elseif ($e['status'] !== 'Suspendue'): ?>
    <?php $pv = slots_recalc_preview((int) $e['id']); ?>
    <details class="panel"><summary><b>Modifier les jours et heures</b> <span class="muted small">— les séances non pointées sont recalculées<?= $grp ? ', pour tout le groupe' : '' ?></span></summary>
      <form method="post" class="form" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="act" value="enr_slots"><input type="hidden" name="id" value="<?= $e['id'] ?>">
        <label class="f">Durée d'une séance<select name="minutes"><?= options_html([30 => '30 min', 45 => '45 min', 60 => '1 h', 90 => '1 h 30', 120 => '2 h'], (int) $sch['minutes']) ?></select></label>
        <label class="f wide">Recalculer à partir de<select name="from"><?= options_html(['future' => 'À partir de demain (' . $pv['future'] . ' séance(s)) : le passé reste tel quel', 'unpointed' => 'Dès la première séance non pointée' . ($pv['first'] ? ' (' . fd($pv['first']) . ')' : '') . ' : ' . $pv['all'] . ' séance(s), même passées'], $pv['past'] > 0 ? 'unpointed' : 'future') ?></select>
          <small class="muted">Une séance pointée (faite, absence) ne bouge jamais. <?= $pv['past'] > 0 ? '<b>' . $pv['past'] . ' séance(s) passée(s) ne sont pas pointées</b> : si elles ont eu lieu, laissez l\'enseignante les pointer avant de recalculer, ou choisissez « à partir de demain ».' : 'Aucune séance passée en attente de pointage.' ?><?= $pv['moved_past'] ? ' ' . $pv['moved_past'] . ' séance(s) reportée(s) à une date précise reprendront les créneaux.' : '' ?></small></label>
        <?= $slotRows($slots) ?>
        <div class="wide"><button class="btn primary" data-confirm="Recalculer les séances avec ces créneaux ? Les séances déjà pointées ne bougent pas.">Appliquer</button></div></form></details>
    <?php endif ?>
    <?php if ($e['status'] !== 'Suspendue'): ?>
    <div class="grid2">
      <div class="panel"><h3>Renouveler</h3><?php if (!$sch): ?><p class="muted small">Créez d'abord le forfait ci-dessus.</p><?php else: ?><p class="muted small" style="margin:0 0 8px">Même enseignant, mêmes créneaux. Les séances reprennent après le <?= fd(last_session_date((int) $e['id'])) ?>. Il reste <?= hrs(remaining_hours((int) $e['id'])) ?>.</p>
        <?php $std = standard_hours((int) $e['id']); $stepM = hours_step_min((int) $e['id']); $dues = unpaid_packages((int) $e['id']); $dueT = round(array_sum(array_column($dues, 'due')), 2); $lastH = (float) ($cur['hours'] ?? 0); $rh = enr_rhythm((int) $e['id']); ?>
        <form method="post" enctype="multipart/form-data" class="form" data-zero-warn data-renew data-price="<?= $price ?>" data-due="<?= $dueT ?>" data-step="<?= $stepM ?>"><?= csrf_field() ?><input type="hidden" name="act" value="enr_renew"><input type="hidden" name="id" value="<?= $e['id'] ?>">
          <label class="f">Heures achetées<input name="hours" inputmode="decimal" pattern="\s*\d+([.,]\d+)?\s*([hH:]\s*\d{0,2}\s*(min)?)?\s*" title="Par exemple 3, 9, 4h30 ou 4,5" autocomplete="off" value="<?= e(hours_value($std)) ?>" data-price="<?= $price ?>"></label>
          <label class="f">Prix du forfait<input disabled data-amount value="<?= money($price * $std) ?>"></label>
          <p class="small muted wide" style="margin:-4px 0 0">Forfait standard : <?= count($rh['durs']) ?> séance(s) de <?= e(implode(' + ', array_map(fn($d) => hrs($d / 60), $rh['durs']))) ?> par semaine × <?= (int) setting('semaines_forfait', '4') ?> semaines = <b><?= hrs($std) ?></b> · <?= money($price) ?> de l'heure · par tranches de <?= hrs($stepM / 60) ?>.
            <span class="row" style="gap:6px;margin-top:4px"><button type="button" class="btn small" data-set-hours="<?= e(hours_value($std)) ?>">Standard (<?= hrs($std) ?>)</button><?php if ($lastH > 0 && abs($lastH - $std) > 0.01): ?><button type="button" class="btn small" data-set-hours="<?= e(hours_value($lastH)) ?>">Comme le dernier (<?= hrs($lastH) ?>)</button><?php endif ?></span></p>
          <?php if ($dues): ?><p class="small wide" style="margin:0"><span class="pill p-warn">Solde dû des forfaits précédents : <?= money($dueT) ?></span> <?= e(implode(' · ', array_map(fn($d) => $d['code'] . ' ' . money($d['due']), $dues))) ?> — réglé en premier avec ce paiement.</p><?php endif ?>
          <p class="wide" style="margin:0"><?= $dues ? 'Total à encaisser (solde dû + nouveau forfait) : ' : 'Total à encaisser : ' ?><b data-total><?= money($dueT + $price * $std) ?></b> <span class="small" data-partial></span></p>
          <label class="f">Montant reçu (€)<input name="amount" type="number" step="0.01" min="0" required data-amount-input value="<?= number_format($dueT + $price * $std, 2, '.', '') ?>"></label><label class="f">Mode<select name="method"><?= options_html(modes_paiement()) ?></select></label>
          <label class="f wide">Justificatif<input type="file" name="proof" accept="image/*,application/pdf"></label><?= no_proof_fields() ?><div class="wide"><button class="btn primary">Renouveler</button></div></form><?php endif ?></div>
      <?= teacher_change_panel($e, $req, $grp) ?>
    </div>
    <?php endif ?>
    <div class="grid2">
      <?php if ($cur):
        $ps = rows('SELECT * FROM sessions WHERE package_id = ? ORDER BY date, start_min', [$cur['id']]);
        $counted = array_filter($ps, fn($x) => !in_array($x['status'], ST_REMPLACEES, true));
        $pmin = (int) ($cur['minutes'] ?: 60);
        $cap = package_capacity_min($cur);
        $plannedMin = (int) round(package_planned((int) $cur['id']) * 60);
        $curSch = row('SELECT * FROM schedules WHERE package_id = ? ORDER BY id DESC LIMIT 1', [$cur['id']]);
        if ($curSch && (json_decode($curSch['slots'], true) ?: [])) { $gap = schedule_plan((int) $curSch['id'], null, false); $missing = $gap['added']; $reliquat = $gap['left']; }
        else { $missing = intdiv(max(0, $cap - $plannedMin), max(1, $pmin)); $reliquat = max(0, $cap - $plannedMin) - $missing * $pmin; } ?>
      <div class="panel"><h3>Séances du forfait <?= e($cur['code']) ?></h3>
        <p class="small" style="margin:0 0 8px"><?= hrs($cap / 60) ?><?= (int) ($cur['carry_in_min'] ?? 0) ? ' (dont ' . (int) $cur['carry_in_min'] . ' min reportées)' : '' ?> · consommé : <b><?= hrs(package_consumed((int) $cur['id'])) ?></b> (durée réelle) · au planning : <b><?= count($counted) ?> séance(s)</b><?= count($ps) > count($counted) ? ' (+ ' . (count($ps) - count($counted)) . ' annulée(s), reportée(s) ou justifiée(s), remplacée(s))' : '' ?><?= $reliquat > 0 ? ' · <span class="pill p-info">reliquat ' . $reliquat . ' min, reporté au prochain forfait</span>' : '' ?></p>
        <?php if ($missing && $curSch && (json_decode($curSch['slots'], true) ?: [])): ?><form method="post" style="margin:0 0 8px"><?= csrf_field() ?><input type="hidden" name="act" value="sched_generate"><input type="hidden" name="id" value="<?= $curSch['id'] ?>"><span class="pill p-warn"><?= $missing ?> séance(s) manquante(s)</span> <button class="btn small primary">Compléter le planning</button></form>
        <?php elseif ($missing): ?><p class="pill p-warn wrap" style="margin:0 0 8px">Séances manquantes : donnez d'abord des créneaux à cette inscription.</p><?php endif ?>
        <?php $tsAll = rows("SELECT teacher_id, MIN(date) d1, MAX(date) d2 FROM sessions WHERE enrollment_id = ? AND status <> ? GROUP BY teacher_id ORDER BY d1", [(int) $e['id'], ST_ANNULEE]); $manyT = count($tsAll) > 1; ?>
        <?php if ($manyT): ?><p class="small" style="margin:0 0 8px"><b>Enseignantes successives :</b> <?= e(implode(' → ', array_map(fn($t) => teacher_name((int) $t['teacher_id']) . ' (du ' . fd($t['d1']) . ' au ' . fd($t['d2']) . ')', $tsAll))) ?></p><?php endif ?>
        <div class="tbl-wrap"><table><tbody><?php foreach ($ps as $x): ?><tr><td><a href="<?= url('admin/seance', ['id' => $x['id']]) ?>"><?= fd($x['date']) ?></a></td><td class="small"><?= e(teacher_name((int) $x['teacher_id'])) ?></td><td class="num"><?= hm((int) $x['start_min']) ?></td><td class="muted num"><?= session_duration_label($x) ?></td><td><?= pill($x['status']) ?><?= report_link_note($x, 'admin/seance') ?></td><td class="small"><?= report_summary($x) ?></td></tr><?php endforeach ?>
        <?php if (!$ps): ?><tr><td class="muted">Aucune séance.</td></tr><?php endif ?></tbody></table></div></div>
      <?php else: ?><div class="panel"><h3>Séances</h3><p class="muted" style="margin:0">Pas encore de forfait.</p></div><?php endif ?>
      <?php $hws = enrollment_homework((int) $e['id']); if ($hws): ?><div class="panel"><h3>Devoirs</h3><div class="tbl-wrap"><table><thead><tr><th>Devoir</th><th>À rendre</th><th>Statut</th><th>Rendu</th></tr></thead><tbody>
        <?php foreach ($hws as $hw): ?><tr><td><?= e($hw['title']) ?></td><td class="num"><?= fd($hw['due_date']) ?></td><td><?= hw_pill($hw) ?></td><td class="small"><?= $hw['file_path'] ? '<a href="' . url('fichier', ['rendu' => $hw['id']]) . '" target="_blank" rel="noopener">Fichier</a> ' : '' ?><?= e(mb_strimwidth((string) $hw['note'], 0, 80, '…')) ?><?= $hw['comment'] ? '<br><span class="muted">Commentaire : ' . e(mb_strimwidth((string) $hw['comment'], 0, 80, '…')) . '</span>' : '' ?></td></tr><?php endforeach ?>
      </tbody></table></div></div><?php endif ?>
      <div class="panel"><h3>Supports de l'élève</h3><p class="muted small" style="margin:0 0 8px">Résumés, fiches, audios… ajoutés par l'enseignante ou par vous. La famille les voit dans son espace.</p><?= supports_list(enrollment_supports((int) $e['id']), fn() => true) ?><details style="margin-top:8px"><summary class="small"><b>Ajouter un support</b></summary><?= support_form(['scope' => 'eleve', 'enrollment_id' => $e['id']], (bool) $e['group_id']) ?></details></div>
      <div class="panel"><h3>Salle de cours</h3><p class="muted small" style="margin:0 0 8px">Par défaut, l'outil choisi par l'enseignante (Zoom ou Google Meet). Vous pouvez imposer l'autre outil pour cet élève, ou un lien qui lui est propre.</p><?= enr_zoom_form($e) ?></div>
      <?php if ($e['status'] === 'Active'): ?>
      <div class="panel"><h3>Mettre en pause</h3><p class="muted small" style="margin:0 0 8px">L'élève arrête pour un temps (voyage, examens…) : les séances à venir sont annulées, le créneau est libéré et les heures restent sur son forfait. Vous le reprendrez avec « Reprendre les cours ».</p>
        <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="enr_pause"><input type="hidden" name="id" value="<?= $e['id'] ?>">
          <label class="f">Motif<input name="reason" required maxlength="255" placeholder="Ex. : voyage, examens, raisons familiales"></label>
          <label class="f">Pause à partir du<input type="date" name="pause_from" value="<?= today() ?>" min="<?= add_days(today(), -30) ?>" max="<?= add_days(today(), 90) ?>"></label>
          <label class="f">Reprise prévue le (facultatif)<input type="date" name="until" min="<?= today() ?>"></label>
          <div class="wide"><button class="btn" data-confirm="Mettre cette inscription en pause ? Les séances à venir seront annulées.">Mettre en pause</button></div></form></div>
      <?php endif ?>
      <?php $restEnd = remaining_hours((int) $e['id']); ?>
      <div class="panel"><h3>Statut de l'inscription</h3>
        <?php if ($e['status'] === 'Terminée'): ?><p class="small" style="margin:0 0 8px">Terminée<?= $e['ended_on'] ? ' le ' . fd($e['ended_on']) : '' ?><?= $e['end_reason'] ? ' · motif : <b>' . e($e['end_reason']) . '</b>' : '' ?>.</p><?php endif ?>
        <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="enr_status"><input type="hidden" name="id" value="<?= $e['id'] ?>">
        <?php if ($e['status'] === 'Terminée'): ?><input type="hidden" name="status" value="Active"><div class="wide"><button class="btn" data-confirm="Réactiver cette inscription ?">Réactiver l'inscription</button></div>
        <?php else: ?><input type="hidden" name="status" value="Terminée">
          <label class="f">Motif de la fin<select name="end_reason" required><option value="">Choisir…</option><?= options_html(array_combine(END_REASONS, END_REASONS), '') ?></select></label>
          <label class="f">Précision (facultatif)<input name="end_note" maxlength="40" placeholder="Ex. : déménagement"></label><label class="f">Arrêt à partir du<input type="date" name="end_date" value="<?= e(today()) ?>" min="<?= e(add_days(today(), -30)) ?>" max="<?= e(add_days(today(), 90)) ?>"></label>
          <?php if ($restEnd > 0.01): ?><p class="small wide" style="margin:0"><span class="pill p-warn">Il reste <?= hrs($restEnd) ?> sur le forfait</span> Décidez d'un remboursement ou d'un avoir avec la famille.</p><?php endif ?>
          <div class="wide"><button class="btn" data-confirm="<?= e('Terminer l\'inscription ? Les séances à venir seront annulées et l\'enseignante prévenue.' . ($restEnd > 0.01 ? ' Il reste ' . hrs($restEnd) . ' sur le forfait.' : '')) ?>">Terminer l'inscription</button></div><?php endif ?></form>
        <p class="muted small"><?= $e['status'] === 'Terminée' ? 'Réactiver remet l\'inscription active : ajoutez ensuite un forfait ou générez les séances si besoin.' : ($e['status'] === 'Suspendue' ? 'Pour reprendre, utilisez « Reprendre les cours » en haut de la page. « Terminée » = arrêt définitif.' : '« Terminée » = arrêt définitif : les séances à venir sont annulées et les créneaux libérés. Pour un arrêt temporaire, utilisez « Mettre en pause ».' )?></p></div>
      <?php $di = enrollment_delete_info((int) $e['id']); ?>
      <div class="panel"><h3>Supprimer l'inscription</h3>
      <?php if ($di['allowed']): ?>
        <p class="small" style="margin:0 0 8px">Pour une inscription créée par erreur. Sont supprimés : l'inscription, ses forfaits, ses <?= $di['sessions'] ?> séance(s) prévue(s)<?= $di['payments'] ? ' et ' . $di['payments'] . ' paiement(s) de forfait (' . money($di['paid']) . ')' : '' ?>. L'élève et ses frais d'inscription sont gardés. <b>Action définitive.</b></p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="enr_delete"><input type="hidden" name="id" value="<?= $e['id'] ?>"><button class="btn danger" data-confirm="Supprimer définitivement cette inscription<?= $di['payments'] ? ' et ses paiements' : '' ?> ?">Supprimer l'inscription</button></form>
      <?php else: ?>
        <p class="muted small" style="margin:0">Impossible : <?= $di['done'] ?> séance(s) déjà faite(s) ou payée(s) à l'enseignante. Pour arrêter les cours, passez l'inscription en « Terminée » : l'historique et les salaires restent justes.</p>
      <?php endif ?></div>
    </div>
    <?php return ob_get_clean();
}

/** Boutons Modifier + Supprimer d'un encaissement (la fenêtre de modification s'ouvre sur place). */
function pay_actions(array $pa): string
{
    $id = (int) $pa['id'];
    $h = '<button type="button" class="btn small ghost" data-open="dlgPayEdit' . $id . '">Modifier</button> ' . pay_delete_button($pa);
    $h .= '<dialog id="dlgPayEdit' . $id . '"><form method="post" enctype="multipart/form-data"><input type="hidden" name="_csrf" value="' . csrf_token() . '"><input type="hidden" name="act" value="pay_edit"><input type="hidden" name="payment_id" value="' . $id . '">'
        . '<h3>Modifier l\'encaissement ' . e($pa['code']) . '</h3><p class="muted small" style="margin:0">' . e($pa['kind']) . '. La modification est notée au journal.</p><div class="form">'
        . '<label class="f">Montant (€)<input name="amount" type="number" step="0.01" min="0.01" required value="' . e($pa['amount']) . '"></label>'
        . '<label class="f">Date<input name="date" type="date" max="' . today() . '" required value="' . e($pa['paid_on']) . '"></label>'
        . '<label class="f">Mode<select name="method">' . options_html(array_values(array_unique(array_merge(modes_paiement(), array_filter([(string) $pa['method']])))), $pa['method']) . '</select></label>'
        . '<label class="f">Remplacer le justificatif<input type="file" name="proof" accept="image/*,application/pdf"></label>'
        . '<label class="f wide">Note<input name="note" maxlength="250" value="' . e($pa['note'] ?? '') . '"></label></div>'
        . '<div class="row right"><button type="button" class="btn" data-close>Annuler</button><button class="btn primary">Enregistrer</button></div></form></dialog>';
    return $h;
}
function pay_delete_button(array $pa): string
{
    $warn = $pa['kind'] === "Frais d'inscription" ? " Les frais d'inscription de l'élève redeviendront à payer." : '';
    return '<form method="post" class="inline"><input type="hidden" name="_csrf" value="' . csrf_token() . '"><input type="hidden" name="act" value="pay_delete"><input type="hidden" name="payment_id" value="' . (int) $pa['id'] . '">'
        . '<button class="btn small ghost danger" data-confirm="Supprimer cet encaissement de ' . e(money($pa['amount'])) . ' (' . e($pa['code']) . ') ?' . e($warn) . '">Supprimer</button></form>';
}

/* ---------------- forfaits ---------------- */
function admin_view_forfaits(): string
{
    $f = get('f', 'actifs');
    $q = trim((string) get('q', ''));
    // recherche : nom de l'élève, téléphone, code (forfait, inscription), enseignante ou formation
    // une recherche porte sur tous les forfaits, y compris les inscriptions en pause ou terminées
    $where = $f === 'tous' || $q !== '' ? [] : ["e.status = 'Active'"];
    $args = [];
    if ($q !== '') {
        [$sw, $args] = search_where($q, ['st.name', 'p.code', 'e.code', 't.name', 'c.name', 'e.topics_label', 'f.parent_name'], ['f.phone']);
        $where[] = $sw;
    }
    $list = rows("SELECT p.*, e.id eid, e.code ecode, e.course_id, e.topics_label, e.type, e.status es, c.name cn, st.name sn, t.name tn FROM packages p JOIN enrollments e ON e.id = p.enrollment_id JOIN courses c ON c.id = e.course_id
        JOIN students st ON st.id = e.student_id LEFT JOIN families f ON f.id = st.family_id JOIN teachers t ON t.id = e.teacher_id " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY p.id DESC', $args);
    $lastPkg = [];
    foreach ($list as $pk) $lastPkg[$pk['eid']] = max($lastPkg[$pk['eid']] ?? 0, (int) $pk['id']);
    $pkIds = array_map(fn($x) => (int) $x['id'], $list);
    if ($q !== '') [$swp, $argp] = search_where($q, ['st.name', 'pa.code', 'f.parent_name', 'pk.code', 'en.code', 'tt.name', 'cc.name'], ['f.phone']);
    $pays = $q !== '' ? rows('SELECT pa.*, st.name FROM payments pa JOIN students st ON st.id = pa.student_id LEFT JOIN families f ON f.id = st.family_id LEFT JOIN packages pk ON pk.id = pa.package_id
            LEFT JOIN enrollments en ON en.id = pk.enrollment_id LEFT JOIN teachers tt ON tt.id = en.teacher_id LEFT JOIN courses cc ON cc.id = en.course_id WHERE ' . $swp . ' ORDER BY pa.paid_on DESC, pa.id DESC', $argp)
        : rows('SELECT pa.*, st.name FROM payments pa JOIN students st ON st.id = pa.student_id ORDER BY pa.paid_on DESC, pa.id DESC LIMIT 2000');
    [$pays, $nPay, $pgP, $pagesP] = page_slice($pays, 15, 'pgp');
    ob_start(); ?>
    <?= head_block('Forfaits et paiements', "Heures consommées = séances faites + absences non justifiées" . ". Frais d'inscription de " . money(frais()) . ' demandés une seule fois par élève.') ?>
    <form method="get" class="row" style="margin-bottom:8px"><input type="hidden" name="p" value="admin/forfaits"><input type="hidden" name="f" value="<?= e($f) ?>">
      <input type="search" name="q" value="<?= e($q) ?>" placeholder="Élève, téléphone, code FOR / INS, enseignante, formation…" aria-label="Rechercher un forfait" style="flex:1;min-width:220px">
      <button class="btn">Rechercher</button><?php if ($q !== ''): ?><a class="btn ghost" href="<?= url('admin/forfaits', ['f' => $f]) ?>">Effacer</a><?php endif ?></form>
    <?php $renews = renewals_list(); ?>
    <div class="filters"><?php foreach (['actifs' => 'Inscriptions actives', 'renouveler' => 'À renouveler (' . count($renews) . ')', 'du' => 'Avec solde dû', 'tous' => 'Tous'] as $k => $l): ?><a href="<?= url('admin/forfaits', ['f' => $k] + ($q !== '' ? ['q' => $q] : [])) ?>" aria-current="<?= $f === $k ? 'true' : 'false' ?>"><?= $l ?></a><?php endforeach ?></div>
    <?php if ($f === 'renouveler'):
        if ($q !== '') $renews = array_values(array_filter($renews, fn($x) => stripos($x['sn'] . ' ' . $x['tn'] . ' ' . $x['cn'] . ' ' . $x['phone'], $q) !== false));
        foreach (['Forfaits terminés' => true, 'Bientôt terminés (' . hrs(seuil_renouvellement()) . ' ou moins)' => false] as $title => $isEnd): $grp = array_values(array_filter($renews, fn($x) => $x['ended'] === $isEnd)); ?>
      <div class="panel"><h3><?= e($title) ?> <span class="pill <?= $isEnd ? 'p-bad' : 'p-warn' ?>"><?= count($grp) ?></span></h3>
        <?php if (!$grp): ?><p class="muted small" style="margin:0">Aucun.</p><?php else: ?>
        <div class="tbl-wrap"><table><thead><tr><th>Élève · cours</th><th>Reste</th><th><?= $isEnd ? 'Dernière séance' : 'Prochaine séance' ?></th><th>Dernière relance</th><th></th></tr></thead><tbody>
        <?php foreach ($grp as $x): $late = $x['keep_until'] && $x['keep_until'] < today(); ?>
          <tr><td><b><?= e($x['sn']) ?></b><br><span class="muted small"><?= e(enr_title($x)) ?> · <?= e($x['tn']) ?></span></td>
            <td class="num"><?= hrs($x['rest']) ?></td>
            <td><?= $isEnd ? ($x['last'] ? fd($x['last']) : '—') : ($x['next'] ? fd($x['next']) : '—') ?><?php if ($isEnd && $x['keep_until']): ?><br><span class="small <?= $late ? '' : 'muted' ?>" style="<?= $late ? 'color:var(--bad);font-weight:700' : '' ?>"><?= $late ? 'Créneau à libérer ? (gardé jusqu\'au ' . fd($x['keep_until']) . ')' : 'Créneau gardé jusqu\'au ' . fd($x['keep_until']) ?></span><?php endif ?></td>
            <td class="small"><?= $x['renew_reminded_at'] ? fd(substr((string) $x['renew_reminded_at'], 0, 10)) : '<span class="muted">jamais</span>' ?></td>
            <td class="r"><div class="row right" style="gap:6px">
              <?php if ($x['phone']): ?><form method="post" target="_blank"><?= csrf_field() ?><input type="hidden" name="act" value="enr_renew_remind"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>"><button class="btn small primary" data-reload-later="1500"><?= $x['renew_reminded_at'] ? 'Relancer à nouveau' : 'Relancer' ?></button></form><?php endif ?>
              <a class="btn small" href="<?= url('admin/inscription', ['id' => $x['id']]) ?>"><?= $late ? 'Libérer ou renouveler' : 'Renouveler' ?></a></div>
              <details class="small" style="text-align:left;margin-top:4px"><summary>Voir le message</summary><?= copy_box('rn' . $x['id'], msg_renew($x), (string) $x['phone']) ?></details></td></tr>
        <?php endforeach ?></tbody></table></div><?php endif ?></div>
    <?php endforeach ?>
      <p class="muted small">Les familles qui ont activé les notifications reçoivent aussi un rappel automatique sur leur téléphone (une fois au seuil, une fois à la fin du forfait). Le créneau d'un forfait terminé reste gardé <?= keep_slot_days() ?> jours (Paramètres → Réglages), puis il vous est signalé au tableau de bord.</p>
    <?php else: ?>
    <div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Forfait</th><th>Élève · cours</th><th>Début</th><th>Heures</th><th class="r">Prix</th><th class="r">Encaissé</th><th class="r">Solde</th><th>Paiement</th><th></th></tr></thead><tbody>
    <?php $shown = $f === 'du' ? array_filter($list, fn($pk) => (float) $pk['price'] - package_paid((int) $pk['id']) > 0.01) : $list;
    [$shown, $nPk, $pgK, $pagesK] = page_slice($shown);
    foreach ($shown as $pk): $c = package_consumed((int) $pk['id']); $pd = package_paid((int) $pk['id']); $sol = (float) $pk['price'] - $pd; $low = (float) $pk['hours'] - $c <= seuil_renouvellement(); ?>
      <tr><td class="mono"><?= e($pk['code']) ?></td><td><b><?= e($pk['sn']) ?></b><?= $pk['es'] !== 'Active' ? ' <span class="pill p-mute">inscription ' . e(mb_strtolower((string) $pk['es'])) . '</span>' : '' ?><br><span class="muted small"><?= e(enr_title($pk)) ?> · <?= e($pk['type']) ?> · <?= e($pk['tn']) ?></span></td><td><?= fd($pk['start_date']) ?></td>
        <td style="min-width:130px"><span class="num small"><?= hrs($c) ?> / <?= hrs($pk['hours']) ?></span><div class="bar"><i class="<?= $low ? 'low' : '' ?>" style="width:<?= min(100, $c / max(0.01, $pk['hours']) * 100) ?>%"></i></div></td>
        <td class="r num"><?= money($pk['price']) ?></td><td class="r num"><?= money($pd) ?></td><td class="r num" style="<?= $sol > 0.01 ? 'color:var(--bad);font-weight:800' : '' ?>"><?= money(max(0, $sol)) ?></td><td><?= pill(pay_status((float) $pk['price'], $pd)) ?></td>
        <td class="r"><a class="btn small <?= $lastPkg[$pk['eid']] === (int) $pk['id'] && $low ? 'primary' : '' ?>" href="<?= url('admin/inscription', ['id' => $pk['eid']]) ?>"><?= $sol > 0.01 ? 'Encaisser' : ($lastPkg[$pk['eid']] === (int) $pk['id'] && $low ? 'Renouveler' : 'Ouvrir') ?></a></td></tr>
    <?php endforeach ?><?php if (!$list): ?><tr><td colspan="9" class="muted"><?= $q !== '' ? 'Aucun forfait ne correspond à « ' . e($q) . ' »' . ($f !== 'tous' ? ' parmi les inscriptions actives : essayez « Tous ».' : '.') : 'Aucun forfait.' ?></td></tr><?php endif ?></tbody></table></div><?= pager($nPk, $pgK, $pagesK, 'admin/forfaits', ['f' => $f, 'q' => $q, 'pgp' => get('pgp')], 'forfaits') ?></div>
    <?php endif ?>
    <div class="panel"><h3><?= $q !== '' ? 'Paiements de « ' . e($q) . ' »' : 'Derniers paiements' ?></h3><div class="tbl-wrap"><table><thead><tr><th>Date</th><th>Élève</th><th>Objet</th><th>Mode</th><th class="r">Montant</th><th></th></tr></thead><tbody>
      <?php if (!$pays): ?><tr><td colspan="6" class="muted">Aucun paiement.</td></tr><?php endif ?>
      <?php foreach ($pays as $pa): ?><tr><td><?= fd($pa['paid_on']) ?></td><td><?= e($pa['name']) ?><?= ($fo = payment_formation($pa)) !== '' ? '<br><span class="muted small">' . e($fo) . '</span>' : '' ?></td><td><?= e($pa['kind']) ?> <span class="mono muted"><?= e($pa['code']) ?></span></td><td><?= e($pa['method']) ?></td><td class="r num"><?= money($pa['amount']) ?></td><td class="r"><?= $pa['proof_path'] ? '<a href="' . url('fichier', ['pay' => $pa['id']]) . '" target="_blank">Justificatif</a> ' : '' ?><?= pay_actions($pa) ?></td></tr><?php endforeach ?>
    </tbody></table></div><?= pager($nPay, $pgP, $pagesP, 'admin/forfaits', ['f' => $f, 'q' => $q, 'pg' => get('pg')], 'paiements', 'pgp') ?></div>
    <?php return ob_get_clean();
}

/* ---------------- salaires ---------------- */
function admin_view_salaires(): string
{
    $m = get('m', substr(today(), 0, 7));
    $months = array_unique(array_merge([substr(today(), 0, 7), substr(add_days(monday(today()), -31), 0, 7)], array_column(rows("SELECT DISTINCT substr(date,1,7) m FROM sessions ORDER BY m DESC LIMIT 18"), 'm')));
    rsort($months);
    $all = [];
    foreach (rows('SELECT id, name, code FROM teachers ORDER BY name') as $t) { $pr = payroll($m, (int) $t['id']); if ($pr['hours'] > 0 || $pr['planned'] > 0) $all[] = $t + $pr; }
    ob_start(); ?>
    <?= head_block('Salaires des enseignants', (pay_mode() === 'eleve' ? "Payé à l'heure et par élève" : "Payé à l'heure de cours (une séance de groupe compte une fois)") . ", au tarif commun ou au tarif propre de l'enseignante (Paramètres → Rémunération). Comptent : séances faites et absences non justifiées. Une absence justifiée est reportée, donc pas payée.") ?>
    <div class="row" style="justify-content:space-between"><form class="row" method="get"><input type="hidden" name="p" value="admin/salaires"><select name="m" data-autosubmit aria-label="Mois"><?php foreach ($months as $mm): ?><option value="<?= $mm ?>" <?= $mm === $m ? 'selected' : '' ?>><?= month_label($mm) ?></option><?php endforeach ?></select></form> </div>
    <div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Enseignant</th><th>Détail par matière</th><th class="r">Heures réalisées</th><th class="r">Encore prévues</th><th class="r">À payer</th><th></th></tr></thead><tbody>
    <?php foreach ($all as $r): $txt = 'Relevé ' . month_label($m) . ' — ' . $r['name'] . "\n" . implode("\n", array_map(fn($l) => $l['subject'] . ' : ' . hrs($l['hours']) . ' × ' . money_pay($l['rate']) . ' = ' . money_pay($l['amount']), $r['lines'])) . "\nTotal : " . hrs($r['hours']) . ' = ' . money_pay($r['amount']) . "\n" . institut(); ?>
      <tr><td><b><?= e($r['name']) ?></b><br><span class="mono muted"><?= e($r['code']) ?></span></td>
        <td><?php foreach ($r['lines'] as $l): ?><?= e($l['subject']) ?> : <?= hrs($l['hours']) ?> × <?= money_pay($l['rate']) ?><?= $l['missing_rate'] ? ' <span class="pill p-bad">tarif manquant</span>' : '' ?><br><?php endforeach ?><?= $r['lines'] ? '' : '<span class="muted">—</span>' ?>
          <?php if (!empty($r['sessions'])): ?><details class="small" style="margin-top:6px"><summary class="muted">Détail par séance (<?= count($r['sessions']) ?>)</summary>
            <?php foreach ($r['sessions'] as $d): ?><div><?= fd($d['date']) ?> <?= hm((int) $d['start']) ?> · <?= e(implode(', ', array_unique($d['names']))) ?> · <?= e($d['type']) ?><?= $d['group'] ? ' (groupe)' : '' ?> · <?= hrs($d['min'] / 60) ?> × <?= $d['rate'] === null ? '<span class="pill p-bad">tarif manquant</span>' : money_pay($d['rate']) ?> = <b><?= money_pay($d['amount']) ?></b></div><?php endforeach ?></details><?php endif ?></td>
        <td class="r num"><?= hrs($r['hours']) ?></td><td class="r num muted"><?= hrs($r['planned']) ?></td><td class="r num"><b><?= money_pay($r['amount']) ?></b></td>
        <td class="r"><div class="row right"><textarea hidden id="rel<?= $r['id'] ?>"><?= e($txt) ?></textarea><button type="button" class="btn small" data-copy="rel<?= $r['id'] ?>">Copier le relevé</button>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>"><input type="hidden" name="month" value="<?= $m ?>">
          <?php if ($r['closed']): ?><span class="pill p-mute">Clôturé</span> <button class="btn small ghost" name="act" value="payroll_reopen" data-confirm="Rouvrir ce mois pour cet enseignant ?">Rouvrir</button>
          <?php else: ?><button class="btn small" name="act" value="payroll_close" data-confirm="Clôturer ce mois ? Les séances ne pourront plus être modifiées.">Clôturer</button><?php endif ?></form></div></td></tr>
    <?php endforeach ?>
    <?php if ($all): ?><tr class="total"><td colspan="2">Total <?= month_label($m) ?></td><td class="r num"><?= hrs(array_sum(array_column($all, 'hours'))) ?></td><td class="r num muted"><?= hrs(array_sum(array_column($all, 'planned'))) ?></td><td class="r num"><?= money_pay(array_sum(array_column($all, 'amount'))) ?></td><td></td></tr>
    <?php else: ?><tr><td colspan="6" class="muted">Aucune séance ce mois-ci.</td></tr><?php endif ?>
    </tbody></table></div></div>
    <?php return ob_get_clean();
}

/* ---------------- candidatures et demandes de modification de profil ---------------- */
function profile_request_panel(array $pq): string
{
    $h = '<div class="panel" style="border-color:var(--warn)"><h3>Demande de modification du profil · ' . e($pq['tn']) . ' <span class="muted small">' . e(fdt($pq['created_at'])) . '</span></h3><div class="tbl-wrap"><table class="prof-diff"><thead><tr><th></th><th>Actuel</th><th>Demandé</th></tr></thead><tbody>';
    foreach (teacher_profile_diff($pq) as $lbl => [$a, $b]) $h .= '<tr><td><b>' . e($lbl) . '</b></td><td class="small">' . e($a ?: '—') . '</td><td class="small' . ($a !== $b ? ' new' : '') . '">' . e($b ?: '—') . '</td></tr>';
    $h .= '</tbody></table></div><div class="row" style="margin-top:8px"><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="act" value="profreq_accept"><input type="hidden" name="id" value="' . $pq['id'] . '"><button class="btn primary small">Accepter</button></form>'
        . '<form method="post" class="row">' . csrf_field() . '<input type="hidden" name="act" value="profreq_refuse"><input type="hidden" name="id" value="' . $pq['id'] . '"><input name="reason" placeholder="Raison du refus (vue par l\'enseignante)" maxlength="250" style="min-width:240px"><button class="btn small">Refuser</button></form></div></div>';
    return $h;
}
function cand_panel_html(): string
{
    $f = get('f', 'nouvelles');
    $st = ['nouvelles' => APP_PENDING, 'acceptees' => 'Acceptée', 'refusees' => 'Refusée'][$f] ?? APP_PENDING;
    $list = rows('SELECT * FROM teacher_applications WHERE status = ? ORDER BY received_at DESC', [$st]);
    [$list, $nApp, $pgA, $pagesA] = page_slice($list);
    $id = (int) get('id', reset($list)['id'] ?? 0);
    $a = $id ? row('SELECT * FROM teacher_applications WHERE id = ?', [$id]) : null;
    $link = base_url() . '/index.php?p=candidature';
    ob_start(); ?>
    <div class="panel"><div class="row"><span class="small">Lien de candidature à donner :</span><input id="candUrl" readonly value="<?= e($link) ?>" style="flex:1;min-width:0"><button type="button" class="btn small" data-copy="candUrl">Copier</button><a class="btn small ghost" href="<?= e($link) ?>" target="_blank" rel="noopener">Ouvrir</a><a class="btn small ghost" href="<?= url('admin/parametres', ['t' => 'sources']) ?>#candidature">QR code</a></div></div>
    <div class="split">
      <div><div class="filters"><?php foreach (['nouvelles' => 'À examiner', 'acceptees' => 'Acceptées', 'refusees' => 'Refusées'] as $k => $l): ?><a href="<?= url('admin/enseignantes', ['v' => 'cand', 'f' => $k]) ?>" aria-current="<?= $f === $k ? 'true' : 'false' ?>"><?= e($l) ?></a><?php endforeach ?></div>
        <div class="dlist"><?php foreach ($list as $x): ?><a href="<?= url('admin/enseignantes', qs(['v' => 'cand', 'f' => $f, 'pg' => $pgA, 'id' => $x['id']])) ?>" aria-current="<?= $a && $x['id'] == $a['id'] ? 'true' : 'false' ?>"><span class="l1"><span><?= e($x['name']) ?></span><?= pill($x['status']) ?></span>
          <span class="l2"><?= e(implode(', ', array_map(fn($c) => courses()[(int) $c]['name'] ?? '?', json_decode((string) $x['courses'], true) ?: []))) ?> · <?= e(date('d/m', strtotime($x['received_at'] . ' UTC'))) ?></span></a><?php endforeach ?>
        <?php if (!$list): ?><p class="muted">Aucune candidature ici.</p><?php endif ?></div>
        <?= pager($nApp, $pgA, $pagesA, 'admin/enseignantes', ['v' => 'cand', 'f' => $f] + ($id ? ['id' => $id] : []), 'candidatures') ?></div>
      <div class="panel"><?php if (!$a): ?><p class="muted">Sélectionnez une candidature.</p><?php else:
        $dis = json_decode((string) $a['dispo'], true) ?: [];
        $cn = array_map(fn($c) => courses()[(int) $c]['name'] ?? '?', json_decode((string) $a['courses'], true) ?: []);
        $tags = fn(string $csv) => implode('', array_map(fn($x) => '<span class="pill p-mute">' . e(trim($x)) . '</span>', array_filter(explode(',', $csv))));
        $ini = mb_strtoupper(mb_substr(trim(preg_replace('/[^\p{L} ]/u', '', (string) $a['name'])), 0, 1)) . mb_strtoupper(mb_substr((string) (explode(' ', trim((string) $a['name']))[1] ?? ''), 0, 1));
        $byDay = array_fill(0, 7, []); foreach ($dis as $d) $byDay[(int) $d['jour']][] = $d; ?>
        <div class="cand-head"><span class="cand-avatar" aria-hidden="true"><?= e($ini) ?></span><div><h3><?= e($a['name']) ?> <?= pill($a['status']) ?></h3>
          <div class="small muted"><span class="mono"><?= e($a['code']) ?></span> · <?= e($a['gender'] === 'Masculin' ? 'Enseignant' : 'Enseignante') ?> · <?= e($a['country'] ?: 'pays non indiqué') ?> · reçue le <?= e(fdt($a['received_at'])) ?></div></div></div>
        <?php if ($a['status'] === APP_PENDING): ?><div class="cand-actions"><div class="row">
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="cand_accept"><input type="hidden" name="id" value="<?= $a['id'] ?>"><button class="btn primary" data-confirm="Créer la fiche enseignante de <?= e($a['name']) ?> avec ses formations et disponibilités ?">Accepter et créer la fiche</button></form>
          <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="act" value="cand_refuse"><input type="hidden" name="id" value="<?= $a['id'] ?>"><input name="reason" placeholder="Raison du refus" maxlength="250" style="min-width:180px"><button class="btn">Refuser</button></form></div>
          <p class="muted small" style="margin:6px 0 0">« Accepter » crée la fiche (statut Actif). Vous créez ensuite son code d'accès depuis la fiche.</p></div>
        <?php elseif ($a['status'] === 'Acceptée' && $a['teacher_id']): ?><div class="cand-actions"><a class="btn primary" href="<?= url('admin/enseignant', ['id' => $a['teacher_id']]) ?>">Ouvrir la fiche enseignante</a></div>
        <?php elseif ($a['reason']): ?><div class="cand-actions"><span class="small">Motif du refus : <?= e($a['reason']) ?></span></div><?php endif ?>
        <div class="cand-sec"><h4>Contact</h4><div class="row"><b class="num"><?= e(tel_show($a['phone'])) ?></b><a class="btn small" href="<?= e(wa_link((string) $a['phone'], 'Bonjour ' . $a['name'] . ', merci pour votre candidature à ' . institut() . '.')) ?>" target="_blank" rel="noopener">Écrire sur WhatsApp</a><?php if ($a['email']): ?><a class="btn small ghost" href="mailto:<?= e($a['email']) ?>"><?= e($a['email']) ?></a><?php endif ?></div>
          <?php if ($a['languages']): ?><p class="small muted" style="margin:6px 0 0">Langues : <?= e($a['languages']) ?></p><?php endif ?></div>
        <div class="cand-sec"><h4>Ce qu'elle enseigne</h4><div class="cand-tags"><?php foreach ($cn as $c): ?><span class="pill p-info"><?= e($c) ?></span><?php endforeach ?><?php if (!$cn): ?><span class="muted small">Aucune formation cochée</span><?php endif ?></div>
          <p class="small muted" style="margin:8px 0 4px">Niveaux</p><div class="cand-tags"><?= $tags((string) $a['levels']) ?: '—' ?></div>
          <p class="small muted" style="margin:8px 0 4px">Public</p><div class="cand-tags"><?= $tags((string) $a['audiences']) ?: '—' ?></div>
          <p class="small muted" style="margin:8px 0 4px">Types de cours</p><div class="cand-tags"><?= $tags((string) $a['types']) ?: '—' ?></div></div>
        <div class="cand-sec"><h4>Disponibilités (heure d'Alger)</h4><?php if ($dis): ?><div class="cand-week"><?php foreach (J3 as $i => $jn): ?><div class="<?= $byDay[$i] ? '' : 'off' ?>"><b><?= e($jn) ?></b><?php foreach ($byDay[$i] as $d): ?><span><?= hm((int) $d['debut']) ?>–<?= hm((int) $d['fin']) ?></span><?php endforeach ?></div><?php endforeach ?></div><?php else: ?><p class="muted small" style="margin:0">Aucune plage indiquée.</p><?php endif ?></div>
        <?php if ($a['bio']): ?><div class="cand-sec"><h4>Présentation</h4><p class="small" style="white-space:pre-line;margin:0"><?= e($a['bio']) ?></p></div><?php endif ?>
        <?php if ($a['file_path']): ?><div class="cand-sec"><a class="btn" href="<?= url('fichier', ['cand' => $a['id']]) ?>" target="_blank" rel="noopener">Voir le diplôme / CV</a></div><?php endif ?>
        <div class="cand-sec"><h4>Notes internes <span class="muted small">(non visibles par la candidate)</span></h4><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="cand_note"><input type="hidden" name="id" value="<?= $a['id'] ?>"><textarea name="notes" rows="3" maxlength="2000" placeholder="Entretien prévu, impressions, points à vérifier…" style="width:100%"><?= e((string) ($a['admin_notes'] ?? '')) ?></textarea><button class="btn small" style="margin-top:6px">Enregistrer la note</button></form></div>
      <?php endif ?></div>
    </div>
    <?php return ob_get_clean();
}

/** Rubrique « Enseignantes » : liste, candidatures, demandes de modification de profil. */
function admin_view_enseignantes(?string $force = null): string
{
    $tab = $force ?? get('v', 'liste');
    if (!in_array($tab, ['liste', 'cand', 'profils'], true)) $tab = 'liste';
    $pend = teacher_profile_pending();
    $nCand = (int) val('SELECT COUNT(*) FROM teacher_applications WHERE status = ?', [APP_PENDING]);
    $tabs = ['liste' => ['Liste', 0], 'cand' => ['Candidatures', $nCand], 'profils' => ['Demandes de profil', count($pend)]];
    ob_start(); ?>
    <?= head_block('Enseignantes', 'Vos enseignantes, les nouvelles candidatures et les demandes de modification de profil.', $tab === 'liste' ? '<a class="btn primary small" href="' . url('admin/enseignant') . '">Ajouter une enseignante</a>' : '') ?>
    <nav class="tabs"><?php foreach ($tabs as $k => [$l, $n]): ?><a href="<?= url('admin/enseignantes', ['v' => $k]) ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= $l ?><?= $n ? ' <span class="pill p-warn">' . $n . '</span>' : '' ?></a><?php endforeach ?></nav>
    <?php if ($tab === 'cand'): echo cand_panel_html();
    elseif ($tab === 'profils'):
        foreach ($pend as $pq) echo profile_request_panel($pq);
        if (!$pend): ?><div class="panel"><p class="muted" style="margin:0">Aucune demande de modification de profil en attente.</p></div><?php endif;
    else: $ts = teachers_full(); ?>
            <div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Enseignante</th><th>Formations</th><th>Niveaux · public · types</th><th class="r">Élèves</th><th>Accès</th><th></th></tr></thead><tbody>
            <?php foreach ($ts as $t): ?><tr><td><b><?= e($t['name']) ?></b><br><span class="mono muted"><?= e($t['code']) ?></span> <?= $t['status'] !== 'Actif' ? pill('Inactif') : '' ?></td>
              <td style="min-width:220px"><?php foreach ($t['course_ids'] as $c): ?><span class="pill p-mute" style="margin:0 4px 4px 0"><?= e(courses()[$c]['name'] ?? '?') ?></span><?php endforeach ?></td>
              <td class="small"><?= e($t['levels']) ?><br><?= e($t['audiences']) ?><br><?= e($t['types']) ?></td><td class="r num"><a href="<?= url('admin/enseignant', ['id' => $t['id']]) ?>#eleves" title="Voir ses élèves"><?= $t['students'] ?> / <?= (int) $t['max_students'] ?></a><br><a class="small" href="<?= url('admin/eleves', ['ens' => $t['id']]) ?>">voir</a></td>
              <td><?= $t['access_hash'] ? pill('Actif') : '<span class="muted small">pas de code</span>' ?></td><td class="r"><a class="btn small" href="<?= url('admin/enseignant', ['id' => $t['id']]) ?>">Modifier</a></td></tr><?php endforeach ?>
            </tbody></table></div></div>
    <?php endif;
    return ob_get_clean();
}
function admin_view_candidatures(): string { return admin_view_enseignantes('cand'); }

/* ---------------- paramètres ---------------- */
function admin_view_parametres(): string
{
    $tab = get('t', 'catalogue');
    if ($tab === 'enseignants') redirect(url('admin/enseignantes'));
    $tabsAll = ['identite' => 'Identité', 'catalogue' => 'Catalogue', 'tarifs' => 'Tarifs élèves', 'remuneration' => 'Rémunération', 'reglages' => 'Réglages', 'listes' => 'Listes', 'messages' => 'Messages WhatsApp', 'sources' => 'Sources des demandes', 'supports' => 'Supports de cours', 'comptes' => 'Comptes', 'journal' => 'Journal', 'numeros' => 'Numéros perdus'];
    $tabs = array_filter($tabsAll, fn($k) => can_page('parametres', $k), ARRAY_FILTER_USE_KEY);
    ob_start(); ?>
    <?= head_block('Paramètres', 'Ce qui se règle une fois et s\'applique partout.') ?>
    <nav class="tabs"><?php foreach ($tabs as $k => $l): ?><a href="<?= url('admin/parametres', ['t' => $k]) ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= $l ?></a><?php endforeach ?></nav>
    <?php
    switch ($tab) {
        case 'supports':
            $props = rows("SELECT * FROM supports WHERE scope = 'proposition' AND status = 'Proposé' ORDER BY id");
            if ($props): $canDecide = can('supports', 2); ?>
            <div class="panel" id="propositions" style="border-color:var(--warn)"><h3>Propositions des enseignantes <span class="muted small"><?= count($props) ?></span></h3>
              <p class="small muted" style="margin:0 0 8px">Ouvrez le document, corrigez si besoin le titre ou la formation, puis validez (il entre dans la bibliothèque, avec le nom de l'enseignante) ou refusez avec un motif. L'enseignante a déclaré avoir les droits sur ce document.</p>
              <?php foreach ($props as $pp): $href = $pp['file_path'] ? url('fichier', ['sup' => $pp['id']]) : (string) $pp['url']; ?>
              <div style="border-top:1px solid var(--line,#eee);padding:10px 0">
                <p style="margin:0 0 6px"><b><?= e($pp['title']) ?></b> · <?= e(teacher_name((int) $pp['author_id'])) ?> · <?= e(courses()[(int) $pp['course_id']]['name'] ?? '—') ?> · <?= e(fdt((string) $pp['created_at'])) ?> <a class="btn small" href="<?= e($href) ?>" target="_blank" rel="noopener">Ouvrir</a></p>
                <?php if ($pp['note']): ?><p class="small" style="margin:0 0 6px"><?= e($pp['note']) ?></p><?php endif ?>
                <?php if ($canDecide): ?><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="support_decide"><input type="hidden" name="id" value="<?= $pp['id'] ?>">
                  <label class="f">Titre<input name="title" maxlength="255" value="<?= e($pp['title']) ?>"></label>
                  <label class="f">Formation<select name="course_id"><?= options_html(array_map(fn($c) => $c['name'], courses()), (int) $pp['course_id']) ?></select></label>
                  <label class="f wide">Description<input name="note" maxlength="500" value="<?= e((string) $pp['note']) ?>"></label>
                  <label class="f wide">Motif si refus<input name="reason" maxlength="255" placeholder="Ex. : document protégé par droits d'auteur, qualité insuffisante…"></label>
                  <div class="wide row"><button class="btn primary small" name="decision" value="ok">Valider et ajouter à la bibliothèque</button><button class="btn small" name="decision" value="no">Refuser</button></div></form><?php endif ?>
              </div><?php endforeach ?></div>
            <?php endif;
            $all = rows("SELECT * FROM supports WHERE scope = 'formation' ORDER BY created_at DESC");
            $byC = [];
            foreach ($all as $x) $byC[(int) $x['course_id']][] = $x; ?>
            <div class="panel"><h3>Ajouter un support à une formation</h3><p class="muted small" style="margin:0 0 8px">Livre, programme, fichier PDF, audio ou lien. Visible par les enseignantes qui enseignent cette formation et par l'administration (pas par les familles). Les enseignantes ajoutent elles-mêmes les supports destinés à un élève.</p>
              <?= str_replace('<label class="f wide">Titre', '<label class="f wide">Formation<select name="course_id" required><option value="">—</option>' . options_html(array_map(fn($c) => $c['name'], courses()), null) . '</select></label><label class="f wide">Titre', support_form(['scope' => 'formation'])) ?></div>
            <div class="panel"><h3>Importer une liste de livres</h3><p class="muted small" style="margin:0 0 8px">Fichier CSV avec les colonnes : collection ; titre ; lien (Drive ou autre) ; formation (facultatif : nom exact de la formation, sinon la formation choisie ci-dessous). Chaque ligne devient un support de la bibliothèque de la formation ; un lien déjà présent est ignoré, vous pouvez donc recharger la même liste sans doublon.</p>
              <form method="post" enctype="multipart/form-data" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="support_import">
                <label class="f">Formation par défaut<select name="course_id"><option value="">— (colonne « formation » du fichier)</option><?php foreach (courses() as $cid => $c): ?><option value="<?= $cid ?>"><?= e($c['name']) ?></option><?php endforeach ?></select></label>
                <label class="f">Fichier de liste (CSV)<input type="file" name="list" accept=".csv,text/csv,text/plain" required></label>
                <div class="wide"><button class="btn primary">Importer</button></div></form></div>
            <?php $colls = []; foreach ($all as $x) if (str_starts_with((string) $x['note'], 'Collection : ')) $colls[(int) $x['course_id']][substr($x['note'], 13)] = ($colls[(int) $x['course_id']][substr($x['note'], 13)] ?? 0) + 1; ?>
            <div class="panel"><h3>Déplacer des supports vers une autre formation</h3><p class="muted small" style="margin:0 0 8px">Cochez des supports dans les listes ci-dessous, ou choisissez une collection entière, puis la formation de destination.</p>
              <form method="post" id="moveForm" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="support_move">
                <label class="f">Vers la formation<select name="course_id" required><option value="">—</option><?php foreach (courses() as $cid => $c): ?><option value="<?= $cid ?>"><?= e($c['name']) ?></option><?php endforeach ?></select></label>
                <label class="f">ou toute une collection<select name="collection"><option value="">— (seulement les cases cochées)</option><?php foreach ($colls as $cid => $list) foreach ($list as $nm => $cnt): ?><option value="<?= e($nm) ?>"><?= e(courses()[$cid]['name'] . ' · ' . $nm . ' (' . $cnt . ')') ?></option><?php endforeach ?></select></label>
                <div class="wide"><button class="btn primary">Déplacer</button></div></form></div>
            <?php foreach (courses() as $cid => $c): if (empty($byC[$cid])) continue; ?>
            <div class="panel"><h3><?= e($c['name']) ?> <span class="muted small"><?= count($byC[$cid]) ?> support(s)</span></h3><?= supports_grouped($byC[$cid], fn() => true, 'Aucun support pour le moment.', fn($x) => '<label class="small" style="display:block"><input type="checkbox" form="moveForm" name="move[]" value="' . (int) $x['id'] . '"> déplacer</label>') ?></div>
            <?php endforeach ?>
            <?php if (!$all): ?><div class="panel"><p class="muted" style="margin:0">Aucun support pour le moment. Commencez par le livre ou le programme de chaque formation.</p></div><?php endif ?>
            <?php break;
        case 'catalogue':
            $tc = [];
            foreach (rows('SELECT tc.course_id, t.name FROM teacher_courses tc JOIN teachers t ON t.id = tc.teacher_id WHERE t.status = \'Actif\'') as $r) $tc[$r['course_id']][] = $r['name'];
            $by = [];
            foreach (courses() as $c) $by[$c['subject']][] = $c; ?>
            <div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Matière</th><th>Formations et enseignants qui la proposent</th></tr></thead><tbody>
            <?php foreach ($by as $s => $cs): ?><tr><td><b><?= e($s) ?></b></td><td><?php foreach ($cs as $c): ?><div style="margin-bottom:6px"><b style="font-weight:700"><?= e($c['name']) ?></b> <span style="<?= empty($tc[$c['id']]) ? 'color:var(--bad);font-weight:700' : '' ?>" class="<?= empty($tc[$c['id']]) ? '' : 'muted' ?>">— <?= e(empty($tc[$c['id']]) ? 'aucun enseignant' : implode(', ', $tc[$c['id']])) ?></span></div><?php endforeach ?></td></tr><?php endforeach ?>
            </tbody></table></div></div>
            <div class="panel"><h3>Ajouter une formation</h3><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="course_add">
              <label class="f">Matière<select name="subject_id"><?php foreach (subjects() as $s): ?><option value="<?= $s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach ?></select></label>
              <label class="f">ou nouvelle matière<input name="new_subject" placeholder="facultatif"></label><label class="f">Nom de la formation<input name="name" required></label>
              <div class="wide"><button class="btn primary">Ajouter</button></div></form></div>
            <?php break;
        case 'tarifs': ?>
            <div class="panel"><h3>Tarifs élèves (€ par heure)</h3><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="prices_save"><div class="tbl-wrap"><table><thead><tr><th>Matière</th><?php foreach (TYPES as $t): ?><th class="r"><?= $t ?></th><?php endforeach ?></tr></thead><tbody>
              <?php foreach (subjects() as $s): ?><tr><td><?= e($s['name']) ?></td><?php foreach (['ind' => 'price_ind', 'bin' => 'price_bin', 'col' => 'price_col'] as $k => $col): ?><td class="r"><input name="price[<?= $s['id'] ?>][<?= $k ?>]" type="number" step="0.05" min="0" value="<?= e($s[$col]) ?>" style="width:90px;text-align:right" aria-label="<?= e($s['name'] . ' ' . $k) ?>"></td><?php endforeach ?></tr><?php endforeach ?>
            </tbody></table></div><button class="btn primary">Enregistrer les tarifs</button></form><p class="muted small">La rémunération des enseignants se règle sur la fiche de chaque enseignant.</p></div>
            <?php break;
        case 'remuneration':
            $cr = common_rates(); $mode = pay_mode(); $cur = pay_currency();
            $nOwn = (int) val('SELECT COUNT(DISTINCT teacher_id) FROM teacher_rates'); ?>
            <div class="panel"><h3>Rémunération des enseignantes</h3>
              <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="pay_save">
                <label class="f">Devise des salaires<input name="devise_salaires" maxlength="8" value="<?= e($cur) ?>" placeholder="DA, €, …"></label>
                <div class="f wide"><span>Mode de calcul</span>
                  <label class="c"><input type="radio" name="mode_remuneration" value="seance" <?= $mode === 'seance' ? 'checked' : '' ?>> <span><b>À l'heure de cours (recommandé)</b> : l'enseignante est payée pour l'heure qu'elle donne, selon le type de cours, quel que soit le nombre d'élèves. Une séance de binôme ou de groupe compte une fois. Simple à vérifier et prévisible pour elle.</span></label>
                  <label class="c"><input type="radio" name="mode_remuneration" value="eleve" <?= $mode === 'eleve' ? 'checked' : '' ?>> <span><b>À l'heure et par élève</b> : une séance de binôme ou de groupe est payée autant de fois qu'il y a d'élèves (présents ou absents non justifiés).</span></label></div>
                <div class="f wide"><span>Tarif commun à toutes les enseignantes (<?= e($cur) ?> par heure<?= $mode === 'eleve' ? ' et par élève' : ' de cours' ?>)</span>
                  <div class="row" style="gap:12px;flex-wrap:wrap"><?php foreach (PAY_KEYS as $type => $k): ?><label class="f" style="min-width:140px"><?= e($type) ?><input name="<?= $k ?>" type="number" step="0.01" min="0" value="<?= e($cr[$type] ?? '') ?>"></label><?php endforeach ?></div></div>
                <p class="wide muted small" style="margin:0">Séances d'essai : seule une séance d'essai <b>payante</b> est rémunérée (faite, ou élève absent alors que l'enseignante était là), au tarif de son type (individuel, binôme, collectif). Un essai offert n'est pas rémunéré.</p>
                <p class="wide muted small" style="margin:0">Une enseignante peut avoir ses propres tarifs (par matière et type) sur sa fiche : ils remplacent le tarif commun pour elle seule. Les mois déjà clôturés ne changent pas.</p>
                <div class="wide"><button class="btn primary">Enregistrer</button></div></form></div>
            <div class="panel"><h3>Même rémunération pour toutes</h3>
              <p class="small" style="margin:0 0 8px"><?= $nOwn ? "<b>$nOwn enseignante(s)</b> ont des tarifs propres sur leur fiche." : 'Aucune enseignante n\'a de tarif propre : toutes sont payées au tarif commun.' ?> Ce bouton supprime ces tarifs propres : tout le monde passe au tarif commun ci-dessus.</p>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="pay_apply_all"><button class="btn" <?= $nOwn ? '' : 'disabled' ?> data-confirm="Appliquer le tarif commun à toutes les enseignantes ? Leurs tarifs propres seront supprimés.">Appliquer le tarif commun à toutes</button></form></div>
            <?php break;
        case 'reglages': ?>
            <div class="panel"><form method="post" class="pkg-form settings-form"><?= csrf_field() ?><input type="hidden" name="act" value="settings_save"><input type="hidden" name="form_options" value="1">
              <fieldset class="fset"><legend>1. L'institut</legend><div class="form">
                <label class="f">Nom de l'institut<input name="nom_institut" value="<?= e(setting('nom_institut')) ?>"></label>
                <label class="f">Site web (peut afficher le formulaire d'inscription)<input name="site_web" value="<?= e(setting('site_web', 'https://www.institutelanis.com')) ?>" placeholder="https://www.institutelanis.com"></label>
                <label class="f">Indicatif des familles (numéro sans indicatif)<input name="indicatif_defaut" value="<?= e(setting('indicatif_defaut')) ?>" placeholder="+33"></label>
                <label class="f">Indicatif des enseignantes (numéro sans indicatif)<input name="indicatif_enseignants" value="<?= e(setting('indicatif_enseignants', '+213')) ?>" placeholder="+213"></label>
                <label class="f wide">Lien de cours de secours (si l'enseignante n'a ni lien Zoom ni lien Google Meet)<input name="lien_cours" value="<?= e(setting('lien_cours')) ?>" placeholder="https://…"></label>
              </div></fieldset>
              <fieldset class="fset"><legend>2. Forfaits et groupes</legend><div class="form">
                <label class="f">Frais d'inscription (€, une seule fois)<input name="frais_inscription" type="number" step="0.5" min="0" value="<?= e(setting('frais_inscription')) ?>"></label>
                <label class="f">Semaines d'un forfait standard<input name="semaines_forfait" type="number" min="1" value="<?= e(setting('semaines_forfait')) ?>"></label>
                <label class="f">Créneau gardé après la fin d'un forfait (jours, 0 = sans limite)<input name="garde_creneau_fin" type="number" min="0" max="120" value="<?= e(setting('garde_creneau_fin', '14')) ?>"></label>
                <label class="f">Seuil de renouvellement (heures restantes)<input name="seuil_renouvellement" type="number" step="0.5" min="0" value="<?= e(setting('seuil_renouvellement')) ?>"></label>
                <label class="f">Élèves max. par binôme<input name="max_binome" type="number" min="2" value="<?= e(setting('max_binome', '2')) ?>"></label>
                <label class="f">Élèves max. par groupe collectif<input name="max_collectif" type="number" min="2" value="<?= e(setting('max_collectif', '6')) ?>"></label>
                <label class="f">Délai de prévenance d'une absence d'élève (heures)<input name="delai_conge_eleve" type="number" min="0" max="336" value="<?= e(setting('delai_conge_eleve', '48')) ?>"></label>
                <label class="f">Absence longue d'une enseignante à partir de (jours)<input name="seuil_absence_longue" type="number" min="1" max="120" value="<?= e(setting('seuil_absence_longue', '14')) ?>"></label>
                <p class="wide muted small" style="margin:0">Absences : une absence <b>non justifiée</b> décompte la séance de l'élève et est payée à l'enseignante ; une absence <b>justifiée</b> est remplacée (séance ajoutée en fin de forfait) et n'est pas payée.</p>
              </div></fieldset>
              <fieldset class="fset"><legend>3. Paiement</legend><div class="form">
                <label class="f wide">Modalités de paiement (résumé affiché dans l'espace famille)<input name="modalites_paiement" value="<?= e(setting('modalites_paiement')) ?>"></label>
                <label class="f wide">Coordonnées bancaires (reprises dans les messages de proposition et de relance, une ligne par information)<textarea name="coordonnees_paiement" rows="6"><?= e(setting('coordonnees_paiement', '')) ?></textarea></label>
              </div></fieldset>
              <fieldset class="fset"><legend>4. Demandes, formulaire et séances d'essai</legend><div class="form">
                <label class="c wide"><input type="checkbox" name="afficher_tarifs" value="1" <?= setting('afficher_tarifs', '1') === '1' ? 'checked' : '' ?>> Afficher les tarifs à l'heure dans le formulaire</label>
                <label class="c wide"><input type="checkbox" name="essai_actif" value="1" <?= trials_enabled() ? 'checked' : '' ?>> Séances d'essai (décochée : plus aucun essai, ni pour les familles ni pour vous)</label>
                <label class="c wide"><input type="checkbox" name="essai_formulaire" value="1" <?= setting('essai_formulaire', '1') === '1' ? 'checked' : '' ?>> Afficher la case « séance d'essai » sur le formulaire en ligne et dans l'espace famille <span class="muted small">(décochée : seule l'administration programme les essais)</span></label>
                <label class="f">Durée d'une séance d'essai (minutes)<input name="duree_essai" type="number" min="15" max="120" step="5" value="<?= e(setting('duree_essai', '30')) ?>"></label>
                <label class="f">Prix d'une séance d'essai (€, 0 = offerte)<input name="prix_essai" type="number" min="0" step="0.5" value="<?= e(setting('prix_essai', '0')) ?>"></label>
                <p class="wide muted small" style="margin:0">Un essai payant est facturé au tarif du cours (matière et type : individuel, binôme, collectif), au prorata de sa durée, et l'enseignante n'est rémunérée que pour un essai payant. Un seul essai offert par élève, réservé aux nouveaux élèves. Un deuxième essai (autre formation) ou l'essai d'un élève déjà inscrit est marqué payant ; vous pouvez toujours le rendre offert sur la séance d'essai.</p>
                <label class="f">Réservation d'un créneau proposé (jours, 0 = aucune)<input name="duree_reservation" type="number" min="0" max="30" value="<?= e(setting('duree_reservation', '3')) ?>"></label>
                <label class="f">Relancer une famille sans réponse après (jours)<input name="relance_jours" type="number" min="1" max="30" value="<?= e((string) relance_days()) ?>"></label>
                <label class="f">Âge maximum des garçons (ans, vide = sans limite)<input name="age_max_garcons" type="number" min="3" max="99" value="<?= e(setting('age_max_garcons', '10')) ?>"></label>
                <label class="f">Formulaires : réponses reçues à partir du<input name="date_demarrage" type="date" value="<?= e(setting('date_demarrage')) ?>"></label>
              </div></fieldset>
              <fieldset class="fset"><legend>5. Espace famille</legend><div class="form">
                <label class="c wide"><input type="checkbox" name="rapports_famille" value="1" <?= setting('rapports_famille', '0') === '1' ? 'checked' : '' ?>> Montrer les rapports de cours aux familles (contenu, avancement, devoirs)</label>
              </div></fieldset>
              <fieldset class="fset"><legend>6. Notifications sur téléphone</legend><div class="form">
                <?php $ndev = (int) val('SELECT COUNT(*) FROM push_subs'); ?>
                <label class="c wide"><input type="checkbox" name="notifications" value="1" <?= setting('notifications', '1') === '1' ? 'checked' : '' ?>> Envoyer des notifications (rappels de cours, devoirs, absences, nouvelles demandes)</label>
                <label class="f">Rappel avant le cours (minutes, 0 = aucun)<input name="rappel_minutes" type="number" min="0" max="120" value="<?= e(setting('rappel_minutes', '15')) ?>"></label>
                <p class="wide muted small" style="margin:0"><?= push_available() ? "$ndev appareil(s) enregistré(s). Chacun active les notifications depuis son espace (encadré « Notifications sur ce téléphone »)." : "<b>Indisponible sur cet hébergement</b> (OpenSSL ou curl manquant)." ?>
                  Pour les rappels, ajoutez dans cPanel → Tâches cron, <b>toutes les 5 minutes</b> : <code>/usr/local/bin/php <?= e(ROOT) ?>/cron.php rappels</code></p>
              </div></fieldset>
              <div><button class="btn primary">Enregistrer les réglages</button></div></form></div>
            <?php break;
        case 'controle':
            $rb = realign_backup(); $sum = pointage_summary(); $cid = (int) get('ens', 0);
            $plan = $cid ? pointage_repair_plan($cid) : null; $cname = $cid ? (string) val('SELECT name FROM teachers WHERE id = ?', [$cid]) : ''; ?>
            <?php $ra = json_decode((string) setting('reparation_absences', ''), true); if (!empty($ra['n'])): ?>
            <div class="panel"><h3>Absences non justifiées rétablies</h3>
              <p class="small" style="margin:0 0 6px">Le <?= e(fdt((string) $ra['at'])) ?>, <b><?= (int) $ra['n'] ?></b> séance(s) pointée(s) « Absence non justifiée » ont été rétablies. La base de données coupait ce statut ; ces séances n'étaient ni décomptées des forfaits, ni payées, ni listées. Elles le sont maintenant.</p>
              <?php if ($ra['closed']): ?><p class="small" style="margin:8px 0 4px"><span class="pill p-warn">Mois de salaire déjà clôturés</span> Ces séances n'étaient pas dans le relevé validé : réglez-les sur le mois suivant ou rouvrez le mois.</p>
                <ul class="small"><?php foreach ($ra['closed'] as $c): ?><li><?= e(month_label($c['month'])) ?> · <?= e((string) $c['tn']) ?> · <?= e(fd($c['date'])) ?> · <?= e((string) $c['sn']) ?> · <?= hrs($c['min'] / 60) ?></li><?php endforeach ?></ul><?php endif ?>
              <?php if ($ra['over']): ?><p class="small" style="margin:8px 0 4px"><span class="pill p-warn">Forfaits avec trop de séances prévues</span> Ces absences n'étaient pas décomptées, donc des séances en plus ont été programmées. Vérifiez la fin de ces forfaits :</p>
                <ul class="small"><?php foreach ($ra['over'] as $o): ?><li><?= e($o['code']) ?> : <?= hrs($o['plan']) ?> au planning pour <?= hrs($o['cap']) ?></li><?php endforeach ?></ul><?php endif ?>
            </div><?php endif ?>
            <div class="panel"><h3>Contrôle du pointage</h3>
              <p class="small" style="margin:0 0 8px">Une séance pointée ne change jamais de date. Ce contrôle liste les séances dont l'heure de début est <b>après</b> leur pointage : elles ont été déplacées après coup.
                <?php if ($rb): ?>L'outil provisoire de remise à plat a tourné le <b><?= e(fdt($rb['at'])) ?></b> et a déplacé aussi des séances déjà pointées.
                <?= $rb['path'] ? 'La sauvegarde faite juste avant est conservée : elle donne la vraie date de chaque séance.' : '<span class="pill p-warn">Sauvegarde d\'avant l\'outil introuvable</span> : les séances seront à corriger à la main.' ?><?php endif ?>
                Le contrôle ne modifie rien ; la réparation se lance enseignante par enseignante.</p>
              <div class="tbl-wrap"><table><thead><tr><th>Enseignante</th><th class="r">Pointées déplacées</th><th class="r">dont datées dans le futur</th><th class="r">À remettre à leur date</th><th class="r">Sans auteur</th><th></th></tr></thead><tbody>
              <?php foreach ($sum as $r): if (!$r['moved'] && !$r['restore'] && !$r['noauthor']) continue; ?><tr<?= $r['id'] === $cid ? ' class="hl"' : '' ?>>
                <td><?= e($r['name']) ?></td><td class="num r"><?= $r['moved'] ?: '—' ?></td><td class="num r"><?= $r['future'] ? '<span class="pill p-warn">' . $r['future'] . '</span>' : '—' ?></td>
                <td class="num r"><?= $r['restore'] ? '<b>' . $r['restore'] . '</b>' : '—' ?></td><td class="num r muted"><?= $r['noauthor'] ?: '—' ?></td>
                <td class="r"><?php if ($r['moved'] || $r['restore']): ?><a class="btn small" href="<?= url('admin/parametres', ['t' => 'controle', 'ens' => $r['id']]) ?>#rep">Voir le détail</a><?php endif ?></td></tr>
              <?php endforeach ?>
              <?php if (!array_filter($sum, fn($r) => $r['moved'] || $r['restore'] || $r['noauthor'])): ?><tr><td colspan="6" class="muted">Aucune anomalie de pointage.</td></tr><?php endif ?>
              </tbody></table></div>
              <p class="muted small" style="margin:8px 0 0">« Sans auteur » : séances pointées avant le 14/11/2026, date à laquelle l'application a commencé à noter qui pointe. Ce n'est pas une erreur.</p></div>
            <?php $dups = recreated_duplicates(); if ($dups): ?>
            <div class="panel" id="doublons" style="border-color:var(--bad,#b5452f)"><h3>Séances en double <span class="pill p-bad"><?= count($dups) ?></span></h3>
              <p class="small" style="margin:0 0 6px">Séances prévues placées au même moment qu'une autre séance du même élève (reportée, faite, absence, ou prévue d'un forfait précédent). Elles viennent de l'outil provisoire du 14/11 et d'un défaut corrigé du changement de date de début. Ces doublons sont à retirer ; les forfaits retrouvent ensuite leurs séances en fin de forfait. Les séances pointées ne sont pas touchées.</p>
              <ul class="small" style="margin:0"><?php foreach ($dups as $x): ?><li><?= e($x['sname']) ?> · <?= fd($x['date']) ?> <?= hm((int) $x['start_min']) ?> · <?= e($x['tname']) ?> <span class="muted">(déjà une séance « <?= e((string) $x['other']) ?> » à ce moment)</span></li><?php endforeach ?></ul>
              <form method="post" class="row" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="dups_remove"><button class="btn primary" data-confirm="Retirer les <?= count($dups) ?> séance(s) en double ? Une sauvegarde est faite juste avant.">Retirer les <?= count($dups) ?> séance(s) en double</button></form></div>
            <?php endif ?>
            <?php $tdup = trial_duplicate_members(); if ($tdup): ?>
            <div class="panel" id="essaisDoubles" style="border-color:var(--bad,#b5452f)"><h3>Élève présent deux fois dans un essai en binôme <span class="pill p-bad"><?= count($tdup) ?></span></h3>
              <p class="small" style="margin:0 0 6px">Gardez l'essai qui est à l'heure du binôme, annulez l'autre (bouton « Annuler » de sa fiche), puis rendez l'essai gardé offert s'il le faut.</p>
              <ul class="small" style="margin:0"><?php foreach ($tdup as $x): ?><li><b><?= e($x['name']) ?></b> : <a href="<?= url('admin/essais', ['id' => $x['a_id']]) ?>#ess<?= $x['a_id'] ?>"><?= e($x['a_code']) ?></a> (<?= fd($x['a_date']) ?> <?= hm((int) $x['a_start']) ?>, <?= e($x['a_status']) ?>, <?= $x['a_paid'] ? 'payant' : 'offert' ?>) et <a href="<?= url('admin/essais', ['id' => $x['b_id']]) ?>#ess<?= $x['b_id'] ?>"><?= e($x['b_code']) ?></a> (<?= fd($x['b_date']) ?> <?= hm((int) $x['b_start']) ?>, <?= e($x['b_status']) ?>, <?= $x['b_paid'] ? 'payant' : 'offert' ?>)</li><?php endforeach ?></ul></div>
            <?php endif ?>
            <?php $gds = groups_desync(); $gng = group_type_without_group(); $gsel = (int) get('grp', 0); $gplan = $gsel ? group_resync_plan($gsel) : []; ?>
            <div class="panel" id="groupes"><h3>Groupes et binômes</h3>
              <p class="small" style="margin:0 0 8px">Les élèves d'un groupe doivent avoir leurs séances au même moment : un report déplace alors tout le groupe. Liste des groupes dont les séances à venir ne coïncident plus (6 prochaines semaines).</p>
              <?php if (!$gds && !$gng): ?><p class="muted" style="margin:0">Tous les groupes sont alignés.</p><?php endif ?>
              <?php if ($gds): ?><div class="tbl-wrap"><table><thead><tr><th>Groupe</th><th>Enseignante</th><th>Séances qu'un élève a seul</th><th></th></tr></thead><tbody>
              <?php foreach ($gds as $g): ?><tr<?= $g['id'] === $gsel ? ' class="hl"' : '' ?>><td><b><?= e($g['code']) ?></b></td><td><?= e($g['tname']) ?></td>
                <td class="small"><?php foreach ($g['members'] as $m): ?><div><b><?= e($m['name']) ?></b> : <?= e(implode(', ', array_map(fn($k) => fd(explode('|', $k)[0]) . ' ' . hm((int) explode('|', $k)[1]), array_slice($m['only'], 0, 4)))) ?><?= count($m['only']) > 4 ? '…' : '' ?></div><?php endforeach ?></td>
                <td class="r"><a class="btn small" href="<?= url('admin/parametres', ['t' => 'controle', 'grp' => $g['id']]) ?>#groupes">Voir l'aperçu</a></td></tr><?php endforeach ?>
              </tbody></table></div><?php endif ?>
              <?php if ($gsel): $gc = (string) val('SELECT code FROM class_groups WHERE id = ?', [$gsel]); ?>
                <?php if ($gplan): ?><p class="small" style="margin:10px 0 4px">Réaligner <b><?= e($gc) ?></b> : les séances prévues à venir de chaque élève reprennent, dans l'ordre, les créneaux du groupe (séances pointées, reportées et absences inchangées ; aucune séance ajoutée ni supprimée).</p><ul class="small" style="margin:0">
                  <?php foreach ($gplan as $rp): $ch = array_values($rp['changes']); ?><li><b><?= e($rp['student']) ?></b> : <?= count($ch) ?> séance(s), la première passe du <?= fd($ch[0][0]) ?> <?= hm($ch[0][1]) ?> au <b><?= fd($ch[0][2]) ?> <?= hm($ch[0][3]) ?></b></li><?php endforeach ?></ul>
                  <form method="post" class="row" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="group_resync"><input type="hidden" name="id" value="<?= $gsel ?>"><button class="btn primary" data-confirm="Réaligner les séances prévues du groupe <?= e($gc) ?> ? Une sauvegarde est faite juste avant.">Réaligner le groupe <?= e($gc) ?></button></form>
                <?php else: ?><p class="small" style="margin:10px 0 0">Groupe <?= e($gc) ?> : le réalignement sur les créneaux ne changerait rien. Les écarts viennent d'un report ou d'une correction faits pour un seul élève : reportez la séance de l'autre élève à la même date.</p><?php endif ?>
              <?php endif ?>
              <?php if ($gng): ?><p class="small" style="margin:12px 0 4px"><span class="pill p-warn">Sans groupe</span> inscriptions Binôme ou Collectif rattachées à aucun groupe (chaque élève y est traité comme seul) :</p><ul class="small" style="margin:0">
                <?php foreach ($gng as $x): ?><li><a href="<?= url('admin/inscription', ['id' => $x['id']]) ?>"><?= e($x['name']) ?> · <?= e($x['code']) ?> (<?= e($x['type']) ?>)</a></li><?php endforeach ?></ul><?php endif ?>
            </div>
            <?php if ($plan): ?>
            <div class="panel" id="rep"><h3>Réparation pour <?= e($cname) ?></h3>
              <?php if ($plan['restore']): ?>
              <p class="small" style="margin:0 0 6px"><b><?= count($plan['restore']) ?></b> séance(s) pointée(s) retrouvent la date qu'elles avaient avant l'outil (statut, durée et rapport inchangés) :</p>
              <div class="tbl-wrap"><table><thead><tr><th>Élève</th><th>Statut</th><th>Date actuelle</th><th>Vraie date</th><th>Pointée le</th></tr></thead><tbody>
              <?php foreach ($plan['restore'] as $x): ?><tr><td><?= e($x['sname']) ?></td><td><?= pill($x['status']) ?></td><td class="num"><?= fd($x['date']) ?> <?= hm((int) $x['start_min']) ?></td><td class="num"><b><?= fd($x['orig_date']) ?> <?= hm($x['orig_start']) ?></b></td><td class="num small"><?= e(fdt($x['marked_at'])) ?></td></tr><?php endforeach ?>
              </tbody></table></div>
              <?php if ($plan['replace']): ?><p class="small" style="margin:10px 0 4px">Les séances prévues reprennent les créneaux libérés, dans l'ordre (aucune séance ajoutée ni supprimée) :</p><ul class="small" style="margin:0">
                <?php foreach ($plan['replace'] as $rp): $ch = array_values($rp['changes']); ?><li><b><?= e($rp['student']) ?></b> : <?= count($ch) ?> séance(s), la première passe du <?= fd($ch[0][0]) ?> <?= hm($ch[0][1]) ?> au <b><?= fd($ch[0][2]) ?> <?= hm($ch[0][3]) ?></b></li><?php endforeach ?></ul><?php endif ?>
              <?php if ($plan['blocked']): ?><p class="flash bad" style="margin:10px 0 0">Mois de salaires clôturé : <?= e(implode(', ', $plan['blocked'])) ?>. Rouvrez-le dans Salaires avant de réparer.</p><?php endif ?>
              <form method="post" class="row" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="act" value="pointage_repair"><input type="hidden" name="teacher_id" value="<?= $cid ?>">
                <button class="btn primary" <?= $plan['blocked'] ? 'disabled' : '' ?> data-confirm="Remettre les séances pointées de <?= e($cname) ?> à leur vraie date et replacer ses séances prévues ? Une sauvegarde est faite juste avant.">Réparer le pointage de <?= e($cname) ?></button></form>
              <?php else: ?><p class="small" style="margin:0">Aucune séance à remettre à sa date à partir de la sauvegarde.</p><?php endif ?>
              <?php if ($plan['manual']): ?><p class="small" style="margin:12px 0 4px"><span class="pill p-warn">À vérifier à la main</span> séances pointées avant leur heure, sans trace dans la sauvegarde :</p><ul class="small" style="margin:0">
                <?php foreach ($plan['manual'] as $x): ?><li><a href="<?= url('admin/seance', ['id' => $x['id']]) ?>"><?= e($x['sname']) ?> · <?= fd($x['date']) ?> <?= hm((int) $x['start_min']) ?></a> · <?= e($x['status']) ?> · pointée le <?= e(fdt($x['marked_at'])) ?></li><?php endforeach ?></ul><?php endif ?>
            </div><?php endif ?>
            <?php break;
        case 'numeros':
            require_once APP . '/backup_compare.php';
            $bf = backup_files();
            $pick = array_slice(array_values(array_intersect((array) ($_GET['b'] ?? []), array_column($bf, 'file'))), 0, 3);
            $rep = null; $perr = '';
            if ($pick) { try { $rep = phones_report($pick); } catch (RuntimeException $ex) { $perr = $ex->getMessage(); } } ?>
            <div class="panel"><h3>Retrouver les numéros WhatsApp disparus ou modifiés</h3>
              <p class="small" style="margin:0 0 8px">Cochez 2 ou 3 sauvegardes (la plus ancienne qui contient encore les numéros, et des plus récentes). L'outil les compare à l'état actuel, en lecture seule, et liste les familles dont le numéro a disparu ou changé.</p>
              <form method="get"><input type="hidden" name="p" value="admin/parametres"><input type="hidden" name="t" value="numeros">
                <div class="tbl-wrap"><table><thead><tr><th></th><th>Sauvegarde</th><th>Date</th><th class="r">Taille</th></tr></thead><tbody>
                <?php foreach ($bf as $b): ?><tr><td><input type="checkbox" name="b[]" value="<?= e($b['file']) ?>" <?= in_array($b['file'], $pick, true) ? 'checked' : '' ?>></td><td class="mono small"><?= e($b['file']) ?></td><td class="num"><?= e(date('d/m/Y H:i', $b['time'])) ?></td><td class="r small"><?= e(number_format($b['size'] / 1024, 0, ',', ' ')) ?> Ko</td></tr><?php endforeach ?>
                <?php if (!$bf): ?><tr><td colspan="4" class="muted">Aucune sauvegarde trouvée (elles sont créées chaque nuit par la tâche planifiée, et avant chaque mise à jour).</td></tr><?php endif ?>
                </tbody></table></div><button class="btn primary" style="margin-top:8px">Comparer (maximum 3)</button></form></div>
            <?php if ($perr): ?><div class="flash bad"><?= e($perr) ?></div><?php endif ?>
            <?php if ($rep): ?><div class="panel"><h3>Comparaison</h3><p class="small muted" style="margin:0 0 8px"><?php foreach ($rep['points'] as $pt): ?><span class="pill p-mute"><?= e($pt['label']) ?> : <?= $pt['families'] ?> familles</span> <?php endforeach ?></p>
              <?php if (!$rep['lost']): ?><p style="margin:0">Aucun numéro perdu ni modifié entre ces sauvegardes et l'état actuel.</p>
              <?php else: ?><p class="small" style="margin:0 0 8px"><b><?= count($rep['lost']) ?></b> famille(s) concernée(s). « Depuis » est la première sauvegarde (ou l'état actuel) où le numéro n'est plus celui d'avant.</p>
              <div class="tbl-wrap"><table><thead><tr><th>Famille</th><th>Constat</th><th>Avant</th><th>Maintenant</th><th>Depuis</th><th></th></tr></thead><tbody>
              <?php foreach ($rep['lost'] as $x): ?><tr><td><b><?= e($x['students']) ?></b><br><span class="muted small">fiche #<?= $x['id'] ?></span></td><td><span class="pill p-warn"><?= e($x['kind']) ?></span></td>
                <td class="num"><?= e(tel_show($x['was'])) ?><?= $x['was2'] ? '<br><span class="small muted">2ᵉ : ' . e(tel_show($x['was2'])) . '</span>' : '' ?></td><td class="num"><?= $x['present'] ? e(tel_show($x['now']) ?: '—') : '—' ?><?= $x['now2'] ? '<br><span class="small muted">2ᵉ : ' . e(tel_show($x['now2'])) . '</span>' : '' ?></td><td class="small"><?= e((string) $x['since']) ?></td>
                <td class="r"><?php if ($x['present'] && can_contacts()): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="phone_restore"><input type="hidden" name="id" value="<?= $x['id'] ?>"><input type="hidden" name="phone" value="<?= e($x['was']) ?>"><input type="hidden" name="phone2" value="<?= e($x['was2']) ?>"><input type="hidden" name="back" value="<?= e(implode(',', $pick)) ?>"><button class="btn small" data-confirm="Remettre le numéro <?= e($x['was']) ?> sur cette famille ?">Remettre ce numéro</button></form><?php elseif ($x['present']): ?><span class="muted small">réservé aux postes avec les coordonnées</span><?php else: ?><span class="muted small">fiche à recréer</span><?php endif ?></td></tr><?php endforeach ?>
              </tbody></table></div><?php endif ?></div><?php endif ?>
            <?php break;
        case 'identite':
            $tz = tz_ref(); $tzs = TZ_VILLES; uasort($tzs, fn($a, $b) => strcoll($a[0], $b[0]));
            $col = fn($k) => brand_setting($k);
            $adv = (string) setting('couleurs_avancees', '') !== ''; ?>
            <div class="panel"><h3>Logo et icône</h3>
              <form method="post" enctype="multipart/form-data" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="identity_logos">
                <div class="f"><span>Logo (connexion, formulaire d'inscription, menu)</span>
                  <div class="brand-slot"><?= brand_logo_url('logo') ? '<img src="' . e(brand_logo_url('logo')) . '" alt="Logo actuel">' : '<span class="muted small">Aucun logo : le nom de l\'institut s\'affiche à la place.</span>' ?></div>
                  <input type="file" name="logo" accept="image/png,image/jpeg,image/webp">
                  <?php if (brand_logo_url('logo')): ?><label class="c"><input type="checkbox" name="logo_remove" value="1"> Retirer le logo</label><?php endif ?></div>
                <div class="f"><span>Icône carrée (en-tête, onglet du navigateur, téléphone)</span>
                  <div class="brand-slot sq"><?= brand_logo_url('logo_carre') ? '<img src="' . e(brand_logo_url('logo_carre')) . '" alt="Icône actuelle">' : '<span class="muted small">Aucune icône.</span>' ?></div>
                  <input type="file" name="logo_carre" accept="image/png,image/jpeg,image/webp">
                  <?php if (brand_logo_url('logo_carre')): ?><label class="c"><input type="checkbox" name="logo_carre_remove" value="1"> Retirer l'icône</label><?php endif ?></div>
                <p class="wide muted small" style="margin:0">PNG, JPG ou WebP, 1 Mo au maximum. Fond transparent conseillé. Icône : image carrée d'au moins 192 × 192 pixels.</p>
                <div class="wide"><button class="btn primary">Enregistrer les images</button></div></form></div>
            <div class="panel"><h3>Couleurs et polices</h3>
              <form method="post" class="form" data-brand-form><?= csrf_field() ?><input type="hidden" name="act" value="identity_colors">
                <?php foreach (['couleur_principale' => ['Couleur principale', 'boutons, liens, élément actif'], 'couleur_secondaire' => ['Couleur secondaire', 'bordures, survols, fonds légers'], 'couleur_texte' => ['Couleur du texte', 'titres et texte'], 'couleur_fond' => ['Couleur de fond', 'fond des pages']] as $k => [$l, $h]): ?>
                  <label class="f"><?= e($l) ?> <small class="muted"><?= e($h) ?></small><span class="row" style="gap:8px;flex-wrap:nowrap"><input type="color" value="<?= e($col($k)) ?>" data-color-for="<?= $k ?>" style="width:52px;height:40px;padding:2px" aria-label="<?= e($l) ?> (nuancier)"><input name="<?= $k ?>" value="<?= e($col($k)) ?>" pattern="#[0-9A-Fa-f]{6}" maxlength="7" required data-brand="<?= $k ?>"></span></label>
                <?php endforeach ?>
                <label class="f">Police des titres<select name="police_titres" data-brand="police_titres"><?php foreach (POLICES as $n => $_): ?><option <?= $col('police_titres') === $n ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach ?></select></label>
                <label class="f">Police du texte<select name="police_texte" data-brand="police_texte"><?php foreach (POLICES as $n => $_): ?><option <?= $col('police_texte') === $n ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach ?></select></label>
                <div class="wide brand-preview" data-brand-preview>
                  <div class="bp-head"><?= brand_logo_img('logo_carre', '', '') ?><b><?= e(institut()) ?></b><span>Administration</span></div>
                  <div class="bp-body"><span class="bp-eyebrow">Aperçu</span><h3>Demandes à traiter</h3><p>Texte courant de l'application, avec un <a href="#" onclick="return false">lien</a> et un texte secondaire <span class="bp-muted">plus discret</span>.</p>
                    <div class="row"><button type="button" class="btn primary">Valider l'inscription</button><button type="button" class="btn">Annuler</button><span class="pill p-ok">Payé</span></div></div></div>
                <?php if ($adv): ?><p class="wide muted small" style="margin:0">Votre installation utilise des nuances fines reprises de l'ancienne version. Si vous changez une couleur, elles sont remplacées par des nuances calculées automatiquement à partir de vos 4 couleurs.</p><?php endif ?>
                <p class="wide muted small" style="margin:0">Les couleurs des boutons et des liens sont ajustées automatiquement si elles ne sont pas assez lisibles sur fond blanc.</p>
                <div class="wide"><button class="btn primary">Enregistrer les couleurs</button></div></form></div>
            <div class="panel"><h3>Région et montants</h3>
              <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="identity_region">
                <label class="f">Fuseau horaire de l'institut<select name="fuseau_institut"><?php foreach ($tzs as $z => [$city]): ?><option value="<?= e($z) ?>" <?= $tz === $z ? 'selected' : '' ?>><?= e($city) ?></option><?php endforeach ?></select></label>
                <label class="f">Devise des élèves<input name="devise_eleves" maxlength="8" required value="<?= e(devise_eleves()) ?>" placeholder="EUR, USD, DA, MAD…"></label>
                <label class="f">Position du symbole<select name="devise_position"><option value="apres" <?= setting('devise_position', 'apres') !== 'avant' ? 'selected' : '' ?>>Après (40,00 EUR)</option><option value="avant" <?= setting('devise_position', 'apres') === 'avant' ? 'selected' : '' ?>>Avant ($40.00)</option></select></label>
                <label class="f">Séparateur décimal<select name="separateur_decimal"><option value="," <?= setting('separateur_decimal', ',') !== '.' ? 'selected' : '' ?>>Virgule (1 250,50)</option><option value="." <?= setting('separateur_decimal', ',') === '.' ? 'selected' : '' ?>>Point (1,250.50)</option></select></label>
                <p class="wide muted small" style="margin:0">Exemple actuel : <b><?= e(money(1250.5)) ?></b>. Toutes les heures de l'application (créneaux, séances, disponibilités des enseignants) sont en <b><?= e(heure_ref()) ?></b>. Les familles voient aussi leurs horaires dans leur propre heure. La devise des salaires se règle dans l'onglet Rémunération.</p>
                <p class="wide small" style="margin:0;color:var(--warn)"><b>Fuseau :</b> les heures déjà enregistrées ne sont pas converties. Changez-le seulement à l'installation, ou si l'institut change réellement de pays de référence.</p>
                <div class="wide"><button class="btn primary">Enregistrer</button></div></form></div>
            <?php break;
        case 'listes':
            $pl = json_list('plages_horaires', PLAGES_DEFAUT);
            $tl = json_decode((string) setting('types_libelles', ''), true) ?: [];
            [$jd, $jf] = journee(); ?>
            <div class="panel"><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="lists_save">
              <label class="f">Mot utilisé pour les enseignants<!--novocab--><select name="terme_enseignant"><?php foreach (TERMES_ENSEIGNANT as $k => [$sg, $pl2]): ?><option value="<?= e($k) ?>" <?= (string) setting('terme_enseignant', 'enseignant') === $k ? 'selected' : '' ?>><?= e(ucfirst($sg) . ' / ' . $pl2) ?></option><?php endforeach ?></select><!--/novocab--><small class="muted">Remplace le mot dans tous les écrans (« la formatrice », « un professeur »…).</small></label>
              <div class="f wide"><span>Noms affichés des types de cours</span><div class="row" style="gap:12px;flex-wrap:wrap"><?php foreach (TYPES as $t): ?><label class="f" style="min-width:160px"><small class="muted"><?= e($t) ?></small><input name="types_libelles[<?= e($t) ?>]" value="<?= e($tl[$t] ?? '') ?>" placeholder="<?= e($t) ?>"></label><?php endforeach ?></div><small class="muted">Seul le nom affiché change : tarifs, groupes et calculs restent les mêmes.</small></div>
              <div class="f wide"><span>Moments de la journée proposés dans les formulaires (heure de l'élève)</span>
                <div class="tbl-wrap"><table><thead><tr><th>Actif</th><th>Nom</th><th>De</th><th>À</th></tr></thead><tbody>
                <?php foreach ([...$pl, ['', '', 0, 0, false], ['', '', 0, 0, false]] as $i => $x): ?><tr>
                  <td><input type="hidden" name="plages[<?= $i ?>][k]" value="<?= e($x[0]) ?>"><input type="checkbox" name="plages[<?= $i ?>][on]" value="1" <?= !empty($x[4]) ? 'checked' : '' ?> aria-label="Actif"></td>
                  <td><input name="plages[<?= $i ?>][l]" value="<?= e($x[1]) ?>" placeholder="<?= $x[0] === '' ? 'Nouveau moment' : '' ?>" aria-label="Nom"></td>
                  <td><input type="time" step="900" name="plages[<?= $i ?>][a]" value="<?= $x[0] === '' ? '' : hm((int) $x[2]) ?>" aria-label="De"></td>
                  <td><input type="time" step="900" name="plages[<?= $i ?>][b]" value="<?= $x[0] === '' ? '' : hm((int) $x[3]) ?>" aria-label="À"></td></tr><?php endforeach ?>
                </tbody></table></div><small class="muted">Videz le nom d'un moment pour le supprimer. Les demandes déjà reçues ne changent pas.</small></div>
              <label class="f">Moyens de paiement (un par ligne)<textarea name="moyens_paiement" rows="7"><?= e(implode("\n", modes_paiement())) ?></textarea></label>
              <label class="f">Niveaux (un par ligne)<textarea name="niveaux" rows="4"><?= e(implode("\n", niveaux())) ?></textarea><small class="muted">Le premier est proposé par défaut.</small></label>
              <label class="f">Publics (un par ligne, du plus jeune au plus âgé)<textarea name="publics" rows="4"><?= e(implode("\n", publics())) ?></textarea><small class="muted">D'après l'âge : 1er public avant 12 ans, 2e avant 18 ans, dernier ensuite.</small></label>
              <label class="f">Journée « entière » d'un jour coché sans horaire<span class="row" style="gap:6px;flex-wrap:nowrap"><input type="time" step="900" name="journee_debut" value="<?= hm($jd) ?>" aria-label="Début"> à <input type="time" step="900" name="journee_fin" value="<?= hm($jf) ?>" aria-label="Fin"></span></label>
              <label class="f">Heure souhaitée par défaut (demande sans horaire)<input type="time" step="900" name="heure_souhaitee_defaut" value="<?= hm(heure_defaut()) ?>"></label>
              <p class="wide muted small" style="margin:0">Renommer un niveau ou un public ne modifie pas les fiches déjà enregistrées (élèves, enseignants) : vérifiez-les ensuite.</p>
              <div class="wide"><button class="btn primary">Enregistrer les listes</button></div></form></div>
            <?php break;
        case 'messages':
            foreach (rows('SELECT * FROM templates ORDER BY k') as $t): ?>
              <div class="panel"><h3><?= e($t['label']) ?></h3><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="template_save"><input type="hidden" name="k" value="<?= e($t['k']) ?>">
                <textarea name="body" aria-label="<?= e($t['label']) ?>"><?= e($t['body']) ?></textarea><div class="row" style="margin-top:8px"><button class="btn primary">Enregistrer</button><span class="muted small">Gardez les mots entre accolades : ils sont remplacés automatiquement.</span></div></form></div>
            <?php endforeach;
            break;
        case 'sources':
            ?>
            <div class="panel"><h3>D'où viennent les demandes</h3><div class="tbl-wrap"><table><thead><tr><th>Source</th><th class="r">Demandes reçues</th></tr></thead><tbody>
              <?php foreach (rows('SELECT source, COUNT(*) n FROM requests GROUP BY source ORDER BY n DESC') as $s): ?><tr><td><?= e($s['source']) ?></td><td class="r num"><?= (int) $s['n'] ?></td></tr><?php endforeach ?>
            </tbody></table></div></div>
            <?php $formUrl = base_url() . '/index.php?p=inscription'; $embedUrl = $formUrl . '&embed=1';
            $embedCode = '<iframe id="elanis-form" src="' . $embedUrl . '" title="Inscription ' . institut() . '" style="width:100%;min-height:980px;border:0" loading="lazy"></iframe>' . "\n"
                . "<script>window.addEventListener('message',function(e){if(e.origin!=='" . base_url() . "'||!e.data||!e.data.elanis)return;var f=document.getElementById('elanis-form');if(e.data.height)f.style.height=e.data.height+'px';if(e.data.top)f.scrollIntoView({behavior:'smooth'});});</script>";
            $qr = qr_svg($formUrl, 180); ?>
            <div class="panel"><h3>Formulaire d'inscription en ligne</h3>
              <p class="small" style="margin:0 0 10px">Ouvert à tous, sans compte. Chaque demande arrive dans <b>Demandes</b> avec ses créneaux déjà calculés. Le catalogue et les tarifs se mettent à jour tout seuls.</p>
              <div class="row" style="align-items:flex-start;gap:20px;flex-wrap:wrap">
                <div style="flex:1;min-width:260px;display:flex;flex-direction:column;gap:12px">
                  <div><div class="eyebrow">1. Lien direct (bouton du site, WhatsApp, réseaux)</div><div class="row" style="margin-top:4px"><input id="formUrl" readonly value="<?= e($formUrl) ?>" style="flex:1;min-width:0"><button type="button" class="btn" data-copy="formUrl">Copier</button><a class="btn" href="<?= e($formUrl) ?>" target="_blank" rel="noopener">Ouvrir</a></div></div>
                  <div><div class="eyebrow">2. Dans une page du site (WordPress : bloc « HTML personnalisé »)</div><textarea id="embedCode" readonly style="min-height:110px;font-family:var(--f-mono);font-size:.75rem;margin-top:4px"><?= e($embedCode) ?></textarea><div class="row" style="margin-top:6px"><button type="button" class="btn primary" data-copy="embedCode">Copier le code</button><span class="muted small">Autorisé seulement sur <?= e(setting('site_web', 'https://www.institutelanis.com')) ?> (Réglages).</span></div></div>
                </div>
                <div style="text-align:center"><div class="eyebrow">3. QR code (affiches)</div><div style="background:#fff;padding:6px;border-radius:8px;line-height:0;border:1px solid var(--line);margin:6px 0"><?= $qr ?></div>
                  <a class="btn small" download="qr-inscription.svg" href="data:image/svg+xml;base64,<?= base64_encode(qr_svg($formUrl, 1000)) ?>">Télécharger</a></div>
              </div></div>
            <?php $candUrl = base_url() . '/index.php?p=candidature'; ?>
            <div class="panel" id="candidature"><h3>Lien de candidature des nouvelles enseignantes</h3>
              <p class="small" style="margin:0 0 10px">À donner à une enseignante qui souhaite rejoindre l'institut. Sa candidature arrive dans <b>Enseignantes › Candidatures</b> ; rien n'est créé tant que vous ne l'avez pas acceptée.</p>
              <div class="row" style="align-items:flex-start;gap:20px;flex-wrap:wrap"><div style="flex:1;min-width:260px"><div class="row"><input id="candUrl2" readonly value="<?= e($candUrl) ?>" style="flex:1;min-width:0"><button type="button" class="btn" data-copy="candUrl2">Copier</button><a class="btn ghost" href="<?= e($candUrl) ?>" target="_blank" rel="noopener">Ouvrir</a></div></div>
                <div style="text-align:center"><div style="background:#fff;padding:6px;border-radius:8px;line-height:0;border:1px solid var(--line);margin:0 0 6px"><?= qr_svg($candUrl, 140) ?></div><a class="btn small" download="qr-candidature.svg" href="data:image/svg+xml;base64,<?= base64_encode(qr_svg($candUrl, 1000)) ?>">Télécharger</a></div></div></div>
            <?php break;
        case 'comptes':
            $me = row('SELECT * FROM admins WHERE id = ?', [user()['id']]);
            $setup = $_SESSION['totp_setup'] ?? null;
            $rec = $_SESSION['shown_recovery'] ?? null; unset($_SESSION['shown_recovery']); ?>
            <?php if ($rec): ?><div class="panel" style="border-color:var(--warn)"><h3>Vos codes de secours</h3><p class="small" style="margin:0 0 8px">Chaque code permet <b>une</b> connexion si vous n'avez plus votre téléphone. Notez-les sur papier ou dans un gestionnaire de mots de passe : ils ne seront plus affichés.</p>
              <pre class="msg" id="recCodes" style="font-family:var(--f-mono);font-size:1rem;columns:2"><?= e(implode("\n", $rec)) ?></pre><div class="row" style="margin-top:8px"><button type="button" class="btn" data-copy="recCodes">Copier</button></div></div><?php endif ?>
            <div class="panel"><h3>Double vérification de mon compte <?= (int) $me['totp_enabled'] ? pill('Actif') : '<span class="pill p-bad">Non activée</span>' ?></h3>
            <?php if ((int) $me['totp_enabled']): ?>
              <p class="small" style="margin:0 0 8px">À chaque connexion, l'application demande en plus le code à 6 chiffres de votre application d'authentification. Codes de secours restants : <b><?= count(json_decode((string) $me['recovery_codes'], true) ?: []) ?></b>.</p>
              <form method="post" class="form"><?= csrf_field() ?><label class="f">Mot de passe actuel (pour confirmer)<input type="password" name="current" required autocomplete="current-password"></label>
                <div class="wide row"><button class="btn" name="act" value="totp_recovery">Créer de nouveaux codes de secours</button><button class="btn danger" name="act" value="totp_disable" data-confirm="Désactiver la double vérification ? Votre compte ne sera plus protégé que par le mot de passe.">Désactiver</button></div></form>
            <?php elseif ($setup): ?>
              <ol class="small" style="margin:0 0 10px;padding-left:18px"><li>Installez <b>Google Authenticator</b> ou <b>Microsoft Authenticator</b> sur votre téléphone.</li><li>Dans l'application, ajoutez un compte et scannez ce QR code (ou saisissez la clé à la main).</li><li>Tapez ci-dessous le code à 6 chiffres affiché.</li></ol>
              <div class="row" style="align-items:flex-start;gap:20px"><div style="background:#fff;padding:6px;border-radius:8px;line-height:0;border:1px solid var(--line)"><?= qr_svg(totp_uri($setup, $me['email']), 200) ?></div>
                <div><div class="eyebrow">Clé à saisir à la main</div><p class="mono" style="font-size:1rem;word-break:break-all;margin:4px 0 12px"><?= e(trim(chunk_split($setup, 4, ' '))) ?></p>
                <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="act" value="totp_confirm"><input name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required placeholder="123456" aria-label="Code à 6 chiffres" style="width:120px"><button class="btn primary">Activer</button></form>
                <form method="post" style="margin-top:6px"><?= csrf_field() ?><input type="hidden" name="act" value="totp_cancel"><button class="btn ghost small">Annuler</button></form></div></div>
            <?php else: ?>
              <p class="small" style="margin:0 0 8px">Votre compte donne accès à toutes les données de l'institut. Avec la double vérification, un mot de passe volé ne suffit plus : il faut aussi votre téléphone.</p>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="totp_start"><button class="btn primary">Activer la double vérification</button></form>
            <?php endif ?></div>
            <?php $devs = rows('SELECT * FROM admin_devices WHERE admin_id = ? AND revoked_at IS NULL AND expires_at > ? ORDER BY last_used_at DESC', [user()['id'], now_utc()]); $curDev = (int) ($_SESSION['trusted'] ?? 0); ?>
            <div class="panel" id="appareils"><h3>Mes appareils gardés</h3>
              <p class="small" style="margin:0 0 8px">Téléphones où vous avez coché « Garder ma session » : ils restent connectés <?= TRUST_DAYS ?> jours sans mot de passe. Les actions sensibles (compte de salaire, liste de versement, mise à jour, administrateurs) redemandent votre <?= (int) $me['totp_enabled'] ? 'code de double vérification' : 'mot de passe' ?> toutes les <?= REAUTH_MINUTES ?> minutes. Téléphone perdu : déconnectez-le ici.</p>
              <?php if (!$devs): ?><p class="muted small" style="margin:0">Aucun appareil gardé. Sur votre téléphone, cochez « Garder ma session sur ce téléphone » à la connexion.</p>
              <?php else: ?><div class="tbl-wrap"><table class="stack"><tbody><?php foreach ($devs as $d): ?>
                <tr><td data-l="Appareil"><b><?= e((string) $d['label']) ?></b><?= (int) $d['id'] === $curDev ? ' <span class="pill p-ok">cet appareil</span>' : '' ?><br><span class="muted small">gardé le <?= e(fdt((string) $d['created_at'])) ?> · dernière utilisation <?= e(fdt((string) $d['last_used_at'])) ?> · jusqu'au <?= e(fd(substr((string) $d['expires_at'], 0, 10))) ?></span></td>
                  <td class="r"><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="device_revoke"><input type="hidden" name="id" value="<?= $d['id'] ?>"><button class="btn small" data-confirm="Déconnecter cet appareil ?">Déconnecter</button></form></td></tr>
              <?php endforeach ?></tbody></table></div>
              <?php if (count($devs) > 1 || !$curDev): ?><form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="devices_revoke_others"><button class="btn small ghost" data-confirm="Déconnecter tous les autres appareils ?">Déconnecter tous les autres appareils</button></form><?php endif ?><?php endif ?>
            </div>
            <?php $roles = rows('SELECT * FROM admin_roles ORDER BY is_director DESC, id'); $manage = can('comptes', 2);
            $roleOpts = fn(int $sel) => implode('', array_map(fn($r) => (!(int) $r['is_director'] || is_director()) ? '<option value="' . $r['id'] . '"' . ((int) $r['id'] === $sel ? ' selected' : '') . '>' . e($r['name']) . '</option>' : '', $roles)); ?>
            <div class="grid2"><?php if (can('comptes')): ?><div class="panel"><h3>Administrateurs</h3>
              <div class="tbl-wrap"><table><tbody><?php foreach (rows('SELECT * FROM admins ORDER BY id') as $a): $self = (int) $a['id'] === (int) user()['id']; $aRole = admin_role((int) $a['id']); ?>
                <tr><td><b><?= e($a['name']) ?></b><?= $self ? ' <span class="muted small">(vous)</span>' : '' ?><br><span class="muted small"><?= e($a['email']) ?></span>
                  <br><?php if ($manage && !$self && (!(int) $aRole['is_director'] || is_director())): ?><form method="post" class="row" style="margin-top:4px"><?= csrf_field() ?><input type="hidden" name="act" value="admin_role"><input type="hidden" name="id" value="<?= $a['id'] ?>"><select name="role_id" data-autosubmit aria-label="Poste"><?= $roleOpts((int) $aRole['id']) ?></select></form><?php else: ?><span class="pill p-info"><?= e($aRole['name']) ?></span><?php endif ?></td>
                  <td><?= (int) $a['active'] ? pill('Actif') : pill('Inactif') ?><br><span class="small <?= (int) $a['totp_enabled'] ? 'muted' : '' ?>" style="<?= (int) $a['totp_enabled'] ? '' : 'color:var(--bad)' ?>"><?= (int) $a['totp_enabled'] ? 'double vérification' : 'sans double vérification' ?></span></td>
                  <td class="r"><?php if (!$self && $manage && (!(int) $aRole['is_director'] || is_director())): ?><form method="post" class="row right"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $a['id'] ?>"><button class="btn small" name="act" value="admin_toggle" <?= (int) $a['active'] ? 'data-confirm="Désactiver ce compte ? La personne sera déconnectée."' : '' ?>><?= (int) $a['active'] ? 'Désactiver' : 'Réactiver' ?></button><?php if ((int) $a['totp_enabled']): ?><button class="btn small ghost" name="act" value="admin_2fa_reset" data-confirm="Réinitialiser sa double vérification (téléphone perdu) ?">Réinitialiser la double vérification</button><?php endif ?></form><?php endif ?></td></tr>
              <?php endforeach ?></tbody></table></div>
              <?php if ($manage): ?><form method="post" class="form" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="act" value="admin_add"><label class="f">Nom<input name="name" required></label><label class="f">E-mail<input type="email" name="email" required></label><label class="f">Mot de passe (10 caractères min.)<input type="password" name="password" required minlength="10" autocomplete="new-password"></label><label class="f">Poste<select name="role_id" required><option value="">Choisir…</option><?= $roleOpts(0) ?></select></label><div class="wide"><button class="btn">Ajouter un administrateur</button></div></form><?php endif ?></div><?php endif ?>
            <div class="panel"><h3>Mon mot de passe</h3><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="admin_password"><label class="f">Actuel<input type="password" name="current" required autocomplete="current-password"></label><label class="f">Nouveau<input type="password" name="password" required minlength="10" autocomplete="new-password"></label><div class="wide"><button class="btn primary">Modifier</button></div></form>
              <p class="small" style="margin:8px 0 0">Votre poste : <b><?= e(admin_role()['name']) ?></b>.</p>
              <p class="muted small">Connexion bloquée <?= LOCK_MINUTES ?> minutes après <?= MAX_FAIL_ACCOUNT ?> essais ratés sur un compte, ou <?= MAX_FAIL_IP ?> depuis une même connexion. Les blocages sont notés dans le Journal.</p></div></div>
            <?php if (is_director()): ?><?= roles_panel($roles) ?><?php endif ?>
            <?php break;
        case 'journal': ?>
            <?php $nJ = (int) val('SELECT COUNT(*) FROM audit_log'); $pagesJ = max(1, (int) ceil($nJ / 50)); $pgJ = min($pagesJ, max(1, (int) get('pg', 1))); ?>
            <div class="panel"><?= pager($nJ, $pgJ, $pagesJ, 'admin/parametres', ['t' => 'journal'], 'actions') ?><div class="tbl-wrap"><table><thead><tr><th>Date (UTC)</th><th>Qui</th><th>Action</th><th>Détail</th></tr></thead><tbody>
              <?php
              foreach (rows('SELECT * FROM audit_log ORDER BY id DESC LIMIT 50 OFFSET ' . (($pgJ - 1) * 50)) as $l): ?><tr><td class="num small"><?= e($l['at']) ?></td><td class="small"><?= e($l['actor']) ?></td><td><?= e($l['action']) ?></td><td class="small"><?= e(mask_phones_in_text((string) $l['detail'])) ?></td></tr><?php endforeach ?>
            </tbody></table></div><?= pager($nJ, $pgJ, $pagesJ, 'admin/parametres', ['t' => 'journal'], 'actions') ?></div>
            <?php break;
        default: ?>
    <?php }
    return ob_get_clean();
}

/** Élèves d'une enseignante : inscriptions actives (groupes ensemble), créneaux, heures restantes, prochaine séance. */
function teacher_students_panel(int $tid): string
{
    $list = rows("SELECT e.*, st.name sn, st.age, st.audience, f.phone, f.parent_name, f.id fid, c.name cn, g.code gcode FROM enrollments e JOIN students st ON st.id = e.student_id JOIN families f ON f.id = st.family_id
        JOIN courses c ON c.id = e.course_id LEFT JOIN class_groups g ON g.id = e.group_id WHERE e.teacher_id = ? AND e.status = 'Active' ORDER BY (e.group_id IS NULL), g.code, st.name", [$tid]);
    $hours = 0; $seenG = [];
    ob_start(); ?>
    <div class="panel" id="eleves"><div class="row" style="justify-content:space-between"><h3>Ses élèves <span class="pill p-info"><?= count($list) ?></span></h3>
      <a class="btn small" href="<?= url('admin/planning', ['ens' => $tid]) ?>">Son planning</a></div>
    <?php if (!$list): ?><p class="muted" style="margin:0">Aucun élève actif pour l'instant.</p><?php else: ?>
    <div class="tbl-wrap"><table><thead><tr><th>Élève</th><th>Formation</th><th>Créneaux (Alger)</th><th class="r">Heures restantes</th><th>Prochaine séance</th><th>Contact</th></tr></thead><tbody>
    <?php foreach ($list as $e):
        $sch = row('SELECT slots, minutes FROM schedules WHERE enrollment_id = ? ORDER BY id DESC LIMIT 1', [$e['id']]);
        $next = row('SELECT date, start_min FROM sessions WHERE enrollment_id = ? AND status = ? AND date >= ? ORDER BY date, start_min LIMIT 1', [$e['id'], ST_PREVUE, today()]);
        $rest = remaining_hours((int) $e['id']);
        $slots = json_decode($sch['slots'] ?? '[]', true) ?: [];
        if (!$e['group_id'] || !isset($seenG[$e['group_id']])) $hours += count($slots) * (int) ($sch['minutes'] ?? 0) / 60;
        if ($e['group_id']) $seenG[$e['group_id']] = 1; ?>
      <tr><td><a href="<?= url('admin/inscription', ['id' => $e['id']]) ?>"><b><?= e($e['sn']) ?></b></a><br><span class="muted small"><?= e($e['audience']) ?><?= $e['age'] ? ' · ' . (int) $e['age'] . ' ans' : '' ?></span></td>
        <td><?= e(enr_title($e)) ?><br><span class="muted small"><?= e($e['level']) ?> · <?= e($e['type']) ?><?= $e['gcode'] ? ' · groupe ' . e($e['gcode']) : '' ?></span></td>
        <td class="num"><?= $slots ? e(slots_text($slots)) : '<span class="pill p-warn">sans créneau</span>' ?></td>
        <td class="r num"><?= $rest <= (float) setting('seuil_renouvellement', '2') ? '<span class="pill p-warn">' . hrs($rest) . '</span>' : hrs($rest) ?></td>
        <td class="num"><?= $next ? fd($next['date']) . ' ' . hm((int) $next['start_min']) : '<span class="muted">—</span>' ?></td>
        <td class="num small"><a href="<?= url('admin/famille', ['id' => $e['fid']]) ?>"><?= e(tel_show($e['phone'])) ?></a><?= $e['parent_name'] ? '<br><span class="muted">' . e($e['parent_name']) . '</span>' : '' ?></td></tr>
    <?php endforeach ?>
    </tbody></table></div>
    <p class="muted small" style="margin:8px 0 0">Environ <?= hrs($hours) ?> de cours par semaine (une séance de binôme ou de groupe comptée une fois). Heures restantes en orange : forfait bientôt terminé.</p>
    <?php endif ?></div>
    <?php return ob_get_clean();
}

function admin_view_enseignant(): string
{
    $id = (int) get('id', 0);
    $ts = teachers_full();
    $t = $ts[$id] ?? ['id' => 0, 'zoom_link' => '', 'name' => '', 'phone' => '', 'status' => 'Actif', 'max_students' => 8, 'course_ids' => [], 'levels_a' => ['Débutant', 'Intermédiaire'], 'audiences_a' => publics(),
        'types_a' => TYPES, 'genders_a' => GENRES, 'rates' => [], 'dispo' => [], 'country' => 'Algérie', 'notes' => '', 'access_hash' => null, 'code' => ''];
    $dispoRows = $id ? rows('SELECT * FROM availabilities WHERE teacher_id = ? ORDER BY weekday, start_min', [$id]) : [];
    $by = [];
    foreach (courses() as $c) $by[$c['subject']][] = $c;
    $cb = fn($name, $all, $sel) => implode('', array_map(fn($v) => '<label class="c"><input type="checkbox" name="' . $name . '[]" value="' . e($v) . '"' . (in_array($v, $sel, true) ? ' checked' : '') . '> ' . e($v) . '</label>', $all));
    ob_start(); ?>
    <?= head_block($id ? $t['name'] : 'Nouvel enseignant', $id ? e($t['code']) . ' · ' . $t['students'] . ' élève(s) actif(s) · ' . (($t['zoom_link'] ?? '') || ($t['meet_link'] ?? '') ? 'cours sur ' . ROOM_PLATFORMS[($t['room_pref'] ?? '') === 'meet' && ($t['meet_link'] ?? '') ? 'meet' : (($t['zoom_link'] ?? '') ? 'zoom' : 'meet')] : '<span class="pill p-warn">sans salle de cours</span>') : '' . ($id ? ' · ' . app_status_html('enseignant', $id, $t['app_installed_at'] ?? null) : ''), '<a class="btn" href="' . url('admin/enseignantes') . '">← Liste des enseignantes</a>' . ($id ? ' <a class="btn" href="' . url('admin/planning', ['ens' => $id, 'v' => 'cal']) . '">Voir sa semaine</a>' : '')) ?>
    <?= shown_code_box() ?>
    <form method="post" class="panel" style="display:flex;flex-direction:column;gap:14px"><?= csrf_field() ?><input type="hidden" name="act" value="teacher_save"><input type="hidden" name="id" value="<?= $id ?>">
      <div class="form"><label class="f">Nom<input name="name" required value="<?= e($t['name']) ?>"></label><label class="f">Indicatif<input name="phone_prefix" list="prefixes" value="<?= e(setting('indicatif_enseignants', '+213')) ?>" pattern="\+\d{1,4}" style="max-width:110px" title="Utilisé seulement si le numéro est saisi sans indicatif (ex. 0664…)"></label>
        <datalist id="prefixes"><option value="+213">Algérie</option><option value="+33">France</option><option value="+32">Belgique</option><option value="+212">Maroc</option><option value="+216">Tunisie</option><option value="+44">Royaume-Uni</option><option value="+41">Suisse</option><option value="+1">Canada</option></datalist>
        <label class="f">WhatsApp<?php if (can_contacts()): ?><input name="phone" value="<?= e($t['phone']) ?>" placeholder="0664 12 34 56 ou +213 664 12 34 56"><?php else: ?><input value="<?= e(tel_show($t['phone'])) ?>" disabled><?php endif ?></label>
        <label class="f">Élèves max<input type="number" name="max_students" min="1" value="<?= (int) $t['max_students'] ?>"></label><label class="f">Statut<select name="status"><?= options_html(['Actif', 'Inactif'], $t['status']) ?></select></label>
        <label class="f">Pays<input name="country" value="<?= e($t['country']) ?>"></label></div>
      <div><div class="eyebrow">Formations proposées</div><?php foreach ($by as $s => $cs): ?><div style="margin-top:6px"><b class="small"><?= e($s) ?></b><div class="checks"><?php foreach ($cs as $c): ?><label class="c"><input type="checkbox" name="courses[]" value="<?= $c['id'] ?>" <?= in_array((int) $c['id'], $t['course_ids'], true) ? 'checked' : '' ?>> <?= e($c['name']) ?></label><?php endforeach ?></div></div><?php endforeach ?></div>
      <div class="grid2"><div><div class="eyebrow">Niveaux</div><div class="checks"><?= $cb('levels', niveaux(), $t['levels_a']) ?></div></div><div><div class="eyebrow">Public</div><div class="checks"><?= $cb('audiences', publics(), $t['audiences_a']) ?></div></div>
        <div><div class="eyebrow">Types de cours</div><div class="checks"><?= $cb('types', TYPES, $t['types_a']) ?></div></div><div><div class="eyebrow">Élèves acceptés</div><div class="checks"><?= $cb('genders', GENRES, $t['genders_a']) ?></div></div></div>
      <?php $crT = common_rates(); ?>
      <div><div class="eyebrow">Rémunération propre (<?= e(pay_currency()) ?> par heure<?= pay_mode() === 'eleve' ? ' et par élève' : ' de cours' ?>)</div><p class="muted small" style="margin:4px 0 6px">Laissez vide pour appliquer le tarif commun (Paramètres → Rémunération), affiché en gris. Remplissez une case seulement si cette enseignante a un tarif différent.</p>
        <div class="tbl-wrap"><table><thead><tr><th>Matière</th><?php foreach (TYPES as $ty): ?><th class="r"><?= $ty ?></th><?php endforeach ?></tr></thead><tbody>
        <?php foreach (subjects() as $s): ?><tr><td><?= e($s['name']) ?></td><?php foreach (TYPES as $ty): ?><td class="r"><input name="rate[<?= $s['id'] ?>][<?= $ty ?>]" type="number" step="0.01" min="0" style="width:90px;text-align:right" aria-label="<?= e($s['name'] . ' ' . $ty) ?>" placeholder="<?= e($crT[$ty] ?? '') ?>" value="<?= e($t['rates'][(int) $s['id'] . '|' . $ty] ?? '') ?>"></td><?php endforeach ?></tr><?php endforeach ?>
        </tbody></table></div></div>
      <label class="f">Lien Zoom de l'enseignante<input name="zoom_link" type="url" placeholder="https://us05web.zoom.us/j/1234567890?pwd=…" value="<?= e($t['zoom_link'] ?? '') ?>"></label>
      <?php if ($id): ?><div class="wide"><?= room_test_button(url('admin/tester', ['id' => $id, 'k' => 'zoom']), (string) ($t['zoom_link'] ?? '')) ?></div><?php endif ?>
      <label class="f">Lien Google Meet de l'enseignante<input name="meet_link" type="url" placeholder="https://meet.google.com/abc-defg-hij" value="<?= e($t['meet_link'] ?? '') ?>"></label>
      <?php if ($id): ?><div class="wide"><?= room_test_button(url('admin/tester', ['id' => $id, 'k' => 'meet']), (string) ($t['meet_link'] ?? '')) ?></div><?php endif ?>
      <label class="f">Outil par défaut<select name="room_pref"><?= options_html(ROOM_PLATFORMS, ($t['room_pref'] ?? '') === 'meet' ? 'meet' : 'zoom') ?></select></label>
      <label class="f">Titre dans les messages<select name="title"><?= options_html(teacher_titles(), $t['title'] ?? teacher_titles()[0]) ?></select></label>
      <label class="f">Observation<input name="notes" value="<?= e($t['notes']) ?>"></label>
      <div><button class="btn primary">Enregistrer</button></div>
    </form>
    <?php if ($id): ?>
    <?php foreach (teacher_profile_pending($id) as $pq): ?><?= profile_request_panel($pq) ?><?php endforeach ?>
    <?= teacher_students_panel($id) ?>
    <div class="grid2">
      <div class="panel"><h3>Disponibilités (heure d'Alger)</h3><?= dispo_editor($dispoRows, '<input type="hidden" name="id" value="' . $id . '">') ?></div>
      <div class="panel"><h3>Accès à l'espace enseignant</h3><p class="muted small"><?= $t['access_hash'] ? 'Un code est actif. En créer un nouveau désactive l\'ancien.' : 'Aucun code pour l\'instant.' ?></p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="teacher_code"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn primary"><?= $t['access_hash'] ? 'Créer un nouveau code' : 'Créer le code et le message' ?></button></form></div>
    </div>
    <?php $tdi = teacher_delete_info($id); ?>
    <div class="panel"><h3>Supprimer l'enseignante</h3>
    <?php if ($tdi['allowed']): ?><p class="small" style="margin:0 0 8px">Pour une fiche créée par erreur : elle n'a encore ni élève, ni séance, ni salaire. Ses disponibilités, formations et tarifs sont supprimés avec elle. <b>Action définitive.</b></p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="teacher_delete"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn danger" data-confirm="Supprimer définitivement <?= e($t['name']) ?> ?">Supprimer l'enseignante</button></form>
    <?php else: ?><p class="small muted" style="margin:0">Impossible : elle a un historique (inscriptions, séances ou salaires). Mettez son statut sur « Inactif » ci-dessus : elle n'est plus proposée aux nouvelles demandes et son code d'accès ne fonctionne plus, mais l'historique et les salaires restent justes.</p><?php endif ?></div>
    <?php endif ?>
    <?php return ob_get_clean();
}

function admin_view_groupes(): string
{
    $st = get('st', 'Actif');
    $gs = rows('SELECT g.*, t.name tn, c.name cn FROM class_groups g JOIN teachers t ON t.id = g.teacher_id JOIN courses c ON c.id = g.course_id WHERE g.status = ? ORDER BY c.name, t.name', [$st === 'Fermé' ? 'Fermé' : 'Actif']);
    ob_start(); ?>
    <?= head_block('Groupes', 'Binômes et collectifs : un créneau partagé, un forfait par élève. Taille maximale : ' . group_capacity('Binôme') . ' en binôme, ' . group_capacity('Collectif') . ' en collectif (Paramètres → Réglages).') ?>
    <div class="filters"><a href="<?= url('admin/groupes') ?>" aria-current="<?= $st !== 'Fermé' ? 'true' : 'false' ?>">Ouverts</a><a href="<?= url('admin/groupes', ['st' => 'Fermé']) ?>" aria-current="<?= $st === 'Fermé' ? 'true' : 'false' ?>">Fermés</a></div>
    <div class="panel"><div class="tbl-wrap"><table><thead><tr><th>Groupe</th><th>Formation</th><th>Enseignante</th><th>Créneaux (Alger)</th><th>Élèves</th><th>Salle de cours</th><th></th></tr></thead><tbody>
    <?php foreach ($gs as $g): $m = group_members((int) $g['id']); $cap = group_capacity($g['type']); ?>
      <tr><td class="mono"><?= e($g['code']) ?><br><span class="muted small"><?= e($g['type']) ?></span></td><td><?= e($g['cn']) ?><br><span class="muted small"><?= e($g['level']) ?></span></td><td><?= e($g['tn']) ?></td>
        <td class="num"><?= e(slots_text(json_decode($g['slots'], true) ?: [])) ?><br><span class="muted small"><?= (int) $g['minutes'] ?> min</span></td>
        <td style="min-width:230px"><span class="pill <?= count($m) >= $cap ? 'p-warn' : (count($m) ? 'p-ok' : 'p-mute') ?>"><?= count($m) ?> / <?= $cap ?></span>
          <?php foreach ($m as $x): ?><div class="row" style="justify-content:space-between;margin-top:4px;gap:6px"><a class="small" href="<?= url('admin/inscription', ['id' => $x['id']]) ?>"><?= e($x['sn']) ?></a>
            <details class="small"><summary class="muted" style="cursor:pointer">Retirer</summary><form method="post" style="display:flex;flex-direction:column;gap:4px;margin-top:4px"><?= csrf_field() ?><input type="hidden" name="act" value="group_leave"><input type="hidden" name="enrollment_id" value="<?= $x['id'] ?>">
              <button class="btn small" name="mode" value="replanifier" data-confirm="Retirer <?= e($x['sn']) ?> du groupe ? Ses séances à venir sont retirées ; ses heures restent sur son forfait.">Continue ailleurs</button>
              <button class="btn small danger" name="mode" value="arreter" data-confirm="Retirer <?= e($x['sn']) ?> et terminer son inscription ?">Arrête les cours</button></form></details></div><?php endforeach ?>
          <?php if (count($m) < $cap && $g['status'] === 'Actif'): $cand = group_candidates((int) $g['id']); ?>
            <?php if ($cand): ?><form method="post" class="row" style="margin-top:6px;gap:4px"><?= csrf_field() ?><input type="hidden" name="act" value="group_add"><input type="hidden" name="id" value="<?= $g['id'] ?>">
              <select name="enrollment_id" aria-label="Élève à ajouter" style="flex:1;min-width:120px"><option value="">Ajouter…</option><?php foreach ($cand as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['sn'] . ($c['gcode'] ? ' (quitte ' . $c['gcode'] . ')' : '')) ?></option><?php endforeach ?></select>
              <button class="btn small" data-confirm="Ajouter cet élève ? Ses séances à venir prennent l'enseignante et les créneaux du groupe.">OK</button></form>
            <?php else: ?><p class="muted small" style="margin:6px 0 0">Aucune inscription compatible à ajouter (même formation, même formule, avec forfait).</p><?php endif ?>
          <?php endif ?></td>
        <td style="min-width:220px"><?= room_choice_html('group_zoom', (int) $g['id'], (string) ($g['room_pref'] ?? ''), (string) ($g['zoom_link'] ?? ''), 'ce groupe', (string) ($g['zoom_link'] ?: teacher_room((int) $g['teacher_id'], (string) ($g['room_pref'] ?? '')))) ?></td>
        <td class="r"><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="group_status"><input type="hidden" name="id" value="<?= $g['id'] ?>"><button class="btn small ghost" name="status" value="<?= $g['status'] === 'Actif' ? 'Fermé' : 'Actif' ?>"><?= $g['status'] === 'Actif' ? 'Fermer aux inscriptions' : 'Rouvrir' ?></button></form></td></tr>
    <?php endforeach ?>
    <?php if (!$gs): ?><tr><td colspan="7" class="muted">Aucun groupe.</td></tr><?php endif ?>
    </tbody></table></div></div>
    <?php return ob_get_clean();
}

/** Confirmation d'identité avant une action sensible (téléphone gardé). */
function admin_view_confirmer(): string
{
    $me = row('SELECT * FROM admins WHERE id = ?', [user()['id']]);
    $r = preg_match('/^[a-zA-Z0-9_=&%\/.-]*$/', (string) get('r')) ? (string) get('r') : 'p=admin';
    ob_start(); ?>
    <?= head_block('Confirmer votre identité', 'Cette session reste ouverte sur ce téléphone. Pour les actions sensibles, confirmez que c\'est bien vous (valable ' . REAUTH_MINUTES . ' minutes).') ?>
    <div class="panel" style="max-width:420px"><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="reauth"><input type="hidden" name="r" value="<?= e($r) ?>">
      <?php if ((int) $me['totp_enabled']): ?><label class="f wide">Code de double vérification (6 chiffres)<input name="secret" inputmode="numeric" autocomplete="one-time-code" maxlength="11" required autofocus></label>
      <?php else: ?><label class="f wide">Mot de passe<input type="password" name="secret" autocomplete="current-password" required autofocus></label><?php endif ?>
      <div class="wide"><button class="btn primary">Confirmer</button> <a class="btn ghost" href="<?= url('admin') ?>">Annuler</a></div></form></div>
    <?php return ob_get_clean();
}

/** Page refusée pour ce poste. */
function denied_html(): string
{
    return head_block('Accès non autorisé', 'Votre poste (' . e(admin_role()['name']) . ') ne donne pas accès à cette rubrique. Si vous en avez besoin, demandez à la Directrice d\'ajuster votre poste dans Paramètres → Comptes.', '<a class="btn" href="' . url('admin') . '">Tableau de bord</a>');
}

/** Postes et droits (Directrice) : un tableau par poste, niveaux par domaine, droit aux coordonnées. */
function roles_panel(array $roles): string
{
    $count = [];
    foreach (rows('SELECT role_id, COUNT(*) n FROM admins GROUP BY role_id') as $r) $count[(int) $r['role_id']] = (int) $r['n'];
    $form = function (?array $r) use ($count) {
        $p = $r ? (json_decode((string) $r['perms'], true) ?: []) : [];
        $dir = $r && (int) $r['is_director'];
        $h = '<form method="post" class="role-form">' . csrf_field() . '<input type="hidden" name="act" value="role_save"><input type="hidden" name="id" value="' . (int) ($r['id'] ?? 0) . '">'
            . '<div class="row" style="justify-content:space-between;align-items:flex-end"><label class="f" style="flex:1;min-width:180px">Nom du poste<input name="name" required maxlength="60" value="' . e($r['name'] ?? '') . '" placeholder="Ex. Assistante WhatsApp"></label>'
            . ($r ? '<span class="small muted">' . ($count[(int) $r['id']] ?? 0) . ' personne(s)</span>' : '') . '</div>';
        if ($dir) $h .= '<p class="small" style="margin:6px 0">La Directrice a toujours tous les droits, y compris les comptes, les postes et les mises à jour. Seul son nom peut changer.</p>';
        else {
            $h .= '<div class="tbl-wrap"><table class="rights"><thead><tr><th>Rubrique</th>' . '<th title="Aucun accès">Aucun</th><th title="Consultation">Voir</th><th title="Modification">Modifier</th>' . '</tr></thead><tbody>';
            foreach (PERM_DOMAINS as $k => $label) {
                $cur = (int) ($p[$k] ?? 0);
                $h .= '<tr><td>' . e($label) . '</td>' . implode('', array_map(fn($lv) => '<td class="c"><input type="radio" name="lvl[' . $k . ']" value="' . $lv . '"' . ($cur === $lv ? ' checked' : '') . ' aria-label="' . e($label . ' : ' . PERM_LEVELS[$lv]) . '"></td>', array_keys(PERM_LEVELS))) . '</tr>';
            }
            $h .= '</tbody></table></div><label class="c" style="margin:8px 0"><input type="checkbox" name="contacts" value="1"' . (!$r || (int) $r['contacts'] ? ' checked' : '') . '> <span>Voir les numéros de téléphone des familles et des enseignantes (et les contacter sur WhatsApp)</span></label>';
        }
        $h .= '<div class="row"><button class="btn primary small">' . ($r ? 'Enregistrer' : 'Créer le poste') . '</button></div></form>';
        if ($r && !$dir && empty($count[(int) $r['id']])) $h .= '<form method="post" style="margin-top:6px">' . csrf_field() . '<input type="hidden" name="act" value="role_delete"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button class="btn small ghost" data-confirm="Supprimer ce poste ?">Supprimer ce poste</button></form>';
        return $h;
    };
    $h = '<div class="panel" id="postes"><h3>Postes et droits d\'accès</h3><p class="small" style="margin:0 0 8px">Chaque administrateur a un poste. Pour chaque rubrique : aucun accès, consultation, ou modification. Le changement s\'applique tout de suite à toutes les personnes du poste. Pour un besoin particulier, créez un poste à part plutôt qu\'une exception pour une personne.</p>';
    foreach ($roles as $r) $h .= '<details class="role"><summary><b>' . e($r['name']) . '</b> <span class="muted small">' . ((int) $r['is_director'] ? 'tous les droits' : e(role_summary($r))) . '</span></summary>' . $form($r) . '</details>';
    $h .= '<details class="role"><summary><b>+ Nouveau poste</b></summary>' . $form(null) . '</details></div>';
    return $h;
}
function role_summary(array $r): string
{
    $p = json_decode((string) $r['perms'], true) ?: [];
    $w = array_keys(array_filter($p, fn($l) => (int) $l === 2)); $rd = array_keys(array_filter($p, fn($l) => (int) $l === 1));
    return ($w ? 'modifie : ' . implode(', ', array_map(fn($k) => (mb_strtolower(mb_substr(PERM_DOMAINS[$k], 0, 1)) . mb_substr(PERM_DOMAINS[$k], 1)), $w)) : 'ne modifie rien') . ($rd ? ' · consulte : ' . implode(', ', array_map(fn($k) => (mb_strtolower(mb_substr(PERM_DOMAINS[$k], 0, 1)) . mb_substr(PERM_DOMAINS[$k], 1)), $rd)) : '');
}

/** « Application installée » et « Notifications activées » d'une famille ou d'une enseignante. */
function app_status_html(string $role, int $id, ?string $installed): string
{
    $notif = (int) val('SELECT COUNT(*) FROM push_subs WHERE role = ? AND user_id = ?', [$role, $id]);
    return '<span class="pill ' . ($installed ? 'p-ok' : 'p-warn') . '">' . ($installed ? 'application installée' : 'application non installée') . '</span> <span class="pill ' . ($notif ? 'p-ok' : 'p-warn') . '">' . ($notif ? 'notifications activées' : 'notifications non activées') . '</span>';
}

/* ---------------- tickets ---------------- */
function admin_view_tickets(): string
{
    $cats = ticket_visible_cats();
    $id = (int) get('id');
    if ($id && ($t = row('SELECT * FROM tickets WHERE id = ?', [$id])) && in_array($t['category'], $cats, true)) return admin_ticket_detail($t);
    $st = (string) get('st', 'ouverts'); $cat = (string) get('cat', ''); $mine = (string) get('resp', ''); $q = trim((string) get('q', ''));
    $where = ['category IN (' . implode(',', array_fill(0, max(1, count($cats)), '?')) . ')']; $params = $cats ?: ['-'];
    if ($st === 'ouverts') { $where[] = 'status IN (?, ?, ?)'; array_push($params, TK_NEW, TK_PROGRESS, TK_WAIT); }
    elseif ($st === 'traiter') { $where[] = 'status IN (?, ?) AND last_actor = ?'; array_push($params, TK_NEW, TK_PROGRESS, 'demandeur'); }
    elseif ($st === 'resolus') { $where[] = 'status IN (?, ?)'; array_push($params, TK_RESOLVED, TK_CLOSED); }
    if ($cat !== '' && isset(TICKET_CATEGORIES[$cat])) { $where[] = 'category = ?'; $params[] = $cat; }
    if ($mine === 'moi') { $where[] = 'assigned_admin = ?'; $params[] = (int) user()['id']; } elseif ($mine === 'aucun') $where[] = 'assigned_admin IS NULL';
    if ($q !== '') { [$sw, $sp] = search_where($q, ['code', 'subject'], []); $where[] = $sw; $params = array_merge($params, $sp); }
    $list = rows('SELECT * FROM tickets WHERE ' . implode(' AND ', $where) . " ORDER BY (priority = 'urgente' AND status IN ('" . TK_NEW . "', '" . TK_PROGRESS . "')) DESC, (last_actor = 'demandeur' AND status IN ('" . TK_NEW . "', '" . TK_PROGRESS . "')) DESC, updated_at DESC", $params);
    [$page, $nAll, $pgN, $pagesN] = page_slice($list);
    $pg = pager($nAll, $pgN, $pagesN, 'admin/tickets', array_filter(['st' => $st, 'cat' => $cat, 'resp' => $mine, 'q' => $q]), 'tickets');
    $stats = tickets_stats();
    ob_start(); ?>
    <?= head_block('Tickets', 'Problèmes signalés par les familles et les enseignantes depuis leur espace. Urgents et sans réponse en premier. Vous voyez les types de tickets autorisés pour votre poste.') ?>
    <form class="row" method="get" style="margin-bottom:10px"><input type="hidden" name="p" value="admin/tickets"><input name="q" value="<?= e($q) ?>" placeholder="Numéro, titre…" aria-label="Rechercher">
      <select name="st" data-autosubmit aria-label="État"><?= options_html(['ouverts' => 'Ouverts', 'traiter' => 'À traiter (réponse attendue de nous)', 'resolus' => 'Résolus et clos', 'tous' => 'Tous'], $st) ?></select>
      <select name="cat" data-autosubmit aria-label="Type"><option value="">Tous les types</option><?= options_html(array_intersect_key(array_map(fn($x) => $x[0], TICKET_CATEGORIES), array_flip($cats)), $cat) ?></select>
      <select name="resp" data-autosubmit aria-label="Responsable"><?= options_html(['' => 'Tous les responsables', 'moi' => 'Mes tickets', 'aucun' => 'Sans responsable'], $mine) ?></select><button class="btn small">Filtrer</button></form>
    <div class="panel"><?php if (!$list): ?><p class="muted" style="margin:0">Aucun ticket.</p><?php else: ?><div class="tbl-wrap"><table class="stack"><thead><tr><th>Ticket</th><th>Demandeur</th><th>État</th><th>Responsable</th><th>Mis à jour</th></tr></thead><tbody>
      <?php foreach ($page as $t): ?><tr><td data-l="Ticket"><a href="<?= url('admin/tickets', ['id' => $t['id']]) ?>"><b><?= e($t['code']) ?></b> · <?= e($t['subject']) ?></a><br><span class="small muted"><?= e(ticket_cat_label((string) $t['category'])) ?></span></td>
        <td data-l="Demandeur"><?= e(requester_name((string) $t['who'], (int) $t['user_id'])) ?><br><span class="small muted"><?= $t['who'] === 'enseignant' ? 'enseignante' : 'famille' ?></span></td>
        <td data-l="État"><?= ticket_status_pill($t) ?><?= ticket_overdue($t) ? ' <span class="pill p-warn">sans réponse 24 h</span>' : ($t['last_actor'] === 'demandeur' && in_array($t['status'], [TK_NEW, TK_PROGRESS], true) ? ' <span class="pill p-info">à traiter</span>' : '') ?></td>
        <td data-l="Responsable"><?= $t['assigned_admin'] ? e((string) val('SELECT name FROM admins WHERE id = ?', [$t['assigned_admin']])) : '<span class="muted">—</span>' ?></td><td data-l="Mis à jour" class="num"><?= e(fdt((string) $t['updated_at'])) ?></td></tr><?php endforeach ?>
    </tbody></table></div><?= $pg ?><?php endif ?></div>
    <details class="panel"><summary><b>Statistiques (90 derniers jours)</b></summary>
      <p class="small" style="margin:8px 0"><?= (int) $stats['n'] ?> ticket(s) · première réponse en <?= $stats['first'] !== null ? hrs($stats['first']) : '—' ?> en moyenne · résolution en <?= $stats['resolve'] !== null ? hrs($stats['resolve']) : '—' ?> en moyenne.</p>
      <?php foreach ($stats['by'] as $c => $n): ?><div class="small"><?= e(ticket_cat_label((string) $c)) ?> : <b><?= $n ?></b></div><?php endforeach ?></details>
    <?php return ob_get_clean();
}
function admin_ticket_detail(array $t): string
{
    $edit = can('tickets', 2);
    $sess = $t['session_id'] ? row('SELECT s.*, st.name sn FROM sessions s JOIN students st ON st.id = s.student_id WHERE s.id = ?', [$t['session_id']]) : null;
    $staff = array_filter(rows('SELECT id, name FROM admins WHERE active = 1 ORDER BY name'), fn($a) => ticket_visible_cat((string) $t['category'], (int) $a['id']));
    $reqLink = $t['who'] === 'enseignant' ? url('admin/enseignant', ['id' => $t['user_id']]) : url('admin/famille', ['id' => $t['user_id']]);
    ob_start(); ?>
    <?= head_block($t['code'] . ' · ' . $t['subject'], e(ticket_cat_label((string) $t['category'])) . ' · ' . ticket_status_pill($t) . ' · envoyé le ' . e(fdt((string) $t['created_at'])), '<a class="btn" href="' . url('admin/tickets') . '">← Tickets</a>') ?>
    <div class="grid2">
      <div class="panel"><h3>Échanges</h3><?= ticket_thread_html($t, true) ?>
        <?php if ($edit): ?><form method="post" enctype="multipart/form-data" class="form" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="act" value="ticket_reply"><input type="hidden" name="id" value="<?= $t['id'] ?>">
          <label class="f wide">Votre réponse<textarea name="body" rows="4" maxlength="4000"></textarea></label>
          <label class="f">Pièce jointe (facultatif)<input type="file" name="file" accept="image/*,application/pdf"></label>
          <label class="f">État après envoi<select name="status"><?= options_html([TK_PROGRESS => 'En cours', TK_WAIT => 'En attente de sa réponse', TK_RESOLVED => 'Résolu', TK_CLOSED => 'Clos'], in_array($t['status'], [TK_NEW], true) ? TK_PROGRESS : $t['status']) ?></select></label>
          <label class="c wide"><input type="checkbox" name="internal" value="1"> <span>Note interne (jamais visible par le demandeur, aucune notification)</span></label>
          <div class="wide"><button class="btn primary">Envoyer</button></div></form><?php endif ?></div>
      <div class="panel"><h3>Détails</h3>
        <p class="small" style="margin:0 0 6px">Demandeur : <a href="<?= $reqLink ?>"><b><?= e(requester_name((string) $t['who'], (int) $t['user_id'])) ?></b></a> (<?= $t['who'] === 'enseignant' ? 'enseignante' : 'famille' ?>)</p>
        <?php if ($sess): ?><p class="small" style="margin:0 0 6px">Séance : <a href="<?= url('admin/seance', ['id' => $sess['id']]) ?>"><?= e(fd($sess['date'])) ?> à <?= hm((int) $sess['start_min']) ?> · <?= e($sess['sn']) ?></a> (<?= e($sess['status']) ?>)</p><?php endif ?>
        <?php if ($t['device']): ?><p class="small muted" style="margin:0 0 6px">Appareil : <?= e(mb_substr((string) $t['device'], 0, 160)) ?></p><?php endif ?>
        <p class="small" style="margin:0 0 6px">Première réponse : <?= $t['first_reply_at'] ? e(fdt((string) $t['first_reply_at'])) : '<span class="pill p-warn">pas encore</span>' ?><?= $t['resolved_at'] ? ' · résolu le ' . e(fdt((string) $t['resolved_at'])) : '' ?></p>
        <?php if ($edit): ?><form method="post" class="row" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="act" value="ticket_assign"><input type="hidden" name="id" value="<?= $t['id'] ?>">
          <select name="admin_id" aria-label="Responsable"><option value="0">Sans responsable</option><?php foreach ($staff as $a): ?><option value="<?= $a['id'] ?>" <?= (int) $t['assigned_admin'] === (int) $a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach ?></select>
          <button class="btn small">Attribuer</button><?php if ((int) $t['assigned_admin'] !== (int) user()['id']): ?><button class="btn small primary" name="admin_id" value="<?= (int) user()['id'] ?>">Je m'en occupe</button><?php endif ?></form><?php endif ?>
      </div>
    </div>
    <?php return ob_get_clean();
}

const WIZ_STEPS = [1 => 'Identité', 2 => 'Région', 3 => 'Catalogue et tarifs', 4 => 'Règles', 5 => 'Paiements et messages', 6 => 'Rémunération'];
function config_step(): int { $v = (string) setting('config_etape', 'fini'); return $v === 'fini' ? 7 : max(1, min(6, (int) $v)); }
function admin_view_configuration(): string
{
    $done = config_step();
    $st = max(1, min(6, (int) (get('e') ?: min($done, 6))));
    $col = fn($k) => brand_setting($k);
    ob_start(); ?>
    <?= head_block('Configuration de l\'institut', 'Six étapes pour que l\'application soit prête. Tout reste modifiable ensuite dans Paramètres.', $done <= 6 ? '<a class="btn" href="' . url('admin') . '">Terminer plus tard</a>' : '') ?>
    <ol class="wiz-steps cfg-steps"><?php foreach (WIZ_STEPS as $i => $l): ?><li class="<?= $i < $done ? 'done' : '' ?> <?= $i === $st ? 'cur' : '' ?>"><a href="<?= url('admin/configuration', ['e' => $i]) ?>"><span><?= $i < $done ? '✓' : $i ?></span><?= e($l) ?></a></li><?php endforeach ?></ol>
    <form method="post" enctype="multipart/form-data" class="panel form"><?= csrf_field() ?><input type="hidden" name="act" value="wizard_save"><input type="hidden" name="step" value="<?= $st ?>">
    <h3 class="wide"><?= $st ?>. <?= e(WIZ_STEPS[$st]) ?></h3>
    <?php switch ($st):
    case 1: ?>
      <label class="f">Nom de l'institut<input name="nom_institut" required value="<?= e(setting('nom_institut', '')) ?>"></label>
      <label class="f">Site web (facultatif)<input name="site_web" value="<?= e(setting('site_web', '')) ?>" placeholder="https://www.mon-institut.com"></label>
      <label class="f">Logo (PNG, JPG ou WebP, 1 Mo)<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"><?= brand_logo_url('logo') ? '<small class="muted">Un logo est déjà enregistré : laissez vide pour le garder.</small>' : '' ?></label>
      <label class="f">Icône carrée (facultatif)<input type="file" name="logo_carre" accept="image/png,image/jpeg,image/webp"></label>
      <?php foreach (['couleur_principale' => 'Couleur principale', 'couleur_secondaire' => 'Couleur secondaire', 'couleur_texte' => 'Couleur du texte', 'couleur_fond' => 'Couleur de fond'] as $k => $l): ?>
        <label class="f"><?= e($l) ?><input type="color" name="<?= $k ?>" value="<?= e($col($k)) ?>" style="height:42px"></label>
      <?php endforeach ?>
      <label class="f">Police des titres<select name="police_titres"><?php foreach (POLICES as $n => $_): ?><option <?= $col('police_titres') === $n ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach ?></select></label>
      <label class="f">Police du texte<select name="police_texte"><?php foreach (POLICES as $n => $_): ?><option <?= $col('police_texte') === $n ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach ?></select></label>
    <?php break; case 2: $tzs = TZ_VILLES; uasort($tzs, fn($a, $b) => strcoll($a[0], $b[0])); ?>
      <label class="f">Fuseau horaire de l'institut<select name="fuseau_institut"><?php foreach ($tzs as $z => [$city]): ?><option value="<?= e($z) ?>" <?= tz_ref() === $z ? 'selected' : '' ?>><?= e($city) ?></option><?php endforeach ?></select><small class="muted">Toutes les heures de l'application seront dans ce fuseau.</small></label>
      <label class="f">Devise des élèves<input name="devise_eleves" required maxlength="8" value="<?= e(devise_eleves()) ?>" placeholder="EUR, USD, DA, MAD…"></label>
      <label class="f">Position du symbole<select name="devise_position"><option value="apres" <?= setting('devise_position', 'apres') !== 'avant' ? 'selected' : '' ?>>Après (40,00 EUR)</option><option value="avant" <?= setting('devise_position', 'apres') === 'avant' ? 'selected' : '' ?>>Avant ($40.00)</option></select></label>
      <label class="f">Séparateur décimal<select name="separateur_decimal"><option value="," <?= setting('separateur_decimal', ',') !== '.' ? 'selected' : '' ?>>Virgule (1 250,50)</option><option value="." <?= setting('separateur_decimal', ',') === '.' ? 'selected' : '' ?>>Point (1,250.50)</option></select></label>
      <label class="f">Indicatif des familles (numéro saisi sans indicatif)<input name="indicatif_defaut" value="<?= e(setting('indicatif_defaut', '')) ?>" placeholder="+33"></label>
      <label class="f">Indicatif des enseignants<input name="indicatif_enseignants" value="<?= e(setting('indicatif_enseignants', '')) ?>" placeholder="+213"></label>
    <?php break; case 3: $subs = subjects(); ?>
      <?php if (!$subs): ?><label class="f wide">Partir d'un modèle de catalogue<select name="catalogue"><?php foreach (CATALOGUES as $k => $c): ?><option value="<?= e($k) ?>"><?= e($c['label'] . ' — ' . $c['desc']) ?></option><?php endforeach ?></select><small class="muted">Vous ajoutez ensuite vos propres matières et formations dans Paramètres → Catalogue. Enregistrez pour voir les tarifs.</small></label>
      <?php else: ?><div class="wide"><p class="small" style="margin:0 0 8px">Tarif à l'heure payé par l'élève (<?= e(devise_eleves()) ?>), par matière et type de cours.</p><div class="tbl-wrap"><table><thead><tr><th>Matière</th><?php foreach (TYPES as $t): ?><th class="r"><?= e(type_label($t)) ?></th><?php endforeach ?></tr></thead><tbody>
        <?php foreach ($subs as $sb): ?><tr><td><?= e($sb['name']) ?></td><?php foreach (['ind' => 'price_ind', 'bin' => 'price_bin', 'col' => 'price_col'] as $k => $c): ?><td class="r"><input name="price[<?= $sb['id'] ?>][<?= $k ?>]" type="number" step="0.05" min="0" value="<?= e($sb[$c]) ?>" style="width:90px;text-align:right" aria-label="<?= e($sb['name'] . ' ' . $k) ?>"></td><?php endforeach ?></tr><?php endforeach ?>
        </tbody></table></div><p class="muted small">Matières et formations : Paramètres → Catalogue.</p></div><?php endif ?>
    <?php break; case 4: ?>
      <label class="f">Frais d'inscription (<?= e(devise_eleves()) ?>, une seule fois par élève, 0 = aucun)<input name="frais_inscription" type="number" step="0.5" min="0" value="<?= e(setting('frais_inscription', '0')) ?>"></label>
      <label class="f">Semaines d'un forfait standard<input name="semaines_forfait" type="number" min="1" value="<?= e(setting('semaines_forfait', '4')) ?>"></label>
      <label class="f">Prévenir quand il reste (heures)<input name="seuil_renouvellement" type="number" step="0.5" min="0" value="<?= e(setting('seuil_renouvellement', '2')) ?>"></label>
      <label class="f">Élèves max. en <?= e(mb_strtolower(type_label('Binôme'))) ?><input name="max_binome" type="number" min="2" value="<?= e(setting('max_binome', '2')) ?>"></label>
      <label class="f">Élèves max. en <?= e(mb_strtolower(type_label('Collectif'))) ?><input name="max_collectif" type="number" min="2" value="<?= e(setting('max_collectif', '6')) ?>"></label>
      <label class="f">Mot utilisé pour les enseignants<!--novocab--><select name="terme_enseignant"><?php foreach (TERMES_ENSEIGNANT as $k => [$sg, $pl2]): ?><option value="<?= e($k) ?>" <?= (string) setting('terme_enseignant', 'enseignant') === $k ? 'selected' : '' ?>><?= e(ucfirst($sg) . ' / ' . $pl2) ?></option><?php endforeach ?></select><!--/novocab--></label>
      <div class="f"><span>Séance d'essai</span><label class="c"><input type="checkbox" name="essai_actif" value="1" <?= trials_enabled() ? 'checked' : '' ?>> Proposer une séance d'essai aux familles</label></div>
      <label class="f">Durée de l'essai (minutes)<input name="duree_essai" type="number" min="15" max="120" step="5" value="<?= e(setting('duree_essai', '30')) ?>"></label>
      <label class="f">Prix de l'essai (<?= e(devise_eleves()) ?>, 0 = offert)<input name="prix_essai" type="number" min="0" step="0.5" value="<?= e(setting('prix_essai', '0')) ?>"></label>
      <p class="wide muted small" style="margin:0">Absences : une absence <b>non justifiée</b> décompte l'heure de l'élève et est payée à l'enseignant ; une absence <b>justifiée</b> est reportée en fin de forfait et n'est pas payée.</p>
    <?php break; case 5: $cur = (string) setting('pack_messages', 'neutre'); ?>
      <label class="f">Moyens de paiement acceptés (un par ligne)<textarea name="moyens_paiement" rows="6"><?= e(implode("\n", modes_paiement())) ?></textarea></label>
      <label class="f">Coordonnées pour payer (dans le message de proposition, une ligne par information)<textarea name="coordonnees_paiement" rows="6" placeholder="- Bénéficiaire : …&#10;- IBAN : …"><?= e(setting('coordonnees_paiement', '')) ?></textarea></label>
      <label class="f wide">Résumé des modalités (espace famille)<input name="modalites_paiement" value="<?= e(setting('modalites_paiement', '')) ?>" placeholder="Virement bancaire ou PayPal"></label>
      <div class="f wide"><span>Style des messages WhatsApp</span><?php foreach (MESSAGE_PACKS as $k => $pk): ?><label class="c"><input type="radio" name="pack" value="<?= e($k) ?>" <?= $k === $cur ? 'checked' : '' ?>> <span><b><?= e($pk['label']) ?></b> : <?= e($pk['desc']) ?></span></label><?php endforeach ?>
        <small class="muted">Changer de style remplace tous les messages par ceux du style choisi. Chaque message reste modifiable dans Paramètres → Messages WhatsApp.</small></div>
    <?php break; case 6: $cr = common_rates(); ?>
      <label class="f">Devise des salaires<input name="devise_salaires" maxlength="8" value="<?= e(pay_currency()) ?>"></label>
      <div class="f wide"><span>Mode de calcul</span>
        <label class="c"><input type="radio" name="mode_remuneration" value="seance" <?= pay_mode() === 'seance' ? 'checked' : '' ?>> <span><b>À l'heure de cours</b> : une séance de groupe compte une fois.</span></label>
        <label class="c"><input type="radio" name="mode_remuneration" value="eleve" <?= pay_mode() === 'eleve' ? 'checked' : '' ?>> <span><b>À l'heure et par élève</b> : une séance de groupe est payée autant de fois qu'il y a d'élèves.</span></label></div>
      <?php foreach (PAY_KEYS as $type => $k): ?><label class="f">Tarif commun · <?= e(type_label($type)) ?> (par heure)<input name="<?= $k ?>" type="number" step="0.01" min="0" value="<?= e($cr[$type] ?? '') ?>"></label><?php endforeach ?>
      <label class="f">Séance d'essai : montant par essai<input name="remu_essai" type="number" step="0.01" min="0" value="<?= e(setting('remu_essai', '')) ?>" placeholder="vide = tarif individuel au prorata"></label>
      <p class="wide muted small" style="margin:0">Un enseignant peut avoir ses propres tarifs sur sa fiche : ils remplacent le tarif commun pour lui seul.</p>
    <?php endswitch ?>
    <div class="wide row"><?php if ($st > 1): ?><a class="btn" href="<?= url('admin/configuration', ['e' => $st - 1]) ?>">← Étape précédente</a><?php endif ?><button class="btn primary"><?= $st < 6 ? 'Enregistrer et continuer' : 'Terminer la configuration' ?></button></div>
    </form>
    <?php if ($st === 6 || $done > 6): ?><p class="muted small">Ensuite : ajoutez vos enseignants (Paramètres → Enseignants) ou importez-les avec vos élèves (<a href="<?= url('admin/importer') ?>">Importer des données</a>), puis partagez le formulaire d'inscription (Paramètres → Sources des demandes).</p><?php endif ?>
    <?php return ob_get_clean();
}

function admin_view_importer(): string
{
    require_once ROOT . '/tools/import_standard.php';
    $rep = $_SESSION['import_std_report'] ?? null;
    unset($_SESSION['import_std_report']);
    $models = import_models();
    $hasData = (int) val('SELECT COUNT(*) FROM students') + (int) val('SELECT COUNT(*) FROM teachers');
    ob_start(); ?>
    <?= head_block('Importer des données', 'Vos enseignants, élèves et inscriptions en cours, depuis un fichier Excel ou CSV. Vérifiez toujours avant d\'importer.', '<a class="btn" href="' . url('admin/parametres', ['t' => 'sources']) . '">← Paramètres</a>') ?>
    <div class="panel"><h3>1. Téléchargez les modèles</h3>
      <p class="small" style="margin:0 0 10px">Remplissez-les dans Excel (ou Google Sheets), dans cet ordre : les enseignants et les élèves d'abord, puis les inscriptions. Les deux premières lignes sont des exemples : remplacez-les. Gardez la ligne des titres.</p>
      <div class="grid2"><?php foreach ($models as $k => $m): ?><div class="card" style="padding:12px 14px"><b><?= e($m['label']) ?></b><p class="muted small" style="margin:4px 0 8px"><?= e($m['desc']) ?></p><a class="btn small" href="<?= url('admin/importer', ['modele' => $k]) ?>">Télécharger le modèle</a></div><?php endforeach ?></div>
      <p class="muted small" style="margin:10px 0 0">Les formations doivent porter exactement le nom du catalogue (Paramètres → Catalogue). Jours : Lun, Mar, Mer, Jeu, Ven, Sam, Dim. Heures : <?= e(heure_ref()) ?>.</p></div>
    <div class="panel"><h3>2. Envoyez le fichier rempli</h3>
      <form method="post" enctype="multipart/form-data" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="import_std">
        <label class="f">Données<select name="type"><?php foreach ($models as $k => $m): ?><option value="<?= e($k) ?>" <?= ($rep['type'] ?? '') === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option><?php endforeach ?></select></label>
        <label class="f">Fichier (.xlsx ou .csv, 5 Mo max.)<input type="file" name="fichier" accept=".xlsx,.csv,.txt" required></label>
        <div class="wide row"><button class="btn" name="mode" value="dry">Vérifier (rien n'est enregistré)</button><button class="btn primary" name="mode" value="apply" data-confirm="Importer les lignes sans erreur de ce fichier ?">Importer</button></div>
        <p class="wide muted small" style="margin:0">Les lignes en erreur ne sont jamais importées : corrigez-les dans le fichier et renvoyez-le. Une personne déjà présente (même téléphone, même nom) n'est pas créée deux fois.</p></form></div>
    <?php if ($rep): ?><div class="panel" id="rapport"><h3>Rapport · <?= e($models[$rep['type']]['label'] ?? '') ?> · <?= e($rep['file']) ?> <?= $rep['applied'] ? '(importé)' : '(vérification, rien enregistré)' ?></h3>
      <p class="small" style="margin:0 0 8px"><?= (int) $rep['total'] ?> ligne(s) lue(s) · <b><?= $rep['applied'] ? (int) $rep['done'] . ' importée(s)' : (int) $rep['ok'] . ' prête(s) à importer' ?></b> · <?= count($rep['errors']) ?> en erreur</p>
      <?php if ($rep['errors']): ?><div class="tbl-wrap"><table><thead><tr><th>Ligne</th><th>À corriger</th></tr></thead><tbody><?php foreach (array_slice($rep['errors'], 0, 300) as [$l, $m]): ?><tr><td class="num"><?= (int) $l ?></td><td><?= e($m) ?></td></tr><?php endforeach ?></tbody></table></div><?php endif ?>
      <?php if ($rep['notes']): ?><ul class="small muted"><?php foreach (array_slice($rep['notes'], 0, 100) as $nn): ?><li><?= e($nn) ?></li><?php endforeach ?></ul><?php endif ?>
      <?php if (!$rep['applied'] && $rep['ok']): ?><p class="small" style="margin:8px 0 0">Tout est bon ? Renvoyez le même fichier avec <b>Importer</b>.</p><?php endif ?></div><?php endif ?>
    <?php if (!$hasData && !(int) val('SELECT COUNT(*) FROM requests')): ?><div class="panel"><h3>Données de démonstration</h3>
      <p class="small" style="margin:0 0 8px">Pour découvrir l'application ou la présenter sans vraies données : 5 enseignants, une dizaine d'élèves (dont une fratrie et un binôme), des inscriptions avec des séances passées pointées, des paiements, des demandes à chaque étape et des séances d'essai. Tout est fictif ; videz-les avant la mise en service.</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="demo_fill"><button class="btn primary">Remplir avec des données de démonstration</button></form></div><?php endif ?>
    <?php if ($hasData): ?><div class="panel"><h3>Repartir d'une base vide</h3>
      <p class="small" style="margin:0 0 8px">Vide les données de travail (élèves, familles, enseignants, inscriptions, forfaits, séances, paiements, demandes, groupes), par exemple après la démonstration. Les comptes, les réglages, le catalogue, les tarifs et les messages sont gardés. <b>Action définitive.</b></p>
      <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="act" value="data_reset">
        <label class="f">Tapez VIDER pour confirmer<input name="confirm" autocomplete="off" required pattern="VIDER"></label>
        <label class="f">Votre mot de passe<input type="password" name="password" autocomplete="current-password" required></label>
        <div class="wide"><button class="btn danger" data-confirm="Vider définitivement les données de l'application ?">Vider les données</button></div></form></div><?php endif ?>
    <?php if (setting('reprise_v3', '0') === '1'): ?><p class="muted small"><a href="<?= url('admin/import') ?>">Reprise depuis le classeur V3 (ancienne méthode)</a></p><?php endif ?>
    <?php return ob_get_clean();
}

