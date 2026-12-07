# Yesmou (يسمو)

Application de gestion pour petits instituts en ligne : demandes d'inscription, enseignants et disponibilités, planning, séances,
forfaits et paiements, salaires, espaces enseignant et famille, messages WhatsApp prêts à envoyer.

PHP 8.1+, MariaDB (SQLite pour les tests), sans framework. Chaque institut règle son identité (nom, logo, couleurs, devise, fuseau,
vocabulaire, messages) dans **Paramètres → Identité** ; la marque Yesmou n'apparaît que sur les écrans du produit.

## État

Phase 2 de la feuille de route : modules activables. Chaque institut active ou coupe lui-même, dans **Paramètres → Modules**,
les groupes (binôme et collectif, actif par défaut), les séances d'essai, les salaires, les tickets et les postes et droits.
Un module coupé disparaît des menus, des formulaires et des messages, et le serveur refuse l'accès même par une adresse tapée
à la main ; les données saisies ne sont jamais effacées. Tout passe par `app/modules.php` (`module_on()`).
Deux fonctions reportées à plus tard sont coupées par les drapeaux `PLUS_TARD_HORS_DISPO` et `PLUS_TARD_REPRISE_RETRO`.
Prochaines phases : une base par institut (4), français / anglais (3). Voir `docs/`.

## Installer (installation unique)

1. Créer une base MariaDB et envoyer le contenu du dépôt (le dossier `public/` est la racine web).
2. Ouvrir `install.php` : nom de l'institut, fuseau, devise, catalogue de départ, jeu de messages, compte directeur.
3. Tâches cron : `php cron.php` chaque nuit (sauvegarde) ; `php cron.php rappels` toutes les 5 minutes (rappels de cours).

## Tests

```
php tests/run.php        # tests complets (base SQLite temporaire)
php tests/demo_check.php # données de démonstration
```

Le dépôt ne contient jamais `config.php` ni les données (`storage/`).

## Marque

`docs/marque/CHARTE.md` et `tokens.json` ; fichiers dans `public/assets/yesmou/`, à utiliser tels quels.

## Plusieurs instituts

Une base de données par institut, un même code, une adresse par institut (`nom.votredomaine.com`) : voir `docs/multi-instituts.md`. Sans `central.php`, l'application fonctionne comme avant, pour un seul institut.
