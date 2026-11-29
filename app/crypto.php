<?php
/** Chiffrement des secrets enregistrés en base (clé dérivée de app_key). */
function secret_key(): string { return hash('sha256', 'secret|' . (string) config('app_key'), true); }
function secret_encrypt(string $plain): string
{
    if (function_exists('sodium_crypto_secretbox')) {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 's1:' . base64_encode($n . sodium_crypto_secretbox($plain, $n, secret_key()));
    }
    $iv = random_bytes(12); $tag = '';
    $c = openssl_encrypt($plain, 'aes-256-gcm', secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'o1:' . base64_encode($iv . $tag . $c);
}
function secret_decrypt(?string $enc): string
{
    if (!$enc) return '';
    $raw = base64_decode(substr($enc, 3), true);
    if ($raw === false) return '';
    if (str_starts_with($enc, 's1:') && function_exists('sodium_crypto_secretbox_open')) {
        $out = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), secret_key());
        return $out === false ? '' : $out;
    }
    if (str_starts_with($enc, 'o1:')) return (string) openssl_decrypt(substr($raw, 28), 'aes-256-gcm', secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return '';
}
