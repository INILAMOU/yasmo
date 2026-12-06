# Plusieurs instituts (une base de données par institut)

Chaque institut a sa base de données, son dossier de fichiers, sa clé secrète et son adresse (`nom.votredomaine.com`). Tous partagent le même code. Une petite base centrale liste les instituts.

Sans fichier `central.php`, l'application fonctionne comme avant : une installation, un institut (`config.php`, `public/install.php`).

## Mise en place (une seule fois)

1. **Base centrale** : dans cPanel → Bases de données MySQL, créez une base et un utilisateur pour la liste des instituts (par exemple `compte_central`).
2. **Fichier `central.php`** : copiez `central.sample.php` en `central.php`, à la racine de l'application (jamais dans le dossier public, jamais dans le dépôt). Remplissez la base centrale et le domaine. Pour la clé maître : `php bin/yesmou.php central:cle`, collez le résultat dans `master_key`, et **gardez-en une copie dans votre coffre de mots de passe** : sans elle, les mots de passe de bases enregistrés sont illisibles.
3. **Tables centrales** : `php bin/yesmou.php central:installer`.
4. **Adresses** : le dossier racine du domaine (et du sous-domaine joker, ou de chaque sous-domaine) doit être le dossier `public` de l'application. Chez le gestionnaire DNS du domaine, ajoutez un enregistrement `*` (joker) vers l'adresse du serveur, ou créez chaque sous-domaine dans cPanel.
5. **Tâches planifiées** (cPanel → Tâches cron) :
   - une fois par nuit : `php /home/COMPTE/yesmou/cron.php`
   - toutes les 5 minutes : `php /home/COMPTE/yesmou/cron.php rappels`

   Chaque institut actif est traité à son tour, dans son propre processus : la panne d'un institut ne bloque pas les autres.

## Créer un institut

1. Dans cPanel, créez une **base vide** et son utilisateur, pour cet institut seulement.
2. Lancez (le mot de passe de la base vous est demandé, saisie masquée) :

```
php bin/yesmou.php institut:creer --slug=nom --nom="Nom de l'institut" \
  --db-name=compte_nom --db-user=compte_nom \
  --admin-email=directrice@exemple.com --admin-nom="Prénom Nom" --devise=EUR
```

Options : `--fuseau=Europe/Paris`, `--catalogue=vide`, `--pack=neutre`, `--db-host=localhost`. La commande refuse une base qui contient déjà des tables. Elle affiche **une seule fois** le mot de passe provisoire de la directrice.

Le nom d'adresse (`--slug`) : 2 à 30 caractères, lettres minuscules, chiffres, tirets. Les noms `www`, `console`, `app`, `api`, `admin`… sont réservés.

## Autres commandes

| Commande | Effet |
|---|---|
| `php bin/yesmou.php institut:lister` | liste les instituts et leur état |
| `php bin/yesmou.php institut:suspendre nom` | l'institut affiche « service indisponible » |
| `php bin/yesmou.php institut:reactiver nom` | le remet en service |
| `php bin/yesmou.php central:recoder` | re-chiffre les clés des instituts créés par une ancienne version (format sodium) au format openssl, lisible aussi par le PHP du site web. Sans effet si tout est déjà au bon format. |
| `php bin/yesmou.php migrer` | met à jour la base de chaque institut, un par un, avec un compte rendu ; s'arrête au premier échec |
| `php bin/yesmou.php migrer --continuer` | continue malgré un échec |
| `php bin/yesmou.php migrer --institut=nom` | un seul institut |

## Mise à jour du code

Pendant une visite, l'application ne met plus la base à jour. Si le code est plus récent que la base d'un institut, cet institut affiche « Mise à jour en cours » jusqu'à ce que vous lanciez `php bin/yesmou.php migrer`.

## Si le serveur interdit de lancer des processus (`proc_open`)

Vérifiez : `php -r 'var_dump(function_exists("proc_open"));'`. Si le résultat est `false`, la boucle automatique ne peut pas fonctionner. Ajoutez alors une tâche cron **par institut** : `php /home/COMPTE/yesmou/cron.php --institut=nom` (et `… cron.php rappels --institut=nom`). La création d'un institut demande aussi `proc_open` : demandez à l'hébergeur de l'autoriser.

## Sauvegardes (chaque institut a les siennes)

La tâche de nuit sauvegarde chaque institut actif : **la base** (`yasmo-DATE.sql.gz`), **ses fichiers** (justificatifs, supports de cours, devoirs, images : `fichiers-DATE.zip`, refait seulement si quelque chose a changé) et une **fiche** (`yasmo-DATE.json`, avec une somme de contrôle). Tout est gardé 30 jours, dans le dossier de l'institut, hors du dossier public.

| Commande | Effet |
|---|---|
| `php bin/yesmou.php sauvegarde:etat` | dernière sauvegarde de chaque institut ; alerte si elle a plus de 36 heures |
| `php bin/yesmou.php sauvegarde:lister nom` | les sauvegardes d'un institut |
| `php bin/yesmou.php sauvegarde:creer nom` (ou `--tous`) | sauvegarde tout de suite |
| `php bin/yesmou.php sauvegarde:voir nom fichier` | décrit une sauvegarde **sans rien changer** : contrôle d'intégrité, nombre de lignes par table, comparaison avec l'état actuel. Aucun contenu personnel n'est affiché. |

## Restaurer UN institut

```
php bin/yesmou.php sauvegarde:lister alpha
php bin/yesmou.php sauvegarde:restaurer alpha yasmo-2026-12-02-031500.sql.gz
```

La commande demande de taper le nom de l'institut pour confirmer (`--oui` pour s'en passer). Ensuite :

1. elle contrôle la sauvegarde (complète, somme de contrôle exacte, **de cet institut**, pas plus récente que l'application, archive de fichiers saine) : au moindre doute, **rien n'est touché** ;
2. l'institut passe en « indisponible » ;
3. **l'état actuel est sauvegardé** d'abord (c'est votre retour arrière) ;
4. la base est remplacée en une seule fois : en cas d'erreur, elle reste comme avant ;
5. les fichiers sont remplacés ; les anciens sont gardés 30 jours dans `avant-restauration-DATE` ;
6. la base est remise à jour si la sauvegarde est ancienne, puis l'institut repasse en service.

Les autres instituts ne sont ni arrêtés ni modifiés. `--sans-fichiers` ne restaure que la base. Si une étape échoue après modification, l'institut est **laissé suspendu par précaution** : vérifiez, puis `institut:reactiver nom`.

## Exporter, supprimer, purger

- `php bin/yesmou.php institut:exporter nom` : un zip (données, fichiers, mode d'emploi) dans `exports/` à la racine du stockage, lisible par vous seule. À remettre à la direction, puis à supprimer : il contient des données personnelles.
- `php bin/yesmou.php institut:supprimer nom` : fait d'abord un export final, puis retire l'institut du service (adresse introuvable). Les données restent : `institut:reactiver nom` annule.
- `php bin/yesmou.php institut:purger nom --oui` : efface **définitivement** les tables et les fichiers d'un institut supprimé depuis 30 jours au moins (`--sans-delai` pour passer outre). Le mot de passe de base et la clé sont oubliés, le nom d'adresse n'est jamais réattribué. Il reste à supprimer la base vide, son utilisateur et le sous-domaine dans cPanel.

## Vérifier et réparer

`php bin/yesmou.php institut:verifier [nom] [--reparer]` contrôle les tables, la version du schéma (base et liste centrale), le verrou d'installation, les dossiers, les sauvegardes interrompues, l'ancienneté de la dernière sauvegarde. Avec `--reparer` : recrée le verrou et les dossiers, corrige la version de la liste centrale, supprime les sauvegardes interrompues, recrée **vides** les tables manquantes (avec l'avertissement de restaurer une sauvegarde si elles contenaient des données). Il ne répare jamais en silence ce qui touche aux données.

## Isolation, en bref

- une base, un dossier de fichiers et une clé secrète par institut ;
- cookies de session propres à chaque adresse, et vérification que la session appartient bien à l'institut affiché ;
- une adresse inconnue, réservée ou supprimée affiche une page neutre (404) ; un institut suspendu, « service indisponible » (503) ;
- garde-fou : ouvrir un second institut dans la même exécution est refusé ;
- une sauvegarde porte le nom de son institut : elle est refusée si on la glisse dans le dossier d'un autre ;
- tests : `bash tests/multi.sh` (isolation, 60 vérifications) et `bash tests/backup_multi.sh` (sauvegarde, restauration, export, suppression, vérification, 61 vérifications).
