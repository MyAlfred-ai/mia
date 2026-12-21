# Connecteurs MCP personnalisés — plan de réalisation

> **Pour les agents :** sous-compétence REQUISE : superpowers:subagent-driven-development ou superpowers:executing-plans, tâche par tâche. Étapes en cases à cocher (`- [ ]`).

**But :** un administrateur déclare un serveur MCP distant (adresse, clé ou connexion OAuth, description) ; les utilisateurs l'allument dans le menu « + » et MIA lit directement, écrit après une carte d'approbation.

**Architecture :** une table `mcp_connectors` lue par un modèle (`McpConnector`), un service qui fabrique le client MCP existant (`McpHttpClient`, généralisé) selon le mode d'accès, et un fournisseur d'outils (`McpConnectorTools`) branché dans `runSend` à côté des connecteurs livrés. Les règles qui décident (noms, modes, fusion après relecture, simulation, rendu) sont des statiques pures de `McpToolPolicy`. OAuth (lot 2) = `McpOAuth` (découverte, PKCE, enregistrement) + `McpUserConnection` (jetons par personne dans `user_drive_tokens`).

**Pile :** PHP 8.3 strict, MySQL 8, MCP Streamable HTTP 2025-06-18, OAuth 2.1 (spec MCP d'autorisation 2025-11-25), JS sans framework.

**Spec :** `docs/superpowers/specs/2026-12-15-connecteurs-mcp-personnalises-design.md`

## Contraintes globales

- Partir de `origin/develop` (cette branche part de `main`, 75 commits de retard) : `git rebase origin/develop` avant la tâche 1.
- Migration : numéro libre suivant celui de `develop` au moment de la tâche (119 au 2026-12-15 — refaire `git fetch` avant de numéroter).
- Pas d'autoloader : chaque classe neuve dans `config/classes.php` ET `tests/bootstrap.php`, après ses dépendances.
- Textes d'écran par `t()`/`te()`/`tj()`, clés françaises, traductions dans `lang/en.php` ; nom et description d'un connecteur = contenu d'instance, jamais traduits.
- Action déposée : nom fixe `executer_outil_mcp` (colonne VARCHAR(40)) ; outil MCP dans les arguments.
- Jetons par personne : `user_drive_tokens.provider` = `mcp:<id>` (VARCHAR(20)).
- Adresse : https obligatoire sauf hôte interne (`MyBrainClient::isInternalHost`) ; aucune redirection suivie ; délai 30 s.
- Clé : en-tête `Authorization: Bearer` par défaut, sinon en-tête nommé ; chiffrée (`Encryption`) ; champ vide = conservée ; jamais dans une adresse, un journal, le prompt.
- Instructions du serveur coupées à 4 000 caractères ; résultat d'outil coupé à 60 000 caractères avant le modèle.
- Liste des outils relue toutes les heures par l'entretien, jamais pendant un message ; liste OAuth figée > 7 jours = point à régler.
- Nom d'outil vu par le modèle : `[a-zA-Z0-9_-]`, 64 caractères au plus.
- Aucune requête vers myCRM de production sans accord d'Axel adresse par adresse ; seulement `initialize`, `tools/list` et, si autorisé, un outil de lecture.
- Tests : `php phpunit.phar <fichier>` ; fonctionnels : `TEST_DB_PORT=3399 TEST_DB_NAME=myllm_test_mcp php phpunit.phar <fichier>` (base dédiée, jamais arrêter ni vider le conteneur partagé).

## Points de relecture

1. **Schéma d'outil inhabituel** (sans `inputSchema`, `properties` vide, types union `["number","null"]`, objet libre imbriqué) → un schéma accepté par chaque fournisseur ; aucun 400 du modèle. Test : tâche 1 (`schemaForModel`) + tâche 6 (définitions passées par `GeminiAdapter::geminiSchema`).
2. **Serveur injoignable, 500 ou trop lent pendant un message** → `['error' => …]` lisible pour le modèle, la réponse continue, aucune exception dans le flux. Test : tâche 6 (faux serveur en 500, port fermé).
3. **Connecteur désactivé, supprimé, groupe retiré ou outil passé en « Désactivé » entre le dépôt de la carte et le clic** → refus au clic, rien n'est appelé. Test : tâche 7.
4. **Nom d'outil MCP avec point, espace, accents, ou de plus de 64 caractères, deux noms qui se confondent après nettoyage** → noms valides et distincts, appel relayé au BON nom MCP. Test : tâche 1.
5. **Redirection (301/302) du serveur MCP ou du serveur d'autorisation** → jamais suivie, erreur « adresse à vérifier », la clé ne part pas ailleurs. Test : tâche 2 (client) et tâche 10 (découverte OAuth).

---

# Lot 1 — clé de l'organisation (myCRM)

### Task 1: règles pures des outils

**Fichiers :**
- Créer : `src/Mcp/McpToolPolicy.php`
- Test : `tests/Unit/McpToolPolicyTest.php`

**Interfaces :**
- Produit :
  - `McpToolPolicy::MODE_READ = 'read'`, `MODE_APPROVE = 'approve'`, `MODE_OFF = 'off'`, `RESULT_MAX = 60000`, `INSTRUCTIONS_MAX = 4000`
  - `exposedName(int $connectorId, string $mcpName, array $taken = []): string` — `m{id}_` + nom nettoyé (`[^a-zA-Z0-9_-]` → `_`, accents retirés) ; > 64 → 55 premiers caractères + `_` + 8 hex de sha1 ; déjà pris → suffixe `_2`, `_3`…
  - `defaultMode(array $tool): string` — `annotations.readOnlyHint === true` → read, sinon approve
  - `merge(array $knownTools, array $modes, array $freshTools, bool $firstReview): array{modes: array<string,string>, review: list<string>}`
  - `dryRunParam(mixed $inputSchema): ?string` — `'dryRun'` ou `'dry_run'` si propriété booléenne, sinon null
  - `schemaForModel(mixed $inputSchema): array` — toujours `{type: object, properties: {…}}`, `required` filtré sur les propriétés présentes
  - `resultForModel(array $mcpResult, int $max = self::RESULT_MAX): array` — `{texte}` (blocs `text` joints) + `donnees` (`structuredContent` si son JSON ≤ 8 000 caractères) + `non_transmis` (types image/resource nommés) ; `isError` → `{error: texte}` ; coupé à `$max` avec `tronque: true`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
public function testNomExposeValideEtDistinct(): void {
    $this->assertSame('m3_search_prospects', McpToolPolicy::exposedName(3, 'search_prospects'));
    $this->assertSame('m3_factures_clients', McpToolPolicy::exposedName(3, 'factures.clients'));
    $long = McpToolPolicy::exposedName(3, str_repeat('a', 80));
    $this->assertSame(64, strlen($long));
    $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $long);
    $this->assertSame('m3_a_b', McpToolPolicy::exposedName(3, 'a.b'));
    $this->assertSame('m3_a_b_2', McpToolPolicy::exposedName(3, 'a b', ['m3_a_b']));
}
public function testPremiereRelectureSuitLesAnnotations(): void {
    $fresh = [['name' => 'lire', 'annotations' => ['readOnlyHint' => true]], ['name' => 'ecrire']];
    $r = McpToolPolicy::merge([], [], $fresh, true);
    $this->assertSame(['lire' => 'read', 'ecrire' => 'approve'], $r['modes']);
    $this->assertSame([], $r['review']);
}
public function testOutilApparuApresRelectureAttendUneValidation(): void {
    $known = [['name' => 'lire', 'annotations' => ['readOnlyHint' => true]]];
    $fresh = array_merge($known, [['name' => 'nouveau', 'annotations' => ['readOnlyHint' => true]]]);
    $r = McpToolPolicy::merge($known, ['lire' => 'read'], $fresh, false);
    $this->assertSame('approve', $r['modes']['nouveau']);
    $this->assertSame(['nouveau'], $r['review']);
}
public function testLecturePerdueRepasseEnValidation(): void {
    $known = [['name' => 'lire', 'annotations' => ['readOnlyHint' => true]]];
    $r = McpToolPolicy::merge($known, ['lire' => 'read'], [['name' => 'lire']], false);
    $this->assertSame('approve', $r['modes']['lire']);
    $this->assertSame(['lire'], $r['review']);
}
public function testOutilDisparuGardeSonReglage(): void {
    $r = McpToolPolicy::merge([['name' => 'x']], ['x' => 'off'], [], false);
    $this->assertSame('off', $r['modes']['x']);
}
public function testSimulationReconnue(): void {
    $this->assertSame('dryRun', McpToolPolicy::dryRunParam(['properties' => ['dryRun' => ['type' => 'boolean']]]));
    $this->assertNull(McpToolPolicy::dryRunParam(['properties' => ['dryRun' => ['type' => 'string']]]));
}
public function testSchemaToujoursObjet(): void {
    $this->assertSame(['type' => 'object', 'properties' => []], McpToolPolicy::schemaForModel(null));
    $s = McpToolPolicy::schemaForModel(['type' => 'object', 'properties' => ['a' => ['type' => ['number', 'null']]], 'required' => ['a', 'zz']]);
    $this->assertSame(['a'], $s['required']);
}
public function testResultat(): void {
    $ok = McpToolPolicy::resultForModel(['content' => [['type' => 'text', 'text' => 'Bonjour'], ['type' => 'image', 'data' => '…']]]);
    $this->assertSame('Bonjour', $ok['texte']);
    $this->assertSame(['image'], $ok['non_transmis']);
    $this->assertSame(['error' => 'Société ambiguë'], McpToolPolicy::resultForModel(['isError' => true, 'content' => [['type' => 'text', 'text' => 'Société ambiguë']]]));
    $big = McpToolPolicy::resultForModel(['content' => [['type' => 'text', 'text' => str_repeat('x', 70000)]]]);
    $this->assertTrue($big['tronque']);
    $this->assertSame(60000, mb_strlen($big['texte']));
}
```

- [ ] **Étape 2 :** `php phpunit.phar tests/Unit/McpToolPolicyTest.php` → ÉCHEC (classe inconnue).
- [ ] **Étape 3 :** écrire `McpToolPolicy` (statiques pures, aucune base, aucun réseau) ; `require` dans `config/classes.php` et `tests/bootstrap.php`.
- [ ] **Étape 4 :** relancer → SUCCÈS.
- [ ] **Étape 5 :** commit `feat(mcp): règles des outils d'un connecteur MCP personnalisé`.

### Task 2: client MCP généralisé + faux serveur

**Fichiers :**
- Modifier : `src/Connectors/McpHttpClient.php`
- Créer : `tests/Support/fake_mcp.php` (routeur `php -S`)
- Test : `tests/Unit/McpHttpClientCustomTest.php`

**Interfaces :**
- Produit (sans rien changer pour les appelants Google) :
  - constructeur `__construct(string $url, ?\Closure $token, ?\Closure $transport = null, string $clientName = 'MIA', int $timeout = 30, string $authHeader = 'Authorization', string $authScheme = 'Bearer')` — `$token === null` = aucun en-tête d'authentification ; `$authScheme === ''` = valeur brute (en-tête `X-API-Key: <clé>`)
  - `listAllTools(int $maxPages = 10): array` — suit `nextCursor`
  - `serverInstructions(): string`, `serverInfo(): array` — lus dans la réponse d'`initialize`
  - statut 3xx → `McpException(McpException::HTTP, 'Redirection refusée…', $status)`
- `fake_mcp.php` : variables d'environnement `FAKE_MCP_LOG` (journal JSON des requêtes : en-têtes, corps), `FAKE_MCP_KEY` (clé attendue + nom d'en-tête `FAKE_MCP_HEADER`), `FAKE_MCP_MODE` (`ok` | `error500` | `redirect` | `paged`) ; sert `initialize` (avec `instructions`), `tools/list` (outils `lire_prospects` readOnlyHint, `modifier_prospect` avec propriété `dryRun`), `tools/call` (écho des arguments, `isError` si argument `refuse`), `notifications/initialized` → 202.

- [ ] **Étape 1 : tests qui échouent** (transport injecté, sans réseau) :
  - `testCleDansUnEnTeteNomme` : `authHeader: 'X-API-Key'`, `authScheme: ''` → en-tête `X-API-Key: k` envoyé, aucun `Authorization`.
  - `testSansAuthentification` : `$token = null` → aucun `Authorization`.
  - `testListeDesOutilsPaginee` : deux pages (`nextCursor` = `p2`) → 3 outils, second appel portant `params.cursor = 'p2'`.
  - `testInstructionsDuServeurGardees` : `serverInstructions()` = texte d'`initialize`, `serverInfo()['name']` = `fake`.
  - `testRedirectionJamaisSuivie` : transport rend 302 + `Location: https://autre` → `McpException`, statut 302, un seul appel au transport.
  - `testAppelantsGoogleInchanges` : constructeur à trois arguments → `Authorization: Bearer t`.
- [ ] **Étape 2 :** `php phpunit.phar tests/Unit/McpHttpClientCustomTest.php` → ÉCHEC.
- [ ] **Étape 3 :** modifier `McpHttpClient` ; écrire `fake_mcp.php`.
- [ ] **Étape 4 :** relancer ce test ET `tests/Unit/GoogleMcpTest.php tests/Unit/DriveMcpSearchTest.php` → SUCCÈS.
- [ ] **Étape 5 :** commit `feat(mcp): client MCP sans clé, en-tête nommé, liste paginée`.

### Task 3: table et modèle des connecteurs

**Fichiers :**
- Créer : `database/migrations/<n>_mcp_connectors.sql`, `src/Mcp/McpConnector.php`
- Test : `tests/Unit/McpConnectorInputTest.php`, `tests/Functional/McpConnectorModelTest.php`

**Interfaces :**
- Tables : `mcp_connectors` (`id`, `name` VARCHAR(60), `url` VARCHAR(500), `auth_mode` ENUM('none','key','oauth'), `auth_header` VARCHAR(60) DEFAULT 'Authorization', `secret_enc` TEXT NULL, `description` TEXT, `color` CHAR(7), `audience` ENUM('all','groups') DEFAULT 'all', `is_active` TINYINT DEFAULT 0, `send_instructions` TINYINT DEFAULT 1, `tools_json` MEDIUMTEXT NULL, `modes_json` TEXT NULL, `review_json` TEXT NULL, `instructions` TEXT NULL, `server_json` TEXT NULL, `tools_at` DATETIME NULL, `probe_ok` TINYINT NULL, `probe_error` VARCHAR(255) NULL, `probe_at` DATETIME NULL, `oauth_json` TEXT NULL (lot 2), `created_by` INT NULL SET NULL, horodatages) ; `mcp_connector_groups` (`connector_id`, `group_id`, PK des deux, CASCADE des deux côtés).
- Produit (`McpConnector`) :
  - `normalizeUrl(string $raw): ?string` (pure) ; `normalizeInput(array $post, list<int> $knownGroupIds, bool $hasStoredSecret): array{fields: array, groups: list<int>, secret: ?string, error: ?string}` (pure)
  - `all(): array`, `find(int $id): ?array`, `forUser(array $user): array` (actifs, `audience`/groupes actifs de la personne, droit `connectors.use`), `usableBy(array $row, array $user): bool`
  - `create(array $fields, array $groups, ?string $secret, int $userId): int`, `update(int $id, array $fields, array $groups, ?string $secret): void` (null = conservé), `setActive(int $id, bool $on): void`, `delete(int $id): void` (supprime aussi les jetons `mcp:<id>`)
  - `secret(array $row): string`, `tools(array $row): array`, `modes(array $row): array`, `review(array $row): array`, `groups(int $id): list<int>`, `provider(int $id): string` (`'mcp:' . $id`)
  - `saveDiscovery(int $id, array $tools, string $instructions, array $server, array $modes, array $review): void`, `saveModes(int $id, array $modes): void` (vide `review_json`), `recordProbe(int $id, bool $ok, string $error): void`

- [ ] **Étape 1 : tests qui échouent.** `McpConnectorInputTest` (pures) :
  - adresse `http://intranet.myalfred.ai/x` → erreur ; `https://intranet.myalfred.ai/myCRM/mcp` → gardée telle quelle ; `http://mybrain:8080/mcp` → acceptée (hôte interne) ; `https://u:p@h/mcp` → erreur ; fragment retiré.
  - mode `key` sans clé saisie ni clé gardée → `error` ; avec clé gardée et champ vide → `secret === null`.
  - en-tête `Host`, `Content-Type`, `Mcp-Session-Id`, `Cookie` → refusés ; `X-API-Key` → accepté.
  - groupes hors `$knownGroupIds` retirés ; `audience=groups` sans groupe → erreur.
  `McpConnectorModelTest` (base) : création/lecture/mise à jour (clé conservée), `forUser` (tout le monde, groupe actif, groupe inactif, compte sans `connectors.use`), suppression qui retire les jetons `mcp:<id>`.
- [ ] **Étape 2 :** lancer les deux tests → ÉCHEC.
- [ ] **Étape 3 :** écrire la migration et `McpConnector` ; `require` des deux côtés.
- [ ] **Étape 4 :** relancer → SUCCÈS.
- [ ] **Étape 5 :** commit `feat(mcp): connecteurs MCP personnalisés en base`.

### Task 4: service d'un connecteur

**Fichiers :**
- Créer : `src/Mcp/McpConnectorService.php`
- Test : `tests/Unit/McpConnectorServiceTest.php` (faux serveur `php -S` de la tâche 2)

**Interfaces :**
- Consomme : `McpHttpClient` (tâche 2), `McpToolPolicy` (tâche 1), `McpConnector` (tâche 3).
- Produit :
  - `__construct(array $row, ?int $userId = null, ?\Closure $transport = null)`
  - `client(): McpHttpClient` — mode `none` : `$token = null` ; `key` : en-tête du connecteur, `Bearer` si `auth_header === 'Authorization'`, sinon valeur brute ; `oauth` : lot 2 (lève `McpException` d'ici là)
  - `probe(): array{ok: bool, tools: list<array>, instructions: string, server: array, error: string}`
  - `call(string $mcpName, array $args): array` (résultat MCP brut ; lève `McpException`)
  - `static refreshTools(int $id, ?\Closure $transport = null): array` — probe + `McpToolPolicy::merge(..., $firstReview = tools_at === null)` + `saveDiscovery` + `recordProbe`
  - `static errorMessage(McpException $e): string` — messages traduits : clé refusée (401), accès refusé (403), adresse introuvable (404), redirection, serveur injoignable, réponse illisible ; jamais le corps brut

- [ ] **Étape 1 : tests qui échouent** : `testSondeRendLesOutilsEtLesInstructions`, `testCleEnvoyeeDansLEnTeteChoisi` (journal du faux serveur), `testCleRefuseeDitPourquoi` (`FAKE_MCP_KEY` différente → `ok` faux, `error` contient « clé »), `testServeurEn500` (message neutre), `testAppelRelaieLeNomMcp`.
- [ ] **Étape 2 :** lancer → ÉCHEC.
- [ ] **Étape 3 :** écrire le service.
- [ ] **Étape 4 :** relancer → SUCCÈS.
- [ ] **Étape 5 :** commit `feat(mcp): service d'un connecteur MCP (sonde, appel)`.

### Task 5: écran d'administration

**Fichiers :**
- Créer : `src/Controllers/McpConnectorController.php`, `templates/admin/connectors-mcp.php`, `templates/admin/partials/mcp-connectors-section.php`, `templates/admin/partials/mcp-test-result.php`, `public/assets/js/mcp-connector-admin.js`, `public/assets/img/mcp.svg`
- Modifier : `public/index.php` (routes), `templates/admin/connectors.php` (inclut la section), `AdminController::connectors()` (passe `McpConnector::all()`), `src/Auth/Permissions.php` (phrase `connectors.edit` : « …, l'application Slack, les connecteurs MCP personnalisés. »), `lang/en.php`, `public/assets/css/main.css` (bloc `.mcp-*`)
- Test : `tests/Unit/McpConnectorAdminTest.php`

**Interfaces :**
- Routes (littérales AVANT `{id}`) : `GET /admin/connectors/mcp/new` `create` · `POST /admin/connectors/mcp` `store` · `POST /admin/connectors/mcp/test` `test` (JSON `{ok, html}`) · `GET /admin/connectors/mcp/{id}` `edit` · `POST /admin/connectors/mcp/{id}` `update` · `POST /admin/connectors/mcp/{id}/tools` `saveTools` · `POST /admin/connectors/mcp/{id}/toggle` `toggle` (JSON) · `POST /admin/connectors/mcp/{id}/delete` `destroy`. GET = `connectors.view`, POST = `connectors.edit`.
- `test` : connecteur transitoire bâti des champs postés (+ clé gardée si champ vide et `id` posté), `McpConnectorService::probe()`, rien d'enregistré ; résultat rendu par `mcp-test-result.php` (état, serveur, nombre d'outils, liste avec leur mode par défaut, instructions repliées).
- `store`/`update` : enregistrement MANUEL (page hors auto-save, comme Slack) puis `refreshTools($id)` ; `saveTools` : `modes[<nom MCP>] ∈ read|approve|off`, vide la liste « à revoir ».
- `mcp-connector-admin.js` : aucun libellé (textes en `data-*` rendus par le serveur), bouton Tester → `fetch` → remplace `#mcpTestResult` ; confirmation de suppression lue dans `data-confirm`.
- La bascule « Proposé dans le chat » a SA route : `saveConnectors` (case absente = décochée sur `allKeys()`) n'y touche jamais.

- [ ] **Étape 1 : tests qui échouent** (contrat, lecture des fichiers) : routes présentes et `/admin/connectors/mcp/new`, `/test` déclarées avant `/admin/connectors/mcp/{id}` ; chaque méthode commence par `requirePermission('connectors.view'|'connectors.edit')` ; la clé n'apparaît jamais dans le gabarit (champ `type="password"`, `autocomplete="new-password"`, valeur vide) ; `saveConnectors` ne lit aucun connecteur MCP ; script sans texte français ; clés traduites présentes dans `lang/en.php` ; la page n'est pas dans `GABARITS_AUTOSAVE`.
- [ ] **Étape 2 :** lancer → ÉCHEC.
- [ ] **Étape 3 :** écrire contrôleur, gabarits, script, routes ; ajouter le gabarit aux listes de `I18nContractTest` si elle l'exige.
- [ ] **Étape 4 :** relancer ce test + `tests/Unit/I18nContractTest.php tests/Unit/AutosaveContractTest.php tests/Unit/AdminNavTest.php` → SUCCÈS. Vérifier au banc (`php -S` + base `myllm_test_mcp`) : ajout, Tester contre `fake_mcp.php`, modes, bascule ; thème sombre et clair, 375 px.
- [ ] **Étape 5 :** commit `feat(mcp): écran d'administration des connecteurs MCP`.

### Task 6: fournisseur d'outils

**Fichiers :**
- Créer : `src/Agent/Tools/McpConnectorTools.php`
- Test : `tests/Unit/McpConnectorToolsTest.php`

**Interfaces :**
- Consomme : tâches 1, 3, 4 ; `AgentTurn::$queueWrite`.
- Produit :
  - `McpConnectorTools::QUEUED_TOOL = 'executer_outil_mcp'`
  - `__construct(AgentTurn $turn, array $row, McpConnectorService $service)`
  - `key()` = `connector()` = `'mcp:' . $id`
  - `definitions()` : outils en mode ≠ off ; nom `exposedName` ; description « [Nom du connecteur] » + description MCP + (mode approve) « Soumis à la validation de l'utilisateur. » ; `parameters` = `schemaForModel`
  - `guidance()` : nom, description de l'administrateur (« Quand t'en servir »), instructions du serveur (`INSTRUCTIONS_MAX`, si `send_instructions`), règles : ne jamais inventer d'identifiant, relayer un `error` tel quel, n'affirmer aucune écriture en attente
  - `externalContentTools()` : tous les noms exposés
  - handlers : read → `call` → `resultForModel` ; approve → si `dryRunParam` : appel avec `true`, `isError` → `{error}` sans carte, sinon texte gardé comme simulation ; puis `queueWrite(QUEUED_TOOL, ['connector_id' => id, 'tool' => nomMcp, 'arguments' => args], ['preview' => self::actionPreview(...)])` ; `McpException` → `{error: McpConnectorService::errorMessage($e)}` ; phase SSE `mcp_call`
  - `static actionPreview(array $row, array $tool, array $args, string $simulation): array` — clés de la carte générique : `action` (« {Connecteur} — {titre ou nom de l'outil} »), `icone` `/assets/img/mcp.svg`, `impacts` (« Effectué par {Connecteur} sous la clé de l'organisation. », « Vérifiez les valeurs avant d'approuver. »), `apercu_titre` « Simulation » ou « Valeurs envoyées », `apercu` (simulation sinon arguments `clé : valeur`, ≤ 2 000 caractères)
  - `static labelFor(string $exposedName): ?array{connecteur: string, outil: string}` — table statique remplie par le constructeur (trace)

- [ ] **Étape 1 : tests qui échouent** (faux serveur) : `testOutilDesactiveNonExpose` ; `testLectureRendLeTexte` (marqué contenu de tiers via `ToolRegistry`) ; `testEcritureDeposeUneCarteAvecSimulation` (journal : premier appel `dryRun: true`, `queueWrite` appelé une fois, aperçu contenant le texte simulé) ; `testSimulationRefuseeRepartAuModele` (argument `refuse` → `error`, aucun `queueWrite`) ; `testServeurEn500RendUneErreurSansLever` ; `testPortFermeRendUneErreurSansLever` ; `testSchemasPassentGemini` (chaque `parameters` passé par `GeminiAdapter::geminiSchema(…, true)` sans perte de `required`) ; `testResultatCoupeA60000`.
- [ ] **Étape 2 :** lancer → ÉCHEC.
- [ ] **Étape 3 :** écrire le fournisseur ; `require` après `AbstractToolProvider`.
- [ ] **Étape 4 :** relancer → SUCCÈS.
- [ ] **Étape 5 :** commit `feat(mcp): outils d'un connecteur MCP dans la conversation`.

### Task 7: câblage du chat (menu « + », tour, carte, trace)

**Fichiers :**
- Modifier : `src/Controllers/ChatController.php`, `templates/chat/index.php`, `public/assets/js/chat.js`, `src/Schedule/Scheduler.php`, `public/assets/css/main.css`, `lang/en.php`, `lang/en.client.php`
- Test : `tests/Unit/McpConnectorContractTest.php`, `tests/Functional/McpConnectorChatPipelineTest.php`

**Interfaces :**
- Consomme : tâches 3, 4, 6.
- `send()` : `$_POST['mcp_access']` (liste d'entiers ≤ 20) → charge `mcp_access`.
- `runSend()` : `$mcpRows = ($supportsTools && $connectorsAllowed && !$unattended) ? array_filter(McpConnector::forUser($user), fn => in_array(id, $payload['mcp_access']))` ; mode `oauth` ignoré jusqu'au lot 2 ; un fournisseur par ligne ajouté APRÈS la boucle des connecteurs livrés ; les connecteurs MCP engagés comptent dans `$explicitToolSources`.
- `$depositConnectorWrite` : `$tool === McpConnectorTools::QUEUED_TOOL => (array)($fileRef['preview'] ?? [])`.
- `decideAction` : branche `executer_outil_mcp` — `McpConnector::find` + `usableBy($row, $user)` + `is_active` + outil encore exposé et en mode `approve` ; sinon `resolve(failed)` + message d'indisponibilité ; puis `call` SANS `dryRun` (jamais de nouvel essai), `resolve(executed)`, `driveOutcome` « ✅ {Connecteur} : {outil} effectué. » + texte du résultat (≤ 4 000 caractères) ; `isError` ou `McpException` → ⚠️.
- `Scheduler::autoExecutable()` : `false` pour `executer_outil_mcp`.
- Trace : `ACTION_LABELS['mcp_call'] = 'Appel à un connecteur'`, `ACTION_ICONS['mcp_call'] = 'automation'` ; `actionEntryForTool` / `runningActionEntry` : nom qui commence par `m\d+_` → type `mcp_call`, détail « {connecteur} · {outil} » par `McpConnectorTools::labelFor`.
- `index()`/`show()` : `$mcpConnectorRows` = `McpConnector::forUser($user)` (lot 1 : modes `none`/`key`, toujours `connected`).
- Gabarit : une ligne par connecteur dans `$connectorRows` (`key` `mcp:<id>`, `id` `plusMenuMcpRow<id>`, `toggle` `mcpAccessToggle<id>`, icône `mcp.svg` cerclée de la couleur, `hint` = description coupée à 80 caractères, `title` = description entière), input portant `data-mcp-id`.
- `chat.js` : `appendTurnOptions` ajoute `mcp_access[]` pour chaque `input[data-mcp-id]:checked` ; `connectorToggles` reçoit `mcp:<id>` pour chacun (mémoire, restauration, coupure sur modèle sans outils, puce, compte) ; phase `mcp_call` dans `STREAM_PHASE_LABELS`.

- [ ] **Étape 1 : tests qui échouent.** `McpConnectorContractTest` : câblage ci-dessus (lecture des fichiers), dont `autoExecutable` faux et `executer_outil_mcp` HORS de `NON_CONNECTOR_ACTION_TOOLS` (le droit « Connecteurs — Utiliser » s'applique). `McpConnectorChatPipelineTest` (vrai `runSend` sur `FakeLlmStream`, faux serveur MCP, comme `UserMemoryPipelineTest` pour l'outil `memoriser`) :
  - `testLectureAtteintLeModele` : le modèle appelle `m<id>_lire_prospects` → le second aller contient le texte du faux serveur ; trace `mcp_call`.
  - `testNonCocheNonExpose` : `mcp_access` vide → aucune définition `m<id>_…` envoyée.
  - `testHorsDesGroupesNonExpose`.
  - `testEcritureDeposeUneCarte` puis `decideAction(approve)` → journal du faux serveur : appel réel sans `dryRun`, message ✅ persisté.
  - `testConnecteurDesactiveAvantLeClic`, `testOutilPasseEnDesactiveAvantLeClic`, `testGroupeRetireAvantLeClic` → refus, aucun appel réel (journal du faux serveur sans `tools/call` réel).
- [ ] **Étape 2 :** lancer → ÉCHEC.
- [ ] **Étape 3 :** câbler.
- [ ] **Étape 4 :** relancer + `tests/Unit/PlusMenuLayoutTest.php tests/Unit/ActionTraceTest.php tests/Unit/ConnectorAutoModeTest.php tests/Unit/I18nContractTest.php` → SUCCÈS. Banc : menu « + » avec un connecteur, interrupteur mémorisé, carte approuvée.
- [ ] **Étape 5 :** commit `feat(mcp): connecteurs MCP dans le menu « + » et la conversation`.

### Task 8: relecture horaire et points à régler

**Fichiers :**
- Créer : `src/Mcp/McpToolsRefresh.php`
- Modifier : `src/Jobs/MaintenanceJob.php` (case `mcp_tools`), `scripts/worker.php` (bloc d'entretien, à côté de `LlmShutdownWatch::tick()`), `src/Jobs/JobQueue.php` (`maybeMaintain`), `src/Helpers/AdminAttention.php`, `lang/en.php`
- Test : `tests/Unit/McpToolsRefreshTest.php`

**Interfaces :**
- `McpToolsRefresh::due(array $rows, int $now): list<int>` (pure : actifs, `tools_at` absent ou > 3 600 s) ; `tick(?int $now = null): int` → `JobQueue::enqueueMaintenance('mcp_tools', $id, '', false)` par connecteur dû (jamais en ligne dans une requête).
- `AdminAttention::mcpSignals(array $rows, int $now): array` (pure) : `mcp_outils_a_revoir` (warn, entrée `connectors`, cible `mcp:<id>`, « N outils à revoir »), `mcp_injoignable` (alert si `probe_ok === 0`), `mcp_liste_ancienne` (warn, OAuth, `tools_at` > 7 jours).
- [ ] **Étape 1 : tests qui échouent** : `due` (actif récent / ancien / jamais relu / inactif), les trois signaux, câblage worker + `maybeMaintain` + case de maintenance (lecture de fichiers).
- [ ] **Étape 2 :** lancer → ÉCHEC. **Étape 3 :** écrire. **Étape 4 :** relancer + `tests/Unit/AdminAttentionTest.php` → SUCCÈS.
- [ ] **Étape 5 :** commit `feat(mcp): relecture horaire des outils et points à régler`.

### Task 9: documentation du lot 1 et essai réel

**Fichiers :** `docs/GUIDE-ADMIN.md`, `docs/GUIDE-UTILISATEUR.md`, `docs/user/admin/connecteurs/ajouter-un-connecteur-mcp.md` (+ tableau de la vue d'ensemble), `docs/user/fonctionnalites/connecteurs/` (page de la tâche + vue d'ensemble), `docs/NOUVEAUTES.md` (entrée `connecteurs-mcp-personnalises`, genre nouveaute, pour administrateurs), `CLAUDE.md` (section *Connecteurs MCP personnalisés* + migration dans la liste), `lang/en.php`.

- [ ] **Étape 1 :** rédiger ; `php phpunit.phar tests/Unit/NouveautesTest.php tests/Unit/HelpImagesTest.php` → SUCCÈS.
- [ ] **Étape 2 :** suite complète unitaire + fonctionnelle → SUCCÈS.
- [ ] **Étape 3 :** **avec l'accord d'Axel, adresse par adresse** : sur une instance locale, déclarer myCRM (`https://intranet.myalfred.ai/myCRM/mcp`, clé « MIA » lecture seule), Tester (`initialize` + `tools/list` : 3 outils attendus), puis, si autorisé, une question réelle (« quels sont mes prospects en attente ? ») avec un vrai modèle.
- [ ] **Étape 4 :** commit `docs(mcp): connecteurs MCP personnalisés`.

---

# Lot 2 — connexion OAuth par personne (Pennylane)

### Task 10: découverte, PKCE, enregistrement

**Fichiers :**
- Créer : `src/Mcp/McpOAuth.php`
- Modifier : `src/Connectors/McpException.php` (propriété `string $authenticate = ''`), `src/Connectors/McpHttpClient.php` (`httpError` reçoit l'en-tête `WWW-Authenticate` d'un 401/403), `tests/Support/fake_mcp.php` (mode `oauth` : 401 + `WWW-Authenticate: Bearer resource_metadata="…/.well-known/oauth-protected-resource/mcp", scope="lire"`, métadonnées RFC 9728 et RFC 8414, `/register`, `/authorize`, `/token`)
- Test : `tests/Unit/McpOAuthTest.php`

**Interfaces :**
- Pures : `resourceMetadataFrom(string $www): ?string`, `scopeFrom(string $www): ?string`, `prmCandidates(string $serverUrl): list<string>` (chemin puis racine), `asMetadataCandidates(string $issuer): list<string>` (ordre de la spec, avec et sans chemin), `canonicalResource(string $serverUrl): string` (schéma et hôte en minuscules, sans fragment ni barre finale), `pkcePair(): array{verifier: string, challenge: string}` (S256, 64 caractères), `authorizeUrl(array $oauth, string $clientId, string $redirectUri, string $state, string $challenge): string` (`response_type=code`, `code_challenge_method=S256`, `resource`, `scope` si connu).
- Réseau (transport injectable, https seulement, aucune redirection, 1 Mo, 10 s) : `__construct(?\Closure $transport = null)` ; `discover(string $serverUrl, string $www = ''): array{issuer, authorization_endpoint, token_endpoint, registration_endpoint, scopes: list<string>, resource: string}` — refus si `code_challenge_methods_supported` ne contient pas `S256` ; `register(array $oauth, string $redirectUri, string $clientName): array{client_id: string, client_secret: string}` ; `exchange(array $oauth, string $clientId, string $clientSecret, string $code, string $verifier, string $redirectUri): array{access_token, refresh_token, expires_in, scope}` (`resource` envoyé) ; `refresh(array $oauth, string $clientId, string $clientSecret, string $refreshToken): array` (même forme ; `invalid_grant` → `McpException::UNAUTHORIZED`).
- [ ] **Étape 1 : tests qui échouent** : lecture de `WWW-Authenticate` (guillemets, virgules), ordres de découverte (`https://h/tenant` → `/.well-known/oauth-authorization-server/tenant`, `/.well-known/openid-configuration/tenant`, `/tenant/.well-known/openid-configuration`), `canonicalResource('HTTPS://Mcp.Pennylane.com/mcp/')` = `https://mcp.pennylane.com/mcp`, PKCE (`challenge` = base64url(sha256(`verifier`))), refus sans S256, découverte complète + enregistrement + échange contre le faux serveur, redirection refusée.
- [ ] **Étape 2 :** ÉCHEC. **Étape 3 :** écrire. **Étape 4 :** SUCCÈS (+ `McpHttpClientCustomTest`).
- [ ] **Étape 5 :** commit `feat(mcp): découverte OAuth et PKCE pour les serveurs MCP`.

### Task 11: préparation OAuth côté administrateur

**Fichiers :** `src/Controllers/McpConnectorController.php` (route `POST /admin/connectors/mcp/{id}/oauth` `prepareOAuth`), `templates/admin/connectors-mcp.php`, `src/Mcp/McpConnector.php` (`oauth(array $row): array`, `saveOAuth(int $id, array $oauth, string $clientId, ?string $clientSecret): void` — secret chiffré dans `oauth_json`), `lang/en.php`. Test : `tests/Unit/McpConnectorAdminTest.php` (cas ajoutés), `tests/Functional/McpOAuthPrepareTest.php`.

**Interfaces :**
- Mode `oauth` du formulaire : champs facultatifs « Identifiant client » / « Secret client » (client préenregistré) ; adresse de retour à déclarer affichée : `APP_URL . '/settings/mcp/callback'`.
- `prepareOAuth` : `discover` (sonde un `initialize` sans jeton pour lire `WWW-Authenticate`) ; client préenregistré si saisi, sinon `register` ; `saveOAuth` ; message d'état (« Prêt : connectez-vous pour tester »). Aucun jeton d'administrateur ici.
- [ ] **Étapes 1-5 :** tests (préenregistré gardé, enregistrement dynamique fait une fois, refus sans S256 affiché), écrire, vérifier, commit `feat(mcp): préparation de la connexion OAuth d'un connecteur`.

### Task 12: connexion par personne

**Fichiers :**
- Créer : `src/Mcp/McpUserConnection.php`, `src/Controllers/McpConnectionController.php`, `templates/settings/partials/mcp-connector-card.php`
- Modifier : `public/index.php`, `src/Mcp/McpConnectorService.php` (mode `oauth`), `src/Controllers/UserSettingsController.php::connections()` (cartes), `templates/settings/connections.php`, `src/Controllers/ChatController.php` (lignes OAuth du menu « + » et tour), `src/Mcp/McpConnector.php` (`chatRows(array $user): array` avec `connected`), `lang/en.php`
- Test : `tests/Unit/McpUserConnectionTest.php`, `tests/Functional/McpOAuthPipelineTest.php`

**Interfaces :**
- Routes : `GET /settings/mcp/callback` (littérale, AVANT) · `GET /settings/mcp/{id}/connect` · `POST /settings/mcp/{id}/disconnect` ; droit `connectors.use` + `McpConnector::usableBy`.
- `McpUserConnection::start(array $row, int $userId, string $returnTo): string` (adresse d'autorisation ; session `mcp_oauth` = `{id, state, verifier, at, return}`, 10 min) ; `finish(array $query, int $userId): array{connector_id: int, return: string}` (vérifie `state`, `exchange`, `UserDriveToken::saveConnection($userId, $refresh, $access, $expiresIn, $scope, null, 'mcp:' . $id)` ; `return` limité à `/settings/connections` et `/admin/connectors/mcp/{id}`) ; `tokenFor(array $row, int $userId): ?\Closure` (rafraîchit à moins de 60 s, garde le jeton de rafraîchissement roulant par `updateRefreshToken`, `invalid_grant` → `markRevoked`) ; `isConnected(int $userId, int $id): bool` ; `disconnect(int $userId, int $id): void`.
- `McpConnectorService::client()` mode `oauth` : jeton de `tokenFor($row, $userId)` ; 403 `insufficient_scope` → message « reconnectez-vous pour accorder les droits demandés ».
- `McpConnectorService::refreshTools` mode `oauth` : jeton valide le plus récemment utilisé parmi `user_drive_tokens` du fournisseur `mcp:<id>`.
- Menu « + » : ligne OAuth non reliée → « Relier N services » (`/settings/connections#connector-mcp-<id>`) ; reliée → interrupteur ; révoquée → `data-reason="reconnect"`.
- Écran d'administration : « Me connecter pour tester » = `start($row, adminId, '/admin/connectors/mcp/{id}')`, puis Tester avec ce jeton.
- [ ] **Étape 1 : tests qui échouent** : `state` faux ou expiré → refus ; adresse de retour étrangère → ramenée à `/settings/connections` ; jeton rafraîchi et rafraîchissement roulant gardé ; `invalid_grant` → révoqué ; parcours complet sur le faux serveur (connexion → jeton → tour de chat qui appelle un outil avec `Authorization: Bearer <jeton>`) ; personne non reliée → outil non exposé, ligne dans « Relier » ; déconnexion → jeton supprimé.
- [ ] **Étape 2 :** ÉCHEC. **Étape 3 :** écrire. **Étape 4 :** SUCCÈS + `tests/Unit/ConnectorReconnectBadgeTest.php tests/Unit/PlusMenuLayoutTest.php`.
- [ ] **Étape 5 :** commit `feat(mcp): connexion OAuth de chaque personne à un connecteur MCP`.

### Task 13: documentation du lot 2 et essai Pennylane

- [ ] Docs : pages admin et utilisateur (connexion par personne, adresse de retour, client préenregistré), entrée enrichie dans `NOUVEAUTES.md`, section CLAUDE.md complétée.
- [ ] **Avec le compte Pennylane d'Axel** : déclarer `https://mcp.pennylane.com/mcp` en OAuth, Préparer (enregistrement dynamique attendu), se connecter, Tester (31 outils attendus, tous en lecture), désactiver les outils inutiles, poser « quelles factures clients sont en retard ? ».
- [ ] Commit `docs(mcp): connexion OAuth des connecteurs MCP`.

---

# Lot 3 — esquisse (questions ouvertes, rien de décidé)

- « Laisser MIA choisir » : charger un connecteur MCP à la demande (`ConnectorLoaderTools`) ; comment éviter d'envoyer 31 définitions d'un coup ?
- Tâches programmées (`Scheduler::ACCESS_FLAGS`) et workflows (cible d'action) : une écriture MCP peut-elle partir « sans validation » ?
- Parcours OAuth natif de l'application mobile (`NativeOauthState`).
- Client Metadata Document (CIMD) au lieu de l'enregistrement dynamique.
- Montée de portée (403 `insufficient_scope`) sans reconnexion complète.
