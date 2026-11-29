<?php
/*
 * OUTIL PROVISOIRE (à retirer après usage) : remet à plat le planning de tous les forfaits sur la programmation, à partir du 1er novembre 2026.
 *  - chaque forfait commence le 1/11/2026 ;
 *  - dans chaque forfait, les séances (quel que soit leur statut) sont replacées dans l'ordre sur les occurrences successives des créneaux de la programmation ;
 *  - tous les encaissements prennent la date du 1/11/2026.
 * Les statuts, durées réelles et rapports ne changent pas. Les forfaits de régularisation gardent leurs séances (seule leur date de début change).
 * Une sauvegarde complète de la base est faite juste avant ; l'opération ne se lance qu'une fois.
 */
const REALIGN_DATE = '2026-11-01';

/** Ce que l'opération ferait, sans rien modifier. */
function realign_plan(): array
{
    $plan = ['packages' => 0, 'pkg_to_date' => 0, 'moves' => [], 'by_status' => [], 'regul' => [], 'no_slots' => [], 'payments' => 0, 'payments_to_date' => 0, 'closed' => []];
    foreach (rows('SELECT p.*, e.code ecode FROM packages p JOIN enrollments e ON e.id = p.enrollment_id ORDER BY p.id') as $p) {
        $plan['packages']++;
        if ($p['start_date'] !== REALIGN_DATE) $plan['pkg_to_date']++;
        if (($p['kind'] ?? '') === 'regularisation') { $plan['regul'][] = $p['code']; continue; }
        $sch = row('SELECT * FROM schedules WHERE package_id = ? ORDER BY id DESC LIMIT 1', [$p['id']]);
        $slots = $sch ? (json_decode((string) $sch['slots'], true) ?: []) : [];
        $ses = rows('SELECT id, date, start_min, status FROM sessions WHERE package_id = ? ORDER BY date, start_min, id', [$p['id']]);
        if (!$slots) { if ($ses) $plan['no_slots'][] = $p['code']; continue; }
        $by = [];
        foreach ($slots as $sl) $by[(int) $sl['jour']][] = (int) $sl['debut'];
        foreach ($by as &$hs) sort($hs);
        unset($hs);
        $occ = [];
        for ($d = REALIGN_DATE, $g = 0; count($occ) < count($ses) && $g < 4000; $d = add_days($d, 1), $g++) foreach ($by[wd($d)] ?? [] as $st) $occ[] = [$d, $st];
        foreach ($ses as $i => $x) {
            if (!isset($occ[$i])) continue;
            [$nd, $ns] = $occ[$i];
            if ($nd !== $x['date'] || $ns !== (int) $x['start_min']) {
                $plan['moves'][] = ['id' => (int) $x['id'], 'date' => $nd, 'start' => $ns];
                $plan['by_status'][$x['status']] = ($plan['by_status'][$x['status']] ?? 0) + 1;
            }
        }
    }
    $plan['payments'] = (int) val('SELECT COUNT(*) FROM payments');
    $plan['payments_to_date'] = (int) val('SELECT COUNT(*) FROM payments WHERE paid_on <> ? OR paid_on IS NULL', [REALIGN_DATE]);
    $plan['closed'] = array_column(rows('SELECT DISTINCT month FROM payroll_runs ORDER BY month'), 'month');
    return $plan;
}
function realign_done(): ?string { return setting('outil_realign', '') ?: null; }
/** Lance l'opération : sauvegarde, puis dates des séances, des forfaits et des encaissements. */
function realign_run(string $confirm): array
{
    if (realign_done()) throw new RuntimeException("Cet outil provisoire a déjà été utilisé le " . realign_done() . '.');
    if (trim($confirm) !== 'RECALCULER') throw new RuntimeException('Tapez RECALCULER (en majuscules) pour confirmer.');
    $plan = realign_plan();
    if ($plan['closed']) throw new RuntimeException('Des mois de salaires sont clôturés (' . implode(', ', array_map('month_label', $plan['closed'])) . ') : rouvrez-les dans Salaires avant de lancer cet outil.');
    require_once ROOT . '/app/backup.php';
    $backup = basename(backup_now());
    tx(function () use ($plan) {
        foreach ($plan['moves'] as $m) q('UPDATE sessions SET date = ?, start_min = ? WHERE id = ?', [$m['date'], $m['start'], $m['id']]);
        q('UPDATE packages SET start_date = ?', [REALIGN_DATE]);
        q('UPDATE payments SET paid_on = ?', [REALIGN_DATE]);
    });
    set_setting('outil_realign', date('d/m/Y à H:i'));
    audit('outil_realignement', count($plan['moves']) . ' séance(s) replacée(s), ' . $plan['packages'] . ' forfait(s) au ' . REALIGN_DATE . ', ' . $plan['payments'] . ' encaissement(s) au ' . REALIGN_DATE . " · sauvegarde $backup");
    return [count($plan['moves']) . ' séance(s) replacée(s) sur la programmation', $plan['packages'] . ' forfait(s) commencent le 1er novembre 2026', $plan['payments'] . ' encaissement(s) datés du 1er novembre 2026', "Sauvegarde faite avant : $backup"];
}
