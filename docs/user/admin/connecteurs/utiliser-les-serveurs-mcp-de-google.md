---
title: Utiliser les serveurs MCP de Google
description: Faire lire Google Drive, Gmail et Google Agenda par les serveurs MCP de Google — la voie que Google réserve aux agents IA à partir de février 2027 — avec repli automatique sur l'API, et préparer le projet Google Cloud.
sidebar:
  order: 3
---

Google met à disposition des agents IA un **serveur MCP** par service. MIA peut s'en servir pour
**lire** Google Drive, Gmail et Google Agenda, à la place de l'API qu'elle emploie depuis toujours :

- **Google Drive** : recherche avec la pertinence calculée par Google, un extrait du contenu de
  chaque fichier, propriétaire et dernier modificateur, le filtre « partagé par » et la recherche
  dans tout un dossier en une requête ;
- **Gmail** : recherche et lecture des emails, brouillons compris ;
- **Google Agenda** : liste des agendas, recherche et lecture des évènements.

Les utilisateurs n'ont rien à refaire : ce sont les mêmes connexions, avec les mêmes autorisations.
Les **écritures** (brouillons, évènements, documents, rangement) passent toujours par l'API, après la
carte d'approbation de MIA. **Google Tasks** reste aussi sur l'API : son serveur MCP n'emploie pas les
mêmes identifiants de tâches, et MIA modifie les tâches qu'elle lit.

## Pourquoi s'en soucier

À partir du **1er février 2027**, Google exige des agents IA **externes** qu'ils passent par ses
serveurs MCP (ou par son outil en ligne de commande) pour lire les données Google Workspace. Un
**usage interne** à votre organisation — le client OAuth de MIA déclaré « Interne » dans votre
projet Google Cloud — peut garder l'API. Le palier gratuit des serveurs MCP compte **5 000 requêtes
par jour**, par projet et par service ; le tableau de bord des quotas de la console Google Cloud
montre l'usage réel.

## Avant de commencer

- Un accès administrateur au **projet Google Cloud** qui porte le client OAuth de MIA (celui de
  **Organisation → Authentification**). L'écran de MIA affiche son numéro.
- Votre propre compte Google Drive, Gmail ou Google Agenda relié dans **Réglages → Comptes
  connectés** : l'essai de chaque service se fait avec votre connexion.

## Étapes

1. Dans MIA : **Administration → Capacités → Connecteurs**, carte **Google Drive**, **Gmail** ou
   **Google Agenda**, lien **Serveur MCP de Google**.
2. Dans la console Google Cloud, sur ce projet, activez les API **Drive MCP API**, **Gmail MCP API**
   et **Calendar MCP API** (lien **Activer les trois d'un coup** de l'écran), ou seulement celles
   des services que vous passez en MCP. Les API Google Drive, Gmail et Calendar restent activées.
3. Dans **Google Auth Platform → Clients**, ouvrez le client de MIA et cochez **Use this client for an
   AI-powered agent**, puis enregistrez.
4. Revenez dans MIA et cliquez **Essayer et activer** sur la carte du service. MIA fait d'abord un
   essai avec votre connexion — la liste des outils du serveur, puis une lecture minimale : rien n'est
   écrit, aucun contenu n'est lu — et ne passe le service au serveur de Google que si l'essai réussit.
   Le bouton indique « Essai en cours… », puis le résultat s'affiche dans la carte.
5. Faites de même pour chaque service. **Tester seulement** fait l'essai sans rien changer ;
   **Revenir à l'API** rend au service sa lecture d'avant.

## Résultat

Chaque carte de l'écran dit comment le service est lu (serveur MCP ou API), montre le résultat du
dernier essai — avec, en cas de refus, un lien vers la page de la console Google Cloud qui le règle — et
si votre compte est relié. Sans compte relié, l'essai n'est pas possible : la carte propose de le relier.

## Cas particuliers

- **Repli automatique.** Si Google refuse le serveur (API non activée, client non marqué, panne), MIA
  lit par l'API, sans rien dire à l'utilisateur ; une ligne `[Drive MCP]`, `[Gmail MCP]` ou
  `[Agenda MCP]` dans les **Journaux** le signale.
- **Éléments d'une autre organisation.** Par défaut, Google demande une confirmation de l'utilisateur
  pour qu'un agent IA lise des fichiers, emails ou évènements venus d'une autre organisation. MIA ne
  sait pas encore recueillir cette confirmation : elle lit alors ces éléments par l'API, comme
  aujourd'hui. Sur Gmail, Google ne refuse pas toujours : il **retire** de la recherche les emails d'un
  client ou les brouillons adressés à l'extérieur. MIA s'en aperçoit et refait alors toute la
  recherche par l'API : rien n'est perdu, la réponse est seulement un peu plus longue. L'essai de
  Gmail le signale. Pour que le serveur de Google rende aussi ces éléments : console d'administration
  Google → **Agents → Agent access management → User review for external agents → External data
  access** : **Allow** — un choix de votre organisation, qui vaut pour tous les agents IA externes.
- **Blocage par votre administrateur Google Workspace.** Si votre console d'administration Google
  bloque une lecture pour les agents IA (**Agents → Agent access management**), MIA le dit à
  l'utilisateur et ne la contourne jamais par l'API.
- **Règle de protection des données.** Un élément protégé par une règle de prévention des pertes de
  données (DLP) ou d'utilisation par l'IA — de votre organisation ou de celle qui le possède — n'est
  pas lu par le serveur de Google. Sur Google Drive et Gmail, MIA ne le lit pas non plus par l'API et
  le dit à l'utilisateur.
- **Google Agenda fait exception.** Son serveur refuse d'un bloc la **liste des agendas** dès qu'un
  seul agenda est concerné, et toute **recherche d'évènements** dès qu'un seul évènement de la période
  l'est : l'agenda entier deviendrait illisible. MIA lit alors par l'API, comme avant l'activation ;
  une ligne `[Agenda MCP]` des **Journaux** le signale. Le serveur de Google n'apporte rien dans ce
  cas : l'essai est refusé et le dit. Gardez Google Agenda sur l'API, ou faites lever la règle.
- **Service activé malgré un essai refusé.** Si un service reste lu par le serveur de Google alors que
  son dernier essai a été refusé, une pastille le signale sur sa carte, sur celle du connecteur et dans
  les points à régler du tableau de bord : relancez l'essai, ou choisissez **Revenir à l'API**.
- **La case « AI-powered agent » n'est pas proposée sur le client de MIA.** Google recommande un client
  distinct quand le même client sert aussi à se connecter à l'application. Il faudra alors un client
  OAuth réservé aux connecteurs, et chaque utilisateur reliera ses services Google une fois de plus.
- **Brouillons Gmail.** Le serveur de Google ne mêle jamais les brouillons à une recherche d'emails :
  MIA les cherche par l'outil du serveur réservé aux brouillons, et lit un brouillon par l'API.
- **Ce qui reste sur l'API.** Les créneaux libres de l'agenda, les pièces jointes des emails, la
  lecture d'un brouillon, la lecture complète d'un fichier Drive, les collectes de beaucoup d'éléments
  et les workflows passent toujours par l'API.

## En cas de problème

| Message de l'essai | Quoi faire |
|---|---|
| L'API « … MCP API » n'est pas activée | Activez-la dans le projet indiqué, puis relancez l'essai. |
| Google refuse le client OAuth de MIA | Cochez **Use this client for an AI-powered agent** sur le client de MIA. |
| Le serveur MCP de Google est injoignable | Le serveur de MIA doit pouvoir joindre `drivemcp.googleapis.com`, `gmailmcp.googleapis.com` et `calendarmcp.googleapis.com`. |
| L'administrateur Google Workspace bloque cette action | Revoyez la règle **User review for external agents** de votre console d'administration Google. |
| Google refuse la liste de vos agendas (règle DLP ou IA) | Gardez Google Agenda sur l'API, ou faites lever la règle qui protège l'agenda en cause. Activé malgré tout, MIA lit l'agenda par l'API. |
| Une pastille dit « lu par le serveur MCP de Google malgré un essai refusé » | Relancez l'essai sur la carte du service ; s'il est encore refusé, choisissez **Revenir à l'API**. |
| Lecture réussie, mais Google masque à MIA les éléments d'une autre organisation | Rien à faire : MIA les lit par l'API. Pour que le serveur de Google les rende aussi, réglez **External data access** sur **Allow** (voir plus haut). |
| Reliez d'abord votre propre compte | Reliez-le dans **Réglages → Comptes connectés**, puis relancez. |
