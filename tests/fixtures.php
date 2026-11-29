<?php
/* Données fictives communes aux tests : catalogue de matières et tarifs inventés. */
function test_catalogue(): void
{
    if (val('SELECT COUNT(*) FROM subjects')) return;
    $sub = ['Arabe' => [5, 4, 3.5], 'Coran' => [4, 3.5, 3], 'Science islamique' => [4, 3.5, 3], 'Anglais' => [5, 4, 3.5], 'Darija' => [5, 4, 3.5]];
    $cat = ['Arabe' => ['Arabe', 'Nouranya'], 'Coran' => ['Amélioration de la récitation', 'Règles du Tajwid', 'Points de sortie des lettres'],
        'Science islamique' => ['Apprentissage de la prière', 'Invocations et Adhkar', 'Histoires des prophètes et Sira', 'Les trois fondements', 'L’Unicité (Tawhid)'],
        'Anglais' => ['Anglais'], 'Darija' => ['Darija']];
    $i = 0;
    foreach ($sub as $name => [$a, $b, $c]) {
        $sid = insert('subjects', ['name' => $name, 'price_ind' => $a, 'price_bin' => $b, 'price_col' => $c, 'sort' => $i++]);
        foreach ($cat[$name] as $j => $f) insert('courses', ['subject_id' => $sid, 'name' => $f, 'sort' => $j]);
    }
}
