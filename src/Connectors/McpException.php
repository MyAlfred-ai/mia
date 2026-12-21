<?php

declare(strict_types=1);

/**
 * Échec d'un appel à un serveur MCP distant (McpHttpClient).
 *
 * Le message est un message TECHNIQUE (journal) : l'appelant décide de ce qu'il
 * présente. `kind` dit la nature de la panne, sans relire le texte :
 *  - `unauthorized` : 401 persistant après un jeton rafraîchi (client OAuth
 *    refusé par le serveur — chez Google, l'option « agent IA » non cochée) ;
 *  - `disabled`     : le service MCP n'est pas activé dans le projet du client
 *    OAuth (Google : raison SERVICE_DISABLED) ;
 *  - `forbidden`    : autre 403 (droits, politique de l'organisation) ;
 *  - `http`         : autre statut HTTP en erreur ;
 *  - `rpc`          : erreur JSON-RPC rendue par le serveur ;
 *  - `network`      : serveur injoignable, délai dépassé ;
 *  - `protocol`     : réponse illisible ou sans réponse à notre requête ;
 *  - `approval`     : le serveur exige une confirmation de l'utilisateur que
 *    MIA ne sait pas recueillir par MCP (Google : erreur JSON-RPC -32021
 *    `MissingRequiredClientCapability`, typiquement la lecture d'éléments
 *    d'une autre organisation) — l'appelant lit alors par l'API ;
 *  - `blocked`      : l'administrateur Google Workspace bloque l'action pour
 *    les agents IA externes (`AdminPolicyBlock`, `UserDeniedAction`) — JAMAIS
 *    contourné par l'API : c'est une décision de l'organisation ;
 *  - `protected`    : des données sont protégées par une règle de protection
 *    des données (DLP) ou d'utilisation par l'IA (« grounding ») — Google les
 *    range parmi les règles d'administration ; constaté le 2026-12-10 sur la
 *    recette : « Cannot complete request because one or more calendars are
 *    restricted by DLP or grounding policies » (list_calendars refusé d'un
 *    bloc). JAMAIS contourné par l'API non plus ;
 *  - `omitted`      : la réponse est INCOMPLÈTE — Google a masqué des éléments
 *    à l'agent (`omittedContent`, ou page vide alors qu'une page suivante
 *    existe). Constaté le 2026-12-10 sur la recette : les emails venus d'une
 *    autre organisation et les brouillons adressés à l'extérieur disparaissent
 *    des recherches Gmail de MIA (règle « External data access » des agents
 *    externes, « Require user approval » par défaut chez Google, qui ne vaut
 *    PAS pour l'API REST). L'appelant relit tout par l'API : une recherche
 *    incomplète présentée comme complète ferait dire « rien trouvé » à tort.
 */
final class McpException extends \RuntimeException
{
    public const UNAUTHORIZED = 'unauthorized';
    public const DISABLED     = 'disabled';
    public const FORBIDDEN    = 'forbidden';
    public const HTTP         = 'http';
    public const RPC          = 'rpc';
    public const NETWORK      = 'network';
    public const PROTOCOL     = 'protocol';
    public const APPROVAL     = 'approval';
    public const BLOCKED      = 'blocked';
    public const PROTECTED    = 'protected';
    public const OMITTED      = 'omitted';

    public function __construct(
        public readonly string $kind,
        string $message,
        public readonly int $status = 0,
        /** Numéro du projet Google Cloud cité par l'erreur ('' si inconnu). */
        public readonly string $project = '',
        /** Adresse d'activation du service donnée par le serveur ('' si aucune). */
        public readonly string $activationUrl = '',
        /**
         * En-tête `WWW-Authenticate` d'un 401/403 ('' sinon) : il porte
         * l'adresse des métadonnées de la ressource protégée et le scope
         * attendu (spec MCP d'autorisation, RFC 9728) — McpOAuth::discover.
         */
        public readonly string $authenticate = '',
    ) {
        parent::__construct($message);
    }
}
