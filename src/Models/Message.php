<?php

declare(strict_types=1);

class Message
{
    /**
     * Créations riches portées par files_json — jamais supprimées par
     * deleteLastAssistant, affichées en carte, partageables.
     */
    public const RICH_TYPES = ['html_page', 'map_route', 'video_file', 'slide_deck'];

    /**
     * Motif des images générées en markdown — PARTAGÉ par extractGeneratedImages()
     * et neutraliserImages() : deux exemplaires laisseraient l'élagage rater
     * exactement ce que la galerie affiche (ou l'inverse).
     */
    private const MOTIF_IMAGE_GENEREE = '/!\[([^\]]*)\]\((\/assets\/img\/generated\/[^)\s]+)\)/u';

    /**
     * Marqueurs posés par l'élagage (/admin/pruning).
     * INVARIANT : aucun des deux ne doit matcher creationPredicateSql(), sinon
     * chaque élagage ré-élaguerait les mêmes lignes et le compteur d'éligibles
     * ne tomberait jamais à zéro. Vrai par construction (pas de
     * `](/assets/img/generated/`), figé par tests/Unit/PruningTest.php.
     */
    public const MARQUEUR_CREATION = '🗑 Création élaguée le %s — le fichier et le lien de partage ont été supprimés.';
    public const MARQUEUR_IMAGE    = '*🗑 Image élaguée le %s*';

    /**
     * Bornes de la trace d'actions (actions_json, migration 064) — partagées
     * par normalizeActions() (persistance) et ChatController::traceAction()
     * (collecte live) : le flux SSE et la base racontent la même histoire.
     */
    public const ACTIONS_MAX       = 40;
    public const ACTION_LABEL_MAX  = 80;
    public const ACTION_DETAIL_MAX = 120;

    /**
     * Début du message persisté par GammaService::summarizeResultMessage
     * (toujours en français) : la galerie « Mes créations » le repère.
     */
    public const GAMMA_RESULT_PREFIX = 'Présentation Gamma prête : [« ';

    /**
     * $files : tableau de ['name','type','extracted','path'] — 0, 1 ou plusieurs fichiers.
     * $llmProvider / $llmModel : trace du LLM (ou outil) ayant généré la réponse — pour
     * messages assistant uniquement, NULL sinon.
     */
    public static function create(
        int $conversationId,
        string $role,
        string $content,
        array $files = [],
        ?string $llmProvider = null,
        ?string $llmModel = null,
        ?int $responseMs = null
    ): array {
        $db = Database::getInstance();

        $fileName      = null;
        $fileType      = null;
        $fileExtracted = null;
        $filesJson     = null;

        if (count($files) === 1) {
            $fileName      = $files[0]['name']      ?? null;
            $fileType      = $files[0]['type']       ?? null;
            $fileExtracted = $files[0]['extracted']  ?? null;
            $filesJson     = json_encode($files);
        } elseif (count($files) > 1) {
            $filesJson = json_encode($files);
        }

        $db->prepare(
            'INSERT INTO messages
             (conversation_id, role, llm_provider, llm_model, response_ms, content, file_name, file_type, file_extracted, files_json)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $conversationId, $role,
            $llmProvider !== null && $llmProvider !== '' ? $llmProvider : null,
            $llmModel    !== null && $llmModel    !== '' ? $llmModel    : null,
            $responseMs,
            $content,
            $fileName, $fileType, $fileExtracted, $filesJson,
        ]);

        return self::findById((int)$db->lastInsertId());
    }

    /**
     * Normalise une trace d'actions avant persistance : entrées invalides
     * écartées, textes bornés, nombre plafonné (les PREMIÈRES entrées sont
     * conservées — la fin d'une longue boucle d'outils est moins parlante que
     * son déclenchement). Pure, testée sans base.
     * La clé d'icône (`i`, posée par ChatController::traceAction pour le flux
     * live) est volontairement ÉCARTÉE : elle se redéduit du type au rendu
     * (ChatController::withActionIcons), si bien qu'un jeu d'icônes qui évolue
     * profite aussi aux messages déjà enregistrés.
     */
    public static function normalizeActions(array $actions): array
    {
        $clean = [];
        foreach ($actions as $a) {
            if (!is_array($a)) {
                continue;
            }
            $type  = trim((string)($a['t'] ?? ''));
            $label = trim((string)($a['l'] ?? ''));
            if ($type === '' || $label === '') {
                continue;
            }
            $entry = [
                't'  => mb_substr($type, 0, 40),
                'l'  => mb_substr($label, 0, self::ACTION_LABEL_MAX),
                'ok' => !array_key_exists('ok', $a) || (bool)$a['ok'],
            ];
            $detail = trim((string)($a['d'] ?? ''));
            if ($detail !== '') {
                $entry['d'] = mb_substr($detail, 0, self::ACTION_DETAIL_MAX);
            }
            $clean[] = $entry;
            if (count($clean) >= self::ACTIONS_MAX) {
                break;
            }
        }
        return $clean;
    }

    /**
     * Traces d'actions de plusieurs messages d'une conversation (journal d'une
     * exécution de workflow). @return array<int, list<array>> id → trace normalisée
     */
    public static function actionsFor(int $convId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $stmt = Database::getInstance()->prepare(
            'SELECT id, actions_json FROM messages WHERE conversation_id = ? AND actions_json IS NOT NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute(array_merge([$convId], $ids));
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $decoded = json_decode((string)$row['actions_json'], true);
            if (is_array($decoded)) {
                $out[(int)$row['id']] = self::normalizeActions($decoded);
            }
        }
        return $out;
    }

    /** Persiste la trace d'actions d'un message assistant (no-op si vide). */
    public static function setActions(int $messageId, array $actions): void
    {
        $clean = self::normalizeActions($actions);
        if ($clean === []) {
            return;
        }
        Database::getInstance()->prepare('UPDATE messages SET actions_json = ? WHERE id = ?')
            ->execute([json_encode($clean, JSON_UNESCAPED_UNICODE), $messageId]);
    }

    /**
     * Remplace les fichiers joints d'un message (`files_json` seul : les
     * colonnes historiques ne sont lues qu'en son absence). Sert aux pièces
     * jointes de l'email qui lance un workflow, jointes à l'étape qui le lit
     * au moment de son tour (WorkflowEventFiles).
     */
    public static function setFiles(int $messageId, array $files): void
    {
        Database::getInstance()->prepare('UPDATE messages SET files_json = ? WHERE id = ?')
            ->execute([$files === [] ? null : json_encode(array_values($files), JSON_INVALID_UTF8_SUBSTITUTE), $messageId]);
    }

    /**
     * Persiste l'état « agent » d'un message assistant (plan de travail,
     * possibilité de poursuivre) — no-op si vide. Le contenu est déjà
     * normalisé par l'appelant (PlanTools::normalize).
     */
    public static function setAgent(int $messageId, array $agent): void
    {
        $agent = array_filter($agent, static fn($v): bool => $v !== null && $v !== [] && $v !== '');
        if ($agent === []) {
            return;
        }
        // Un octet illisible (titre d'une page mal encodée…) est remplacé :
        // sans ce drapeau, json_encode rendait false et l'état entier partait.
        Database::getInstance()->prepare('UPDATE messages SET agent_json = ? WHERE id = ?')
            ->execute([json_encode($agent, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $messageId]);
    }

    /**
     * Plan de travail et raison de poursuivre d'une réponse, mis à jour après
     * coup (une carte de la réponse vient d'être tranchée, PlanTools::afterCards)
     * SANS toucher au reste de son état « agent » (suggestion, offre, tables) :
     * JSON_SET fusionne, un état illisible repart de {}. `$suite` null = plus
     * rien à poursuivre.
     */
    public static function setPlan(int $messageId, array $plan, ?string $suite): void
    {
        Database::getInstance()->prepare(
            "UPDATE messages SET agent_json = JSON_SET(IF(JSON_VALID(agent_json), agent_json, '{}'),"
            . " '$.plan', CAST(? AS JSON), '$.suite', ?) WHERE id = ? AND role = 'assistant'"
        )->execute([json_encode($plan, JSON_UNESCAPED_UNICODE), $suite, $messageId]);
    }

    /**
     * Garde la suggestion de suite calculée pour une réponse (chaîne vide =
     * « aucune suite ») DANS son état « agent », sans toucher au plan ni à la
     * raison de poursuivre : JSON_SET fusionne, un état illisible repart de {}.
     */
    public static function setSuggestion(int $messageId, string $suggestion): void
    {
        Database::getInstance()->prepare(
            "UPDATE messages SET agent_json = JSON_SET(IF(JSON_VALID(agent_json), agent_json, '{}'), '$.suggestion', ?)"
            . " WHERE id = ? AND role = 'assistant'"
        )->execute([$suggestion, $messageId]);
    }

    /**
     * Sources web de la réponse (`agent_json.web` : citées, trouvées, tâche de
     * complétion en cours) SANS toucher au reste de l'état « agent » : JSON_SET
     * fusionne, un état illisible repart de {}.
     *
     * @param array<string, mixed> $web
     */
    public static function setWeb(int $messageId, array $web): void
    {
        Database::getInstance()->prepare(
            "UPDATE messages SET agent_json = JSON_SET(IF(JSON_VALID(agent_json), agent_json, '{}'),"
            . " '$.web', CAST(? AS JSON)) WHERE id = ? AND role = 'assistant'"
        )->execute([json_encode($web, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $messageId]);
    }

    /**
     * Sources web gardées d'une ligne `messages`, ou null (message d'avant,
     * réponse sans recherche, fournisseur « en direct seulement »).
     *
     * @return array<string, mixed>|null
     */
    public static function webOf(array $row): ?array
    {
        $web = self::agentOf($row)['web'] ?? null;
        return is_array($web) && isset($web['sources']) && is_array($web['sources']) && array_is_list($web['sources']) ? $web : null;
    }

    /**
     * État de la réalisation d'une « Version soignée » (NativeDeckRun) DANS
     * l'état « agent » du message d'attente : JSON_SET fusionne, le reste de
     * l'état (suggestion…) est gardé ; un état illisible repart de {}.
     *
     * @param array<string, mixed> $run
     */
    public static function setRun(int $messageId, array $run): void
    {
        Database::getInstance()->prepare(
            "UPDATE messages SET agent_json = JSON_SET(IF(JSON_VALID(agent_json), agent_json, '{}'), '$.progress', CAST(? AS JSON))"
            . " WHERE id = ? AND role = 'assistant'"
        )->execute([json_encode($run, JSON_UNESCAPED_UNICODE), $messageId]);
    }

    /**
     * Réponses d'une conversation qui nomment des tables de travail (état
     * « agent », clé `tables`) — lecture LÉGÈRE : ni contenu ni pièces
     * jointes. Sert à remettre à jour, après un renommage ou une suppression,
     * la ligne « Voir » des réponses déjà affichées (WorkTableView).
     *
     * @return list<array{id: int|string, role: string, agent_json: string}>
     */
    public static function withTableRefs(int $conversationId): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT id, role, agent_json FROM messages"
            . " WHERE conversation_id = ? AND role = 'assistant' AND agent_json LIKE '%\"tables\"%'"
            . " ORDER BY id"
        );
        $stmt->execute([$conversationId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Job de la réalisation, connu après l'enfilage : seul ce champ est
     * écrit — un job déjà fini ne voit pas son état ramené à « en cours ».
     */
    public static function setRunJob(int $messageId, int $jobId): void
    {
        Database::getInstance()->prepare(
            "UPDATE messages SET agent_json = JSON_SET(agent_json, '$.progress.job_id', CAST(? AS UNSIGNED))"
            . " WHERE id = ? AND role = 'assistant' AND JSON_VALID(agent_json) AND JSON_CONTAINS_PATH(agent_json, 'one', '$.progress')"
        )->execute([$jobId, $messageId]);
    }

    /**
     * Derniers messages d'une conversation, du plus ancien au plus récent,
     * pour la suggestion de suite : contenu borné, types et noms des fichiers
     * lus par MySQL (jamais le base64 d'une pièce jointe), âge calculé par la
     * base (jamais comparé à l'horloge de PHP).
     *
     * @return list<array<string, mixed>>
     */
    public static function recentForSuggestion(int $conversationId, int $limit): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT id, role, LEFT(content, 12000) AS content, llm_provider, agent_json, file_type,"
            . " TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sec,"
            . " IF(JSON_VALID(files_json), JSON_EXTRACT(files_json, '$[*].type'), NULL) AS file_types,"
            . " IF(JSON_VALID(files_json), JSON_EXTRACT(files_json, '$[*].name'), NULL) AS file_names"
            . ' FROM messages WHERE conversation_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(20, $limit))
        );
        $stmt->execute([$conversationId]);
        return array_reverse($stmt->fetchAll());
    }

    /**
     * Lecture LÉGÈRE pour l'apprentissage de la mémoire (MemoryLearner) : les
     * `$limit` derniers messages après `$afterId`, dans l'ordre, sans fichiers
     * ni trace — seulement le rôle et le début du texte. `last_id` = dernier
     * message de la conversation, pour avancer le repère au-delà de ce qui
     * n'est pas relu.
     *
     * @return array{messages: list<array{id:int, role:string, content:string, length:int}>, last_id:int}
     */
    public static function sinceForMemory(int $conversationId, int $afterId, int $limit): array
    {
        $db   = Database::getInstance();
        $stmt = $db->prepare(
            'SELECT id, role, LEFT(content, 4000) AS content, CHAR_LENGTH(content) AS length
               FROM messages WHERE conversation_id = ? AND id > ?
              ORDER BY id DESC LIMIT ' . max(1, min(200, $limit))
        );
        $stmt->execute([$conversationId, $afterId]);
        $rows = array_reverse($stmt->fetchAll() ?: []);
        $last = $db->prepare('SELECT MAX(id) FROM messages WHERE conversation_id = ?');
        $last->execute([$conversationId]);

        return [
            'messages' => array_map(static fn(array $r): array => [
                'id'      => (int)$r['id'],
                'role'    => (string)$r['role'],
                'content' => (string)$r['content'],
                'length'  => (int)$r['length'],
            ], $rows),
            'last_id'  => (int)($last->fetchColumn() ?: 0),
        ];
    }

    /** État « agent » décodé d'une ligne `messages` (tableau vide sinon). */
    public static function agentOf(array $row): array
    {
        if (empty($row['agent_json'])) {
            return [];
        }
        $decoded = json_decode((string)$row['agent_json'], true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function findById(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM messages WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public static function forConversation(int $conversationId): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT * FROM messages WHERE conversation_id = ? ORDER BY created_at ASC'
        );
        $stmt->execute([$conversationId]);
        return $stmt->fetchAll();
    }

    public static function updateTokens(int $id, int $tokens): void
    {
        Database::getInstance()->prepare('UPDATE messages SET tokens_used=? WHERE id=?')
            ->execute([$tokens, $id]);
    }

    /**
     * Délai avant le premier mot de la réponse (ms, migration 117). Mesure de
     * suivi : un échec d'écriture ne fait jamais échouer le tour.
     */
    public static function setFirstTokenMs(int $id, int $ms): void
    {
        try {
            Database::getInstance()->prepare('UPDATE messages SET first_token_ms=? WHERE id=?')
                ->execute([max(0, $ms), $id]);
        } catch (\Throwable $e) {
            error_log('[Mesures] délai avant le premier mot du message ' . $id . ' : ' . $e->getMessage());
        }
    }

    /**
     * Remplace le contenu d'un message (édition visuelle d'une page HTML générée).
     * Les contrôles d'accès (propriété, type de message) sont faits par l'appelant.
     */
    public static function updateContent(int $id, string $content): void
    {
        Database::getInstance()->prepare('UPDATE messages SET content=? WHERE id=?')
            ->execute([$content, $id]);
    }

    /**
     * Supprime le(s) message(s) assistant situés APRÈS le dernier message
     * utilisateur (cible du "Regénérer"). Position-aware : si la conversation
     * se termine par un message utilisateur (réponse jamais persistée suite à
     * un timeout ou une coupure), rien n'est supprimé — la réponse du tour
     * précédent est préservée. Rend le retry automatique côté client sûr.
     *
     * Les CRÉATIONS riches (page HTML, carte, vidéo, deck) ne sont JAMAIS
     * supprimées : « Regénérer » rejoue une réponse texte — emporter une
     * création coûteuse postérieure au dernier message user (ex. « Regénérer »
     * cliqué sous la bulle de résumé d'une itération de page) la détruirait
     * sans pouvoir la reproduire.
     */
    public static function deleteLastAssistant(int $conversationId): void
    {
        $ids = self::lastAnswerIds($conversationId);
        if ($ids === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        Database::getInstance()->prepare("DELETE FROM messages WHERE id IN ($in)")->execute($ids);
    }

    /**
     * Réponses que deleteLastAssistant() supprimerait : les messages assistant
     * postérieurs au dernier message utilisateur, hors créations (image, page,
     * présentation…). La régénération clôt d'abord leurs cartes en attente.
     *
     * @return list<int>
     */
    public static function lastAnswerIds(int $conversationId): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT * FROM messages
             WHERE conversation_id = ? AND role = "assistant"
               AND id > (
                   SELECT last_user_id FROM (
                       SELECT COALESCE(MAX(id), 0) AS last_user_id
                       FROM messages
                       WHERE conversation_id = ? AND role = "user"
                   ) AS t
               )'
        );
        $stmt->execute([$conversationId, $conversationId]);

        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!in_array(self::creationType($row), self::RICH_TYPES, true)) {
                $ids[] = (int)$row['id'];
            }
        }
        return $ids;
    }

    /**
     * Dernière réponse assistant POSTÉRIEURE au dernier message utilisateur —
     * celle que « Regénérer » remplace (même sélection que deleteLastAssistant).
     * Null si la conversation se termine par une demande sans réponse.
     */
    public static function lastAnswer(int $conversationId): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT * FROM messages
             WHERE conversation_id = ? AND role = "assistant"
               AND id > (
                   SELECT last_user_id FROM (
                       SELECT COALESCE(MAX(id), 0) AS last_user_id
                       FROM messages
                       WHERE conversation_id = ? AND role = "user"
                   ) AS t
               )
             ORDER BY id DESC
             LIMIT 1'
        );
        $stmt->execute([$conversationId, $conversationId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Dernier message utilisateur d'une conversation (la demande à rejouer). */
    public static function lastUserMessage(int $conversationId): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT * FROM messages WHERE conversation_id = ? AND role = "user" ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$conversationId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Réponse produite par l'OUTIL IMAGE (ChatController::runImagine) : une
     * image générée seule, suivie au plus du « *Prompt enrichi : …* » que pose
     * le fournisseur. « Regénérer » la rejoue en génération d'image — le LLM de
     * la conversation, lui, ne sait que rédiger. Une image noyée dans de la
     * prose (chemin function-calling `generer_image`) n'en est pas une : sa
     * régénération reste une réponse de chat. Pure.
     */
    public static function isImageToolAnswer(array $msg): bool
    {
        if (($msg['role'] ?? '') !== 'assistant') {
            return false;
        }
        return preg_match(
            '/^\s*!\[[^\]]*\]\(\/assets\/img\/generated\/[^)\s]+\)\s*(?:\*Prompt enrichi : [\s\S]*\*\s*)?$/u',
            (string)($msg['content'] ?? '')
        ) === 1;
    }

    /**
     * Type de création partageable porté par un message :
     * 'html_page' | 'map_route' | 'video_file' | 'slide_deck' | 'generated_image' | null.
     * Détection : files_json, puis file_type legacy (mono-fichier), puis
     * message image-only (markdown seul pointant une image générée).
     */
    public static function creationType(array $msg): ?string
    {
        $richTypes = self::RICH_TYPES;

        $files = [];
        if (!empty($msg['files_json'])) {
            $decoded = json_decode((string)$msg['files_json'], true);
            $files   = is_array($decoded) ? $decoded : [];
        }
        foreach ($files as $file) {
            $t = (string)($file['type'] ?? '');
            if (in_array($t, $richTypes, true)) {
                return $t;
            }
        }

        $legacyType = (string)($msg['file_type'] ?? '');
        if (in_array($legacyType, $richTypes, true)) {
            return $legacyType;
        }

        if (self::generatedImageUrl($msg) !== null) {
            return 'generated_image';
        }

        return null;
    }

    /**
     * URL de l'image générée si le message est "image seule" (même détection
     * que le partial message.php : uniquement une image markdown), restreinte
     * aux fichiers produits par MIA (/assets/img/generated/).
     */
    public static function generatedImageUrl(array $msg): ?string
    {
        $content = (string)($msg['content'] ?? '');
        if (preg_match('/^\s*!\[[^\]]*\]\((\/assets\/img\/generated\/[^)\s]+)\)\s*$/u', $content, $m) === 1) {
            return html_entity_decode((string)$m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return null;
    }

    /**
     * TOUTES les images générées présentes dans un contenu markdown, y compris
     * celles suivies d'un « *Prompt enrichi : …* » ou noyées dans de la prose
     * (chemin function-calling `generer_image`). NE remplace PAS
     * generatedImageUrl() — la détection stricte « image seule » reste la règle
     * du partage ; celle-ci sert la galerie « Mes créations ».
     * Retour : [['url' => ..., 'alt' => ...], ...] dédupliqué par URL,
     * restreint à /assets/img/generated/ (jamais d'URL tierce).
     */
    public static function extractGeneratedImages(string $content): array
    {
        if (preg_match_all(self::MOTIF_IMAGE_GENEREE, $content, $m, PREG_SET_ORDER) === 0) {
            return [];
        }
        $images = [];
        $seen   = [];
        foreach ($m as $match) {
            $url = html_entity_decode((string)$match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $images[]   = ['url' => $url, 'alt' => trim((string)$match[1])];
        }
        return $images;
    }

    /**
     * Cartes de la galerie sans image répétée : une même image montrée par
     * deux messages (l'image générée, puis le livrable d'un workflow qui la
     * reprend) n'a qu'une carte — celle qui se partage, sinon la première.
     * L'ordre des autres cartes est gardé.
     *
     * @param list<array> $cards
     * @return list<array>
     */
    public static function withoutRepeatedImages(array $cards): array
    {
        $out = [];
        $at = [];
        foreach ($cards as $card) {
            $url = ($card['type'] ?? '') === 'generated_image' ? (string)($card['url'] ?? '') : '';
            if ($url === '') {
                $out[] = $card;
                continue;
            }
            if (!isset($at[$url])) {
                $at[$url] = count($out);
                $out[] = $card;
            } elseif (!empty($card['shareable']) && empty($out[$at[$url]]['shareable'])) {
                $out[$at[$url]] = $card;
            }
        }
        return $out;
    }

    /** Titre d'un document HTML généré (balise <title>), borné, null si absent. */
    public static function extractHtmlTitle(string $html): ?string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/isu', $html, $m) !== 1) {
            return null;
        }
        $title = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = trim((string)preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            return null;
        }
        return mb_substr($title, 0, 150);
    }

    /**
     * Champ "title" racine d'un contenu JSON (spec de deck ou d'itinéraire),
     * tolérant au JSON TRONQUÉ par le LEFT() SQL de creationsForUser :
     * décodage complet d'abord, sinon regex sur le début du document.
     */
    public static function extractJsonTitle(string $json): ?string
    {
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            $title = trim((string)($decoded['title'] ?? ''));
            return $title !== '' ? mb_substr($title, 0, 150) : null;
        }
        if (preg_match('/"title"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/u', $json, $m) === 1) {
            $title = json_decode('"' . $m[1] . '"');
            $title = is_string($title) ? trim($title) : '';
            return $title !== '' ? mb_substr($title, 0, 150) : null;
        }
        return null;
    }

    /**
     * Créations de l'utilisateur toutes conversations confondues (galerie
     * « Mes créations ») : messages assistant porteurs d'un type riche
     * (files_json/file_type) OU d'au moins une image générée dans le contenu.
     * Colonnes volontairement BORNÉES par LEFT() — files_json assistant est
     * minuscule (les uploads base64 de 20 Mo sont côté user) et 16 Ko de
     * contenu suffisent au titre (<title>, "title" JSON) comme aux images
     * markdown ; conséquences des troncatures : deck > 16 Ko → titre par regex
     * sans compteur de slides, image au-delà de 16 Ko de prose → absente
     * (cas rares, assumés). Cap dur à $limit lignes, plus récentes d'abord.
     */
    public static function creationsForUser(int $userId, int $limit = 1000): array
    {
        $db    = Database::getInstance();
        $limit = max(1, (int)$limit);

        $stmt = $db->prepare(
            'SELECT m.id, m.conversation_id, m.role, m.created_at, m.file_type,
                    LEFT(m.files_json, 600) AS files_json,
                    LEFT(m.content, 16000)  AS content,
                    c.title                 AS conversation_title,
                    cs.token                AS share_token
             FROM messages m
             JOIN conversations c        ON c.id = m.conversation_id AND c.user_id = ?
             LEFT JOIN creation_shares cs ON cs.message_id = m.id
             WHERE ' . self::creationPredicateSql('m') . '
             ORDER BY m.created_at DESC, m.id DESC
             LIMIT ' . $limit
        );
        $stmt->execute([$userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Versions soignées de l'utilisateur (galerie « Mes créations ») : messages
     * qui annoncent un fichier réalisé par un modèle (présentation ou classeur,
     * lien `/chat/{id}/presentation/{jeton}`) ou une présentation Gamma.
     *
     * Volontairement HORS de creationPredicateSql : ces messages n'ont ni
     * média sous /assets ni type riche à neutraliser — le fichier d'un modèle
     * vit sa propre durée (NativeDeckStore::RETENTION_DAYS), celui de Gamma
     * chez Gamma. Les mêler à l'élagage laisserait des messages éligibles
     * qu'aucune neutralisation ne ferait sortir du prédicat.
     */
    public static function polishedForUser(int $userId, int $limit = 500): array
    {
        $limit = max(1, (int)$limit);
        $stmt  = Database::getInstance()->prepare(
            "SELECT m.id, m.conversation_id, m.created_at,
                    LEFT(m.content, 4000) AS content,
                    IF(JSON_VALID(m.agent_json),
                       JSON_UNQUOTE(JSON_EXTRACT(m.agent_json, '$.progress.model')), NULL) AS run_model,
                    c.title AS conversation_title
             FROM messages m
             JOIN conversations c ON c.id = m.conversation_id AND c.user_id = ?
             WHERE m.role = 'assistant'
               AND (m.content LIKE '%](/chat/%/presentation/%'
                    OR m.content LIKE ?)
             ORDER BY m.created_at DESC, m.id DESC
             LIMIT " . $limit
        );
        $stmt->execute([$userId, '%' . self::GAMMA_RESULT_PREFIX . '%']);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fichiers réalisés par un modèle annoncés dans un message de CETTE
     * conversation : `[nom](/chat/{conv}/presentation/{jeton})`. Un lien vers
     * une autre conversation est ignoré (le téléchargement le refuserait). Pure.
     *
     * @return list<array{token: string, label: string, url: string}>
     */
    public static function nativeFileLinks(string $content, int $convId): array
    {
        preg_match_all('#\[([^\]\n]*)\]\(/chat/(\d+)/presentation/([0-9a-f]{32})\)#u', $content, $all, PREG_SET_ORDER);
        $out  = [];
        $seen = [];
        foreach ($all as $m) {
            if ((int)$m[2] !== $convId || isset($seen[$m[3]])) {
                continue;
            }
            $seen[$m[3]] = true;
            $out[] = [
                'token' => $m[3],
                'label' => trim($m[1]),
                'url'   => '/chat/' . $convId . '/presentation/' . $m[3],
            ];
        }

        return $out;
    }

    /**
     * Présentation Gamma annoncée par un message (titre, lien gamma.app, lien
     * d'export PDF ou PowerPoint). Seuls des liens https sont retenus. Pure.
     *
     * @return array{title: string, url: string, export: string, export_ext: string}|null
     */
    public static function gammaResult(string $content): ?array
    {
        $prefix = preg_quote(self::GAMMA_RESULT_PREFIX, '#');
        if (preg_match('#' . $prefix . '(.+?) »\]\((https://[^)\s]+)\)#u', $content, $m) !== 1) {
            return null;
        }
        $export = '';
        $ext    = '';
        if (preg_match('#\]\((https://[^)\s]+)\) \(lien valable#u', $content, $e) === 1) {
            $export = $e[1];
            $path   = (string)parse_url($export, PHP_URL_PATH);
            $guess  = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
            $ext    = in_array($guess, ['pdf', 'pptx'], true) ? $guess : '';
        }

        return [
            'title'      => mb_substr(trim($m[1]), 0, 150),
            'url'        => $m[2],
            'export'     => $export,
            'export_ext' => $ext,
        ];
    }

    /**
     * Prédicat SQL « ce message porte une création » — SOURCE UNIQUE, partagée
     * par la galerie « Mes créations » et par l'élagage (/admin/pruning).
     *
     * Recopié, il dériverait : un type ajouté à RICH_TYPES sortirait de la
     * galerie sans sortir de l'élagage — ou l'inverse, bien pire : une création
     * élaguée mais toujours listée, avec un bouton « Ouvrir » qui ne mène nulle
     * part. Aucun paramètre lié : tout vient de constantes de classe.
     */
    public static function creationPredicateSql(string $alias = 'm'): string
    {
        $marqueurs = [];
        foreach (self::RICH_TYPES as $type) {
            $marqueurs[] = $alias . '.files_json LIKE \'%"type":"' . $type . '"%\'';
        }

        return $alias . ".role = 'assistant'\n               AND ( "
            . implode("\n                  OR ", $marqueurs)
            . "\n                  OR " . $alias . ".file_type IN ('" . implode("','", self::RICH_TYPES) . "')"
            . "\n                  OR " . $alias . ".content LIKE '%](/assets/img/generated/%' )";
    }

    /** Marqueur de création élaguée, daté du jour (format FR). */
    public static function marqueurCreation(?string $jour = null): string
    {
        return sprintf(self::MARQUEUR_CREATION, Format::dateFr($jour ?? date('Y-m-d')));
    }

    /**
     * Remplace CHAQUE image générée d'un contenu par un marqueur inline, en
     * laissant la prose intacte : ces messages (chemin function-calling
     * `generer_image`) portent une vraie réponse rédigée en plus des images —
     * tout remplacer créerait exactement le trou qu'on veut éviter.
     *
     * Ne traite que le markdown : les <img src> d'une page illustrée vivent
     * dans un message html_page, remplacé en entier par le marqueur de création.
     * Idempotente : rejouée, elle ne change plus rien (le marqueur ne contient
     * plus d'image markdown).
     */
    public static function neutraliserImages(string $content, ?string $jour = null): string
    {
        $marqueur = sprintf(self::MARQUEUR_IMAGE, Format::dateFr($jour ?? date('Y-m-d')));

        // Callback plutôt qu'une chaîne de remplacement : le marqueur est du
        // texte libre, un `$` ou un `\` y serait interprété comme une référence
        // de capture. Rien à échapper, donc rien à oublier d'échapper.
        return (string)preg_replace_callback(
            self::MOTIF_IMAGE_GENEREE,
            static fn(array $m): string => $marqueur,
            $content
        );
    }
}
