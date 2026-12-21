<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Serveurs MCP de Google pour Gmail et Google Agenda (socle GoogleMcp), et le
 * repli sur l'API.
 *
 * Les réponses simulées reprennent la FORME des vraies réponses des serveurs
 * de Google, relevées le 2026-12-10 (données remplacées par des fictives) :
 *  - `search_threads` rend les fils SANS date ni extrait par message ;
 *    `get_message` en MINIMAL les donne ;
 *  - extrait échappé en HTML, date en UTC (RFC 3339), lien `viewUrl` ;
 *  - Agenda : le même objet évènement que l'API Calendar v3, l'invité
 *    facultatif en `optionalAttendee`.
 * Aucun réseau : transport du client MCP remplacé (GoogleMcp::overrideTransport),
 * appels à l'API servis par une sous-classe qui note chaque appel.
 */
final class GoogleMcpTest extends TestCase
{
    private array $settingsAvant = [];
    /** @var list<array> requêtes JSON-RPC reçues par le faux serveur MCP */
    private array $mcpCalls = [];

    protected function setUp(): void
    {
        $cache  = new ReflectionProperty(Settings::class, 'cache');
        $loaded = new ReflectionProperty(Settings::class, 'loaded');
        $this->settingsAvant = [$cache->getValue(), $loaded->getValue()];
        $this->reglages([]);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Settings::class, 'cache'))->setValue(null, $this->settingsAvant[0]);
        (new ReflectionProperty(Settings::class, 'loaded'))->setValue(null, $this->settingsAvant[1]);
        GoogleMcp::overrideTransport(null);
    }

    private function reglages(array $valeurs): void
    {
        (new ReflectionProperty(Settings::class, 'cache'))->setValue(null, $valeurs);
        (new ReflectionProperty(Settings::class, 'loaded'))->setValue(null, true);
    }

    /**
     * Faux serveur MCP : répond à `initialize`, accepte la notification, et
     * sert chaque `tools/call` par `$tools[nom](arguments)` → résultat MCP.
     */
    private function serveur(array $tools): void
    {
        $this->mcpCalls = [];
        GoogleMcp::overrideTransport(function (string $url, array $headers, string $payload, int $timeout) use ($tools): array {
            $req = (array)json_decode($payload, true);
            $this->mcpCalls[] = ['url' => $url, 'req' => $req, 'headers' => $headers];
            $method = (string)($req['method'] ?? '');
            if ($method === 'notifications/initialized') {
                return ['status' => 202, 'headers' => [], 'body' => ''];
            }
            if ($method === 'initialize') {
                $result = ['protocolVersion' => '2025-06-18', 'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => ['name' => 'StatelessServer', 'version' => 'ESF']];
            } elseif ($method === 'tools/list') {
                $result = ['tools' => array_map(static fn(string $n): array => ['name' => $n], array_keys($tools))];
            } else {
                $name = (string)($req['params']['name'] ?? '');
                $fn   = $tools[$name] ?? null;
                if ($fn === null) {
                    return ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => (string)json_encode(['jsonrpc' => '2.0', 'id' => $req['id'], 'error' => ['code' => -32601, 'message' => 'inconnu']])];
                }
                $out = $fn((array)($req['params']['arguments'] ?? []));
                if (isset($out['__rpc_error'])) {
                    return ['status' => (int)($out['__status'] ?? 200), 'headers' => ['Content-Type' => 'application/json'], 'body' => (string)json_encode(['jsonrpc' => '2.0', 'id' => $req['id'], 'error' => $out['__rpc_error']])];
                }
                $result = $out;
            }
            return ['status' => 200, 'headers' => ['Content-Type' => 'application/json; charset=UTF-8'], 'body' => (string)json_encode(['jsonrpc' => '2.0', 'id' => $req['id'], 'result' => $result])];
        });
    }

    /** Résultat MCP d'un outil : le JSON en texte, comme Google. */
    private static function ok(array $payload): array
    {
        return ['content' => [['type' => 'text', 'text' => (string)json_encode($payload)]]];
    }

    private function toolCalls(): array
    {
        return array_values(array_filter($this->mcpCalls, static fn(array $c): bool => ($c['req']['method'] ?? '') === 'tools/call'));
    }

    // ===================== Erreurs du serveur =====================

    public function testUneConfirmationExigeeEstReconnueDansLesDeuxFormes(): void
    {
        $rpc = McpHttpClient::rpcError(['code' => -32021, 'message' => 'Action could not be completed. This action requires user confirmation…']);
        $this->assertSame(McpException::APPROVAL, $rpc->kind);
        $this->assertSame(McpException::RPC, McpHttpClient::rpcError(['code' => -32601, 'message' => 'x'])->kind);

        // Portée par un statut HTTP en erreur.
        $http = McpHttpClient::httpError(400, (string)json_encode(['jsonrpc' => '2.0', 'id' => 2, 'error' => ['code' => -32021, 'message' => 'requires user confirmation', 'data' => ['requiredCapabilities' => ['elicitation' => ['form' => []]]]]]));
        $this->assertSame(McpException::APPROVAL, $http->kind);
        // Un 400 ordinaire reste une erreur HTTP.
        $this->assertSame(McpException::HTTP, McpHttpClient::httpError(400, '{"error":{"code":400,"message":"Bad"}}')->kind);
    }

    public function testUnResultatEnErreurDitSiLOrganisationBloque(): void
    {
        $this->assertNull(McpHttpClient::toolError(self::ok(['threads' => []])));
        $bloque = [
            'resultType' => 'complete',
            'isError'    => true,
            'content'    => [['type' => 'text', 'text' => 'Action could not be completed. Your administrator has blocked third-party agents from performing this action.']],
            '_meta'      => ['google.com/error' => ['code' => 403, 'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'AdminPolicyBlock', 'domain' => 'mcp.googleapis.com']]]],
        ];
        $this->assertSame(McpException::BLOCKED, McpHttpClient::toolError($bloque)?->kind);
        $refuse = $bloque;
        $refuse['_meta']['google.com/error']['details'][0]['reason'] = 'UserDeniedAction';
        $this->assertSame(McpException::BLOCKED, McpHttpClient::toolError($refuse)?->kind);
        // Sans raison structurée : une erreur d'outil ordinaire (repli).
        $this->assertSame(McpException::RPC, McpHttpClient::toolError(['isError' => true, 'content' => [['type' => 'text', 'text' => 'oups']]])?->kind);
        // Données protégées par une règle DLP ou IA : texte réel du refus
        // constaté sur la recette le 2026-12-10 (list_calendars).
        $dlp = ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Cannot complete request because one or more calendars are restricted by DLP or grounding policies.']]];
        $this->assertSame(McpException::PROTECTED, McpHttpClient::toolError($dlp)?->kind);
        $this->assertSame(McpException::PROTECTED, McpHttpClient::toolError(['isError' => true, 'content' => [], '_meta' => ['google.com/error' => ['details' => [['reason' => 'DATA_PROTECTION_POLICY']]]]])?->kind);
        $this->assertSame(McpException::PROTECTED, McpHttpClient::rpcError(['code' => -32000, 'message' => 'Blocked by data loss prevention rules'])->kind);
        $this->assertFalse(McpHttpClient::isProtection('Grounding with Google Search')); // le mot seul ne suffit pas

        $this->assertFalse(GoogleMcp::fallsBack(new McpException(McpException::BLOCKED, 'b')));
        $this->assertFalse(GoogleMcp::fallsBack(new McpException(McpException::PROTECTED, 'p')), 'une règle DLP ou IA n\'est jamais contournée');
        $this->assertFalse(GoogleMcp::fallsBack(new McpException(McpException::PROTECTED, 'p'), GoogleMcp::DRIVE));
        $this->assertFalse(GoogleMcp::fallsBack(new McpException(McpException::PROTECTED, 'p'), GoogleMcp::GMAIL));
        // Agenda (décision du 2026-12-15) : ce refus y bloque TOUTE lecture
        // dès qu'un évènement vient d'ailleurs — relu par l'API.
        $this->assertTrue(GoogleMcp::fallsBack(new McpException(McpException::PROTECTED, 'p'), GoogleMcp::CALENDAR));
        $this->assertFalse(GoogleMcp::fallsBack(new McpException(McpException::BLOCKED, 'b'), GoogleMcp::CALENDAR), 'un blocage de l\'administrateur ne se contourne nulle part');
        foreach ([McpException::APPROVAL, McpException::UNAUTHORIZED, McpException::DISABLED, McpException::NETWORK, McpException::RPC, McpException::HTTP] as $k) {
            $this->assertTrue(GoogleMcp::fallsBack(new McpException($k, 'x')), $k);
        }
    }

    // ===================== Gmail =====================

    /** Service Gmail dont l'API note ses appels et rend la forme de l'API. */
    private static function gmail(): UserGmailService
    {
        return new class extends UserGmailService {
            public array $apiCalls = [];
            public function __construct()
            {
                parent::__construct(7, 'refresh', 'access', '2099-01-01 00:00:00', '', 'moi@exemple.fr');
            }
            // Jamais de rafraîchissement réel chez Google pendant un test.
            public function mcpAccessToken(bool $force = false): string
            {
                return 'access';
            }
            protected function apiJson(string $method, string $url, ?array $body = null, int $timeout = 60): array
            {
                $this->apiCalls[] = $url;
                if (str_contains($url, '/messages?')) {
                    return ['messages' => [['id' => 'aaaa000000000001']]];
                }
                return [
                    'id' => 'aaaa000000000001', 'threadId' => 'aaaa000000000001', 'snippet' => 'Par l&#39;API',
                    'payload' => ['mimeType' => 'text/plain', 'headers' => [
                        ['name' => 'From', 'value' => 'Api <api@exemple.fr>'], ['name' => 'Subject', 'value' => 'Par API'],
                        ['name' => 'Date', 'value' => 'Mon, 7 Dec 2026 07:02:22 +0100'], ['name' => 'To', 'value' => 'moi@exemple.fr'],
                    ], 'body' => ['data' => rtrim(strtr(base64_encode('Corps par API'), '+/', '-_'), '=')]],
                ];
            }
        };
    }

    /** Outils Gmail du faux serveur, dans la forme réelle. */
    private static function gmailTools(): array
    {
        $minimal = [
            '1a25bd40fb6c2654' => [
                'id' => '1a25bd40fb6c2654', 'threadId' => '1a25bd40fb6c2654', 'date' => '2026-12-09T17:22:30Z',
                'sender' => 'paul@client.fr', 'subject' => 'TR: Facture électronique', 'toRecipients' => ['moi@exemple.fr'],
                'snippet' => 'Salut, je ne suis pas le bon contact &#39;facturation&#39; 😉',
                'addressDisplayNames' => [['displayName' => 'DURAND Paul', 'emailAddress' => 'PAUL@client.fr']],
                'viewUrl' => 'https://mail.google.com/mail/?authuser=moi@exemple.fr#all/thread-f:1884120105918146132|msg-f:1884120105918146132',
            ],
            '1a24f189dca8cbf9' => [
                'id' => '1a24f189dca8cbf9', 'threadId' => '1a24f189dca8cbf9', 'date' => '2026-12-07T06:02:22Z',
                'sender' => 'moi@exemple.fr', 'subject' => 'Message hebdomadaire', 'toRecipients' => ['moi@exemple.fr', 'equipe@exemple.fr'],
                'snippet' => 'Bonjour à tous',
                'viewUrl' => 'javascript:alert(1)',
            ],
        ];
        return [
            'search_threads' => static fn(array $a): array => self::ok([
                'resultCountEstimate' => '3861',
                // Ordre du serveur : pas chronologique ; ni date ni extrait par message.
                'threads' => [
                    ['id' => '1a24f189dca8cbf9', 'messageCount' => 1, 'messages' => [['id' => '1a24f189dca8cbf9', 'sender' => 'moi@exemple.fr', 'subject' => 'Message hebdomadaire', 'threadId' => '1a24f189dca8cbf9', 'toRecipients' => ['moi@exemple.fr']]]],
                    ['id' => '1a25bd40fb6c2654', 'messageCount' => 1, 'messages' => [['id' => '1a25bd40fb6c2654', 'sender' => 'paul@client.fr', 'subject' => 'TR: Facture électronique', 'threadId' => '1a25bd40fb6c2654', 'toRecipients' => ['moi@exemple.fr']]]],
                ],
            ]),
            'get_message' => static function (array $a) use ($minimal): array {
                $m = $minimal[(string)($a['messageId'] ?? '')] ?? [];
                if (($a['messageFormat'] ?? '') === 'PLAIN_TEXT') {
                    $m['plaintextBody'] = "Bonjour,\n\nVoici la facture.\n\n[Logo]";
                    $m['attachments']   = [
                        ['filename' => 'Logo.jpg', 'id' => 'ANGjdJ-x', 'mimeType' => 'image/jpeg', 'partId' => '1'],
                        ['filename' => 'Facture-2026.pdf', 'id' => 'ANGjdJ-y', 'mimeType' => 'application/pdf', 'partId' => '2'],
                    ];
                }
                return self::ok($m);
            },
        ];
    }

    public function testLaRechercheGmailParMcpGardeLaFormeDeLApi(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        $this->serveur(self::gmailTools());
        $gmail = self::gmail();
        $gmail->setTimeZone('Europe/Paris');

        $rows = $gmail->search('in:inbox has:attachment', 10);

        $this->assertSame([], $gmail->apiCalls, 'aucun appel à l\'API');
        $this->assertCount(2, $rows);
        // Du plus récent au plus ancien, comme l'API.
        $this->assertSame('1a25bd40fb6c2654', $rows[0]['id']);
        $this->assertSame('1a24f189dca8cbf9', $rows[1]['id']);
        $this->assertSame('DURAND Paul <paul@client.fr>', $rows[0]['de'], 'nom affiché, comme un en-tête From');
        $this->assertSame('TR: Facture électronique', $rows[0]['objet']);
        $this->assertSame('Wed, 09 Dec 2026 18:22:30 +0100', $rows[0]['date'], 'heure de Paris');
        $this->assertSame('Salut, je ne suis pas le bon contact \'facturation\' 😉', $rows[0]['extrait']);
        $this->assertSame('1a25bd40fb6c2654', $rows[0]['fil']);
        $this->assertStringStartsWith('https://mail.google.com/', $rows[0]['lien']);
        $this->assertArrayNotHasKey('lien', $rows[1], 'un lien hors Gmail n\'est jamais rendu');
        $this->assertSame(['id', 'fil', 'de', 'objet', 'date', 'extrait', 'lien'], array_keys($rows[0]));

        // Une recherche, puis une lecture MINIMAL par email sans date.
        $calls = $this->toolCalls();
        $this->assertSame('search_threads', $calls[0]['req']['params']['name']);
        $this->assertSame(['query' => 'in:inbox has:attachment', 'pageSize' => 10, 'view' => 'THREAD_VIEW_MINIMAL'], $calls[0]['req']['params']['arguments']);
        $this->assertSame('MINIMAL', $calls[1]['req']['params']['arguments']['messageFormat']);
        $this->assertSame('https://gmailmcp.googleapis.com/mcp/v1', $calls[0]['url']);
        $auth = array_values(array_filter($calls[0]['headers'], static fn(string $h): bool => str_starts_with($h, 'Authorization:')));
        $this->assertSame(['Authorization: Bearer access'], $auth, 'le jeton de la connexion Gmail, en en-tête seulement');
    }

    public function testLaLectureGmailParMcpRendLesPiecesJointesSansNumero(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        $this->serveur(self::gmailTools());
        $gmail = self::gmail();
        $gmail->setTimeZone('Europe/Paris');

        $m = $gmail->readMessage('1a25bd40fb6c2654', 2000);

        $this->assertSame([], $gmail->apiCalls);
        $this->assertSame('1a25bd40fb6c2654', $m['id']);
        $this->assertSame('1a25bd40fb6c2654', $m['fil'], 'le fil : réponse dans le fil possible');
        $this->assertSame('DURAND Paul <paul@client.fr>', $m['de']);
        $this->assertSame('moi@exemple.fr', $m['a']);
        $this->assertStringContainsString('Voici la facture.', $m['contenu']);
        $this->assertSame(1, $m['partie']);
        // Sans numéro : l'ordre du serveur n'est pas garanti être celui de l'API.
        $this->assertSame([
            ['nom' => 'Logo.jpg', 'type' => MailAttachments::humanType('image/jpeg', 'Logo.jpg'), 'lisible' => false],
            ['nom' => 'Facture-2026.pdf', 'type' => MailAttachments::humanType('application/pdf', 'Facture-2026.pdf'), 'lisible' => true],
        ], $m['pieces_jointes']);
        $this->assertStringContainsString('par son NOM', $m['pieces_jointes_note']);
        $this->assertStringStartsWith('https://mail.google.com/', $m['lien']);
        $this->assertSame('PLAIN_TEXT', $this->toolCalls()[0]['req']['params']['arguments']['messageFormat']);
    }

    public function testUneRechercheDeBrouillonsVaAuxBrouillonsEtPasAuxFils(): void
    {
        // search_threads exclut toujours les brouillons (vérifié contre le vrai
        // serveur le 2026-12-10) : seul list_drafts les trouve.
        $this->assertSame('', GmailMcp::draftQuery('in:drafts'));
        $this->assertSame('to:client.fr', GmailMcp::draftQuery('in:drafts to:client.fr'));
        $this->assertSame('subject:devis', GmailMcp::draftQuery('subject:devis IS:DRAFT'));
        $this->assertSame('facture', GmailMcp::draftQuery('label:drafts facture'));
        $this->assertSame('in:sent', GmailMcp::draftQuery('in:drafts OR in:sent'));
        $this->assertNull(GmailMcp::draftQuery('facture -in:drafts'), 'un brouillon EXCLU reste une recherche ordinaire');
        $this->assertNull(GmailMcp::draftQuery('subject:drafts'));
        $this->assertNull(GmailMcp::draftQuery('in:inbox'));

        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        // Forme réelle de list_drafts (DRAFT_VIEW_FULL), données fictives.
        $this->serveur([
            'search_threads' => static fn(array $a): array => self::ok([]),
            'list_drafts'    => static fn(array $a): array => self::ok([
                'drafts' => [
                    ['date' => '2026-12-09T18:07:49Z', 'id' => 'r-4248072928399313273', 'labelIds' => ['DRAFT'],
                     'messageId' => '1a25bfd7c3ac819e', 'threadId' => '1a25be7844717c51', 'sender' => 'moi@exemple.fr',
                     'toRecipients' => ['paul@client.fr'], 'subject' => 'Re: Devis', 'snippet' => 'Bonjour Paul, voici l&#39;offre',
                     'plaintextBody' => 'Bonjour Paul, voici l\'offre…', 'htmlBody' => '<p>Bonjour Paul</p>',
                     'viewUrl' => 'https://mail.google.com/mail/?authuser=moi@exemple.fr#all?compose=thread-f:1'],
                    ['date' => '2026-12-10T10:25:14Z', 'id' => 'r2291351897468987047', 'labelIds' => ['DRAFT'],
                     'messageId' => '1a25f7c5d92d6563', 'threadId' => '1a254cbe54b4070f', 'sender' => 'moi@exemple.fr',
                     'toRecipients' => ['anne@client.fr'], 'subject' => 'Point projet', 'snippet' => 'Bonjour Anne',
                     'viewUrl' => 'https://mail.google.com/mail/?authuser=moi@exemple.fr#all/thread-f:2'],
                    ['id' => 'r-sans-message'],
                ],
            ]),
        ]);
        $gmail = self::gmail();
        $gmail->setTimeZone('Europe/Paris');

        $rows = $gmail->search('in:drafts to:client.fr', 10);

        $this->assertSame([], $gmail->apiCalls);
        $calls = $this->toolCalls();
        $this->assertCount(1, $calls, 'un seul appel, aucun search_threads');
        $this->assertSame('list_drafts', $calls[0]['req']['params']['name']);
        $this->assertSame(['pageSize' => 10, 'view' => 'DRAFT_VIEW_FULL', 'query' => 'to:client.fr'], $calls[0]['req']['params']['arguments']);
        $this->assertCount(2, $rows, 'un brouillon sans message est écarté');
        // Plus récent d'abord ; id = identifiant du MESSAGE, comme l'API.
        $this->assertSame('1a25f7c5d92d6563', $rows[0]['id']);
        $this->assertSame('1a25bfd7c3ac819e', $rows[1]['id']);
        $this->assertSame('1a25be7844717c51', $rows[1]['fil']);
        $this->assertSame('Re: Devis', $rows[1]['objet']);
        $this->assertSame('Bonjour Paul, voici l\'offre', $rows[1]['extrait']);
        $this->assertSame('Wed, 09 Dec 2026 19:07:49 +0100', $rows[1]['date']);
        $this->assertTrue($rows[0]['brouillon']);
        $this->assertStringStartsWith('https://mail.google.com/', $rows[0]['lien']);
        $this->assertSame(['id', 'fil', 'de', 'objet', 'date', 'extrait', 'lien', 'brouillon'], array_keys($rows[0]));

        // Tous les brouillons : aucun filtre envoyé.
        $gmail->search('in:drafts', 5);
        $this->assertArrayNotHasKey('query', $this->toolCalls()[1]['req']['params']['arguments']);
        // Brouillons exclus : recherche ordinaire.
        $gmail->search('facture -in:drafts', 5);
        $this->assertSame('search_threads', $this->toolCalls()[2]['req']['params']['name']);
    }

    public function testUnBrouillonSeLitParLApiEtEstMarqueDansLesDeuxVoies(): void
    {
        // get_message refuse un brouillon : la lecture retombe sur l'API.
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        $this->serveur(['get_message' => static fn(array $a): array => [
            'isError' => true,
            'content' => [['type' => 'text', 'text' => 'Draft messages are not supported.']],
        ]]);
        $gmail = self::gmail();
        $m = $gmail->readMessage('aaaa000000000001', 2000);
        $this->assertSame('Par API', $m['objet']);
        $this->assertNotSame([], $gmail->apiCalls);

        // Voie API : un message portant l'étiquette DRAFT est marqué brouillon.
        $this->reglages([]);
        $api = new class extends UserGmailService {
            public function __construct()
            {
                parent::__construct(7, 'refresh', 'access', '2099-01-01 00:00:00', '', 'moi@exemple.fr');
            }
            protected function apiJson(string $method, string $url, ?array $body = null, int $timeout = 60): array
            {
                if (str_contains($url, '/messages?')) {
                    $this->lastQuery = $url;
                    return ['messages' => [['id' => 'aaaa000000000001'], ['id' => 'aaaa000000000002']]];
                }
                $draft = str_contains($url, 'aaaa000000000001');
                return ['id' => 'x', 'snippet' => 's', 'labelIds' => $draft ? ['DRAFT'] : ['INBOX'],
                        'payload' => ['headers' => [['name' => 'Subject', 'value' => $draft ? 'Brouillon' : 'Reçu']]]];
            }
            public string $lastQuery = '';
        };
        $rows = $api->search('in:drafts devis', 5);
        $this->assertStringContainsString('q=' . rawurlencode('in:drafts devis'), $api->lastQuery, 'la requête part telle quelle');
        $this->assertTrue($rows[0]['brouillon']);
        $this->assertArrayNotHasKey('brouillon', $rows[1]);

        // L'outil dit au modèle comment chercher les brouillons.
        $this->assertStringContainsString('in:drafts (brouillons)', (string)file_get_contents(ROOT . '/src/Agent/Tools/GmailTools.php'));
    }

    public function testUneListeIncompleteSeReconnaitAuxDeuxSignesDeGoogle(): void
    {
        // omittedContent : raisons et nombres gardés pour le journal.
        $why = GoogleMcp::masked(['threads' => [['id' => 'a']], 'omittedContent' => ['omittedReasonCounts' => [
            ['reason' => 'DATA_PROTECTION_POLICY', 'omittedCount' => 2], ['reason' => 'SPAM', 'omittedCount' => 0],
        ]]], 'threads', 10);
        $this->assertStringContainsString('DATA_PROTECTION_POLICY ×2', $why);
        $this->assertStringNotContainsString('SPAM', $why, 'une raison à zéro ne compte pas');
        // Page plus courte que demandée alors qu'une suite existe (documenté pour list_drafts).
        $this->assertStringContainsString('page incomplète', GoogleMcp::masked(['drafts' => [], 'nextPageToken' => 'x'], 'drafts', 10));
        $this->assertStringContainsString('page incomplète', GoogleMcp::masked(['drafts' => [['id' => 1]], 'nextPageToken' => 'x'], 'drafts', 10));
        // Page pleine avec une suite, ou page courte sans suite : réponse complète.
        $this->assertSame('', GoogleMcp::masked(['drafts' => array_fill(0, 10, ['id' => 1]), 'nextPageToken' => 'x'], 'drafts', 10));
        $this->assertSame('', GoogleMcp::masked(['threads' => [['id' => 'a']]], 'threads', 10));
        $this->assertSame('', GoogleMcp::masked([], 'threads', 10));
    }

    public function testDesEmailsMasquesParGoogleSeCherchentParLApi(): void
    {
        // Cas de la recette (2026-12-10) : les emails d'un client — autre
        // organisation — sont retirés de la recherche de MIA, comptés dans
        // omittedContent. Toute la recherche repart par l'API, sans payer
        // les lectures MINIMAL des fils restants.
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        $tools = self::gmailTools();
        $tools['search_threads'] = static fn(array $a): array => self::ok([
            'threads' => [['id' => '1a24f189dca8cbf9', 'messageCount' => 1, 'messages' => [['id' => '1a24f189dca8cbf9', 'sender' => 'moi@exemple.fr', 'threadId' => '1a24f189dca8cbf9']]]],
            'omittedContent' => ['omittedReasonCounts' => [['reason' => 'DATA_PROTECTION_POLICY', 'omittedCount' => 2]]],
        ]);
        $this->serveur($tools);
        $gmail = self::gmail();

        $rows = $gmail->search('from:(client.fr)', 10);

        $this->assertSame('Par API', $rows[0]['objet'], 'résultats de l\'API, complets');
        $this->assertNotSame([], $gmail->apiCalls);
        $this->assertCount(1, $this->toolCalls(), 'aucune lecture MINIMAL derrière une liste amputée');

        // Brouillons adressés à l'extérieur : page vide alors qu'une suite existe.
        $this->serveur(['list_drafts' => static fn(array $a): array => self::ok(['nextPageToken' => '10000000000000000001'])]);
        $gmail = self::gmail();
        $rows = $gmail->search('in:drafts subject:"Point projet"', 10);
        $this->assertSame('Par API', $rows[0]['objet']);
        $this->assertStringContainsString(rawurlencode('in:drafts subject:"Point projet"'), $gmail->apiCalls[0], 'la requête entière part à l\'API');

        // Rien n'est plus dit au modèle d'« emails écartés » : la liste est complète.
        $this->assertFalse(method_exists($gmail, 'lastMcpOmitted'));
    }

    public function testUnEmailRenduSansContenuSeLitParLApi(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        $this->serveur(['get_message' => static fn(array $a): array => self::ok(['id' => (string)$a['messageId'], 'sender' => 'paul@client.fr'])]);
        $gmail = self::gmail();
        $m = $gmail->readMessage('aaaa000000000001', 2000);
        $this->assertSame('Par API', $m['objet']);
        $this->assertStringContainsString('Corps par API', $m['contenu']);

        // Contenu masqué explicitement (omittedContent) : même repli.
        $this->serveur(['get_message' => static fn(array $a): array => self::ok(['id' => 'x', 'plaintextBody' => 'partiel',
            'omittedContent' => ['omittedReasonCounts' => [['reason' => 'PROMPT_INJECTION_SUSPECTED', 'omittedCount' => 1]]]])]);
        $gmail = self::gmail();
        $this->assertSame('Par API', $gmail->readMessage('aaaa000000000001', 2000)['objet']);

        $this->assertTrue(GmailMcp::isEmptyMessage([]));
        $this->assertFalse(GmailMcp::isEmptyMessage(['snippet' => 'Bonjour']));
        $this->assertFalse(GmailMcp::isEmptyMessage(['attachments' => [['filename' => 'a.pdf', 'mimeType' => 'application/pdf']]]));
    }

    public function testUneDemandeDeConfirmationNEstJamaisLueCommeUnResultat(): void
    {
        // Protocole 2026-07-28 de Google : `resultType: input_required`.
        $e = McpHttpClient::toolError(['resultType' => 'input_required', 'inputRequests' => ['approval_choice' => []], 'requestState' => 'x']);
        $this->assertNotNull($e);
        $this->assertSame(McpException::APPROVAL, $e->kind);
        $this->assertNull(McpHttpClient::toolError(['resultType' => 'complete', 'content' => []]));

        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        $this->serveur(['search_threads' => static fn(array $a): array => ['resultType' => 'input_required', 'inputRequests' => ['approval_choice' => []]]]);
        $gmail = self::gmail();
        $this->assertSame('Par API', $gmail->search('facture', 5)[0]['objet']);
    }

    public function testUneAdresseQuiNeTrouveRienFaitChercherParLeDomaine(): void
    {
        $hint = GmailTools::emptySearchHint('from:p.durand@client-exemple.fr');
        $this->assertStringContainsString('from:client-exemple.fr', $hint);
        $this->assertStringContainsString('par le nom', $hint);
        $this->assertStringContainsString('from:exemple.com', GmailTools::emptySearchHint('to:(Anne.Martin@Exemple.COM) devis'));
        $this->assertStringNotContainsString('domaine', GmailTools::emptySearchHint('from:client-exemple.fr'));
        $this->assertStringNotContainsString('domaine', GmailTools::emptySearchHint('subject:devis'));
        $this->assertStringContainsString('Aucun email trouvé', GmailTools::emptySearchHint(''));

        $tools = (string)file_get_contents(ROOT . '/src/Agent/Tools/GmailTools.php');
        $this->assertStringContainsString('in:inbox (reçus seulement', $tools);
        $this->assertStringContainsString('emails » = `in:inbox` (sinon tes propres envois', $tools);
    }

    public function testGmailRevientALApiQuandGoogleRefuseOuExigeUneConfirmation(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        // Confirmation exigée (lecture d'un email d'une autre organisation).
        $this->serveur(['get_message' => static fn(array $a): array => ['__rpc_error' => ['code' => -32021, 'message' => 'requires user confirmation']]]);
        $gmail = self::gmail();
        $m = $gmail->readMessage('aaaa000000000001', 2000);
        $this->assertSame('Par API', $m['objet']);
        $this->assertNotSame([], $gmail->apiCalls, 'lu par l\'API');

        // Client OAuth refusé (401 persistant) : même repli.
        GoogleMcp::overrideTransport(static fn(string $u, array $h, string $p, int $t): array => ['status' => 401, 'headers' => [], 'body' => '{"error":{"code":401}}']);
        $gmail = self::gmail();
        $rows = $gmail->search('facture', 5);
        $this->assertSame('Par API', $rows[0]['objet']);
    }

    public function testUnBlocageDeLAdministrateurNEstJamaisContourne(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        $this->serveur(['search_threads' => static fn(array $a): array => [
            'isError' => true,
            'content' => [['type' => 'text', 'text' => 'Your administrator has blocked third-party agents from performing this action.']],
            '_meta'   => ['google.com/error' => ['details' => [['reason' => 'AdminPolicyBlock']]]],
        ]]);
        $gmail = self::gmail();
        try {
            $gmail->search('facture', 5);
            $this->fail('Le blocage aurait dû remonter.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('bloque cette lecture', $e->getMessage());
        }
        $this->assertSame([], $gmail->apiCalls, 'jamais de lecture par l\'API derrière un blocage');
    }

    public function testInterrupteurEteintRienNePartVersLeServeurMcp(): void
    {
        $this->reglages([]);
        $this->serveur(self::gmailTools());
        $gmail = self::gmail();
        $gmail->search('facture', 5);
        $this->assertSame([], $this->mcpCalls);
        $this->assertNotSame([], $gmail->apiCalls);
    }

    // ===================== Google Agenda =====================

    private static function calendar(): UserCalendarService
    {
        return new class extends UserCalendarService {
            public array $apiCalls = [];
            public function __construct()
            {
                parent::__construct(7, 'refresh', 'access', '2099-01-01 00:00:00', UserCalendarService::SCOPE_EVENTS, 'moi@exemple.fr');
            }
            public function mcpAccessToken(bool $force = false): string
            {
                return 'access';
            }
            protected function apiJson(string $method, string $url, ?array $body = null, int $timeout = 60): array
            {
                $this->apiCalls[] = $url;
                return ['items' => []];
            }
        };
    }

    /** Évènement dans la forme réelle du serveur (celle de l'API Calendar v3). */
    private static function evenement(array $extra = []): array
    {
        return $extra + [
            'id'        => '17j7744nmn0mcdvudbcdcb7847',
            'status'    => 'confirmed',
            'summary'   => 'Point client',
            'eventType' => 'DEFAULT',
            'htmlLink'  => 'https://www.google.com/calendar/event?eid=MTdqNzc0NG5tbjBtY2R2dWRiY2RjYjc4NDcgbW9pQGV4ZW1wbGUuZnI&ctz=Europe/Paris',
            'start'     => ['dateTime' => '2026-12-10T09:00:00+01:00', 'timeZone' => 'Europe/Paris'],
            'end'       => ['dateTime' => '2026-12-10T12:00:00+01:00', 'timeZone' => 'Europe/Paris'],
            'creator'   => ['email' => 'moi@exemple.fr', 'self' => true],
            'organizer' => ['email' => 'moi@exemple.fr', 'self' => true],
            'conferenceData' => [],
        ];
    }

    public function testLaRechercheAgendaParMcpEnvoieDesHeuresLocalesEtGardeLaForme(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::CALENDAR]['setting'] => '1']);
        $this->serveur(['list_events' => static fn(array $a): array => self::ok([
            'accessRole' => 'owner', 'summary' => 'Moi', 'timeZone' => 'Europe/Paris',
            'events' => [
                self::evenement(),
                self::evenement(['id' => 'annule1', 'status' => 'cancelled']),
                self::evenement(['id' => 'occ_20261211', 'summary' => 'Hebdo', 'recurringEventId' => 'serie1', 'location' => 'Nantes',
                    'start' => ['date' => '2026-12-11'], 'end' => ['date' => '2026-12-12']]),
            ],
        ])]);
        $cal = self::calendar();
        $cal->setTimeZone('Europe/Paris');

        $rows = $cal->searchEvents('', 'client', '2026-12-10', '2026-12-11', 10);

        $this->assertSame([], $cal->apiCalls);
        $args = $this->toolCalls()[0]['req']['params']['arguments'];
        $this->assertSame('2026-12-10T00:00:00', $args['startTime'], 'heure locale, sans décalage ni Z');
        $this->assertSame('2026-12-12T00:00:00', $args['endTime'], 'fin de journée exclusive, comme la voie API');
        $this->assertSame('Europe/Paris', $args['timeZone']);
        $this->assertSame('client', $args['fullText']);
        $this->assertSame('startTime', $args['orderBy']);
        $this->assertArrayNotHasKey('calendarId', $args, 'agenda principal : le défaut du serveur');

        // Même mise en forme que la voie API (eventRows partagée), annulés écartés.
        $this->assertSame(UserCalendarService::eventRows([self::evenement(), self::evenement(['id' => 'occ_20261211', 'summary' => 'Hebdo', 'recurringEventId' => 'serie1', 'location' => 'Nantes', 'start' => ['date' => '2026-12-11'], 'end' => ['date' => '2026-12-12']])], 'primary'), $rows);
        $this->assertSame('17j7744nmn0mcdvudbcdcb7847', $rows[0]['id']);
        $this->assertTrue($rows[1]['journee_entiere']);
        $this->assertSame('serie1', $rows[1]['serie']);

        // Un autre agenda est nommé.
        $cal->searchEvents('equipe@group.calendar.google.com', '', '2026-12-10', '', 5);
        $this->assertSame('equipe@group.calendar.google.com', $this->toolCalls()[1]['req']['params']['arguments']['calendarId']);
    }

    public function testLaLectureDUnEvenementParMcpLitLInviteFacultatif(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::CALENDAR]['setting'] => '1']);
        $this->serveur(['get_event' => static fn(array $a): array => self::ok(self::evenement([
            'description' => '<b>Ordre du jour</b> : devis',
            'attendees'   => [
                ['email' => 'moi@exemple.fr', 'organizer' => true, 'self' => true, 'responseStatus' => 'accepted'],
                ['email' => 'zoe@client.fr', 'optionalAttendee' => true, 'responseStatus' => 'needsAction'],
            ],
            'recurrence'  => ['RRULE:FREQ=WEEKLY;BYDAY=TH'],
        ]))]);
        $cal = self::calendar();

        $ev = $cal->readEvent('', '17j7744nmn0mcdvudbcdcb7847', 2000);

        $this->assertSame([], $cal->apiCalls);
        $this->assertSame(['eventId' => '17j7744nmn0mcdvudbcdcb7847'], $this->toolCalls()[0]['req']['params']['arguments']);
        $this->assertSame('Point client', $ev['titre']);
        $this->assertSame('Ordre du jour : devis', $ev['description']);
        $this->assertSame(['moi@exemple.fr (organisateur) (accepté)', 'zoe@client.fr (facultatif)'], $ev['participants']);
        $this->assertTrue($ev['vous_organisez']);
        $this->assertSame(['RRULE:FREQ=WEEKLY;BYDAY=TH'], $ev['recurrence']);
        $this->assertStringStartsWith('https://www.google.com/calendar/event?eid=', $ev['lien']);
    }

    public function testLesAgendasParMcpReconnaissentLePrincipal(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::CALENDAR]['setting'] => '1']);
        $this->serveur(['list_calendars' => static fn(array $a): array => self::ok(['calendars' => [
            ['id' => 'moi@exemple.fr', 'summary' => 'Moi', 'timeZone' => 'Europe/Paris'],
            ['id' => 'c_abc@group.calendar.google.com', 'summary' => 'Équipe', 'description' => 'Partagé', 'timeZone' => 'UTC'],
        ]])]);
        $this->assertSame([
            ['id' => 'moi@exemple.fr', 'nom' => 'Moi', 'principal' => true],
            ['id' => 'c_abc@group.calendar.google.com', 'nom' => 'Équipe', 'principal' => false],
        ], self::calendar()->listCalendars());
    }

    public function testLAgendaRevientALApiQuandLeServeurEstIndisponible(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::CALENDAR]['setting'] => '1']);
        GoogleMcp::overrideTransport(static fn(string $u, array $h, string $p, int $t): array => ['status' => 0, 'headers' => [], 'body' => false]);
        $cal = self::calendar();
        $this->assertSame([], $cal->searchEvents('', '', '2026-12-10', '2026-12-11', 5));
        $this->assertCount(1, $cal->apiCalls, 'lu par l\'API');
    }

    /**
     * Cas de la recette (journal du 2026-12-10 au 15) : le serveur MCP refuse
     * la recherche d'évènements D'UN BLOC (« one or more events are restricted
     * by DLP or grounding policies ») — l'agenda était illisible. L'API, elle,
     * le lit : c'est elle qui répond.
     */
    public function testUnRefusDlpOuGroundingSurLAgendaSeLitParLApi(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::CALENDAR]['setting'] => '1']);
        $refus = static fn(string $quoi): \Closure => static fn(array $a): array => ['isError' => true, 'content' => [['type' => 'text',
            'text' => 'Cannot complete request because one or more ' . $quoi . ' are restricted by DLP or grounding policies.']]];
        $this->serveur([
            'list_calendars' => $refus('calendars'),
            'list_events'    => $refus('events'),
            'get_event'      => $refus('events'),
        ]);
        $cal = self::calendar();
        $this->assertSame([], $cal->searchEvents('', '', '2026-12-10', '2026-12-11', 5));
        $this->assertCount(1, $cal->apiCalls, 'recherche relue par l\'API');
        $this->assertSame([], $cal->listCalendars());
        $this->assertCount(2, $cal->apiCalls, 'liste des agendas relue par l\'API');
        $this->assertCount(2, $this->toolCalls(), 'le serveur MCP est essayé d\'abord, une fois par lecture');
    }

    public function testUnBlocageDeLAdministrateurSurLAgendaNEstJamaisContourne(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::CALENDAR]['setting'] => '1']);
        $this->serveur(['list_events' => static fn(array $a): array => [
            'isError' => true,
            'content' => [['type' => 'text', 'text' => 'Your administrator has blocked third-party agents from performing this action.']],
            '_meta'   => ['google.com/error' => ['details' => [['reason' => 'AdminPolicyBlock']]]],
        ]]);
        $cal = self::calendar();
        try {
            $cal->searchEvents('', '', '2026-12-10', '2026-12-11', 5);
            $this->fail('Le blocage aurait dû remonter.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('bloque cette lecture', $e->getMessage());
        }
        $this->assertSame([], $cal->apiCalls, 'jamais relu par l\'API');
    }

    public function testUneRegleDlpSurGmailNEstJamaisContourneeParLApi(): void
    {
        $this->reglages([GoogleMcp::SERVICES[GoogleMcp::GMAIL]['setting'] => '1']);
        $this->serveur(['search_threads' => static fn(array $a): array => ['isError' => true, 'content' => [['type' => 'text',
            'text' => 'Cannot complete request because one or more threads are restricted by DLP or grounding policies.']]]]);
        $gmail = self::gmail();
        try {
            $gmail->search('facture', 5);
            $this->fail('Le refus aurait dû remonter.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('protégées par une règle de protection des données', $e->getMessage());
        }
        $this->assertSame([], $gmail->apiCalls, 'jamais relu par l\'API');
    }

    // ===================== Essai de l'administration =====================

    public function testLEssaiListeLesOutilsPuisFaitUneLectureMinimale(): void
    {
        require_once ROOT . '/src/Controllers/GoogleMcpController.php';
        $this->serveur(['search_threads' => static fn(array $a): array => self::ok(['threads' => [['id' => 'x']]])]);
        $probe = GoogleMcp::probe(self::gmail(), GoogleMcp::GMAIL);
        $this->assertSame(['tools' => 1, 'call' => true, 'passed' => ['search_threads'], 'failed' => '', 'error' => null, 'masked' => []], $probe);
        $call = $this->toolCalls()[0]['req']['params'];
        $this->assertSame('search_threads', $call['name']);
        $this->assertSame(['query' => 'in:inbox', 'pageSize' => 10, 'view' => 'THREAD_VIEW_METADATA_ONLY'], $call['arguments'], 'sans objet ni extrait : aucun contenu lu');

        // Google masque des emails à MIA : l'essai réussit et le dit.
        $this->serveur(['search_threads' => static fn(array $a): array => self::ok(['threads' => [['id' => 'x']],
            'omittedContent' => ['omittedReasonCounts' => [['reason' => 'DATA_PROTECTION_POLICY', 'omittedCount' => 9]]]])]);
        $probe = GoogleMcp::probe(self::gmail(), GoogleMcp::GMAIL);
        $this->assertNull($probe['error']);
        $this->assertStringContainsString('DATA_PROTECTION_POLICY ×9', $probe['masked']['search_threads']);
        $note = GoogleMcpController::maskedNote();
        $this->assertStringContainsString('par l\'API', $note);
        $this->assertStringContainsString('External data access', $note);
        $ctrl = (string)file_get_contents(ROOT . '/src/Controllers/GoogleMcpController.php');
        $this->assertStringContainsString("if (\$probe['masked'] !== [])", $ctrl);

        // Agenda : l'agenda principal, puis la liste des agendas.
        $this->serveur([
            'list_events'    => static fn(array $a): array => ['isError' => true, 'content' => [['type' => 'text', 'text' => 'non']], '_meta' => ['google.com/error' => ['details' => [['reason' => 'AdminPolicyBlock']]]]],
            'list_calendars' => static fn(array $a): array => self::ok(['calendars' => []]),
        ]);
        $probe = GoogleMcp::probe(self::calendar(), GoogleMcp::CALENDAR);
        $this->assertSame([], $probe['passed']);
        $this->assertSame('list_events', $probe['failed']);
        $this->assertSame(McpException::BLOCKED, $probe['error']->kind);
        $this->assertStringContainsString('Agent access management', GoogleMcpController::probeRefusal(GoogleMcp::CALENDAR, $probe['passed'], $probe['failed'], $probe['error']));

        // Cas de la recette : l'agenda principal se lit, la liste est refusée
        // d'un bloc (un agenda protégé par une règle DLP ou IA).
        $this->serveur([
            'list_events'    => static fn(array $a): array => self::ok(['events' => [self::evenement()]]),
            'list_calendars' => static fn(array $a): array => ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Cannot complete request because one or more calendars are restricted by DLP or grounding policies.']]],
        ]);
        $probe = GoogleMcp::probe(self::calendar(), GoogleMcp::CALENDAR);
        $this->assertSame(['list_events'], $probe['passed']);
        $this->assertSame('list_calendars', $probe['failed']);
        $this->assertSame(McpException::PROTECTED, $probe['error']->kind);
        $this->assertSame(['pageSize' => 1], $this->toolCalls()[0]['req']['params']['arguments'], 'un seul évènement, agenda principal');
        $msg = GoogleMcpController::probeRefusal(GoogleMcp::CALENDAR, $probe['passed'], $probe['failed'], $probe['error']);
        $this->assertStringContainsString('lit votre agenda principal', $msg);
        $this->assertStringContainsString('refuse la liste de vos agendas', $msg);
        $this->assertStringContainsString('gardez Google Agenda sur l\'API', $msg);
        $this->assertStringNotContainsString('sans le contourner', $msg, 'l\'Agenda est relu par l\'API : le message ne dit plus le contraire');
        // Message d'un refus : l'Agenda est relu par l'API, Drive et Gmail non.
        $dlp = new McpException(McpException::PROTECTED, 'p');
        $this->assertStringContainsString('lit alors par l\'API', GoogleMcp::explain($dlp, GoogleMcp::CALENDAR));
        $this->assertStringContainsString('ne le contourne pas', GoogleMcp::explain($dlp, GoogleMcp::GMAIL));
        $this->assertStringContainsString('ne le contourne pas', GoogleMcp::explain($dlp, GoogleMcp::DRIVE));

        // Outil absent du serveur : essai non concluant.
        $this->serveur(['list_events' => static fn(array $a): array => self::ok(['events' => []])]);
        $probe = GoogleMcp::probe(self::calendar(), GoogleMcp::CALENDAR);
        $this->assertFalse($probe['call']);
        $this->assertSame('list_calendars', $probe['failed']);
    }

    public function testLeRegistreEtLesMessagesNommentLeBonService(): void
    {
        $this->assertSame([GoogleMcp::DRIVE, GoogleMcp::GMAIL, GoogleMcp::CALENDAR], array_keys(GoogleMcp::SERVICES));
        $this->assertSame('https://gmailmcp.googleapis.com/mcp/v1', GoogleMcp::url(GoogleMcp::GMAIL));
        $this->assertSame('https://calendarmcp.googleapis.com/mcp/v1', GoogleMcp::url(GoogleMcp::CALENDAR));
        // Tasks : identifiants MCP ≠ API (doc de Google) — jamais au registre.
        $this->assertFalse(GoogleMcp::has('tasks'));
        foreach (GoogleMcp::SERVICES as $key => $def) {
            $this->assertTrue(class_exists($def['service']), $key);
            $this->assertTrue(is_subclass_of($def['service'], GoogleUserApiService::class), $key);
        }
        $disabled = GoogleMcp::explain(new McpException(McpException::DISABLED, 'x', 403, '123456789012'), GoogleMcp::GMAIL);
        $this->assertStringContainsString('Gmail MCP API', $disabled);
        $this->assertStringContainsString('123456789012', $disabled);
        $this->assertStringContainsString('calendarmcp.googleapis.com', GoogleMcp::explain(new McpException(McpException::NETWORK, 'x'), GoogleMcp::CALENDAR));

        $url = GoogleMcp::enableApisUrl('123456789012');
        foreach (['drivemcp.googleapis.com', 'gmailmcp.googleapis.com', 'calendarmcp.googleapis.com'] as $h) {
            $this->assertStringContainsString($h, $url);
        }
        $this->assertStringEndsWith('&project=123456789012', $url);
        $this->assertSame('123456789012', GoogleMcp::projectNumber('123456789012-abc.apps.googleusercontent.com'));
    }

    public function testCablage(): void
    {
        $classes = (string)file_get_contents(ROOT . '/config/classes.php');
        $boot    = (string)file_get_contents(ROOT . '/tests/bootstrap.php');
        foreach (['src/Connectors/GoogleMcp.php', 'src/Gmail/GmailMcp.php', 'src/Calendar/CalendarMcp.php'] as $f) {
            $this->assertStringContainsString($f, $classes);
            $this->assertStringContainsString('/' . $f, $boot);
        }
        // Le socle après le client, les services MCP après leur service.
        $this->assertLessThan(strpos($classes, 'src/Connectors/GoogleMcp.php'), strpos($classes, 'src/Connectors/McpHttpClient.php'));
        $this->assertLessThan(strpos($classes, 'src/Gmail/GmailMcp.php'), strpos($classes, 'src/Gmail/UserGmailService.php'));

        foreach ([ConnectorRegistry::DRIVE => 'drive', ConnectorRegistry::GMAIL => 'gmail', ConnectorRegistry::CALENDAR => 'calendar'] as $c => $anchor) {
            $this->assertSame('/admin/connectors/google-mcp#' . $anchor, ConnectorRegistry::row($c)['settings_url']);
        }
        $this->assertNull(ConnectorRegistry::row(ConnectorRegistry::TASKS)['settings_url']);

        // Les lectures du chat passent par le socle ; les écritures, jamais.
        $gmail = (string)file_get_contents(ROOT . '/src/Gmail/UserGmailService.php');
        $this->assertSame(2, substr_count($gmail, 'GoogleMcp::read('));
        $cal = (string)file_get_contents(ROOT . '/src/Calendar/UserCalendarService.php');
        $this->assertSame(3, substr_count($cal, 'GoogleMcp::read('));
        foreach (['create_draft', 'send_message', 'create_event', 'update_event', 'delete_event'] as $write) {
            $this->assertStringNotContainsString("'" . $write . "'", $gmail . $cal . (string)file_get_contents(ROOT . '/src/Gmail/GmailMcp.php') . (string)file_get_contents(ROOT . '/src/Calendar/CalendarMcp.php'));
        }
        // Les dates des emails suivent le fuseau du navigateur ; une liste
        // amputée par Google n'est jamais rendue au modèle (repli API).
        $tools = (string)file_get_contents(ROOT . '/src/Agent/Tools/GmailTools.php');
        $this->assertStringContainsString('$gmail->setTimeZone($turn->timeZone)', $tools);
        $this->assertStringNotContainsString('emails_ecartes_par_google', $tools);
        $this->assertStringContainsString('self::assertComplete($payload', (string)file_get_contents(ROOT . '/src/Gmail/GmailMcp.php'));
        // Journaux : domaine Connecteurs.
        $this->assertStringContainsString('(?:Drive|Gmail|Agenda|Google) MCP', (string)file_get_contents(ROOT . '/src/Logs/LogCatalog.php'));
    }

    public function testSeuleUneAdresseDeLaConsoleGoogleCloudDevientUnLien(): void
    {
        $ok = 'https://console.cloud.google.com/apis/library/gmailmcp.googleapis.com?project=988105215539';
        $this->assertSame($ok, GoogleMcp::consoleUrl($ok));
        // Forme de l'adresse d'activation que Google met dans son refus.
        $dev = 'https://console.developers.google.com/apis/api/gmailmcp.googleapis.com/overview?project=988105215539';
        $this->assertSame($dev, GoogleMcp::consoleUrl($dev));
        foreach (['', 'http://console.cloud.google.com/x', 'https://evil.example/x', 'https://console.cloud.google.com.evil.fr/',
                  'javascript:alert(1)', 'https://console.cloud.google.com/a"><script>'] as $bad) {
            $this->assertSame('', GoogleMcp::consoleUrl($bad), $bad);
        }
    }

    /** La carte d'un service, rendue comme par la page et par chaque geste. */
    private function carte(array $sv, ?array $notice = null): string
    {
        $_SESSION = $_SESSION ?? [];
        $key = GoogleMcp::GMAIL;
        $sv += ['label' => 'Gmail', 'api' => 'Gmail MCP API', 'enabled' => false, 'visible' => true,
                'linked' => true, 'probe' => null, 'api_url' => 'https://console.cloud.google.com/apis/library/gmailmcp.googleapis.com'];
        ob_start();
        require ROOT . '/templates/admin/partials/google-mcp-card.php';
        return (string)ob_get_clean();
    }

    public function testLaCarteProposeUnSeulGestePourActiverEtMontreLeResultatSurPlace(): void
    {
        // Lu par l'API : « Essayer et activer » (essai puis activation) et
        // « Tester seulement » ; plus d'interrupteur à enregistrer à part.
        $html = $this->carte([]);
        $this->assertStringContainsString('data-gmcp-card', $html);
        $this->assertStringContainsString('Essayer et activer', $html);
        $this->assertStringContainsString('Tester seulement', $html);
        $this->assertStringNotContainsString('Revenir à l', $html);
        $this->assertStringNotContainsString('ios-switch', $html);
        $this->assertStringContainsString('name="enabled" value="1"', $html);
        $this->assertSame(2, substr_count($html, 'data-busy="Essai en cours…"'));
        $this->assertStringContainsString('data-gmcp-result', $html);

        // Lu par le serveur MCP : « Tester à nouveau » et « Revenir à l'API ».
        $on = $this->carte(['enabled' => true]);
        $this->assertStringContainsString('Revenir à l', $on);
        $this->assertStringContainsString('Tester à nouveau', $on);
        $this->assertStringNotContainsString('Essayer et activer', $on);
        $this->assertStringContainsString('name="enabled" value="0"', $on);

        // Compte non relié : l'essai est impossible et la carte dit pourquoi ;
        // revenir à l'API reste possible.
        $off = $this->carte(['linked' => false]);
        $this->assertSame(2, substr_count($off, ' disabled>'));
        $this->assertStringContainsString('Relier mon compte', $off);
        $this->assertStringContainsString('href="/settings/connections#connector-gmail"', $off);
        $onSansCompte = $this->carte(['enabled' => true, 'linked' => false]);
        $this->assertMatchesRegularExpression('/value="0">\s*<button type="submit" class="btn-secondary" data-busy="[^"]+">/', $onSansCompte);

        // Résultat du geste : dans la carte, échappé, avec le lien de la console.
        $fresh = $this->carte([], ['ok' => false, 'title' => 'Pas activé', 'message' => '<script>x</script> API à activer',
            'url' => 'https://console.cloud.google.com/apis/library/gmailmcp.googleapis.com', 'service' => GoogleMcp::GMAIL]);
        $this->assertStringContainsString('gmcp-result is-err is-fresh', $fresh);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $fresh);
        $this->assertStringNotContainsString('<script>x', $fresh);
        $this->assertStringContainsString('Ouvrir dans Google Cloud', $fresh);
        // Le résultat d'une AUTRE carte n'apparaît pas ici.
        $autre = $this->carte([], ['ok' => true, 'title' => 'Activé', 'message' => '', 'url' => '', 'service' => GoogleMcp::DRIVE]);
        $this->assertStringNotContainsString('class="gmcp-result ', $autre);

        // Sans geste : le dernier essai gardé, non mis en avant.
        $kept = $this->carte(['probe' => ['ok' => true, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'message' => 'répond', 'url' => '']]);
        $this->assertStringContainsString('Dernier essai réussi', $kept);
        $this->assertStringContainsString('gmcp-result is-ok"', $kept);
    }

    public function testActiverNePasseAuServeurMcpQueSiLEssaiReussit(): void
    {
        $c = (string)file_get_contents(ROOT . '/src/Controllers/GoogleMcpController.php');
        $save = substr($c, strpos($c, 'public function save(): void'), strpos($c, 'public function test(): void') - strpos($c, 'public function save(): void'));
        $probe = strpos($save, 'self::probe(');
        $refus = strpos($save, "if (!\$res['ok'])");
        $set   = strpos($save, 'GoogleMcp::setEnabled(');
        $this->assertNotFalse($probe);
        $this->assertTrue($probe < $refus && $refus < $set, 'essai, refus sans activation, puis activation');
        $this->assertStringContainsString('self::respond(', substr($save, $refus, $set - $refus));
        // Chaque geste répond par la carte redessinée (rendu unique).
        $this->assertStringContainsString("\$out['html'] = self::cardHtml(", $c);
        $this->assertStringContainsString("require ROOT . '/templates/admin/partials/google-mcp-card.php'", $c);
        $page = (string)file_get_contents(ROOT . '/templates/admin/connectors-google-mcp.php');
        $this->assertStringContainsString("require ROOT . '/templates/admin/partials/google-mcp-card.php'", $page);
        $this->assertStringContainsString('/assets/js/google-mcp.js', $page);

        // Le script : carte remplacée sur place, libellé d'attente lu dans la
        // page, formulaire ordinaire en repli ; aucun texte à traduire.
        $js = (string)file_get_contents(ROOT . '/public/assets/js/google-mcp.js');
        foreach (["'Accept': 'application/json'", 'dataset.busy', 'replaceWith(', 'form.submit()', "data.code === 'csrf'", 'aria-busy'] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
        $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $js);
        $this->assertDoesNotMatchRegularExpression("/'[^']*[àâéèêëîïôûùç][^']*'/u", (string)$code);
    }
}
