# Résultats de recherche Internet plus riches — sources en pastille, fiche illustrée

Date : 2026-12-10 · Demande d'Axel · Taille : projet, livré en deux temps

## Pourquoi

Quand MIA répond en s'appuyant sur Internet (question ouverte, brainstorming,
sujet précis où chercher en ligne s'impose), la réponse est du texte suivi
d'une liste de liens bruts. Les assistants grand public montrent des sources
lisibles d'un coup d'œil et, quand le sujet s'y prête, une fiche avec une image
et quelques faits. Le but : donner « des petites infos » qui situent la réponse,
sans encombrer les réponses où une image n'apporte rien (brainstorming, méthode,
calcul).

## Ce qui est décidé (par Axel, sur maquettes)

- **Approche B, en deux temps** : d'abord les sources (premier temps), puis les
  fiches illustrées tirées des pages citées (second temps). Pas de moteur de
  recherche d'images payant ; pas des images renvoyées par certains modèles
  seulement.
- **Sources = pastille compacte qui s'ouvre** (maquette 1-B) : sous la réponse,
  une pastille « N sources » avec les icônes des premiers sites empilées ; un
  clic ouvre la liste (numéro, icône, titre, site, extrait d'une ligne ou deux).
- **Fiche = encadré à droite du texte** (maquette 2-A) : image principale, jusqu'à
  trois petites images, titre, sous-titre, trois à six faits clés, source. Le
  texte coule à gauche ; au téléphone la fiche passe en tête de la réponse.

Maquettes : `.superpowers/brainstorm/…/content/resultats-web.html` dans le
dossier de session (non versionné) ; captures disponibles sur demande.

## Approches envisagées

- **A · Sources en vignettes seules** — sans risque, mais aucune image.
- **B · A + fiches tirées des pages citées** — retenue. Le serveur lit l'image
  d'aperçu (`og:image`) des pages que la recherche a réellement trouvées, la
  réduit, la sert depuis MIA. Aucun coût d'IA.
- **C · Moteur de recherche d'images dédié** (Brave, Google Programmable Search)
  — écarté pour l'instant : service payant, clé par client, images sans lien
  avec les sources citées.
- Écarté aussi : les images que renvoient Perplexity ou DeepSeek (2 modèles sur 9,
  rendu inégal).

## Ce qui existe aujourd'hui (constaté dans le code)

| Fournisseur | Ce que MIA reçoit | Ce que MIA affiche |
|---|---|---|
| Anthropic | citations attachées aux blocs de texte (`url`, `title`, `cited_text`) | liste « Sources: 1. [titre](lien) » en fin de réponse (`LlmAdapterHelpers::sourcesMarkdown`) |
| DeepSeek | `annotations` `url_citation` (`url`, `title`) | même liste |
| Perplexity | `[1]` dans le texte + `citations` / `search_results` | `[1]` devenus petits numéros (définitions `[1]: url` ajoutées en fin) ; aucun titre |
| Mistral | blocs `tool_reference` (`url`, `title`) | liens `[domaine](lien)` collés dans le texte |
| OpenAI | le modèle écrit ses liens dans le texte ; annotations `url_citation` non lues | les liens du texte, rien d'autre |
| Gemini | `groundingMetadata` lu pour compter les recherches seulement | **aucune source** |

Côté écran : `formatNumericCitationLinks` (chat.js) fait des liens `[1]` des
petits numéros ; toute image d'un autre site est bloquée jusqu'au clic
(`externalImagePlaceholder`, protection contre la fuite de données par une
adresse d'image écrite par un modèle piégé).

## Contrainte Google (Gemini) — à respecter, et déjà manquée aujourd'hui

Conditions de « Grounding with Google Search » (ai.google.dev/gemini-api/terms,
relues le 2026-12-10) :

- les réponses ancrées ne s'affichent **qu'avec leurs « Search Suggestions »**
  (le petit bloc HTML fourni par Google, `searchEntryPoint.renderedContent`) ;
- interdit d'utiliser les liens « pour identifier des pages à explorer ou à
  récupérer » (« crawling or scraping »), de les mettre en cache, de les
  encadrer, ou d'intercaler quoi que ce soit entre le lien et la page ;
- interdit de modifier les résultats ou d'y intercaler d'autre contenu.

Elles permettent en revanche de garder **le texte** d'une réponse ancrée dans
l'historique de la personne, pour qu'elle le relise (jusqu'à deux ans) ; rien
n'est dit pour les liens et les suggestions.

Conséquences (mes choix, lecture prudente) :
1. **MIA ne respecte pas ces conditions aujourd'hui** (Gemini répond sans sources
   ni suggestions). Corrigé au premier temps.
2. **Pendant la réponse** : la pastille montre titres et sites tels que Google
   les donne, liens inchangés (adresses de redirection de Google comprises), et
   le bloc de suggestions de Google à côté. **Aucun numéro inséré dans le texte**
   (interdit de modifier ou d'intercaler), aucune lecture de page, aucune image,
   aucune fiche (la consigne n'est pas donnée au modèle).
3. **Après coup** : seul le texte de la réponse est enregistré ; ni sources ni
   suggestions dans `agent_json`, ni dans le texte. Au rechargement, la réponse
   s'affiche sans pastille. Le modèle ne revoit donc jamais ces liens aux tours
   suivants (pas de `lire_page_web` sur un lien de Google).
4. Hors de l'écran de la personne (workflows, tâches programmées, livraisons par
   email ou Slack) : Gemini n'y cherche pas sur Google, cf. la dernière section.
5. Les autres fournisseurs ont aussi leurs règles d'affichage (relues le
   2026-12-10) :
   - **OpenAI** (guide « Web search », section « Output and citations ») :
     « When your interface displays web results or information from them, you
     must show inline citations as prominent, clickable links. »
   - **Anthropic** (outil `web_search`) : « When displaying API outputs directly
     to end users, citations must be included to the original source. »
   Conséquence pour tous : **la pastille s'ajoute aux citations du texte, elle ne
   les remplace jamais**. Les liens écrits par le modèle dans le texte (OpenAI)
   restent des liens visibles ; un numéro `[n]` est un lien vers sa page
   (un clic l'ouvre), la bulle au survol vient en plus.
   - **Mistral** (relu le 2026-12-10 : docs.mistral.ai, pages « Websearch » et
     « Citations & References » — aucune clause d'affichage ; conditions
     `legal.mistral.ai/terms/additional-terms`, « Additional Product Terms »,
     effectives le 25 septembre 2026, article 8 « Third-Party Content ») :
     « When Customer uses certain features on a Mistral AI Product, such as
     web-search, Customer may receive (a) Output, and (b) content provided by
     third-parties in the form of additional resources such as hyperlinks,
     images, thumbnails, or snippets from third-parties to help Customer further
     explore or understand the Output (the “Third-Party Content”). » et
     « Customer is not allowed to use Third-Party Content displayed using
     Mistral AI's web-search feature to (i) copy, store, archive, cache or create
     a database of the Third-Party Content, (ii) redistribute, resell, or
     sublicense the Third-Party Content, (iii) as part of any machine learning or
     similar algorithmic activity, or (iv) to create, train, evaluate or improve
     commercial products or services that Customer make available to
     third-parties. » Les conditions commerciales (`commercial-terms-of-service`)
     précisent que ce contenu n'est pas du « Output » et que le client n'a qu'un
     « right to view and read ». **Décidé par Axel (2026-12-10) : Mistral est traité comme Gemini.**
     Ses sources (liens, titres, extraits renvoyés par sa recherche) ne
     s'affichent que pendant la réponse ; rien n'est enregistré, ni dans le
     texte ni dans `agent_json` ; aucune page citée n'est lue ; pas de fiche.
     Les liens que MIA collait jusqu'ici dans le texte (`formatReferenceLink`)
     n'y sont plus écrits. À la différence de Gemini, Mistral garde sa
     recherche dans les tâches et les workflows : ses conditions n'interdisent
     pas de diffuser la réponse elle-même, seulement de garder ses liens.
   - **Perplexity** (relu le 2026-12-10 : docs.perplexity.ai, pages
     `search/overview`, `search/quickstart`, `agent-api/tools/overview`,
     `resources/privacy-security` ; conditions `perplexity.ai/hub/legal/
     perplexity-api-terms-of-service`, mise à jour du 23 janvier 2026, et
     addendum Search `…-service-search`, du 22 septembre 2025) : **aucune clause
     d'affichage des sources, de mise en cache ni d'interdiction de lire les
     pages citées**. Seule contrainte : l'article 2.1 limite l'usage à
     « display such Output, in each case, solely within the Customer
     Applications in accordance with the API Documentation » ; l'addendum
     (4.2) rappelle que le client doit vérifier les sorties « INCLUDING BY
     REVIEWING SOURCES CITED IN OR IN CONNECTION WITH OUTPUTS ».
   - **DeepSeek** (relu le 2026-12-10 : api-docs.deepseek.com, guide « Web
     Tools » ; conditions « DeepSeek Open Platform Terms of Service », effectives
     le 29 avril 2026) : **aucune clause sur l'affichage, la mise en cache ou la
     lecture des pages citées** dans les conditions. Le guide dit seulement que
     les champs `snippet`, `site_name` et `site_icon` sont des « extensions for
     display », que `image_url` est « the address of the image on its original
     site, for display only. It may be absent, and it is not guaranteed to be
     reachable », et que « url, title, data and published_at fields are for
     display only ». Rien n'interdit de les afficher ni de les relire ; le texte
     de la réponse porte déjà ses `citations`.

**Règle d'Axel (2026-12-10)** : l'affichage enrichi (icônes, extraits, fiche,
images) vaut pour les fournisseurs qui le permettent — OpenAI, Anthropic,
Perplexity, DeepSeek. Gemini avec la recherche Google et Mistral (décision du
même jour, cf. point 5) gardent un affichage simple, pendant la réponse
seulement : texte, sources telles que le fournisseur les donne (et, pour
Gemini, le bloc de suggestions de Google) ; rien n'est enregistré.

## Premier temps — les sources en pastille

### Ce que voit la personne

- Sous toute réponse qui a des sources web : une pastille `[icônes empilées]
  N sources ▾`. Repliée par défaut. Un clic (ou Entrée) déplie la liste sous la
  pastille ; Échap ou un second clic la replie. Au téléphone, même liste en
  pleine largeur, lignes de 44 px.
- Chaque ligne : numéro, icône du site, titre (une ligne, coupé), nom du site,
  extrait (deux lignes au plus) ; toute la ligne est le lien (nouvel onglet,
  `rel="noopener noreferrer"`).
- Les numéros `[n]` dans le texte (existant chez Perplexity, ajouté chez
  Anthropic, cf. plus bas ; jamais chez Gemini) sont des liens vers leur page
  (un clic l'ouvre) ; au survol, ou au premier toucher sur téléphone, une bulle
  montre icône, site, titre, extrait, « Ouvrir la page ».
- Les icônes et extraits peuvent arriver une ou deux secondes après la fin de la
  réponse : la pastille s'affiche tout de suite avec des icônes à l'initiale du
  site, puis se complète.
- Réponse Gemini ancrée : en plus, le bloc de suggestions de Google sous la
  pastille (rendu isolé, cf. Sécurité).

### Le texte reste la référence, l'écran le met en forme

Décision structurante (mon choix, pour ne rien casser ailleurs) : **la liste
« Sources: » reste écrite à la fin du texte de la réponse**, comme aujourd'hui,
pour tous les fournisseurs hors Gemini. L'écran la reconnaît et l'affiche en
pastille. Ainsi, sans rien changer à ces chemins :
- les pièces de workflow, les livraisons (email, Slack, Drive), la copie et les
  exports PDF et Word gardent leurs sources en texte ;
- le modèle les revoit aux tours suivants (« que dit la source 2 ? ») ;
- les anciens messages s'affichent en pastille, sans réécriture en base.

Ce qui change dans les adaptateurs :
- **Tous** finissent par le même bloc `LlmAdapterHelpers::sourcesMarkdown`
  (aujourd'hui seulement Anthropic et DeepSeek) :
  - OpenAI : à partir des annotations `url_citation` (Responses API) ; les liens
    que le modèle écrit dans son texte restent tels quels ;
  - Mistral : plus aucun lien écrit dans le texte, aucun bloc ; ses sources
    partent seulement avec la réponse, comme celles de Gemini (point 5) ;
  - Perplexity : titres pris dans `search_results` ; les définitions `[1]: url`
    restent pour que `[1]` soit un lien ;
  - `lire_page_web` (outil) : la page lue rejoint les sources du tour.
- **Numéros dans le texte chez Anthropic** : après un bloc de texte qui porte des
  citations, MIA écrit `[n](url)` pour chacune (forme de Perplexity, déjà rendue
  en petit numéro). Le fil rejoué au modèle pendant la boucle d'outils reste
  celui produit ; seuls le flux client et le texte persisté portent les numéros.
- Les adaptateurs rendent aussi `tokens['sources']` = liste ordonnée
  `{url, title, snippet, site}` (≤ 20, extrait = `cited_text` d'Anthropic,
  `snippet` de Perplexity quand il existe), et `tokens['search_results']` = pages
  trouvées mais non citées (Anthropic `web_search_tool_result`, OpenAI sources
  de `web_search_call`), qui servent seulement à la fiche.
- `runSend` enregistre `{sources, found}` dans `messages.agent_json.web` (via
  `JSON_SET`, comme `suggestion` ; aucune migration) et les émet en SSE (`web`)
  avant `done`.
- **Gemini** : `groundingChunks` (`web.uri`, `web.title`) et
  `searchEntryPoint.renderedContent` partent en SSE seulement (affichage pendant
  la réponse), jamais dans le texte ni en base (cf. contrainte Google).

La pastille compte les sources **citées** (à défaut, les pages trouvées, comme
le fait déjà Perplexity). Côté écran, le bloc final « Sources: » d'un message est
reconnu (parcours ligne à ligne, même règle que `sourcesMarkdown`), retiré du
rendu et remplacé par la pastille, complétée par `agent_json.web` quand il
existe (extraits, icônes), sinon par les seuls titres.

### Compléter les sources (icône, extrait, titre manquant)

- Après `done`, **dans un job à part** (`web_meta`, hors du couloir de la
  conversation : le message suivant n'attend jamais ces lectures ; ni la voix ni
  l'étape suivante d'un workflow), enfilé par `runSend` avec l'identifiant du
  message : pour chaque source **hors Gemini et Mistral**, lecture des métadonnées de la page par
  le serveur : `<title>`, `og:title`, `og:site_name`, `meta description` /
  `og:description`, icône (`<link rel="icon">` sinon `/favicon.ico`) et adresse
  `og:image` / `twitter:image` (gardée pour le second temps, non affichée).
- Toutes les protections de `WebPageReader` (adresses internes refusées, DNS
  épinglé, aucun proxy, redirections revérifiées, poids borné) — pour la page ET
  pour l'icône. Lecture des 256 premiers Ko seulement (`<head>`), en parallèle
  (`ParallelHttp`), délai global ≤ 8 s, ≤ 10 sources lues par réponse.
- Cache disque par adresse (`storage/cache/web-meta/`, 7 jours), icônes réduites
  à 32 px et servies par MIA (`storage/cache/web-img/`, cf. Sécurité). Un site
  qui ne répond pas garde l'initiale et le titre du fournisseur.
- Résultat réécrit dans `agent_json.web`. Le navigateur le récupère par
  `GET /chat/{id}/message/{msg}/web` (conversation de la personne), demandé à la
  fin de la réponse puis une ou deux fois de plus (≈ 1,5 s et 4 s) tant que le
  serveur dit « en cours » ; la page rechargée le lit directement.
- Fichier d'icône ou d'image disparu du cache (vieux message) : pas de nouveau
  téléchargement ; l'écran retombe sur l'initiale, et la fiche s'affiche sans
  image.

### Copie et exports

- Rien à faire pour la liste : elle est dans le texte. La copie et les exports
  repartent du texte (la pastille est retirée par `neutralizeClipboardStyles` au
  profit de la liste d'origine). Le bloc Google (Gemini) est retiré des copies.

### Réglages

- Aucun réglage pour la pastille (elle remplace la liste actuelle).
- Un interrupteur d'administration sur la carte **Recherche Internet** de
  /admin/connectors : « Lire les pages citées (icônes, extraits, images) »,
  activé par défaut. Coupé : pastille avec les seuls titres du fournisseur,
  initiales, et pas de fiche illustrée (second temps). Raison : certaines
  organisations ne veulent pas que leur serveur contacte les sites cités.

## Second temps — la fiche à droite

### Quand

- Le modèle décide, guidé par une consigne (`RichResults::promptFragment()`,
  patron de `ChoiceButtons`) : **seulement** pour une question sur une chose
  précise et identifiable (lieu, monument, entreprise, produit, œuvre, personne
  publique, espèce…), jamais pour un brainstorming, une méthode, un conseil, un
  calcul, une comparaison de plusieurs choses ; une fiche par réponse au plus.
- Le serveur n'injecte la consigne que si : la recherche Internet tourne pour ce
  tour, l'interrupteur « Lire les pages citées » est actif, le modèle n'est ni
  Gemini avec la recherche Google ni Mistral, ce n'est pas une conversation vocale, et
  **quelqu'un lit l'écran** : jamais dans une tâche programmée ni une étape de
  workflow (la fiche finirait en code brut dans une pièce, un email ou un
  fichier Word).

### Forme écrite par le modèle

Un bloc de code de langage `fiche`, **placé en tête de la réponse** :

````
```fiche
titre: Viaduc de Millau
sous-titre: Pont à haubans · Aveyron
image: fr.wikipedia.org/wiki/Viaduc_de_Millau
images: leviaducdemillau.com, eiffage.com
- Hauteur: 343 m
- Longueur: 2 460 m
- Ouverture: 2004
source: fr.wikipedia.org/wiki/Viaduc_de_Millau
```
````

- `image`, `images`, `source` désignent une **page trouvée par la recherche de ce
  tour** (citée ou seulement trouvée : `agent_json.web.found` compte, la fiche
  étant écrite avant le texte qui cite), par son adresse ou son nom de site. Le
  serveur n'accepte que ce qui correspond à une page du tour ; le reste est
  ignoré sans erreur. Jamais une adresse d'image : le modèle ne peut pas choisir
  quelle image se charge.
- Faits : « Libellé: valeur », 3 à 6, lus dans les sources (consigne explicite :
  rien d'inventé ; un fait incertain ne s'écrit pas).
- Lecture tolérante côté écran (module pur testé sous node, comme
  `choice-buttons.js`) : bloc mal formé → simple encadré texte, jamais une erreur.

### Images

- À la fin du tour (même passage que les métadonnées), pour les pages désignées
  par la fiche : téléchargement de `og:image` (protections de `WebPageReader`,
  type image vérifié sur les octets, ≤ 5 Mo, décodage borné comme
  `ImageBytes::decodable`), réduction à 480 px (principale) et 160 px (petites),
  JPEG ou WebP, cache `storage/cache/web-img/` 30 jours.
- Pendant l'écriture, la fiche s'affiche avec un fond gris à la place des images ;
  la même lecture `GET …/web` apporte les adresses MIA des images. Page sans image d'aperçu ou
  image illisible → la fiche s'affiche sans image (pas de cadre vide).
- Légende de chaque image : nom du site, lien vers la page (pas vers l'image).

### Rendu

- Bureau (> 640 px de colonne) : encadré flottant à droite, 228 px, le texte coule
  à gauche. Téléphone : pleine largeur en tête.
- Copie et exports : la fiche devient « Titre — sous-titre » + les faits en liste
  + « Source : adresse » ; les images ne partent pas.
- Rechargement : la fiche est dans le texte persisté, ses images dans
  `agent_json.web` (adresses MIA) : même rendu.

## Sécurité et vie privée

- Le navigateur ne contacte **jamais** un site tiers pour une icône ou une image :
  tout passe par MIA (`GET /web/img/{clé}`, session requise, clé = empreinte de
  l'adresse d'origine). Seules des images que le serveur a lui-même téléchargées
  pour une source sont servies : pas de relais ouvert.
- Le blocage actuel des images externes dans le texte reste en place.
- Le bloc de suggestions de Google est rendu dans une `iframe` `sandbox` sans
  scripts (HTML et CSS de Google tels quels, aucune modification), liens ouverts
  en nouvel onglet ; à vérifier qu'il s'affiche correctement sans script.
- Titres, extraits et faits viennent de pages tierces : affichés comme texte
  échappé, jamais interprétés.

## Coûts

- Aucun appel au modèle en plus. Quelques requêtes HTTP par réponse avec
  Internet (≤ 10 pages, ≤ 4 images), en tâche de fond après la réponse, en
  cache. Rien dans le grand livre des crédits.

## Non-buts

- Pas de galerie en tête de réponse ni de carte dans le fil (maquettes 2-B et 2-C
  non retenues).
- Pas de recherche d'images dédiée, pas de vidéos, pas de graphiques ou frises
  (pistes pour plus tard).
- Pas de fiche ni d'image pour une réponse Gemini avec recherche Google ni pour
  une réponse de Mistral.
- Pas de réécriture des anciens messages en base.

## Laissé au constructeur

- Noms exacts des classes (suggestion : `src/Web/SourceList.php` pour la forme
  commune et la lecture des anciens blocs, `src/Web/PageMeta.php` pour les
  métadonnées et le cache, `src/Web/RichResults.php` pour la consigne et la
  validation de la fiche, `public/assets/js/web-sources.js` +
  `public/assets/css/web-sources.css`).
- Ordre exact de lecture des champs `og:*` et repli des icônes.
- Découpage en commits, tests (formes pures, faux fournisseurs, rendu sous node),
  mise à jour de `docs/NOUVEAUTES.md`, des guides et de `docs/user/`, et de
  CLAUDE.md.

## Gemini hors de l'écran de la personne (décidé par Axel : option a)

**Pourquoi.** Les conditions de Google réservent une réponse ancrée « à
l'utilisateur final qui a posé la question », avec ses suggestions. Une tâche
programmée ou une étape de workflow menée par Gemini avec Internet produit un
texte qui part dans une pièce, un email, Slack ou Drive, sans suggestions,
parfois vers des tiers. C'est le cas aujourd'hui.

**Règle.** Dans une tâche programmée et dans une étape de workflow, Gemini ne
cherche pas sur Google. Le chat ne change pas.

- Un seul point de décision : `ChatController::runSend`, là où
  `$nativeWebSearch` est calculé, quand le tour est sans personne
  (`$unattended` : tâche programmée ou étape de workflow) et que le modèle qui
  répond est Gemini — LLM de secours compris (la bascule de
  `retryStreamWithFallback` applique la même règle au modèle de secours). Rien
  d'autre dans MIA n'allume la recherche Google (vérifié : ni `WorkflowAi`, ni
  la mémoire, ni le planificateur).
- Le modèle est prévenu, comme pour un modèle sans recherche : note au prompt
  système (« pas de recherche Internet ici : dis-le, ne réponds pas de mémoire
  comme si tu avais vérifié en ligne ») et ligne `[connecteurs]` au journal.
- Mon choix : vaut pour toute exécution d'une tâche ou d'une étape, qu'elle
  parte seule, par « Exécuter maintenant » ou par un essai — une règle unique
  s'explique mieux qu'une exception.
- Mon choix : les écrans le disent avant qu'on s'en étonne. Formulaire d'une
  tâche programmée : sous la source Internet, une ligne « Avec Gemini, la tâche
  ne cherche pas sur Internet : choisissez un autre modèle pour qu'elle le
  fasse. » quand le modèle effectif est Gemini. Workflow : un point « À régler »
  de niveau avertissement sur l'étape (pas bloquant).
- Guides (`GUIDE-UTILISATEUR.md`, `GUIDE-CREATEUR.md`, pages `docs/user/` des
  tâches et des workflows) : « Avec Gemini, les tâches programmées et les
  workflows ne cherchent pas sur Internet. »
