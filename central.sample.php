<?php
// Mode « plusieurs instituts » : copiez ce fichier sous le nom central.php (hors du dossier public) puis remplissez-le.
// Ne le mettez jamais dans le dépôt : il contient la clé maître et le mot de passe de la base centrale.
return [
    // Base centrale : une base à part, créée dans cPanel, qui contient seulement la liste des instituts.
    'db' => [
        'driver'   => 'mysql',
        'host'     => 'localhost',
        'name'     => 'cpaneluser_central',
        'user'     => 'cpaneluser_central',
        'password' => '',
    ],
    // Votre domaine : un institut « nom » est servi à nom.yesmou.com
    'domain' => 'yesmou.com',
    'scheme' => 'https',
    // Clé maître : php bin/yesmou.php central:cle   (64 caractères). Gardez-en une copie dans votre coffre de mots de passe :
    // sans elle, les mots de passe de bases enregistrés sont illisibles.
    'master_key' => '',
    // Où se trouvent les dossiers de fichiers des instituts (hors du dossier public). Par défaut : storage/ de l'application.
    // 'storage_root' => '/home/VOTRE_COMPTE/yesmou-data',
];
