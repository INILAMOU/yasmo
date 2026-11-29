<?php
/* Jeux de messages WhatsApp proposés à l'installation et rechargeables dans Paramètres → Messages.
   Chaque institut modifie ensuite librement ses messages ; les variables entre accolades sont remplies par l'application.
   Titres des enseignants : utilisés par {titre} et {la_titre} ; [titre, genre] (m ou f). */

const MESSAGE_PACKS = [
    'neutre' => ['label' => 'Neutre', 'desc' => 'Formules polies et neutres, adaptées à tout institut.',
        'titres' => array ( 0 =>  array (  0 => 'Madame',  1 => 'f', ), 1 =>  array (  0 => 'Monsieur',  1 => 'm', ), 2 =>  array (  0 => 'Professeure',  1 => 'f', ), 3 =>  array (  0 => 'Professeur',  1 => 'm', ),),
        'messages' => [
        'proposition' => ['Proposition de créneau et paiement', 'Bonjour {prenom},

Merci pour votre demande de cours de {formation} ({type}).

📅 Nous vous proposons {la_titre} {enseignant_prenom} :
{creneaux_liste}
⏱️ Séances de {duree_texte}

📌 Forfait : {heures} h = {montant}{frais}

💳 Coordonnées bancaires pour le virement

{paiement}

💶 Une fois le virement effectué, envoyez-nous le justificatif de paiement directement ici (sans compte à créer) :
{lien_paiement}

Merci pour votre confiance et bienvenue à {institut} !'],
        'confirmation' => ['Confirmation d\'inscription', 'Bonjour, paiement bien reçu, merci.

✅ L\'inscription de {eleve} est confirmée avec {la_titre} {enseignant_prenom}.

📅 Première séance : {premiere}.
{lien}
{acces}
Bienvenue à {institut} !'],
        'attente' => ['Liste d\'attente', 'Bonjour {prenom},
Merci pour votre demande de cours de {formation}. Nous n\'avons pas de créneau disponible pour le moment ; vous êtes sur notre liste d\'attente et nous vous recontactons dès qu\'une place se libère.
{institut}'],
        'renouvellement' => ['Renouvellement confirmé', 'C\'est confirmé : le forfait de {eleve} est renouvelé ({heures} h). Les séances continuent avec {enseignant} aux mêmes horaires.
Merci.
{institut}'],
        'refus' => ['Justificatif refusé', 'Bonjour {prenom},
Nous n\'avons pas pu valider le justificatif envoyé pour le renouvellement (montant ou paiement introuvable). Merci d\'en renvoyer un depuis votre espace, ou de nous écrire ici.
{institut}'],
        'acces' => ['Accès à l\'espace famille', 'Bonjour {prenom},

Voici l\'accès à votre espace famille de {institut} : séances, lien du cours, devoirs, supports et paiements.

🔗 {url}
🔑 Votre code personnel : {code}

Astuce : installez l\'application sur votre téléphone pour recevoir les rappels avant chaque cours.
Gardez ce code pour vous.'],
        'acces_enseignante' => ['Accès à l\'espace enseignante', 'Bonjour {prenom},

Voici votre accès à l\'espace enseignante de {institut} : votre semaine, vos élèves, les rapports de cours, les devoirs et vos heures.

🔗 {url}
🔑 Votre code personnel : {code}

🎬 Pour bien démarrer, ouvrez le menu « Aide vidéo » : de courtes vidéos montrent comment pointer une séance et suivre vos heures.

Gardez ce code pour vous.'],
        'pause' => ['Mise en pause (famille)', 'Bonjour {prenom},

C\'est noté : les cours de {formation} de {eleve} sont mis en pause{jusqua}.

📌 Les heures déjà payées sont conservées : il reste {reste} sur le forfait, à utiliser à la reprise.

Prévenez-nous simplement quand {eleve} souhaite reprendre, nous lui réserverons un créneau.

Merci.

{institut}'],
        'reprise' => ['Reprise des cours (famille)', 'Bonjour {prenom},

Les cours de {formation} de {eleve} reprennent avec {la_titre} {enseignant_prenom} à partir du {date}.

📅 Créneaux :
{creneaux_liste}

📌 Il reste {reste} sur le forfait.
{lien}
Ravis de retrouver {eleve_prenom} !

{institut}'],
        'reprise_enseignante' => ['Reprise d\'un élève (enseignante)', 'Bonjour {titre} {enseignant_prenom},

{eleve} ({formation}) reprend ses cours avec vous après sa pause, à partir du {date}.

📅 Créneaux (heure d\'Alger) :
{creneaux_liste}

📌 Il reste {reste} sur son forfait. Les séances sont de nouveau dans votre planning.

{barak}

{institut}'],
        'relance_paiement' => ['Relance de paiement (famille)', 'Bonjour {prenom},

Nous espérons que vous allez bien. Petit rappel concernant les cours de {formation} de {eleve} :

📌 {detail}
💶 Montant restant à régler : {montant}

💳 Coordonnées bancaires pour le virement

{paiement}

Merci de nous transmettre le justificatif une fois le virement effectué. Merci.

{institut}'],
        'absence_enseignante' => ['Absence de l\'enseignante (famille)', 'Bonjour {prenom},

{la_titre} {enseignant_prenom} sera absente {periode} ({motif}). Les cours de {formation} de {eleve} prévus pendant cette période sont reportés :

{seances}

📌 Ces séances ne sont pas décomptées du forfait : elles sont replacées à la suite du planning,.

Merci pour votre compréhension.

{institut}'],
        'fermeture_institut' => ['Fermeture de l\'institut (famille)', 'Bonjour {prenom},

L\'institut sera fermé {periode} ({motif}). Les cours de {formation} de {eleve} prévus pendant cette période sont reportés :

{seances}

📌 Ces séances ne sont pas décomptées du forfait : elles sont replacées à la suite du planning.

Merci.

{institut}'],
        'changement_enseignante' => ['Changement d\'enseignante (famille)', 'Bonjour {prenom},

Nous vous informons d\'un changement pour les cours de {formation} de {eleve} : à partir du {date}, ils seront assurés par {la_titre} {enseignant_prenom}.

📅 Créneaux :
{creneaux_liste}

📌 Le forfait en cours est conservé (il reste {reste}).
{lien}
Merci pour votre compréhension.

{institut}'],
        'affectation' => ['Affectation à l\'enseignante (fiche de l\'élève)', 'Bonjour {titre} {enseignant_prenom},

Nous vous informons de l\'affectation d\'un nouvel élève à votre suivi à l\'{institut}.

📋 Fiche de l\'élève

👤 Nom : {eleve}
🆔 Code élève : {code_eleve}
🎂 Âge : {age}
📚 Programme : {formation}
👦 Catégorie : {categorie}{groupe}

📅 Planning des séances :

{planning}

📌 Forfait : {forfait}
📅 Première séance : {premiere}.

📞 Téléphone {telephone_de} : {telephone}

L\'inscription est confirmée et les séances sont programmées dans votre planning.

Merci pour ta prise en charge et ton accompagnement.

{institut}.'],
        'essai' => ['Séance d\'essai', 'Bonjour {prenom},

📅 Votre séance d\'essai de {formation} ({duree} min) est prévue le {date} à {heure}, avec {la_titre} {enseignant_prenom}.

{prix}{lien}
À très bientôt.

{institut}'],
        'proposition_hors_dispo' => ['Proposition hors disponibilités', 'Bonjour {prenom},

Merci pour votre demande de cours de {formation} ({type}).

Nous n\'avons malheureusement pas d\'enseignante disponible sur vos disponibilités ({dispos}).

📅 Voici ce que nous pouvons vous proposer :
{options}
⏱️ Séances de {duree_texte}

Merci de nous répondre avec le numéro de l\'option qui vous convient, ou de nous envoyer d\'autres disponibilités (jours et heures). Nous vous envoyons ensuite le forfait et les modalités de paiement.

{institut}'],
        'pas_groupe' => ['Pas de groupe : individuel proposé', 'Bonjour {prenom},

Merci pour votre demande de cours de {formation} ({type}).

Pour le moment, nous n\'avons pas de groupe {type} avec une place pour le même niveau et la même durée de séance.

Deux possibilités :
1️⃣ Cours individuel : séances de {duree_texte}, forfait de {heures} h = {montant_indiv}. Nous vous proposons alors un créneau.
2️⃣ Liste d\'attente : nous vous prévenons dès qu\'un groupe se forme ou qu\'une place se libère.

Que préférez-vous ?
{institut}'],
        'attente_dispos' => ['Liste d\'attente : autres disponibilités', 'Bonjour {prenom},

Merci pour votre demande de cours de {formation}.

Nous n\'avons pas de place pour le moment sur vos disponibilités ({dispos}).{places}

Pourriez-vous nous envoyer d\'autres disponibilités (jours et heures) ? Nous vous proposerons un créneau dès que possible. En attendant, vous restez sur notre liste d\'attente.

{institut}'],
        'offre_enseignante' => ['Cours proposé à une enseignante', 'Bonjour {prenom},

Nous avons une demande de cours de {formation} ({detail}), {rythme}, {horaires} (heure d\'Alger).

Ces horaires ne sont pas dans vos disponibilités : seriez-vous disponible ? Si oui, acceptez le cours dans l\'application, rubrique « Ma semaine » : le créneau sera ajouté à vos disponibilités.

Merci.
{institut}'],
        'relance_famille' => ['Relance d\'une famille sans réponse', 'Bonjour {prenom},

Nous revenons vers vous au sujet de votre demande de cours de {formation}. Avez-vous pu regarder notre dernier message ? Nous restons à votre disposition pour trouver le créneau qui vous convient.

{institut}'],
        'changement_creneau' => ['Changement de créneau à confirmer', 'Bonjour {prenom},

La {titre} {enseignante} propose de déplacer les cours de {formation} à partir du {date} :

Actuellement : {ancien}
Nouveau : {nouveau}

Ce changement vous convient-il ? Merci de nous répondre, nous le confirmerons ensuite.

{institut}'],
        'changement_groupe' => ['Changement demandé dans un groupe', 'Bonjour {prenom},

Une famille du groupe de {formation} demande {objet} à partir du {date}.
{detail}

Ce changement vous conviendrait-il ? Merci de nous répondre.

{institut}'],
        'fin_enseignante' => ['Fin des cours d\'un élève (enseignante)', 'Bonjour {titre} {enseignant_prenom},

Les cours de {eleve} ({formation}) s\'arrêtent à partir du {date}.{groupe}

📅 Les séances suivantes sont retirées de votre planning ; le créneau ({creneaux}) est de nouveau libre.
📝 Merci de pointer la dernière séance si ce n\'est pas déjà fait.

{barak}

{institut}'],
        'pause_enseignante' => ['Pause d\'un élève (enseignante)', 'Bonjour {titre} {enseignant_prenom},

{eleve} ({formation}) fait une pause à partir du {date}{jusqua}.

📅 Ses séances sont retirées de votre planning pendant la pause ; le créneau ({creneaux}) est libéré. Nous vous préviendrons de la reprise.

{barak}

{institut}'],
        'essai_tarif' => ['Tarif d\'une séance d\'essai modifié', 'Bonjour {prenom},

Petite précision sur la séance d\'essai de {formation} du {date} : {detail}

Merci pour votre compréhension.

{institut}'],
        'essai_report' => ['Séance d\'essai reportée', 'Bonjour {prenom},

Votre séance d\'essai de {formation} est reportée. Nouveau rendez-vous : le {date} à {heure}, avec {la_titre} {enseignant_prenom} ({duree} min).

{prix}{lien}
Merci pour votre compréhension, à très bientôt.

{institut}'],
        'fin_forfait' => ['Forfait terminé', 'Bonjour {prenom},

Le forfait de {formation} de {eleve} est terminé. Pour continuer les cours et garder son créneau, vous pouvez renouveler directement depuis votre espace : {url}

Nous restons à votre disposition.
{institut}'],
        'rappel_renouvellement' => ['Forfait bientôt terminé', 'Bonjour {prenom},
Il reste {reste} sur le forfait {formation} de {eleve}. Pour continuer sans interruption, vous pouvez renouveler depuis votre espace : {url}
{institut}'],
    ]],
    'islamique' => ['label' => 'Institut islamique', 'desc' => 'Salutations et invocations (Assalamou alaykoum, Barak Allahou fikoum…), titres Mou3alima / Oustadha.',
        'titres' => array ( 0 =>  array (  0 => 'Mou3alima',  1 => 'f', ), 1 =>  array (  0 => 'Mou3alim',  1 => 'm', ), 2 =>  array (  0 => 'Oustadha',  1 => 'f', ), 3 =>  array (  0 => 'Oustadh',  1 => 'm', ),),
        'messages' => [
        'proposition' => ['Proposition de créneau et paiement', '🌸 Assalamou alaykoum {prenom},

Barak Allahou fikoum pour votre demande de cours de {formation} ({type}).

📅 Nous vous proposons {la_titre} {enseignant_prenom} :
{creneaux_liste}
⏱️ Séances de {duree_texte}

📌 Forfait : {heures} h = {montant}{frais}

💳 Coordonnées bancaires pour le virement

{paiement}

💶 Une fois le virement effectué, envoyez-nous le justificatif de paiement directement ici (sans compte à créer) :
{lien_paiement}

Barak Allahou fikoum pour votre confiance et bienvenue à l\'{institut} ! 🌷'],
        'confirmation' => ['Confirmation d\'inscription', '🌸 Barak Allahou fikoum, paiement bien reçu.

✅ L\'inscription de {eleve} est confirmée avec {la_titre} {enseignant_prenom}.

📅 Première séance : {premiere}.
{lien}
{acces}
Bienvenue à l\'{institut} ! 🌷'],
        'attente' => ['Liste d\'attente', 'Assalamou alaykoum {prenom},
Merci pour votre demande de cours de {formation}. Nous n\'avons pas de créneau disponible pour le moment ; vous êtes sur notre liste d\'attente et nous vous recontactons dès qu\'une place se libère.
{institut}'],
        'renouvellement' => ['Renouvellement confirmé', 'C\'est confirmé : le forfait de {eleve} est renouvelé ({heures} h). Les séances continuent avec {enseignant} aux mêmes horaires.
Barakallahou fikoum.
{institut}'],
        'refus' => ['Justificatif refusé', 'Assalamou alaykoum {prenom},
Nous n\'avons pas pu valider le justificatif envoyé pour le renouvellement (montant ou paiement introuvable). Merci d\'en renvoyer un depuis votre espace, ou de nous écrire ici.
{institut}'],
        'acces' => ['Accès à l\'espace famille', '🌸 Assalamou alaykoum {prenom},

Voici l\'accès à votre espace famille de {institut} : séances, lien du cours, devoirs, supports et paiements.

🔗 {url}
🔑 Votre code personnel : {code}

Astuce : installez l\'application sur votre téléphone pour recevoir les rappels avant chaque cours.
Gardez ce code pour vous.'],
        'acces_enseignante' => ['Accès à l\'espace enseignante', '🌸 السلام عليكم ورحمة الله وبركاته {prenom},

Voici votre accès à l\'espace enseignante de {institut} : votre semaine, vos élèves, les rapports de cours, les devoirs et vos heures.

🔗 {url}
🔑 Votre code personnel : {code}

🎬 Pour bien démarrer, ouvrez le menu « Aide vidéo » : de courtes vidéos montrent comment pointer une séance et suivre vos heures.

Gardez ce code pour vous.'],
        'pause' => ['Mise en pause (famille)', '🌸 Assalamou alaykoum {prenom},

C\'est noté : les cours de {formation} de {eleve} sont mis en pause{jusqua}.

📌 Les heures déjà payées sont conservées : il reste {reste} sur le forfait, à utiliser à la reprise.

Prévenez-nous simplement quand {eleve} souhaite reprendre, nous lui réserverons un créneau in shaa Allah.

Barak Allahou fikoum. 🌷

{institut}'],
        'reprise' => ['Reprise des cours (famille)', '🌸 Assalamou alaykoum {prenom},

Les cours de {formation} de {eleve} reprennent avec {la_titre} {enseignant_prenom} à partir du {date}.

📅 Créneaux :
{creneaux_liste}

📌 Il reste {reste} sur le forfait.
{lien}
Ravis de retrouver {eleve_prenom} ! 🌷

{institut}'],
        'reprise_enseignante' => ['Reprise d\'un élève (enseignante)', '🌸 السلام عليكم ورحمة الله وبركاته {titre} {enseignant_prenom},

{eleve} ({formation}) reprend ses cours avec vous après sa pause, à partir du {date} in shaa Allah.

📅 Créneaux (heure d\'Alger) :
{creneaux_liste}

📌 Il reste {reste} sur son forfait. Les séances sont de nouveau dans votre planning.

{barak} 🌷

{institut}'],
        'relance_paiement' => ['Relance de paiement (famille)', '🌸 Assalamou alaykoum {prenom},

Nous espérons que vous allez bien. Petit rappel concernant les cours de {formation} de {eleve} :

📌 {detail}
💶 Montant restant à régler : {montant}

💳 Coordonnées bancaires pour le virement

{paiement}

Merci de nous transmettre le justificatif une fois le virement effectué. Barak Allahou fikoum. 🌷

{institut}'],
        'absence_enseignante' => ['Absence de l\'enseignante (famille)', '🌸 Assalamou alaykoum {prenom},

{la_titre} {enseignant_prenom} sera absente {periode} ({motif}). Les cours de {formation} de {eleve} prévus pendant cette période sont reportés :

{seances}

📌 Ces séances ne sont pas décomptées du forfait : elles sont replacées à la suite du planning, in shaa Allah.

Barak Allahou fikoum pour votre compréhension. 🌷

{institut}'],
        'fermeture_institut' => ['Fermeture de l\'institut (famille)', '🌸 Assalamou alaykoum {prenom},

L\'institut sera fermé {periode} ({motif}). Les cours de {formation} de {eleve} prévus pendant cette période sont reportés :

{seances}

📌 Ces séances ne sont pas décomptées du forfait : elles sont replacées à la suite du planning.

Barak Allahou fikoum. 🌷

{institut}'],
        'changement_enseignante' => ['Changement d\'enseignante (famille)', '🌸 Assalamou alaykoum {prenom},

Nous vous informons d\'un changement pour les cours de {formation} de {eleve} : à partir du {date}, ils seront assurés par {la_titre} {enseignant_prenom}.

📅 Créneaux :
{creneaux_liste}

📌 Le forfait en cours est conservé (il reste {reste}).
{lien}
Barak Allahou fikoum pour votre compréhension. 🌷

{institut}'],
        'affectation' => ['Affectation à l\'enseignante (fiche de l\'élève)', '🌸 السلام عليكم ورحمة الله وبركاته {titre} {enseignant_prenom},

Nous vous informons de l\'affectation d\'un nouvel élève à votre suivi à l\'{institut}.

📋 Fiche de l\'élève

👤 Nom : {eleve}
🆔 Code élève : {code_eleve}
🎂 Âge : {age}
📚 Programme : {formation}
👦 Catégorie : {categorie}{groupe}

📅 Planning des séances :

{planning}

📌 Forfait : {forfait}
📅 Première séance : {premiere}.

📞 Téléphone {telephone_de} : {telephone}

L\'inscription est confirmée et les séances sont programmées dans votre planning.

Barak Allahou fiki pour ta prise en charge et ton accompagnement. Qu\'Allah mette la baraka dans ton enseignement. 🤍🌷

{institut}.'],
        'essai' => ['Séance d\'essai', '🌸 Assalamou alaykoum {prenom},

📅 Votre séance d\'essai de {formation} ({duree} min) est prévue le {date} à {heure}, avec {la_titre} {enseignant_prenom}.

{prix}{lien}
À très bientôt in shaa Allah. 🌷

{institut}'],
        'proposition_hors_dispo' => ['Proposition hors disponibilités', '🌸 Assalamou alaykoum {prenom},

Barak Allahou fikoum pour votre demande de cours de {formation} ({type}).

Nous n\'avons malheureusement pas d\'enseignante disponible sur vos disponibilités ({dispos}).

📅 Voici ce que nous pouvons vous proposer :
{options}
⏱️ Séances de {duree_texte}

Merci de nous répondre avec le numéro de l\'option qui vous convient, ou de nous envoyer d\'autres disponibilités (jours et heures). Nous vous envoyons ensuite le forfait et les modalités de paiement.

{institut} 🌷'],
        'pas_groupe' => ['Pas de groupe : individuel proposé', '🌸 Assalamou alaykoum {prenom},

Barak Allahou fikoum pour votre demande de cours de {formation} ({type}).

Pour le moment, nous n\'avons pas de groupe {type} avec une place pour le même niveau et la même durée de séance.

Deux possibilités :
1️⃣ Cours individuel : séances de {duree_texte}, forfait de {heures} h = {montant_indiv}. Nous vous proposons alors un créneau.
2️⃣ Liste d\'attente : nous vous prévenons dès qu\'un groupe se forme ou qu\'une place se libère.

Que préférez-vous ?
{institut}'],
        'attente_dispos' => ['Liste d\'attente : autres disponibilités', '🌸 Assalamou alaykoum {prenom},

Barak Allahou fikoum pour votre demande de cours de {formation}.

Nous n\'avons pas de place pour le moment sur vos disponibilités ({dispos}).{places}

Pourriez-vous nous envoyer d\'autres disponibilités (jours et heures) ? Nous vous proposerons un créneau dès que possible. En attendant, vous restez sur notre liste d\'attente.

{institut} 🌷'],
        'offre_enseignante' => ['Cours proposé à une enseignante', 'Assalamou alaykoum {prenom},

Nous avons une demande de cours de {formation} ({detail}), {rythme}, {horaires} (heure d\'Alger).

Ces horaires ne sont pas dans vos disponibilités : seriez-vous disponible ? Si oui, acceptez le cours dans l\'application, rubrique « Ma semaine » : le créneau sera ajouté à vos disponibilités.

Barak Allahou fiki.
{institut}'],
        'relance_famille' => ['Relance d\'une famille sans réponse', '🌸 Assalamou alaykoum {prenom},

Nous revenons vers vous au sujet de votre demande de cours de {formation}. Avez-vous pu regarder notre dernier message ? Nous restons à votre disposition pour trouver le créneau qui vous convient.

{institut} 🌷'],
        'changement_creneau' => ['Changement de créneau à confirmer', '🌸 Assalamou alaykoum {prenom},

La {titre} {enseignante} propose de déplacer les cours de {formation} à partir du {date} :

Actuellement : {ancien}
Nouveau : {nouveau}

Ce changement vous convient-il ? Merci de nous répondre, nous le confirmerons ensuite.

{institut} 🌷'],
        'changement_groupe' => ['Changement demandé dans un groupe', '🌸 Assalamou alaykoum {prenom},

Une famille du groupe de {formation} demande {objet} à partir du {date}.
{detail}

Ce changement vous conviendrait-il ? Merci de nous répondre.

{institut} 🌷'],
        'fin_enseignante' => ['Fin des cours d\'un élève (enseignante)', '🌸 السلام عليكم ورحمة الله وبركاته {titre} {enseignant_prenom},

Les cours de {eleve} ({formation}) s\'arrêtent à partir du {date}.{groupe}

📅 Les séances suivantes sont retirées de votre planning ; le créneau ({creneaux}) est de nouveau libre.
📝 Merci de pointer la dernière séance si ce n\'est pas déjà fait.

{barak} 🌷

{institut}'],
        'pause_enseignante' => ['Pause d\'un élève (enseignante)', '🌸 السلام عليكم ورحمة الله وبركاته {titre} {enseignant_prenom},

{eleve} ({formation}) fait une pause à partir du {date}{jusqua}.

📅 Ses séances sont retirées de votre planning pendant la pause ; le créneau ({creneaux}) est libéré. Nous vous préviendrons de la reprise.

{barak} 🌷

{institut}'],
        'essai_tarif' => ['Tarif d\'une séance d\'essai modifié', '🌸 Assalamou alaykoum {prenom},

Petite précision sur la séance d\'essai de {formation} du {date} : {detail}

Merci pour votre compréhension.

{institut}'],
        'essai_report' => ['Séance d\'essai reportée', '🌸 Assalamou alaykoum {prenom},

Votre séance d\'essai de {formation} est reportée. Nouveau rendez-vous : le {date} à {heure}, avec {la_titre} {enseignant_prenom} ({duree} min).

{prix}{lien}
Merci pour votre compréhension, à très bientôt in shaa Allah. 🌷

{institut}'],
        'fin_forfait' => ['Forfait terminé', '🌸 Assalamou alaykoum {prenom},

Le forfait de {formation} de {eleve} est terminé. Pour continuer les cours et garder son créneau, vous pouvez renouveler directement depuis votre espace : {url}

Nous restons à votre disposition.
{institut}'],
        'rappel_renouvellement' => ['Forfait bientôt terminé', 'Assalamou alaykoum {prenom},
Il reste {reste} sur le forfait {formation} de {eleve}. Pour continuer sans interruption, vous pouvez renouveler depuis votre espace : {url}
{institut}'],
    ]],
];

/** Formule de remerciement ajoutée à la fin de certains messages : {barak}. Selon le jeu de messages de l'institut. */
function msg_barak(bool $male): string
{
    if ((string) setting('pack_messages', 'neutre') === 'islamique') return $male ? 'Barak Allahou fik.' : 'Barak Allahou fiki.';
    return 'Merci.';
}

/** Formule d'ouverture d'un message : selon le jeu de messages choisi. */
function msg_salut(string $nom = ''): string
{
    $islam = (string) setting('pack_messages', 'neutre') === 'islamique';
    return ($islam ? '🌸 Assalamou alaykoum' : 'Bonjour') . ($nom !== '' ? ' ' . $nom : '');
}

/** Petites formules des pages publiques (« merci », « in shaa Allah ») selon le jeu de messages choisi. */
function pack_phrase(string $k): string
{
    $islam = (string) setting('pack_messages', 'neutre') === 'islamique';
    return ['merci' => $islam ? ', barak Allahou fikoum' : '', 'insha' => $islam ? ', in shaa Allah' : ''][$k] ?? '';
}
