<?php
/* Mise en place des données d'un nouvel institut (tables, réglages de départ, premier compte). S'exécute dans le processus de CET institut. */

function provision_install(array $o): void
{
    $driver = config('db')['driver'] ?? 'mysql';
    foreach (schema_sql($driver) as $sql) {
        try { db()->exec($sql); } catch (PDOException $e) { if (!str_contains($e->getMessage(), 'Duplicate key name')) throw $e; }
    }
    $pack = isset(MESSAGE_PACKS[$o['pack'] ?? '']) ? (string) $o['pack'] : 'neutre';
    set_setting('pack_messages', $pack);
    seed_defaults();
    if (isset(CATALOGUES[$o['catalogue'] ?? '']) && !val('SELECT COUNT(*) FROM subjects')) apply_catalogue((string) $o['catalogue']);
    set_setting('nom_institut', mb_substr(trim((string) ($o['nom'] ?? '')), 0, 120));
    if (isset(TZ_VILLES[$o['fuseau'] ?? ''])) set_setting('fuseau_institut', (string) $o['fuseau']);
    set_setting('devise_eleves', mb_substr(trim((string) ($o['devise'] ?? '')), 0, 8));
    foreach (BRAND_DEFAUT as $k => $v) set_setting($k, $v);
    $email = mb_strtolower(trim((string) $o['admin_email']));
    if (!val('SELECT COUNT(*) FROM admins WHERE email = ?', [$email]))
        insert('admins', ['email' => $email, 'name' => trim((string) $o['admin_nom']), 'password_hash' => password_hash((string) $o['admin_pass'], PASSWORD_DEFAULT), 'created_at' => now_utc()]);
    seed_roles();   // premier compte : Directeur
    set_setting('schema_version', (string) SCHEMA_VERSION);
    foreach (['justificatifs', 'backups', 'logs', 'sessions'] as $d) if (!is_dir(STORAGE . "/$d")) mkdir(STORAGE . "/$d", 0750, true);
    file_put_contents(STORAGE . '/installed.lock', date('c'));
}
