<?php
/* Notifications sur téléphone et ordinateur (Web Push, sans service payant).
   - L'application est installable (manifest.json + sw.js à la racine publique).
   - Chaque appareil qui accepte les notifications est enregistré (push_subs).
   - Une notification est mise en file (push_queue), puis l'appareil est « réveillé » par un push vide signé (VAPID) ;
     le service worker vient chercher ses notifications (push/pull) et les affiche. Pas de chiffrement de contenu à gérer :
     le texte ne transite jamais par le service de push de Google, Apple ou Mozilla.
   - Rappel avant le cours : cron.php rappels (toutes les 5 minutes). */
declare(strict_types=1);

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string { return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

/** Clés VAPID de l'institut (créées une fois, gardées dans les réglages). [clé privée PEM, clé publique brute en base64url] */
function vapid_keys(): array
{
    $priv = (string) setting('vapid_private', '');
    $pub = (string) setting('vapid_public', '');
    if ($priv !== '' && $pub !== '') return [$priv, $pub];
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$k) throw new RuntimeException("Notifications indisponibles : l'extension OpenSSL de l'hébergement ne gère pas les clés EC.");
    openssl_pkey_export($k, $priv);
    $d = openssl_pkey_get_details($k);
    $pub = b64u("\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT));
    set_setting('vapid_private', $priv);
    set_setting('vapid_public', $pub);
    return [$priv, $pub];
}
function push_available(): bool
{
    return function_exists('openssl_pkey_new') && function_exists('curl_init') && defined('OPENSSL_KEYTYPE_EC');
}

/** Signature DER (openssl) → r||s (64 octets) pour un JWT ES256. */
function der_to_raw_sig(string $der): string
{
    $pos = 2;
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $read = function () use ($der, &$pos): string {
        $pos++; // 0x02
        $len = ord($der[$pos++]);
        $v = substr($der, $pos, $len);
        $pos += $len;
        return str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT);
    };
    return $read() . $read();
}
/** En-tête Authorization VAPID pour l'adresse d'un service de push. */
function vapid_header(string $endpoint): string
{
    [$priv, $pub] = vapid_keys();
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $mail = (string) setting('email_institut', '') ?: (string) val('SELECT email FROM admins ORDER BY id LIMIT 1');
    $h = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:' . $mail]));
    if (!openssl_sign("$h.$c", $der, $priv, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signature VAPID impossible.');
    return 'vapid t=' . "$h.$c." . b64u(der_to_raw_sig($der)) . ', k=' . $pub;
}

/* ---------- appareils ---------- */
/** Enregistre l'appareil de la personne connectée. */
function push_subscribe(array $u, string $endpoint, string $ua = ''): void
{
    if (!preg_match('#^https://[^\s]+$#', $endpoint) || strlen($endpoint) > 1000) throw new RuntimeException('Adresse de notification invalide.');
    $hash = hash('sha256', $endpoint);
    $ex = row('SELECT id FROM push_subs WHERE endpoint_hash = ?', [$hash]);
    $data = ['role' => $u['role'], 'user_id' => (int) ($u['id'] ?? 0), 'endpoint' => $endpoint, 'endpoint_hash' => $hash, 'ua' => mb_substr($ua, 0, 200), 'last_ok' => now_utc()];
    if ($ex) update('push_subs', (int) $ex['id'], $data);
    else insert('push_subs', $data + ['created_at' => now_utc()]);
}
function push_unsubscribe(string $endpoint): void
{
    $s = row('SELECT id FROM push_subs WHERE endpoint_hash = ?', [hash('sha256', $endpoint)]);
    if ($s) { q('DELETE FROM push_queue WHERE sub_id = ?', [$s['id']]); q('DELETE FROM push_subs WHERE id = ?', [$s['id']]); }
}
/** Supprime les appareils de notification d'une personne (code remplacé, compte désactivé). */
function push_forget(string $role, int $uid): void
{
    foreach (rows('SELECT id FROM push_subs WHERE role = ? AND user_id = ?', [$role, $uid]) as $s) { q('DELETE FROM push_queue WHERE sub_id = ?', [$s['id']]); q('DELETE FROM push_subs WHERE id = ?', [$s['id']]); }
}
function push_devices(string $role, int $uid): array
{
    return rows('SELECT * FROM push_subs WHERE role = ? AND user_id = ?', [$role, $uid]);
}

/* ---------- envoi ---------- */
/** Met une notification en file pour tous les appareils d'une personne et les réveille. $tag évite les doublons (ex. rappel d'une séance). Renvoie le nombre d'appareils. */
function notify(string $role, int $uid, string $title, string $body, string $link = '', string $tag = ''): int
{
    if (!push_available() || setting('notifications', '1') !== '1') return 0;
    $n = 0;
    foreach (push_devices($role, $uid) as $s) {
        if ($tag !== '' && val('SELECT 1 FROM push_queue WHERE sub_id = ? AND tag = ?', [$s['id'], $tag])) continue;
        insert('push_queue', ['sub_id' => (int) $s['id'], 'tag' => $tag ?: null, 'title' => mb_substr($title, 0, 120), 'body' => mb_substr($body, 0, 300), 'url' => $link ?: null, 'created_at' => now_utc()]);
        push_wake($s);
        $n++;
    }
    return $n;
}
/** Tous les administrateurs. */
function notify_admins(string $title, string $body, string $link = '', string $tag = ''): void
{
    foreach (rows("SELECT DISTINCT user_id FROM push_subs WHERE role = 'admin'") as $a)
        if ($link === '' || !function_exists('link_allowed') || link_allowed($link, (int) $a['user_id'])) notify('admin', (int) $a['user_id'], $title, $body, $link, $tag);   // selon le poste : la secrétaire reçoit les demandes, la comptable les paiements…
}
/** Les familles d'une liste d'élèves. */
function notify_students_families(array $studentIds, string $title, string $body, string $link = 'index.php?p=famille', string $tag = ''): void
{
    if (!$studentIds) return;
    $fams = rows('SELECT DISTINCT family_id FROM students WHERE id IN (' . implode(',', array_map('intval', $studentIds)) . ')');
    foreach ($fams as $f) if ($f['family_id']) notify('famille', (int) $f['family_id'], $title, $body, $link, $tag);
}
/** Réveille un appareil (push vide). Supprime l'appareil si le service de push répond qu'il n'existe plus. */
function push_wake(array $s): bool
{
    if (!empty($GLOBALS['push_dry_run'])) { $GLOBALS['push_sent'][] = $s['endpoint']; return true; }
    try {
        $ch = curl_init($s['endpoint']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => ['Authorization: ' . vapid_header($s['endpoint']), 'TTL: 3600', 'Urgency: high', 'Content-Length: 0']]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } catch (Throwable $e) {
        @file_put_contents(STORAGE . '/logs/notifications.log', '[' . date('c') . '] ' . $e->getMessage() . "\n", FILE_APPEND);
        return false;
    }
    if (in_array($code, [404, 410], true)) { q('DELETE FROM push_queue WHERE sub_id = ?', [$s['id']]); q('DELETE FROM push_subs WHERE id = ?', [$s['id']]); return false; }
    if ($code >= 200 && $code < 300) { update('push_subs', (int) $s['id'], ['last_ok' => now_utc()]); return true; }
    @file_put_contents(STORAGE . '/logs/notifications.log', '[' . date('c') . "] réponse $code pour l'appareil #" . $s['id'] . "\n", FILE_APPEND);
    return false;
}
/** Le service worker vient chercher les notifications de son appareil (identifié par son adresse secrète). */
function push_pull(string $endpoint): array
{
    $s = row('SELECT * FROM push_subs WHERE endpoint_hash = ?', [hash('sha256', $endpoint)]);
    if (!$s) return [];
    $out = rows('SELECT id, title, body, url, tag FROM push_queue WHERE sub_id = ? AND delivered_at IS NULL AND created_at > ? ORDER BY id LIMIT 5', [$s['id'], gmdate('Y-m-d H:i:s', time() - 86400)]);
    if ($out) q('UPDATE push_queue SET delivered_at = ? WHERE id IN (' . implode(',', array_map(fn($x) => (int) $x['id'], $out)) . ')', [now_utc()]);
    return array_map(fn($x) => ['title' => $x['title'], 'body' => $x['body'], 'url' => $x['url'] ?: 'index.php', 'tag' => $x['tag'] ?: ('n' . $x['id'])], $out);
}
/** Ménage : notifications de plus de 30 jours. */
function push_cleanup(): void
{
    q('DELETE FROM push_queue WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
}

/* ---------- rappel avant le cours ---------- */
/** Minutes avant le cours (0 = pas de rappel). */
function reminder_minutes(): int { return max(0, (int) setting('rappel_minutes', '15')); }
/** Envoie les rappels des séances et essais qui commencent dans les N prochaines minutes (heure de l'institut). Appelé par « cron.php rappels ». Renvoie le nombre de notifications. */
function send_reminders(?int $nowTs = null): int
{
    $min = reminder_minutes();
    if ($min <= 0 || !push_available()) return 0;
    $now = $nowTs ?? time();
    $tz = new DateTimeZone(tz_ref());
    $d = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
    $today = $d->format('Y-m-d');
    $nowMin = (int) $d->format('G') * 60 + (int) $d->format('i');
    $from = $nowMin; $to = $nowMin + $min;
    $n = 0;
    // séances (si la fenêtre passe minuit, on ne rappelle que celles d'aujourd'hui : simple et sans risque)
    foreach (rows('SELECT s.*, st.name sn, st.family_id, c.name cn, t.name tn FROM sessions s JOIN students st ON st.id = s.student_id JOIN enrollments e ON e.id = s.enrollment_id JOIN courses c ON c.id = e.course_id
        JOIN teachers t ON t.id = s.teacher_id WHERE s.date = ? AND s.status = ? AND s.start_min > ? AND s.start_min <= ?', [$today, ST_PREVUE, $from - 1, $to]) as $s) {
        $in = (int) $s['start_min'] - $nowMin;
        $when = $in <= 1 ? 'maintenant' : "dans $in min";
        if ($s['family_id']) $n += notify('famille', (int) $s['family_id'], 'Cours ' . $when . ' : ' . first_name(['name' => $s['sn']]), $s['cn'] . ' avec ' . $s['tn'] . ' à ' . hm_family((int) $s['start_min'], $s) . '. Ouvrez l\'application pour rejoindre le cours.', 'index.php?p=famille', 'rap-s' . $s['id']);   // l'accueil famille montre le prochain cours et son lien
        $n += notify('enseignant', (int) $s['teacher_id'], 'Cours ' . $when . ' : ' . $s['sn'], $s['cn'] . ' à ' . hm((int) $s['start_min']) . ' (' . heure_ref() . ').', 'index.php?p=prof#se' . $s['id'], 'rap-s' . $s['id']);
    }
    foreach (rows('SELECT * FROM trials WHERE date = ? AND status = ? AND start_min > ? AND start_min <= ?', [$today, ST_PREVUE, $from - 1, $to]) as $t) {
        $in = (int) $t['start_min'] - $nowMin;
        $n += notify('enseignant', (int) $t['teacher_id'], "Séance d'essai " . ($in <= 1 ? 'maintenant' : "dans $in min") . ' : ' . $t['name'], $t['course_label'] . ' à ' . hm((int) $t['start_min']) . ' (' . heure_ref() . ').', 'index.php?p=prof#es' . $t['id'], 'rap-t' . $t['id']);
        if ($t['student_id'] && ($fid = (int) val('SELECT family_id FROM students WHERE id = ?', [$t['student_id']]))) $n += notify('famille', $fid, "Séance d'essai " . ($in <= 1 ? 'maintenant' : "dans $in min"), $t['course_label'] . '. Ouvrez l\'application pour rejoindre le cours.', 'index.php?p=famille', 'rap-t' . $t['id']);
    }
    // les appareils qui n'ont pas répondu tout à l'heure sont réveillés à nouveau
    foreach (rows('SELECT DISTINCT s.* FROM push_subs s JOIN push_queue q ON q.sub_id = s.id WHERE q.delivered_at IS NULL AND q.created_at > ? AND q.created_at < ?', [gmdate('Y-m-d H:i:s', $now - 3600), gmdate('Y-m-d H:i:s', $now - 240)]) as $s) push_wake($s);
    return $n;
}
/** Heure du cours dans le fuseau de la famille (d'après son numéro de téléphone), sinon heure de l'institut. */
function hm_family(int $startMin, array $s): string
{
    $tel = (string) val('SELECT phone FROM families WHERE id = ?', [(int) $s['family_id']]);
    $off = $tel !== '' ? offset_vs_ref(tz_from_tel($tel), $s['date']) : 0;
    if (!$off) return hm($startMin) . " (" . heure_ref() . ")";
    return hm((($startMin + $off) % 1440 + 1440) % 1440) . ' (votre heure)';
}
