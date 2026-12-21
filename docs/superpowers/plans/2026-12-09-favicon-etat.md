# Favicon d'état — plan de réalisation

> Exécution : native (Axel : « vérifie puis commit et push sur develop à la fin »).

**But :** le favicon et le titre de l'onglet disent si MIA travaille, vous attend, a fini ou a échoué.

**Architecture :** une lecture serveur (`ActivityStatus::forUser`) derrière `GET /jobs/status`, un script autonome (`favicon-status.js`) chargé par `head-meta.php` qui sonde, choisit l'état et dessine le rond sur le logo.

**Spec :** `docs/superpowers/specs/2026-12-09-favicon-etat-design.md`

## Contraintes globales
- Couleurs : bleu `#378ADD`, orange `#EF9F27` (‖), vert `#1D9E75` (✓), rouge `#E24B4A` (!), cerclés de blanc.
- Priorité : waiting > error > running > done > idle.
- Préfixes de titre : `(N) `, `(!) `, `✓ `, `⚠ `.
- Sondage 10 s ; aucune animation ; aucun contenu renvoyé par l'endpoint.

## Points à surveiller
1. Ids d'une autre personne passés à l'endpoint → ignorés (test fonctionnel).
2. Job d'une étape de workflow → compté une fois (dans l'exécution, pas comme job).
3. Chat qui réécrit `document.title` → préfixe reposé (MutationObserver).
4. Logo illisible / canvas indisponible → titre seul, jamais d'erreur.
5. Session expirée → sondage arrêté après 3 échecs.

### Tâche 1 : lecture serveur + endpoint
- Create `src/Jobs/ActivityStatus.php` : `forUser(int $userId, list<int> $jobIds, list<int> $runIds): array{running:int, waiting:int, jobs:list<int>, runs:list<int>, finished:list<array{kind:string,id:int,outcome:string}>}` ; pures `jobOutcome(string $status, bool $hasError): ?string`, `runOutcome(string $status): ?string`, `ids(mixed $raw): list<int>` (≤ 50).
- Add `DrivePendingAction::countPendingForUser(int $userId): int`.
- `JobController::status()`, route `GET /jobs/status`, require dans `config/classes.php` et `tests/bootstrap.php`.
- Tests : `tests/Unit/FaviconStatusTest.php` (pures), `tests/Functional/ActivityStatusPipelineTest.php`.

### Tâche 2 : script + chargement
- Create `public/assets/js/favicon-status.js` : partie pure `MiaFaviconStatus.{stateOf, titlePrefix, stripPrefix}` exécutée sous node ; partie DOM (sonde, canvas, titre, badge d'application).
- `head-meta.php` : `<script defer>` si `$miaHeadUserId > 0`.
- Tests : node (priorités, préfixes), câblage.

### Tâche 3 : docs
- `docs/NOUVEAUTES.md`, `docs/GUIDE-UTILISATEUR.md`, `docs/user/fonctionnalites/conversations/…`, section CLAUDE.md.
