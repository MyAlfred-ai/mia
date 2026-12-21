<?php

declare(strict_types=1);

/**
 * Relecture d'un message Slack avant sa publication — SOURCE UNIQUE.
 *
 * LE PROBLÈME RÉSOLU. La carte d'approbation d'un message Slack montrait le
 * canal, cinq lignes d'avertissement et un extrait de 280 caractères replié
 * derrière « Aperçu du contenu », en mrkdwn brut (astérisques, `<url|libellé>`).
 * Or c'est un message qui part RÉELLEMENT, aussitôt visible de tout le canal,
 * sans retour possible : c'est précisément celui qu'on veut relire en entier
 * — et corriger d'un mot sans redemander à l'assistant une nouvelle carte.
 *
 * DÉSORMAIS la carte porte un bloc `slack` (cf. block()) : le message tel que
 * Slack l'affichera — où il part (canal, personne, fil), le texte mis en forme
 * par SlackMrkdwn::toHtml, les fichiers joints — modifiable en place, comme la
 * carte d'un email (MailDraftReview) :
 *  - PUBLIER (ou ENVOYER, pour un message direct) : décision `approve`, le
 *    message part, d'un clic — c'est le geste qu'on attend de cette carte ;
 *  - MODIFIER à la main, directement dans le message affiché ;
 *  - AMÉLIORER par le modèle, sur les MÊMES préréglages que l'email (plus
 *    court, plus formel…) ou une consigne libre ;
 *  - ABANDONNER.
 * La destination ne se change pas ici : elle a été résolue (canal existant,
 * personne identifiée), et dans un workflow elle est imposée par la brique.
 *
 * Chaque révision est ENREGISTRÉE dans l'action en attente avant d'être
 * affichée (DrivePendingAction::updatePending) : « Publier » publie la
 * dernière version relue, et un rechargement de page la retrouve.
 *
 * Le texte stocké reste du mrkdwn (ce que `postMessage` publie, sans
 * reconversion). L'éditeur, lui, rend du Markdown — la forme que le modèle
 * écrit —, converti UNE fois par SlackMrkdwn::toMrkdwn (cf. applyEdit) ; un
 * texte qu'on n'a pas touché n'est jamais reconverti.
 *
 * Tout ici est PUR : aucune requête, aucun réseau. L'appel au modèle vit dans
 * ChatController (reviseSlackDraft, improveSlackDraft).
 */
final class SlackDraftReview
{
    public const TOOL = 'envoyer_message_slack';

    /**
     * Texte gardé dans l'aperçu, en OCTETS : `preview_json` est un TEXT MySQL
     * (64 Ko) et l'aperçu porte aussi le rendu HTML et le Markdown — compter
     * en caractères laisserait un message d'émojis déborder de la colonne, et
     * la carte ne serait jamais créée. Au-delà, seul l'APERÇU est raccourci :
     * le message publié reste entier.
     */
    public const TEXTE_APERCU_MAX = 12000;

    /** Au-delà (octets), ni rendu ni Markdown joints : le texte brut suffit à relire, et il n'est plus modifiable ici. */
    public const TEXTE_RICHE_MAX = 10000;

    public static function isSlackTool(string $tool): bool
    {
        return $tool === self::TOOL;
    }

    // =====================================================================
    // Bloc `slack` de l'aperçu (carte de relecture)
    // =====================================================================

    /**
     * Le message tel qu'il sera publié, pour la carte. `texte_html` vient de
     * SlackMrkdwn::toHtml (sûr par construction, injectable tel quel) ;
     * `texte_md` est la forme Markdown du même texte (version précédente,
     * amélioration). Vides quand le texte est trop long pour être relu ici.
     *
     * @return array{destination:string,direct:bool,fil:bool,texte:string,texte_md:string,texte_html:string,tronque:bool,modifiable:bool,fichiers:list<string>,presets:list<array{key:string,label:string}>,version:int,revision:string}
     */
    public static function block(array $args): array
    {
        $personne = UserSlackService::personDisplay((string)($args['personne'] ?? ''));
        $canal    = UserSlackService::channelDisplay((string)($args['canal'] ?? ''));
        $texte    = trim(str_replace(["\r\n", "\r"], "\n", (string)($args['texte'] ?? '')));
        $tronque  = strlen($texte) > self::TEXTE_APERCU_MAX;
        $riche    = !$tronque && strlen($texte) <= self::TEXTE_RICHE_MAX;

        return [
            'destination' => $personne !== '' ? $personne : $canal,
            'direct'      => $personne !== '',
            'fil'         => trim((string)($args['repondre_a'] ?? '')) !== '',
            'texte'       => $tronque ? mb_strcut($texte, 0, self::TEXTE_APERCU_MAX, 'UTF-8') : $texte,
            'texte_md'    => $riche ? SlackMrkdwn::toMarkdown($texte) : '',
            'texte_html'  => $riche ? SlackMrkdwn::toHtml($texte) : '',
            'tronque'     => $tronque,
            'modifiable'  => $riche,
            'fichiers'    => self::fileNames($args),
            'presets'     => MailDraftReview::presetsForClient(),
            'version'     => 1,
            'revision'    => '',
        ];
    }

    /** Fichiers joints par un workflow (références posées par le serveur) : leurs noms. @return list<string> */
    public static function fileNames(array $args): array
    {
        $noms = [];
        foreach ((array)($args[WorkflowDeliveries::ATTACH_KEY] ?? []) as $ref) {
            if (is_array($ref) && trim((string)($ref['name'] ?? '')) !== '') {
                $noms[] = trim((string)$ref['name']);
            }
        }
        return $noms;
    }

    /**
     * Numérote la révision (cf. MailDraftReview::withRevision) : l'aperçu
     * recalculé repart de la version 1, c'est l'aperçu PRÉCÉDENT qui porte le
     * compte.
     */
    public static function withRevision(array $preview, ?array $previous, string $note): array
    {
        if (!isset($preview['slack']) || !is_array($preview['slack'])) {
            return $preview;
        }
        $preview['slack']['version']  = (int)($previous['slack']['version'] ?? 1) + 1;
        $preview['slack']['revision'] = $note;
        return $preview;
    }

    // =====================================================================
    // Modification à la main
    // =====================================================================

    /**
     * Applique le texte de l'éditeur (Markdown, `texte` du POST) aux arguments
     * de l'outil : converti UNE fois en mrkdwn, comme le texte du modèle dans
     * le handler. Un `texte` absent est inchangé. Seul le texte change :
     * destination, fil et fichiers joints restent ceux de la carte.
     *
     * @throws \RuntimeException message pour l'utilisateur (affiché dans la carte)
     */
    public static function applyEdit(array $args, array $post): array
    {
        if (!array_key_exists('texte', $post)) {
            return $args;
        }
        $md = MailDraftReview::normalizeBody((string)$post['texte']);
        return self::withText($args, $md);
    }

    /**
     * Pose un texte Markdown (édité ou réécrit par MIA) dans les arguments,
     * converti en mrkdwn et contrôlé comme à la publication.
     *
     * @throws \RuntimeException
     */
    public static function withText(array $args, string $markdown): array
    {
        $texte = SlackMrkdwn::toMrkdwn($markdown);
        if ($texte === '' && self::fileNames($args) === []) {
            throw new \RuntimeException(t('Le message est vide.'));
        }
        if (mb_strlen($texte) > SlackMrkdwn::MAX_MESSAGE_LEN) {
            throw new \RuntimeException(t('Le message est trop long ({max} caractères au plus).', ['max' => SlackMrkdwn::MAX_MESSAGE_LEN]));
        }
        $args['texte'] = $texte;
        return $args;
    }

    // =====================================================================
    // Amélioration par le modèle
    // =====================================================================

    /**
     * Prompt de réécriture. Prompt de MÉTHODE, en français : il ne cite rien
     * de l'écran. La consigne vient de MailDraftReview::instruction (mêmes
     * préréglages que l'email). Réponse attendue : {"corps": "…"} — lue par
     * MailDraftReview::parseImprovedJson.
     *
     * @return array{system:string,user:string}
     */
    public static function improvementPrompt(array $args, string $instruction, string $digest = ''): array
    {
        $block = self::block($args);
        $system = "Tu es le rédacteur de messages Slack de MIA, un assistant d'entreprise. L'utilisateur relit "
            . "un message qu'il s'apprête à publier sur Slack et demande une retouche. Réécris le message en "
            . "appliquant EXACTEMENT sa consigne, rien d'autre.\n"
            . "Règles :\n"
            . "- Garde la langue du message, les faits, les noms, les dates, les montants et les engagements ; "
            . "n'invente rien, ne promets rien de nouveau.\n"
            . "- La conversation sert à comprendre le contexte, jamais à ajouter des informations que "
            . "l'utilisateur n'a pas demandées.\n"
            . "- Un message Slack est court et direct : pas de formule d'appel ni de signature d'email, sauf si "
            . "le message en porte déjà.\n"
            . "- Texte en Markdown simple : **gras**, *italique*, listes -, [liens](url), `code`, une ligne vide "
            . "entre les paragraphes. Pas de titre, pas de tableau.\n"
            . "- Garde tels quels les @noms et #canaux cités.\n"
            . "- Aucun commentaire, aucune explication, aucune balise HTML.\n\n"
            . "Réponds UNIQUEMENT par un objet JSON : {\"corps\": \"…\"}";

        $ou = $block['direct']
            ? 'message direct à ' . $block['destination']
            : 'publication dans ' . ($block['destination'] !== '' ? $block['destination'] : 'un canal');
        if ($block['fil']) {
            $ou .= ", en réponse dans un fil";
        }
        $md = $block['texte_md'] !== '' ? $block['texte_md'] : SlackMrkdwn::toMarkdown((string)($args['texte'] ?? ''));

        $user = 'Message actuel (' . $ou . ") :\n" . $md . "\n";
        if ($block['fichiers'] !== []) {
            $user .= "\nFichiers joints (ils partent avec le message, ne les cite pas autrement) : "
                . implode(', ', $block['fichiers']) . "\n";
        }
        if (trim($digest) !== '') {
            $user .= "\nConversation qui a conduit à ce message (du plus ancien au plus récent) :\n" . trim($digest) . "\n";
        }
        $user .= "\nConsigne de l'utilisateur : « " . trim($instruction) . " »\n\nJSON :";

        return ['system' => $system, 'user' => $user];
    }
}
