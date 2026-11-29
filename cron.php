<?php
/* Tâche quotidienne (cPanel → Tâches cron, une fois par nuit) :
   php /home/VOTRE_COMPTE/elanis/cron.php
   - sauvegarde complète de la base (gardée 30 jours, hors du dossier public)
   - nettoyage des tentatives de connexion
   Rappels de cours sur les téléphones (cPanel → Tâches cron, toutes les 5 minutes) :
   php /home/VOTRE_COMPTE/elanis/cron.php rappels */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Réservé aux tâches planifiées.'); }
require __DIR__ . '/app/bootstrap.php';
if (!installed()) exit("Application non installée.\n");

// « php cron.php rappels » (toutes les 5 minutes) : rappels de cours sur les téléphones, puis on s'arrête.
if (($argv[1] ?? '') === 'rappels') {
    $n = send_reminders();
    if ($n) echo date('Y-m-d H:i') . " : $n rappel(s) envoyé(s)\n";
    exit;
}

require_once APP . '/backup.php';

$f = backup_now();
q('DELETE FROM login_attempts WHERE at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
push_cleanup();
q('UPDATE requests SET access_enc = NULL WHERE access_enc IS NOT NULL AND access_at < ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);   // codes joints aux confirmations : 30 jours au plus
$nr = auto_renew_notifications();
$nt = tickets_autoclose(); if ($nt) echo "Tickets résolus fermés automatiquement : $nt\n";
if ($nr) echo "Relances de renouvellement envoyées sur les téléphones : $nr\n";
echo 'Sauvegarde : ' . basename($f) . ' (' . round(filesize($f) / 1024) . " Ko)\n";
