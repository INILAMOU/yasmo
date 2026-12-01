<?php
declare(strict_types=1);

$root = is_file(__DIR__ . '/../app/bootstrap.php') ? dirname(__DIR__) : __DIR__;
require $root . '/app/bootstrap.php';

if (!installed()) { header('Location: install.php'); exit; }

set_exception_handler(function (Throwable $e) {
    @file_put_contents(STORAGE . '/logs/erreurs.log', '[' . date('c') . '] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n", FILE_APPEND);
    http_response_code(500);
    echo config('debug') ? '<pre>' . e((string) $e) . '</pre>' : 'Une erreur est survenue. Elle a été enregistrée ; réessayez ou contactez l\'administration.';
});

if (tenant_mode() === 'multi') schema_gate(); else migrate();   // plusieurs instituts : la mise à jour se fait par « php bin/yesmou.php migrer »
$p = (string) ($_GET['p'] ?? '');
// Logo et icône de l'institut : publics, sans session (ils s'affichent aussi sur la connexion et le formulaire).
if ($p === 'manifest') { require APP . '/pages/manifest.php'; exit; }
if ($p === 'marque') brand_serve((string) ($_GET['f'] ?? 'logo'));
// Mot choisi pour les enseignants (Paramètres → Listes), appliqué au texte des pages.
ob_start('vocab_buffer');
if ($p === 'inscription' || $p === 'candidature') {
    // Le formulaire d'inscription peut s'afficher dans une page du site de l'institut (réglage « Site web »), et nulle part ailleurs.
    $site = preg_replace('#^(https://[^/\s]+).*$#', '$1', (string) setting('site_web', ''));
    $anc = ["'self'"];
    if (preg_match('#^https://([a-z0-9.-]+)$#i', $site, $m)) { $anc[] = $site; $anc[] = str_starts_with($m[1], 'www.') ? 'https://' . substr($m[1], 4) : 'https://www.' . $m[1]; }
    header("Content-Security-Policy: frame-ancestors " . implode(' ', $anc) . "; script-src 'self'; object-src 'none'; base-uri 'self'");
} else {
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: script-src 'self'; object-src 'none'; base-uri 'self'");   // aucun script écrit dans une page ne s'exécute : un texte piégé resterait inoffensif
}
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') header('Strict-Transport-Security: max-age=15552000');   // 6 mois : le navigateur n'ouvre plus le site en http
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// Le service worker récupère les notifications de son appareil sans session.
if ($p === 'push/pull') { require APP . '/pages/push.php'; exit; }

start_session();
// Le formulaire d'inscription vérifie lui-même son jeton, pour ne pas perdre les réponses si la page a expiré.
// Envoi trop lourd : PHP vide alors $_POST et $_FILES, et la page « expirait » sans explication (photo de téléphone de plusieurs Mo).
$postMax = (function (string $v): int { $n = (int) $v; return match (strtoupper(substr(trim($v), -1))) { 'G' => $n << 30, 'M' => $n << 20, 'K' => $n << 10, default => $n }; })((string) ini_get('post_max_size'));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && !$_FILES && $postMax > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $postMax && str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data')) {
    audit('envoi_trop_lourd', $p . ' · ' . round(((int) $_SERVER['CONTENT_LENGTH']) / 1048576, 1) . ' Mo');
    http_response_code(413);
    exit('Le fichier est trop lourd (' . round(((int) $_SERVER['CONTENT_LENGTH']) / 1048576, 1) . ' Mo). Revenez en arrière, choisissez une photo plus légère ou une capture d\'écran, puis réessayez.');
}
// La page de paiement est protégée par son lien personnel (jeton secret) : pas de jeton de session, qui se perdait quand la famille quittait la page pour payer.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $p !== 'inscription' && $p !== 'candidature' && $p !== 'paiement') check_csrf();

[$area] = explode('/', $p . '/');
switch ($area) {
    case 'login': case 'logout': require APP . '/pages/login.php'; break;
    case 'inscription': require APP . '/pages/inscription.php'; break;
    case 'candidature': require APP . '/pages/candidature.php'; break;
    case 'paiement': require APP . '/pages/paiement.php'; break;
    case 'admin': require APP . '/pages/admin.php'; break;
    case 'prof': require APP . '/pages/prof.php'; break;
    case 'famille': require APP . '/pages/famille.php'; break;
    case 'fichier': require APP . '/pages/fichier.php'; break;
    case 'push': require APP . '/pages/push.php'; break;
    default:
        $r = role();
        redirect(url($r === 'admin' ? 'admin' : ($r === 'enseignant' ? 'prof' : ($r === 'famille' ? 'famille' : 'login'))));
}
