<?php
/* Listes réglables par l'institut (Paramètres → Listes) : moments de la journée du formulaire, moyens de paiement,
   niveaux, publics, noms affichés des types de cours, mot utilisé pour les enseignants. */

const TYPES = ['Individuel', 'Binôme', 'Collectif'];          // clés internes (calculs, tarifs, groupes) : jamais renommées
const GENRES = ['Féminin', 'Masculin'];
const NIVEAUX_DEFAUT = ['Débutant', 'Intermédiaire', 'Avancé'];
const PUBLICS_DEFAUT = ['Enfants', 'Adolescents', 'Adultes'];
const MODES_DEFAUT = ['Virement', 'PayPal', 'Carte bancaire', 'Espèces', 'Autre'];
/** Moments de la journée proposés dans les formulaires : [clé, libellé, début, fin (minutes, heure de l'élève), actif]. */
const PLAGES_DEFAUT = [['tot', 'Tôt le matin', 360, 480, true], ['matin', 'Matin', 480, 720, true], ['midi', 'Midi', 720, 840, true],
    ['aprem', 'Après-midi', 840, 1020, true], ['fin', "Fin d'après-midi", 1020, 1140, true], ['soir', 'Soirée', 1140, 1320, true]];
/** Mot utilisé pour les enseignants : [singulier, pluriel, genre]. */
const TERMES_ENSEIGNANT = ['enseignant' => ['enseignant', 'enseignants', 'm'], 'enseignante' => ['enseignante', 'enseignantes', 'f'],
    'professeur' => ['professeur', 'professeurs', 'm'], 'professeure' => ['professeure', 'professeures', 'f'],
    'formateur' => ['formateur', 'formateurs', 'm'], 'formatrice' => ['formatrice', 'formatrices', 'f']];

function json_list(string $k, array $default): array
{
    $v = json_decode((string) setting($k, ''), true);
    return is_array($v) && $v ? array_values($v) : $default;
}
function niveaux(): array { return json_list('niveaux', NIVEAUX_DEFAUT); }
function publics(): array { return json_list('publics', PUBLICS_DEFAUT); }
function modes_paiement(): array { return json_list('moyens_paiement', MODES_DEFAUT); }
function niveau_defaut(): string { return niveaux()[0]; }
/** Public d'après l'âge : 1er public (enfants) avant 12 ans, 2e (adolescents) avant 18 ans, sinon le dernier. */
function public_for_age(int $age, ?string $default = null): ?string
{
    $p = publics();
    if ($age <= 0) return $default;
    if ($age < 12) return $p[0];
    if ($age < 18) return $p[min(1, count($p) - 1)];
    return $p[count($p) - 1];
}
/** Nom affiché d'un type de cours (la clé interne ne change jamais). */
function type_label(?string $t): string
{
    static $l = null;
    $l ??= (json_decode((string) setting('types_libelles', ''), true) ?: []);
    return (string) (($l[$t] ?? '') !== '' ? $l[$t] : $t);
}
/** Types de cours pour une liste déroulante : clé interne → nom affiché. */
function type_options(): array { $o = []; foreach (TYPES as $t) $o[$t] = type_label($t); return $o; }
/** Moments actifs : clé → [libellé, début, fin]. */
function plages(bool $all = false): array
{
    $out = [];
    foreach (json_list('plages_horaires', PLAGES_DEFAUT) as $p) if ($all || !empty($p[4])) $out[(string) $p[0]] = [(string) $p[1], (int) $p[2], (int) $p[3]];
    return $out;
}

/** Heure souhaitée par défaut (minutes) quand une demande n'en donne pas ; journée « entière » d'un jour coché sans précision. */
function heure_defaut(): int { return (int) setting('heure_souhaitee_defaut', '1080'); }
function journee(): array { return [(int) setting('journee_debut', '360'), (int) setting('journee_fin', '1320')]; }

/* ---------- vocabulaire ---------- */
function terme(): array { return TERMES_ENSEIGNANT[(string) setting('terme_enseignant', 'enseignant')] ?? TERMES_ENSEIGNANT['enseignant']; }
function terme_f(): bool { return terme()[2] === 'f'; }
/**
 * Le mot choisi pour les enseignants, dans la forme demandée :
 *  's' enseignant · 'p' enseignants · 'S' / 'P' avec majuscule · 'le' l'enseignant / le professeur / la formatrice · 'Le' idem avec majuscule
 *  'un' un enseignant / une professeure · 'du' de l'enseignant / du professeur / de la formatrice · 'au' à l'enseignant / au professeur / à la formatrice
 *  'aucun' aucun enseignant / aucune formatrice · 'ce' cet enseignant / ce professeur / cette formatrice
 */
function ens(string $form = 's'): string
{
    [$s, $p, $g] = terme();
    $v = (bool) preg_match('/^[aeiouhéè]/u', $s);
    $f = $g === 'f';
    $r = match (strtolower($form)) {
        's' => $s, 'p' => $p,
        'le' => $v ? "l'$s" : ($f ? "la $s" : "le $s"),
        'les' => "les $p",
        'un' => ($f ? 'une ' : 'un ') . $s,
        'du' => $v ? "de l'$s" : ($f ? "de la $s" : "du $s"),
        'au' => $v ? "à l'$s" : ($f ? "à la $s" : "au $s"),
        'aucun' => ($f ? 'aucune ' : 'aucun ') . $s,
        'ce' => ($f ? 'cette ' : ($v ? 'cet ' : 'ce ')) . $s,
        default => $s,
    };
    return ctype_upper($form[0]) ? mb_strtoupper(mb_substr($r, 0, 1)) . mb_substr($r, 1) : $r;
}
/** Accord avec le mot choisi : ens_e() = « e » au féminin, « » au masculin (« payé » . ens_e()). */
function ens_e(): string { return terme_f() ? 'e' : ''; }
/** Pronom : « elle » / « il » (majuscule : 'Elle'). */
function ens_il(bool $cap = false): string { $w = terme_f() ? 'elle' : 'il'; return $cap ? ucfirst($w) : $w; }

/* ---------- titres dans les messages ---------- */
function teacher_titles(): array
{
    $pack = MESSAGE_PACKS[(string) setting('pack_messages', 'neutre')] ?? MESSAGE_PACKS['neutre'];
    return array_column($pack['titres'], 0);
}
function title_is_male(string $t): bool
{
    foreach (MESSAGE_PACKS as $p) foreach ($p['titres'] as [$n, $g]) if ($n === $t) return $g === 'm';
    return false;
}

/* ---------- vocabulaire appliqué aux pages ---------- */
/**
 * Remplace, dans le texte d'une page HTML, « enseignant(e)(s) » et ses déterminants (l', une, cette, aucune, de l'…)
 * par le mot choisi dans Paramètres → Listes, accordé (« la formatrice », « un professeur », « de l'enseignante »).
 * Les identifiants techniques (adresses ?p=admin/enseignant, noms de champs indicatif_enseignants…) ne sont pas touchés.
 */
function vocab(string $html): string
{
    // Zones laissées telles quelles : <!--novocab--> … <!--/novocab--> (choix du mot, textes de messages en cours de modification).
    if (str_contains($html, '<!--novocab-->')) {
        $parts = preg_split('/(<!--novocab-->.*?<!--\/novocab-->)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        return implode('', array_map(fn($x) => str_starts_with($x, '<!--novocab-->') ? $x : vocab($x), $parts));
    }
    [$s, $p, $g] = terme();
    $f = $g === 'f';
    $vow = (bool) preg_match('/^[aeiouhéè]/u', $s);
    return preg_replace_callback(
        "/(?<![\\w\\/=_\\-%.])(aucune |aucun |de l'|à l'|l'|d'|une |un |cette |cet |ce |son |sa |nouvelle |nouvel )?(enseignant)(\\(e\\)s|\\(e\\)|es|e|s)?(?![\\w&=_\\-])/iu",
        function ($m) use ($s, $p, $f, $vow) {
            $det = mb_strtolower($m[1] ?? '');
            $plural = str_ends_with((string) ($m[3] ?? ''), 's');
            $w = $plural ? $p : $s;
            $out = match ($det) {
                '' => $w,
                'aucune ', 'aucun ' => ($f ? 'aucune ' : 'aucun ') . $w,
                "l'" => $vow ? "l'$w" : ($f ? "la $w" : "le $w"),
                "de l'" => $vow ? "de l'$w" : ($f ? "de la $w" : "du $w"),
                "à l'" => $vow ? "à l'$w" : ($f ? "à la $w" : "au $w"),
                "d'" => ($vow ? "d'" : 'de ') . $w,
                'une ', 'un ' => ($f ? 'une ' : 'un ') . $w,
                'cette ', 'cet ', 'ce ' => ($f ? 'cette ' : ($vow ? 'cet ' : 'ce ')) . $w,
                'son ', 'sa ' => ($vow || !$f ? 'son ' : 'sa ') . $w,
                'nouvelle ', 'nouvel ' => ($f ? 'nouvelle ' : ($vow ? 'nouvel ' : 'nouveau ')) . $w,
                default => $m[0],
            };
            $first = mb_substr($m[0], 0, 1);
            return $first !== mb_strtolower($first) ? mb_strtoupper(mb_substr($out, 0, 1)) . mb_substr($out, 1) : $out;
        },
        $html
    ) ?? $html;
}
/** Filtre de sortie : appliqué seulement aux pages HTML (pas aux justificatifs, images ou réponses JSON). */
function vocab_buffer(string $buf): string
{
    foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return $buf;
    return vocab($buf);
}

/** Moyens de paiement qui laissent une trace à fournir (tout sauf espèces et « Autre »). */
function modes_a_justificatif(): array { return array_values(array_diff(modes_paiement(), ['Espèces', 'Autre'])); }
