<?php
/* Lecture minimale d'un classeur .xlsx (sans bibliothèque) : renvoie [nom de feuille => lignes de valeurs affichées]. */

function xlsx_read(string $path): array
{
    $z = new ZipArchive();
    if ($z->open($path) !== true) throw new RuntimeException('Fichier .xlsx illisible.');
    $xml = function (string $name) use ($z) {
        $s = $z->getFromName($name);
        if ($s === false) return null;
        return simplexml_load_string($s, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);
    };
    $shared = [];
    if ($ss = $xml('xl/sharedStrings.xml')) foreach ($ss->si as $si) {
        if (isset($si->t)) $shared[] = (string) $si->t;
        else { $t = ''; foreach ($si->r as $r) $t .= (string) $r->t; $shared[] = $t; }
    }
    // Formats de date / heure par style
    $dateStyle = [];
    if ($st = $xml('xl/styles.xml')) {
        $custom = [];
        if (isset($st->numFmts)) foreach ($st->numFmts->numFmt as $f) $custom[(int) $f['numFmtId']] = strtolower((string) $f['formatCode']);
        $i = 0;
        foreach ($st->cellXfs->xf as $xf) {
            $id = (int) $xf['numFmtId'];
            $code = $custom[$id] ?? '';
            $code = preg_replace('/"[^"]*"|\[[^\]]*\]/', '', $code);
            $isTime = in_array($id, [18, 19, 20, 21, 45, 46, 47], true) || ($code && preg_match('/h|s/', $code) && !preg_match('/[dy]/', $code));
            $isDate = in_array($id, [14, 15, 16, 17, 22], true) || ($code && preg_match('/[dy]/', $code));
            $dateStyle[$i++] = $isDate ? ($isTime || preg_match('/h/', $code) ? 'datetime' : 'date') : ($isTime ? 'time' : null);
        }
    }
    $wb = $xml('xl/workbook.xml');
    $rels = $xml('xl/_rels/workbook.xml.rels');
    $target = [];
    foreach ($rels->Relationship as $r) $target[(string) $r['Id']] = (string) $r['Target'];
    $out = [];
    foreach ($wb->sheets->sheet as $sh) {
        $rid = (string) $sh->attributes('r', true)['id'];
        $file = ltrim($target[$rid] ?? '', '/');
        if (!str_starts_with($file, 'xl/')) $file = 'xl/' . $file;
        $x = $xml($file);
        if (!$x) continue;
        $rows = [];
        foreach ($x->sheetData->row as $row) {
            $ri = (int) $row['r'] - 1;
            foreach ($row->c as $c) {
                $ci = xlsx_col((string) $c['r']);
                $t = (string) $c['t'];
                $v = isset($c->v) ? (string) $c->v : '';
                if ($t === 's') $v = $shared[(int) $v] ?? '';
                elseif ($t === 'inlineStr') $v = (string) $c->is->t;
                elseif ($t === 'b') $v = $v === '1' ? 'VRAI' : 'FAUX';
                elseif ($t === '' || $t === 'n') {
                    $kind = $dateStyle[(int) $c['s']] ?? null;
                    if ($v !== '' && $kind) $v = xlsx_date((float) $v, $kind);
                }
                $rows[$ri][$ci] = $v;
            }
        }
        $grid = [];
        if ($rows) {
            $max = max(array_keys($rows));
            for ($i = 0; $i <= $max; $i++) {
                $r = $rows[$i] ?? [];
                $line = [];
                if ($r) for ($j = 0; $j <= max(array_keys($r)); $j++) $line[] = $r[$j] ?? '';
                $grid[] = $line;
            }
        }
        $out[(string) $sh['name']] = $grid;
    }
    $z->close();
    return $out;
}
function xlsx_col(string $ref): int
{
    preg_match('/^[A-Z]+/', $ref, $m);
    $n = 0;
    foreach (str_split($m[0]) as $ch) $n = $n * 26 + (ord($ch) - 64);
    return $n - 1;
}
function xlsx_date(float $serial, string $kind): string
{
    $secs = (int) round(($serial - 25569) * 86400);
    if ($kind === 'time') { $s = (int) round(fmod($serial, 1) * 86400); return sprintf('%02d:%02d', intdiv($s, 3600) % 24, intdiv($s % 3600, 60)); }
    return gmdate($kind === 'date' ? 'd/m/Y' : 'd/m/Y H:i:s', $secs);
}
