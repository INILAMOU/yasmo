#!/usr/bin/env bash
# Tests des outils de contrôle (phase 4b) : sauvegarde, restauration d'UN institut, export, suppression, vérification.
# bash tests/backup_multi.sh — deux instituts fictifs (alpha, beta) ; chaque opération sur alpha est contrôlée côté beta.
set -u
cd "$(dirname "$0")/.."
unset YASMO_CONFIG YASMO_STORAGE YASMO_TEST_DIR YESMOU_INSTITUT
T=$(mktemp -d); FAIL=0
ok() { if [[ $1 == 0 ]]; then echo "  ✓ $2"; else echo "  ✗ $2"; FAIL=1; fi; }
for f in app/backup.php bin/yesmou.php cron.php tests/multi_probe.php; do php -l "$f" > /dev/null || { echo "  ✗ erreur de syntaxe : $f"; exit 1; }; done

KEY=$(php bin/yesmou.php central:cle)
cat > $T/central.php <<PHP
<?php return ['db' => ['driver' => 'sqlite', 'path' => '$T/central.sqlite'], 'domain' => 'yesmou.test', 'scheme' => 'http', 'master_key' => '$KEY', 'storage_root' => '$T/data'];
PHP
export YESMOU_CENTRAL=$T/central.php
Y="php bin/yesmou.php"
P() { local s=$1; shift; YESMOU_INSTITUT=$s php tests/multi_probe.php "$@"; }
SQ() { php -r '$p=new PDO("sqlite:'$T'/central.sqlite"); echo $p->query($argv[1])->fetchColumn();' "$1"; }
create() { $Y institut:creer --slug=$1 --nom="Institut $2" --db-driver=sqlite --db-name=$T/$1.sqlite --admin-email=dir@$1.test --admin-nom="Directrice $2" --devise=EUR; }
$Y central:installer > /dev/null
create alpha Alpha > /dev/null; create beta Beta > /dev/null
DA=$T/data/instituts/alpha; DB=$T/data/instituts/beta
P alpha ajouter-famille +33600000001 "Famille Alpha" > /dev/null; P beta ajouter-famille +33600000002 "Famille Beta" > /dev/null
P alpha ecrire-fichier preuve-alpha.txt "contenu alpha 1" > /dev/null; P beta ecrire-fichier preuve-beta.txt "contenu beta 1" > /dev/null

echo "Sauvegarde : base + fichiers, séparées par institut"
OUT=$($Y sauvegarde:creer alpha); grep -q "OK     alpha" <<<"$OUT" && grep -q "1 fichier" <<<"$OUT"; ok $? "sauvegarde d'alpha : base et 1 fichier"
S1=$(ls $DA/backups/yasmo-*.sql.gz | head -1); J1=${S1%.sql.gz}.json; Z1=$(ls $DA/backups/fichiers-*.zip | head -1)
[[ -f $J1 && -f $Z1 ]]; ok $? "fiche (json) et archive de fichiers créées"
php -r '$m=json_decode(file_get_contents($argv[1]),true); exit(($m["institut"]==="alpha" && $m["sql_sha256"]===hash_file("sha256",$argv[2]) && $m["files_count"]===1 && $m["tables"]["families"]===1)?0:1);' $J1 $S1; ok $? "la fiche dit : institut alpha, somme de contrôle exacte, 1 fichier, 1 famille"
unzip -l $Z1 | grep -q "justificatifs/2026-12/preuve-alpha.txt" && ! unzip -l $Z1 | grep -q "beta"; ok $? "l'archive contient le fichier d'alpha et rien de beta"
[[ -z $(ls $DB/backups 2>/dev/null) ]]; ok $? "beta n'a reçu aucune sauvegarde"
sleep 1.2; $Y sauvegarde:creer alpha > /dev/null
[[ $(ls $DA/backups/fichiers-*.zip | wc -l) == 1 && $(ls $DA/backups/yasmo-*.sql.gz | wc -l) == 2 ]]; ok $? "fichiers inchangés : l'archive précédente est réutilisée (pas de doublon)"
P alpha ecrire-fichier preuve-alpha.txt "contenu alpha 2" > /dev/null; sleep 1.2; $Y sauvegarde:creer alpha > /dev/null
[[ $(ls $DA/backups/fichiers-*.zip | wc -l) == 2 ]]; ok $? "fichier modifié : nouvelle archive"
$Y sauvegarde:creer --tous > /dev/null; [[ $(ls $DB/backups/yasmo-*.sql.gz | wc -l) == 1 ]]; ok $? "sauvegarde de tous les instituts actifs"
$Y sauvegarde:etat | grep -q "Toutes les sauvegardes sont récentes"; ok $? "état des sauvegardes : tout est récent"
$Y sauvegarde:lister alpha | grep -q "yasmo-"; ok $? "liste des sauvegardes d'alpha"

echo; echo "Consultation en lecture seule"
OLD=$(basename $S1)
VOIR=$($Y sauvegarde:voir alpha $OLD); echo "$VOIR" | grep -q "complète, somme de contrôle correcte" && echo "$VOIR" | grep -q "families"; ok $? "sauvegarde décrite : contrôle réussi, lignes par table"
! grep -q "Famille Alpha\|33600000001" <<<"$VOIR"; ok $? "aucun contenu personnel affiché"
$Y sauvegarde:voir alpha "../../beta/backups/x.sql.gz" > /dev/null 2>&1; [[ $? != 0 ]]; ok $? "nom de fichier avec chemin : refusé"

echo; echo "Restauration d'UN institut"
# état modifié après la sauvegarde S1 (famille « Famille Alpha », fichier « contenu alpha 1 »)
P alpha supprimer-familles > /dev/null; P alpha ajouter-famille +33600000009 "Famille Intruse" > /dev/null; P alpha supprimer-fichier preuve-alpha.txt > /dev/null; P alpha ecrire-fichier nouveau.txt "nouveau" > /dev/null
BH0=$(sha256sum $T/beta.sqlite | cut -d' ' -f1); BF0=$(find $DB -type f -not -path '*/sessions/*' -not -path '*/logs/*' -exec sha256sum {} \; | sort | sha256sum); BN0=$(P beta noms-familles); BL0=$(P beta lire-fichier preuve-beta.txt)
echo "mauvais" | $Y sauvegarde:restaurer alpha $OLD > /dev/null 2>&1; [[ $? != 0 && $(P alpha noms-familles) == "Famille Intruse" ]]; ok $? "sans confirmation (mauvais nom tapé) : rien n'est restauré"
$Y sauvegarde:restaurer alpha yasmo-inconnu.sql.gz --oui > /dev/null 2>&1; [[ $? != 0 ]]; ok $? "sauvegarde inconnue : refusée"
ROUT=$($Y sauvegarde:restaurer alpha $OLD --oui); [[ $? == 0 ]]; ok $? "restauration d'alpha réussie"
grep -q "de nouveau en service" <<<"$ROUT"; ok $? "alpha remis en service après restauration"
[[ $(P alpha noms-familles) == "Famille Alpha" ]]; ok $? "données d'alpha revenues à l'état de la sauvegarde"
[[ $(P alpha lire-fichier preuve-alpha.txt) == "contenu alpha 1" && $(P alpha lire-fichier nouveau.txt) == ABSENT ]]; ok $? "fichiers d'alpha revenus à l'état de la sauvegarde"
ls -d $DA/avant-restauration-* > /dev/null 2>&1 && [[ $(ls -d $DA/avant-restauration-*/justificatifs/2026-12/nouveau.txt 2>/dev/null | wc -l) == 1 ]]; ok $? "anciens fichiers gardés à part (avant-restauration)"
$Y sauvegarde:lister alpha | grep -q "avant restauration"; ok $? "l'état d'avant est sauvegardé (filet de sécurité)"
[[ $(SQ "select status from instituts where slug='alpha'") == actif ]]; ok $? "alpha actif dans la liste centrale"
[[ $(sha256sum $T/beta.sqlite | cut -d' ' -f1) == "$BH0" ]]; ok $? "beta : base strictement identique avant/après (octet pour octet)"
[[ "$(find $DB -type f -not -path '*/sessions/*' -not -path '*/logs/*' -exec sha256sum {} \; | sort | sha256sum)" == "$BF0" ]]; ok $? "beta : dossier de fichiers et sauvegardes strictement identiques"
[[ $(P beta noms-familles) == "$BN0" && $(P beta lire-fichier preuve-beta.txt) == "$BL0" ]]; ok $? "beta : données et fichiers inchangés"

echo; echo "Sauvegardes refusées (rien ne change)"
LAST=$(ls -t $DA/backups/yasmo-*.sql.gz | head -1); BAD=yasmo-2000-01-01-000001.sql.gz
head -c 400 $LAST > $DA/backups/$BAD     # fichier tronqué
$Y sauvegarde:restaurer alpha $BAD --oui > $T/out.txt 2>&1; [[ $? != 0 && $(P alpha noms-familles) == "Famille Alpha" && $(SQ "select status from instituts where slug='alpha'") == actif ]]; ok $? "sauvegarde tronquée : refusée, alpha intact et toujours en service"
cp $LAST $DA/backups/yasmo-2000-01-02-000002.sql.gz; cp ${LAST%.sql.gz}.json $DA/backups/yasmo-2000-01-02-000002.json
php -r '$g=gzopen($argv[1],"wb"); gzwrite($g,"-- Sauvegarde falsifiée\n-- driver: sqlite\n-- schema: 1\nDELETE FROM `families`;\n-- fin de la sauvegarde\n"); gzclose($g);' $DA/backups/yasmo-2000-01-02-000002.sql.gz
$Y sauvegarde:restaurer alpha yasmo-2000-01-02-000002.sql.gz --oui > /dev/null 2>&1; [[ $? != 0 && $(P alpha noms-familles) == "Famille Alpha" ]]; ok $? "fichier modifié (somme de contrôle fausse) : refusé"
cp $DB/backups/yasmo-*.sql.gz $DA/backups/yasmo-2000-01-03-000003.sql.gz; cp $(ls $DB/backups/yasmo-*.json | head -1) $DA/backups/yasmo-2000-01-03-000003.json
$Y sauvegarde:restaurer alpha yasmo-2000-01-03-000003.sql.gz --oui > $T/out.txt 2>&1; [[ $? != 0 && $(P alpha noms-familles) == "Famille Alpha" ]]; ok $? "sauvegarde de beta glissée dans le dossier d'alpha : refusée, alpha intact"
# archive de fichiers piégée (chemin « ../ ») : refusée
php -r '$z=new ZipArchive; $z->open($argv[1], ZipArchive::CREATE); $z->addFromString("../evil.txt","x"); $z->addFromString("justificatifs/a.txt","a"); $z->close();' $DA/backups/fichiers-piege.zip
cp $LAST $DA/backups/yasmo-2000-01-04-000004.sql.gz
php -r '$m=json_decode(file_get_contents($argv[1]),true); $m["sql"]="yasmo-2000-01-04-000004.sql.gz"; $m["files"]="fichiers-piege.zip"; file_put_contents($argv[2], json_encode($m));' ${LAST%.sql.gz}.json $DA/backups/yasmo-2000-01-04-000004.json
$Y sauvegarde:restaurer alpha yasmo-2000-01-04-000004.sql.gz --oui > $T/out.txt 2>&1; [[ $? != 0 && ! -e $DA/evil.txt && ! -e $DA/backups/evil.txt && ! -e $T/data/instituts/evil.txt && $(P alpha noms-familles) == "Famille Alpha" ]]; ok $? "archive de fichiers piégée (../) : refusée, rien écrit hors de l'institut"
rm -f $DA/backups/yasmo-2000-* $DA/backups/fichiers-piege.zip
# sauvegarde venant d'une version plus récente du schéma
P alpha regler-version 999 > /dev/null; sleep 1.2; $Y sauvegarde:creer alpha > /dev/null; NEW=$(ls -t $DA/backups/yasmo-*.sql.gz | head -1); P alpha regler-version 1 > /dev/null
$Y sauvegarde:restaurer alpha $(basename $NEW) --oui > $T/out.txt 2>&1; [[ $? != 0 ]] && grep -q "plus récente" $T/out.txt; ok $? "sauvegarde d'une version plus récente de l'application : refusée"
[[ $(SQ "select status from instituts where slug='alpha'") == actif ]]; ok $? "refus avant toute modification : alpha n'a même pas été suspendu"
rm -f $NEW ${NEW%.sql.gz}.json; P alpha regler-version $(php -r 'require "app/schema.php"; echo SCHEMA_VERSION;' 2>/dev/null || echo 1) > /dev/null

echo; echo "Export complet"
EOUT=$($Y institut:exporter alpha); [[ $? == 0 ]]; ok $? "export d'alpha réussi"
EZ=$(ls $T/data/exports/alpha-*.zip); [[ -f $EZ && $(stat -c %a $EZ) == 600 ]]; ok $? "export dans un dossier à part, lisible par le seul propriétaire"
unzip -l $EZ | grep -q "base-de-donnees.sql.gz" && unzip -l $EZ | grep -q "fichiers/justificatifs/2026-12/preuve-alpha.txt" && unzip -l $EZ | grep -q "LISEZMOI.txt"; ok $? "export : base, fichiers et mode d'emploi"
! unzip -l $EZ | grep -qi "beta" && ! unzip -p $EZ base-de-donnees.sql.gz | gunzip | grep -q "Famille Beta"; ok $? "export : aucune donnée de beta"
grep -q "$(sha256sum $EZ | cut -d' ' -f1)" <<<"$EOUT"; ok $? "empreinte SHA-256 affichée et exacte"

echo; echo "Suppression d'un institut"
create gamma Gamma > /dev/null; P gamma ajouter-famille +33600000003 "Famille Gamma" > /dev/null
echo "non" | $Y institut:supprimer gamma > /dev/null 2>&1; [[ $? != 0 && $(SQ "select status from instituts where slug='gamma'") == actif ]]; ok $? "sans confirmation : gamma n'est pas supprimé"
$Y institut:supprimer gamma --oui > $T/out.txt; [[ $(SQ "select status from instituts where slug='gamma'") == supprime ]] && ls $T/data/exports/gamma-*.zip > /dev/null 2>&1; ok $? "gamma supprimé du service, avec export final"
php -S 127.0.0.1:8097 -t public > $T/server.log 2>&1 & PID=$!; trap 'kill $PID 2>/dev/null' EXIT; sleep 0.8
[[ $(curl -s -o /dev/null -w '%{http_code}' -H "Host: gamma.yesmou.test" "http://127.0.0.1:8097/index.php?p=login") == 404 && $(curl -s -o /dev/null -w '%{http_code}' -H "Host: alpha.yesmou.test" "http://127.0.0.1:8097/index.php?p=login") == 200 ]]; ok $? "adresse de gamma : 404 ; alpha répond toujours"
$Y institut:purger gamma --oui > /dev/null 2>&1; [[ $? != 0 && -d $T/data/instituts/gamma ]]; ok $? "purge refusée avant 30 jours"
$Y institut:reactiver gamma > /dev/null; [[ $(SQ "select status from instituts where slug='gamma'") == actif && $(P gamma noms-familles) == "Famille Gamma" ]]; ok $? "suppression annulée avant la purge : données intactes"
$Y institut:supprimer gamma --oui --sans-export > /dev/null
$Y institut:purger gamma --sans-delai > /dev/null 2>&1; [[ $? != 0 && -d $T/data/instituts/gamma ]]; ok $? "purge sans --oui : refusée"
AH0=$(sha256sum $T/alpha.sqlite | cut -d' ' -f1); BH1=$(sha256sum $T/beta.sqlite | cut -d' ' -f1)
$Y institut:purger gamma --sans-delai --oui > $T/out.txt; [[ $? == 0 ]]; ok $? "purge de gamma réussie"
[[ $(php -r '$p=new PDO("sqlite:'$T'/gamma.sqlite"); echo count($p->query("select name from sqlite_master where type=\"table\" and name not like \"sqlite_%\"")->fetchAll());') == 0 && ! -d $T/data/instituts/gamma ]]; ok $? "base de gamma vidée et dossier effacé"
[[ $(SQ "select status from instituts where slug='gamma'") == purge && -z $(SQ "select db_pass_enc||app_key_enc from instituts where slug='gamma'") ]]; ok $? "gamma : état « purgé », clé oubliée"
create gamma Autre > /dev/null 2>&1; [[ $? != 0 ]]; ok $? "le nom d'adresse d'un institut purgé n'est jamais réattribué"
$Y institut:reactiver gamma > /dev/null 2>&1; [[ $? != 0 ]]; ok $? "un institut purgé ne peut pas être réactivé"
[[ $(sha256sum $T/alpha.sqlite | cut -d' ' -f1) == "$AH0" && $(sha256sum $T/beta.sqlite | cut -d' ' -f1) == "$BH1" ]]; ok $? "purge de gamma : alpha et beta strictement intacts"
grep -q "suppression" <(php -r '$p=new PDO("sqlite:'$T'/central.sqlite"); foreach($p->query("select action from super_audit") as $r) echo $r["action"],"\n";') && grep -q "purge" <(php -r '$p=new PDO("sqlite:'$T'/central.sqlite"); foreach($p->query("select action from super_audit") as $r) echo $r["action"],"\n";'); ok $? "journal central : suppression et purge tracées"

echo; echo "Vérification et réparation"
$Y institut:verifier > $T/out.txt 2>&1; [[ $? == 0 ]] && grep -q "Tous les instituts sont en ordre" $T/out.txt; ok $? "vérification : alpha et beta en ordre"
rm $DA/installed.lock; touch $DA/backups/yasmo-x.sql.gz.part; cp $DA/backups/yasmo-x.sql.gz.part $DA/backups/yasmo-x2.sql.gz.part
php -r '$p=new PDO("sqlite:'$T'/central.sqlite"); $p->exec("UPDATE instituts SET schema_version=3 WHERE slug=\"alpha\"");'
$Y institut:verifier alpha > $T/out.txt 2>&1; [[ $? != 0 ]] && grep -q "verrou d'installation absent" $T/out.txt && grep -q "interrompue" $T/out.txt && grep -q "liste centrale dit schéma 3" $T/out.txt; ok $? "trois problèmes d'alpha signalés (verrou, sauvegardes interrompues, version centrale)"
$Y institut:verifier alpha --reparer > $T/out.txt 2>&1; [[ $? == 0 && ! -e $DA/backups/yasmo-x.sql.gz.part && -f $DA/installed.lock ]]; ok $? "réparation automatique des trois problèmes"
$Y institut:verifier alpha > /dev/null 2>&1; ok $? "alpha de nouveau en ordre"
php -r '$p=new PDO("sqlite:'$T'/alpha.sqlite"); $p->exec("DROP TABLE login_attempts");'
$Y institut:verifier alpha > $T/out.txt 2>&1; [[ $? != 0 ]] && grep -q "tables manquantes : login_attempts" $T/out.txt; ok $? "table manquante : signalée (jamais réparée en silence)"
$Y institut:verifier alpha --reparer > $T/out.txt 2>&1; [[ $? == 0 ]] && grep -q "recréées VIDES" $T/out.txt; ok $? "avec --reparer : table recréée vide, avec avertissement de restaurer une sauvegarde"
$Y institut:verifier alpha > /dev/null 2>&1; ok $? "alpha de nouveau en ordre"
touch -d '3 days ago' $(ls -t $DA/backups/yasmo-*.sql.gz) ; $Y sauvegarde:etat > $T/out.txt; [[ $? != 0 ]] && grep -q "alpha.*TROP ANCIENNE" $T/out.txt && ! grep -q "beta.*TROP" $T/out.txt; ok $? "sauvegardes d'alpha trop anciennes : alerte pour alpha seulement"

echo; echo "Tâche de nuit : base + fichiers, un institut après l'autre"
rm -f $DA/backups/* $DB/backups/*; sleep 1.2
php cron.php > $T/out.txt 2>&1; grep -q "OK     alpha" $T/out.txt && grep -q "OK     beta" $T/out.txt; ok $? "la tâche de nuit sauvegarde alpha et beta"
[[ $(ls $DA/backups/fichiers-*.zip | wc -l) == 1 && $(ls $DB/backups/fichiers-*.zip | wc -l) == 1 ]]; ok $? "chacun a son archive de fichiers"
# ménage : une sauvegarde de plus de 30 jours disparaît avec sa fiche et son archive devenue inutile
P alpha ecrire-fichier a-part.txt "x" > /dev/null; sleep 1.2; $Y sauvegarde:creer alpha > /dev/null
OLDSET=$(ls -t $DA/backups/yasmo-*.sql.gz | tail -1); OLDZIP=$(php -r '$m=json_decode(file_get_contents($argv[1]),true); echo $m["files"];' ${OLDSET%.sql.gz}.json)
touch -d '40 days ago' $OLDSET; sleep 1.2; P alpha ecrire-fichier a-part2.txt "y" > /dev/null; $Y sauvegarde:creer alpha > /dev/null
[[ ! -e $OLDSET && ! -e ${OLDSET%.sql.gz}.json && ! -e $DA/backups/$OLDZIP ]]; ok $? "ménage à 30 jours : sauvegarde, fiche et archive devenue inutile supprimées"
[[ $(ls $DB/backups/yasmo-*.sql.gz | wc -l) == 1 ]]; ok $? "le ménage d'alpha n'a pas touché les sauvegardes de beta"

echo
[[ -n ${DEBUG_T:-} ]] && { echo "T=$T"; cp -r $T /tmp/lastrun 2>/dev/null; }
[[ $FAIL == 0 ]] && echo "Tous les tests « outils de contrôle » passent." || { echo "Des vérifications ont échoué."; exit 1; }
