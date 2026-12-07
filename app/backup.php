<?php
/* Sauvegarde d'un institut : la base (gzip SQL) + les fichiers (zip), avec une fiche (json) qui décrit le tout.
   Gardée 30 jours dans storage/backups. Utilisée par cron.php, et par bin/yesmou.php (sauvegarde, restauration, export, vérification).
   Une « sauvegarde » = yasmo-DATE.sql.gz (+ yasmo-DATE.json + fichiers-DATE.zip quand les fichiers ont changé depuis la précédente). */

/** Restauration refusée ou annulée AVANT toute modification : l'institut est resté tel qu'avant. */
class RestoreUnchanged extends RuntimeException {}

/** Dossiers de fichiers d'un institut, sauvegardés avec la base. */
const BACKUP_FILE_DIRS = ['justificatifs', 'supports', 'devoirs', 'branding'];
const BACKUP_KEEP_DAYS = 30;

function backup_dir(): string
{
    $dir = STORAGE . '/backups';
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    return $dir;
}

/** Suppression d'un dossier et de tout ce qu'il contient (dossiers de l'institut seulement). */
function rm_tree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) { @unlink($dir); return; }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $dir . '/' . $f;
        is_dir($p) && !is_link($p) ? rm_tree($p) : @unlink($p);
    }
    @rmdir($dir);
}

/** Fichiers de l'institut : [[chemin complet, chemin relatif]]. */
function backup_collect_files(): array
{
    $out = [];
    foreach (BACKUP_FILE_DIRS as $d) {
        $base = STORAGE . '/' . $d;
        if (!is_dir($base)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) if ($f->isFile() && !$f->isLink()) $out[] = [$f->getPathname(), $d . '/' . substr($f->getPathname(), strlen($base) + 1)];
    }
    usort($out, fn($a, $b) => strcmp($a[1], $b[1]));
    return $out;
}
function backup_fingerprint(array $files): string
{
    $h = hash_init('sha256');
    foreach ($files as [$abs, $rel]) hash_update($h, $rel . '|' . filesize($abs) . '|' . filemtime($abs) . "\n");
    return hash_final($h);
}

/** Fiches des sauvegardes, de la plus récente à la plus ancienne : [nom du fichier sql => fiche]. Sans fiche (ancienne sauvegarde) : fiche minimale. */
function backup_manifests(?string $dir = null): array
{
    $dir ??= backup_dir();
    $out = [];
    foreach (glob($dir . '/yasmo-*.sql.gz') ?: [] as $f) {
        $m = null;
        $j = preg_replace('/\.sql\.gz$/', '.json', $f);
        if (is_file($j)) $m = json_decode((string) file_get_contents($j), true);
        $out[basename($f)] = is_array($m) ? $m + ['has_manifest' => true] : ['has_manifest' => false, 'sql' => basename($f), 'at' => date('c', filemtime($f)), 'files' => null];
        $out[basename($f)]['sql_path'] = $f;
        $out[basename($f)]['mtime'] = filemtime($f);
        $out[basename($f)]['sql_bytes'] = filesize($f);
    }
    uasort($out, fn($a, $b) => $b['mtime'] <=> $a['mtime'] ?: strcmp($b['sql'], $a['sql']));
    return $out;
}

/** Sauvegarde complète de l'institut ouvert : base + fichiers. Rend la fiche. Une erreur sur la base ne laisse rien ; une erreur sur les fichiers est notée dans la fiche (files_error). */
function backup_set(string $motif = 'nuit'): array
{
    $dir = backup_dir();
    $stamp = date('Y-m-d-His');
    $file = $dir . '/yasmo-' . $stamp . '.sql.gz';
    $part = $file . '.part';   // écrit sous un nom provisoire : une sauvegarde interrompue ne se fait jamais passer pour une vraie
    $counts = [];
    $previous = backup_manifests($dir);
    try {
        $gz = gzopen($part, 'wb6');
        $driver = config('db')['driver'] ?? 'mysql';
        gzwrite($gz, "-- Sauvegarde Yesmou " . date('c') . "\n-- driver: $driver\n-- schema: " . (int) setting('schema_version', '1') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        $pdo = db();
        foreach (array_keys(schema()) as $table) {
            gzwrite($gz, "\nDELETE FROM `$table`;\n");
            $counts[$table] = 0;
            $st = $pdo->query("SELECT * FROM $table");
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($r));
                gzwrite($gz, "INSERT INTO `$table` (`" . implode('`,`', array_keys($r)) . '`) VALUES (' . implode(',', $vals) . ");\n");
                $counts[$table]++;
            }
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n-- fin de la sauvegarde\n");
        gzclose($gz);
        rename($part, $file);
    } catch (Throwable $e) {
        if (isset($gz) && is_resource($gz)) @gzclose($gz);
        @unlink($part);
        throw $e;
    }
    $m = ['sql' => basename($file), 'institut' => tenant()['slug'] ?? null, 'at' => date('c'), 'motif' => $motif, 'driver' => $driver, 'schema' => (int) setting('schema_version', '1'), 'app' => APP_VERSION,
        'sql_sha256' => hash_file('sha256', $file), 'tables' => $counts, 'files' => null, 'files_count' => 0, 'files_bytes' => 0, 'files_fingerprint' => null];
    // fichiers : une nouvelle archive seulement si quelque chose a changé depuis la précédente sauvegarde (sinon on la réutilise)
    try {
        $files = backup_collect_files();
        $m['files_count'] = count($files);
        $m['files_bytes'] = array_sum(array_map(fn($f) => filesize($f[0]), $files));
        if ($files) {
            if (!class_exists('ZipArchive')) throw new RuntimeException("l'extension zip de PHP est absente : les fichiers ne peuvent pas être sauvegardés");
            $fp = backup_fingerprint($files);
            $m['files_fingerprint'] = $fp;
            $reuse = null;
            foreach ($previous as $p) { if (($p['files_fingerprint'] ?? null) === $fp && !empty($p['files']) && is_file($dir . '/' . $p['files'])) { $reuse = $p['files']; break; } }
            if ($reuse) $m['files'] = $reuse;
            else {
                $zipName = 'fichiers-' . $stamp . '.zip';
                $zpart = $dir . '/' . $zipName . '.part';
                @unlink($zpart);
                $zip = new ZipArchive();
                if ($zip->open($zpart, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException("archive des fichiers impossible à créer");
                foreach ($files as [$abs, $rel]) $zip->addFile($abs, $rel);
                if (!$zip->close()) { @unlink($zpart); throw new RuntimeException("archive des fichiers impossible à terminer"); }
                rename($zpart, $dir . '/' . $zipName);
                $m['files'] = $zipName;
            }
        }
    } catch (Throwable $e) {
        $m['files_error'] = $e->getMessage();
    }
    file_put_contents($dir . '/yasmo-' . $stamp . '.json', json_encode($m, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    backup_prune($dir);
    $m['sql_path'] = $file;
    return $m;
}

/** Compatibilité : sauvegarde et chemin du fichier de la base. */
function backup_now(): string { return backup_set()['sql_path']; }

/** Supprime les sauvegardes de plus de 30 jours, leurs fiches, les archives de fichiers qui ne servent plus et les anciens dossiers « avant restauration ». */
function backup_prune(string $dir): void
{
    foreach (glob($dir . '/yasmo-*.sql.gz') ?: [] as $old) {
        if (filemtime($old) < time() - BACKUP_KEEP_DAYS * 86400) { @unlink($old); @unlink(preg_replace('/\.sql\.gz$/', '.json', $old)); }
    }
    foreach (glob($dir . '/yasmo-*.json') ?: [] as $j) if (!is_file(preg_replace('/\.json$/', '.sql.gz', $j))) @unlink($j);
    $used = [];
    foreach (backup_manifests($dir) as $m) if (!empty($m['files'])) $used[$m['files']] = true;
    foreach (glob($dir . '/fichiers-*.zip') ?: [] as $z) if (!isset($used[basename($z)])) @unlink($z);
    foreach (glob(STORAGE . '/avant-restauration-*', GLOB_ONLYDIR) ?: [] as $d) if (filemtime($d) < time() - BACKUP_KEEP_DAYS * 86400) rm_tree($d);
}

/** Nom de fichier d'une sauvegarde : jamais de chemin, jamais de « .. ». */
function backup_valid_name(string $n): bool { return (bool) preg_match('/^yasmo-[A-Za-z0-9._-]+\.sql\.gz$/', $n) && !str_contains($n, '..'); }

/** Lecture d'une instruction à la fois : une instruction se termine par « ; » en fin de ligne, hors guillemets (une valeur peut tenir sur plusieurs lignes). */
function backup_statements(string $path, string $driver): Generator
{
    $gz = @gzopen($path, 'rb');
    if (!$gz) throw new RuntimeException('Sauvegarde illisible.');
    $buf = ''; $in = false;
    while (($l = gzgets($gz)) !== false) {
        if ($buf === '' && !$in && (trim($l) === '' || str_starts_with($l, '--'))) { if (str_starts_with($l, '-- fin de la sauvegarde')) yield ['fin', '']; continue; }
        $buf .= $l;
        for ($i = 0, $n = strlen($l); $i < $n; $i++) {
            $c = $l[$i];
            if ($in) { if ($c === '\\' && $driver !== 'sqlite') $i++; elseif ($c === "'") $in = false; }
            elseif ($c === "'") $in = true;
        }
        if (!$in && str_ends_with(rtrim($buf, "\r\n"), ';')) { yield ['sql', rtrim($buf, "\r\n")]; $buf = ''; }
    }
    $ok = gzeof($gz);
    gzclose($gz);
    if (!$ok || $buf !== '' || $in) throw new RuntimeException('Sauvegarde incomplète ou abîmée (fin du fichier inattendue).');
}

/** Lecture seule : décrit une sauvegarde sans rien changer (contrôle d'intégrité, nombre de lignes par table). */
function backup_inspect(string $sqlPath): array
{
    $mans = backup_manifests(dirname($sqlPath));
    $man = $mans[basename($sqlPath)] ?? ['has_manifest' => false];
    $info = ['file' => basename($sqlPath), 'manifest' => $man, 'complete' => false, 'tables' => [], 'driver' => $man['driver'] ?? null, 'schema' => $man['schema'] ?? null, 'sha_ok' => null, 'error' => null];
    $info['sha_ok'] = !empty($man['sql_sha256']) ? hash_file('sha256', $sqlPath) === $man['sql_sha256'] : null;
    if ($info['sha_ok'] === false) { $info['error'] = 'somme de contrôle différente : fichier modifié ou abîmé'; return $info; }
    try {
        $head = gzopen($sqlPath, 'rb'); $h = '';
        for ($i = 0; $i < 6 && ($l = gzgets($head)) !== false; $i++) $h .= $l;
        gzclose($head);
        if (preg_match('/^-- driver: (\w+)/m', $h, $d)) $info['driver'] = $d[1];
        if (preg_match('/^-- schema: (\d+)/m', $h, $s)) $info['schema'] = (int) $s[1];
        $info['driver'] ??= config('db')['driver'] ?? 'mysql';
        $fin = false;
        foreach (backup_statements($sqlPath, (string) $info['driver']) as [$k, $sql]) {
            if ($k === 'fin') { $fin = true; continue; }
            if (preg_match('/^INSERT INTO `(\w+)`/', $sql, $m)) $info['tables'][$m[1]] = ($info['tables'][$m[1]] ?? 0) + 1;
        }
        $info['complete'] = $fin || ($man['has_manifest'] === false);   // les anciennes sauvegardes (sans fiche) n'ont pas de ligne de fin : le contrôle de fin de fichier suffit
    } catch (Throwable $e) {
        $info['error'] = $e->getMessage();
    }
    return $info;
}

/** Vérifie l'archive de fichiers d'une sauvegarde : lisible, noms sûrs, dossiers connus seulement. Rend le nombre de fichiers. */
function backup_check_zip(string $zipPath): int
{
    if (!class_exists('ZipArchive')) throw new RuntimeException("l'extension zip de PHP est absente");
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) throw new RuntimeException('archive des fichiers illisible ou abîmée');
    $n = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (str_ends_with($name, '/')) continue;
        $top = explode('/', $name)[0];
        if (str_starts_with($name, '/') || str_contains($name, '..') || str_contains($name, "\0") || !in_array($top, BACKUP_FILE_DIRS, true)) { $zip->close(); throw new RuntimeException("archive refusée : nom de fichier inattendu ($name)"); }
        $n++;
    }
    $zip->close();
    return $n;
}

/** Contrôles avant restauration (lecture seule) : sauvegarde saine, de CET institut, de la bonne base, pas plus récente que l'application. Rend [fiche d'inspection, archive de fichiers ou null]. */
function backup_restore_check(string $sqlPath, bool $withFiles = true): array
{
    $info = backup_inspect($sqlPath);
    if ($info['error'] || !$info['complete']) throw new RestoreUnchanged('Sauvegarde refusée : ' . ($info['error'] ?: 'fichier incomplet'));
    if ($info['schema'] !== null && $info['schema'] > SCHEMA_VERSION) throw new RestoreUnchanged("Sauvegarde refusée : elle vient d'une version plus récente de l'application (schéma {$info['schema']} ; ce code va jusqu'au schéma " . SCHEMA_VERSION . ').');
    $man0 = $info['manifest'];
    if (!empty($man0['institut']) && tenant() && $man0['institut'] !== tenant()['slug']) throw new RestoreUnchanged("Sauvegarde refusée : elle appartient à un autre institut ({$man0['institut']}).");
    $driver = config('db')['driver'] ?? 'mysql';
    if ($info['driver'] !== $driver) throw new RestoreUnchanged("Sauvegarde refusée : elle vient d'une base « {$info['driver']} », cet institut utilise « $driver ».");
    $zipPath = null;
    if ($withFiles && !empty($man0['files'])) {
        $zipPath = dirname($sqlPath) . '/' . $man0['files'];
        if (!is_file($zipPath)) throw new RestoreUnchanged("Sauvegarde refusée : l'archive des fichiers {$man0['files']} est introuvable (utilisez --sans-fichiers pour ne restaurer que la base).");
        try { backup_check_zip($zipPath); } catch (Throwable $e) { throw new RestoreUnchanged('Sauvegarde refusée : ' . $e->getMessage()); }
    }
    return [$info, $zipPath];
}

/** Restaure l'institut ouvert depuis une sauvegarde. Toujours précédée d'une sauvegarde de l'état actuel ; la base est remplacée en une seule fois (tout ou rien). */
function backup_restore(string $sqlPath, bool $withFiles = true): array
{
    [$info, $zipPath] = backup_restore_check($sqlPath, $withFiles);
    $driver = config('db')['driver'] ?? 'mysql';
    $safety = backup_set('avant-restauration');       // filet : on pourra toujours revenir à l'état d'avant
    $pdo = db();
    $mysql = $driver !== 'sqlite';
    if ($mysql) $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->beginTransaction();
    try {
        if (!$mysql) $pdo->exec('PRAGMA defer_foreign_keys = ON');
        foreach (array_keys(schema()) as $t) $pdo->exec("DELETE FROM `$t`");     // aussi les tables que la sauvegarde ne connaît pas encore
        $rows = 0;
        foreach (backup_statements($sqlPath, $driver) as [$k, $sql]) {
            if ($k !== 'sql') continue;
            if (str_starts_with($sql, 'SET ') && !$mysql) continue;
            $pdo->exec($sql);
            if (str_starts_with($sql, 'INSERT')) $rows++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($mysql) $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        throw new RestoreUnchanged("Restauration annulée, l'institut est resté tel qu'avant : " . $e->getMessage());
    }
    if ($mysql) $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    unset($GLOBALS['__settings']);
    $kept = null; $nfiles = null;
    if ($zipPath) {
        try { [$nfiles, $kept] = backup_restore_files($zipPath); }
        catch (Throwable $e) { throw new RuntimeException("La base est restaurée mais pas les fichiers : " . $e->getMessage() . ' (la sauvegarde ' . $safety['sql'] . ' garde l\'état d\'avant).'); }
    }
    return ['rows' => $rows, 'files' => $nfiles, 'kept_dir' => $kept, 'safety' => $safety['sql'], 'schema' => $info['schema']];
}

/** Remplace les dossiers de fichiers par ceux de l'archive ; les anciens sont gardés (avant-restauration-DATE) 30 jours. */
function backup_restore_files(string $zipPath): array
{
    $stamp = date('Y-m-d-His');
    $tmp = STORAGE . '/restauration-' . $stamp;
    rm_tree($tmp); mkdir($tmp, 0750, true);
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) throw new RuntimeException('archive illisible');
    $ok = $zip->extractTo($tmp);
    $n = $zip->numFiles;
    $zip->close();
    if (!$ok) { rm_tree($tmp); throw new RuntimeException("extraction impossible"); }
    $old = STORAGE . '/avant-restauration-' . $stamp;
    mkdir($old, 0750, true);
    foreach (BACKUP_FILE_DIRS as $d) {
        if (is_dir(STORAGE . "/$d")) rename(STORAGE . "/$d", "$old/$d");
        if (is_dir("$tmp/$d")) rename("$tmp/$d", STORAGE . "/$d");
        elseif ($d === 'justificatifs') mkdir(STORAGE . '/justificatifs', 0750, true);
    }
    rm_tree($tmp);
    return [$n, basename($old)];
}

/** Export complet de l'institut ouvert (données et fichiers) dans un seul zip, pour le remettre à son directeur ou le conserver. */
function backup_export(string $destZip): array
{
    if (!class_exists('ZipArchive')) throw new RuntimeException("l'extension zip de PHP est absente");
    $m = backup_set('export');
    if (!empty($m['files_error'])) throw new RuntimeException('export impossible : ' . $m['files_error']);
    $files = backup_collect_files();
    @unlink($destZip);
    $part = $destZip . '.part';
    @unlink($part);
    $zip = new ZipArchive();
    if ($zip->open($part, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('export impossible à créer');
    $zip->addFile($m['sql_path'], 'base-de-donnees.sql.gz');
    foreach ($files as [$abs, $rel]) $zip->addFile($abs, 'fichiers/' . $rel);
    $zip->addFromString('LISEZMOI.txt', "Export de l'institut « " . (tenant()['nom'] ?? setting('nom_institut', '')) . " » — " . date('c') . "\n\n"
        . "base-de-donnees.sql.gz : toutes les données (comptes, familles, élèves, cours, paiements…), au format SQL compressé.\n"
        . "fichiers/ : justificatifs, supports de cours, devoirs, images de l'institut.\n\n"
        . "Ce dossier contient des données personnelles : à remettre uniquement à la direction de l'institut, puis à supprimer.\n"
        . "Certains champs sont chiffrés avec la clé propre à l'institut (codes d'accès joints aux confirmations, par exemple) : ils ne sont lisibles que dans Yesmou.\n");
    $zip->addFromString('fiche.json', json_encode(['institut' => tenant()['slug'] ?? null, 'date' => date('c'), 'schema' => $m['schema'], 'tables' => $m['tables'], 'fichiers' => count($files)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    if (!$zip->close()) { @unlink($part); throw new RuntimeException("export impossible à terminer"); }
    rename($part, $destZip);
    @chmod($destZip, 0600);
    return ['path' => $destZip, 'bytes' => filesize($destZip), 'sha256' => hash_file('sha256', $destZip), 'tables' => $m['tables'], 'files' => count($files)];
}
