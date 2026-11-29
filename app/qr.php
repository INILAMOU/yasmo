<?php
/* Générateur de QR code minimal (mode octet, correction M, versions 1 à 10), sans dépendance.
   Sert à afficher le QR code de la double vérification ; renvoie un SVG. */

function qr_svg(string $text, int $size = 200): string
{
    $m = qr_matrix($text);
    $n = count($m);
    $q = 4; // marge blanche
    $d = '';
    for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) if ($m[$y][$x]) $d .= 'M' . ($x + $q) . ' ' . ($y + $q) . 'h1v1h-1z';
    $w = $n + 2 * $q;
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $w . '" width="' . $size . '" height="' . $size . '" shape-rendering="crispEdges" role="img" aria-label="QR code">'
        . '<rect width="' . $w . '" height="' . $w . '" fill="#fff"/><path d="' . $d . '" fill="#000"/></svg>';
}

function qr_matrix(string $text): array
{
    // [données par bloc (groupe 1), nb blocs groupe 1, données groupe 2, nb blocs groupe 2, codes de correction par bloc]
    static $spec = [1 => [16, 1, 0, 0, 10], [28, 1, 0, 0, 16], [44, 1, 0, 0, 26], [32, 2, 0, 0, 18], [43, 2, 0, 0, 24],
        [27, 4, 0, 0, 16], [31, 4, 0, 0, 18], [38, 2, 39, 2, 22], [36, 3, 37, 2, 22], [43, 4, 44, 1, 26]];
    static $align = [1 => [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]];
    $bytes = array_values(unpack('C*', $text) ?: []);
    $len = count($bytes);
    $ver = 0;
    foreach ($spec as $v => [$d1, $b1, $d2, $b2]) {
        $cap = $d1 * $b1 + $d2 * $b2;
        if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= 8 * $cap) { $ver = $v; break; }
    }
    if (!$ver) throw new RuntimeException('Texte trop long pour le QR code.');
    [$d1, $b1, $d2, $b2, $ec] = $spec[$ver];
    $dataCap = $d1 * $b1 + $d2 * $b2;

    // flux de bits
    $bits = [0, 1, 0, 0];
    $cb = $ver < 10 ? 8 : 16;
    for ($i = $cb - 1; $i >= 0; $i--) $bits[] = ($len >> $i) & 1;
    foreach ($bytes as $b) for ($i = 7; $i >= 0; $i--) $bits[] = ($b >> $i) & 1;
    for ($i = 0; $i < 4 && count($bits) < $dataCap * 8; $i++) $bits[] = 0;
    while (count($bits) % 8) $bits[] = 0;
    $data = [];
    foreach (array_chunk($bits, 8) as $c) $data[] = bindec(implode('', $c));
    for ($p = 0; count($data) < $dataCap; $p++) $data[] = $p % 2 ? 0x11 : 0xEC;

    // blocs + Reed-Solomon, puis entrelacement
    $blocks = [];
    $off = 0;
    foreach ([[$d1, $b1], [$d2, $b2]] as [$dn, $bn]) for ($k = 0; $k < $bn; $k++) { $blocks[] = array_slice($data, $off, $dn); $off += $dn; }
    $ecBlocks = array_map(fn($b) => qr_rs($b, $ec), $blocks);
    $final = [];
    $maxD = max($d1, $d2);
    for ($i = 0; $i < $maxD; $i++) foreach ($blocks as $b) if (isset($b[$i])) $final[] = $b[$i];
    for ($i = 0; $i < $ec; $i++) foreach ($ecBlocks as $b) $final[] = $b[$i];

    // motifs fixes
    $n = 17 + 4 * $ver;
    $m = array_fill(0, $n, array_fill(0, $n, 0));
    $fixed = array_fill(0, $n, array_fill(0, $n, false));
    $set = function ($x, $y, $v) use (&$m, &$fixed) { $m[$y][$x] = $v ? 1 : 0; $fixed[$y][$x] = true; };
    foreach ([[0, 0], [$n - 7, 0], [0, $n - 7]] as [$fx, $fy]) {
        for ($dy = -1; $dy <= 7; $dy++) for ($dx = -1; $dx <= 7; $dx++) {
            $x = $fx + $dx; $y = $fy + $dy;
            if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) continue;
            $in = $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6;
            $set($x, $y, $in && ($dx === 0 || $dx === 6 || $dy === 0 || $dy === 6 || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4)));
        }
    }
    for ($i = 8; $i < $n - 8; $i++) { $set($i, 6, $i % 2 === 0); $set(6, $i, $i % 2 === 0); }
    $ac = $align[$ver];
    foreach ($ac as $ay) foreach ($ac as $ax) {
        if (($ax === 6 && $ay === 6) || ($ax === 6 && $ay === $n - 7) || ($ax === $n - 7 && $ay === 6)) continue;
        for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $set($ax + $dx, $ay + $dy, max(abs($dx), abs($dy)) !== 1);
    }
    $set(8, $n - 8, 1); // module sombre
    // zones réservées (format, version)
    for ($i = 0; $i < 9; $i++) { if (!$fixed[8][$i]) $set($i, 8, 0); if (!$fixed[$i][8]) $set(8, $i, 0); }
    for ($i = 0; $i < 8; $i++) { $set($n - 1 - $i, 8, 0); $set(8, $n - 1 - $i, 0); }
    $set(8, $n - 8, 1);
    if ($ver >= 7) {
        $vb = qr_bch($ver, 0x1F25, 12) | ($ver << 12);
        for ($i = 0; $i < 18; $i++) { $bit = ($vb >> $i) & 1; $a = intdiv($i, 3); $b = $n - 11 + $i % 3; $set($a, $b, $bit); $set($b, $a, $bit); }
    }

    // placement des données en zigzag
    $dbits = [];
    foreach ($final as $b) for ($i = 7; $i >= 0; $i--) $dbits[] = ($b >> $i) & 1;
    $k = 0;
    $up = true;
    for ($x = $n - 1; $x > 0; $x -= 2) {
        if ($x === 6) $x--;
        for ($j = 0; $j < $n; $j++) {
            $y = $up ? $n - 1 - $j : $j;
            for ($c = 0; $c < 2; $c++) {
                $xx = $x - $c;
                if ($fixed[$y][$xx]) continue;
                $m[$y][$xx] = $dbits[$k++] ?? 0;
            }
        }
        $up = !$up;
    }

    // meilleur masque
    $best = null;
    for ($mask = 0; $mask < 8; $mask++) {
        $t = $m;
        for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) if (!$fixed[$y][$x] && qr_mask($mask, $x, $y)) $t[$y][$x] ^= 1;
        qr_format($t, $n, $mask);
        $pen = qr_penalty($t, $n);
        if ($best === null || $pen < $best[0]) $best = [$pen, $t];
    }
    return $best[1];
}

function qr_mask(int $k, int $x, int $y): bool
{
    return match ($k) {
        0 => ($x + $y) % 2 === 0, 1 => $y % 2 === 0, 2 => $x % 3 === 0, 3 => ($x + $y) % 3 === 0,
        4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0, 5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
        6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0, 7 => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
    };
}
function qr_bch(int $data, int $poly, int $bitsOut): int
{
    $deg = strlen(decbin($poly)) - 1;
    $v = $data << $deg;
    while (strlen(decbin($v)) - 1 >= $deg && $v) $v ^= $poly << (strlen(decbin($v)) - 1 - $deg);
    return $v;
}
function qr_format(array &$m, int $n, int $mask): void
{
    $d = (0b00 << 3) | $mask; // niveau de correction M = 00
    $f = (($d << 10) | qr_bch($d, 0x537, 10)) ^ 0x5412;
    $bit = fn($i) => ($f >> $i) & 1;
    for ($i = 0; $i <= 5; $i++) $m[$i][8] = $bit($i);          // (x=8, y=i)
    $m[7][8] = $bit(6);
    $m[8][8] = $bit(7);
    $m[8][7] = $bit(8);
    for ($i = 9; $i < 15; $i++) $m[8][14 - $i] = $bit($i);      // (x=14-i, y=8)
    for ($i = 0; $i < 8; $i++) $m[8][$n - 1 - $i] = $bit($i);   // (x=n-1-i, y=8)
    for ($i = 8; $i < 15; $i++) $m[$n - 15 + $i][8] = $bit($i); // (x=8, y=n-15+i)
    $m[$n - 8][8] = 1;
}
function qr_penalty(array $m, int $n): int
{
    $p = 0;
    for ($pass = 0; $pass < 2; $pass++) for ($a = 0; $a < $n; $a++) {
        $run = 1;
        for ($b = 1; $b < $n; $b++) {
            $c = $pass ? $m[$b][$a] : $m[$a][$b];
            $prev = $pass ? $m[$b - 1][$a] : $m[$a][$b - 1];
            if ($c === $prev) { $run++; if ($run === 5) $p += 3; elseif ($run > 5) $p++; } else $run = 1;
        }
        $line = '';
        for ($b = 0; $b < $n; $b++) $line .= $pass ? $m[$b][$a] : $m[$a][$b];
        $p += 40 * (substr_count($line, '10111010000') + substr_count($line, '00001011101'));
    }
    for ($y = 0; $y < $n - 1; $y++) for ($x = 0; $x < $n - 1; $x++) { $s = $m[$y][$x] + $m[$y][$x + 1] + $m[$y + 1][$x] + $m[$y + 1][$x + 1]; if ($s === 0 || $s === 4) $p += 3; }
    $dark = 0;
    foreach ($m as $r) $dark += array_sum($r);
    $p += 10 * intdiv(abs(intdiv(100 * $dark, $n * $n) - 50), 5);
    return $p;
}
function qr_rs(array $data, int $ec): array
{
    static $exp = null, $log = null;
    if ($exp === null) {
        $exp = array_fill(0, 512, 0); $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) { $exp[$i] = $x; $log[$x] = $i; $x <<= 1; if ($x & 0x100) $x ^= 0x11D; }
        for ($i = 255; $i < 512; $i++) $exp[$i] = $exp[$i - 255];
    }
    $gen = [1];
    for ($i = 0; $i < $ec; $i++) {
        $next = array_fill(0, count($gen) + 1, 0);
        foreach ($gen as $j => $g) { $next[$j] ^= $g; if ($g) $next[$j + 1] ^= $exp[$log[$g] + $i]; }
        $gen = $next;
    }
    $res = array_merge($data, array_fill(0, $ec, 0));
    for ($i = 0; $i < count($data); $i++) {
        $c = $res[$i];
        if ($c === 0) continue;
        for ($j = 0; $j < count($gen); $j++) if ($gen[$j]) $res[$i + $j] ^= $exp[$log[$gen[$j]] + $log[$c]];
    }
    return array_slice($res, count($data));
}
