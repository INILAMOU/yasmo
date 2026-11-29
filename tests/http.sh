#!/usr/bin/env bash
# Parcours HTTP de bout en bout sur le serveur PHP intégré : bash tests/http.sh
set -u
cd "$(dirname "$0")/.."
T=$(mktemp -d); export YASMO_TEST_DIR=$T YASMO_CONFIG=$T/config.php YASMO_STORAGE=$T/storage
for f in $(find app tools public cron.php -name '*.php'); do php -l "$f" > /dev/null || { echo "  ✗ erreur de syntaxe : $f"; exit 1; }; done
php tests/run.php > "$T/unit.txt" || { cat "$T/unit.txt"; exit 1; }
php -S 127.0.0.1:8099 -t public > "$T/server.log" 2>&1 & PID=$!
trap 'kill $PID 2>/dev/null' EXIT
sleep 0.7
B=http://127.0.0.1:8099/index.php; J=$T/jar; FAIL=0
check() { # url label [expected text]
  local out code; out=$(curl -s -b $J -c $J -w '\n%{http_code}' "$B$1"); code=${out##*$'\n'}; body=${out%$'\n'*}
  if [[ $code != 200 ]] || grep -qiE 'Fatal error|Warning:|Notice:|Deprecated:|Uncaught' <<<"$body" || { [[ -n ${3:-} ]] && ! grep -q "$3" <<<"$body"; }; then
    echo "  ✗ $2 ($code)"; grep -iE 'Fatal|Warning|Notice|Deprecated|Uncaught' <<<"$body" | head -3; FAIL=1; else echo "  ✓ $2"; fi; }
token() { curl -s -b $J -c $J "$B$1" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }
post() { # url data... -> follows redirect, prints final page
  local tk; tk=$(token "$1"); curl -s -b $J -c $J -L -e "$B$1" -o "$T/last.html" -w "%{http_code}" --data-urlencode "_csrf=$tk" "${@:2}" "$B$1"; }

echo "Pages publiques"
check "?p=login" "connexion" "Votre espace"
check "?p=inscription" "inscription en ligne" "Demande d'inscription"
check "?p=candidature" "candidature enseignante" "Enseigner avec nous"
H=$(curl -sI "$B?p=inscription"); grep -q "frame-ancestors 'self' https://www.institutelanis.com" <<<"$H" && ! grep -qi "X-Frame-Options" <<<"$H" && echo "  ✓ formulaire affichable sur le site de l'institut seulement" || { echo "  ✗ en-tête d'affichage"; FAIL=1; }
grep -qi "Content-Security-Policy: script-src 'self'" <<<"$(curl -sI "$B?p=login")" && ! grep -rqE " on(click|change|submit)=" app public --include=*.php --include=*.js && echo "  ✓ politique des scripts : aucun script ni gestionnaire écrit dans les pages" || { echo "  ✗ politique des scripts"; FAIL=1; }
grep -qi "X-Frame-Options: SAMEORIGIN" <<<"$(curl -sI "$B?p=login")" && echo "  ✓ autres pages non affichables ailleurs" || { echo "  ✗ X-Frame-Options"; FAIL=1; }
CID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM courses WHERE name=?",["Anglais"]);')
SID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT subject_id FROM courses WHERE id=?",['"$CID"']);')
post "?p=candidature" --data-urlencode name="Nadia Candidate" --data-urlencode phone="+213 555 11 22 33" --data-urlencode "courses[]=$CID" --data-urlencode "d_day[]=1" --data-urlencode "d_from[]=09:00" --data-urlencode "d_to[]=12:00" --data-urlencode accept=1 --data-urlencode contract_ok=1 --data-urlencode contract_name="Nadia Candidate" --data-urlencode rib_type="RIP (BaridiMob)" --data-urlencode rib_number="00799999001234567890" > /dev/null
grep -q "Candidature bien reçue" "$T/last.html" && echo "  ✓ candidature envoyée" || { echo "  ✗ candidature"; grep -o 'flash bad[^<]*<' "$T/last.html"; FAIL=1; }
post "?p=inscription" --data-urlencode pour=moi --data-urlencode name="Inès Formulaire" --data-urlencode age=24 --data-urlencode gender=Féminin --data-urlencode "f[$SID][topics][]=$CID" \
  --data-urlencode "f[$SID][level]=Débutant" --data-urlencode "f[$SID][type]=Individuel" --data-urlencode "f[$SID][sessions]=1" --data-urlencode "f[$SID][minutes]=60" \
  --data-urlencode 'j[5][on]=1' --data-urlencode 'j[5][de]=14:00' --data-urlencode 'j[5][a]=16:00' --data-urlencode 'j[6][on]=1' --data-urlencode 'j[6][m][]=matin' --data-urlencode 'j[6][m][]=fajr' \
  --data-urlencode phone="+33 6 98 76 54 32" --data-urlencode accept=1 --data-urlencode tz=Europe/Paris > /dev/null
grep -q "Demande bien reçue" "$T/last.html" && echo "  ✓ inscription en ligne envoyée" || { echo "  ✗ inscription en ligne"; grep -o 'flash bad[^<]*<' "$T/last.html"; FAIL=1; }
post "?p=inscription" --data-urlencode pour=enfant --data-urlencode name="Garçon Grand" --data-urlencode age=12 --data-urlencode gender=Masculin --data-urlencode "f[$SID][topics][]=$CID" \
  --data-urlencode "f[$SID][level]=Débutant" --data-urlencode "f[$SID][type]=Individuel" --data-urlencode "f[$SID][sessions]=1" --data-urlencode "f[$SID][minutes]=60" \
  --data-urlencode 'j[5][on]=1' --data-urlencode 'j[5][de]=14:00' --data-urlencode 'j[5][a]=16:00' --data-urlencode phone="+33 6 98 76 54 33" --data-urlencode accept=1 > /dev/null
grep -q "10 ans. Pour un élève plus âgé" "$T/last.html" && ! grep -q "Demande bien reçue" "$T/last.html" && echo "  ✓ garçon de 12 ans : demande refusée (âge maximum 10 ans)" || { echo "  ✗ âge maximum des garçons"; FAIL=1; }
curl -s -b $J -c $J -L -o "$T/last.html" --data-urlencode _csrf=perime --data-urlencode first_name="Nom" --data-urlencode last_name="Gardé" "$B?p=inscription"
grep -q "Vos réponses sont conservées" "$T/last.html" && grep -q 'value="Gardé"' "$T/last.html" && echo "  ✓ page expirée : réponses conservées" || { echo "  ✗ page expirée"; FAIL=1; }
echo "Administration"
H=$(curl -s -D - -o /dev/null -c $T/jar0 "$B?p=login&mode=admin"); grep -i "set-cookie: yasmo=" <<<"$H" | grep -qi "expires" && { echo "  ✗ cookie administrateur durable"; FAIL=1; } || echo "  ✓ cookie de session fermé avec le navigateur"
curl -s -b $J -c $J -o /dev/null "$B?p=admin/parametres&t=contrat"   # lien d'une notification ouvert sans être connectée
code=$(post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123)
grep -q "Contrat des enseignantes" "$T/last.html" && echo "  ✓ notification : la page demandée s'ouvre après la connexion" || { echo "  ✗ page demandée après connexion"; FAIL=1; }
curl -s -b $J "$B?p=admin" | grep -q "class=\"day-head\"" && echo "  ✓ connexion administrateur" || { echo "  ✗ connexion administrateur ($code)"; FAIL=1; }
for pg in "admin" "admin/demandes" "admin/demandes&f=attente" "admin/demandes&f=inscrites" "admin/demandes&f=toutes" "admin/planning" "admin/planning&w=2026-10-05" "admin/eleves" "admin/eleves&st=tous&q=Moreau" \
  "admin/forfaits" "admin/forfaits&f=renouveler" "admin/forfaits&f=du" "admin/forfaits&f=tous" "admin/salaires" "admin/salaires&m=2026-10" "admin/parametres" "admin/parametres&t=catalogue" "admin/parametres&t=tarifs" \
  "admin/parametres&t=remuneration" "admin/parametres&t=reglages" "admin/parametres&t=messages" "admin/parametres&t=sources" "admin/parametres&t=comptes" "admin/parametres&t=journal" "admin/parametres&t=numeros" "admin/parametres&t=videos" "admin/parametres&t=videos&a=famille" "admin/enseignant&id=1" "admin/enseignant" \
  "admin/inscription&id=1" "admin/groupes" "admin/groupes&st=Ferm%C3%A9" "admin/famille&id=1" "admin/seance&id=1" "admin/import" "admin/essais" "admin/recherche" "admin/parametres&t=maj" "admin/parametres&t=controle" "admin/creneaux" "admin/parametres&t=controle&ens=1" "admin/pointees&by=autre" "admin/candidatures" "admin/enseignantes" "admin/enseignantes&v=cand" "admin/enseignantes&v=profils" "admin/pointees&k=essais" "admin/pointees&k=tous" "admin/essais&m=tous" "admin/demandes&essai=1" "admin/demandes&essai=0" "admin/demandes&essai=aprog" "admin/demandes&f=toutes&pg=2" "admin/forfaits&f=tous&pg=2&pgp=2" "admin/parametres&t=journal&pg=2" "admin/eleves&st=tous&pg=2" "admin/planning&v=cal" "admin/planning&v=cal&ens=1" "admin/inscrire&ens=1&jour=2&heure=10:00" "admin/famille-demandes&r=1" "admin/famille-demandes&k=FAM-1" "admin/parametres&t=contrat" "admin/enseignant&id=1" "admin/versements" "admin/contrat&id=1" "admin/salaires" "admin/direct" "admin/visites"; do check "?p=$pg" "$pg"; done

IRID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM requests WHERE name=?",["Inès Formulaire"]);')
check "?p=admin/demandes&id=$IRID" "demande en ligne : disponibilités affichées" "Sam 14:00–16:00"
grep -q "Télécharger" <<<"$(curl -s -b $J "$B?p=admin/parametres&t=sources")" && echo "  ✓ lien, code d'intégration et QR code du formulaire" || { echo "  ✗ panneau formulaire"; FAIL=1; }
echo "Parcours demande → inscription"
ANG=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM courses WHERE name=?",["Anglais"]);')
ASID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT subject_id FROM courses WHERE name=?",["Anglais"]);')
check "?p=admin/saisie" "page de saisie d'une demande" "Ajouter la demande"
check "?p=admin/inscrire" "page d'inscription directe" "Créer l'inscription"
check "?p=admin/nouveau" "page Nouvelle inscription (choix)" "Saisir une demande"
FID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT MIN(id) FROM families");')
post "?p=admin/famille&id=$FID" --data-urlencode act=student_add --data-urlencode id=$FID --data-urlencode first_name="Nouveau" --data-urlencode last_name="MEMBRE" --data-urlencode age=7 > /dev/null
grep -q "Nouveau MEMBRE ajouté" "$T/last.html" && grep -q "Ajouter un membre de la famille" "$T/last.html" && echo "  ✓ membre ajouté depuis la fiche famille" || { echo "  ✗ ajout de membre"; FAIL=1; }
printf '%%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%%%EOF\n' > "$T/livre.pdf"
TK=$(token "?p=admin/parametres&t=supports"); curl -s -b $J -c $J -L -o "$T/last.html" -F "_csrf=$TK" -F act=support_add -F scope=formation -F course_id=1 -F "title=Livre de test" -F "file=@$T/livre.pdf;type=application/pdf" "$B?p=admin/parametres&t=supports"
SUPID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo (int)val("SELECT MAX(id) FROM supports WHERE scope=?",["formation"]);')
CT=$(curl -s -b $J -o /dev/null -w '%{http_code} %{content_type}' "$B?p=fichier&sup=$SUPID")
grep -q "Livre de test" "$T/last.html" && [[ $CT == "200 application/pdf"* ]] && echo "  ✓ support de formation : fichier envoyé et ouvert par l'administration" || { echo "  ✗ support de formation ($CT)"; FAIL=1; }
grep -q "Formations" "$T/last.html" && echo "  ✓ formations de l'élève visibles sur sa fiche" || { echo "  ✗ formations sur la fiche"; FAIL=1; }
check "?p=admin/saisie" "saisie : choix d'un élève déjà inscrit" "Élève déjà inscrit"
YAC=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM teachers WHERE name LIKE ?",["Yacine%"]);')
post "?p=admin/inscrire" --data-urlencode act=enr_direct --data-urlencode who=new --data-urlencode first_name="Direct" --data-urlencode last_name="Web" --data-urlencode phone="+33611223344" \
  --data-urlencode "f[$ASID][topics][]=$ANG" --data-urlencode "f[$ASID][type]=Individuel" --data-urlencode "f[$ASID][minutes]=60" --data-urlencode teacher_id=$YAC \
  --data-urlencode 'slot_day[]=3' --data-urlencode 'slot_time[]=09:00' --data-urlencode hours=4 --data-urlencode start=2026-11-02 --data-urlencode amount=0 > /dev/null
grep -q "en dehors des disponibilités" "$T/last.html" && grep -q 'value="Web"' "$T/last.html" && echo "  ✓ inscription directe hors disponibilités : confirmation demandée, saisie gardée" || { echo "  ✗ inscription directe (confirmation)"; FAIL=1; }
post "?p=admin/inscrire" --data-urlencode act=enr_direct --data-urlencode who=new --data-urlencode first_name="Direct" --data-urlencode last_name="Web" --data-urlencode phone="+33611223344" \
  --data-urlencode "f[$ASID][topics][]=$ANG" --data-urlencode "f[$ASID][type]=Individuel" --data-urlencode "f[$ASID][minutes]=60" --data-urlencode teacher_id=$YAC \
  --data-urlencode 'slot_day[]=3' --data-urlencode 'slot_time[]=09:00' --data-urlencode hours=4 --data-urlencode start=2026-11-02 --data-urlencode amount=0 --data-urlencode force=1 > /dev/null
grep -q "Inscription créée" "$T/last.html" && grep -q "Direct Web" "$T/last.html" && echo "  ✓ inscription directe créée, fiche ouverte" || { echo "  ✗ inscription directe"; cp "$T/last.html" /tmp/claude-0/-home-claude/d77bdec9-ea33-542c-bd45-0a78bb3b17a1/scratchpad/dbg.html; FAIL=1; }
post "?p=admin/saisie" --data-urlencode act=dem_new --data-urlencode name="Hugo Martin" --data-urlencode phone="+33745002819" --data-urlencode audience=Adultes \
  --data-urlencode "f[$ASID][topics][]=$ANG" --data-urlencode "f[$ASID][level]=Intermédiaire" --data-urlencode "f[$ASID][type]=Individuel" --data-urlencode "f[$ASID][sessions]=1" --data-urlencode "f[$ASID][minutes]=60" \
  --data-urlencode 'j[1][on]=1' --data-urlencode 'j[1][de]=19:00' --data-urlencode 'j[1][a]=20:00' --data-urlencode wish_tz=alger > /dev/null
grep -q "Hugo Martin" "$T/last.html" && grep -q "Yacine Hamdi" "$T/last.html" && echo "  ✓ demande saisie, Yacine proposé" || { echo "  ✗ demande saisie"; FAIL=1; }
post "?p=admin/saisie" --data-urlencode act=dem_new --data-urlencode first_name="Sans" --data-urlencode last_name="Formation" --data-urlencode phone="+33745002000" --data-urlencode "j[1][on]=1" > /dev/null
grep -q "Cochez au moins une formation" "$T/last.html" && grep -q 'value="Formation"' "$T/last.html" && echo "  ✓ saisie incomplète : message clair, réponses gardées" || { echo "  ✗ saisie incomplète"; FAIL=1; }
RID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM requests WHERE name=?",["Hugo Martin"]);')
# envoi WhatsApp noté en arrière-plan (clic sur « Envoyer sur WhatsApp ») : réponse 204, étiquette sur la demande
TK=$(token "?p=admin/demandes&id=$RID"); CODE=$(curl -s -b $J -c $J -o /dev/null -w "%{http_code}" --data-urlencode "_csrf=$TK" --data-urlencode act=msg_track --data-urlencode id=$RID --data-urlencode kind=options "$B?p=admin/demandes")
[ "$CODE" = "204" ] && echo "  ✓ envoi WhatsApp noté (204)" || { echo "  ✗ envoi WhatsApp noté ($CODE)"; FAIL=1; }
check "?p=admin/demandes&f=reponse" "filtre Réponse attendue" "Options envoyées"
post "?p=admin/demandes&id=$RID" --data-urlencode act=dem_choice --data-urlencode id=$RID --data-urlencode choice=0 --data-urlencode hours=4 --data-urlencode discount=0 --data-urlencode go=propose > /dev/null
grep -q "Paiement reçu" "$T/last.html" && echo "  ✓ proposition envoyée, étape paiement" || { echo "  ✗ proposition"; FAIL=1; }
post "?p=admin/demandes&id=$RID" --data-urlencode act=dem_validate --data-urlencode id=$RID --data-urlencode amount=30 --data-urlencode method=Virement --data-urlencode start=2026-10-27 > /dev/null
grep -q "joignez le justificatif" "$T/last.html" && echo "  ✓ virement sans justificatif ni motif : refusé" || { echo "  ✗ virement sans justificatif accepté"; FAIL=1; }
post "?p=admin/demandes&id=$RID" --data-urlencode act=dem_validate --data-urlencode id=$RID --data-urlencode amount=30 --data-urlencode method=Virement --data-urlencode start=2026-10-27 --data-urlencode no_proof=1 --data-urlencode "no_proof_reason=Reçu par WhatsApp" > /dev/null
grep -q "Créé automatiquement" "$T/last.html" && grep -q "4 séances générées" "$T/last.html" && echo "  ✓ inscription validée : 4 séances" || { echo "  ✗ validation"; grep -o 'flash [a-z]*">[^<]*' "$T/last.html"; FAIL=1; }
! grep -q "Élève déjà connu" "$T/last.html" && grep -q "affectation d&#039;un nouvel élève" "$T/last.html" && grep -q "Code élève" "$T/last.html" && echo "  ✓ message d'affectation à l'enseignante prêt (fiche de l'élève)" || { echo "  ✗ message d'affectation"; FAIL=1; }
EIDH=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT enrollment_id FROM requests WHERE id=?",['"$RID"']);')
grep -q "Ouvrir la fiche de l.inscription" "$T/last.html" && echo "  ✓ demande inscrite : lien vers la fiche de l'inscription" || { echo "  ✗ lien demande → inscription"; FAIL=1; }
check "?p=admin/inscription&id=$EIDH" "fiche de l'inscription : demande d'origine et changement d'enseignante" "Mêmes jours et heures"
check "?p=admin/inscription&id=1" "fiche de l'inscription : choix du point de départ du recalcul" "Recalculer à partir de"
check "?p=admin/inscription&id=1" "fiche de l'inscription : durée de chaque créneau" "Durée du forfait"
check "?p=admin/inscrire" "inscription directe : durée de chaque créneau" "Durée du forfait"
check "?p=admin/planning&ens=1" "planning filtré par enseignante" "Planning"
check "?p=admin/pointees" "séances pointées (administration)" "Séances pointées"
check "?p=admin/pointees&m=2026-10&st=manquant&by=enseignante" "séances pointées : filtres" "Séances pointées"

grep -q "Demande d.origine" <<<"$(curl -s -b $J "$B?p=admin/inscription&id=$EIDH")" && echo "  ✓ demande d'origine consultable depuis l'inscription" || { echo "  ✗ demande d'origine"; FAIL=1; }
check "?p=admin/demandes&q=Hugo" "recherche dans les demandes (tous statuts)" "Hugo Martin"

check "?p=admin/enseignant&id=1" "fiche enseignante : liste de ses élèves" "Ses élèves"
check "?p=admin/eleves&ens=1" "élèves filtrés par enseignante" "Toutes les enseignantes"
curl -s -b $J -c $J -o "$T/last.html" "${B}?p=admin/eleves"
grep -q 'option value="1" selected' "$T/last.html" && grep -q "Effacer les filtres" "$T/last.html" && echo "  ✓ retour à la liste des élèves : le filtre est conservé" || { echo "  ✗ filtre des élèves perdu"; FAIL=1; }
curl -s -b $J -c $J -o "$T/last.html" "${B}?p=admin/famille&id=1"
grep -q "Retour à la liste des élèves" "$T/last.html" && echo "  ✓ fiche famille : lien de retour à la liste filtrée" || { echo "  ✗ lien de retour"; FAIL=1; }
curl -s -b $J -c $J -o /dev/null "${B}?p=admin/eleves&reset=1"
echo "Disponibilité ajoutée le bon jour"
grep -q '<option value="4">Vendredi</option>' <<<"$(curl -s -b $J "$B?p=admin/enseignant&id=1")" && echo "  ✓ liste des jours : la valeur est le numéro du jour" || { echo "  ✗ liste des jours"; FAIL=1; }
post "?p=admin/enseignant&id=1" --data-urlencode act=dispo_add --data-urlencode id=1 --data-urlencode weekday=4 --data-urlencode from=06:00 --data-urlencode to=07:30 > /dev/null
WD=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT weekday FROM availabilities WHERE teacher_id=1 AND start_min=360 AND end_min=450");')
[[ $WD == 4 ]] && echo "  ✓ plage du vendredi enregistrée le vendredi" || { echo "  ✗ plage enregistrée le jour $WD"; FAIL=1; }
echo "Recherche de créneau sans demande, propositions supplémentaires, séance d'essai"
ARA=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM courses WHERE name=?",["Arabe"]);')
ARSID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT subject_id FROM courses WHERE name=?",["Arabe"]);')
NREQ=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT COUNT(*) FROM requests");')
post "?p=admin/recherche" --data-urlencode act=search_run --data-urlencode age=30 --data-urlencode tz=Africa/Algiers --data-urlencode wish_tz=alger \
  --data-urlencode "f[$ARSID][topics][]=$ARA" --data-urlencode "f[$ARSID][level]=Débutant" --data-urlencode "f[$ARSID][type]=Individuel" --data-urlencode "f[$ARSID][sessions]=1" --data-urlencode "f[$ARSID][minutes]=30" > /dev/null
N2=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT COUNT(*) FROM requests");')
grep -q "Samira Belkacem" "$T/last.html" && grep -q "Inscrire directement avec le créneau coché" "$T/last.html" && [[ $NREQ == $N2 ]] && echo "  ✓ recherche : créneaux affichés, aucune demande enregistrée" || { echo "  ✗ recherche ($NREQ/$N2)"; FAIL=1; }
grep -q "autres propositions" "$T/last.html" && echo "  ✓ « Voir d'autres propositions » disponible" || { echo "  ✗ autres propositions"; FAIL=1; }
post "?p=admin/recherche" --data-urlencode act=search_use --data-urlencode sid=$ARSID --data-urlencode choice=3 --data-urlencode go=inscrire > /dev/null
grep -q "Créneau repris de la recherche" "$T/last.html" && grep -q "Créer l'inscription" "$T/last.html" && grep -q 'name="slot_time\[\]" step="900"[^>]*value="[0-9][0-9]:[0-9][0-9]"' "$T/last.html" && echo "  ✓ créneau repris dans l'inscription directe" || { echo "  ✗ reprise vers inscription directe"; FAIL=1; }
post "?p=admin/recherche" --data-urlencode act=search_use --data-urlencode sid=$ARSID --data-urlencode go=demande > /dev/null
grep -q "Critères repris de la recherche" "$T/last.html" && grep -q "Ajouter la demande" "$T/last.html" && echo "  ✓ critères repris dans la saisie d'une demande" || { echo "  ✗ reprise vers demande"; FAIL=1; }
post "?p=admin/saisie" --data-urlencode act=dem_new --data-urlencode first_name="Sara" --data-urlencode last_name="ESSAI" --data-urlencode phone="+33745009999" --data-urlencode audience=Adultes --data-urlencode trial=1 \
  --data-urlencode "f[$ARSID][topics][]=$ARA" --data-urlencode "f[$ARSID][level]=Débutant" --data-urlencode "f[$ARSID][type]=Individuel" --data-urlencode "f[$ARSID][sessions]=1" --data-urlencode "f[$ARSID][minutes]=60" > /dev/null
grep -q "Essai demandé" "$T/last.html" && grep -q "Programmer la séance d'essai" "$T/last.html" && echo "  ✓ demande avec essai : panneau de programmation" || { echo "  ✗ panneau essai"; FAIL=1; }
ERID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM requests WHERE name=?",["Sara ESSAI"]);')
PICK=$(grep -o 'option value="[0-9]*|[0-9-]*|[0-9]*"' "$T/last.html" | head -1 | sed 's/option value="//;s/"//')
post "?p=admin/demandes&id=$ERID" --data-urlencode act=trial_save --data-urlencode request_id=$ERID --data-urlencode "pick=$PICK" > /dev/null
grep -q "essai ESS0" "$T/last.html" && grep -q "Votre séance d" "$T/last.html" && echo "  ✓ essai programmé, message WhatsApp prêt" || { echo "  ✗ programmation essai ($PICK)"; grep -o 'flash [a-z]*" role="status">[^<]*' "$T/last.html"; FAIL=1; }
check "?p=admin/essais" "page des séances d'essai" "Sara ESSAI"
check "?p=admin/planning&w=$(cut -d"|" -f2 <<<"$PICK")" "essai visible au planning" "Essai"

echo "Accès enseignant et famille"
post "?p=admin/enseignant&id=1" --data-urlencode act=teacher_code --data-urlencode id=1 > /dev/null
TCODE=$(grep -o 'code personnel : [A-Z0-9]\{4\}-[A-Z0-9]\{4\}' "$T/last.html" | grep -o '[A-Z0-9]\{4\}-[A-Z0-9]\{4\}')
post "?p=admin/famille&id=1" --data-urlencode act=family_code --data-urlencode id=1 > /dev/null
FCODE=$(grep -o 'code personnel : [A-Z0-9]\{4\}-[A-Z0-9]\{4\}' "$T/last.html" | grep -o '[A-Z0-9]\{4\}-[A-Z0-9]\{4\}')
[[ -n $TCODE && -n $FCODE ]] && echo "  ✓ codes créés et message WhatsApp affiché" || { echo "  ✗ codes ($TCODE/$FCODE)"; FAIL=1; }
rm -f $J
post "?p=login" --data-urlencode mode=code --data-urlencode code=$TCODE > /dev/null
grep -q "Ma semaine" "$T/last.html" && echo "  ✓ connexion enseignante" || { echo "  ✗ connexion enseignante"; FAIL=1; }
for pg in prof prof/calendrier "prof/calendrier&w=2026-11-23" prof/eleves prof/disponibilites prof/aide prof/heures "prof/heures&m=2026-10" prof/pointees "prof/pointees&m=2026-10" prof/profil prof/contrat; do check "?p=$pg" "$pg"; done
{ curl -s -b $J -o /dev/null -w '%{http_code}' "$B?p=admin" | grep -q 403 && echo "  ✓ (403 attendu)"; }
post "?p=prof/disponibilites" --data-urlencode act=dispo_add --data-urlencode weekday=6 --data-urlencode from=09:00 --data-urlencode to=12:00 > /dev/null
grep -q "Plage ajoutée" "$T/last.html" && echo "  ✓ disponibilité ajoutée" || { echo "  ✗ disponibilité"; FAIL=1; }
curl -s -b $J "$B?p=prof" | grep -q "accepter le contrat" && echo "  ✓ bandeau : contrat à accepter" || { echo "  ✗ bandeau contrat"; FAIL=1; }
post "?p=prof/profil" --data-urlencode act=contract_accept --data-urlencode contract_ok=1 --data-urlencode contract_name="Enseignante Test" > /dev/null
grep -q "le contrat est accepté" "$T/last.html" && echo "  ✓ contrat accepté par l'enseignante" || { echo "  ✗ contrat accepté"; FAIL=1; }
post "?p=prof/profil" --data-urlencode act=room_save --data-urlencode zoom_link="https://us05web.zoom.us/j/999?pwd=t" --data-urlencode meet_link="https://meet.google.com/abc-defg-hij" --data-urlencode room_pref=meet > /dev/null
grep -q "sur Google Meet par défaut" "$T/last.html" && echo "  ✓ salle de cours : Zoom et Google Meet, Meet par défaut" || { echo "  ✗ salle de cours"; FAIL=1; }
post "?p=prof/profil" --data-urlencode act=room_save --data-urlencode meet_link="https://meet.google.com/pas-bon" --data-urlencode room_pref=meet > /dev/null
grep -q "abc-defg-hij" "$T/last.html" && grep -q "Lien Google Meet attendu" "$T/last.html" && echo "  ✓ lien Meet mal formé refusé" || { echo "  ✗ lien Meet refusé"; FAIL=1; }
SPC=$(curl -s -b $J "$B?p=prof/supports" | grep -o 'name="course_id" required><option value="">— choisir —</option><option value="[0-9]*"' | grep -o '[0-9]*"$' | tr -d '"')
post "?p=prof/supports" --data-urlencode act=support_add --data-urlencode scope=proposition --data-urlencode course_id=$SPC --data-urlencode title="Fiche des voyelles" --data-urlencode url="https://exemple.org/voyelles" --data-urlencode rights=1 > /dev/null
grep -q "proposé à l" "$T/last.html" && grep -q "en attente de validation" "$T/last.html" && echo "  ✓ enseignante : support proposé à l'institut, en attente" || { echo "  ✗ proposition de support ($SPC)"; grep -o "class=\"flash[^>]*>[^<]*" "$T/last.html"; FAIL=1; }
post "?p=prof/profil" --data-urlencode act=rib_update --data-urlencode rib_type="RIP (BaridiMob)" --data-urlencode rib_holder="Enseignante Test" --data-urlencode rib_number="0079 9999 0000 1111 2222" > /dev/null
grep -q "en cours de vérification" "$T/last.html" && ! grep -q "1111 2222" "$T/last.html" && echo "  ✓ RIB envoyé, masqué, en attente de vérification" || { echo "  ✗ RIB enseignante"; FAIL=1; }
TSID=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";$t=(int)val("SELECT teacher_id FROM sessions WHERE status=? ORDER BY id LIMIT 1",["Prévue"]);$s=(int)val("SELECT id FROM sessions WHERE teacher_id=? AND status=? ORDER BY date LIMIT 1",[$t,"Prévue"]);q("UPDATE sessions SET date=? WHERE id=?",[add_days(today(),-1),$s]);echo $s;')
curl -s -b $J "$B?p=prof" | grep -q 'data-open="fait' && echo "  ✓ enseignante : bouton « Faite… » avec rapport" || echo "  · (pas de séance passée chez cette enseignante)"
post "?p=prof" --data-urlencode act=sess_status --data-urlencode id=$TSID --data-urlencode status=Faite --data-urlencode actual_min=40 --data-urlencode content= > /dev/null
ST1=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT status FROM sessions WHERE id=?",['$TSID']);')
post "?p=prof" --data-urlencode act=sess_status --data-urlencode id=$TSID --data-urlencode status=Faite --data-urlencode actual_min=40 --data-urlencode "content=Lettres alif à tha" --data-urlencode progress=Acquis > /dev/null
ST2=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";$s=row("SELECT status, actual_min, report_content FROM sessions WHERE id=?",['$TSID']);echo $s["status"]."|".$s["actual_min"]."|".$s["report_content"];')
[[ $ST1 == "Prévue" && $ST2 == "Faite|40|Lettres alif à tha" ]] && echo "  ✓ pointage : rapport obligatoire, durée réelle 40 min enregistrée" || { echo "  ✗ pointage avec rapport ($ST1 / $ST2)"; FAIL=1; }
rm -f $J
post "?p=login" --data-urlencode mode=code --data-urlencode code=$FCODE > /dev/null
curl -s -b $J -D - -o /dev/null "$B?p=famille" | grep -i "set-cookie: yasmo=" | grep -qi "expires" && echo "  ✓ famille : reste connectée sur son appareil" || { echo "  ✗ cookie famille"; FAIL=1; }
grep -q "Bonjour" "$T/last.html" && grep -q "Lina Moreau" "$T/last.html" && grep -q "Adam Moreau" "$T/last.html" && echo "  ✓ espace famille : Lina et Adam sur un seul accès" || { echo "  ✗ espace famille"; FAIL=1; }
post "?p=famille/tickets" --data-urlencode act=ticket_new --data-urlencode category=connexion --data-urlencode subject="Je ne vois pas les devoirs" --data-urlencode body="La page reste blanche sur mon téléphone." > /dev/null
grep -q "Ticket envoyé" "$T/last.html" && grep -q "TKT" "$T/last.html" && echo "  ✓ famille : ticket envoyé, suivi dans « Mes tickets »" || { echo "  ✗ ticket famille"; FAIL=1; }
for pg in famille famille/inscrire famille/aide famille/seances famille/paiements "famille/renouveler&e=1"; do check "?p=$pg" "$pg"; done
check "?p=famille" "bouton Demander un changement" "Demander un changement"
CF=$(curl -s -b $J -o /dev/null -w '%{http_code}' "$B?p=fichier&sup=$SUPID"); [[ $CF == 404 ]] && echo "  ✓ famille : la bibliothèque de l'institut reste fermée" || { echo "  ✗ famille voit la bibliothèque ($CF)"; FAIL=1; }
curl -s -b $J "$B?p=famille/inscrire" | grep -q 'name="first_name"' && echo "  ✓ famille : prénom et nom séparés" || { echo "  ✗ prénom famille"; FAIL=1; }
LINA=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM students WHERE name=?",["Lina Moreau"]);')
read TAJ AMEL CSID <<<"$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT id FROM courses WHERE name=?",["Règles du Tajwid"])," ",val("SELECT id FROM courses WHERE name=?",["Amélioration de la récitation"])," ",val("SELECT subject_id FROM courses WHERE name=?",["Règles du Tajwid"]);')"
post "?p=famille/inscrire" --data-urlencode act=new_request --data-urlencode student=$LINA --data-urlencode "f[$CSID][topics][]=$TAJ" --data-urlencode "f[$CSID][topics][]=$AMEL" \
  --data-urlencode "f[$ASID][topics][]=$ANG" --data-urlencode 'j[0][on]=1' --data-urlencode 'j[0][m][]=soir' --data-urlencode 'j[6][on]=1' --data-urlencode 'j[6][m][]=fajr' --data-urlencode tz=Europe/Paris > /dev/null
grep -q "2 demandes envoyées" "$T/last.html" && echo "  ✓ espace famille : 2 formations (dont une à 2 parties) = 2 demandes" || { echo "  ✗ nouvelle inscription famille"; grep -o 'flash [a-z]*">[^<]*' "$T/last.html"; FAIL=1; }
[[ $(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT wish_ranges FROM requests WHERE source=? AND topics IS NOT NULL",["Espace famille"]);') == 0:* ]] && echo "  ✓ disponibilités par jour enregistrées" || { echo "  ✗ disponibilités famille"; FAIL=1; }
# renouvellement groupé : un justificatif pour deux inscriptions
check "?p=famille/renouveler_groupe" "renouvellement groupé : page" "Renouveler plusieurs forfaits"
EIDS=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo implode(" ", array_column(rows("SELECT id FROM enrollments WHERE status=? ORDER BY id LIMIT 2", ["Active"]), "id"));')
set -- $EIDS
php -r '$i=imagecreatetruecolor(40,20);imagepng($i,"'"$T"'/preuve.png");'
tk=$(token "?p=famille/renouveler_groupe")
curl -s -b $J -c $J -L -e "$B?p=famille/renouveler_groupe" -o "$T/last.html" -F _csrf=$tk -F act=renew_multi -F "pick[$1]=1" -F "hours[$1]=4" -F method=Virement -F proof=@"$T/preuve.png;type=image/png" "$B?p=famille/renouveler_groupe"
grep -q "au moins deux inscriptions" "$T/last.html" && echo "  ✓ renouvellement groupé : une seule inscription cochée refusée" || { echo "  ✗ garde-fou groupé"; FAIL=1; }
curl -s -b $J -c $J -L -e "$B?p=famille/renouveler_groupe" -o "$T/last.html" -F _csrf=$tk -F act=renew_multi -F "pick[$1]=1" -F "pick[$2]=1" -F "hours[$1]=4" -F "hours[$2]=4" -F method=Virement -F proof=@"$T/preuve.png;type=image/png" "$B?p=famille/renouveler_groupe"
N=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo val("SELECT COUNT(*) FROM requests WHERE kind=? AND history LIKE ? AND proof_path IS NOT NULL",["renouvellement","%paiement groupé de 2%"]);')
[[ $N == 2 ]] && grep -q "pour 2 inscriptions" "$T/last.html" && echo "  ✓ renouvellement groupé : 2 demandes, un seul justificatif" || { echo "  ✗ renouvellement groupé ($N)"; grep -o 'flash [a-z]*">[^<]*' "$T/last.html"; FAIL=1; }
php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";q("UPDATE requests SET status=? WHERE kind=? AND history LIKE ?",[DEM_CLASSEE,"renouvellement","%paiement groupé%"]);'
# renouvellement sans justificatif refusé, puis avec
curl -s -b $J "$B?p=famille/renouveler&e=2" | grep -q 'Coordonnées pour le paiement' && echo "  ✓ famille : coordonnées de paiement et référence sur la page Renouveler" || { echo "  ✗ coordonnées de paiement"; FAIL=1; }
curl -s -b $J "$B?p=famille/renouveler&e=2" | grep -q 'name="hours" type="number"' && echo "  ✓ famille : nombre d'heures libre, forfait standard proposé" || { echo "  ✗ heures libres famille"; FAIL=1; }
post "?p=famille/renouveler&e=2" --data-urlencode act=renew --data-urlencode id=2 --data-urlencode hours=2,5 --data-urlencode method=Virement > /dev/null
grep -q "nombre entier de séances" "$T/last.html" && echo "  ✓ famille : morceau de séance refusé" || { echo "  ✗ garde-fou séance"; FAIL=1; }
post "?p=famille/renouveler&e=2" --data-urlencode act=renew --data-urlencode id=2 --data-urlencode hours=8 --data-urlencode method=Virement > /dev/null
grep -q "Joignez le justificatif" "$T/last.html" && echo "  ✓ renouvellement refusé sans justificatif" || { echo "  ✗ refus sans justificatif"; FAIL=1; }
php -r '$i=imagecreatetruecolor(40,20);imagepng($i,"'"$T"'/preuve.png");'
tk=$(token "?p=famille/renouveler&e=2")
curl -s -b $J -c $J -L -e "$B?p=famille/renouveler&e=2" -o "$T/last.html" -F _csrf=$tk -F act=renew -F id=2 -F hours=8 -F method=Virement -F proof=@"$T/preuve.png;type=image/png" "$B?p=famille/renouveler&e=2"
grep -q "Demande et justificatif envoyés" "$T/last.html" && grep -q "en cours de vérification" "$T/last.html" && echo "  ✓ renouvellement envoyé avec justificatif" || { echo "  ✗ renouvellement avec justificatif"; grep -o 'flash [a-z]*">[^<]*' "$T/last.html"; FAIL=1; }
curl -s -b $J -o /dev/null -w '%{http_code}' "$B?p=admin" | grep -q 403 && echo "  ✓ administration interdite à la famille (403)"
echo "Réception signée des formulaires"
BODY='{"sheet":"Inscription Cours Anglais","answers":{"Horodateur":"19/10/2026 01:28:15","Nom et Prénom de l’élève":"Diaby Mahawa","Numéro WhatsApp avec indicatif":"0764247810","Catégorie d'"'"'age":"Adultes","Niveau":"Débutant","Genre":"Féminin","Âge":"19","Choix du programme":"Anglais","Nombre d’heures de cours par semaine":"1 h","Formule d’apprentissage ":"En individuel","Nombre de séance par semaine :":"1 fois par semaine","Vos disponibilités  en jours : ":"Mardi","Vos disponibilités en heurs : ":"À partir de 18h "}}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac test-secret | sed 's/.*= //')
R=$(curl -s -H "X-Signature: $SIG" -H 'Content-Type: application/json' --data-binary "$BODY" "$B?p=api/intake"); echo "  réponse : $R"
grep -q '"demandes_creees":1' <<<"$R" && echo "  ✓ demande créée depuis le formulaire" || FAIL=1
R=$(curl -s -H "X-Signature: $SIG" --data-binary "$BODY" "$B?p=api/intake"); grep -q '"demandes_creees":0' <<<"$R" && echo "  ✓ renvoi ignoré (pas de doublon)" || FAIL=1
R=$(curl -s -o /dev/null -w '%{http_code}' -H "X-Signature: 00" --data-binary "$BODY" "$B?p=api/intake"); [[ $R == 401 ]] && echo "  ✓ signature invalide refusée (401)" || { echo "  ✗ signature ($R)"; FAIL=1; }
echo "Double vérification de l'administration"
rm -f $J
post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 > /dev/null
post "?p=admin/parametres&t=comptes" --data-urlencode act=totp_start > /dev/null
SECRET=$(grep -o 'word-break:break-all;margin:4px 0 12px">[A-Z2-7 ]*<' "$T/last.html" | head -1 | sed 's/.*">//;s/<//;s/ //g')
grep -q '<svg xmlns="http://www.w3.org/2000/svg"' "$T/last.html" && echo "  ✓ QR code affiché (généré par l'application)" || { echo "  ✗ QR code absent"; FAIL=1; }
OTP=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo totp_code("'"$SECRET"'", intdiv(time(),30));')
post "?p=admin/parametres&t=comptes" --data-urlencode act=totp_confirm --data-urlencode otp=$OTP > /dev/null
grep -q "Vos codes de secours" "$T/last.html" && echo "  ✓ activation par QR code / clé, codes de secours affichés" || { echo "  ✗ activation 2FA"; grep -o 'flash [a-z]*" role="status">[^<]*' "$T/last.html"; FAIL=1; }
R=$(curl -s -b $J -o /dev/null -w '%{redirect_url}' "$B?p=logout"); [[ $R == *mode=admin* ]] && echo "  ✓ déconnexion administrateur : retour à la page administrateur" || { echo "  ✗ déconnexion ($R)"; FAIL=1; }
rm -f $J
post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 > /dev/null
grep -q "Double vérification" "$T/last.html" && echo "  ✓ le mot de passe seul mène à l'étape du code" || { echo "  ✗ étape 2FA"; FAIL=1; }
R=$(curl -s -b $J -o /dev/null -w '%{http_code} %{redirect_url}' "$B?p=admin"); [[ $R == 302* ]] && echo "  ✓ administration inaccessible avant le code" || { echo "  ✗ accès avant code ($R)"; FAIL=1; }
OTP=$(php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php";echo totp_code("'"$SECRET"'", intdiv(time(),30));')
post "?p=login" --data-urlencode mode=admin2fa --data-urlencode otp=$OTP > /dev/null
grep -q "class=\"day-head\"" "$T/last.html" && echo "  ✓ connecté après le code" || { echo "  ✗ connexion avec code"; FAIL=1; }
php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php"; q("UPDATE admins SET active = 0 WHERE email = ?", ["admin@test.fr"]);'
R=$(curl -s -b $J -o /dev/null -w '%{http_code}' "$B?p=admin"); [[ $R == 302 ]] && echo "  ✓ compte désactivé : session coupée immédiatement" || { echo "  ✗ désactivation ($R)"; FAIL=1; }
echo "Session administrateur : 1 h sans activité"
J2=$T/jar2; rm -f $J2
tk=$(curl -s -b $J2 -c $J2 "$B?p=login&mode=admin" | grep -o 'name="_csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
php -r 'putenv("YASMO_CONFIG='"$YASMO_CONFIG"'");require "app/bootstrap.php"; q("UPDATE admins SET active = 1, totp_enabled = 0 WHERE email = ?", ["admin@test.fr"]); q("DELETE FROM login_attempts");'
curl -s -b $J2 -c $J2 -o /dev/null --data-urlencode _csrf=$tk -d mode=admin -d email=admin@test.fr -d password=motdepasse123 "$B?p=login&mode=admin"
R=$(curl -s -b $J2 -o /dev/null -w '%{http_code}' "$B?p=admin"); [[ $R == 200 ]] && echo "  ✓ connecté" || { echo "  ✗ connexion ($R)"; FAIL=1; }
SID=$(awk '$6=="yasmo"{print $7}' $J2 | tail -1); F="$T/storage/sessions/sess_$SID"
[[ -f $F ]] && sed -i -E 's/seen\|i:[0-9]+/seen|i:1000/' "$F"
R=$(curl -s -b $J2 -o /dev/null -w '%{redirect_url}' "$B?p=admin"); [[ $R == *expire=1* ]] && echo "  ✓ après 1 h sans activité : retour à la connexion" || { echo "  ✗ expiration ($R)"; FAIL=1; }
curl -s "$B?p=login&mode=admin&expire=1" | grep -q "sans activité" && echo "  ✓ message expliquant la fermeture" || { echo "  ✗ message d'expiration"; FAIL=1; }
echo "Vider les données puis données de démonstration"
rm -f $J
post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 > /dev/null
post "?p=admin/import" --data-urlencode act=data_reset --data-urlencode confirm=VIDER --data-urlencode password=motdepasse123 > /dev/null
grep -q "Remplir avec des données de démonstration" "$T/last.html" && echo "  ✓ base vidée : bouton de démonstration proposé" || { echo "  ✗ vider / bouton démo"; grep -o 'flash [a-z]*" role="status">[^<]*' "$T/last.html"; FAIL=1; }
post "?p=admin/import" --data-urlencode act=demo_fill > /dev/null
grep -q "Données de démonstration créées" "$T/last.html" && grep -q "Tout est fictif" "$T/last.html" && echo "  ✓ données de démonstration créées, bandeau affiché" || { echo "  ✗ démo"; grep -o 'flash [a-z]*" role="status">[^<]*' "$T/last.html"; FAIL=1; }
for pg in "admin" "admin/demandes" "admin/essais" "admin/planning" "admin/eleves" "admin/groupes" "admin/forfaits" "admin/salaires" "admin/recherche"; do check "?p=$pg" "démo : $pg" "Tout est fictif"; done
echo "Téléphone gardé (administration)"
rm -f $J; post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 --data-urlencode trust=1 > /dev/null
grep -q "yasmo_dev" $J && echo "  ✓ cookie d'appareil gardé posé" || { echo "  ✗ cookie appareil"; FAIL=1; }
dropsess() { awk -F'\t' '$6 != "yasmo"' $J > $J.tmp && mv $J.tmp $J; }
dropsess; check "?p=admin/salaires" "session rouverte sans mot de passe (navigateur refermé)"
curl -s -b $J -c $J -L "$B?p=admin/versements" | grep -q "Confirmer votre identité" && echo "  ✓ liste de versement : confirmation demandée" || { echo "  ✗ confirmation demandée"; FAIL=1; }
post "?p=admin/confirmer&r=p%3Dadmin%2Fversements" --data-urlencode act=reauth --data-urlencode "r=p=admin/versements" --data-urlencode secret=mauvais > /dev/null
grep -q "Mot de passe incorrect" "$T/last.html" && echo "  ✓ mauvais mot de passe refusé" || { echo "  ✗ reauth refus"; FAIL=1; }
post "?p=admin/confirmer&r=p%3Dadmin%2Fversements" --data-urlencode act=reauth --data-urlencode "r=p=admin/versements" --data-urlencode secret=motdepasse123 > /dev/null
grep -q "Liste de versement" "$T/last.html" && echo "  ✓ identité confirmée : retour à la liste de versement" || { echo "  ✗ reauth ok"; FAIL=1; }
check "?p=admin/parametres&t=comptes" "Mes appareils gardés" "cet appareil"
TID=$(curl -s -b $J "$B?p=admin/enseignantes" | grep -o "admin%2Fenseignant&id=[0-9]*" | head -1 | grep -o "[0-9]*$")
post "?p=admin/enseignant&id=$TID" --data-urlencode act=rib_admin_set --data-urlencode id=$TID --data-urlencode "rib_type=RIP (BaridiMob)" --data-urlencode rib_holder="Titulaire Test" --data-urlencode rib_number=00799999001234567890 > /dev/null
post "?p=admin/enseignant&id=$TID" --data-urlencode act=rib_reveal --data-urlencode id=$TID > /dev/null
grep -q 'id="ribnum0"[^>]*>0079 9999 0012 3456 7890' "$T/last.html" && echo "  ✓ « Afficher le numéro » : numéro complet dans le cadre du compte" || { echo "  ✗ afficher le RIB"; cp "$T/last.html" /tmp/claude-0/-home-claude/d77bdec9-ea33-542c-bd45-0a78bb3b17a1/scratchpad/last_rib.html; FAIL=1; }
curl -s -b $J "$B?p=admin/enseignant&id=$TID" | grep -q "3456 7890" && { echo "  ✗ RIB resté affiché"; FAIL=1; } || echo "  ✓ numéro de nouveau masqué ensuite"
DID=$(grep -o 'name="act" value="device_revoke"><input type="hidden" name="id" value="[0-9]*"' <(curl -s -b $J "$B?p=admin/parametres&t=comptes") | grep -o '[0-9]*"$' | tr -d '"' | head -1)
post "?p=admin/parametres&t=comptes" --data-urlencode act=device_revoke --data-urlencode id=$DID > /dev/null
R=$(curl -s -b $J -c $J -o /dev/null -w '%{http_code}' "$B?p=admin"); [[ $R == 302 ]] && echo "  ✓ appareil déconnecté : retour à la connexion" || { echo "  ✗ appareil déconnecté ($R)"; FAIL=1; }
rm -f $J; post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 --data-urlencode trust=1 > /dev/null
curl -s -b $J -c $J -o /dev/null "$B?p=logout"; dropsess
R=$(curl -s -b $J -c $J -o /dev/null -w '%{http_code}' "$B?p=admin"); [[ $R == 302 ]] && echo "  ✓ « Se déconnecter » : le téléphone n'est plus gardé" || { echo "  ✗ logout appareil ($R)"; FAIL=1; }
rm -f $J; post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 > /dev/null
grep -q "yasmo_dev" $J && { echo "  ✗ cookie appareil sans case cochée"; FAIL=1; } || echo "  ✓ sans la case : session courte habituelle"
echo "Droits par poste"
rm -f $J; post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 > /dev/null
SRID=$(curl -s -b $J "$B?p=admin/parametres&t=comptes" | grep -o '<option value="[0-9]*">Secrétaire</option>' | head -1 | grep -o '[0-9]*')
post "?p=admin/parametres&t=comptes" --data-urlencode act=admin_add --data-urlencode name="Sara Secrétaire" --data-urlencode email=sara@test.fr --data-urlencode password=motdepasse456 --data-urlencode role_id=$SRID > /dev/null
grep -q "Compte administrateur ajouté" "$T/last.html" && echo "  ✓ compte Secrétaire créé avec son poste" || { echo "  ✗ création secrétaire"; FAIL=1; }
grep -q 'id="postes"' "$T/last.html" && echo "  ✓ Directrice : tableau des postes et droits" || { echo "  ✗ tableau des postes"; FAIL=1; }
SPID=$(curl -s -b $J "$B?p=admin/parametres&t=supports" | grep -o 'name="act" value="support_decide"><input type="hidden" name="id" value="[0-9]*"' | head -1 | grep -o '[0-9]*"$' | tr -d '"')
post "?p=admin/parametres&t=supports" --data-urlencode act=support_decide --data-urlencode id=$SPID --data-urlencode decision=ok --data-urlencode title="Fiche des voyelles" > /dev/null
grep -q "Support validé" "$T/last.html" && grep -q "proposé par" "$T/last.html" && echo "  ✓ administration : proposition validée, dans la bibliothèque avec le nom de l'auteure" || { echo "  ✗ validation support ($SPID)"; FAIL=1; }
TKID=$(curl -s -b $J "$B?p=admin/tickets" | grep -o "admin%2Ftickets&amp;id=[0-9]*\|admin%2Ftickets&id=[0-9]*" | head -1 | grep -o "[0-9]*$")
post "?p=admin/tickets&id=$TKID" --data-urlencode act=ticket_reply --data-urlencode id=$TKID --data-urlencode body="Pouvez-vous vider le cache ?" --data-urlencode "status=En attente de votre réponse" > /dev/null
grep -q "Réponse envoyée" "$T/last.html" && grep -q "Pouvez-vous vider le cache" "$T/last.html" && echo "  ✓ administration : ticket ouvert, réponse envoyée, état changé" || { echo "  ✗ réponse ticket admin"; FAIL=1; }
EIDF=$(curl -s -b $J "$B?p=admin/forfaits&f=tous" | grep -o "admin%2Finscription&amp;id=[0-9]*\|admin%2Finscription&id=[0-9]*" | head -1 | grep -o "[0-9]*$")
post "?p=admin/inscription&id=$EIDF" --data-urlencode act=enr_status --data-urlencode id=$EIDF --data-urlencode status=Terminée > /dev/null
grep -q "Choisissez le motif" "$T/last.html" && echo "  ✓ fin d'inscription sans motif refusée" || { echo "  ✗ fin sans motif"; FAIL=1; }
post "?p=admin/inscription&id=$EIDF" --data-urlencode act=enr_status --data-urlencode id=$EIDF --data-urlencode status=Terminée --data-urlencode "end_reason=Objectif atteint" > /dev/null
grep -q "enseignante prévenue" "$T/last.html" && grep -q "Fin des cours : message à l'enseignante" "$T/last.html" && grep -q "motif : <b>Objectif atteint" "$T/last.html" && echo "  ✓ fin d'inscription : motif, enseignante prévenue, message prêt" || { echo "  ✗ fin d'inscription"; FAIL=1; }
rm -f $J; post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=sara@test.fr --data-urlencode password=motdepasse456 > /dev/null
H=$(curl -s -b $J "$B?p=admin"); grep -q 'admin%2Fdemandes' <<<"$H" && ! grep -q 'href="index.php?p=admin%2Fsalaires"' <<<"$H" && echo "  ✓ menu de la Secrétaire : sans Salaires" || { echo "  ✗ menu secrétaire"; FAIL=1; }
R=$(curl -s -b $J -o "$T/den.html" -w '%{http_code}' "$B?p=admin/salaires"); [[ $R == 403 ]] && grep -q "Accès non autorisé" "$T/den.html" && echo "  ✓ Salaires refusés même en tapant l'adresse (403)" || { echo "  ✗ salaires refusés ($R)"; FAIL=1; }
R=$(curl -s -b $J -o /dev/null -w '%{http_code}' "$B?p=admin/parametres&t=maj"); [[ $R == 403 ]] && echo "  ✓ Mise à jour refusée" || { echo "  ✗ maj refusée ($R)"; FAIL=1; }
post "?p=admin/salaires" --data-urlencode act=payroll_close --data-urlencode id=1 --data-urlencode month=2026-10 > /dev/null
grep -q "ne permet pas cette action" "$T/last.html" && echo "  ✓ action interdite refusée par le serveur" || { echo "  ✗ action refusée"; FAIL=1; }
curl -s -b $J "$B?p=admin/forfaits" | grep -q "Consultation seule" && echo "  ✓ Forfaits en consultation seule" || { echo "  ✗ consultation seule"; FAIL=1; }
check "?p=admin/demandes" "Secrétaire : Demandes accessibles"
curl -s -b $J -L "$B?p=admin/parametres" | grep -q 'aria-current="page">Messages WhatsApp' && echo "  ✓ Secrétaire : Paramètres ouvre son premier onglet autorisé" || { echo "  ✗ premier onglet autorisé"; FAIL=1; }
echo "Lien personnel de paiement"
export ELANIS_ROOT=$(pwd)
cat > $T/mk.php <<'PHP'
<?php
require getenv('ELANIS_ROOT') . '/app/bootstrap.php'; require_once APP . '/intake.php';
$C = (int) val("SELECT id FROM courses WHERE name = 'Arabe'");
$id = create_request(['name' => 'Lina Moreau', 'phone' => '+33600000001', 'parent_name' => 'Claire', 'audience' => 'Enfants', 'level' => 'Débutant', 'course_id' => $C, 'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60, 'days' => [0, 2], 'wish_min' => 18 * 60, 'wish_is_alger' => true], 'Test');
update('requests', $id, ['status' => DEM_PROPOSE, 'held_until' => gmdate('Y-m-d H:i:s', time() + 7200)]);
$r = row('SELECT * FROM requests WHERE id = ?', [$id]);
echo $id, ' ', pay_token($r);
PHP
read RID TK <<<"$(php $T/mk.php)"
echo "id=$RID tk=$TK"
check "?p=paiement&t=$TK" "page de paiement" "Envoyer mon justificatif"
check "?p=paiement&t=zzz" "lien invalide" "Lien non valable"
H=$(curl -s "$B?p=paiement&t=$TK"); grep -q "+33600000001\|0600000001" <<<"$H" && { echo "  ✗ téléphone affiché"; FAIL=1; } || echo "  ✓ aucun numéro affiché"
printf 'x' > $T/bad.txt; printf '%%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%%%EOF' > $T/ok.pdf
tk=$(token "?p=paiement&t=$TK")
curl -s -o $T/last.html --form-string method=Virement -F proof=@$T/bad.txt "$B?p=paiement&t=$TK"
grep -q "Format accepté" $T/last.html && echo "  ✓ fichier texte refusé (envoi sans session ni jeton de page)" || { echo "  ✗ fichier texte"; FAIL=1; }
tk=$(token "?p=paiement&t=$TK")
curl -s -b $J -c $J -o $T/last.html --form-string _csrf=$tk --form-string method=Virement -F proof=@$T/ok.pdf "$B?p=paiement&t=$TK"
grep -q "Justificatif bien reçu" $T/last.html && echo "  ✓ justificatif envoyé" || { echo "  ✗ envoi"; grep -o 'flash bad[^<]*<' $T/last.html; FAIL=1; }
cat > $T/st.php <<'PHP'
<?php
require getenv('ELANIS_ROOT') . '/app/bootstrap.php'; require_once APP . '/intake.php';
$r = row('SELECT status,proof_path,method FROM requests WHERE id = ?', [(int) $argv[1]]);
echo $r['status'], ' ', $r['method'], ' ', $r['proof_path'] ? 'preuve' : 'SANS';
PHP
php $T/st.php $RID | grep -q "Paiement à vérifier Virement preuve" && echo "  ✓ statut Paiement à vérifier avec preuve" || { echo "  ✗ statut"; FAIL=1; }
check "?p=paiement&t=$TK" "page après envoi" "Justificatif bien reçu"
echo "Binôme ou collectif sans groupe"
cat > $T/mk2.php <<'PHP'
<?php
require getenv('ELANIS_ROOT') . '/app/bootstrap.php'; require_once APP . '/intake.php';
$C = (int) val("SELECT id FROM courses WHERE name = 'Anglais'");
$id = create_request(['name' => 'Solo Binome', 'phone' => '+33600077001', 'audience' => 'Adultes', 'level' => 'Débutant', 'course_id' => $C, 'type' => 'Collectif', 'sessions_week' => 1, 'minutes' => 60, 'days' => [1], 'wish_min' => 19 * 60, 'wish_is_alger' => true], 'Test');
$r = row('SELECT status,alert FROM requests WHERE id = ?', [$id]);
echo $id, '|', $r['status'];
PHP
IFS='|' read RID ST <<<"$(php $T/mk2.php)"; echo "id=$RID statut=$ST"
post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 >/dev/null
check "?p=admin/demandes&id=$RID" "fiche demande" "Pas de groupe collectif existant"
curl -s -b $J -c $J "$B?p=admin/demandes&id=$RID" > $T/x.html; grep -q "Proposer l'individuel" $T/x.html && grep -q "individuel ou liste d'attente" $T/x.html && echo "  ✓ boutons et message affichés" || { echo "  ✗ boutons"; FAIL=1; }
post "?p=admin/demandes&id=$RID" --data-urlencode act=dem_to_indiv --data-urlencode id=$RID
curl -s -b $J -c $J "$B?p=admin/demandes&id=$RID" > $T/x.html; grep -q "passée en individuel" $T/x.html && echo "  ✓ passée en individuel" || { echo "  ✗ individuel"; grep -o 'flash[^<]*<' $T/last.html|head -3; FAIL=1; }
echo "Test du lien de salle"
cat > $T/rt.php <<'PHP'
<?php
require getenv('ELANIS_ROOT') . '/app/bootstrap.php';
$tid = (int) val('SELECT id FROM teachers ORDER BY id LIMIT 1');
update('teachers', $tid, ['zoom_link' => 'https://us05web.zoom.us/j/1234567890?pwd=abc']);
echo $tid;
PHP
TID=$(php $T/rt.php)
H=$(curl -s -b $J -c $J -D - -o /dev/null "$B?p=admin/tester&id=$TID&k=zoom"); grep -qi "^location: https://us05web.zoom.us/j/1234567890" <<<"$H" && echo "  ✓ test du lien Zoom : ouverture de la salle enregistrée" || { echo "  ✗ test du lien"; FAIL=1; }
H=$(curl -s -b $J -c $J -D - -o /dev/null "$B?p=admin/tester&id=$TID&k=meet"); grep -qi "^location: .*enseignant" <<<"$H" && echo "  ✓ lien Meet absent : retour à la fiche" || { echo "  ✗ lien absent"; FAIL=1; }
curl -s -b $J -c $J "$B?p=admin/enseignant&id=$TID" | grep -q "Tester ce lien" && echo "  ✓ bouton « Tester ce lien » sur la fiche" || { echo "  ✗ bouton"; FAIL=1; }
echo "Recherche des demandes : les personnes d'abord"
cat > $T/rs.php <<'PHP'
<?php
require getenv('ELANIS_ROOT') . '/app/bootstrap.php';
require_once APP . '/intake.php';
$C = (int) val("SELECT id FROM courses WHERE name = 'Arabe'");
$mk = fn($n, $ph) => create_request(['name' => $n, 'phone' => $ph, 'parent_name' => '', 'audience' => 'Adultes', 'level' => 'Débutant', 'course_id' => $C, 'type' => 'Individuel', 'sessions_week' => 1, 'minutes' => 60, 'days' => [0], 'wish_min' => 18 * 60, 'wish_is_alger' => true], 'Test');
$a = $mk('Zulfa Unique', '+33600066001'); $b = $mk('Autre Personne', '+33600066002');
update('requests', $b, ['course_label' => 'Cours de Zulfa']);
PHP
php $T/rs.php
H=$(curl -s -b $J -c $J "$B?p=admin/demandes&q=Zulfa")
grep -q "Zulfa Unique" <<<"$H" && ! grep -q "Autre Personne" <<<"$H" && echo "  ✓ la recherche par nom ne ramène pas les demandes dont seule la formation correspond" || { echo "  ✗ recherche par nom"; FAIL=1; }
echo "Page expirée"
rm -f $J; R=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -d "act=x&_csrf=faux" "$B?p=famille/renouveler"); [[ $R == 302* && $R == *login* ]] && echo "  ✓ jeton faux sans session : renvoi vers la connexion" || { echo "  ✗ jeton faux sans session ($R)"; FAIL=1; }
post "?p=login&mode=admin" --data-urlencode mode=admin --data-urlencode email=admin@test.fr --data-urlencode password=motdepasse123 > /dev/null
R=$(curl -s -b $J -o /dev/null -w '%{http_code} %{redirect_url}' -e "$B?p=admin/demandes" -d "act=x&_csrf=faux" "$B?p=admin/demandes"); [[ $R == 302* && $R != *login* ]] && echo "  ✓ jeton faux : redirection avec message (plus de page blanche)" || { echo "  ✗ jeton faux connecté ($R)"; FAIL=1; }
echo "Justificatif protégé"
rm -f $J; R=$(curl -s -o /dev/null -w '%{http_code}' "$B?p=fichier&r=1"); [[ $R == 302 ]] && echo "  ✓ justificatif inaccessible sans connexion (redirection)" || { echo "  ✗ ($R)"; FAIL=1; }
grep -iE "fatal|warning|notice|deprecated" "$T/server.log" | head -5
cat "$T/storage/logs/"*.log 2>/dev/null | head -5
echo; [[ $FAIL == 0 ]] && echo "Parcours HTTP : tout est bon" || echo "Parcours HTTP : des échecs"
exit $FAIL
