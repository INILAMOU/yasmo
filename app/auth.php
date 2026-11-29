<?php
/* Connexion : administrateurs (e-mail + mot de passe + double vérification), enseignants et familles (code personnel à 8 caractères). */

const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // sans 0/O, 1/I/L : pas de confusion à la lecture
const LOCK_MINUTES = 15;
const MAX_FAIL_IP = 8;        // essais ratés par connexion internet
const MAX_FAIL_ACCOUNT = 5;   // essais ratés sur un même compte administrateur

function user(): ?array { return $_SESSION['user'] ?? null; }
function role(): ?string { return $_SESSION['user']['role'] ?? null; }

function require_role(string ...$roles): array
{
    $u = user();
    if (!$u && in_array('admin', $roles, true) && device_restore()) $u = user();   // téléphone gardé : session rouverte sans mot de passe
    if (!$u || !in_array($u['role'], $roles, true)) {
        if (!$u) { remember_target(); redirect(url('login')); }
        http_response_code(403);
        exit('Accès non autorisé.');
    }
    // Administration : session courte (inactivité et durée maximale) ; enseignants et familles : cookie prolongé.
    $now = time();
    if ($u['role'] === 'admin' && !empty($_SESSION['trusted'])) {
        if (!device_still_valid((int) $_SESSION['trusted'])) { logout(); redirect(url('login', ['mode' => 'admin'])); }   // appareil déconnecté depuis Paramètres
    } elseif ($u['role'] === 'admin') {
        $seen = (int) ($_SESSION['seen'] ?? $now); $since = (int) ($_SESSION['since'] ?? $now);
        if ($now - $seen > ADMIN_IDLE_MINUTES * 60 || $now - $since > ADMIN_MAX_HOURS * 3600) { logout(); remember_target(); redirect(url('login', ['mode' => 'admin', 'expire' => 1])); }
    } elseif ($now - (int) ($_SESSION['seen'] ?? $now) > KEEP_DAYS * 86400) { logout(); remember_target(); redirect(url('login', ['expire' => 1])); }
    $_SESSION['seen'] = $now;
    if ($u['role'] !== 'admin') keep_session();
    // Un compte désactivé ou un code révoqué coupe la session au clic suivant.
    if ($u['role'] === 'admin') {
        $a = row('SELECT active FROM admins WHERE id = ?', [$u['id']]);
        if (!$a || !(int) $a['active']) { logout(); redirect(url('login', ['mode' => 'admin'])); }
    } elseif ($u['role'] === 'enseignant') {
        $t = row('SELECT access_hash, status FROM teachers WHERE id = ?', [$u['id']]);
        if (!$t || $t['access_hash'] !== $u['h'] || $t['status'] !== 'Actif') { logout(); redirect(url('login')); }
    } elseif ($u['role'] === 'famille') {
        $f = row('SELECT access_hash FROM families WHERE id = ?', [$u['id']]);
        if (!$f || $f['access_hash'] !== $u['h']) { logout(); redirect(url('login')); }
    }
    return $u;
}

/* ---------- limitation des essais ---------- */
function client_ip(): string { return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 64); }
function lock_since(): string { return gmdate('Y-m-d H:i:s', time() - LOCK_MINUTES * 60); }
function too_many_attempts(): bool
{
    return (int) val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND at > ?', [client_ip(), lock_since()]) >= MAX_FAIL_IP;
}
function account_locked(string $account): bool
{
    return (int) val('SELECT COUNT(*) FROM login_attempts WHERE account = ? AND at > ?', [$account, lock_since()]) >= MAX_FAIL_ACCOUNT;
}
function record_failure(?string $account = null, string $kind = 'code'): void
{
    insert('login_attempts', ['ip' => client_ip(), 'account' => $account, 'kind' => $kind, 'at' => now_utc()]);
    if ($account && account_locked($account)) audit('compte_bloque', "$account bloqué " . LOCK_MINUTES . ' min après ' . MAX_FAIL_ACCOUNT . ' essais ratés (IP ' . client_ip() . ')');
}
function clear_failures(?string $account = null): void
{
    if (!$account) q("DELETE FROM login_attempts WHERE ip = ? AND kind = 'code'", [client_ip()]);   // un code famille juste n'efface pas les échecs d'un compte administrateur
    if ($account) q('DELETE FROM login_attempts WHERE account = ?', [$account]);
}

/* ---------- administrateurs ---------- */
/** Étape 1 : e-mail + mot de passe. Renvoie 'ok', '2fa' (code demandé), 'locked' ou 'bad'. */
function login_admin(string $email, string $password): string
{
    $email = mb_strtolower(trim($email));
    if (account_locked("admin:$email")) return 'locked';
    $a = row('SELECT * FROM admins WHERE email = ?', [$email]);
    if (!$a || !password_verify($password, $a['password_hash']) || !(int) $a['active']) {
        if (!$a) password_hash($password, PASSWORD_DEFAULT); // même durée de réponse qu'un compte existant
        record_failure("admin:$email", 'admin');
        return account_locked("admin:$email") ? 'locked' : 'bad';
    }
    if ((int) $a['totp_enabled']) {
        $_SESSION['pending_admin'] = ['id' => (int) $a['id'], 'at' => time(), 'trust' => !empty($_POST['trust'])];
        return '2fa';
    }
    clear_failures("admin:$email");
    open_admin_session($a);
    if (!empty($_POST['trust'])) trust_device((int) $a['id']);
    return 'ok';
}
/** Étape 2 : code de l'application d'authentification, ou un code de secours. */
function login_admin_2fa(string $code): string
{
    $p = $_SESSION['pending_admin'] ?? null;
    if (!$p || time() - $p['at'] > 300) { unset($_SESSION['pending_admin']); return 'expired'; }
    $a = row('SELECT * FROM admins WHERE id = ? AND active = 1', [$p['id']]);
    if (!$a) return 'expired';
    $acct = 'admin:' . $a['email'];
    if (account_locked($acct)) return 'locked';
    $code = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $code));
    $ok = strlen($code) === 6 && totp_verify((string) $a['totp_secret'], $code);
    if (!$ok && strlen($code) === 10) $ok = use_recovery_code($a, $code);
    if (!$ok) { record_failure($acct, 'admin2fa'); return account_locked($acct) ? 'locked' : 'bad'; }
    unset($_SESSION['pending_admin']);
    clear_failures($acct);
    open_admin_session($a);
    if (!empty($p['trust'])) trust_device((int) $a['id']);
    return 'ok';
}
function open_admin_session(array $a): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    $_SESSION['user'] = ['role' => 'admin', 'id' => (int) $a['id'], 'label' => $a['name'] ?: $a['email']];
    $_SESSION['since'] = $_SESSION['seen'] = time();
}

/* ---------- double vérification (TOTP, RFC 6238 : Google Authenticator, Microsoft Authenticator…) ---------- */
function base32_encode(string $bin): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}
function base32_decode(string $b32): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32))) as $c) $bits .= str_pad(decbin(strpos($alpha, $c)), 5, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}
function totp_code(string $secret, int $step): string
{
    $h = hash_hmac('sha1', pack('N*', 0, $step), base32_decode($secret), true);
    $o = ord($h[19]) & 0xf;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
}
/** Accepte le code courant et ceux de 30 s avant/après (horloge du téléphone un peu décalée). */
function totp_verify(string $secret, string $code, ?int $now = null): bool
{
    if ($secret === '' || !preg_match('/^\d{6}$/', $code)) return false;
    $step = intdiv($now ?? time(), 30);
    foreach ([-1, 0, 1] as $d) if (hash_equals(totp_code($secret, $step + $d), $code)) return true;
    return false;
}
function totp_new_secret(): string { return base32_encode(random_bytes(20)); }
function totp_uri(string $secret, string $email): string
{
    $issuer = institut();
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $email) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&digits=6&period=30';
}
/** 8 codes de secours à usage unique (10 caractères), stockés en empreinte. Renvoie les codes en clair, montrés une seule fois. */
function new_recovery_codes(int $adminId): array
{
    $codes = [];
    for ($i = 0; $i < 8; $i++) $codes[] = random_code(10);
    update('admins', $adminId, ['recovery_codes' => json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $codes))]);
    return array_map(fn($c) => substr($c, 0, 5) . '-' . substr($c, 5), $codes);
}
function use_recovery_code(array $a, string $code): bool
{
    $list = json_decode((string) $a['recovery_codes'], true) ?: [];
    foreach ($list as $i => $h) if (password_verify($code, $h)) {
        unset($list[$i]);
        update('admins', (int) $a['id'], ['recovery_codes' => json_encode(array_values($list))]);
        audit('code_secours_utilise', $a['email'] . ' (' . count($list) . ' restant(s))');
        return true;
    }
    return false;
}

/* ---------- enseignants et familles : code personnel ---------- */
function random_code(int $len): string
{
    $s = '';
    for ($i = 0; $i < $len; $i++) $s .= CODE_ALPHABET[random_int(0, strlen(CODE_ALPHABET) - 1)];
    return $s;
}
function normalize_code(string $code): string { return strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $code)); }
function access_hash(string $code): string { return hash_hmac('sha256', normalize_code($code), (string) config('app_key')); }
function format_code(string $code): string { return substr($code, 0, 4) . '-' . substr($code, 4); }

function login_code(string $code): bool
{
    $code = normalize_code($code);
    if (strlen($code) !== 8) return false;
    $h = access_hash($code);
    if ($t = row("SELECT id, name, access_hash FROM teachers WHERE access_hash = ? AND status = 'Actif'", [$h])) {
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        $_SESSION['user'] = ['role' => 'enseignant', 'id' => (int) $t['id'], 'label' => $t['name'], 'h' => $h];
        $_SESSION['since'] = $_SESSION['seen'] = time();
        keep_session();
        return true;
    }
    if ($f = row('SELECT id, parent_name, phone, access_hash FROM families WHERE access_hash = ?', [$h])) {
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        $_SESSION['user'] = ['role' => 'famille', 'id' => (int) $f['id'], 'label' => $f['parent_name'] ?: $f['phone'], 'h' => $h];
        q('UPDATE requests SET access_enc = NULL WHERE family_id = ? OR enrollment_id IN (SELECT e.id FROM enrollments e JOIN students s ON s.id = e.student_id WHERE s.family_id = ?)', [$f['id'], $f['id']]);   // code reçu : plus besoin de le garder
        $_SESSION['since'] = $_SESSION['seen'] = time();
        keep_session();
        return true;
    }
    return false;
}

/** Page demandée avant la connexion (lien d'une notification, favori) : rouverte juste après la connexion. */
function remember_target(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    $q = array_filter($_GET, fn($v, $k) => is_string($v) && preg_match('/^[a-z_]{1,20}$/', (string) $k), ARRAY_FILTER_USE_BOTH);
    $p = (string) ($q['p'] ?? '');
    if (!preg_match('#^(admin|prof|famille)(/[a-z0-9_-]+)?$#', $p)) return;
    $_SESSION['after_login'] = ['q' => $q, 'at' => time()];
}
/** Où aller après la connexion : la page retenue si elle correspond au rôle (et date de moins d'une heure), sinon l'accueil. */
function login_target(string $default): string
{
    $t = $_SESSION['after_login'] ?? null;
    unset($_SESSION['after_login']);
    $zone = ['admin' => 'admin', 'enseignant' => 'prof', 'famille' => 'famille'][role() ?? ''] ?? '';
    if (!$t || time() - (int) $t['at'] > 3600 || $zone === '' || strtok((string) $t['q']['p'], '/') !== $zone) return url($default);
    $q = $t['q']; $p = (string) $q['p']; unset($q['p']);
    return url($p, $q);
}
function logout(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
}

/** Crée un nouveau code (l'ancien cesse de fonctionner) et renvoie le code en clair (XXXX-XXXX), à transmettre une seule fois. */
function new_access_code(string $kind, int $id): string
{
    do {
        $code = random_code(8);
        $h = access_hash($code);
        $taken = val('SELECT COUNT(*) FROM teachers WHERE access_hash = ?', [$h]) + val('SELECT COUNT(*) FROM families WHERE access_hash = ?', [$h]);
    } while ($taken > 0);
    q('UPDATE ' . ($kind === 'enseignant' ? 'teachers' : 'families') . ' SET access_hash = ? WHERE id = ?', [$h, $id]);
    push_forget($kind === 'enseignant' ? 'enseignant' : 'famille', $id);   // l'ancien code ne reçoit plus de notifications
    audit('code_acces', "$kind #$id");
    return format_code($code);
}
