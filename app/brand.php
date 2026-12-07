<?php
/* Identité visuelle de l'institut : logo, icône, couleurs et polices réglés dans Paramètres → Identité.
   Les couleurs de l'interface (variables CSS de app.css) sont calculées à partir de 4 couleurs de base. */

const BRAND_DIR = 'branding';                  // sous STORAGE
const BRAND_MAX_BYTES = 1048576;               // 1 Mo par image
const BRAND_MIMES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

/** Couleurs de départ d'une nouvelle installation : charte Yesmou (vert profond, émeraude, crème). Modifiables dans Paramètres → Identité. */
const BRAND_DEFAUT = ['couleur_principale' => '#0F4C45', 'couleur_secondaire' => '#1FA37A', 'couleur_texte' => '#0F4C45', 'couleur_fond' => '#FAF8F3', 'couleur_accent' => '#E2B04A', 'couleur_accent_fond' => '#FBF1DC',
    'police_titres' => 'Poppins', 'police_texte' => 'Inter'];

/** Polices proposées (Google Fonts) : nom → [graisses à charger, famille de secours]. */
const POLICES = [
    'Poppins' => ['600;700', 'sans-serif'], 'Montserrat' => ['600;700', 'sans-serif'], 'Inter' => ['400;500;600;700;800', 'sans-serif'],
    'Mulish' => ['400;500;600;700;800', 'sans-serif'], 'Nunito' => ['400;600;700;800', 'sans-serif'], 'Open Sans' => ['400;600;700;800', 'sans-serif'],
    'Lato' => ['400;700;900', 'sans-serif'], 'Raleway' => ['500;600;700', 'sans-serif'], 'Cairo' => ['400;600;700;800', 'sans-serif'],
    'Tajawal' => ['400;500;700;800', 'sans-serif'], 'Playfair Display' => ['600;700', 'serif'], 'Lora' => ['500;600;700', 'serif'],
    'Merriweather' => ['400;700;900', 'serif'], 'Amiri' => ['400;700', 'serif'],
];
/** Valeurs exactes de la charte Yesmou : utilisées telles quelles tant que l'institut garde les 4 couleurs de départ. */
const BRAND_CHARTE = ['brun-2' => '#147A5A', 'sable-clair' => '#E3F2EC', 'line' => '#E4DFD3', 'soft' => '#F4F1E8', 'muted' => '#58665F', 'focus' => '#178A66', 'accent-ink' => '#FAF8F3'];
/** Variables CSS calculées (et qu'on peut fixer une à une dans « couleurs_avancees »). */
const BRAND_VARS = ['brun', 'brun-2', 'sable', 'sable-clair', 'bg', 'surface', 'ink', 'muted', 'line', 'soft', 'accent', 'accent-ink', 'focus', 'henne', 'henne-bg', 'henne-ink'];

/* ---------- couleurs ---------- */
function hex_ok(?string $h): bool { return (bool) preg_match('/^#[0-9a-f]{6}$/i', (string) $h); }
function hex_rgb(string $h): array { return [hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2))]; }
function rgb_hex(array $c): string { return sprintf('#%02X%02X%02X', ...array_map(fn($v) => max(0, min(255, (int) round($v))), $c)); }
/** Mélange de $a vers $b : $t = 0 → $a, 1 → $b. */
function mix(string $a, string $b, float $t): string
{
    [$a, $b] = [hex_rgb($a), hex_rgb($b)];
    return rgb_hex([$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t, $a[2] + ($b[2] - $a[2]) * $t]);
}
function luminance(string $h): float
{
    $f = fn($c) => ($c /= 255) <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    [$r, $g, $b] = hex_rgb($h);
    return 0.2126 * $f($r) + 0.7152 * $f($g) + 0.0722 * $f($b);
}
function contrast(string $a, string $b): float
{
    [$x, $y] = [luminance($a), luminance($b)];
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}
/** Assombrit (ou éclaircit) $c vers $toward jusqu'à atteindre le contraste voulu sur $ground. */
function ensure_contrast(string $c, string $ground, float $min, string $toward): string
{
    if (contrast($c, $ground) >= $min) return $c;
    for ($t = 0.05; $t <= 1.0001; $t += 0.05) { $c2 = mix($c, $toward, $t); if (contrast($c2, $ground) >= $min) return $c2; }
    return $toward;
}

function brand_setting(string $k): string
{
    $v = (string) setting($k, '');
    if (str_starts_with($k, 'couleur_')) return hex_ok($v) ? strtoupper($v) : BRAND_DEFAUT[$k];
    if (str_starts_with($k, 'police_')) return isset(POLICES[$v]) ? $v : BRAND_DEFAUT[$k];
    return $v;
}
/** Valeurs des variables CSS de l'interface, à partir des 4 couleurs de base (+ réglages fins éventuels). */
function brand_tokens(?array $base = null): array
{
    $b = $base ?? ['p' => brand_setting('couleur_principale'), 's' => brand_setting('couleur_secondaire'), 't' => brand_setting('couleur_texte'), 'f' => brand_setting('couleur_fond'),
        'a' => brand_setting('couleur_accent'), 'af' => brand_setting('couleur_accent_fond')];
    $white = '#FFFFFF';
    $accent = ensure_contrast($b['p'], $white, 4.5, $b['t']);           // liens et boutons lisibles sur blanc
    $tok = [
        'brun' => $b['t'], 'brun-2' => mix($accent, $b['t'], 0.45), 'sable' => $b['s'], 'sable-clair' => mix($b['s'], $white, 0.78),
        'bg' => $b['f'], 'surface' => $white, 'ink' => ensure_contrast($b['t'], $b['f'], 7, '#000000'),
        'muted' => ensure_contrast(mix($b['t'], $accent, 0.5), $white, 4.5, $b['t']), 'line' => mix($b['s'], $white, 0.75), 'soft' => mix($b['f'], $white, 0.5),
        'accent' => $accent, 'accent-ink' => contrast($accent, $white) >= 4.5 ? $white : '#111111', 'focus' => $b['s'],
        'henne' => $b['a'] ?? BRAND_DEFAUT['couleur_accent'], 'henne-bg' => $b['af'] ?? BRAND_DEFAUT['couleur_accent_fond'],
    ];
    $tok['henne-ink'] = contrast($tok['henne'], $b['t']) >= 4.5 ? $b['t'] : (contrast($tok['henne'], '#000000') >= 4.5 ? '#000000' : '#FFFFFF');   // texte posé sur la couleur d'accent
    if (strtoupper($b['p'] . $b['s'] . $b['t'] . $b['f']) === strtoupper(BRAND_DEFAUT['couleur_principale'] . BRAND_DEFAUT['couleur_secondaire'] . BRAND_DEFAUT['couleur_texte'] . BRAND_DEFAUT['couleur_fond'])) $tok = BRAND_CHARTE + $tok;
    if ($base === null) {
        $adv = json_decode((string) setting('couleurs_avancees', ''), true);
        if (is_array($adv)) foreach ($adv as $k => $v) if (in_array($k, BRAND_VARS, true) && hex_ok($v)) $tok[$k] = strtoupper($v);
    }
    return $tok;
}
function font_stack(string $name): string { return '"' . $name . '",' . (POLICES[$name][1] === 'serif' ? 'Georgia,serif' : 'system-ui,-apple-system,"Segoe UI",sans-serif'); }
function brand_fonts_url(array $names): string
{
    $fam = [];
    foreach (array_unique([...$names, 'Amiri']) as $n) if (isset(POLICES[$n])) $fam[] = 'family=' . str_replace(' ', '+', $n) . ':wght@' . POLICES[$n][0];
    return 'https://fonts.googleapis.com/css2?' . implode('&', $fam) . '&display=swap';
}

/* ---------- logo et icône ---------- */
/** URL publique du logo ('logo') ou de l'icône carrée ('logo_carre'), ou null s'il n'y en a pas. */
function brand_logo_url(string $kind = 'logo'): ?string
{
    $f = (string) setting($kind, '');
    if ($f === '' || !is_file(STORAGE . '/' . BRAND_DIR . '/' . $f)) return null;
    return 'index.php?p=marque&f=' . ($kind === 'logo_carre' ? 'icone' : 'logo') . '&v=' . substr(md5($f), 0, 8);
}
/** Balise <img> du logo ; sans logo réglé : rien (le nom de l'institut s'affiche à côté). */
function brand_logo_img(string $kind = 'logo', string $class = '', ?string $alt = null): string
{
    $u = brand_logo_url($kind) ?? ($kind === 'logo' ? brand_logo_url('logo_carre') : brand_logo_url('logo'));
    return $u ? '<img' . ($class ? ' class="' . e($class) . '"' : '') . ' src="' . e($u) . '" alt="' . e($alt ?? institut()) . '">' : '';
}
/** Sert le logo ou l'icône (public : l'image apparaît aussi sur le formulaire d'inscription et la page de connexion). */
function brand_serve(string $which): never
{
    $f = (string) setting($which === 'icone' ? 'logo_carre' : 'logo', '');
    $full = $f !== '' ? realpath(STORAGE . '/' . BRAND_DIR . '/' . $f) : false;
    $base = realpath(STORAGE . '/' . BRAND_DIR);
    if (!$full || !$base || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) { http_response_code(404); exit; }
    $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
    header('Content-Type: ' . (array_search($ext, BRAND_MIMES, true) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($full));
    header('Cache-Control: public, max-age=2592000, immutable');
    header("Content-Security-Policy: default-src 'none'");
    readfile($full);
    exit;
}
/** Enregistre une image envoyée ($_FILES[$field]) comme logo ou icône ; renvoie le nouveau nom de fichier. */
function brand_store_upload(string $field, string $kind): ?string
{
    $u = $_FILES[$field] ?? null;
    if (!$u || ($u['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($u['error'] !== UPLOAD_ERR_OK) throw new RuntimeException("L'image n'a pas pu être envoyée (code {$u['error']}).");
    if ($u['size'] > BRAND_MAX_BYTES) throw new RuntimeException('Image trop lourde : 1 Mo au maximum.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($u['tmp_name']);
    if (!isset(BRAND_MIMES[$mime])) throw new RuntimeException('Format refusé : envoyez une image PNG, JPG ou WebP.');
    if (!@getimagesize($u['tmp_name'])) throw new RuntimeException("Ce fichier n'est pas une image lisible.");
    return brand_store_file($u['tmp_name'], $kind, BRAND_MIMES[$mime], true);
}
function brand_store_file(string $src, string $kind, string $ext, bool $uploaded = false): string
{
    $dir = STORAGE . '/' . BRAND_DIR;
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $name = $kind . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    $ok = $uploaded ? move_uploaded_file($src, "$dir/$name") : copy($src, "$dir/$name");
    if (!$ok) throw new RuntimeException("L'image n'a pas pu être enregistrée (dossier storage/branding).");
    $old = (string) setting($kind, '');
    set_setting($kind, $name);
    if ($old !== '' && $old !== $name) @unlink("$dir/$old");
    return $name;
}
function brand_remove(string $kind): void
{
    $old = (string) setting($kind, '');
    set_setting($kind, '');
    if ($old !== '') @unlink(STORAGE . '/' . BRAND_DIR . '/' . basename($old));
}

/* ---------- en-tête HTML commun ---------- */
/** Favicon, polices, variables CSS de l'institut et format des montants pour les scripts. À placer dans <head>. */
function brand_head(): string
{
    $tok = brand_tokens();
    $css = '';
    foreach ($tok as $k => $v) $css .= "--$k:$v;";
    $t = brand_setting('police_titres'); $x = brand_setting('police_texte');
    $css .= '--f-display:' . font_stack($t) . ';--f-body:' . font_stack($x) . ';';
    $icon = brand_logo_url('logo_carre') ?? brand_logo_url('logo');
    return ($icon ? '<link rel="icon" href="' . e($icon) . '">' : '<link rel="icon" href="assets/yesmou/yesmou-icone-app-32.png">') . "\n"
        . '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
        . '<link rel="stylesheet" href="' . e(brand_fonts_url([$t, $x])) . '">' . "\n"
        . '<style>:root{' . $css . '}</style>' . "\n"
        . '<meta name="vi-money" content="' . e(money_js()) . '">';
}
