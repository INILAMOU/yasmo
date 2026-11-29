<?php
/* Comparaison de sauvegardes (lecture seule) : retrouve les numéros WhatsApp qui ont changé ou disparu entre deux ou trois sauvegardes et l'état actuel.
   Les fichiers sont lus ligne à ligne ; rien n'est exécuté ni restauré, sauf « Remettre ce numéro » (famille, avec confirmation). */
function backup_files(): array
{
    $out = [];
    foreach (glob(STORAGE . '/backups/yasmo-*.sql.gz') ?: [] as $f) $out[] = ['file' => basename($f), 'path' => $f, 'time' => filemtime($f), 'size' => filesize($f)];
    usort($out, fn($a, $b) => $b['time'] <=> $a['time'] ?: strcmp($b['file'], $a['file']));
    return $out;
}
/** Valeurs d'une ligne « INSERT INTO `t` (`a`,`b`) VALUES (...); » (échappements MySQL et SQLite). */
function backup_parse_insert(string $line): ?array
{
    if (!preg_match('/^INSERT INTO `(\w+)` \((.*?)\) VALUES \(/s', $line, $m)) return null;
    $cols = explode('`,`', trim($m[2], '`'));
    $i = strlen($m[0]); $n = strlen($line); $vals = [];
    while ($i < $n) {
        if (substr($line, $i, 4) === 'NULL') { $vals[] = null; $i += 4; }
        elseif ($line[$i] === "'") {
            $i++; $v = '';
            while ($i < $n) {
                $c = $line[$i];
                if ($c === '\\' && $i + 1 < $n) { $d = $line[$i + 1]; $v .= ['n' => "\n", 'r' => "\r", '0' => "\0", 'Z' => "\x1a"][$d] ?? $d; $i += 2; continue; }
                if ($c === "'") { if (($line[$i + 1] ?? '') === "'") { $v .= "'"; $i += 2; continue; } $i++; break; }
                $v .= $c; $i++;
            }
            $vals[] = $v;
        } else { $j = strcspn($line, ',)', $i); $vals[] = substr($line, $i, $j); $i += $j; }
        if (($line[$i] ?? '') === ',') $i++; else break;
    }
    return count($cols) === count($vals) ? [$m[1], array_combine($cols, $vals)] : null;
}
/** Lignes des tables demandées d'une sauvegarde : [table => [id => ligne]]. */
function backup_read(string $path, array $tables): array
{
    $out = array_fill_keys($tables, []);
    $gz = @gzopen($path, 'rb');
    if (!$gz) throw new RuntimeException('Sauvegarde illisible.');
    $buf = '';
    while (($l = gzgets($gz)) !== false) {
        if ($buf === '' && !str_starts_with($l, 'INSERT INTO `')) continue;
        $buf .= $l;
        if (!str_ends_with(rtrim($buf, "\r\n"), ');')) continue;
        $line = rtrim($buf, "\r\n"); $buf = '';
        $p = preg_match('/^INSERT INTO `(\w+)`/', $line, $m) && in_array($m[1], $tables, true) ? backup_parse_insert($line) : null;
        if ($p) $out[$p[0]][(int) $p[1]['id']] = $p[1];
    }
    gzclose($gz);
    return $out;
}
function backup_current(array $tables): array
{
    $out = [];
    foreach ($tables as $t) { $out[$t] = []; foreach (rows("SELECT * FROM $t") as $r) $out[$t][(int) $r['id']] = $r; }
    return $out;
}
/** Numéros WhatsApp perdus ou modifiés : $files = noms de sauvegardes ; l'état actuel sert de dernier point. */
function phones_report(array $files): array
{
    $tables = ['families'];
    $all = [];
    $known = array_column(backup_files(), 'path', 'file');
    foreach ($files as $f) if (isset($known[$f])) $all[] = ['label' => $f, 'at' => filemtime($known[$f]), 'data' => backup_read($known[$f], $tables)];
    usort($all, fn($a, $b) => $a['at'] <=> $b['at']);
    $all[] = ['label' => 'état actuel', 'at' => time(), 'data' => backup_current($tables)];
    $names = [];
    foreach (rows('SELECT family_id, name FROM students ORDER BY id') as $s) $names[(int) $s['family_id']][] = $s['name'];
    $ids = [];
    foreach ($all as $p) foreach ($p['data']['families'] as $id => $_) $ids[$id] = true;
    $cur = end($all)['data']['families'];
    $res = [];
    foreach (array_keys($ids) as $id) {
        $hist = [];
        foreach ($all as $p) { $r = $p['data']['families'][$id] ?? null; $hist[] = ['label' => $p['label'], 'phone' => $r ? trim((string) $r['phone']) : null, 'phone2' => $r ? trim((string) ($r['phone2'] ?? '')) : null, 'present' => (bool) $r]; }
        $last = end($hist);
        $before = array_values(array_filter(array_slice($hist, 0, -1), fn($h) => $h['present'] && $h['phone'] !== ''));
        if (!$before) continue;
        $ref = end($before);
        $lost = !$last['present'] || $last['phone'] === '';
        $changed = $last['present'] && $last['phone'] !== '' && count(array_filter($before, fn($h) => $h['phone'] !== $last['phone'])) > 0;
        $lost2 = $last['present'] && count(array_filter($before, fn($h) => $h['phone2'] !== '' && $h['phone2'] !== $last['phone2'] && $h['phone2'] !== $last['phone'])) > 0;
        if (!$lost && !$changed && !$lost2) continue;
        $firstBad = null; $seen = false;
        foreach ($hist as $h) {
            if ($h['label'] === $ref['label']) { $seen = true; continue; }
            if ($seen && (!$h['present'] || $h['phone'] === '' || $h['phone'] !== $ref['phone'])) { $firstBad = $h['label']; break; }
        }
        $res[] = ['id' => $id, 'kind' => !$last['present'] ? 'fiche supprimée' : ($lost ? 'numéro vide' : ($changed ? 'numéro modifié' : 'second numéro perdu')), 'was' => $ref['phone'], 'was2' => $ref['phone2'], 'now' => $last['phone'], 'now2' => $last['phone2'],
            'students' => implode(', ', $names[$id] ?? []) ?: ($cur[$id]['parent_name'] ?? ($all[0]['data']['families'][$id]['parent_name'] ?? '')), 'since' => $firstBad, 'present' => $last['present']];
    }
    return ['points' => array_map(fn($p) => ['label' => $p['label'], 'at' => $p['at'], 'families' => count($p['data']['families'])], $all), 'lost' => $res];
}
/** Remet le numéro d'une famille (parmi ceux qu'une sauvegarde contenait) : refusé s'il appartient déjà à une autre famille. */
function phone_restore(int $fid, string $phone, string $phone2 = ''): string
{
    $f = row('SELECT * FROM families WHERE id = ?', [$fid]);
    if (!$f) throw new RuntimeException("La fiche famille n'existe plus : recréez la famille puis saisissez son numéro.");
    $phone = norm_tel($phone);
    if ($phone === '') throw new RuntimeException('Numéro vide.');
    set_family_phones($fid, $phone, $phone2 !== '' ? $phone2 : (string) ($f['phone2'] ?? ''));
    audit('numero_restaure', 'famille #' . $fid . ' : ' . $phone);
    return "Numéro remis : $phone.";
}
