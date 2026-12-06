<?php
/* Plusieurs instituts, une base de données par institut.
   Principe : l'institut est choisi une seule fois, tout au début de la demande (selon l'adresse du site, ou selon
   --institut=nom en ligne de commande). Ensuite le reste de l'application travaille comme avant, avec UNE base et UN dossier.
   Ce fichier est chargé avant tout le reste : il ne dépend d'aucune autre fonction de l'application.

   Deux modes :
   - « single »  : une installation = un institut (config.php), comme avant. Les tests existants tournent dans ce mode ;
   - « multi »   : central.php existe ; la base centrale dit quels instituts existent et où sont leurs données. */

const TENANT_RESERVED = ['www', 'console', 'app', 'api', 'admin', 'mail', 'smtp', 'ftp', 'cpanel', 'webmail', 'ns1', 'ns2', 'test', 'demo',
    'static', 'assets', 'cdn', 'status', 'support', 'aide', 'help', 'blog', 'site', 'yesmou', 'yasmo', 'central', 'root', 'staging'];

/** Configuration centrale (central.php, ou le fichier désigné par YESMOU_CENTRAL). null si elle n'existe pas. */
function central_config(?string $key = null)
{
    static $cfg = false;
    if ($cfg === false) {
        $file = getenv('YESMOU_CENTRAL') ?: dirname(__DIR__) . '/central.php';
        $cfg = is_file($file) ? require $file : null;
    }
    if ($key === null) return $cfg;
    return $cfg[$key] ?? null;
}

/** « multi » si central.php existe, sauf si une configuration d'institut unique est imposée (YASMO_CONFIG : tests, installation simple). */
function tenant_mode(): string
{
    return central_config() !== null && !getenv('YASMO_CONFIG') ? 'multi' : 'single';
}

/** Institut ouvert dans cette exécution (null : aucun, ou mode « single »). */
function tenant(): ?array { return $GLOBALS['__tenant'] ?? null; }

/** Dossier de fichiers de l'institut ; en mode « multi » sans institut (commandes centrales), un dossier central. null en mode « single ». */
function tenant_storage(): ?string
{
    if (tenant_mode() !== 'multi') return null;
    if (isset($GLOBALS['__tenant_storage'])) return $GLOBALS['__tenant_storage'];
    $dir = tenant_storage_root() . '/central';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return $dir;
}
function tenant_storage_root(): string { return rtrim((string) (central_config('storage_root') ?: dirname(__DIR__) . '/storage'), '/'); }

/* ---------- sceau : chiffrement avec une clé donnée (format identique à crypto.php) ----------
   Format « o1: » (AES-256-GCM, openssl) par défaut : openssl est présent partout, y compris dans le PHP du site web des hébergements mutualisés,
   où l'extension sodium peut manquer alors qu'elle existe en ligne de commande. Le format « s1: » (sodium) reste lisible là où sodium existe. */
function seal(string $plain, string $key): string
{
    if (function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
        $iv = random_bytes(12); $tag = '';
        $c = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($c !== false) return 'o1:' . base64_encode($iv . $tag . $c);
    }
    if (function_exists('sodium_crypto_secretbox')) {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 's1:' . base64_encode($n . sodium_crypto_secretbox($plain, $n, $key));
    }
    throw new RuntimeException("Aucune extension de chiffrement (openssl ou sodium) n'est disponible dans ce PHP.");
}
function unseal(?string $enc, string $key): string
{
    if (!$enc) return '';
    $raw = base64_decode(substr($enc, 3), true);
    if ($raw === false) return '';
    if (str_starts_with($enc, 's1:') && function_exists('sodium_crypto_secretbox_open')) {
        $out = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        return $out === false ? '' : $out;
    }
    if (str_starts_with($enc, 'o1:')) return (string) openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return '';
}
/** Vrai si la valeur est au format sodium alors que sodium manque dans ce PHP (illisible ici, lisible ailleurs). */
function seal_needs_sodium(?string $enc): bool { return is_string($enc) && str_starts_with($enc, 's1:') && !function_exists('sodium_crypto_secretbox_open'); }
/** Clé maître : protège les mots de passe de bases et les clés des instituts dans la base centrale. Elle vit dans central.php, nulle part ailleurs. */
function central_master_key(): string
{
    $hex = (string) central_config('master_key');
    if (!preg_match('/^[0-9a-f]{64}$/i', $hex)) throw new RuntimeException('central.php : « master_key » doit être une clé de 64 caractères hexadécimaux (php bin/yesmou.php central:cle).');
    return hex2bin($hex);
}

/* ---------- base centrale ---------- */
function central_db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = central_config('db');
    if (!is_array($c)) throw new RuntimeException('central.php : réglage « db » manquant.');
    if (($c['driver'] ?? 'mysql') === 'sqlite') {
        $pdo = new PDO('sqlite:' . $c['path']);
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $pdo = new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $c['host'] ?? 'localhost', $c['name']), $c['user'], $c['password'] ?? '', [PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00'"]);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}
function tenant_row(string $slug): ?array
{
    $st = central_db()->prepare('SELECT * FROM instituts WHERE slug = ?');
    $st->execute([$slug]);
    $r = $st->fetch();
    return $r ?: null;
}

/* ---------- adresse → institut ---------- */
/** @return array{0:string,1:?string} [type, nom de l'institut] ; type : institut | console | site | inconnu */
function tenant_from_host(string $host): array
{
    $domain = strtolower((string) central_config('domain'));
    $host = strtolower(preg_replace('/:\d+$/', '', trim($host)));
    if ($domain === '' || $host === '') return ['inconnu', null];
    if ($host === $domain || $host === 'www.' . $domain) return ['site', null];
    if ($host === 'console.' . $domain) return ['console', null];
    if (str_ends_with($host, '.' . $domain)) {
        $label = substr($host, 0, -strlen('.' . $domain));
        // un seul niveau (nom.domaine), lettres, chiffres et tirets ; les noms réservés ne sont jamais des instituts
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,28}[a-z0-9])?$/', $label) && !in_array($label, TENANT_RESERVED, true)) return ['institut', $label];
    }
    return ['inconnu', null];
}

/** Page neutre : elle ne révèle rien sur les instituts existants. */
function tenant_refuse(int $code): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if ($code === 503) header('Retry-After: 3600');
    echo $code === 503
        ? '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Service indisponible</title><p>Ce service est momentanément indisponible.</p>'
        : '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Page introuvable</title><p>Page introuvable.</p>';
    exit;
}

/** Appelé une seule fois, au tout début de bootstrap.php, avant la définition de STORAGE. */
function tenant_early_boot(): void
{
    if (tenant_mode() !== 'multi') return;
    $cli = PHP_SAPI === 'cli';
    if ($cli) {
        $slug = getenv('YESMOU_INSTITUT') ?: null;
        foreach ($_SERVER['argv'] ?? [] as $a) if (str_starts_with((string) $a, '--institut=')) $slug = substr((string) $a, 11);
        if ($slug === null || $slug === '') return;          // commande centrale : aucun institut ouvert
    } else {
        [$kind, $slug] = tenant_from_host((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($kind !== 'institut') tenant_refuse(404);       // site, console (autre livraison) ou adresse inconnue
    }
    try {
        $row = tenant_row((string) $slug);
    } catch (Throwable $e) {
        error_log('[yesmou] base centrale inaccessible : ' . $e->getMessage());
        if ($cli) { fwrite(STDERR, 'Base centrale inaccessible : ' . $e->getMessage() . "\n"); exit(2); }
        tenant_refuse(503);
    }
    if (!$row || in_array($row['status'], ['supprime', 'purge'], true)) {
        if ($cli) { fwrite(STDERR, "Institut inconnu : $slug\n"); exit(2); }
        tenant_refuse(404);
    }
    // En ligne de commande on peut aussi ouvrir un institut suspendu ou en cours de création (maintenance) ; sur le web, seulement un institut actif.
    if (!$cli && $row['status'] === 'suspendu') tenant_refuse(503);
    if (!$cli && $row['status'] !== 'actif') tenant_refuse(404);
    tenant_boot($row);
}

/** Ouvre UN institut pour toute la durée de l'exécution. Garde-fou : un autre institut ne peut pas être ouvert ensuite. */
function tenant_boot(array $row): void
{
    if (isset($GLOBALS['__tenant'])) {
        if ($GLOBALS['__tenant']['slug'] === $row['slug']) return;
        throw new LogicException("Garde-fou : un deuxième institut ne peut pas être ouvert dans la même exécution ({$GLOBALS['__tenant']['slug']} puis {$row['slug']}).");
    }
    $mk = central_master_key();
    $driver = $row['db_driver'] ?: 'mysql';
    $db = $driver === 'sqlite'
        ? ['driver' => 'sqlite', 'path' => $row['db_name']]
        : ['driver' => 'mysql', 'host' => $row['db_host'] ?: 'localhost', 'name' => $row['db_name'], 'user' => $row['db_user'], 'password' => unseal((string) $row['db_pass_enc'], $mk)];
    $key = unseal((string) $row['app_key_enc'], $mk);
    if ($key === '') {
        if (seal_needs_sodium((string) $row['app_key_enc']) || seal_needs_sodium((string) $row['db_pass_enc']))
            throw new RuntimeException("Clé de l'institut {$row['slug']} chiffrée au format sodium, absent de ce PHP : lancez « php bin/yesmou.php central:recoder » en ligne de commande.");
        throw new RuntimeException("Clé de l'institut {$row['slug']} illisible : la clé maître de central.php a-t-elle changé ?");
    }
    $GLOBALS['__cfg'] = ['db' => $db, 'url' => (central_config('scheme') ?: 'https') . '://' . $row['slug'] . '.' . central_config('domain'), 'app_key' => $key, 'debug' => false, 'tenant' => $row['slug']];
    $GLOBALS['__tenant'] = ['id' => (int) $row['id'], 'slug' => $row['slug'], 'nom' => $row['nom'], 'status' => $row['status'], 'plan' => $row['plan'] ?? null,
        'limites' => json_decode((string) ($row['limites'] ?? ''), true) ?: [], 'flags' => json_decode((string) ($row['flags'] ?? ''), true) ?: []];
    $dir = tenant_storage_root() . '/instituts/' . $row['slug'];
    foreach (['', '/sessions', '/logs', '/backups', '/justificatifs'] as $sub) if (!is_dir($dir . $sub)) @mkdir($dir . $sub, 0750, true);
    $GLOBALS['__tenant_storage'] = $dir;
}

/** Institut pas à jour : page « mise à jour en cours » (la mise à jour se fait par la commande « migrer », pas pendant une visite). */
function schema_gate(): void
{
    if ((int) setting('schema_version', '1') >= SCHEMA_VERSION) return;
    http_response_code(503);
    header('Retry-After: 300');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Mise à jour en cours</title><p>Mise à jour en cours. Revenez dans quelques minutes.</p>';
    exit;
}
