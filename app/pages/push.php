<?php
/* Notifications : enregistrer / retirer cet appareil, envoyer un test, et (sans session) la récupération par le service worker. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$act = explode('/', (string) ($_GET['p'] ?? ''))[1] ?? '';
try {
    if ($act === 'pull') {
        // appelé par le service worker quand l'appareil est réveillé ; l'adresse secrète de l'appareil sert d'identifiant
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        echo json_encode(['notifications' => push_pull((string) ($in['endpoint'] ?? ''))], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $u = user();
    if (!$u) { http_response_code(401); echo json_encode(['error' => 'Connectez-vous d\'abord.']); exit; }
    $u = require_role($u['role']);   // un code remplacé ou un compte désactivé ne peut plus enregistrer d'appareil
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Méthode non autorisée.']); exit; }
    if ($act === 'subscribe') {
        push_subscribe($u, (string) post('endpoint'), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        audit('notifications_activees', $u['role'] . ' #' . $u['id']);
        echo json_encode(['ok' => true, 'message' => 'Notifications activées sur cet appareil.']);
    } elseif ($act === 'unsubscribe') {
        push_unsubscribe((string) post('endpoint'));
        echo json_encode(['ok' => true, 'message' => 'Notifications désactivées sur cet appareil.']);
    } elseif ($act === 'installed') {   // l'application est ouverte depuis son icône
        $tb = ['famille' => 'families', 'enseignant' => 'teachers'][$u['role']] ?? null;
        if ($tb) q("UPDATE $tb SET app_installed_at = ? WHERE id = ? AND app_installed_at IS NULL", [now_utc(), (int) $u['id']]);
        echo json_encode(['ok' => true]);
    } elseif ($act === 'test') {
        $n = notify($u['role'], (int) $u['id'], 'Notifications activées ✓', 'Vous recevrez ici les rappels de cours et les nouvelles de l\'institut.', 'index.php');
        echo json_encode(['ok' => $n > 0, 'message' => $n ? "Notification de test envoyée ($n appareil" . ($n > 1 ? 's' : '') . ').' : 'Aucun appareil enregistré : activez d\'abord les notifications.']);
    } else {
        http_response_code(404); echo json_encode(['error' => 'Action inconnue.']);
    }
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['error' => $e instanceof RuntimeException ? $e->getMessage() : 'Erreur.'], JSON_UNESCAPED_UNICODE);
}
