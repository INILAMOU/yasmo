<?php
/* Manifeste de l'application installable : nom et couleurs de l'institut, icônes de l'institut (à défaut, celles de Yesmou). */
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
$tok = brand_tokens();
$icon = brand_logo_url('logo_carre');
$icons = $icon
    ? [['src' => $icon, 'sizes' => 'any', 'type' => 'image/png', 'purpose' => 'any']]
    : [['src' => 'assets/yesmou/yesmou-icone-app-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
       ['src' => 'assets/yesmou/yesmou-icone-app-512.png', 'sizes' => '512x512', 'type' => 'image/png']];
echo json_encode([
    'name' => institut(), 'short_name' => mb_substr(institut(), 0, 12), 'description' => 'Cours, séances, devoirs et paiements de ' . institut() . '.',
    'start_url' => 'index.php', 'scope' => './', 'display' => 'standalone', 'lang' => 'fr',
    'background_color' => $tok['bg'], 'theme_color' => $tok['accent'], 'icons' => $icons,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
