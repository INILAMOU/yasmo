<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));
define('APP', ROOT . '/app');
require APP . '/tenant.php';
tenant_early_boot();   // mode « plusieurs instituts » : choisit l'institut selon l'adresse, avant de fixer le dossier de fichiers
define('STORAGE', tenant_storage() ?? (getenv('YASMO_STORAGE') ?: ROOT . '/storage'));
const PRODUCT_NAME = 'Yesmou';       // le logiciel ; le nom de l'institut est un réglage (institut())
const APP_VERSION = '2026.12.2.1';   // numéro de version du produit, augmenté à chaque livraison
date_default_timezone_set('UTC');   // remplacé par le fuseau de l'institut dès que la base est lisible (apply_timezone)
mb_internal_encoding('UTF-8');

const JOURS = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];
const J3 = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
const MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

function config(?string $key = null)
{
    if (!isset($GLOBALS['__cfg'])) {
        $file = getenv('YASMO_CONFIG') ?: ROOT . '/config.php';
        $GLOBALS['__cfg'] = is_file($file) ? require $file : null;
    }
    $cfg = $GLOBALS['__cfg'];
    if ($key === null) return $cfg;
    return $cfg[$key] ?? null;
}

function installed(): bool
{
    return config() !== null && is_file(STORAGE . '/installed.lock');
}

/* ---------- base de données ---------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    if (tenant_mode() === 'multi' && !tenant()) throw new LogicException('Aucun institut ouvert : la base ne peut pas être choisie.');
    $c = config('db');
    if (($c['driver'] ?? 'mysql') === 'sqlite') {
        $pdo = new PDO('sqlite:' . $c['path']);
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $c['host'], $c['name']);
        $pdo = new PDO($dsn, $c['user'], $c['password'], [PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00'"]);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    return $pdo;
}
function q(string $sql, array $p = []): PDOStatement
{
    $st = db()->prepare($sql);
    $i = 0;
    foreach ($p as $v) {
        $i++;
        $st->bindValue($i, is_bool($v) ? (int) $v : $v, match (true) { is_int($v), is_bool($v) => PDO::PARAM_INT, $v === null => PDO::PARAM_NULL, default => PDO::PARAM_STR });
    }
    $st->execute();
    return $st;
}
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function row(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r ?: null; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }
function insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
    q($sql, array_values($data));
    return (int) db()->lastInsertId();
}
function update(string $table, int $id, array $data): void
{
    if (!$data) return;
    $set = implode(',', array_map(fn($c) => "$c = ?", array_keys($data)));
    q("UPDATE $table SET $set WHERE id = ?", [...array_values($data), $id]);
}
/** Prochain code lisible libre pour une table (EL0001, SE00001…). */
function next_code(string $table, string $prefix, int $width = 4): string
{
    // Numéro suivant le plus grand jamais attribué : un code supprimé n'est jamais redonné à quelqu'un d'autre.
    $max = val("SELECT MAX(code) FROM $table WHERE code LIKE ?", [$prefix . str_repeat('_', $width)]);
    $n = max($max ? (int) substr($max, strlen($prefix)) : 0, (int) setting("seq_$prefix", '0'));
    set_setting("seq_$prefix", (string) ($n + 1));
    return $prefix . str_pad((string) ($n + 1), $width, '0', STR_PAD_LEFT);
}
/** Insère une ligne avec un code lisible unique ; renvoie [id, code]. */
function insert_coded(string $table, string $prefix, array $data, int $width = 4): array
{
    $code = $data['code'] ?? next_code($table, $prefix, $width);
    $id = insert($table, ['code' => $code] + $data);
    return [$id, $code];
}
function tx(callable $fn)
{
    $pdo = db();
    if ($pdo->inTransaction()) return $fn();   // déjà dans une transaction (aperçu annulé ensuite, par exemple)
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* ---------- paramètres ---------- */
function setting(string $k, $default = null)
{
    if (!isset($GLOBALS['__settings'])) {
        // Construit à part puis mémorisé : si la base est illisible, on ne garde pas des réglages vides qui feraient passer l'institut pour « à jour ».
        $all = [];
        foreach (rows('SELECT k, v FROM settings') as $r) $all[$r['k']] = $r['v'];
        $GLOBALS['__settings'] = $all;
    }
    return $GLOBALS['__settings'][$k] ?? $default;
}
function set_setting(string $k, string $v): void
{
    if (val('SELECT COUNT(*) FROM settings WHERE k = ?', [$k]) > 0) q('UPDATE settings SET v = ? WHERE k = ?', [$v, $k]);
    else insert('settings', ['k' => $k, 'v' => $v]);
    unset($GLOBALS['__settings']);
}
function frais(): float { return (float) setting('frais_inscription', '0'); }
function seuil_renouvellement(): float { return (float) setting('seuil_renouvellement', '2'); }
function institut(): string { return (string) setting('nom_institut', '') ?: PRODUCT_NAME; }

/* ---------- dates, heures, montants ---------- */
function today(): string { return date('Y-m-d'); }
/** La séance (date + heure de l'institut) a-t-elle commencé ? On ne pointe jamais avant l'heure. */
function has_started(string $date, int $startMin): bool { return strtotime(sprintf('%s %02d:%02d:00', $date, intdiv($startMin, 60), $startMin % 60)) <= time(); }
function not_started_msg(string $date, int $startMin, string $what = 'La séance'): string { return "$what n'a pas encore commencé (début le " . date('d/m', strtotime($date)) . ' à ' . sprintf('%02d:%02d', intdiv($startMin, 60), $startMin % 60) . ') : on ne peut pas la pointer avant son heure.'; }
function now_utc(): string { return gmdate('Y-m-d H:i:s'); }
function add_days(string $d, int $n): string { return date('Y-m-d', strtotime("$d " . ($n >= 0 ? '+' : '') . "$n day")); }
function wd(string $d): int { return ((int) date('N', strtotime($d))) - 1; } // 0 = lundi
function monday(string $d): string { return add_days($d, -wd($d)); }
function hm(?int $m): string { if ($m === null) return '—'; $m = (($m % 1440) + 1440) % 1440; return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
function to_min(string $t): ?int { return preg_match('/^(\d{1,2})[:h](\d{2})?/', trim($t), $m) ? ((int) $m[1]) * 60 + (int) ($m[2] ?? 0) : null; }
function fd(?string $d): string { if (!$d) return '—'; $t = strtotime($d); return J3[wd($d)] . ' ' . date('j', $t) . '/' . date('m', $t); }
function fdl(?string $d): string { if (!$d) return '—'; $t = strtotime($d); return JOURS[wd($d)] . ' ' . date('j', $t) . ' ' . MOIS[(int) date('n', $t) - 1]; }
/** Durée en heures affichée « 29 h 36 », « 4 h », « 45 min ». */
function hrs($n): string
{
    $tot = (int) round(abs((float) $n) * 60);
    $sign = (float) $n < 0 && $tot ? '−' : '';
    [$h, $m] = [intdiv($tot, 60), $tot % 60];
    return $sign . ($m === 0 ? "$h h" : ($h === 0 ? "$m min" : $h . ' h ' . sprintf('%02d', $m)));
}
/** Lit un nombre d'heures saisi « 29h36 », « 29 h 36 », « 29:36 », « 29h », « 45min », « 29,6 » ou « 29.6 ». */
function parse_hours($v): float
{
    $t = mb_strtolower(trim(str_replace("\u{a0}", ' ', (string) $v)));
    if (preg_match('/^(\d+)\s*(?:h|:)\s*(\d{1,2})?\s*(?:min|m)?$/u', $t, $m)) {
        if (isset($m[2]) && (int) $m[2] >= 60) throw new RuntimeException("Nombre d'heures « $v » : les minutes vont de 0 à 59.");
        return round((int) $m[1] + (int) ($m[2] ?? 0) / 60, 4);
    }
    if (preg_match('/^(\d+)\s*(?:min|mn|m)$/u', $t, $m)) return round((int) $m[1] / 60, 4);
    if ($t === '' || !preg_match('/^\d+(?:[.,]\d+)?$/', $t)) throw new RuntimeException("Nombre d'heures « $v » non compris : écrivez par exemple 8, 29h36 ou 29,5.");
    return round(num($t), 4);
}
/** Valeur d'un champ d'heures : « 8 » ou « 29h36 ». */
function hours_value($n): string
{
    $tot = (int) round((float) $n * 60);
    return $tot % 60 ? intdiv($tot, 60) . 'h' . sprintf('%02d', $tot % 60) : (string) intdiv($tot, 60);
}
function month_label(string $ym): string { [$y, $m] = explode('-', $ym); return ucfirst(MOIS[(int) $m - 1]) . ' ' . $y; }


/* ---------- divers ---------- */
/** « Mathis BROU » → [Mathis, BROU] ; « Meriem Ben Ali » → [Meriem, Ben Ali]. Les mots en majuscules en fin de nom forment le nom de famille. */
function split_name(string $name): array
{
    $w = preg_split('/\s+/', trim($name)) ?: [];
    if (count($w) < 2) return [trim($name), ''];
    $i = count($w);
    while ($i > 1 && preg_match('/^[\p{Lu}\-\']{2,}$/u', $w[$i - 1])) $i--;
    if ($i === count($w) || $i === 0) $i = 1;          // pas de nom en majuscules : premier mot = prénom
    return [implode(' ', array_slice($w, 0, $i)), implode(' ', array_slice($w, $i))];
}
function compose_name(?string $first, ?string $last): string { return trim(trim((string) $first) . ' ' . trim((string) $last)); }
/** Les formulaires envoient « Prénom » et « Nom » ; le nom complet (affiché partout) en est déduit. */
function posted_full_name(): void
{
    $full = compose_name((string) ($_POST['first_name'] ?? ''), (string) ($_POST['last_name'] ?? ''));
    if ($full !== '' || isset($_POST['first_name']) && !isset($_POST['name'])) $_POST['name'] = $full;
}
function e($s): string { return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES, 'UTF-8'); }
function norm(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['’' => "'", '‘' => "'", "\u{a0}" => ' ']);
    if (class_exists('Normalizer')) $s = preg_replace('/\p{Mn}/u', '', Normalizer::normalize($s, Normalizer::FORM_D));
    return preg_replace('/\s+/', ' ', $s);
}
function url(string $page = '', array $params = []): string
{
    $q = $page !== '' ? ['p' => $page] + $params : $params;
    return 'index.php' . ($q ? '?' . http_build_query($q) : '');
}
function base_url(): string { return rtrim((string) config('url'), '/'); }
function redirect(string $to): never { header('Location: ' . $to); exit; }
function flash(?string $msg = null, string $kind = 'ok')
{
    if ($msg !== null) { $_SESSION['flash'][] = [$kind, $msg]; return null; }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . csrf_token() . '">'; }
function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['_csrf'] ?? ''))) {
        http_response_code(419);
        $in = isset($_SESSION['user']);
        // Détails pour comprendre la cause : corps vide (envoi trop lourd ?), jeton absent (page ancienne ?), session perdue ?
        audit('page_expiree', ($_GET['p'] ?? '?') . ' · ' . ($in ? 'connecté' : 'sans session')
            . ' · envoi ' . round(((int) ($_SERVER['CONTENT_LENGTH'] ?? 0)) / 1048576, 1) . ' Mo (limite ' . ini_get('post_max_size') . ')'
            . ' · champs ' . count($_POST) . ', fichiers ' . count($_FILES) . ' · jeton ' . (isset($_POST['_csrf']) ? ($_SESSION['csrf'] ?? '' ? 'différent' : 'session vide') : 'absent')
            . ' · ' . mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 70));
        if (!$in) redirect(url('login', ['expire' => 1]));
        flash('La page était restée ouverte trop longtemps ou l\'envoi a échoué (photo trop lourde ?). Rien n\'a été enregistré : renvoyez le formulaire.', 'bad');
        $ref = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_QUERY);
        parse_str($ref, $q);
        $pg = (string) ($q['p'] ?? '');
        redirect(preg_match('#^(admin|prof|famille)(/[a-z0-9_-]+)?$#', $pg) ? url($pg) : url(''));
    }
}
function post(string $k, $d = null) { $v = $_POST[$k] ?? $d; return is_string($v) ? trim($v) : $v; }
function get(string $k, $d = null) { $v = $_GET[$k] ?? $d; return is_string($v) ? trim($v) : $v; }
function audit(string $action, string $detail = ''): void
{
    $u = $_SESSION['user'] ?? null;
    $who = $u ? ($u['role'] . ':' . ($u['label'] ?? $u['id'])) : 'système';
    insert('audit_log', ['at' => now_utc(), 'actor' => mb_substr($who, 0, 120), 'action' => $action, 'detail' => mb_substr($detail, 0, 2000)]);
}
function wa_link(string $tel, string $text): string
{
    if (function_exists('can_contacts') && !can_contacts()) $tel = '';   // poste sans accès aux coordonnées : message à partager, sans le numéro
    return 'https://wa.me/' . ltrim($tel, '+') . '?text=' . rawurlencode($text);
}
function view(string $name, array $vars = []): string
{
    extract($vars);
    ob_start();
    require APP . '/views/' . $name . '.php';
    return ob_get_clean();
}
function csv_list(?string $s): array { return array_values(array_filter(array_map('trim', preg_split('/[;,]/', (string) $s)), fn($x) => $x !== '')); }

const ADMIN_IDLE_MINUTES = 60;   // administration : déconnexion après 1 h sans activité
const ADMIN_MAX_HOURS = 12;      // et au plus tard 12 h après la connexion
const KEEP_DAYS = 30;            // enseignants et familles : restent connectés 30 jours sur leur appareil
/** Prolonge le cookie de session sur cet appareil (enseignants et familles seulement). */
function keep_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE || headers_sent()) return;
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie(session_name(), session_id(), ['expires' => time() + KEEP_DAYS * 86400, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
}
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $tn = tenant();
    session_name($tn ? 'ym' . preg_replace('/[^a-z0-9]/', '', $tn['slug']) : 'yasmo');
    // Cookie de session « navigateur » : il disparaît à la fermeture du navigateur.
    // Les enseignants et les familles reçoivent ensuite un cookie durable (voir keep_session()).
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    ini_set('session.gc_maxlifetime', (string) (KEEP_DAYS * 86400));
    $dir = STORAGE . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    session_start();
    // Défense en plus des cookies séparés par adresse : une session ouverte pour un institut n'est jamais acceptée par un autre.
    if ($tn) {
        if (($_SESSION['__tenant'] ?? $tn['slug']) !== $tn['slug']) { $_SESSION = []; session_regenerate_id(true); }
        $_SESSION['__tenant'] = $tn['slug'];
    }
}

require APP . '/schema.php';
require APP . '/auth.php';
require APP . '/engine.php';
require APP . '/templates/messages.php';
require APP . '/templates/catalogues.php';
require APP . '/i18n.php';
require APP . '/lists.php';
require APP . '/modules.php';
require APP . '/region.php';
require APP . '/brand.php';
require APP . '/pointage.php';
require APP . '/crypto.php';
require APP . '/devices.php';
require APP . '/rights.php';
require APP . '/tickets.php';
require APP . '/push.php';
require APP . '/ui.php';
require APP . '/qr.php';

try { if (installed()) apply_timezone(); } catch (Throwable $e) { }
