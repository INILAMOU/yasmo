# Yasmo (يسمو)

Application de gestion pour petits instituts en ligne : demandes d'inscription, enseignants et disponibilités, planning, séances,
forfaits et paiements, salaires, espaces enseignant et famille, messages WhatsApp prêts à envoyer.

PHP 8.1+, MariaDB (SQLite pour les tests), sans framework. Chaque institut règle son identité (nom, logo, couleurs, devise, fuseau,
vocabulaire, messages) dans **Paramètres → Identité** ; la marque Yasmo n'apparaît que sur les écrans du produit.

## État

Phase 1 de la feuille de route : base nettoyée, une seule installation par base. Prochaines phases : modules activables (2),
une base par institut (4), français / anglais (3). Voir `docs/`.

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

`docs/marque/CHARTE.md` et `tokens.json` ; fichiers dans `public/assets/yasmo/`, à utiliser tels quels.
