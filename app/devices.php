<?php
/*
 * Administration : « Garder ma session sur ce téléphone ».
 * Un jeton aléatoire (cookie yasmo_dev, 90 jours) rouvre la session sans mot de passe. Seule son empreinte est en base.
 * Les actions sensibles redemandent le mot de passe (ou le code de double vérification) s'il date de plus de 15 minutes.
 * Chaque appareil peut être déconnecté dans Paramètres → Comptes ; changer son mot de passe déconnecte les autres.
 */
const TRUST_DAYS = 90;
const REAUTH_MINUTES = 15;
const DEVICE_COOKIE = 'yasmo_dev';
const SENSITIVE_ACTS = ['admin_add', 'admin_toggle', 'admin_2fa_reset', 'admin_role', 'totp_start', 'totp_confirm', 'maj_config', 'maj_github', 'maj_upload', 'maj_restore', 'data_reset'];

function device_label(): string
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $os = preg_match('/iPhone/i', $ua) ? 'iPhone' : (preg_match('/iPad/i', $ua) ? 'iPad' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/Windows/i', $ua) ? 'Windows' : (preg_match('/Mac OS X|Macintosh/i', $ua) ? 'Mac' : (preg_match('/Linux/i', $ua) ? 'Linux' : 'Appareil')))));
    if (preg_match('/Android [\d.]+; ([^;)]+?)(?: Build|\))/', $ua, $m) && !preg_match('/^K$/', trim($m[1]))) $os .= ' · ' . trim($m[1]);
    $br = preg_match('/EdgA?\//', $ua) ? 'Edge' : (preg_match('/SamsungBrowser/', $ua) ? 'Samsung Internet' : (preg_match('/CriOS|Chrome\//', $ua) ? 'Chrome' : (preg_match('/FxiOS|Firefox\//', $ua) ? 'Firefox' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'navigateur'))));
    return mb_substr($os . ' · ' . $br, 0, 190);
}
function device_cookie(string $value, int $expires): void
{
    if (headers_sent()) return;
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie(DEVICE_COOKIE, $value, ['expires' => $expires, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    if ($expires > time()) $_COOKIE[DEVICE_COOKIE] = $value; else unset($_COOKIE[DEVICE_COOKIE]);
}
/** Après une connexion réussie avec la case cochée : cet appareil garde la session 90 jours. */
function trust_device(int $adminId): int
{
    $token = bin2hex(random_bytes(32));
    $known = (int) val('SELECT COUNT(*) FROM admin_devices WHERE admin_id = ?', [$adminId]);
    $id = (int) insert('admin_devices', ['admin_id' => $adminId, 'token_hash' => hash('sha256', $token), 'label' => device_label(), 'ip' => client_ip(),
        'created_at' => now_utc(), 'last_used_at' => now_utc(), 'expires_at' => gmdate('Y-m-d H:i:s', time() + TRUST_DAYS * 86400)]);
    device_cookie($token, time() + TRUST_DAYS * 86400);
    $_SESSION['trusted'] = $id; $_SESSION['reauth_at'] = time();
    audit('appareil_garde', device_label() . ' · ' . TRUST_DAYS . ' jours');
    if ($known && function_exists('notify')) notify('admin', $adminId, 'Nouvel appareil connecté', device_label() . ' garde maintenant la session de votre compte. Si ce n\'est pas vous, déconnectez-le dans Paramètres → Comptes.', url('admin/parametres', ['t' => 'comptes']) . '#appareils', 'dev' . $id);
    return $id;
}
function device_current(): ?array
{
    $tok = (string) ($_COOKIE[DEVICE_COOKIE] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $tok)) return null;
    $d = row('SELECT d.*, a.active FROM admin_devices d JOIN admins a ON a.id = d.admin_id WHERE d.token_hash = ?', [hash('sha256', $tok)]);
    if (!$d || $d['revoked_at'] || $d['expires_at'] < now_utc() || !(int) $d['active']) { device_cookie('', time() - 3600); return null; }
    return $d;
}
/** Sans session ouverte : rouvre celle d'un appareil gardé. */
function device_restore(): bool
{
    $d = device_current();
    if (!$d) return false;
    $a = row('SELECT * FROM admins WHERE id = ?', [$d['admin_id']]);
    open_admin_session($a);
    $_SESSION['trusted'] = (int) $d['id'];
    q('UPDATE admin_devices SET last_used_at = ?, ip = ? WHERE id = ?', [now_utc(), client_ip(), $d['id']]);
    return true;
}
/** L'appareil gardé est-il toujours valable (pas déconnecté depuis Paramètres) ? */
function device_still_valid(int $id): bool
{
    return (bool) val('SELECT 1 FROM admin_devices WHERE id = ? AND revoked_at IS NULL AND expires_at > ?', [$id, now_utc()]);
}
function revoke_device(int $id, int $adminId): void
{
    q('UPDATE admin_devices SET revoked_at = ? WHERE id = ? AND admin_id = ? AND revoked_at IS NULL', [now_utc(), $id, $adminId]);
    audit('appareil_deconnecte', (string) val('SELECT label FROM admin_devices WHERE id = ?', [$id]));
}
function revoke_devices(int $adminId, ?int $except = null): int
{
    $n = (int) val('SELECT COUNT(*) FROM admin_devices WHERE admin_id = ? AND revoked_at IS NULL AND id <> ?', [$adminId, (int) $except]);
    q('UPDATE admin_devices SET revoked_at = ? WHERE admin_id = ? AND revoked_at IS NULL AND id <> ?', [now_utc(), $adminId, (int) $except]);
    if ($n) audit('appareils_deconnectes', $n . ' appareil(s)');
    return $n;
}
/** « Se déconnecter » sur un appareil gardé : il n'est plus gardé. */
function device_forget(): void
{
    $tok = (string) ($_COOKIE[DEVICE_COOKIE] ?? '');
    if (preg_match('/^[a-f0-9]{64}$/', $tok)) q('UPDATE admin_devices SET revoked_at = ? WHERE token_hash = ? AND revoked_at IS NULL', [now_utc(), hash('sha256', $tok)]);
    if (isset($_COOKIE[DEVICE_COOKIE])) device_cookie('', time() - 3600);
}
/** Mot de passe (ou code) confirmé il y a moins de 15 minutes ? Seules les sessions gardées sont concernées. */
function recent_auth(): bool
{
    return empty($_SESSION['trusted']) || time() - (int) ($_SESSION['reauth_at'] ?? 0) < REAUTH_MINUTES * 60;
}
/** Page à rouvrir après la confirmation (pages de l'administration seulement). */
function reauth_back(): string
{
    $q = array_filter($_GET, fn($v, $k) => is_string($v) && preg_match('/^[a-z_]{1,20}$/', (string) $k), ARRAY_FILTER_USE_BOTH);
    return preg_match('#^admin(/[a-z0-9_-]+)?$#', (string) ($q['p'] ?? '')) ? http_build_query($q) : 'p=admin';
}
function require_recent_auth(): void
{
    if (recent_auth()) return;
    flash('Pour cette action, confirmez d\'abord votre identité.', 'info');
    redirect(url('admin/confirmer', ['r' => reauth_back()]));
}
/** Vérifie le mot de passe, ou le code de double vérification si elle est activée. */
function reauth_check(string $secret): void
{
    $a = row('SELECT * FROM admins WHERE id = ?', [user()['id']]);
    $acct = 'admin:' . $a['email'];
    if (account_locked($acct)) throw new RuntimeException('Compte bloqué ' . LOCK_MINUTES . ' minutes après plusieurs essais ratés.');
    if ((int) $a['totp_enabled']) {
        $c = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $secret));
        $ok = (strlen($c) === 6 && totp_verify((string) $a['totp_secret'], $c)) || (strlen($c) === 10 && use_recovery_code($a, $c));
    } else $ok = password_verify($secret, (string) $a['password_hash']);
    if (!$ok) { record_failure($acct, 'reauth'); throw new RuntimeException((int) $a['totp_enabled'] ? 'Code incorrect.' : 'Mot de passe incorrect.'); }
    $_SESSION['reauth_at'] = time();
    audit('identite_confirmee');
}
