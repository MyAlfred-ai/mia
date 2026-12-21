<?php

declare(strict_types=1);

/**
 * Connecteurs → « Serveurs MCP de Google » (/admin/connectors/google-mcp).
 *
 * Pour Google Drive, Gmail et Google Agenda, une décision par service : lire
 * par le SERVEUR MCP de Google (cf. GoogleMcp) ou par l'API, comme avant.
 *
 * Parcours (retour d'Axel du 2026-12-10 : interrupteur + « Tester » séparés,
 * page rechargée, interrupteur revenu à son état enregistré, résultat affiché
 * hors de vue) : UN geste « Essayer et activer » qui fait l'essai et n'active
 * que s'il réussit, « Tester » à tout moment, « Revenir à l'API ». Chaque
 * geste répond en JSON par la carte redessinée (templates/admin/partials/
 * google-mcp-card.php, rendu UNIQUE) ; sans script, flash rattaché à la carte.
 *
 * L'essai emploie la connexion de l'ADMINISTRATEUR qui clique : le serveur
 * MCP n'accepte qu'un jeton d'utilisateur, et c'est précisément ce jeton —
 * émis par le client OAuth de MIA — que Google peut refuser.
 */
final class GoogleMcpController
{
    /** Connecteur du menu « + » de chaque service. */
    private const CONNECTORS = [
        GoogleMcp::DRIVE    => ConnectorRegistry::DRIVE,
        GoogleMcp::GMAIL    => ConnectorRegistry::GMAIL,
        GoogleMcp::CALENDAR => ConnectorRegistry::CALENDAR,
    ];

    public function admin(): void
    {
        AuthMiddleware::requirePermission('connectors.view');

        $clientId = SsoRegistry::googleClientId();
        $project  = GoogleMcp::projectNumber($clientId);
        $user     = Session::currentUser();

        $services = [];
        foreach (array_keys(GoogleMcp::SERVICES) as $key) {
            $services[$key] = self::serviceView($key, $user, $project);
        }
        $enableAll      = GoogleMcp::enableApisUrl($project);
        $consoleClients = 'https://console.cloud.google.com/auth/clients'
            . ($project !== '' ? '?project=' . rawurlencode($project) : '');

        // Résultat d'un geste fait sans script : affiché DANS sa carte.
        $notice = self::decodeNotice(Session::getFlash(self::FLASH_NOTICE));
        require ROOT . '/templates/admin/connectors-google-mcp.php';
    }

    /** Ancienne adresse de la page (Drive seul, recette du 2026-12-10). */
    public function legacyDrive(): void
    {
        header('Location: /admin/connectors/google-mcp#drive', true, 301);
        exit;
    }

    /**
     * « Essayer et activer » (enabled=1) ou « Revenir à l'API » (enabled=0).
     * Activer fait d'abord l'essai : un service ne passe au serveur MCP de
     * Google que si l'essai réussit avec la connexion de l'administrateur.
     */
    public function save(): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $service = (string)($_POST['service'] ?? '');
        if (!GoogleMcp::has($service)) {
            self::respond('', ['ok' => false, 'title' => t('Service inconnu.'), 'message' => '']);
        }
        $label = GoogleMcp::SERVICES[$service]['label'];
        $user  = Session::currentUser();
        $on    = !empty($_POST['enabled']);

        if ($on) {
            $res = self::probe($service, $user);
            GoogleMcp::rememberProbe($service, (bool)$res['ok'], (string)$res['message'], (string)($res['url'] ?? ''));
            if (!$res['ok']) {
                self::respond($service, [
                    'ok'      => false,
                    'title'   => t('Pas activé : l\'essai a échoué. {service} reste lu par l\'API.', ['service' => $label]),
                    'message' => (string)$res['message'],
                    'url'     => (string)($res['url'] ?? ''),
                ]);
            }
        }
        GoogleMcp::setEnabled($service, $on);
        error_log(GoogleMcp::SERVICES[$service]['log'] . ' lecture par ' . ($on ? 'le serveur MCP de Google' : 'l\'API')
            . ' — par #' . (int)($user['id'] ?? 0));
        // La phrase d'état de la carte dit déjà comment le service est lu : le
        // résultat ne dit que ce qui vient de se passer.
        self::respond($service, $on
            ? ['ok' => true, 'title' => t('Activé : l\'essai a réussi avec votre connexion.'), 'message' => (string)$res['message']]
            : ['ok' => true, 'title' => t('Retour à l\'API fait.'), 'message' => '']);
    }

    /**
     * « Tester » : liste des outils du serveur MCP puis l'appel minimal du
     * service (aucun contenu lu, rien d'écrit), avec la connexion de
     * l'administrateur. Ne change pas le mode de lecture.
     */
    public function test(): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $service = (string)($_POST['service'] ?? '');
        if (!GoogleMcp::has($service)) {
            self::respond('', ['ok' => false, 'title' => t('Service inconnu.'), 'message' => '']);
        }
        $res = self::probe($service, Session::currentUser());
        GoogleMcp::rememberProbe($service, (bool)$res['ok'], (string)$res['message'], (string)($res['url'] ?? ''));
        self::respond($service, [
            'ok'      => (bool)$res['ok'],
            'title'   => $res['ok'] ? t('Essai réussi.') : t('Essai refusé.'),
            'message' => (string)$res['message'],
            'url'     => (string)($res['url'] ?? ''),
        ]);
    }

    /** Clé du flash d'un geste fait sans script. */
    private const FLASH_NOTICE = 'google_mcp_notice';

    /**
     * Réponse d'un geste : JSON avec la carte redessinée (le script la remplace
     * sur place, l'interrupteur et le résultat restent sous les yeux), sinon
     * flash rattaché à la carte et retour sur elle.
     *
     * @param array{ok:bool,title:string,message:string,url?:string} $notice
     */
    private static function respond(string $service, array $notice): never
    {
        $notice['service'] = $service;
        $notice['url']     = GoogleMcp::consoleUrl((string)($notice['url'] ?? ''));
        if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            $out = ['ok' => $notice['ok'], 'title' => $notice['title'], 'message' => $notice['message']];
            if ($service !== '') {
                $out['html'] = self::cardHtml($service, $notice);
            }
            echo json_encode($out, JSON_UNESCAPED_UNICODE);
            exit;
        }
        Session::flash(self::FLASH_NOTICE, (string)json_encode($notice, JSON_UNESCAPED_UNICODE));
        header('Location: /admin/connectors/google-mcp' . ($service !== '' ? '#' . $service : ''));
        exit;
    }

    /** @return array{ok:bool,title:string,message:string,url:string,service:string}|null */
    private static function decodeNotice(mixed $raw): ?array
    {
        $n = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($n) || !isset($n['ok'], $n['title'])) {
            return null;
        }
        return [
            'ok'      => (bool)$n['ok'],
            'title'   => (string)$n['title'],
            'message' => (string)($n['message'] ?? ''),
            'url'     => GoogleMcp::consoleUrl((string)($n['url'] ?? '')),
            'service' => (string)($n['service'] ?? ''),
        ];
    }

    /** Ce que la carte d'un service affiche. */
    private static function serviceView(string $key, ?array $user, string $project): array
    {
        $def    = GoogleMcp::SERVICES[$key];
        $probes = GoogleMcp::lastProbes();
        return [
            'label'    => $def['label'],
            'api'      => $def['api'],
            'enabled'  => GoogleMcp::isEnabled($key),
            'visible'  => ConnectorRegistry::isEnabled(self::CONNECTORS[$key]),
            'linked'   => $user !== null && self::serviceFor($key, (int)$user['id']) !== null,
            'probe'    => $probes[$key] ?? null,
            'api_url'  => 'https://console.cloud.google.com/apis/library/' . $def['host']
                . ($project !== '' ? '?project=' . rawurlencode($project) : ''),
        ];
    }

    /** La carte d'un service, rendue par le gabarit partagé avec la page. */
    private static function cardHtml(string $key, ?array $notice): string
    {
        $project = GoogleMcp::projectNumber(SsoRegistry::googleClientId());
        $sv      = self::serviceView($key, Session::currentUser(), $project);
        ob_start();
        require ROOT . '/templates/admin/partials/google-mcp-card.php';
        return (string)ob_get_clean();
    }

    /** @return array{ok:bool,message:string,url?:string} */
    private static function probe(string $service, ?array $user): array
    {
        $label = GoogleMcp::SERVICES[$service]['label'];
        $svc   = $user !== null ? self::serviceFor($service, (int)$user['id']) : null;
        if ($svc === null) {
            return ['ok' => false, 'message' => t('Reliez d\'abord votre propre compte {service} (Réglages → Comptes connectés) : l\'essai se fait avec votre connexion.', ['service' => $label])];
        }
        try {
            $probe = GoogleMcp::probe($svc, $service);
            $e = $probe['error'];
            if ($e !== null) {
                error_log(GoogleMcp::SERVICES[$service]['log'] . ' essai refusé (' . $probe['failed'] . ') : ' . $e->kind
                    . ($e->status > 0 ? ' (HTTP ' . $e->status . ')' : '') . ' — ' . $e->getMessage());
                return ['ok' => false, 'message' => self::probeRefusal($service, $probe['passed'], $probe['failed'], $e), 'url' => $e->activationUrl];
            }
            if (!$probe['call']) {
                return ['ok' => false, 'message' => t('{service} : le serveur MCP de Google répond, mais sans l\'outil de lecture attendu.', ['service' => $label])];
            }
            $message = t('{service} : le serveur MCP de Google répond ({n} outils), lecture réussie avec votre connexion.', ['service' => $label, 'n' => $probe['tools']]);
            if ($probe['masked'] !== []) {
                // La lecture marche, mais Google cache des éléments à MIA : ils
                // seront relus par l'API. L'administrateur doit le savoir.
                error_log(GoogleMcp::SERVICES[$service]['log'] . ' essai : liste incomplète — '
                    . implode(' ; ', array_map(static fn(string $t, string $w): string => $t . ' : ' . $w, array_keys($probe['masked']), $probe['masked'])));
                $message .= ' ' . self::maskedNote();
            }
            return ['ok' => true, 'message' => $message];
        } catch (McpException $e) {
            error_log(GoogleMcp::SERVICES[$service]['log'] . ' essai refusé : ' . $e->kind . ($e->status > 0 ? ' (HTTP ' . $e->status . ')' : '') . ' — ' . $e->getMessage());
            return ['ok' => false, 'message' => GoogleMcp::explain($e, $service), 'url' => $e->activationUrl];
        } catch (\RuntimeException $e) {
            // Connexion expirée ou révoquée : le message du service le dit.
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Message d'un essai refusé en route. Cas nommé : Google Agenda lit
     * l'agenda principal mais refuse la LISTE des agendas, d'un bloc, parce
     * qu'au moins un agenda est protégé par une règle DLP ou IA (constaté sur
     * la recette le 2026-12-10). L'essai échoue et l'écran dit quoi faire :
     * activé, le serveur ferait relire chaque lecture par l'API
     * (GoogleMcp::fallsBack).
     *
     * @param list<string> $passed
     */
    public static function probeRefusal(string $service, array $passed, string $failed, McpException $e): string
    {
        if ($service === GoogleMcp::CALENDAR && $failed === 'list_calendars'
            && $e->kind === McpException::PROTECTED && in_array('list_events', $passed, true)) {
            return t('Google Agenda : le serveur MCP de Google répond et lit votre agenda principal, mais refuse la liste de vos agendas — au moins un agenda est protégé par une règle de protection des données (DLP) ou d\'utilisation par l\'IA, de votre organisation ou de celle qui le possède. Le serveur MCP n\'apporte rien tant que cette règle s\'applique (MIA relirait chaque fois par l\'API) : gardez Google Agenda sur l\'API, ou faites lever la règle dans la console d\'administration Google.');
        }
        return GoogleMcp::explain($e, $service);
    }

    /**
     * Ce que l'administrateur doit savoir quand Google masque des éléments à
     * MIA : la règle « External data access » des agents externes demande
     * par défaut l'accord de l'utilisateur pour chaque élément d'une autre
     * organisation (guide « MCP elicitation » de Google, relu le 2026-12-10),
     * accord que MIA ne sait pas encore recueillir.
     */
    public static function maskedNote(): string
    {
        return t('Google masque toutefois à MIA les éléments venus d\'une autre organisation (emails d\'un client, fichiers ou évènements partagés de l\'extérieur) : MIA les cherche et les lit alors par l\'API, rien n\'est perdu, la recherche est seulement un peu plus longue. Pour que le serveur MCP les rende aussi : console d\'administration Google → Agents → Agent access management → User review for external agents → External data access : Allow.');
    }

    private static function serviceFor(string $service, int $userId): ?GoogleUserApiService
    {
        $class = GoogleMcp::SERVICES[$service]['service'];
        return $class::forUser($userId);
    }
}
