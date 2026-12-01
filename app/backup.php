<?php
/* Sauvegarde complète de la base (gzip SQL), gardée 30 jours dans storage/backups. Utilisée par cron.php. */
function backup_now(): string
{
    $dir = STORAGE . '/backups';
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $file = $dir . '/yasmo-' . date('Y-m-d-His') . '.sql.gz';
    $part = $file . '.part';   // écrit sous un nom provisoire : une sauvegarde interrompue ne se fait jamais passer pour une vraie
    try {
        $gz = gzopen($part, 'wb6');
        gzwrite($gz, "-- Sauvegarde Yasmo " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        $pdo = db();
        foreach (array_keys(schema()) as $table) {
            gzwrite($gz, "\nDELETE FROM `$table`;\n");
            $st = $pdo->query("SELECT * FROM $table");
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($r));
                gzwrite($gz, "INSERT INTO `$table` (`" . implode('`,`', array_keys($r)) . '`) VALUES (' . implode(',', $vals) . ");\n");
            }
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
        rename($part, $file);
    } catch (Throwable $e) {
        if (isset($gz) && is_resource($gz)) @gzclose($gz);
        @unlink($part);
        throw $e;
    }
    foreach (glob($dir . '/yasmo-*.sql.gz') as $old) if (filemtime($old) < time() - 30 * 86400) @unlink($old);
    return $file;
}
