---
title: Ajouter un connecteur MCP
description: Brancher une application maison ou un service qui propose un serveur MCP (un CRM, un outil de comptabilité) comme connecteur de MIA, avec une clé de l'organisation ou le compte de chacun, et décider outil par outil ce que MIA lit directement et ce qui demande une validation.
sidebar:
  order: 4
---

Un **serveur MCP** est une porte d'entrée qu'une application ouvre aux assistants IA : elle y décrit
ses outils (« lister les prospects », « changer le statut d'un devis »…). Vous pouvez en déclarer un
dans MIA ; il devient un connecteur que vos utilisateurs allument dans le menu **+**, comme Gmail ou
Google Drive.

## Quels services brancher ?

De plus en plus de logiciels du marché proposent leur serveur MCP. Quelques exemples utiles en
entreprise :

| Service | Ce que MIA peut y faire pour vous, par exemple |
|---|---|
| **Notion** | retrouver une page ou un compte rendu, noter une décision |
| **Jira** (Atlassian) | retrouver un ticket, résumer où en est un projet, créer un ticket |
| **HubSpot** | retrouver un contact ou une affaire, ajouter un prospect |
| **Salesforce** | consulter vos comptes et vos opportunités (éditions Enterprise et au-delà) |
| **Asana**, **monday.com** | suivre les projets et les tâches de l'équipe |
| **Stripe** | retrouver un paiement, une facture, un client |
| **Pennylane** | consulter vos devis, vos factures et vos clients |
| **Canva** | retrouver ou préparer un visuel aux couleurs de votre marque |
| **Zapier** | atteindre des milliers d'autres applications par une seule connexion |
| **MyBrief** | retrouver les réunions, leurs décisions et ce qui a été dit, citation de la transcription à l'appui (cf. [Brancher MyBrief](#brancher-mybrief)) |

Ce que MIA peut faire dépend des outils que chaque service ouvre, et de votre abonnement chez lui.
Pour trouver l'adresse de son serveur, cherchez « MCP » dans le centre d'aide de l'éditeur. Le plus
souvent, chaque personne y relie son propre compte. **Tester** dit tout de suite si MIA sait s'y
connecter. MIA emploie la version actuelle du protocole : un service qui ne donne qu'une ancienne
adresse terminée par `/sse` ne s'y branche pas. Prenez l'adresse en `/mcp` quand elle existe.

## Avant de commencer

- L'**adresse du serveur MCP**, donnée par l'éditeur de l'application (elle se termine souvent par
  `/mcp`). Elle doit commencer par `https://` ; seule l'adresse d'un serveur interne peut être en
  `http://`.
- La **clé** que l'application vous fournit pour MIA, si elle en demande une. Choisissez de préférence
  une clé en **lecture seule** : chez le service, tout le monde agit sous cette clé.
- Ou, pour un service où **chacun a son propre compte** (Pennylane, par exemple), rien : chaque
  personne relie son compte elle-même (connexion OAuth).
- Le droit **Connecteurs — Modifier** de votre rôle.

## Étapes

1. **Administration → Capacités → Connecteurs**, section **Connecteurs personnalisés**, bouton
   **Ajouter un connecteur MCP**.
2. Donnez-lui un **nom** (il s'affiche dans le menu **+**) et une **couleur**, puis l'**adresse du
   serveur MCP**.
3. Sous **Connexion**, choisissez **Clé de l'organisation** et collez la clé. L'**en-tête** vaut
   `Authorization` (la clé part en « Bearer ») ; si l'éditeur demande un autre en-tête, comme
   `X-API-Key`, saisissez son nom. **Chaque personne se connecte** : chacun relie son propre compte
   chez le service (voir plus bas). **Sans authentification** convient à un serveur interne qui n'en
   demande pas.
4. Écrivez la **description** : ce que contient le service et quand s'en servir. Elle s'affiche
   dans le menu **+** et MIA la lit pour savoir quand l'utiliser — y compris pour l'activer d'elle-même
   (**Laisser MIA choisir**). Nommez les mots de vos utilisateurs : « réunions, comptes rendus,
   décisions, ce qui a été dit avec un client » plutôt que « serveur MyBrief ».
5. Sous **Qui peut s'en servir**, laissez **Tout le monde** ou choisissez **Certains groupes**. Les
   administrateurs le voient toujours, pour pouvoir l'essayer — une fois qu'il est proposé (étape 9).
6. Sous **Dans le chat**, laissez **Masqué pour l'instant** (conseillé : personne ne le voit, vous
   compris, le temps de l'essayer) ou choisissez **Proposé dès l'enregistrement**. Proposé, il est
   **allumé d'office** dans le menu **+** de chacun (pour une connexion par personne, dès qu'elle a
   relié son compte) ; chacun peut l'éteindre.
7. Cliquez **Tester** : MIA se connecte au serveur et affiche les outils qu'il propose, sans rien
   enregistrer. Puis **Enregistrer le connecteur**.
8. Dans **Outils du serveur**, choisissez pour chaque outil :
   - **Lecture directe** : MIA s'en sert sans demander (proposé d'office pour les outils que le
     serveur déclare en lecture seule) ;
   - **Avec validation** : une carte d'approbation s'affiche dans la conversation avant chaque appel ;
   - **Désactivé** : MIA ne le voit pas.

   Puis **Enregistrer les réglages des outils**.
9. Quand il est prêt, **proposez-le** : basculez l'interrupteur **Proposé dans le chat**, dans le
   bandeau en tête de sa fiche ou à droite de son nom sur la page **Connecteurs**. C'est enregistré
   aussitôt.

## Masqué ou proposé : lire l'état d'un coup d'œil

L'état **dans le chat** décide si quelqu'un voit le connecteur. Deux endroits le montrent, et chacun
le change d'un geste :

| Où | Proposé dans le chat | Masqué |
|---|---|---|
| Page **Connecteurs**, sa carte | Interrupteur allumé à droite du nom, « Dans le menu + de tout le monde » (ou « de certains groupes seulement ») | Interrupteur éteint, carte grisée, « Masqué : il n'apparaît dans le menu + de personne » en orange |
| **Sa fiche**, en tête | Bandeau vert : qui le voit, et comment chacun l'allume | Bandeau orange : « Masqué : personne ne le voit dans le chat » |

- **Masqué n'est pas « réservé aux administrateurs »** : un connecteur masqué n'apparaît dans le
  menu **+** de personne, administrateurs compris. Pour le réserver à quelques personnes, proposez-le
  et choisissez **Certains groupes** sous **Qui peut s'en servir**.
- **Pour le retirer du chat**, masquez-le plutôt que de le supprimer : sa configuration et ses
  réglages d'outils restent. Supprimer rend inexécutables les cartes encore en attente et retire les
  connexions des utilisateurs.

## Ce qui se passe ensuite

- Une fois proposé, le connecteur apparaît dans le menu **+** de ceux qui peuvent s'en servir, dans
  le volet **Connecteurs** ; chacun l'allume pour ses messages.
- Quand un outil **Avec validation** sait faire une **simulation** (pastille « Simulation possible »),
  MIA la lance d'abord et la carte montre ce qui changerait ; sinon, la carte montre les valeurs
  envoyées. Rien ne part avant le clic sur **Approuver**, et tout est revérifié à ce moment-là
  (connecteur toujours proposé, outil toujours actif, personne toujours autorisée).
- Après l'accord, MIA **reprend la réponse** avec ce que le service a renvoyé, en entier : la personne
  lit une réponse rédigée, et la réponse brute reste repliée dans le message ✅. Quand une réponse a
  préparé plusieurs cartes, MIA attend qu'elles soient toutes tranchées (une par une ou avec **Tout
  approuver**), puis rédige une seule réponse avec tous les résultats. Sans crédit restant, ou si la
  personne a posé une autre question entre-temps, la réponse brute s'affiche dépliée, comme avant. Un outil qui ne fait que lire peut rester **Avec validation** ; le passer en
  **Lecture directe** évite la carte quand vous lui faites confiance.
- La liste des outils est **relue toutes les heures**. Un outil qui apparaît, ou qui cesse d'être
  déclaré en lecture seule, passe **Avec validation** en attendant votre choix : il est marqué
  **À revoir** et une pastille le signale sur la page Connecteurs et dans les points à régler.
- Un serveur qui ne répond plus est signalé par une pastille rouge ; ses outils renvoient une
  erreur dans la conversation, que MIA explique.
- Les instructions que le serveur donne aux assistants sont transmises à MIA, sauf si vous décochez
  **Transmettre au modèle les instructions du serveur**.

## Connexion par personne (OAuth)

Choisissez **Chaque personne se connecte** quand le service a un compte par personne : chacun y agit
avec ses propres droits, et rien ne part au nom d'un autre.

1. À l'enregistrement, MIA découvre le serveur d'autorisation du service et **s'y enregistre seule**.
   La carte **Connexion OAuth** indique le serveur, les droits demandés et l'état de la préparation.
   Si l'éditeur vous a donné un **identifiant client** (et un **secret client**), saisissez-les sous
   **Connexion**, et déclarez chez lui l'**adresse de retour** affichée.
2. Cliquez **Me connecter pour tester** : vous autorisez MIA avec votre propre compte, puis revenez
   sur la fiche, où la liste des outils s'affiche. **Tester** utilise alors votre connexion. Vous
   pouvez le faire pendant qu'il est encore **Masqué**.
3. Une fois le connecteur proposé, chaque personne le relie dans **Réglages → Comptes connectés**.
   Tant qu'elle ne l'a pas relié, il figure dans la ligne **Relier un service** du menu **+**, et MIA
   n'a pas ses outils.

MIA refuse un service qui ne propose pas la protection PKCE ou dont les informations de connexion
désignent un autre serveur. **Préparer à nouveau** relit ces informations (par exemple si l'éditeur
les a changées). Une connexion expirée ou révoquée par le service est signalée à la personne, qui
la relie de nouveau.

## Brancher MyBrief

MyBrief, l'outil de comptes rendus de réunion, ouvre ses réunions aux assistants IA par un serveur
MCP. Une fois branché, chacun interroge ses propres réunions depuis MIA : dernières réunions, durée,
tags, décisions, citations de la transcription.

1. **Côté MyBrief**, un administrateur ouvre le service : **Administration → Après la réunion →
   Serveur MCP**. Il y choisit si les comptes rendus et les transcriptions sont lisibles ; sans eux,
   MIA ne voit que les titres, les dates, les durées et les tags.
2. **Côté MIA**, ajoutez un connecteur MCP : un nom (« MyBrief », « Réunions »…), l'adresse
   `https://<votre-mybrief>/api/mcp`, et **Chaque personne se connecte** — chacun ne lira que ses
   propres réunions. Enregistrez : MIA prépare seule la connexion.
3. **Me connecter pour tester**, puis proposez-le dans le chat (interrupteur en tête de sa fiche). Chacun relie ensuite son compte
   MyBrief dans **Réglages → Comptes connectés** et l'allume dans le menu **+**.

MyBrief est en lecture seule pour MIA : ses outils se lisent directement, sans carte de validation.
La fenêtre « Quoi de neuf » l'annonce aux administrateurs tant qu'il n'est pas branché, puis à chacun
une fois qu'il est proposé.

## Le connecteur n'apparaît pas dans le menu + ?

Vérifiez, dans l'ordre :

1. **Il est proposé** : le bandeau en tête de sa fiche est vert (« Proposé dans le chat »). Orange,
   personne ne le voit : basculez l'interrupteur.
2. **La personne fait partie du public** : **Tout le monde**, ou l'un des groupes choisis (actif). Son
   rôle doit aussi avoir le droit **Connecteurs — Utiliser**.
3. **Le volet est déplié** : dans le menu **+**, les connecteurs sont rangés dans le volet
   **Connecteurs**, replié à chaque ouverture du menu.
4. **Connexion par personne** : la carte **Connexion OAuth** de la fiche doit être prête, et la
   personne doit avoir relié son compte dans **Réglages → Comptes connectés** ; sinon le connecteur
   figure dans la ligne **Relier un service**.
5. **Le modèle sait se servir des outils** : avec un modèle qui ne le sait pas (Perplexity, par
   exemple), allumer le connecteur propose de changer de modèle.

Un connecteur à **clé de l'organisation** n'a **pas de carte** dans **Réglages → Comptes connectés** :
il n'y a rien à relier, il se trouve directement dans le menu **+**.

## Limites

- Les tâches programmées et les workflows ne se servent pas des connecteurs personnalisés.
- La clé reste chez MIA : elle ne part jamais au fournisseur du modèle, ni dans une adresse, ni dans
  les journaux. Elle ne s'affiche plus après l'enregistrement ; laisser le champ vide la conserve.
- MIA ne suit jamais une redirection du serveur : indiquez l'adresse exacte.
- Changer l'adresse pour un **autre serveur** demande de saisir la clé de nouveau : une clé enregistrée
  ne part jamais vers un serveur qui n'était pas le sien. En connexion par personne, changer l'adresse
  oublie les comptes reliés : chacun les relie de nouveau.
- Au plus **40 outils actifs** par connecteur sont proposés à MIA ; au-delà, la fiche vous invite à
  désactiver ceux qui ne servent pas.
- Si le service ne répond pas au moment d'une action approuvée, MIA dit que l'action a **peut-être**
  été faite : vérifiez dans le service avant de recommencer.
- Avec **Chaque personne se connecte**, la liste des outils n'est pas relue toutes les heures (MIA
  n'utilise pas le compte de quelqu'un en arrière-plan) : elle est relue quand vous enregistrez la
  fiche ou vous connectez pour tester, et un point à régler vous rappelle une liste ancienne.
- La connexion par personne depuis l'application mobile n'est pas encore prise en charge : reliez
  votre compte depuis un navigateur.
