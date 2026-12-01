<?php
/** Chiffrement des secrets enregistrés en base (clé dérivée de app_key). */
function secret_key(): string { return hash('sha256', 'secret|' . (string) config('app_key'), true); }
function secret_encrypt(string $plain): string { return seal($plain, secret_key()); }
function secret_decrypt(?string $enc): string { return unseal($enc, secret_key()); }
