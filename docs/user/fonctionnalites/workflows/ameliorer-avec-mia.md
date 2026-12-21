---
title: Améliorer un workflow avec MIA
description: Demander à MIA d'améliorer un workflow selon les critères de votre choix, relire chacun de ses changements sur le rail, et l'appliquer au brouillon.
sidebar:
  order: 12
---

Un workflow qui tourne apprend de ses lancements : une étape échoue parfois, une validation le renvoie
avec la même remarque, une étape coûte cher pour peu. **Améliorer avec MIA** lui fait relire le
workflow selon ce qui compte pour vous, et proposer des changements précis — une consigne réécrite,
un autre modèle, un assistant, ce qu'une étape consulte, un nouvel essai après une panne, une
relecture avant d'agir. Vous acceptez ou refusez chacun, et rien n'est publié sans vous.

## Avant de commencer

- Le bouton **Améliorer avec MIA** est en haut de l'éditeur, entre **Réglages** et **Lancer**. Il
  demande le droit de modifier vos workflows.
- L'analyse consomme des **crédits**, comme un message : le volet en donne une estimation avant que
  vous la lanciez.
- Les preuves de MIA viennent des **lancements** du workflow : plus il a tourné, plus elles sont
  précises. Un workflow jamais lancé s'améliore quand même, d'après ses briques.

## Étapes

1. Ouvrez le workflow, puis touchez **Améliorer avec MIA**. Le volet s'ouvre à droite (le volet d'une
   brique, s'il était ouvert, se ferme).
2. **Que voulez-vous améliorer ?** Choisissez **jusqu'à trois critères** : Qualité des résultats,
   Moins de crédits, Rapidité, Fiabilité, Contrôle, Simplicité. Au-delà de trois, les autres se
   grisent. MIA ne propose que ce qui sert les critères choisis.
3. **Dites-le avec vos mots**, si vous voulez : ce qui vous gêne, ce que vous voudriez voir changer.
4. **Ce que MIA regarde** : toujours les briques et leurs réglages ; et, si le workflow en a, ses
   **derniers lancements** et **vos remarques aux validations** — deux interrupteurs, allumés par
   défaut.
5. Touchez **Analyser le workflow**. L'analyse tourne en arrière-plan : vous pouvez fermer le volet
   et revenir, ou **Annuler l'analyse**.
6. Les **propositions** arrivent, une carte chacune, **dans l'ordre du workflow** — celles des premières
   briques d'abord : sa lettre (A, B, C… du haut du rail vers le bas), le critère servi, la
   brique concernée, l'effet sur les crédits d'un lancement, sa raison, les faits qui l'appuient
   (« 3 devis sur 8 renvoyés avec la remarque « prix faux » »), et **le changement lui-même** — une
   consigne en mots barrés et ajoutés, un réglage avant et après (sous le nom qu'il porte dans le
   volet de la brique : **Peut consulter**, **Si une erreur survient**…). Une consigne réécrite garde
   les **pièces qu'elle cite** : chacune s'affiche en **pastille de couleur**, à son nom exact
   (« Synthèse de l'appel d'offres › Montant estimé »), comme dans le champ Consigne de la brique —
   un nom seulement écrit dans la phrase reste du texte ordinaire. Une proposition qui citerait une
   pièce ou un champ qui n'existe pas, ou qui oublierait une pièce que l'étape lisait, est écartée
   d'avance. Un **long changement est replié** : **Tout afficher** le déplie, **Réduire** le replie.
   En tête des propositions, **Modifier la demande** rouvre vos critères et **Relancer l'analyse**
   rejoue la même demande.
7. Pour chacune, **Accepter** ou **Refuser** (toucher de nouveau le même bouton la remet « à
   décider »). **Tout accepter** les accepte toutes.
8. Pendant ce temps, **le rail montre le workflow obtenu** : la bascule **Avant / Après** au-dessus
   du rail compare le brouillon d'aujourd'hui et le résultat de vos choix ; chaque brique touchée
   porte la lettre de sa proposition, en cadre plein si elle est acceptée, en pointillés si elle
   reste à décider — et **toutes les lettres** quand plusieurs propositions la concernent (toucher
   une lettre montre sa proposition). **Toucher une proposition** (ou la décider) **met en avant sa brique sur le
   rail** : elle s'allume, les autres s'estompent, et le rail défile jusqu'à elle s'il le faut ; la
   survoler à la souris l'allume le temps du survol. À l'inverse, toucher une brique marquée montre
   sa proposition. Sur un écran étroit (tablette,
   téléphone, petite fenêtre), où le volet recouvre le rail, **Voir sur le rail** l'efface le temps de
   regarder ; **Revenir aux propositions** le rouvre au même endroit.
9. En bas du volet : où en sont vos choix (« 2 acceptées · 1 refusée · 1 à décider ») et l'effet
   total par lancement. Touchez **Appliquer N modifications** : N compte ce qui sera réellement écrit.
   Une proposition acceptée que MIA ne peut pas appliquer avec vos autres choix le dit sur sa carte,
   avec la raison, et n'est pas comptée.

## Réorganiser : ajouter, retirer, déplacer, fusionner

Au-delà des réglages, MIA peut proposer de **changer la forme** du workflow :

- **Ajouter une brique** : une étape de contrôle, une condition, une attente, une notification — placée
  juste après une brique existante (ou au tout début). La carte montre la brique et sa place.
- **Retirer une brique** qui ne sert plus (rien ne lit sa pièce).
- **Déplacer une brique** vers un meilleur endroit, par exemple pour qu'un contrôle passe plus tôt.
- **Fusionner deux étapes qui se suivent** et font un même travail, en une seule.

Sur la carte, un **avant / après** montre les briques autour du changement ; sur le rail, la brique
ajoutée ou la brique restante après une fusion porte la lettre de sa proposition. Une proposition peut
s'appuyer sur une autre (une condition ajoutée **après la brique issue d'une fusion**) : refuser la
fusion grise la condition, accepter la condition accepte la fusion.

Ce que MIA ne fait jamais : toucher à une **validation** ou à une relecture, faire passer une brique qui
agit de l'autre côté de la validation qui la garde, ajouter une brique qui **agit sans votre accord**
(celles qu'elle ajoute attendent toujours votre validation avant d'agir), ni ajouter une **boucle** ou un
**appel de workflow**. Elle ne fait jamais arriver de nouvelles sources (un connecteur, une base, un
autre assistant, une pièce de plus) jusqu'à une brique, un appel de workflow ou une livraison qui agit
**sans validation**, sauf si une validation relit le résultat avant elle : ce qui arriverait partirait
sans être relu. Un changement qui casserait une pièce lue plus loin est écarté d'avance.

Un changement de structure **ne se défait pas seul** : utilisez **Tout annuler**, tant que vous n'avez
pas retouché le brouillon. Le bouton « Défaire ce changement » ne concerne que les réglages.

## Après l'application

- **Seul le brouillon change** : la version en service continue de tourner tant que vous ne publiez
  pas. Un bandeau au-dessus du rail le rappelle, avec **Tout annuler**.
- Chaque brique changée porte une **pastille MIA**. Dans son volet, un encadré dit ce que MIA a
  changé et pourquoi, avec **Voir l'avant / après** et **Défaire ce changement**.
- Relisez, ajustez si besoin, puis **publiez** comme d'habitude : pastilles et bandeau disparaissent
  à la publication.

## Si…

- **MIA ne voit rien à améliorer** pour ces critères : le volet le dit, avec ce qu'elle a vérifié.
  **Modifier la demande** pour changer de critères ou préciser.
- **Vous avez touché Modifier la demande** puis changé d'avis : **Revenir aux propositions** les
  retrouve, vos choix Accepter / Refuser compris (fermer puis rouvrir le volet aussi).
- **Le brouillon a changé depuis l'analyse** (vous avez retouché une brique) : les propositions sont
  périmées — **Relancer l'analyse**.
- **Une proposition dépend d'une autre** (« S'applique après la proposition A ») : la refuser grise
  celles qui en dépendent ; en accepter une accepte celles dont elle dépend ; ne plus l'accepter remet
  « à décider » celles qui en dépendent.
- **Une proposition acceptée est refusée par MIA** à l'aperçu ou à l'application : sa carte dit
  pourquoi, et rien n'en est écrit. Si l'application a écrit les autres, le volet reste ouvert le
  temps de lire ces raisons ; refermez-le, le bandeau dit ce qui a été appliqué.
- **Défaire ce changement est refusé** : vous avez retouché ce réglage depuis — défaites-le à la main
  (une autre proposition de MIA l'a changé ensuite : défaites d'abord celle-là). Si le réglage est déjà
  revenu à sa valeur d'avant, il n'y a rien à défaire : la pastille et l'encadré s'en vont.
  Défaire une **relecture** est aussi refusé tant qu'une autre proposition de MIA, ajoutée grâce à elle,
  ferait arriver des sources sans relecture jusqu'à une brique qui agit sans validation : le message
  nomme celle à défaire d'abord — l'une **ou** l'autre quand chacune suffit, l'une **et** l'autre
  quand il les faut toutes (une réorganisation, elle, ne se défait qu'avec **Tout annuler**). Une source
  que vous avez ajoutée vous-même ne bloque rien.
- **Tout annuler est refusé** : vous avez retouché le brouillon depuis l'application. Vos retouches
  sont gardées. Défaites à la main ce que vous ne voulez pas garder : le volet de chaque brique changée
  montre l'avant / après, et **Défaire ce changement** remet un réglage que vous n'avez pas retouché.
  Si le workflow a déjà été publié, vous pouvez aussi tout reprendre de la version en service :
  **Versions** → **Repartir de cette version** — le brouillon redevient cette version, et vos
  retouches comme les changements de MIA non publiés sont perdus.

## Limites

- Trois critères au plus, six propositions au plus par analyse, mille caractères pour vos mots ;
  MIA lit les dix derniers lancements.
- Une analyse à la fois par workflow ; les propositions non appliquées sont gardées trente jours.
- MIA ne réduit jamais le contrôle humain : elle ne retire pas une validation, ne fait pas agir une
  étape sans votre accord et n'envoie pas à la place d'un brouillon, même pour la rapidité ou la
  simplicité.
- MIA ne touche ni au départ du workflow, ni aux livraisons du livrable, ni à ce que parcourt une
  boucle, ni aux briques **Appeler un workflow**.
