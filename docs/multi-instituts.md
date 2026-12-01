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
| `php bin/yesmou.php migrer` | met à jour la base de chaque institut, un par un, avec un compte rendu ; s'arrête au premier échec |
| `php bin/yesmou.php migrer --continuer` | continue malgré un échec |
| `php bin/yesmou.php migrer --institut=nom` | un seul institut |

## Mise à jour du code

Pendant une visite, l'application ne met plus la base à jour. Si le code est plus récent que la base d'un institut, cet institut affiche « Mise à jour en cours » jusqu'à ce que vous lanciez `php bin/yesmou.php migrer`.

## Si le serveur interdit de lancer des processus (`proc_open`)

Vérifiez : `php -r 'var_dump(function_exists("proc_open"));'`. Si le résultat est `false`, la boucle automatique ne peut pas fonctionner. Ajoutez alors une tâche cron **par institut** : `php /home/COMPTE/yesmou/cron.php --institut=nom` (et `… cron.php rappels --institut=nom`). La création d'un institut demande aussi `proc_open` : demandez à l'hébergeur de l'autoriser.

## Isolation, en bref

- une base, un dossier de fichiers et une clé secrète par institut ;
- cookies de session propres à chaque adresse, et vérification que la session appartient bien à l'institut affiché ;
- une adresse inconnue, réservée ou supprimée affiche une page neutre (404) ; un institut suspendu, « service indisponible » (503) ;
- garde-fou : ouvrir un second institut dans la même exécution est refusé ;
- tests : `bash tests/multi.sh` (deux instituts fictifs, 60 vérifications).
