<?php
/*
 * Modules : des fonctions que chaque institut active ou désactive lui-même (Paramètres > Modules).
 * Un seul endroit décide : module_on(). Quand un module est coupé, ses pages, ses actions, ses menus et ses champs
 * disparaissent, et le serveur refuse l'accès même par une adresse tapée à la main (can_page / can_act).
 * Les données déjà saisies ne sont jamais effacées : réactiver le module les retrouve.
 */
const MODULES = [
    'groupes'  => ['Groupes (binôme et collectif)', 'Cours à deux ou en petit groupe : formation des groupes, séances partagées, rapport commun. Désactivé : seuls les cours individuels sont proposés.'],
    'essais'   => ['Séances d\'essai', 'Séance d\'essai avant l\'inscription, avec son rapport et sa case dans le formulaire.'],
    'salaires' => ['Salaires des enseignantes', 'Calcul mensuel de ce que l\'institut doit à chaque enseignante, taux par matière, clôture du mois.'],
    'tickets'  => ['Tickets', 'Les enseignantes et les familles signalent un problème, l\'administration répond dans l\'application.'],
    'roles'    => ['Postes et droits', 'Plusieurs administrateurs avec des droits différents (secrétaire, comptable…). Désactivé : chaque compte administrateur a tous les droits.'],
];
/** Pages de l'administration, onglets de Paramètres et actions rattachés à un module. */
const MODULE_PAGES = [
    'groupes' => ['groupes'], 'essais' => ['essais'], 'salaires' => ['salaires', 'versements'], 'tickets' => ['tickets'],
];
const MODULE_TABS = ['remuneration' => 'salaires'];
const MODULE_ACTS = [
    'groupes' => ['dem_group_new', 'enr_group_join', 'enr_group_start', 'group_zoom', 'group_status', 'group_leave', 'group_add'],
    'essais' => ['trial_save', 'trial_report', 'trial_unmark', 'trial_status', 'trial_partner', 'trial_paid', 'trial_course', 'trial_delete'],
    'salaires' => ['payroll_close', 'payroll_reopen', 'pay_save', 'pay_apply_all'],
    'tickets' => ['ticket_reply', 'ticket_assign'],
    'roles' => ['admin_role', 'role_save', 'role_delete'],
];

/** Modèles de message propres à un module : cachés dans Paramètres quand le module est coupé. */
const MODULE_TEMPLATES = ['groupes' => ['pas_groupe', 'changement_groupe'], 'hors_dispo' => ['proposition_hors_dispo'], 'essais' => ['essai', 'essai_tarif', 'essai_report'], 'tickets' => []];
function module_template_hidden(string $k): bool
{
    foreach (MODULE_TEMPLATES as $m => $ks) if (in_array($k, $ks, true) && ($m === 'hors_dispo' ? !PLUS_TARD_HORS_DISPO : !module_on($m))) return true;
    return false;
}
/** Fonctions reportées à plus tard : le code reste, mais l'écran ne les propose pas. Passer à true pour les remettre. */
defined('PLUS_TARD_HORS_DISPO') || define('PLUS_TARD_HORS_DISPO', false);       // créneau hors des disponibilités : la famille choisit d'abord une option
defined('PLUS_TARD_REPRISE_RETRO') || define('PLUS_TARD_REPRISE_RETRO', false); // reprise de cours enregistrée avec une date passée
function module_on(string $k): bool { return !isset(MODULES[$k]) || setting('module_' . $k, '1') === '1'; }
function modules_state(): array { $o = []; foreach (MODULES as $k => $_) $o[$k] = module_on($k); return $o; }

/** Module dont dépend une page (ou un onglet de Paramètres), null si la page est toujours disponible. */
function module_of_page(string $sub, string $tab = ''): ?string
{
    $sub = str_replace('-', '_', $sub ?: 'dash');
    if ($sub === 'parametres') return MODULE_TABS[$tab] ?? null;
    foreach (MODULE_PAGES as $m => $pages) if (in_array($sub, $pages, true)) return $m;
    return null;
}
function module_of_act(string $act): ?string
{
    foreach (MODULE_ACTS as $m => $acts) if (in_array($act, $acts, true)) return $m;
    return null;
}
function page_module_ok(string $sub, string $tab = ''): bool
{
    $m = module_of_page($sub, $tab);
    return $m === null || module_on($m);
}
function act_module_ok(string $act): bool
{
    $m = module_of_act($act);
    return $m === null || module_on($m);
}

/** Types de cours proposés : sans le module Groupes, seulement « Individuel ». Les types des données existantes restent lisibles. */
function types_actifs(): array { return module_on('groupes') ? TYPES : ['Individuel']; }
function types_actifs_options(): array { $o = []; foreach (types_actifs() as $t) $o[$t] = type_label($t); return $o; }
/** Champs cachés qui conservent les types de cours désactivés déjà choisis : un enregistrement n'efface rien. */
function types_keep_hidden(string $name, array $selected): string
{
    $h = '';
    foreach (array_diff(TYPES, types_actifs()) as $t) if (in_array($t, $selected, true)) $h .= '<input type="hidden" name="' . e($name) . '[]" value="' . e($t) . '">';
    return $h;
}
