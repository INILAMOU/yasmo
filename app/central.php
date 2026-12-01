<?php
/* Base centrale et commandes de gestion des instituts (utilisé par bin/yesmou.php et cron.php). */

/** Tables de la base centrale (MariaDB ou SQLite pour les tests). */
function central_schema_sql(string $driver): array
{
    $pk = $driver === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $tail = $driver === 'sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    return [
        "CREATE TABLE IF NOT EXISTS instituts (id $pk, slug VARCHAR(30) NOT NULL UNIQUE, nom VARCHAR(120) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'creation',
            db_driver VARCHAR(10) NOT NULL DEFAULT 'mysql', db_host VARCHAR(190), db_name VARCHAR(255) NOT NULL, db_user VARCHAR(190), db_pass_enc TEXT, app_key_enc TEXT NOT NULL,
            plan VARCHAR(30), limites TEXT, flags TEXT, schema_version INT, created_at DATETIME NOT NULL, updated_at DATETIME)$tail",
        "CREATE TABLE IF NOT EXISTS super_audit (id $pk, at DATETIME NOT NULL, actor VARCHAR(120) NOT NULL, action VARCHAR(60) NOT NULL, slug VARCHAR(30), detail TEXT)$tail",
        "CREATE TABLE IF NOT EXISTS runs (id $pk, at DATETIME NOT NULL, kind VARCHAR(20) NOT NULL, slug VARCHAR(30), ok TINYINT NOT NULL, detail TEXT)$tail",
    ];
}
function central_install(): void
{
    $driver = central_config('db')['driver'] ?? 'mysql';
    foreach (central_schema_sql($driver) as $sql) central_db()->exec($sql);
}
function cq(string $sql, array $p = []): PDOStatement { $st = central_db()->prepare($sql); $st->execute($p); return $st; }
function central_audit(string $action, ?string $slug = null, string $detail = ''): void
{
    cq('INSERT INTO super_audit (at, actor, action, slug, detail) VALUES (?, ?, ?, ?, ?)', [gmdate('Y-m-d H:i:s'), 'ligne de commande', $action, $slug, mb_substr($detail, 0, 2000)]);
}
function central_run_log(string $kind, ?string $slug, bool $ok, string $detail = ''): void
{
    cq('INSERT INTO runs (at, kind, slug, ok, detail) VALUES (?, ?, ?, ?, ?)', [gmdate('Y-m-d H:i:s'), $kind, $slug, $ok ? 1 : 0, mb_substr($detail, 0, 2000)]);
}
function central_instituts(?string $status = null): array
{
    return $status === null ? cq('SELECT * FROM instituts ORDER BY slug')->fetchAll() : cq('SELECT * FROM instituts WHERE status = ? ORDER BY slug', [$status])->fetchAll();
}
function valid_slug(string $s): ?string
{
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,28}[a-z0-9])?$/', $s)) return "Nom d'adresse invalide : 2 à 30 caractères, lettres minuscules, chiffres et tirets, sans tiret au début ni à la fin.";
    if (strlen($s) < 2) return "Nom d'adresse trop court (2 caractères au minimum).";
    if (in_array($s, TENANT_RESERVED, true)) return "« $s » est un nom réservé : choisissez-en un autre.";
    return null;
}

/** Lance « php <script> <args> » dans un processus séparé. Un institut qui plante ne peut ainsi jamais entraîner les autres. */
function spawn_php(array $args, array $env = [], int $timeout = 900): array
{
    if (!function_exists('proc_open')) return ['code' => 127, 'out' => '', 'err' => 'proc_open est désactivé sur ce serveur.', 'timeout' => false, 'nospawn' => true];
    $proc = @proc_open(array_merge([PHP_BINARY], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), array_merge(getenv(), $env));
    if (!is_resource($proc)) return ['code' => 127, 'out' => '', 'err' => 'Le processus n\'a pas pu démarrer.', 'timeout' => false, 'nospawn' => true];
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $out = $err = ''; $t0 = time(); $timedOut = false;
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]); $err .= (string) stream_get_contents($pipes[2]);
        $st = proc_get_status($proc);
        if (!$st['running']) break;
        if (time() - $t0 > $timeout) { proc_terminate($proc); $timedOut = true; break; }
        usleep(40000);
    }
    $out .= (string) stream_get_contents($pipes[1]); $err .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    if (isset($st) && !$st['running'] && $st['exitcode'] >= 0) $code = $st['exitcode'];
    return ['code' => $timedOut ? 124 : $code, 'out' => $out, 'err' => $err, 'timeout' => $timedOut, 'nospawn' => false];
}

/** Lance une commande pour chaque institut actif (un processus chacun) et rend le compte rendu. $continuer : ne pas s'arrêter au premier échec. */
function for_each_institut(string $script, array $args, string $kind, bool $continuer, ?string $only = null): array
{
    $list = $only !== null ? array_values(array_filter(central_instituts(), fn($r) => $r['slug'] === $only)) : central_instituts('actif');
    if ($only !== null && !$list) return [['slug' => $only, 'ok' => false, 'detail' => 'Institut inconnu.', 'out' => '']];
    $report = [];
    foreach ($list as $r) {
        $res = spawn_php(array_merge([$script], $args, ['--institut=' . $r['slug']]));
        $ok = $res['code'] === 0;
        $detail = $ok ? trim($res['out']) : trim(($res['timeout'] ? 'Délai dépassé. ' : '') . ($res['err'] !== '' ? $res['err'] : $res['out']) . ($res['nospawn'] ? ' Lancez à la main : php ' . basename($script) . ' ' . implode(' ', $args) . ' --institut=' . $r['slug'] : ''));
        central_run_log($kind, $r['slug'], $ok, $detail);
        $report[] = ['slug' => $r['slug'], 'ok' => $ok, 'detail' => $detail, 'out' => $res['out']];
        if (!$ok && !$continuer) break;
    }
    return $report;
}

/** Tâche planifiée « plusieurs instituts » : chaque institut actif a sa propre exécution, une panne ne bloque pas les autres. */
function cron_orchestrate(array $argv): int
{
    $mode = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with((string) $a, '--')));
    $rep = for_each_institut(dirname(__DIR__) . '/cron.php', $mode, 'cron' . ($mode ? ':' . $mode[0] : ''), true);
    $bad = 0;
    foreach ($rep as $r) {
        echo ($r['ok'] ? 'OK     ' : 'ÉCHEC  ') . $r['slug'] . ($r['detail'] !== '' ? ' : ' . str_replace("\n", ' | ', $r['detail']) : '') . "\n";
        if (!$r['ok']) $bad++;
    }
    return $bad ? 1 : 0;
}
