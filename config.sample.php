<?php
// Copiez ce fichier sous le nom config.php puis remplissez les valeurs.
// install.php le fait pour vous si le dossier est accessible en écriture.
return [
    // Base de données créée dans cPanel > Bases de données MySQL
    'db' => [
        'driver'   => 'mysql',          // 'mysql' (MariaDB) en production
        'host'     => 'localhost',
        'name'     => 'cpaneluser_elanis',
        'user'     => 'cpaneluser_elanis',
        'password' => '',
    ],
    // Adresse publique de l'application, sans barre finale
    'url' => 'https://app.exemple.com',
    // Clé interne (codes d'accès) : générée à l'installation, ne pas la changer ensuite
    'app_key' => '',
    // Mettre true seulement pour diagnostiquer une erreur
    'debug' => false,
];
