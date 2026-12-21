# Connecteurs MCP personnalisés — conception

Date : 2026-12-15 · Demande d'Axel · Taille : projet (3 lots)

## Pourquoi

Brancher une application à MIA demande aujourd'hui du code : un service, un
fournisseur d'outils, une ligne dans le catalogue des connecteurs, un écran.
Axel veut qu'un administrateur **déclare lui-même** un serveur MCP (adresse,
clé éventuelle, description) et que les utilisateurs le retrouvent dans leurs
connecteurs, pour essayer vite des applications maison ou du commerce. Deux
cibles de test nommées :

- **myCRM** (maison) : serveur MCP en production depuis le 2026-12-10,
  `https://intranet.myalfred.ai/myCRM/mcp`, clé « MIA » en lecture seule
  (`Authorization: Bearer mycrm_mcp_…`), 3 outils de lecture, 2 d'écriture
  avec simulation `dryRun`, guide écrit pour MIA (myCRM, `documentations/API.md` § M9).
- **Pennylane** (commerce) : serveur `https://mcp.pennylane.com/mcp`,
  Streamable HTTP, **OAuth 2.1 + PKCE + enregistrement dynamique du client,
  aucune clé API**, accès par personne (chacun se connecte avec son compte),
  lecture seule, 31 outils (doc relue le 2026-12-15 :
  `pennylane-mcp.readme.io/docs/getting-started`).

Réussite : un administrateur ajoute myCRM en deux minutes, un utilisateur lui
demande « quels sont mes prospects en attente ? » et obtient la réponse ; une
personne relie son compte Pennylane et demande « quelles factures clients sont
en retard ? ».

## Objectifs, non-objectifs, anti-objectifs

**Objectifs**
- Déclarer, tester, régler, masquer, supprimer un serveur MCP distant (Streamable HTTP) sans code.
- Trois modes d'accès : sans authentification, clé de l'organisation, connexion OAuth de chaque personne.
- Le connecteur apparaît dans le volet Connecteurs du menu « + » comme les autres.
- Lectures exécutées directement ; écritures soumises à la carte d'approbation.
- Fonctionne avec tous les modèles qui pilotent des outils (8 fournisseurs sur 9).

**Non-objectifs (lots ultérieurs ou jamais)**
- Serveurs MCP locaux (stdio) : MIA ne lance aucun programme.
- Ressources, prompts, sampling, élicitation MCP : seuls `tools/list` et `tools/call`.
- Confier le serveur au « MCP distant » d'un fournisseur de modèle (Anthropic, OpenAI) : la clé partirait chez lui et les écritures sauteraient la carte de MIA.

**Anti-objectifs (échec même si ça marche)**
- Une clé ou un jeton qui part au fournisseur du modèle, dans une adresse, un journal ou une page.
- Une écriture exécutée sans carte parce que le serveur s'est déclaré « lecture seule » à tort.
- Un serveur à 40 outils qui alourdit chaque message de quelqu'un qui ne l'a pas allumé.
- Une requête réseau vers le serveur MCP à chaque affichage du chat.

## Approches envisagées

- **A · Connecteur de l'organisation dans le menu « + »** — retenue. Entrée
  déclarée en base, interrupteur par message comme Gmail ou Slack, accès borné
  par groupes. La Recherche Internet, qui n'est pas personnelle non plus, vit
  déjà dans ce menu. Avec OAuth, l'entrée devient un vrai connecteur personnel
  (carte dans Comptes connectés).
- B · Outil d'assistant (ligne `chat_tools`, comme n8n) — écarté comme modèle
  principal : pas de case à cocher, invisible hors assistant, et ne convient
  pas à OAuth par personne. Précédent : n8n a quitté les connecteurs (mig. 060)
  parce que c'était une capacité d'organisation ; ici Axel veut explicitement
  le menu des connecteurs.
- C · Connecteur MCP natif du fournisseur de modèle — écarté (anti-objectifs).

## Décisions

### D'Axel
- Approche A, menu « + », réglages par l'administrateur.
- Pennylane est une cible : la connexion OAuth par personne fait partie du projet.

### Les miennes (à corriger)
- **Trois lots** livrables séparément : 1 = clé de l'organisation (myCRM) ;
  2 = OAuth par personne (Pennylane) ; 3 = « Laisser MIA choisir », tâches
  programmées, workflows, points à régler.
- **Accès** : « Tout le monde » ou « Certains groupes » (groupes actifs de la
  personne), toujours sous le droit « Connecteurs — Utiliser ». Créer, modifier
  et supprimer = « Connecteurs — Modifier » (administrateurs par défaut).
- **Clé de l'organisation = une seule identité** chez la cible : tout le monde
  agit sous la clé (myCRM signe « MCP MIA »). L'écran le dit.
- **Adresse** : https obligatoire, sauf hôte interne (même règle que MyBrain,
  `MyBrainClient::normalizeBaseUrl`) ; redirections jamais suivies ; délai 30 s.
- **Authentification par clé** : en-tête au choix — `Authorization: Bearer` (défaut)
  ou un en-tête nommé (`X-API-Key`…). Clé chiffrée, champ vide = clé conservée.
- **Mode de chaque outil** : *Lecture directe*, *Avec validation*, *Désactivé*.
  Au PREMIER test (outils vus par l'administrateur) : `annotations.readOnlyHint
  === true` → lecture directe, sinon avec validation (sans annotation = écriture).
  Le choix de l'administrateur est gardé outil par outil.
- **Outil apparu ou changé APRÈS la relecture de l'administrateur** (relecture
  horaire ou test suivant) : un nouvel outil arrive en *Avec validation*, même
  annoncé en lecture seule, et un point à régler « N outils à revoir » s'allume
  jusqu'à ce que l'administrateur l'ouvre ; un outil en lecture directe dont
  l'annotation perd `readOnlyHint` repasse en *Avec validation*. Un outil disparu
  du serveur n'est plus exposé (son réglage est gardé s'il revient).
- **Liste des outils gardée en base** (outils, instructions du serveur, nom et
  version), relue au test, à l'enregistrement et par l'entretien du worker
  toutes les heures — jamais pendant un message. Pour un connecteur OAuth, la
  liste vient du jeton de qui l'a relu en dernier : l'administrateur qui teste
  avec son propre compte, sinon la première personne qui se connecte ; la
  relecture horaire prend le jeton valide le plus récemment utilisé, n'importe
  quelle personne (la liste des outils n'est pas une donnée personnelle). Aucun
  jeton valide : la liste reste telle quelle, point à régler au-delà de 7 jours.
  Un outil que le serveur refuse à une personne (portées, offre) lui rend une
  erreur au moment de l'appel.
- **Instructions du serveur** (`initialize.instructions`) : affichées à
  l'administrateur, ajoutées au prompt quand le connecteur est engagé, coupées
  à 4 000 caractères, case pour les couper.
- **Description de l'administrateur** : montrée à l'utilisateur (menu « + »)
  et au modèle (« Quand t'en servir »). Contenu d'instance, jamais traduit.
- **Simulation** : si le schéma d'un outil à valider porte un booléen `dryRun`
  (ou `dry_run`), MIA l'appelle d'abord en simulation et montre la réponse sur
  la carte ; une simulation refusée (`isError`) repart au modèle, sans carte.
  Au clic, l'appel réel part avec les mêmes arguments, sans `dryRun`.
- **Jamais de nouvel essai automatique d'une écriture** (délai, réseau) : la
  carte se ferme en échec, le message le dit.
- **Noms d'outils vus par le modèle** : préfixe court propre au connecteur,
  caractères `[a-zA-Z0-9_-]`, 64 au plus (empreinte si plus long) ; table de
  correspondance dans le fournisseur d'outils.
- **Résultats** : texte des blocs `text`, puis `structuredContent` en JSON s'il
  est court ; images et ressources nommées, non transmises ; marqués « données
  de tiers » ; un `isError` est rendu au modèle tel quel (c'est lui qui dit
  quoi demander à l'utilisateur).
- **OAuth (lot 2)**, selon la spécification MCP d'autorisation 2025-11-25 :
  découverte par `WWW-Authenticate: resource_metadata` puis métadonnées de la
  ressource (RFC 9728) puis du serveur d'autorisation (RFC 8414 / OIDC, ordre
  de la spec) ; client préenregistré (saisi par l'administrateur) sinon
  enregistrement dynamique (RFC 7591), fait une fois par connecteur ; PKCE S256
  (refus si `code_challenge_methods_supported` absent) ; paramètre `resource`
  dans l'autorisation ET l'échange ; portées = celles du 401 sinon
  `scopes_supported` ; `state` vérifié ; jetons par personne dans
  `user_drive_tokens` (fournisseur `mcp:<id>`), rafraîchis à la demande,
  jeton de rafraîchissement roulant gardé ; adresse de retour dédiée
  `/settings/mcp/callback`. Client Metadata Document (CIMD) : non fait au lot 2.

### Issues de la relecture (les miennes, à corriger)
- **Le plan détaille les lots 1 et 2** ; le lot 3 n'est qu'esquissé, avec ses
  questions ouvertes (une tâche « sans validation » peut-elle écrire par MCP ?
  une brique de workflow peut-elle appeler un outil MCP ? comment « Laisser MIA
  choisir » charge-t-il 31 outils ?). Jusqu'au lot 3 : pas de connecteur MCP
  dans les tâches programmées ni les workflows, et une action MCP n'est jamais
  exécutée sans carte.
- **Application mobile** : la connexion OAuth du lot 2 vise le navigateur ;
  le parcours natif (comme Google et Microsoft, qui bloquent les vues web
  intégrées) passe au lot 3.
- **Essais** : un faux serveur MCP local (`php -S`) sert à tous les tests
  automatiques, y compris OAuth (faux serveur d'autorisation) ; les essais
  réels attendent l'accord d'Axel (cf. Contraintes).

## Ce que voient les gens

**Administrateur** — Capacités → Connecteurs, section « Connecteurs
personnalisés » sous les connecteurs livrés, bouton **Ajouter un connecteur MCP**
→ page `/admin/connectors/mcp/new` puis `/admin/connectors/mcp/{id}` :

```
Nom              [Mon CRM            ]  Couleur [●]
Adresse MCP      [https://intranet.myalfred.ai/myCRM/mcp]
Connexion        (•) Clé de l'organisation  ( ) Chaque personne se connecte (OAuth)  ( ) Aucune
  En-tête        [Authorization: Bearer ▾]   Clé [••••••••• (vide = conservée)]
Description      [Prospects et devis de MyAlfred. Pour chercher un client, …]
Qui peut s'en servir  (•) Tout le monde  ( ) Certains groupes [☐ Commerciaux ☐ …]
Proposé dans le chat  [interrupteur]
[ Tester ]  [ Enregistrer ]

Outils découverts (5) — mis à jour il y a 3 min · serveur mycrm-prospects 1.0.0
  list_prospects    Lecture directe ▾   « Liste les prospects… »
  create_prospect   Avec validation ▾   écrit (pas d'annotation lecture seule)
Instructions du serveur ▸ (repliées)   ☑ Les transmettre au modèle
```

Enregistrement manuel (secrets, comme Slack et Authentification). Tester =
`initialize` + `tools/list`, résultat en clair (connecté, clé refusée, serveur
coupé, adresse sans https…).

**Utilisateur** — volet Connecteurs du menu « + » : ligne « Mon CRM » avec sa
pastille de couleur, la description en infobulle, un interrupteur mémorisé
comme les autres. OAuth non relié : dans « Relier N services » ; carte dans
Réglages → Comptes connectés (Connecter / Déconnecter, état expiré).

**Conversation** — trace « Mon CRM : search_prospects » ; une écriture dépose
une carte « Mon CRM — update_prospect » avec les arguments en clair et, si
possible, la simulation ; ✅ avec le résultat après approbation.

## Contraintes

- PHP 8.3, pas d'autoloader (`config/classes.php` ET `tests/bootstrap.php`),
  `declare(strict_types=1)`, français dans le code, i18n `t()`/`te()`/`tj()`.
- Partir de `develop` ; prochaine migration = numéro libre après celui de
  `develop` au moment de la tâche (119 au 2026-12-15).
- `drive_pending_actions.tool` est un VARCHAR(40) : l'action déposée porte un
  nom fixe (`executer_outil_mcp`), l'outil MCP voyage dans les arguments.
- `user_drive_tokens.provider` est un VARCHAR(20) : `mcp:<id>` y tient.
- Règle globale : aucune requête vers un serveur de production (myCRM) sans
  accord d'Axel adresse par adresse ; seuls `initialize` et `tools/list`.

## Laissé au constructeur

Nom des classes et des routes au-delà de ceux cités, découpage des gabarits,
famille d'icône de la trace, forme exacte des messages d'erreur, borne de
taille d'un résultat (≤ 60 000 caractères, la condensation du registre
s'applique au-delà).
