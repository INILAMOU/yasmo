<?php
/*
 * Droits d'accès de l'administration par poste (Directrice, Secrétaire, Comptable…).
 * Chaque domaine : 0 aucun accès, 1 consultation, 2 modification. Tout ce qui n'est pas listé ici est réservé à la Directrice.
 * La vérification se fait côté serveur, à chaque page et à chaque action (pas seulement en cachant le menu).
 */
const PERM_DOMAINS = [
    'demandes' => 'Demandes et essais', 'planning' => 'Planning et séances', 'eleves' => 'Élèves, familles et inscriptions',
    'finances' => 'Forfaits et paiements', 'salaires' => 'Salaires et comptes bancaires', 'enseignantes' => 'Enseignantes et candidatures',
    'absences' => 'Absences et changements', 'supports' => 'Supports de cours et vidéos d\'aide', 'messages' => 'Modèles de messages WhatsApp',
    'parametres' => 'Paramètres (catalogue, tarifs, réglages)', 'comptes' => 'Comptes administrateurs', 'maj' => 'Sauvegardes et import de données',
    'journal' => 'Journal', 'tickets' => 'Tickets (problèmes signalés)',
];
const PERM_LEVELS = [0 => 'Aucun accès', 1 => 'Consultation', 2 => 'Modification'];
/** Page de l'administration → [domaine, niveau minimum]. null = ouvert à tous les postes. */
const PAGE_DOMAIN = [
    'dash' => null, 'confirmer' => null,
    'demandes' => ['demandes', 1], 'essais' => ['demandes', 1], 'nouveau' => ['demandes', 2], 'recherche' => ['demandes', 2], 'inscrire' => ['demandes', 2], 'saisie' => ['demandes', 2],
    'planning' => ['planning', 1], 'seance' => ['planning', 1], 'pointees' => ['planning', 1],
    'eleves' => ['eleves', 1], 'famille' => ['eleves', 1], 'inscription' => ['eleves', 1], 'groupes' => ['eleves', 1],
    'forfaits' => ['finances', 1], 'salaires' => ['salaires', 1], 'versements' => ['salaires', 2],
    'enseignantes' => ['enseignantes', 1], 'enseignant' => ['enseignantes', 1], 'tester' => ['enseignantes', 1], 'candidatures' => ['enseignantes', 1],
    'absences' => ['absences', 1], 'creneaux' => ['absences', 1], 'tickets' => ['tickets', 1], 'configuration' => ['parametres', 2], 'importer' => ['maj', 2], 'parametres' => 'tab',
];
/** Onglets de Paramètres. null = ouvert à tous (Comptes : sa propre sécurité ; la gestion des comptes est vérifiée à part). */
const TAB_DOMAIN = [
    'identite' => 'parametres', 'listes' => 'parametres', 'catalogue' => 'parametres', 'tarifs' => 'parametres', 'reglages' => 'parametres', 'modules' => 'parametres', 'sources' => 'parametres', 'remuneration' => 'salaires',
    'messages' => 'messages', 'supports' => 'supports', 'comptes' => null, 'journal' => 'journal', 'numeros' => 'eleves',
    'maj' => 'maj',
];
/** Actions libres : sa propre session et sa propre sécurité, ou le simple suivi d'un message envoyé. */
const ACT_FREE = ['reauth', 'device_revoke', 'devices_revoke_others', 'msg_track', 'msg_untrack', 'totp_start', 'totp_confirm', 'totp_cancel', 'totp_disable', 'totp_recovery', 'admin_password'];
/** Action → domaine (niveau « modification » exigé). */
const ACT_DOMAIN = [
    'demandes' => ['req_newcode', 'dem_choice', 'dem_hold_extend', 'dem_hold_release', 'dem_back', 'dem_recalc', 'dem_group_new', 'dem_to_indiv', 'dem_validate', 'dem_refuse', 'dem_classer', 'dem_reopen', 'dem_delete', 'dem_update', 'dem_new', 'offer_create',
        'trial_save', 'trial_report', 'trial_unmark', 'trial_status', 'trial_partner', 'trial_paid', 'trial_course', 'trial_delete', 'search_run', 'search_clear', 'search_use', 'enr_direct', 'fam_propose', 'fam_validate', 'fam_back'],
    'absences' => ['famchg_decide', 'slotreq_decide', 'abs_teacher', 'abs_closure', 'absreq_accept', 'absreq_refuse', 'abs_student', 'abs_delete'],
    'finances' => ['pkg_pay', 'pkg_price', 'enr_package', 'pkg_edit', 'pkg_delete', 'pay_edit', 'pay_delete', 'enr_unpaid', 'enr_renew', 'enr_renew_remind'],
    'eleves' => ['enr_slots', 'enr_group_join', 'enr_group_start', 'group_zoom', 'group_status', 'enr_teacher', 'enr_teacher_new', 'enr_teacher_search', 'student_delete', 'group_leave', 'group_add', 'enr_delete',
        'enr_zoom', 'enr_pause', 'enr_resume', 'enr_status', 'phone_restore', 'student_add', 'student_save', 'family_save', 'family_merge', 'student_move', 'family_code'],
    'planning' => ['sess_unreport', 'sched_generate', 'sess_status', 'sess_unmark', 'sess_report_edit', 'sess_report', 'sess_fix'],
    'enseignantes' => ['teacher_delete', 'cand_accept', 'cand_note', 'cand_refuse', 'profreq_accept', 'profreq_refuse', 'teacher_save', 'teacher_code', 'dispo_add', 'dispo_edit', 'dispo_del'],
    'salaires' => ['payroll_close', 'payroll_reopen', 'pay_save', 'pay_apply_all'],
    'supports' => ['support_add', 'support_del'],
    'parametres' => ['course_add', 'prices_save', 'settings_save', 'wizard_save', 'identity_logos', 'identity_colors', 'identity_region', 'lists_save', 'catalogue_apply', 'modules_save'],
    'messages' => ['template_save', 'pack_apply'],
    'tickets' => ['ticket_reply', 'ticket_assign'],
    'comptes' => ['admin_add', 'admin_toggle', 'admin_2fa_reset', 'admin_role'],
    'maj' => ['demo_fill', 'import_std', 'data_reset'],
];
/** Postes proposés à l'installation (modifiables ensuite, sauf la Directrice). */
function default_roles(): array
{
    $all = fn(int $l) => array_fill_keys(array_keys(PERM_DOMAINS), $l);
    return [
        ['Directrice', $all(2), 1, 1],
        ['Secrétaire', ['demandes' => 2, 'planning' => 2, 'eleves' => 2, 'finances' => 1, 'absences' => 2, 'messages' => 2, 'enseignantes' => 1, 'supports' => 1, 'tickets' => 2] + $all(0), 1, 0],
        ['Comptable', ['finances' => 2, 'salaires' => 2, 'eleves' => 1, 'planning' => 1, 'enseignantes' => 1, 'tickets' => 2] + $all(0), 1, 0],
        ['Responsable pédagogique', ['enseignantes' => 2, 'planning' => 2, 'absences' => 2, 'supports' => 2, 'eleves' => 1, 'demandes' => 1, 'tickets' => 2] + $all(0), 1, 0],
        ['Assistante administrative', ['planning' => 1, 'demandes' => 1, 'absences' => 1, 'eleves' => 1, 'enseignantes' => 1, 'tickets' => 1] + $all(0), 0, 0],
        ['Lecture seule', ['parametres' => 0, 'comptes' => 0, 'maj' => 0] + $all(1), 0, 0],
    ];
}
function seed_roles(): void
{
    if (!(int) val('SELECT COUNT(*) FROM admin_roles')) foreach (default_roles() as [$n, $p, $c, $d]) insert('admin_roles', ['name' => $n, 'perms' => json_encode($p), 'contacts' => $c, 'is_director' => $d, 'created_at' => now_utc()]);
    $dir = (int) val('SELECT id FROM admin_roles WHERE is_director = 1 ORDER BY id LIMIT 1');
    q('UPDATE admins SET role_id = ? WHERE role_id IS NULL', [$dir]);
}

/** Poste d'un administrateur (Directrice si non renseigné : comptes antérieurs aux postes). */
function admin_role(?int $adminId = null): array
{
    $adminId ??= (int) (user()['id'] ?? 0);
    if (isset($GLOBALS['_role_cache'][$adminId])) return $GLOBALS['_role_cache'][$adminId];
    if (!module_on('roles')) return $GLOBALS['_role_cache'][$adminId] = ['id' => 0, 'name' => 'Administrateur', 'perms' => '{}', 'p' => [], 'contacts' => 1, 'is_director' => 1];
    $r = row('SELECT r.* FROM admins a LEFT JOIN admin_roles r ON r.id = a.role_id WHERE a.id = ?', [$adminId]);
    if (!$r || !$r['id']) $r = ['id' => 0, 'name' => 'Directrice', 'perms' => '{}', 'contacts' => 1, 'is_director' => 1];
    $r['p'] = json_decode((string) $r['perms'], true) ?: [];
    return $GLOBALS['_role_cache'][$adminId] = $r;
}
function rights_reset_cache(): void { $GLOBALS['_role_cache'] = []; }
function is_director(?int $adminId = null): bool { return (int) admin_role($adminId)['is_director'] === 1; }
function perm(string $domain, ?int $adminId = null): int
{
    if (role() !== 'admin' && $adminId === null) return 0;
    $r = admin_role($adminId);
    return (int) $r['is_director'] ? 2 : (int) ($r['p'][$domain] ?? 0);
}
function can(string $domain, int $level = 1, ?int $adminId = null): bool { return perm($domain, $adminId) >= $level; }
function can_contacts(?int $adminId = null): bool
{
    if (role() !== 'admin' && $adminId === null) return true;   // enseignantes et familles : non concernées
    $r = admin_role($adminId);
    return (int) $r['is_director'] || (int) $r['contacts'];
}
/** [domaine, niveau] exigé pour une page (et un onglet de Paramètres). null = ouvert. false = réservé à la Directrice. */
function page_rule(string $sub, string $tab = ''): array|null|false
{
    $sub = str_replace('-', '_', $sub ?: 'dash');
    if (!array_key_exists($sub, PAGE_DOMAIN)) return false;
    $r = PAGE_DOMAIN[$sub];
    if ($r === 'tab') {
        $tab = $tab ?: 'catalogue';
        if (!array_key_exists($tab, TAB_DOMAIN)) return false;
        return TAB_DOMAIN[$tab] === null ? null : [TAB_DOMAIN[$tab], 1];
    }
    return $r;
}
function can_page(string $sub, string $tab = '', ?int $adminId = null): bool
{
    if (!page_module_ok($sub, $tab)) return false;   // module désactivé par l'institut : page fermée pour tous les postes
    if (is_director($adminId)) return true;
    $r = page_rule($sub, $tab);
    return $r === null || ($r !== false && can($r[0], $r[1], $adminId));
}
/** Domaine d'un lien de l'application (index.php?p=admin/…&t=…) : pour filtrer le tableau de bord et les notifications. */
function link_allowed(string $link, ?int $adminId = null): bool
{
    parse_str((string) parse_url(html_entity_decode($link), PHP_URL_QUERY), $q);
    $p = (string) ($q['p'] ?? 'admin');
    if (!str_starts_with($p, 'admin')) return true;
    return can_page(substr($p, 6) ?: 'dash', (string) ($q['t'] ?? ''), $adminId);
}
function act_domain(string $act): ?string
{
    foreach (ACT_DOMAIN as $d => $acts) if (in_array($act, $acts, true)) return $d;
    return null;
}
function can_act(string $act): bool
{
    if (!act_module_ok($act)) return false;
    if (in_array($act, ACT_FREE, true) || is_director()) return true;
    $d = act_domain($act);
    return $d !== null && can($d, 2);
}
/** Le poste ne peut que consulter cette page : les boutons d'action sont désactivés (le serveur refuse de toute façon). */
function page_read_only(string $sub, string $tab = ''): bool
{
    if (is_director()) return false;
    $r = page_rule($sub, $tab);
    return is_array($r) && perm($r[0]) < 2;
}
/** Numéro affiché selon le droit « coordonnées » : masqué sauf les 2 derniers chiffres. */
function tel_show(?string $tel): string
{
    $tel = (string) $tel;
    if ($tel === '' || can_contacts()) return $tel;
    $d = preg_replace('/\D/', '', $tel);
    return (str_starts_with($tel, '+') ? '+' : '') . substr($d, 0, min(3, max(0, strlen($d) - 2))) . ' ••• ' . substr($d, -2);
}

/** Masque les numéros de téléphone écrits dans un texte (journal) pour un poste sans le droit « coordonnées ». */
function mask_phones_in_text(string $t): string
{
    if (can_contacts()) return $t;
    return preg_replace_callback('/\+?\d[\d .\-]{6,}\d/', fn($m) => tel_show($m[0]), $t);
}

/* ---------- gestion des postes (Directrice) ---------- */
function role_save(?int $id, string $name, array $levels, bool $contacts): int
{
    if (!is_director()) throw new RuntimeException('Seule la Directrice peut modifier les postes.');
    $name = trim($name);
    if (mb_strlen($name) < 2) throw new RuntimeException('Donnez un nom au poste.');
    if (val('SELECT 1 FROM admin_roles WHERE name = ? AND id <> ?', [$name, (int) $id])) throw new RuntimeException('Un poste porte déjà ce nom.');
    $p = [];
    foreach (PERM_DOMAINS as $k => $_) $p[$k] = max(0, min(2, (int) ($levels[$k] ?? 0)));
    if ($id) {
        $r = row('SELECT * FROM admin_roles WHERE id = ?', [$id]);
        if (!$r) throw new RuntimeException('Poste introuvable.');
        if ((int) $r['is_director']) { update('admin_roles', $id, ['name' => $name]); audit('poste_renomme', $name); return $id; }   // la Directrice garde tous les droits
        update('admin_roles', $id, ['name' => $name, 'perms' => json_encode($p), 'contacts' => $contacts ? 1 : 0]);
        rights_reset_cache();
        audit('poste_modifie', $name . ' · ' . implode(', ', array_map(fn($k, $l) => PERM_DOMAINS[$k] . ' ' . mb_strtolower(PERM_LEVELS[$l]), array_keys(array_filter($p)), array_filter($p))));
        return $id;
    }
    $id = insert('admin_roles', ['name' => $name, 'perms' => json_encode($p), 'contacts' => $contacts ? 1 : 0, 'is_director' => 0, 'created_at' => now_utc()]);
    audit('poste_cree', $name);
    return $id;
}
function role_delete(int $id): void
{
    if (!is_director()) throw new RuntimeException('Seule la Directrice peut supprimer un poste.');
    $r = row('SELECT * FROM admin_roles WHERE id = ?', [$id]);
    if (!$r) throw new RuntimeException('Poste introuvable.');
    if ((int) $r['is_director']) throw new RuntimeException('Le poste Directrice ne peut pas être supprimé.');
    if ((int) val('SELECT COUNT(*) FROM admins WHERE role_id = ?', [$id])) throw new RuntimeException('Des administrateurs ont encore ce poste : changez-les de poste d\'abord.');
    q('DELETE FROM admin_roles WHERE id = ?', [$id]);
    audit('poste_supprime', (string) $r['name']);
}
/** Attribue un poste. Règles : pas son propre poste ; seule une Directrice nomme ou retire une Directrice ; il reste au moins une Directrice active. */
function admin_set_role(int $adminId, int $roleId): void
{
    $me = (int) user()['id'];
    if ($adminId === $me) throw new RuntimeException('Vous ne pouvez pas changer votre propre poste.');
    $role = row('SELECT * FROM admin_roles WHERE id = ?', [$roleId]);
    if (!$role) throw new RuntimeException('Poste introuvable.');
    $wasDir = is_director($adminId);
    if (((int) $role['is_director'] || $wasDir) && !is_director()) throw new RuntimeException('Seule une Directrice peut nommer ou changer une Directrice.');
    if ($wasDir && !(int) $role['is_director'] && (int) val('SELECT COUNT(*) FROM admins a JOIN admin_roles r ON r.id = a.role_id WHERE r.is_director = 1 AND a.active = 1 AND a.id <> ?', [$adminId]) < 1) throw new RuntimeException('Il doit rester au moins une Directrice active.');
    update('admins', $adminId, ['role_id' => $roleId]);
    rights_reset_cache();
    audit('poste_attribue', val('SELECT email FROM admins WHERE id = ?', [$adminId]) . ' → ' . $role['name']);
}
