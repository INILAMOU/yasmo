# Déploiement de test chez DZ Security (essai.yesmou.com)

Objectif : voir Yesmou tourner pour de vrai (MariaDB, vraie adresse HTTPS), avec **un institut fictif et aucune vraie donnée**. Durée : une heure environ.

**Règle d'or : ne m'envoyez jamais un mot de passe, une clé ou le contenu de `central.php`.** Vous les tapez vous-même ; je n'ai besoin que des messages d'erreur éventuels.

Remplacez `yesmou95` par votre identifiant cPanel si besoin (il apparaît dans les chemins de cPanel : `/home/yesmou95/…`).

## 1. Choisir la bonne version de PHP

1. cPanel → **MultiPHP Manager** : pour `essai.yesmou.com`, choisissez **PHP 8.2 ou plus récent**.
2. cPanel → **Terminal** : `ls /opt/cpanel | grep ea-php` (liste des versions). Notez le chemin du PHP choisi, par exemple `/opt/cpanel/ea-php82/root/usr/bin/php`. **Dans la suite, remplacez `php` par ce chemin complet**, car le `php` du terminal peut être une version plus ancienne.
3. Vérifiez : `/opt/cpanel/ea-php82/root/usr/bin/php -v` puis  
   `/opt/cpanel/ea-php82/root/usr/bin/php -m | grep -i -E "pdo_mysql|zip|mbstring|sodium|openssl|gd|curl"`  
   Il faut au moins `pdo_mysql`, `zip`, `mbstring`. (`sodium` ou `openssl` : l'un des deux.)

**Attention : le PHP du terminal et celui du site web ne sont pas toujours identiques** (extensions différentes). Après l'étape 6, si le site affiche une erreur 500, créez temporairement `~/yesmou/public/diag.php` contenant `<?php ini_set("display_errors","1"); error_reporting(-1); require __DIR__."/index.php";` pour voir l'erreur, **puis supprimez-le aussitôt**.

**Dans le terminal cPanel, désactivez d'abord le collage « protégé »** (sinon des caractères parasites `^[[200~` et `~` s'ajoutent aux lignes collées) : tapez à la main `bind 'set enable-bracketed-paste off'`.

## 2. Mettre le code sur le serveur

1. cPanel → **Gestionnaire de fichiers**, dossier `/home/yesmou95/` (la racine de votre compte, **pas** `public_html`).
2. Créez un dossier `yesmou`. Entrez-y, **Téléverser** le fichier `yesmou-phase4b-code.zip` que je vous envoie, puis clic droit → **Extraire**. Vous devez voir `app`, `bin`, `public`, `cron.php`… directement dans `/home/yesmou95/yesmou/`.
3. Créez aussi un dossier `/home/yesmou95/yesmou-data` (les fichiers des instituts, hors du site).
4. cPanel → **Domaines** → `essai.yesmou.com` → **Gérer** : changez la **racine du document** en `/home/yesmou95/yesmou/public`. (Le site ne doit servir que le dossier `public`.)

## 3. Créer les deux bases

cPanel → **Bases de données MySQL** :
1. Créez la base **`central`** (elle deviendra `yesmou95_central`) et un utilisateur `central`, avec un mot de passe fort. Ajoutez l'utilisateur à la base, **tous les privilèges**.
2. Créez la base **`essai`** et un utilisateur `essai`, même chose. **Une base et un utilisateur par institut, jamais partagés.**
3. Gardez ces deux mots de passe dans votre coffre de mots de passe.

## 4. Créer `central.php`

1. Dans le terminal : `cd ~/yesmou && /opt/cpanel/ea-php82/root/usr/bin/php bin/yesmou.php central:cle` affiche une clé de 64 caractères. **Copiez-la dans votre coffre de mots de passe tout de suite.**
2. Gestionnaire de fichiers : dans `/home/yesmou95/yesmou/`, copiez `central.sample.php` en `central.php`, puis **Modifier** et remplissez : le nom, l'utilisateur et le mot de passe de la base `central` ; `'domain' => 'yesmou.com'` ; `'scheme' => 'https'` ; la clé dans `master_key` ; et décommentez `storage_root` avec `/home/yesmou95/yesmou-data`.
3. Droits du fichier : clic droit → **Permissions** → `600`.

## 5. Créer la base centrale et l'institut fictif

Dans le terminal (toujours dans `~/yesmou`) :

```
PHP=/opt/cpanel/ea-php82/root/usr/bin/php
$PHP bin/yesmou.php central:installer
$PHP bin/yesmou.php institut:creer --slug=essai --nom="Institut d'essai" \
  --db-name=yesmou95_essai --db-user=yesmou95_essai \
  --admin-email=VOTRE_EMAIL --admin-nom="Votre nom" --devise=EUR
```

La commande demande le mot de passe de la base `essai` (saisie masquée) et affiche **une seule fois** un mot de passe provisoire de connexion : notez-le dans votre coffre, **ne me l'envoyez pas**.

Attendus : « Base centrale prête », puis « Institut créé : essai ».

## 6. Première visite

1. Ouvrez `https://essai.yesmou.com` : la page de connexion de l'« Institut d'essai » doit s'afficher, avec le cadenas.
2. Connectez-vous avec votre e-mail et le mot de passe provisoire, changez-le.
3. Ouvrez `https://n-importe-quoi.yesmou.com` : « Page introuvable » neutre, ou une page du serveur. Notez ce que vous voyez.

## 7. Tâches planifiées (cPanel → Tâches cron)

- Une fois par nuit, par exemple à 03:10 : `/opt/cpanel/ea-php82/root/usr/bin/php /home/yesmou95/yesmou/cron.php`
- Toutes les 5 minutes : `/opt/cpanel/ea-php82/root/usr/bin/php /home/yesmou95/yesmou/cron.php rappels`

## 8. Le test qui compte : sauvegarde, restauration, export

1. Dans l'institut d'essai, créez 2 ou 3 familles et téléversez un justificatif (n'importe quelle image).
2. `$PHP bin/yesmou.php sauvegarde:creer essai` puis `$PHP bin/yesmou.php sauvegarde:lister essai` : une sauvegarde avec « fichiers : 1 ».
3. Dans l'institut, supprimez une famille, puis restaurez : `$PHP bin/yesmou.php sauvegarde:restaurer essai NOM_DU_FICHIER` (tapez `essai` pour confirmer). La famille supprimée doit **revenir**.
4. `$PHP bin/yesmou.php institut:exporter essai` : un zip apparaît dans `/home/yesmou95/yesmou-data/exports/`.
5. `$PHP bin/yesmou.php institut:verifier` : « Tous les instituts sont en ordre ».
6. Le lendemain matin : `$PHP bin/yesmou.php sauvegarde:etat` doit montrer une sauvegarde de la nuit (preuve que la tâche cron tourne).

## Ce que je veux savoir en retour

Pour chaque étape : **« ça a marché »** ou **le message d'erreur exact** (copiez-le ; masquez tout mot de passe). Notez aussi :
- la version de PHP retenue et ce que donnent les extensions (étape 1) ;
- ce que montre `https://n-importe-quoi.yesmou.com` (étape 6) ;
- le temps qu'ont pris la sauvegarde et la restauration (ressenti : instantané, quelques secondes, plus d'une minute).

## Si ça coince

- **« Connexion à la base impossible »** : le nom de la base et de l'utilisateur ont le préfixe `yesmou95_` ; l'utilisateur doit être ajouté à la base avec tous les privilèges.
- **Page blanche ou erreur 500** : cPanel → **Erreurs** (journal des erreurs) ; envoyez-moi la dernière ligne.
- **« proc_open » refusé** : déjà vérifié chez vous (`true`).
- Ne supprimez rien d'autre que ce que ce guide vous fait créer : **El Anis ne doit jamais être touché.**

## Pour tout défaire

`$PHP bin/yesmou.php institut:supprimer essai --oui`, puis (après 30 jours, ou `--sans-delai`) `institut:purger essai --oui`, puis supprimez les bases et le sous-domaine dans cPanel.
