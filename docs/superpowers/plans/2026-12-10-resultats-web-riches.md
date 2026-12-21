# Résultats web plus riches — plan de construction

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** sous chaque réponse qui a cherché sur Internet, une pastille « N sources » qui se déplie (icônes, titres, sites, extraits), des numéros `[n]` cliquables avec bulle d'aperçu, puis (partie 2) une fiche illustrée à droite du texte pour une question sur une chose précise — sauf Gemini avec la recherche Google, qui garde un affichage simple, et qui ne cherche plus sur Google dans les tâches programmées et les workflows.

**Architecture :** les adaptateurs gardent la liste « Sources: » à la fin du texte (texte = référence, rien ne change pour workflows, exports, historique) et rendent en plus `tokens['sources']` / `tokens['search_results']` dans une forme commune (`SourceList`). `runSend` range ces données dans `messages.agent_json.web` puis un job de fond `web_meta` lit l'en-tête des pages citées (icône, extrait, image d'aperçu) avec les verrous de `WebPageReader`, met en cache, et MIA sert lui-même les icônes. L'écran (`web-sources.js`) reconnaît le bloc final, l'affiche en pastille et la complète.

**Tech Stack :** PHP 8.3 sans framework (`declare(strict_types=1)`, classes globales chargées par `config/classes.php`), MySQL 8 (`JSON_SET`), GD, JavaScript sans dépendance (marked déjà chargé), PHPUnit 11 (`php phpunit.phar`), modules JS testés sous node.

**Spec :** `docs/superpowers/specs/2026-12-10-resultats-web-riches-design.md` (validée par Axel le 2026-12-10).

## Global Constraints

- Code PHP compatible 8.3 (aucune fonction 8.4+), `declare(strict_types=1)` en tête de chaque fichier, commentaires en français.
- Toute nouvelle classe : `require` dans `config/classes.php` **et** dans la liste de `tests/bootstrap.php` (pas d'autoloader).
- Tout texte affiché passe par `t()` / `te()` / `tj()` et a sa traduction dans `lang/en.php` ; un module JS ne porte aucun libellé (textes servis par le serveur dans un `window.*`, comme `window.CHOICE_BUTTONS`). Les prompts de méthode restent en français.
- Toute ressource locale chargée avec `?v=<filemtime>` ; aucune ressource tierce (CDN, icône, image) chargée par le navigateur.
- Format exact du bloc de sources, inchangé : `"\n\nSources:\n" . "N. [titre](url)"` par ligne, ≤ 20 lignes (`LlmAdapterHelpers::sourcesMarkdown`).
- Plafonds de la spec : ≤ 20 sources, ≤ 10 pages lues par réponse, 256 Ko lus par page, budget ≤ 8 s, icônes 32 px, cache métadonnées 7 jours, images 30 jours, image d'aperçu ≤ 5 Mo réduite à 480 px (principale) / 160 px (petites), fiche : 3 à 6 faits, ≤ 3 petites images.
- Gemini avec la recherche Google **et Mistral** (décision d'Axel du 2026-12-10, conditions de Mistral art. 8) : rien dans le texte, rien dans `agent_json`, aucune lecture de page, aucune fiche ; sources (+ bloc Google pour Gemini) seulement pendant la réponse. Seul Gemini perd sa recherche dans les tâches et workflows ; Mistral la garde.
- Tests : `php phpunit.phar tests/Unit/<Fichier>.php` ; fonctionnels sur la base de test partagée : `TEST_DB_PORT=3399 TEST_DB_NAME=myllm_test_webriche php phpunit.phar tests/Functional/<Fichier>.php` (base dédiée, jamais une autre). Les tests JS appellent node (sautés sans node, comme `ChoiceButtonsTest`).
- Chaque évolution visible met à jour dans le même commit les guides `docs/` concernés, `docs/NOUVEAUTES.md` et `docs/user/` (règles 1 à 3 de CLAUDE.md) — regroupé ici dans les tâches 13 et 18.
- Commits : `feat(web): …` / `fix(web): …`, message terminé par `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Écarts assumés par rapport à la spec (constatés dans le code)

- **Pas de `ParallelHttp` pour lire les pages** : son `request()` suit les redirections sans revalidation et sans épinglage DNS (non sûr), et `WebPageReader` utilise un `curl_exec` bloquant. Les pages sont lues l'une après l'autre dans le job de fond, délai par page 3 s, budget global 8 s ; une source non lue garde le titre du fournisseur et l'initiale. Le job tourne hors du couloir de la conversation : personne n'attend.
- **Adresse de lecture** : `GET /chat/message/{id}/web` (forme des routes existantes `/chat/message/{id}/…`), et non `/chat/{id}/message/{msg}/web`.
- **Pages lues par `lire_page_web`** : elles rejoignent `agent_json.web.sources` (après celles du fournisseur, numérotation inchangée) mais pas le bloc texte — l'écran prend `agent_json.web.sources` quand il existe, le bloc texte sinon.
- **Visionneuse de sources de Sonar Pro** (`#sourcesViewer`, ouverture automatique et interception du clic sur `[n]`) : retirée, remplacée par la pastille et la bulle ; un clic sur `[n]` ouvre la page (règle d'OpenAI).
- **Pas d'évènement `web` séparé** : les sources partent dans la charge `done` (clé `web`), déjà rejouable et re-servie à une attache tardive ; même effet pour l'écran.
- **Icône disparue du cache** : l'écran retombe sur l'initiale par l'évènement `error` de l'image (aucune nouvelle requête au serveur).
- **Mistral traité comme Gemini** (décision d'Axel après la tâche 1) : jeton commun `web_live` pour les deux, `WebSearchPolicy::liveOnly`.
- **Pages trouvées non citées d'OpenAI** (`include: web_search_call.action.sources`) : seulement en partie 2 (elles ne servent qu'à la fiche).

## Review Focus

1. **Une liste « Sources: » au milieu de la réponse** (écrite par le modèle, suivie d'autre texte) doit rester du texte normal, jamais avalée par la pastille — test `testUneListeSourcesAuMilieuResteDuTexte` (tâche 12).
2. **Bloc de sources suivi d'une note** (`*[Réponse interrompue…]*` ajoutée après le bloc) : pas de pastille, la liste reste visible telle quelle — rien ne disparaît — test `testUnBlocSuiviDUneNoteResteVisible` (tâche 12).
3. **Site lent, en panne, en 404 ou qui sert un PDF** : le job finit dans son budget, la source garde le titre du fournisseur et l'initiale, l'échec est mis en cache un jour (pas de nouvel essai à chaque message) — tests `testUnSiteEnPanneGardeLeTitreDuFournisseur`, `testUnPdfNestPasLuCommeUnePage` (tâche 10).
4. **Page hostile** : titre ou extrait contenant du HTML, icône ou `og:image` vers une adresse interne (`http://169.254.169.254/`, `http://localhost/`) — rien n'est téléchargé hors des verrous, tout texte est échappé à l'écran — tests `testUneIconeInterneNestJamaisTelechargee` (tâche 10) et `testLesTextesDesPagesSontEchappes` (tâche 12).
5. **Ancien message** (bloc « Sources: » sans `agent_json.web`) : pastille avec titres et initiales, aucune requête au serveur — tests `testUnAncienMessageDonneUnePastilleSansRequete` (tâche 12) et `testLoadJsonRendWebNulPourUnAncienMessage` (tâche 9).

---

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Web/SourceList.php` (nouveau) | forme commune d'une source, fusion, site, données de l'écran (pur) |
| `src/Web/WebSearchPolicy.php` (nouveau) | règles Gemini : recherche Google permise, affichage enrichi (pur) |
| `src/Web/PageMeta.php` (nouveau) | lecture de l'en-tête d'une page, icône, image d'aperçu, cache disque |
| `src/Web/RichResults.php` (nouveau, partie 2) | consigne de la fiche, lecture du bloc ```fiche, correspondance avec les pages |
| `src/Jobs/WebMetaJob.php` (nouveau) | job de fond `web_meta` |
| `src/Controllers/WebResultsController.php` (nouveau) | `GET /chat/message/{id}/web`, `GET /web/img/{name}` |
| `src/LLM/{Anthropic,OpenAI,Mistral,Perplexity,DeepSeek,Gemini}Adapter.php` | sources dans les jetons, bloc final commun |
| `src/Helpers/WebPageReader.php` | `download()` : plafond d'octets et délai réglables |
| `src/Helpers/ImageBytes.php` | `pngSquare()` (icône 32 px avec transparence) |
| `src/Models/Message.php` | `setWeb()`, `webOf()` |
| `src/Controllers/ChatController.php` | règle Gemini, persistance, job, fiche |
| `src/Connectors/ConnectorRegistry.php`, `templates/admin/connectors.php`, `AdminController::saveConnectors` | interrupteur « Lire les pages citées » |
| `src/Jobs/JobQueue.php`, `scripts/worker.php` | type `web_meta`, purge du cache |
| `public/assets/js/web-sources.js` + `public/assets/css/web-sources.css` (nouveaux) | pastille, bulle, bloc Google, export |
| `public/assets/js/web-fiche.js` + `public/assets/css/web-fiche.css` (nouveaux, partie 2) | rendu de la fiche |
| `public/assets/js/chat.js`, `templates/chat/index.php`, `templates/partials/message.php` | branchements, retrait de `#sourcesViewer` |
| `templates/settings/schedule-form.php`, `public/assets/js/schedules.js`, `src/Workflow/WorkflowSpec.php` | « Avec Gemini, pas de recherche Internet » |

---

# Partie 1 — les sources en pastille

### Task 1 : relire les conditions de Mistral, Perplexity et DeepSeek

**Files :** Modify : `docs/superpowers/specs/2026-12-10-resultats-web-riches-design.md` (point 5 de la contrainte Google), `CLAUDE.md` (section *Recherche web*).

- [ ] **Step 1 :** lire en verbatim (curl, pas de résumé par outil) les pages d'affichage des résultats web : Mistral (connecteur `web_search`, docs.mistral.ai, conditions d'usage de l'API), Perplexity (docs.perplexity.ai : `search_results`, conditions de l'API), DeepSeek (api-docs.deepseek.com, guide « Web Tools »). Chercher : obligation d'afficher les citations, de les rendre cliquables, interdiction de mise en cache ou de lecture des pages citées.
- [ ] **Step 2 :** écrire les citations exactes (ou « aucune clause trouvée », avec l'adresse relue et la date) au point 5 de la spec. Si une clause contredit le plan (ex. interdiction de lire les pages citées), **s'arrêter et prévenir Axel** avant la tâche 2.
- [ ] **Step 3 :** commit `chore(spec): conditions d'affichage Mistral, Perplexity, DeepSeek relues`.

### Task 2 : forme commune d'une source et règles Gemini

**Files :**
- Create : `src/Web/SourceList.php`, `src/Web/WebSearchPolicy.php`
- Modify : `config/classes.php`, `tests/bootstrap.php`
- Test : `tests/Unit/SourceListTest.php`

**Interfaces :**
- Produces :
  - `SourceList::MAX = 20`, `SourceList::SNIPPET_MAX = 300`
  - `SourceList::normalize(array $raw): array` — entrée : liste d'éléments `['url'=>…, 'title'=>?, 'snippet'=>?]` ; sortie : `list<array{url:string,title:string,snippet:string,site:string}>`, http(s) seulement, doublons retirés par adresse (le premier gardé, un titre ou un extrait vide complété par un doublon), titre égal à l'adresse → `''`, extrait aux blancs repliés coupé à un mot sous `SNIPPET_MAX`, ≤ `MAX`.
  - `SourceList::siteOf(string $url): string` — hôte en minuscules sans `www.`, `''` si illisible.
  - `SourceList::fromTokens(array $tokens, array $pagesRead): ?array` → `['sources'=>list, 'found'=>list]` : `sources` = `normalize($tokens['sources'] ?? [])` suivi des pages lues (`[['url'=>…,'title'=>…]]`), `found` = `normalize($tokens['search_results'] ?? [])` privé des adresses de `sources` ; `null` si les deux sont vides.
  - `SourceList::clientConfig(): array` — libellés traduits pour `window.WEB_SOURCES` : `one` (« 1 source »), `many` (« {n} sources »), `open` (« Ouvrir la page »), `toggle` (« Afficher les sources »), `google` (« Suggestions de recherche Google »).
  - `WebSearchPolicy::googleSearchAllowed(string $provider, bool $unattended): bool` — faux seulement pour `gemini` sans personne.
  - `WebSearchPolicy::LIVE_ONLY = ['gemini', 'mistral']`, `WebSearchPolicy::liveOnly(string $provider): bool` — sources affichées pendant la réponse seulement, jamais enregistrées.
  - `WebSearchPolicy::enriched(string $provider): bool` — `!liveOnly($provider)`.
  - `WebSearchPolicy::unattendedNote(): string` — note de prompt (français) : « Pas de recherche Internet dans cette exécution (Gemini, tâche programmée ou workflow) : dis-le si la demande en a besoin, ne réponds jamais comme si tu avais vérifié en ligne. »

- [ ] **Step 1 : écrire les tests** dans `tests/Unit/SourceListTest.php` :
  - `testNormalizeGardeHttpEtRetireLesDoublons` : `normalize([['url'=>'https://www.exemple.fr/a','title'=>'A'], ['url'=>'https://www.exemple.fr/a','title'=>'','snippet'=>'texte'], ['url'=>'javascript:alert(1)'], ['url'=>'ftp://x']])` → une seule entrée `['url'=>'https://www.exemple.fr/a','title'=>'A','snippet'=>'texte','site'=>'exemple.fr']`.
  - `testUnTitreEgalALAdresseDevientVide`, `testLExtraitEstReplieEtCoupe` (500 caractères → ≤ 300, finit sur un mot entier), `testPasPlusDeVingtSources`.
  - `testFromTokensAjouteLesPagesLuesEtRetireLesTrouveesDejaCitees` : `fromTokens(['sources'=>[['url'=>'https://a.fr']], 'search_results'=>[['url'=>'https://a.fr'],['url'=>'https://b.fr']]], [['url'=>'https://c.fr','title'=>'C']])` → sources `a.fr`, `c.fr` (dans cet ordre), found `b.fr` seul ; `fromTokens([], [])` → `null`.
  - `testGeminiNeChercheQuAvecQuelquUnDevantLEcran` : `googleSearchAllowed('gemini', true)` faux, `('gemini', false)` vrai, `('openai', true)` vrai ; `enriched('gemini')` et `enriched('mistral')` faux, `enriched('anthropic')` vrai ; `liveOnly('mistral')` vrai ; `googleSearchAllowed('mistral', true)` vrai (Mistral garde sa recherche sans personne).
  - `testLesLibellesSontTraduits` : en locale `en`, `clientConfig()['many']` vaut « {n} sources » traduit (clé présente dans `lang/en.php`).
- [ ] **Step 2 :** `php phpunit.phar tests/Unit/SourceListTest.php` → FAIL (classe absente).
- [ ] **Step 3 :** écrire les deux classes, les `require`, les clés de `lang/en.php`.
- [ ] **Step 4 :** relancer → PASS.
- [ ] **Step 5 :** commit `feat(web): forme commune des sources et règles Gemini`.

### Task 3 : Anthropic — sources citées, pages trouvées, numéros dans le texte

**Files :** Modify : `src/LLM/AnthropicAdapter.php` (chemin simple `streamWithPayload` ~:789-1040, tour d'outils `streamToolRound` ~:1793-2000, `emitCitationLinks` :1183, jetons :456 et :1538). Test : `tests/Unit/AnthropicWebSourcesTest.php`.

**Interfaces :**
- Consumes : `SourceList::normalize`, `LlmAdapterHelpers::sourcesMarkdown`.
- Produces :
  - `AnthropicAdapter::citationMarkers(array $blockCitations, array &$cited): string` (statique, pure) — pour chaque adresse DISTINCTE citée par le bloc, dans l'ordre : l'inscrit dans `$cited` si nouvelle (`{url,title,snippet}` avec `snippet` = `cited_text`), rend ` [n](url)` où `n` = rang dans `$cited` ; dans l'adresse, `(` `)` et espace deviennent `%28` `%29` `%20`.
  - jetons : `sources` = citées (à défaut, trouvées), `search_results` = trouvées (`web_search_result` des `web_search_tool_result`).

- [ ] **Step 1 : tests** (`tests/Unit/AnthropicWebSourcesTest.php`, flux rejoués comme `ProviderUsageTest::jouerAnthropic` pour le chemin simple et `AnthropicToolLoopDouble::openRoundStream` pour la boucle) :
  - `testCitationMarkersNumeroteDansLOrdreDePremiereCitation` : deux blocs citant `https://a.fr` puis `https://b.fr` et `https://a.fr` → `" [1](https://a.fr)"`, puis `" [2](https://b.fr) [1](https://a.fr)"` ; `$cited` = a, b.
  - `testUneAdresseAvecParenthesesResteUnLien` : `https://fr.wikipedia.org/wiki/Paris_(France)` → `[1](https://fr.wikipedia.org/wiki/Paris_%28France%29)`.
  - `testLeBlocSourcesNeListeQueLesPagesCitees` : flux avec 3 `web_search_result` et un bloc de texte citant l'un d'eux → texte émis contient `[1](url citée)` après le bloc et finit par `sourcesMarkdown` d'une seule ligne ; `jetons['sources']` = la page citée avec `snippet` ; `jetons['search_results']` = les 3.
  - `testSansCitationLeBlocListeLesPagesTrouvees` : aucun `citations_delta` → bloc = les 3 trouvées (comportement d'avant).
  - `testLaBoucleDOutilsNumeroteEtDedoublonneEntreTours` : deux tours citant la même adresse → un seul `[1]`, bloc d'une ligne ; le fil rejoué (`replayBlocks`) ne contient aucun `[1](`.
  - `testUnRefusNeLaissePasDeSources` (comportement existant gardé : liste vidée au refus).
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** dans les deux chemins, suivre le bloc de texte en cours (début `content_block_start` type `text`, `citations_delta` → `delta.citation`, fin `content_block_stop`) ; à la fin d'un bloc qui porte des citations, émettre `citationMarkers(...)` **par `emitText()`** (garde le suivi des sauts de paragraphe) ; `collectCitationSourcesFromNode` ne remplit plus que les pages trouvées ; `emitCitationLinks` émet `sourcesMarkdown($cited ?: $found)` ; poser `sources` / `search_results` dans les jetons (`finalizeTokens` ou juste après).
- [ ] **Step 4 :** lancer ce test, puis `tests/Unit/AnthropicToolLoopTest.php`, `tests/Unit/ProviderUsageTest.php`, `tests/Unit/DeepSeekWebSearchTest.php` → PASS.
- [ ] **Step 5 :** commit `feat(web): Claude numérote ses citations et rend ses sources`.

### Task 4 : OpenAI — annotations `url_citation`

**Files :** Modify : `src/LLM/OpenAIAdapter.php` (Responses simple ~:400-514, tour d'outils Responses ~:1090-1160 et fin de boucle ~:993, Chat Completions simple ~:199-251). Test : `tests/Unit/OpenAiWebSourcesTest.php`.

**Interfaces :**
- Produces : `OpenAIAdapter::annotationSources(array $node): array` (statique, pure) — accepte un élément de sortie `message` de la Responses API (`content[].annotations[]` de type `url_citation` : `url`, `title`) ET un `delta.annotations[]` de Chat Completions (`{type:'url_citation', url_citation:{url,title}}`) ; rend `list<{url,title}>`.
- Jetons : `sources` (ordre d'apparition).

- [ ] **Step 1 : tests** (flux rejoués par redirection de l'adresse `openai.responses` / `openai.chat_completions` vers un fichier, comme `LlmStopReasonTest`) :
  - `testLesAnnotationsDeLaReponseDeviennentLeBlocSources` : `response.output_text.delta` puis `response.output_item.done` d'un `message` avec deux `url_citation` → le texte émis finit par `"\n\nSources:\n1. [T1](https://a.fr)\n2. [T2](https://b.fr)\n"`, les liens écrits par le modèle dans son texte restent tels quels, `jetons['sources']` = a, b.
  - `testLaBoucleDOutilsRendSesSourcesUneFois` (deux tours, même adresse → une ligne).
  - `testChatCompletionsLitDeltaAnnotations` (modèle de recherche Chat Completions).
  - `testSansTexteAucunBloc` (erreur avant tout texte → aucun « Sources: »).
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** lire les annotations aux trois endroits, émettre `sourcesMarkdown` une fois, après le dernier texte et seulement si du texte est parti et rien n'a été refusé (même garde que DeepSeek :305).
- [ ] **Step 4 :** lancer ce test + `LlmStopReasonTest`, `OpenAiCacheWriteTest`, `PromptCacheTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): OpenAI rend les sources qu'il cite`.

### Task 5 : Mistral (en direct seulement), Perplexity, DeepSeek — jetons et bloc commun

**Files :** Modify : `src/LLM/MistralAdapter.php` (`extractConversationTextPart` :752, `formatReferenceLink` :784, fin de `streamViaConversations` :305-330), `src/LLM/PerplexityAdapter.php` (:139-168, `extractTopLevelSearchResultUrls` :241), `src/LLM/DeepSeekAdapter.php` (:305-330). Test : `tests/Unit/ProviderWebSourcesTest.php`.

**Interfaces :**
- Produces :
  - `MistralAdapter::referenceSource(array $part): ?array` (pure) → `{url,title}` d'un `tool_reference` (titre de repli : `source_name`, sinon domaine) ou `null`. **Mistral n'écrit plus aucun lien dans le texte** (`formatReferenceLink` n'est plus appelé par le texte ; à retirer s'il ne sert plus) **et aucun bloc « Sources: »** ; ses sources partent dans le jeton commun `web_live` = `{sources: list<{url,title}>, google: ''}` (même clé que Gemini, tâche 6).
  - `PerplexityAdapter::searchResultSources(array $json): array` (pure) → `list<{url,title,snippet}>` depuis `search_results[]` (`url`, `title`, `snippet` lus s'ils existent).
  - Jetons `sources` chez Perplexity et DeepSeek ; `web_live` chez Mistral.

- [ ] **Step 1 : tests** (flux rejoués : `mistral.conversations`, `perplexity.chat_completions`, `deepseek.chat_completions`) :
  - `testMistralNeGardeAucunLienDansLeTexte` : deux `tool_reference` → le texte émis ne contient ni `](`, ni « Sources: », ni le mot `tool_reference` ; `jetons['web_live']['sources']` = les 2 sources dans l'ordre, `jetons['web_live']['google']` = `''` ; aucune clé `sources`.
  - `testPerplexityDonneSesTitresAuBloc` : `citations` = [a, b], `search_results` = [{url:b,title:'B',snippet:'sb'}, {url:a,title:'A'}] → les définitions `[1]: a` restent, puis bloc `1. [A](a)` / `2. [B](b)` (ordre des citations), `jetons['sources'][1]['snippet']` = 'sb'.
  - `testPerplexitySansCitationsPrendLesResultats`.
  - `testDeepSeekRendSesSourcesDansLesJetons` (bloc inchangé, jetons ajoutés).
  - `testAucunBlocApresUneErreur` pour Perplexity (aujourd'hui le bloc part même après une erreur — on aligne sur DeepSeek).
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter.
- [ ] **Step 4 :** lancer + `GlmKimiPerplexityTest`, `DeepSeekWebSearchTest`, `LlmStopReasonTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): Perplexity et DeepSeek rendent leurs sources, Mistral seulement en direct`.

### Task 6 : Gemini — sources et suggestions Google, jamais dans le texte

**Files :** Modify : `src/LLM/GeminiAdapter.php` (`stream` :182-216, `geminiToolRound` :537, fin de boucle :348-351). Test : `tests/Unit/GeminiGroundingTest.php`.

**Interfaces :**
- Produces : `GeminiAdapter::groundingFrom(array $candidate): array` (pure) → `{sources: list<{url,title}>, google: string}` depuis `groundingMetadata.groundingChunks[].web.{uri,title}` et `groundingMetadata.searchEntryPoint.renderedContent` (chaîne gardée telle quelle, `''` au-delà de 20 000 caractères). Jetons : `web_live` (clé commune avec Mistral, tâche 5) = fusion sur tout le flux (sources dédoublonnées par adresse, dernier `renderedContent` non vide), absent s'il n'y a rien.

- [ ] **Step 1 : tests** (fichier `gemini.base` comme `GeminiModelsTest::testLeFluxEstLuDeBoutEnBout`) :
  - `testLesSourcesDeGoogleSontDansLesJetonsPasDansLeTexte` : flux avec `groundingChunks` et `searchEntryPoint` → texte émis identique au texte du modèle (aucun « Sources: », aucun `[n]`), `jetons['web_live']['sources']` = 2 entrées avec l'adresse de redirection telle quelle, `jetons['web_live']['google']` = le HTML exact.
  - `testLaBoucleDOutilsFusionneLesSourcesDesTours`.
  - `testSansRechercheAucuneCleGrounding`.
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter.
- [ ] **Step 4 :** lancer + `GeminiModelsTest`, `ProviderToolLoopTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): Gemini rend ses sources Google sans toucher au texte`.

### Task 7 : Gemini ne cherche pas sur Google sans personne devant l'écran

**Files :** Modify : `src/Controllers/ChatController.php` (`runSend` après :929-930 ; `retryStreamWithFallback` :12440 et :12496). Test : `tests/Functional/GeminiUnattendedSearchTest.php`.

**Interfaces :**
- Consumes : `WebSearchPolicy::googleSearchAllowed`, `WebSearchPolicy::unattendedNote`.
- Produces : `retryStreamWithFallback(..., array $loopOptions = [], bool $unattended = false): array` (dernier paramètre ajouté).

- [ ] **Step 1 : tests** (VRAI `runSend` sur `FakeLlmStream::route('gemini')` — si le faux point d'accès ne sert pas Gemini, rediriger `gemini.base` comme en tâche 6 ; lire la requête capturée) :
  - `testUneTacheProgrammeeSurGeminiNEnvoiePasGoogleSearch` : charge avec `scheduled` + `web_access=1`, modèle `gemini::gemini-3-flash-preview` → la requête n'a pas d'outil `googleSearch`, le prompt système contient `WebSearchPolicy::unattendedNote()`, une ligne `[connecteurs]` est journalisée.
  - `testUneEtapeDeWorkflowSurGeminiNonPlus` (charge `workflow`).
  - `testLeChatSurGeminiGardeGoogleSearch` (sans `scheduled` ni `workflow`).
  - `testUneTacheSurClaudeGardeSaRecherche`.
  - `testLeSecoursGeminiDUneTacheNeCherchePas` : modèle principal en panne avant le premier mot, secours Gemini → la requête du secours n'a pas `googleSearch`.
- [ ] **Step 2 :** `TEST_DB_PORT=3399 TEST_DB_NAME=myllm_test_webriche php phpunit.phar tests/Functional/GeminiUnattendedSearchTest.php` → FAIL.
- [ ] **Step 3 :** dans `runSend`, si `$nativeWebSearch` et `!WebSearchPolicy::googleSearchAllowed($webProvider ?: $llmProvider, $unattended)` : `$nativeWebSearch = false`, note ajoutée au prompt système, journal ; passer `$unattended` à `retryStreamWithFallback`, qui applique la même règle au modèle de secours.
- [ ] **Step 4 :** relancer + `tests/Functional/SchedulerPipelineTest.php`, `tests/Functional/WorkflowEnginePipelineTest.php` → PASS.
- [ ] **Step 5 :** commit `fix(web): Gemini ne cherche plus sur Google dans les tâches et workflows`.

### Task 8 : les écrans le disent (tâche programmée, workflow) et les guides

**Files :** Modify : `templates/settings/schedule-form.php` (tuile `web` :350-375), `public/assets/js/schedules.js` (modèle effectif : :212, :243, :412, :484-486), `src/Workflow/WorkflowSpec.php` (`issues`, à côté de l'avertissement :2595-2601), `docs/GUIDE-UTILISATEUR.md`, `docs/GUIDE-CREATEUR.md`, `docs/user/fonctionnalites/` (pages des tâches programmées et des workflows), `lang/en.php`. Test : `tests/Unit/GeminiUnattendedScreensTest.php`.

**Interfaces :** Consumes : `LLMFactory::provider()`, `WorkflowSpec::effectiveLlm(array $node, array $ctx): string`.

- [ ] **Step 1 : tests** :
  - `testUneEtapeGeminiQuiCherchePorteUnAvertissement` : `WorkflowSpec::issues` sur une étape `sources:['web']`, `llm` = `gemini::…` → un point `level` = `warn`, `target` = `llm`, texte « Avec Gemini, cette étape ne cherche pas sur Internet : choisissez un autre modèle pour qu'elle le fasse. » ; aucun point avec un modèle Claude ; aucun sans la source `web`.
  - `testLeFormulaireDeTachePorteLaLigneGemini` : le gabarit contient l'élément `#schedWebGeminiNote` (masqué par défaut, texte traduit « Avec Gemini, la tâche ne cherche pas sur Internet : choisissez un autre modèle pour qu'elle le fasse. »), et `schedules.js` déclare `syncWebGeminiNote()` (montre l'élément quand le modèle effectif — même calcul que le schéma : assistant sinon liste sinon `default_llm` — commence par `gemini::` et que la source `web` est cochée), appelée aux changements d'assistant, de modèle et de sources (lecture du code).
  - `testLesGuidesLeDisent` : la phrase « Avec Gemini, les tâches programmées et les workflows ne cherchent pas sur Internet. » dans les deux guides et dans les pages `docs/user` concernées.
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter (texte au singulier de l'étape dans `issues`, ligne masquée/affichée dans le formulaire, phrase dans les guides).
- [ ] **Step 4 :** lancer + `WorkflowSpecTest`, `ScheduledTaskFormUxTest`, `I18nContractTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): les écrans préviennent que Gemini ne cherche pas en tâche ni en workflow`.

### Task 9 : ranger les sources de la réponse

**Files :** Modify : `src/Models/Message.php`, `src/Controllers/ChatController.php` (`runSend` : remise à zéro du tour, rappel `onDone` :966, persistance :2170-2208, charge `done` :2358-2397 ; `loadJson` :13098-13130), `templates/partials/message.php` (`.msg-content` :284-289). Test : `tests/Functional/WebSourcesPersistenceTest.php`.

**Interfaces :**
- Consumes : `SourceList::fromTokens`, `SourceList::normalize`, `WebSearchPolicy::enriched`.
- Produces :
  - `Message::setWeb(int $messageId, array $web): void` — `JSON_SET(…, '$.web', CAST(? AS JSON))`, patron de `setSuggestion` (:212) ; ne touche pas au reste de l'état agent.
  - `Message::webOf(array $row): ?array` — `agentOf($row)['web']` si c'est un tableau portant une liste `sources`, sinon `null`.
  - `agent_json.web` = `{sources: list, found: list, pending: bool}` (`pending` vrai si un job `web_meta` est enfilé — tâche 11).
  - charge `done` : clé `web` = `agent_json.web` ; pour un fournisseur `liveOnly` (jetons `web_live`) : `{live: true, sources: list, google: string}` (rien de persisté).
  - `loadJson` : clé `web` par message ; `message.php` : attribut `data-web` (JSON échappé) sur `.msg-content` quand `webOf` n'est pas nul.
  - propriété `private array $turnWebPages` remplie par `onDone` pour `lire_page_web` réussi (`['url'=>$result['url'], 'title'=>$result['titre']]`), remise à zéro avec `actionTrace`.

- [ ] **Step 1 : tests** (VRAI `runSend` sur `FakeLlmStream`, l'adaptateur faux rendant des jetons `sources`) :
  - `testLesSourcesSontRangeesDansLEtatAgent` : après le tour, `Message::webOf` = sources normalisées, `pending` faux tant que la tâche 11 n'existe pas ; la charge `done` porte `web`.
  - `testSetWebNEffacePasLePlanNiLaSuggestion` (`setPlan` + `setSuggestion` puis `setWeb` → tout reste).
  - `testUnePageLueParLOutilRejointLesSources`.
  - `testGeminiNeRangeRienEtEnvoieLeBlocGoogleEnDirect` : jetons `web_live` → `webOf` nul, `done.web.live` vrai, `done.web.google` = le HTML.
  - `testMistralNeRangeRienEtEnvoieSesSourcesEnDirect` : jetons `web_live` (google vide) → `webOf` nul, `done.web.live` vrai, `done.web.sources` = 2, aucune clé `google` non vide ; le texte persisté ne contient aucun lien de Mistral.
  - `testLoadJsonRendWebNulPourUnAncienMessage` (Review Focus 5) et `testLoadJsonRendWebQuandIlExiste`.
  - `testLaPageRenduePorteDataWeb` (rendu de `message.php` : attribut présent, JSON décodable, `<script>` d'un titre échappé).
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter ; `web` passe dans l'appel `Message::setAgent` (:2208) — `setAgent` remplace tout l'état, donc la clé doit être DANS ce tableau, pas posée avant.
- [ ] **Step 4 :** relancer + `MessageAgentTest`, `RegenerateFullTurnPipelineTest`, `ConversationEconomiesPipelineTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): les sources de chaque réponse sont gardées avec elle`.

### Task 10 : lire l'en-tête des pages citées, icônes en cache

**Files :**
- Create : `src/Web/PageMeta.php`
- Modify : `src/Helpers/WebPageReader.php` (`download` :191, `fetch` :211, `curlFetch` :483-531), `src/Helpers/ImageBytes.php`, `config/classes.php`, `tests/bootstrap.php`, `scripts/worker.php` (:142-164), `src/Jobs/JobQueue.php` (`maybeMaintain` :1020-1050)
- Test : `tests/Unit/PageMetaTest.php`

**Interfaces :**
- Produces :
  - `WebPageReader::download(string $url, string $accept = '*/*', ?int $maxBytes = null, ?int $timeout = null): array` — `null` = constantes actuelles ; le plafond s'applique aussi au corps rendu par un transport injecté (coupé, `truncated` vrai).
  - `ImageBytes::pngSquare(string $bytes, int $side): ?string` — décode (garde `decodable`), loge l'image dans un carré `side`×`side` sur fond transparent, rend un PNG ; `null` si illisible.
  - `PageMeta` : constantes `HEAD_BYTES = 262144`, `ICON_BYTES = 102400`, `PAGE_TIMEOUT = 3`, `BUDGET_SEC = 8.0`, `MAX_PAGES = 10`, `META_TTL = 604800`, `FAIL_TTL = 86400`, `IMG_TTL = 2592000`, `ICON_SIDE = 32`, `CACHE_META = '/storage/cache/web-meta'`, `CACHE_IMG = '/storage/cache/web-img'`.
  - `PageMeta::parse(string $html, string $pageUrl): array{title:string, site:string, description:string, icons:list<string>, image:string}` (pure) — titre `og:title` sinon `<title>` ; site `og:site_name` ; description `og:description` sinon `meta name=description` ; textes décodés (entités, jeu de caractères déclaré), blancs repliés, ≤ 300 caractères ; `icons` = adresses absolues http(s) dans cet ordre : `apple-touch-icon`, `icon` en PNG (extension ou `type`), autres `icon` hors SVG, puis `<origine>/favicon.ico` ; `image` = `og:image` sinon `twitter:image`, absolue http(s), sinon `''`.
  - `PageMeta::icoToPng(string $bytes): ?string` (pure) — plus grande entrée PNG d'un fichier ICO, sinon `null`.
  - `new PageMeta(?WebPageReader $reader = null, ?string $root = null, ?\Closure $now = null)`.
  - `PageMeta::lookup(array $urls, ?callable $tick = null): array` → `array<string url, array{title,site,description,icon:string,image:string}>` ; `icon` = nom de fichier servi (`<sha1>-32.png`) ou `''` ; cache par adresse (`<sha1(url)>.json`) ; un échec est gardé `FAIL_TTL` ; pages lues une à une (`download($url, 'text/html', HEAD_BYTES, PAGE_TIMEOUT)`), arrêt au budget ; seuls `text/html` et `application/xhtml+xml` sont lus ; `$tick` appelé entre deux pages (battement du job).
  - `PageMeta::imageName(string $url, int $side, string $ext): string` → `sha1($url) . "-$side.$ext"`.
  - `PageMeta::imagePath(string $name, ?string $root = null): ?string` — nom validé par `/^[a-f0-9]{40}-(32|160|480)\.(png|jpg)$/`, chemin si le fichier existe.
  - `PageMeta::purgeExpired(?int $now = null, ?string $root = null): int` — au plus une fois par jour (fichier repère `.purged`), retire métadonnées > `META_TTL` et images > `IMG_TTL`.

- [ ] **Step 1 : tests** (`WebPageReader` avec transport et DNS injectés comme `AgentReadingToolsTest::reader`, dossier racine temporaire) :
  - `testParseLitOgEtRepliSurTitle`, `testParseOrdonneLesIcones` (apple-touch > png > autre > /favicon.ico, SVG écarté, adresses relatives résolues), `testParseDecodeLeLatin1`.
  - `testLookupMetEnCacheEtNeRelitPas` (second appel : aucun appel au transport).
  - `testUnSiteEnPanneGardeLeTitreDuFournisseur` (Review Focus 3) : transport qui lève → entrée avec champs vides, échec en cache, pas de nouvel appel avant `FAIL_TTL`.
  - `testUnPdfNestPasLuCommeUnePage` (Review Focus 3).
  - `testLeBudgetArreteLaLecture` (horloge injectée qui avance de 3 s par page → ≤ 3 pages lues).
  - `testUneIconeInterneNestJamaisTelechargee` (Review Focus 4) : `<link rel="icon" href="http://169.254.169.254/x.png">` et DNS d'un hôte vers `127.0.0.1` → aucun appel au transport pour ces adresses, `icon` = `''`.
  - `testLIconeEstReduiteA32PixelsEnPng` (PNG 64×48 → fichier `-32.png` de 32×32), `testUnIcoAvecPngEstLu`, `testUnIcoBitmapEstIgnore`.
  - `testDownloadRespecteLePlafondDOctets` (corps de 300 Ko, plafond 256 Ko → 262144 octets, `truncated`).
  - `testImagePathRefuseUnNomInvente` (`../x.png`, `abc-32.png`).
  - `testLaPurgeNeTourneQuUneFoisParJour` ; worker et `maybeMaintain` appellent `PageMeta::purgeExpired()` (lecture du code, comme `NativeDeckTest`).
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter (écriture atomique `tempnam` + `rename`, dossiers 0775, comme `SpeechSynthesizer::synthesizeCached`).
- [ ] **Step 4 :** relancer + `AgentReadingToolsTest`, `AvatarProfileTest`, `PrintImageBoundTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): lecture prudente de l'en-tête des pages citées`.

### Task 11 : job de fond, lecture par l'écran, interrupteur d'administration

**Files :**
- Create : `src/Jobs/WebMetaJob.php`, `src/Controllers/WebResultsController.php`
- Modify : `src/Jobs/JobQueue.php` (`handlerFor` :576, `priorityFor` :178, `QUOTA_EXEMPT` :48), `src/Controllers/ChatController.php` (`runSend`, après la persistance), `public/index.php` (routes), `src/Connectors/ConnectorRegistry.php`, `templates/admin/connectors.php` (carte `web`, :162), `src/Controllers/AdminController.php` (`saveConnectors` :6607-6630), `config/classes.php`, `tests/bootstrap.php`, `lang/en.php`
- Test : `tests/Functional/WebMetaJobPipelineTest.php`, `tests/Unit/WebResultsContractTest.php`

**Interfaces :**
- Consumes : `PageMeta::lookup`, `PageMeta::imagePath`, `Message::webOf`, `Message::setWeb`, `SourceList::siteOf`.
- Produces :
  - `ConnectorRegistry::WEB_PAGES = 'web_pages'`, `SETTING_WEB_PAGES = 'connector_web_pages_enabled'`, `webPagesEnabled(): bool` (défaut `'1'`), `setWebPagesEnabled(bool $on): void`.
  - `new WebMetaJob(?PageMeta $meta = null)` (lecteur injectable pour les tests).
  - `WebMetaJob implements JobHandler` — charge `['message_id'=>int]` ; complète les `MAX_PAGES` premières sources : titre vide → titre de la page, extrait vide → description, `site` → `og:site_name` sinon `siteOf`, `icon` → `'/web/img/<nom>'` ; écrit `pending: false`. Rien si interrupteur coupé ou web absent (écrit seulement `pending: false`).
  - type `web_meta` : `priorityFor` = 50, dans `QUOTA_EXEMPT`, aucun couloir (`laneFor` → `null`, comportement par défaut), clé d'unicité `web_meta:<message_id>`.
  - `runSend` : si `web` non nul, fournisseur `enriched`, interrupteur actif → `JobQueue::enqueue('web_meta', $userId, $convId, ['message_id'=>$msgId], '', 'web_meta:'.$msgId)` puis `JobQueue::dispatch($jobId, false)` ; `pending: true` dans `agent_json.web` et la charge `done`.
  - `GET /chat/message/{id}/web` → `WebResultsController::messageWeb(string $id)` : `requireAuth`, message de la personne (`Conversation::belongsToUser`), sinon 404/403 ; rend `{web: array|null, pending: bool}`.
  - `GET /web/img/{name}` → `WebResultsController::image(string $name)` : session obligatoire (sinon 403), `PageMeta::imagePath` (sinon 404), `Content-Type` image/png ou image/jpeg, `X-Content-Type-Options: nosniff`, `Cache-Control: private, max-age=2592000`, ETag/304 comme `MediaController`.
  - carte `web` de /admin/connectors : interrupteur `input.connector-option-toggle[data-connector="web_pages"]` (classe distincte de `.connector-switch` lu par le script existant), libellé « Lire les pages citées (icônes, extraits, images) », phrase « Le serveur de MIA lit l'en-tête des pages citées pour afficher leur icône et un extrait. Coupé : seuls les titres donnés par le modèle s'affichent. » ; même POST `{connector, enabled}` ; formulaire complet sans script : case absente = coupé.

- [ ] **Step 1 : tests** :
  - `testLeJobCompleteLesSourcesEtFinitPending` (PageMeta avec transport injecté — `WebMetaJob` accepte un `PageMeta` en paramètre de constructeur facultatif).
  - `testUnTitreDuFournisseurNEstPasRemplace`.
  - `testInterrupteurCoupeAucuneLecture` (transport jamais appelé, `pending` faux).
  - `testRunSendEnfileUnSeulJobParReponse` (VRAI `runSend` ; un second tour sur le même message ne double pas — clé d'unicité).
  - `testGeminiEtMistralNEnfilentRien`.
  - `testLaLectureWebEstReserveeALaPersonne` (autre compte → 403) ; `testLImageExigeUneSession` (sans session → 403) ; `testLImageNeSertQueLeCache` (nom valide absent → 404).
  - Contrat (`WebResultsContractTest`) : routes déclarées, `web_meta` dans `handlerFor` et `QUOTA_EXEMPT`, `require` présents, carte `web` porte `connector-option-toggle`, `saveConnectors` traite `web_pages` à part et le formulaire complet ne l'éteint pas à tort quand il est posté.
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter.
- [ ] **Step 4 :** relancer + `ConnectorRegistryTest`, `JobQueueLanesTest`, `AutosaveContractTest`, `I18nContractTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): icônes et extraits des sources lus en tâche de fond`.

### Task 12 : la pastille à l'écran

**Files :**
- Create : `public/assets/js/web-sources.js`, `public/assets/css/web-sources.css`
- Modify : `public/assets/js/chat.js` (rendus :3235, :4729, :6398, :7289 ; `appendMessage` :4625 ; `applyChatStreamEvent` `done` :1334 ; `neutralizeClipboardStyles` :5469 ; retrait de la visionneuse Sonar Pro : :6405-6408, `handleCitationLinkClick` :11673-11693, fonctions :10263-10380, écouteurs :11399-11420, appels `closeSourcesViewer` et `sourcesOpen` de `setViewerLayoutState`), `templates/chat/index.php` (`window.WEB_SOURCES`, script après `choice-buttons.js` et avant `chat.js`, feuille de style, retrait de `#sourcesViewer` :2003), CSS de `#sourcesViewer` dans `main.css`
- Test : `tests/Unit/WebSourcesJsTest.php`

**Interfaces :**
- Consumes : `window.WEB_SOURCES` (= `SourceList::clientConfig()`), `agent_json.web` (via `data-web`, option `web` de `appendMessage`, charge `done.web`, `GET /chat/message/{id}/web`).
- Produces (`window.MiaWebSources`) :
  - pur : `split(raw: string): {body: string, items: Array<{n:number,url:string,title:string}>}` — reconnaît seulement un bloc **final** de la forme exacte de `sourcesMarkdown` (ligne vide, `Sources:`, puis de 1 à 20 lignes `N. [titre](url)` jusqu'à la fin, blancs finaux tolérés) ; sinon `items` vide et `body` = `raw`.
  - pur : `list(items, web): Array<{n,url,title,site,snippet,icon}>` — `web.sources` (numérotées dans l'ordre) quand il existe, sinon `items` ; `site` tiré de l'adresse si absent.
  - pur : `pillHtml(list, web, cfg): string` — `''` si liste vide ; sinon `div.web-sources[data-sources]` : bouton `.web-sources-pill` (`aria-expanded="false"`, 3 icônes empilées : `<img src="/web/img/…">` seulement pour une icône qui commence par `/web/img/`, sinon initiale du site ; libellé `one`/`many`), puis `ol.web-sources-list[hidden]` : une ligne = un lien (`target="_blank" rel="noopener noreferrer"`) avec numéro, icône, titre (à défaut le site), site, extrait ; tout texte échappé ; pour `web.google` un `div.web-sources-google` vide.
  - DOM : `renderBody(raw, web, renderMarkdown): string` (= `renderMarkdown(split.body) + pillHtml(...)`), `hydrate(mdEl)` (pose l'`iframe` du bloc Google : `sandbox="allow-popups allow-popups-to-escape-sandbox"`, `srcdoc = '<base target="_blank">' + google`, hauteur 64 px, titre `cfg.google`), `refresh(messageEl, web)`, `poll(messageId, messageEl)` (lectures à 1,5 s, 4 s, 8 s tant que `pending`), `flattenForExport(wrapper)` (pastille → `<p>Sources:</p><ol><li><a href>titre</a></li>…</ol>`, bloc Google retiré), délégation unique sur `#chatMessages` : `error` d'une icône (capture) → remplacée par l'initiale ; clic/Entrée sur la pastille → déplie/replie, Échap replie ; survol ou focus d'un `a.citation-link` (et premier toucher au doigt) → bulle `.web-sources-bubble` posée sur `<body>` (icône, site, titre, extrait, « Ouvrir la page »), positions divisées par `miaUiZoom()` ; un clic sur `[n]` suit le lien.
  - `chat.js` : `renderAssistantMarkdown(raw, web)` utilisée aux quatre rendus d'une réponse ; `web` lu dans `content.dataset.web` ; au `done`, `content.dataset.web = JSON.stringify(json.web)` avant `finalizeAssistantMessage`, puis `MiaWebSources.poll` si `json.web.pending` ; `neutralizeClipboardStyles` appelle `MiaWebSources.flattenForExport` en premier.

- [ ] **Step 1 : tests** (`tests/Unit/WebSourcesJsTest.php`, patron `ChoiceButtonsTest::sortie()` : module exécuté sous node, `globalThis.WEB_SOURCES` posé) :
  - `testSplitLitLeBlocDeSourcesMarkdown` : le texte de `LlmAdapterHelpers::sourcesMarkdown([...])` (produit côté PHP dans le test) ajouté à un corps → `items` exacts, `body` sans le bloc. **Parité** : même lecture pour 1, 2 et 20 lignes, titre avec parenthèses, adresse avec `)`.
  - `testUneListeSourcesAuMilieuResteDuTexte` (Review Focus 1).
  - `testUnBlocSuiviDUneNoteResteVisible` (Review Focus 2).
  - `testUnAncienMessageDonneUnePastilleSansRequete` (Review Focus 5) : `list(items, null)` → titres et sites, aucune icône `/web/img`, et `pillHtml` sans `data-pending`.
  - `testWebSourcesPrimeSurLeBloc` (pages lues ajoutées à la fin, numéros inchangés).
  - `testLesTextesDesPagesSontEchappes` (Review Focus 4) : titre `<img src=x onerror=alert(1)>` → texte échappé ; icône `https://tiers.fr/x.png` → initiale, jamais `<img src="https://`.
  - `testLaPastilleDitUneOuNSources` (libellés de `WEB_SOURCES`).
  - `testLExportRemetLaListeEnTexte` (DOM minimal ou chaîne).
  - `testLeModuleNaAucunLibelle` (aucune chaîne française dans le fichier hors commentaires — lecture du code).
  - Contrat (même fichier) : script chargé avant `chat.js` avec `?v=`, feuille de style liée, plus aucune occurrence de `sourcesViewer` / `isSonarProConversation` / `handleCitationLinkClick` dans `chat.js`, `templates/` et `main.css`.
- [ ] **Step 2 :** `php phpunit.phar tests/Unit/WebSourcesJsTest.php` → FAIL.
- [ ] **Step 3 :** implémenter le module, la feuille de style (jetons du thème, lignes de 44 px au doigt, `[hidden]` dédié, mouvement réduit respecté, pastille pleine largeur ≤ 640 px), les branchements et le retrait de la visionneuse.
- [ ] **Step 4 :** relancer + `ClipboardCopyTest`, `StreamRenderTest`, `ChoiceButtonsTest`, `GeneratedFilesJsTest`, `I18nContractTest` → PASS.
- [ ] **Step 5 :** vérifier au banc (vrais contrôleurs sur `php -S`, base `myllm_test_webriche`, réponse rejouée par le faux modèle) : sombre, clair, téléphone 375 px ; pastille, bulle, export PDF. Capture des trois états dans le scratchpad.
- [ ] **Step 6 :** commit `feat(web): les sources s'affichent en pastille sous la réponse`.

### Task 13 : documentation de la partie 1

**Files :** Modify : `docs/NOUVEAUTES.md` (entrée `nouveaute`, pour `tous`), `docs/GUIDE-UTILISATEUR.md` (recherche Internet : pastille, bulle, Gemini), `docs/GUIDE-ADMIN.md` (interrupteur « Lire les pages citées »), `docs/user/fonctionnalites/conversations/…` (page de la recherche Internet), `docs/user/admin/connecteurs/…` (interrupteur), `CLAUDE.md` (section *Recherche web (toggle Internet)* : forme commune, bloc final, `agent_json.web`, job `web_meta`, règles Gemini, conditions OpenAI/Anthropic citées). Test : `tests/Unit/NouveautesTest.php` (existant).

- [ ] **Step 1 :** écrire l'entrée de `NOUVEAUTES.md` (une à trois phrases, sans terme technique) et les pages.
- [ ] **Step 2 :** `php phpunit.phar tests/Unit/NouveautesTest.php` + `HelpImagesTest` → PASS ; depuis `my-docs`, `node tools/doc-audit/audit.mjs mia --chemin <ce dépôt>` si disponible.
- [ ] **Step 3 :** commit `docs(web): sources en pastille et règles Gemini`.

### Point d'arrêt

- [ ] Suite complète : `php phpunit.phar --testsuite unit` puis la suite fonctionnelle sur `myllm_test_webriche` → tout vert.
- [ ] Pousser la branche et ouvrir la PR vers `develop` **seulement sur demande d'Axel** ; après déploiement en recette, Axel regarde de vraies réponses (Claude, GPT, Perplexity, Gemini). Ses retours peuvent changer la partie 2 : ne pas la commencer avant.

---

# Partie 2 — la fiche à droite

### Task 14 : la consigne et la lecture de la fiche

**Files :** Create : `src/Web/RichResults.php`. Modify : `src/Controllers/ChatController.php` (`runSend`, assemblage du prompt), `config/classes.php`, `tests/bootstrap.php`. Test : `tests/Unit/RichResultsTest.php`, fichier de cas partagé `tests/Fixtures/fiche-cases.json`.

**Interfaces :**
- Consumes : `WebSearchPolicy::enriched`, `ConnectorRegistry::webPagesEnabled`.
- Produces :
  - `RichResults::offered(bool $nativeWebSearch, string $provider, bool $voice, bool $unattended): bool`.
  - `RichResults::promptFragment(): string` (méthode en français) : bloc ```` ```fiche ```` placé EN TÊTE, seulement pour une chose précise et identifiable (lieu, monument, entreprise, produit, œuvre, personne publique, espèce), jamais pour un brainstorming, une méthode, un conseil, un calcul, une comparaison ; une fiche au plus ; clés `titre:`, `sous-titre:`, `image:`, `images:` (≤ 3, séparées par des virgules), `- Libellé: valeur` (3 à 6), `source:` ; `image`/`images`/`source` = adresse ou nom de site d'une page trouvée par la recherche, **jamais une adresse d'image** ; rien d'inventé, un fait incertain ne s'écrit pas ; valeurs dans la langue de la réponse.
  - `RichResults::parse(string $text): ?array{titre:string, sous_titre:string, image:string, images:list<string>, faits:list<array{0:string,1:string}>, source:string}` — premier bloc ```` ```fiche ```` (pure, tolérante : lignes inconnues ignorées, faits au-delà de 6 coupés, `null` sans titre ni fait).
  - `RichResults::pick(string $designation, array $pageUrls): ?string` — adresse exacte (sans schéma, `www.`, barre finale, casse), puis préfixe d'adresse, puis même site → première page de ce site ; `null` sinon.

- [ ] **Step 1 : tests** : `testOfferedSeulementAvecQuelquUnDevantUnModeleEnrichi` (Gemini, voix, tâche, workflow, interrupteur coupé → faux) ; `testLeVraiRunSendAjouteLaConsigneQuandElleEstOfferte` (VRAI `runSend`, prompt système capturé) ; `testParseLitLesCasPartages` (chaque cas de `fiche-cases.json` : entrée → sortie attendue) ; `testPickRefuseUneAdresseHorsDesPagesDuTour` ; `testPickParNomDeSite`.
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter.
- [ ] **Step 4 :** relancer + `ConversationEconomiesPipelineTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): consigne et lecture de la fiche illustrée`.

### Task 15 : OpenAI — pages trouvées non citées

**Files :** Modify : `src/LLM/OpenAIAdapter.php` (requêtes Responses avec l'outil de recherche ; lecture des `web_search_call`). Test : `tests/Unit/OpenAiWebSourcesTest.php`.

**Interfaces :** Produces : `include: ['web_search_call.action.sources']` ajouté aux requêtes Responses qui déclarent l'outil de recherche ; `web_search_call.action.sources[]` (`type: url`, `url`) → jetons `search_results` ; un 400 qui vise `include` (`OpenAIAdapter::isIncludeRejection(int $status, string $detail): bool`, pure) est rejoué sans, une fois, appris pour le processus (`static $includeRejected`), patron de `prompt_cache_key`.

- [ ] **Step 1 : tests** : `testLesPagesConsulteesDeviennentSearchResults` ; `testUnRefusDeIncludeEstRejoueSansEtAppris` ; `testIncludeAbsentSansOutilDeRecherche`.
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter.
- [ ] **Step 4 :** relancer + `PromptCacheTest`, `LlmStopReasonTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): OpenAI rend aussi les pages consultées`.

### Task 16 : les images de la fiche

**Files :** Modify : `src/Jobs/WebMetaJob.php`, `src/Web/PageMeta.php`. Test : `tests/Functional/WebFicheImagesPipelineTest.php`, `tests/Unit/PageMetaTest.php`.

**Interfaces :**
- Consumes : `RichResults::parse`, `RichResults::pick`, `PageMeta::lookup`, `ImageBytes::jpeg`.
- Produces :
  - `PageMeta::fetchImage(string $imageUrl, int $side): ?string` → nom servi (`<sha1>-<side>.jpg`) ; `download($imageUrl, 'image/*', 5242880, PAGE_TIMEOUT)`, type vérifié sur les octets (`ImageBytes::mime`), décodage borné, `ImageBytes::jpeg($bytes, $side)` ; cache `IMG_TTL` ; jamais de nouveau téléchargement d'une image en cache.
  - `WebMetaJob` : si le texte du message porte une fiche, résout `image` (480), `images` (160, ≤ 3), `source` parmi `sources ∪ found`, lit `og:image` par `PageMeta::lookup`, et écrit `agent_json.web.fiche` = `{image: {src, site, page}|null, images: list<{src, site, page}>, source: {url, site}|null}` (`src` = `/web/img/<nom>`).

- [ ] **Step 1 : tests** : `testLaFicheRecoitSonImageEtSesPetitesImages` (transport injecté : page avec `og:image`, image PNG) ; `testUneDesignationHorsDesPagesEstIgnoree` ; `testUneImageTropLourdeOuIllisibleDonneUneFicheSansImage` (6 Mo ; octets HTML servis comme image) ; `testUneOgImageInterneNestJamaisTelechargee` (`http://127.0.0.1/a.jpg`) ; `testInterrupteurCoupePasDImage`.
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter.
- [ ] **Step 4 :** relancer + `WebMetaJobPipelineTest` → PASS.
- [ ] **Step 5 :** commit `feat(web): images de la fiche tirées des pages trouvées`.

### Task 17 : la fiche à l'écran

**Files :** Create : `public/assets/js/web-fiche.js`, `public/assets/css/web-fiche.css`. Modify : `templates/chat/index.php` (script après `web-sources.js`, avant `chat.js` ; feuille de style), `public/assets/js/web-sources.js` (`refresh` remplit la fiche), `public/assets/js/chat.js` (`neutralizeClipboardStyles`). Test : `tests/Unit/WebFicheJsTest.php`.

**Interfaces :**
- Consumes : `agent_json.web.fiche`, `tests/Fixtures/fiche-cases.json`.
- Produces (`window.MiaWebFiche`) : pur `parse(body)` (même lecture que `RichResults::parse`) ; `marked.use({renderer:{code}})` pour le langage `fiche` → `aside.web-fiche` (titre, sous-titre, `dl` des faits, emplacements `.web-fiche-img.is-pending` gris pour l'image et les petites images, source) — bloc mal formé → simple encadré texte ; `fill(mdEl, fiche)` pose les images (`<img src="/web/img/…">` seulement) avec légende « site » liée à la page, retire un emplacement sans image ; `flattenForExport(wrapper)` → « Titre — sous-titre », liste des faits, « Source : adresse », sans image.
- CSS : flottant à droite, 228 px, quand la colonne du message dépasse 640 px (`container-type: inline-size` sur `.md-render`, requête `@container`) ; sinon pleine largeur en tête ; fond gris des emplacements en attente ; thèmes clair et sombre ; mouvement réduit respecté.

- [ ] **Step 1 : tests** (sous node) : `testParseRendLesMemesResultatsQuePhp` (cas partagés) ; `testUnBlocMalFormeDevientUnEncadreTexte` ; `testLesImagesNeViennentQueDeMia` (`https://tiers.fr/a.jpg` dans `fiche` → ignorée) ; `testUnEmplacementSansImageDisparait` ; `testLExportDonneLeTexteDeLaFiche` ; `testLeModuleNaAucunLibelle` ; contrat de chargement.
- [ ] **Step 2 :** lancer → FAIL.
- [ ] **Step 3 :** implémenter.
- [ ] **Step 4 :** relancer + `WebSourcesJsTest`, `ClipboardCopyTest`, `ChoiceButtonsTest` → PASS.
- [ ] **Step 5 :** banc : question sur un monument avec un faux modèle qui écrit une fiche ; sombre, clair, 375 px ; capture.
- [ ] **Step 6 :** commit `feat(web): fiche illustrée à droite de la réponse`.

### Task 18 : documentation de la partie 2

**Files :** Modify : `docs/NOUVEAUTES.md` (enrichir l'entrée de la partie 1), `docs/GUIDE-UTILISATEUR.md`, page `docs/user` de la recherche Internet, `CLAUDE.md` (fiche : consigne, bloc, images, cache).

- [ ] **Step 1 :** écrire.
- [ ] **Step 2 :** `php phpunit.phar tests/Unit/NouveautesTest.php` → PASS.
- [ ] **Step 3 :** commit `docs(web): fiche illustrée`.
- [ ] **Step 4 :** suite complète (unitaire + fonctionnelle) → tout vert.
