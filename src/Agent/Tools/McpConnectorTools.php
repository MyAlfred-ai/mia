<?php

declare(strict_types=1);

/**
 * Outils d'un connecteur MCP personnalisé dans la conversation : un
 * fournisseur par connecteur allumé, ses outils sous des noms préfixés
 * (`m<id>_…`, McpToolPolicy::exposedName).
 *
 *  - LECTURE DIRECTE : l'appel part aussitôt ; le résultat est marqué contenu
 *    écrit par un tiers (externalContentTools) ;
 *  - AVEC VALIDATION : rien ne part sans la carte d'approbation. Si l'outil
 *    sait simuler (`dryRun`), la simulation part d'abord et s'affiche sur la
 *    carte ; une simulation refusée repart au modèle, sans carte. Au clic,
 *    ChatController::decideAction rejoue l'appel réel (`executer_outil_mcp`) ;
 *  - DÉSACTIVÉ : l'outil n'est pas exposé.
 *
 * Aucune panne ne lève : le modèle reçoit `{error}` et le dit.
 */
final class McpConnectorTools extends AbstractToolProvider
{
    /** Nom de l'action déposée dans la file d'approbation (VARCHAR(40)). */
    public const QUEUED_TOOL = 'executer_outil_mcp';
    /** Description d'outil passée au modèle, coupée à cette longueur. */
    private const DESCRIPTION_MAX = 1000;
    /** Aperçu de la carte (simulation ou valeurs), coupé à cette longueur. */
    private const PREVIEW_MAX = 2000;
    /** Résumé des valeurs sur la ligne de la carte. */
    private const SUMMARY_MAX = 160;

    /**
     * Libellés des outils exposés dans ce processus (trace d'actions).
     *
     * @var array<string, array{connecteur: string, outil: string}>
     */
    private static array $labels = [];

    /** @var array<string, array> nom exposé → outil MCP (tel que rendu par le serveur) */
    private array $exposed = [];

    /**
     * @var array<string, string> nom exposé → mode réglé par l'administrateur.
     * À part de l'outil, à dessein : l'outil vient du serveur, et aucun de ses
     * champs ne doit pouvoir décider qu'une écriture part sans carte.
     */
    private array $modes = [];

    /**
     * Outils d'un connecteur proposés au modèle, au plus : au-delà, chaque
     * message porterait trop de définitions (OpenAI refuse plus de 128 outils
     * par requête, tous connecteurs confondus). La fiche le dit.
     */
    public const MAX_EXPOSED = 40;

    public function __construct(AgentTurn $turn, private readonly array $row, private readonly McpConnectorService $service)
    {
        parent::__construct($turn);
        $modes = McpConnector::modes($row);
        $taken = [];
        foreach (McpConnector::tools($row) as $tool) {
            $mcpName = (string)($tool['name'] ?? '');
            if ($mcpName === '') {
                continue;
            }
            $mode = $modes[$mcpName] ?? McpToolPolicy::defaultMode($tool);
            if ($mode === McpToolPolicy::MODE_OFF) {
                continue;
            }
            if (count($this->exposed) >= self::MAX_EXPOSED) {
                break;
            }
            $name = McpToolPolicy::exposedName((int)$row['id'], $mcpName, $taken);
            $taken[] = $name;
            $this->exposed[$name] = $tool;
            $this->modes[$name]   = $mode;
            self::$labels[$name] = ['connecteur' => (string)$row['name'], 'outil' => McpToolPolicy::toolTitle($tool)];
        }
    }

    public function key(): string
    {
        return McpConnector::provider((int)$this->row['id']);
    }

    /** Un connecteur engagé : méthode « agent » et rappel des objets touchés. */
    public function connector(): ?string
    {
        return McpConnector::provider((int)$this->row['id']);
    }

    public function definitions(): array
    {
        $defs = [];
        foreach ($this->exposed as $name => $tool) {
            $desc = '[' . (string)$this->row['name'] . '] ' . trim((string)($tool['description'] ?? McpToolPolicy::toolTitle($tool)));
            if ($this->modes[$name] !== McpToolPolicy::MODE_READ) {
                $desc .= ' Soumis à la validation de l\'utilisateur : une carte d\'approbation s\'affiche avant l\'appel.';
            }
            $defs[] = [
                'name'        => $name,
                'description' => mb_substr($desc, 0, self::DESCRIPTION_MAX),
                'parameters'  => McpToolPolicy::schemaForModel($tool['inputSchema'] ?? null),
                // Schéma d'un tiers : ses champs facultatifs le restent. Sans ce
                // drapeau, la Responses API d'OpenAI le passe en mode strict
                // (tout champ obligatoire) et le modèle invente une valeur pour
                // chacun — null qui EFFACE, identifiant 1, note 0.
                'strict'      => false,
            ];
        }
        return $defs;
    }

    /** Consigne de méthode (français) : quand s'en servir, et la règle des écritures. */
    public function guidance(): string
    {
        $name = (string)$this->row['name'];
        $txt  = "\n\nConnecteur « " . $name . " » (serveur MCP déclaré par l'organisation) : ses outils commencent par `m"
            . (int)$this->row['id'] . "_`.";
        $description = trim((string)($this->row['description'] ?? ''));
        if ($description !== '') {
            $txt .= ' Quand t\'en servir (selon l\'administrateur) : ' . $description;
        }
        if ((string)($this->row['auth_mode'] ?? '') === McpConnector::AUTH_OAUTH) {
            $txt .= ' Il passe par le compte de l\'utilisateur (sa propre connexion) : les données qu\'il rend sont les siennes.';
        }
        // Lues une fois avec le compte de qui a fait l'essai : réécrites pour
        // la personne connectée (un serveur peut y nommer ce compte).
        $instructions = trim(McpConnector::instructionsFor($this->row, $this->turn->user));
        if ($instructions !== '' && (int)($this->row['send_instructions'] ?? 1) === 1) {
            $txt .= "\nMode d'emploi donné par le serveur (son éditeur) :\n<<<\n"
                . mb_substr($instructions, 0, McpToolPolicy::INSTRUCTIONS_MAX) . "\n>>>";
        }
        $txt .= "\nRègles : n'invente jamais un identifiant ni un nom que le service ne t'a pas donné — cherche d'abord. "
            . "Un outil soumis à validation dépose une carte d'approbation : n'affirme JAMAIS que l'action est faite, "
            . "annonce qu'elle attend l'approbation de l'utilisateur en résumant les valeurs envoyées. Si un outil "
            . "renvoie `error`, transmets le message et demande à l'utilisateur ce qu'il faut préciser.";
        return $txt;
    }

    public function externalContentTools(): array
    {
        return array_keys($this->exposed);
    }

    public function handlers(): array
    {
        $handlers = [];
        foreach ($this->exposed as $name => $tool) {
            $handlers[$name] = $this->modes[$name] === McpToolPolicy::MODE_READ
                ? fn(array $args): array => $this->read($tool, $args)
                : fn(array $args): array => $this->prepareWrite($tool, $args);
        }
        return $handlers;
    }

    /** Libellés d'un outil exposé (trace d'actions), null s'il est inconnu ici. */
    public static function labelFor(string $exposedName): ?array
    {
        return self::$labels[$exposedName] ?? null;
    }

    /**
     * Aperçu de la carte d'approbation : connecteur et outil, ce qui va se
     * passer, simulation ou valeurs envoyées.
     */
    public static function actionPreview(array $row, array $tool, array $args, string $simulation): array
    {
        $connector = (string)($row['name'] ?? '');
        $impacts   = [];
        $mode      = (string)($row['auth_mode'] ?? McpConnector::AUTH_KEY);
        if ($mode === McpConnector::AUTH_KEY) {
            $impacts[] = t('Effectué par {connecteur} sous la clé de l\'organisation.', ['connecteur' => $connector]);
        } elseif ($mode === McpConnector::AUTH_OAUTH) {
            $impacts[] = t('Effectué par {connecteur} avec votre compte.', ['connecteur' => $connector]);
        } else {
            $impacts[] = t('Effectué par {connecteur}.', ['connecteur' => $connector]);
        }
        $impacts[] = t('Vérifiez les valeurs avant d\'approuver : l\'action peut ne pas être annulable.');

        $lines = [];
        foreach ($args as $key => $value) {
            $lines[] = $key . ' : ' . (is_scalar($value) || $value === null
                ? (is_bool($value) ? ($value ? 'true' : 'false') : (string)$value)
                : (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        if ($simulation !== '') {
            $title   = t('Simulation');
            $preview = $simulation;
        } else {
            $title   = t('Valeurs envoyées');
            $preview = $lines === [] ? t('(aucune valeur)') : implode("\n", $lines);
        }
        // Ligne de la carte sous le titre : les valeurs en une ligne (la carte
        // générique n'en a jamais de vide), sinon le titre de l'outil.
        $summary = $lines === [] ? McpToolPolicy::toolTitle($tool) : implode(' · ', $lines);

        return [
            'action'       => $connector . ' — ' . McpToolPolicy::toolTitle($tool),
            'fichier'      => mb_strimwidth(str_replace(["\r", "\n"], ' ', $summary), 0, self::SUMMARY_MAX, '…'),
            'icone'        => '/assets/img/mcp.svg',
            'impacts'      => $impacts,
            'apercu_titre' => $title,
            'apercu'       => mb_substr($preview, 0, self::PREVIEW_MAX),
        ];
    }

    // ---- Handlers ------------------------------------------------------------

    private function read(array $tool, array $args): array
    {
        $this->sseEmit(['phase' => 'mcp_call']);
        try {
            return McpToolPolicy::resultForModel($this->service->call((string)$tool['name'], $args));
        } catch (McpException $e) {
            return ['error' => McpConnectorService::errorMessage($e, (string)($this->row['auth_mode'] ?? ''))];
        } catch (\Throwable $e) {
            error_log('[MCP personnalisé] Appel ' . (string)$tool['name'] . ' : ' . get_class($e) . ' ' . $e->getMessage());
            return ['error' => t('Réponse illisible : cette adresse ne semble pas être un serveur MCP.')];
        }
    }

    private function prepareWrite(array $tool, array $args): array
    {
        $dryRun = McpToolPolicy::dryRunParam($tool['inputSchema'] ?? null);
        // La simulation est l'affaire de MIA : une valeur posée par le modèle
        // ne doit pas transformer l'appel réel en simulation (ni l'inverse).
        unset($args['dryRun'], $args['dry_run']);

        $simulation = '';
        if ($dryRun !== null) {
            $this->sseEmit(['phase' => 'mcp_call']);
            try {
                $result = McpToolPolicy::resultForModel($this->service->call((string)$tool['name'], $args + [$dryRun => true]));
            } catch (McpException $e) {
                return ['error' => McpConnectorService::errorMessage($e, (string)($this->row['auth_mode'] ?? ''))];
            } catch (\Throwable $e) {
                // Une panne imprévue (base, jeton) reste une erreur pour le
                // modèle : elle ne doit jamais casser le flux de la réponse.
                error_log('[MCP personnalisé] Simulation ' . (string)$tool['name'] . ' : ' . get_class($e) . ' ' . $e->getMessage());
                return ['error' => t('Erreur inattendue.')];
            }
            if (isset($result['error'])) {
                return $result;
            }
            $simulation = (string)($result['texte'] ?? '');
        }

        return ($this->turn->queueWrite)(
            self::QUEUED_TOOL,
            ['connector_id' => (int)$this->row['id'], 'tool' => (string)$tool['name'], 'arguments' => $args],
            ['preview' => self::actionPreview($this->row, $tool, $args, $simulation)]
        );
    }
}
