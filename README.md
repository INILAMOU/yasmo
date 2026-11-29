# virtualInstitut — application de gestion de l'Institut El Anis

Code de l'application (PHP 8.1+, MariaDB, sans framework). Notice complète : [LISEZMOI.md](LISEZMOI.md).

## Versions et mise à jour

Chaque nouvelle version est publiée sur la branche `main`, avec son numéro dans `app/bootstrap.php` (`APP_VERSION`)
et la liste des nouveautés dans le message de publication.
Sur l'hébergement : **Paramètres → Mise à jour → Vérifier**, puis **Installer la dernière version**
(une sauvegarde de la base et des fichiers est faite avant ; retour à une version précédente possible).

Le dépôt ne contient jamais `config.php` ni les données (`storage/`).
