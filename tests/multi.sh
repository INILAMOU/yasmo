#!/usr/bin/env bash
# Tests du mode « plusieurs instituts » (une base par institut) : bash tests/multi.sh
# Deux instituts fictifs (alpha, beta) sur des bases SQLite séparées ; chaque vérification d'isolation porte sur les deux côtés.
set -u
cd "$(dirname "$0")/.."
unset YASMO_CONFIG YASMO_STORAGE YASMO_TEST_DIR YESMOU_INSTITUT
T=$(mktemp -d); FAIL=0; N=0
ok() { N=$((N+1)); if [[ $1 == 0 ]]; then echo "  ✓ $2"; else echo "  ✗ $2"; FAIL=1; fi; }
for f in app/tenant.php app/central.php app/provision.php bin/yesmou.php tests/multi_probe.php; do php -l "$f" > /dev/null || { echo "  ✗ erreur de syntaxe : $f"; exit 1; }; done

KEY=$(php bin/yesmou.php central:cle)
cat > $T/central.php <<EOF
<?php return ['db' => ['driver' => 'sqlite', 'path' => '$T/central.sqlite'], 'domain' => 'yesmou.test', 'scheme' => 'http', 'master_key' => '$KEY', 'storage_root' => '$T/data'];
EOF
export YESMOU_CENTRAL=$T/central.php
Y="php bin/yesmou.php"
P() { local s=$1; shift; YESMOU_INSTITUT=$s php tests/multi_probe.php "$@"; }

echo "Création des instituts"
$Y central:installer | grep -q "prête"; ok $? "base centrale créée"
create() { $Y institut:creer --slug=$1 --nom="Institut $2" --db-driver=sqlite --db-name=$T/$1.sqlite --admin-email=dir@$1.test --admin-nom="Directrice $2" --devise=EUR; }
OUTA=$(create alpha Alpha); PA=$(grep 'Mot de passe provisoire' <<<"$OUTA" | sed 's/.*: //')
OUTB=$(create beta Beta);   PB=$(grep 'Mot de passe provisoire' <<<"$OUTB" | sed 's/.*: //')
[[ ${#PA} -ge 10 && ${#PB} -ge 10 && $PA != "$PB" ]]; ok $? "chaque institut reçoit son propre mot de passe provisoire (10 caractères ou plus)"
grep -q "http://alpha.yesmou.test" <<<"$OUTA"; ok $? "adresse de l'institut affichée"
create alpha Alpha > /dev/null 2>&1; [[ $? != 0 ]]; ok $? "nom d'adresse déjà pris : refusé"
create www Test > /dev/null 2>&1; [[ $? != 0 ]]; ok $? "nom réservé (www) : refusé"
create "Mauvais_Nom" Test > /dev/null 2>&1; [[ $? != 0 ]]; ok $? "nom d'adresse invalide : refusé"
$Y institut:creer --slug=gamma --nom=Gamma --db-driver=sqlite --db-name=$T/alpha.sqlite --admin-email=g@g.test --admin-nom=G --devise=EUR > /dev/null 2>&1; [[ $? != 0 ]] && [[ -z $(sqlite3 $T/central.sqlite "select slug from instituts where slug='gamma'" 2>/dev/null || php -r '$p=new PDO("sqlite:'$T'/central.sqlite");echo $p->query("select slug from instituts where slug=\"gamma\"")->fetchColumn();') ]]; ok $? "base déjà utilisée par un autre institut : refusé, rien d'enregistré"
$Y institut:creer --slug=delta --nom=Delta > /dev/null 2>&1; [[ $? != 0 ]]; ok $? "options manquantes : refusé"
$Y institut:lister | grep -c actif | grep -q '^2$'; ok $? "deux instituts actifs dans la liste"
php -r 'require "app/tenant.php"; $k=random_bytes(32); $s=seal("motdepasse",$k); echo (unseal($s,$k)==="motdepasse" && unseal($s,random_bytes(32))==="" && !str_contains($s,"motdepasse")) ? "ok":"non";' | grep -q ok; ok $? "chiffrement : relu avec la bonne clé, illisible avec une autre"

echo; echo "Données, clés et fichiers séparés"
DA=$(P alpha dossier); DB=$(P beta dossier)
[[ $DA == */instituts/alpha && $DB == */instituts/beta && $DA != "$DB" ]]; ok $? "un dossier de fichiers par institut"
[[ -f $DA/installed.lock && -f $DB/installed.lock && -d $DA/sessions && -d $DB/sessions ]]; ok $? "dossiers prêts (verrou d'installation, sessions)"
[[ $(P alpha cle) != "$(P beta cle)" ]]; ok $? "clé secrète différente pour chaque institut"
[[ $(P alpha nom) == "Institut Alpha" && $(P beta nom) == "Institut Beta" ]]; ok $? "chaque institut garde son nom"
P alpha ajouter-famille +33600000001 "Famille Alpha" > /dev/null; P beta ajouter-famille +33600000002 "Famille Beta" > /dev/null
[[ $(P alpha noms-familles) == "Famille Alpha" ]]; ok $? "alpha ne voit que ses familles"
[[ $(P beta noms-familles) == "Famille Beta" ]]; ok $? "beta ne voit que ses familles"
P alpha justificatif > /dev/null
[[ $(P alpha liste-justificatifs) == "preuve-alpha.txt" && -z $(P beta liste-justificatifs) ]]; ok $? "un justificatif d'alpha n'existe pas dans le dossier de beta"
[[ $(P alpha autre-institut beta) == REFUSE ]]; ok $? "garde-fou : ouvrir un second institut dans la même exécution est refusé"
[[ $(php -r 'require "app/bootstrap.php"; try { db(); echo "OUVERT"; } catch (LogicException $e) { echo "REFUSE"; }') == REFUSE ]]; ok $? "sans institut choisi, aucune base ne s'ouvre"
php -r '$p=new PDO("sqlite:'$T'/central.sqlite");foreach($p->query("select app_key_enc,db_pass_enc from instituts") as $r){ if(!preg_match("/^(s1|o1):/",$r["app_key_enc"])) exit(1);}'; ok $? "clés des instituts enregistrées chiffrées dans la base centrale"

echo; echo "Adresses (serveur web)"
php -S 127.0.0.1:8098 -t public > $T/server.log 2>&1 & PID=$!
trap 'kill $PID 2>/dev/null' EXIT
sleep 0.8
B=http://127.0.0.1:8098/index.php; J=$T/jar
code() { curl -s -o /dev/null -w '%{http_code}' -H "Host: $1" "$B$2"; }
body() { curl -s -H "Host: $1" "$B$2"; }
[[ $(code alpha.yesmou.test "?p=login") == 200 && $(code beta.yesmou.test:8098 "?p=login") == 200 ]]; ok $? "connexion d'alpha et de beta accessibles"
body alpha.yesmou.test "?p=login" | grep -q "Institut Alpha"; ok $? "la page d'alpha porte le nom d'alpha"
body beta.yesmou.test "?p=login" | grep -q "Institut Beta"; ok $? "la page de beta porte le nom de beta"
! body beta.yesmou.test "?p=login" | grep -qi "alpha"; ok $? "la page de beta ne mentionne rien d'alpha"
for h in zeta.yesmou.test yesmou.test www.yesmou.test console.yesmou.test app.yesmou.test x.alpha.yesmou.test evil.example.com; do
  [[ $(code $h "?p=login") == 404 ]]; ok $? "adresse inconnue ou réservée : 404 neutre ($h)"
done
B1=$(body zeta.yesmou.test "?p=login"); ! grep -qiE "alpha|beta|institut|yesmou" <<<"$B1"; ok $? "la page 404 ne révèle rien"
[[ $(curl -s -o /dev/null -w '%{http_code}' -H "Host: alpha.yesmou.test" "http://127.0.0.1:8098/install.php") == 404 ]]; ok $? "l'installation simple est fermée en mode plusieurs instituts"
$Y institut:suspendre beta > /dev/null
[[ $(code beta.yesmou.test "?p=login") == 503 && $(code alpha.yesmou.test "?p=login") == 200 ]]; ok $? "beta suspendu : « indisponible » ; alpha non touché"
body beta.yesmou.test "?p=login" | grep -q "momentanément indisponible"; ok $? "message neutre pour un institut suspendu"
$Y institut:reactiver beta > /dev/null
[[ $(code beta.yesmou.test "?p=login") == 200 ]]; ok $? "beta réactivé : de nouveau en service"
php -r 'require "app/central.php"; $p=new PDO("sqlite:'$T'/central.sqlite"); $p->exec("UPDATE instituts SET status=\"supprime\" WHERE slug=\"beta\"");'
[[ $(code beta.yesmou.test "?p=login") == 404 ]]; ok $? "institut supprimé : 404 comme une adresse inconnue"
php -r '$p=new PDO("sqlite:'$T'/central.sqlite"); $p->exec("UPDATE instituts SET status=\"actif\" WHERE slug=\"beta\"");'

echo; echo "Sessions séparées"
tok() { curl -s -b $J -c $J -H "Host: $1" "$B$2" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }
login() { local tk; tk=$(tok "$1" "?p=login&mode=admin"); curl -s -b $J -c $J -H "Host: $1" -o "$T/login.html" -w '%{http_code}' --data-urlencode "_csrf=$tk" --data-urlencode mode=admin --data-urlencode "email=$2" --data-urlencode "password=$3" "$B?p=login&mode=admin"; }
login alpha.yesmou.test dir@alpha.test "$PA" > /dev/null
code_in=$(curl -s -b $J -c $J -o /dev/null -w '%{http_code}' -H "Host: alpha.yesmou.test" "$B?p=admin")
[[ $code_in == 200 ]]; ok $? "connexion de la directrice d'alpha : espace d'administration ouvert"
grep -q "ymalpha" $J; ok $? "cookie de session propre à alpha (ymalpha)"
[[ $(curl -s -b $J -o /dev/null -w '%{http_code}' -H "Host: beta.yesmou.test" "$B?p=admin") == 302 ]]; ok $? "le même cookie envoyé à beta : refusé, renvoi vers la connexion"
SID=$(grep ymalpha $J | awk '{print $7}')
[[ $(curl -s -o /dev/null -w '%{http_code}' -H "Host: beta.yesmou.test" -H "Cookie: ymbeta=$SID" "$B?p=admin") == 302 ]]; ok $? "numéro de session d'alpha présenté à beta : refusé"
login beta.yesmou.test dir@alpha.test "$PA" > /dev/null
grep -q "incorrect" $T/login.html; ok $? "le compte d'alpha n'existe pas chez beta"
login beta.yesmou.test dir@beta.test "$PB" > /dev/null
[[ $(curl -s -b $J -c $J -o /dev/null -w '%{http_code}' -H "Host: beta.yesmou.test" "$B?p=admin") == 200 ]]; ok $? "la directrice de beta entre dans beta"

echo; echo "Mises à jour, un institut à la fois"
P alpha regler-version 0 > /dev/null
[[ $(code alpha.yesmou.test "?p=login") == 503 && $(code beta.yesmou.test "?p=login") == 200 ]]; ok $? "alpha pas à jour : « mise à jour en cours » ; beta non touché"
body alpha.yesmou.test "?p=login" | grep -q "Mise à jour en cours"; ok $? "message de mise à jour affiché"
MIG=$($Y migrer); RC=$?
[[ $RC == 0 ]] && grep -q "OK     alpha : schéma 0 → 1" <<<"$MIG" && grep -q "OK     beta" <<<"$MIG"; ok $? "« migrer » met alpha à jour et laisse beta tel quel, avec un compte rendu"
[[ $(code alpha.yesmou.test "?p=login") == 200 ]]; ok $? "alpha de nouveau en service après la mise à jour"
cp $T/alpha.sqlite $T/alpha.sqlite.bak; echo "ceci n'est pas une base" > $T/alpha.sqlite
MIG=$($Y migrer); RC=$?
[[ $RC != 0 ]] && grep -q "ÉCHEC  alpha" <<<"$MIG" && ! grep -q "beta" <<<"$MIG"; ok $? "panne d'alpha : arrêt net, beta non traité, code d'erreur"
MIG=$($Y migrer --continuer); RC=$?
[[ $RC != 0 ]] && grep -q "ÉCHEC  alpha" <<<"$MIG" && grep -q "OK     beta" <<<"$MIG"; ok $? "avec --continuer : beta est traité malgré la panne d'alpha"
[[ $(code beta.yesmou.test "?p=login") == 200 ]]; ok $? "beta continue de fonctionner pendant la panne d'alpha"
[[ $(code alpha.yesmou.test "?p=login") == 500 ]]; ok $? "base d'alpha illisible : erreur franche (et non un institut qui passerait pour « à jour »)"

echo; echo "Tâches de nuit, un institut à la fois"
CR=$(php cron.php); RC=$?
[[ $RC != 0 ]] && grep -q "ÉCHEC  alpha" <<<"$CR" && grep -q "OK     beta" <<<"$CR"; ok $? "tâche de nuit : alpha en panne n'empêche pas beta"
[[ $(P beta sauvegardes) == 1 ]]; ok $? "beta a bien sa sauvegarde"
[[ $(P alpha sauvegardes) == 0 && -z $(ls $DA/backups/*.part 2>/dev/null) ]]; ok $? "sauvegarde ratée d'alpha : aucun fichier faussement valide laissé"
cp $T/alpha.sqlite.bak $T/alpha.sqlite
sleep 1.2   # le nom d'une sauvegarde porte la seconde : deux sauvegardes dans la même seconde n'en font qu'une
CR=$(php cron.php); RC=$?
[[ $RC == 0 ]] && grep -q "OK     alpha" <<<"$CR" && grep -q "OK     beta" <<<"$CR"; ok $? "alpha réparé : les deux instituts passent"
[[ $(P alpha sauvegardes) == 1 && $(P beta sauvegardes) == 2 ]]; ok $? "chaque sauvegarde est dans le dossier de son institut"
ls $DA/backups/*.sql.gz > /dev/null 2>&1 && [[ -z $(ls $DB/backups/ | grep -i alpha) ]]; ok $? "dossiers de sauvegarde distincts"
$Y institut:suspendre beta > /dev/null
CR=$(php cron.php); ! grep -q "beta" <<<"$CR"; ok $? "un institut suspendu est ignoré par la tâche de nuit"
$Y institut:reactiver beta > /dev/null
$Y migrer > /dev/null; ok $? "tout est à jour à la fin"
[[ $(P alpha noms-familles) == "Famille Alpha" && $(P beta noms-familles) == "Famille Beta" ]]; ok $? "après pannes et réparations, les données de chaque institut sont intactes"

echo; echo "Chiffrement lisible partout (PHP du site web sans sodium)"
NOSOD="-d disable_functions=sodium_crypto_secretbox,sodium_crypto_secretbox_open"
PNS() { local s=$1; shift; YESMOU_INSTITUT=$s php $NOSOD tests/multi_probe.php "$@"; }
php -r 'require "app/tenant.php"; echo substr(seal("x", random_bytes(32)), 0, 3);' | grep -q '^o1:'; ok $? "nouveaux chiffrements au format openssl (o1), lisible par tous les PHP"
KB=$(P beta cle)
# un institut créé par une ancienne version : clés au format sodium (s1)
php -r 'require "app/tenant.php"; $mk=hex2bin(trim(shell_exec("grep -o \"master_key.*\" '$T'/central.php | grep -o \"[0-9a-f]\\{64\\}\""))); $p=new PDO("sqlite:'$T'/central.sqlite"); $r=$p->query("select app_key_enc from instituts where slug=\"beta\"")->fetchColumn(); $plain=unseal($r,$mk); $n=random_bytes(24); $s1="s1:".base64_encode($n.sodium_crypto_secretbox($plain,$n,$mk)); $p->prepare("update instituts set app_key_enc=? where slug=\"beta\"")->execute([$s1]);'
[[ $(SQ "select substr(app_key_enc,1,3) from instituts where slug='beta'" 2>/dev/null || php -r '$p=new PDO("sqlite:'$T'/central.sqlite"); echo $p->query("select substr(app_key_enc,1,3) from instituts where slug=\"beta\"")->fetchColumn();') == "s1:" ]]; ok $? "(préparation) clé de beta au format sodium"
[[ $(P beta cle) == "$KB" ]]; ok $? "avec sodium, beta se lit toujours"
PNS beta nom > $T/ns.txt 2>&1; [[ $? != 0 ]] && grep -q "central:recoder" $T/ns.txt; ok $? "PHP sans sodium : refus clair, qui indique la commande à lancer (central:recoder)"
$Y central:recoder | grep -q "OK     beta"; ok $? "central:recoder re-chiffre la clé de beta"
[[ $(PNS beta cle) == "$KB" && $(PNS beta nom) == "Institut Beta" ]]; ok $? "PHP sans sodium : beta se lit, avec la même clé qu'avant (aucune donnée perdue)"
[[ $(PNS alpha nom) == "Institut Alpha" ]]; ok $? "PHP sans sodium : alpha aussi"
$Y central:recoder | grep -q "Rien à recoder"; ok $? "central:recoder est sans effet la deuxième fois"

echo
if [[ $FAIL == 0 ]]; then echo "Tous les tests « plusieurs instituts » passent ($N)"; else echo "Des tests « plusieurs instituts » échouent"; exit 1; fi
