<?php
/* Modèles de catalogue proposés à l'installation (et dans Paramètres → Catalogue tant qu'aucune matière n'existe).
   Matière → formations. Les tarifs restent à 0 : chaque institut fixe les siens dans Paramètres → Tarifs élèves.
   Les noms de formation sont uniques dans tout le catalogue. */

const CATALOGUES = [
    'vide' => ['label' => 'Catalogue vide', 'desc' => 'Vous créez vous-même vos matières et formations.', 'matieres' => []],
    'langues' => ['label' => 'Langues', 'desc' => 'Anglais, français, arabe, espagnol, allemand.', 'matieres' => [
        'Anglais' => ['Anglais général', 'Anglais - conversation', 'Anglais - préparation aux examens'],
        'Français' => ['Français langue étrangère', 'Français - conversation'],
        'Arabe' => ['Arabe littéraire', 'Arabe - conversation'],
        'Espagnol' => ['Espagnol'],
        'Allemand' => ['Allemand'],
    ]],
    'soutien' => ['label' => 'Soutien scolaire', 'desc' => 'Mathématiques, français, sciences, anglais, du primaire au lycée.', 'matieres' => [
        'Mathématiques' => ['Mathématiques - primaire', 'Mathématiques - collège', 'Mathématiques - lycée'],
        'Français' => ['Français - primaire', 'Français - collège', 'Français - lycée'],
        'Physique-chimie' => ['Physique-chimie - collège', 'Physique-chimie - lycée'],
        'Anglais' => ['Anglais - collège', 'Anglais - lycée'],
        'Méthodologie' => ['Aide aux devoirs', 'Méthodologie et organisation'],
    ]],
    'langues-islam' => ['label' => 'Langue arabe et sciences islamiques', 'desc' => 'Arabe, Coran, sciences islamiques, anglais, darija.', 'matieres' => [
        'Arabe' => ['Arabe', 'Nouranya'],
        'Coran' => ['Amélioration de la récitation', 'Règles du Tajwid', 'Points de sortie des lettres'],
        'Science islamique' => ['Apprentissage de la prière', 'Invocations et Adhkar', 'Histoires des prophètes et Sira', 'Les trois fondements', 'L’Unicité (Tawhid)'],
        'Anglais' => ['Anglais'],
        'Darija' => ['Darija'],
    ]],
    'musique' => ['label' => 'Musique', 'desc' => 'Instruments, chant et solfège.', 'matieres' => [
        'Piano' => ['Piano'], 'Guitare' => ['Guitare'], 'Chant' => ['Chant'], 'Solfège' => ['Solfège'], 'Violon' => ['Violon'],
    ]],
];

/** Ajoute au catalogue les matières et formations d'un modèle (celles qui existent déjà sont gardées). Renvoie le nombre de formations ajoutées. */
function apply_catalogue(string $key): int
{
    $n = 0;
    $sort = (int) val('SELECT COUNT(*) FROM subjects');
    foreach ((CATALOGUES[$key]['matieres'] ?? []) as $subject => $courses) {
        $sid = (int) val('SELECT id FROM subjects WHERE name = ?', [$subject]);
        if (!$sid) $sid = insert('subjects', ['name' => $subject, 'price_ind' => 0, 'price_bin' => 0, 'price_col' => 0, 'sort' => $sort++]);
        foreach ($courses as $j => $c) if (!val('SELECT COUNT(*) FROM courses WHERE name = ?', [$c])) { insert('courses', ['subject_id' => $sid, 'name' => $c, 'sort' => $j]); $n++; }
    }
    unset($GLOBALS['__subjects'], $GLOBALS['__courses']);   // listes en cache rechargées
    return $n;
}
