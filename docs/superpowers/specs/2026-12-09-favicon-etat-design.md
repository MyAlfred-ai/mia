# Favicon d'état — MIA travaille, vous attend, a fini

Date : 2026-12-09 · Demande d'Axel · Taille : petite évolution

## Pourquoi

Une tâche de fond (réponse longue, fichier Excel ou PowerPoint, page web,
workflow) dure de quelques secondes à plusieurs minutes. On change d'onglet
pendant ce temps, et rien ne dit, depuis la barre des onglets, si MIA travaille
encore, si elle attend une décision ou si elle a fini. Le favicon le dira.

## Ce qui est décidé (par Axel)

- **Piste A « point de coin »** : un rond posé en bas à droite du logo (décision d'Axel, d'abord prévu en haut), sa
  couleur et son signe disent l'état.
- **Quatre états** en plus du repos :

| État | Rond | Signe | Titre de l'onglet |
|------|------|-------|-------------------|
| Repos (ajout d'Axel) | gris clair `#C2C0B6` | aucun | aucun |
| Travaille | bleu `#378ADD` | aucun | `(N) ` + titre (N = tâches en cours) |
| Vous attend | orange `#EF9F27` | ‖ | `(!) ` + titre |
| Terminé | vert `#1D9E75` | ✓ | `✓ ` + titre |
| Erreur | rouge `#E24B4A` | ! | `⚠ ` + titre |

  Le rond est cerclé de blanc pour se détacher de n'importe quel logo.
- Formes **fixes**, aucune animation : le navigateur ralentit les minuteurs d'un
  onglet masqué, une pastille qui pulse s'y figerait.

## Approches envisagées

- **A · Point de coin** — retenue : la plus lisible à 16 px, se pose sur
  n'importe quel logo d'organisation.
- B · Anneau autour d'un logo réduit — dit « ça tourne » sans animation, mais
  le logo devient petit et peu lisible pendant le travail.
- C · Compteur en pilule — utile avec plusieurs tâches en parallèle, plus
  chargé ; le nombre est repris dans le titre de l'onglet en A.

## Règles de comportement (mes choix, à corriger)

- **Priorité quand plusieurs états coexistent** : vous attend > erreur >
  travaille > terminé. Ce qui demande une action passe devant.
- **« Travaille »** = au moins un job de la personne en file ou en cours
  (`async_jobs` `pending|running`, hors arrêt demandé — ce que lit déjà le
  tiroir) OU une exécution de workflow `running`.
- **« Vous attend »** = au moins une carte d'approbation en attente non expirée
  (`drive_pending_actions` `pending`, jamais `held`) — ce qui couvre emails,
  écritures de connecteurs, validations et doutes de workflow — OU une
  exécution de workflow `waiting` sans minuteur (`WorkflowRun::waitingForUser`).
  Conséquence assumée : une carte déposée par une tâche programmée (valable une
  semaine) garde l'orange jusqu'à sa décision ou son expiration.
- **« Terminé » / « Erreur »** ne s'affichent que si la tâche a fini pendant
  que la page n'avait pas l'attention (`document.hidden` ou
  `!document.hasFocus()`). Le retour sur l'onglet (focus, `visibilitychange`)
  les efface. Une tâche finie sous les yeux ne laisse rien : on la voit déjà.
  Erreur = job `failed` ou exécution de workflow `failed`/`paused` ; un arrêt
  demandé par la personne (`cancelled`) ne laisse rien.
- **Toutes les pages de l'application connectée** (chat, réglages, espaces,
  administration), car on lance un workflow depuis sa page et une tâche longue
  depuis le chat. Les tâches lancées depuis un autre onglet ou un autre
  appareil comptent aussi (lecture côté serveur, comme le tiroir).
- **PWA installée** (Chrome, Edge, Safari sur Mac) : `navigator.setAppBadge(N)`
  pendant « vous attend » (N = nombre de choses à décider), effacé sinon. Sans
  l'API, rien. L'application mobile Capacitor n'est pas concernée.

## Comment (proposition)

- **Endpoint léger `GET /jobs/status`** (`JobController`, sans session écrite :
  `session_write_close`) : rend `{running: N, waiting: N, jobs: [ids],
  runs: [ids], finished: [{kind, id, status}]}`. Le client renvoie en
  paramètre les identifiants (jobs et exécutions) qu'il voyait en cours ; le
  serveur rend le statut final de ceux qui ne le sont plus, **à cette personne
  seulement**. Lectures indexées, aucun contenu renvoyé.
- **Script `public/assets/js/favicon-status.js`**, chargé `defer` par
  `templates/partials/head-meta.php` pour une personne connectée (le partial est
  inclus par toutes les pages de l'application). Aucun libellé : seulement
  des préfixes de titre. Il lit l'adresse du favicon dans la page (le logo de
  l'organisation, `logo_url`), le dessine dans un canvas 32 × 32 avec le rond,
  et remplace le `<link rel="icon">` par un data-URL ; il remet le logo d'origine
  au repos. Logo illisible (SVG externe, échec de chargement) → rond seul sur
  fond transparent.
- **Rythme** : toutes les 10 s, onglet visible ou non (le navigateur ralentit de
  lui-même un onglet masqué) ; sondage immédiat au retour sur l'onglet et sur
  l'évènement `mia-jobs-changed` déjà émis par le chat. Session expirée → arrêt
  du sondage, sans fenêtre (le tiroir s'en charge).
- Le titre : le préfixe est retiré puis reposé à chaque changement, sans
  toucher au titre que le chat réécrit (`document.title` lu sans préfixe).

## Non-buts

- Pas de son, pas de notification système de plus (elles existent).
- Pas d'animation du favicon.
- Pas de réglage par personne ni d'interrupteur d'administration dans ce lot.

## Laissé au constructeur

- Méthode de comptage des cartes en attente pour une personne (nouvelle
  méthode de `DrivePendingAction`, mêmes filtres d'expiration que
  `pendingForConversation`).
- Tests : forme pure du choix d'état et du préfixe (sous node), endpoint
  cloisonné (fonctionnel), câblage du partial.
- Documentation dans le même commit : `docs/NOUVEAUTES.md`, guide utilisateur,
  page `docs/user/fonctionnalites/conversations/` concernée.
