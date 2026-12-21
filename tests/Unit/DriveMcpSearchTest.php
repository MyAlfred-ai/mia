<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Recherche Google Drive par le serveur MCP de Google, filtres, fichiers
 * récents, et repli sur l'API Drive.
 *
 * Aucun réseau : le transport du client MCP est remplacé par une fermeture qui
 * joue le serveur (initialisation, session, flux SSE, refus de Google), et
 * l'aiguillage (DriveSearch::execute) ne connaît les moteurs que par des
 * fermetures. Les refus simulés reprennent la FORME des erreurs de Google
 * (raison SERVICE_DISABLED, projet, adresse d'activation).
 */
final class DriveMcpSearchTest extends TestCase
{
    /** @var list<array{headers:array<int,string>,body:array}> */
    private array $sent = [];

    /**
     * Faux serveur MCP : rend les réponses de `$replies` dans l'ordre, en
     * enregistrant chaque requête (en-têtes et corps décodé).
     *
     * @param list<array{status:int,headers?:array<string,string>,body:string|false}> $replies
     */
    private function transport(array $replies): \Closure
    {
        $this->sent = [];
        return function (string $url, array $headers, string $payload, int $timeout) use (&$replies): array {
            $this->sent[] = ['headers' => $headers, 'body' => (array)json_decode($payload, true)];
            $r = array_shift($replies) ?? ['status' => 500, 'body' => '{}'];
            return ['status' => $r['status'], 'headers' => $r['headers'] ?? [], 'body' => $r['body']];
        };
    }

    private static function rpc(int $id, array $result): string
    {
        return (string)json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private static function initOk(string $session = 'sess-1', int $id = 1): array
    {
        return [
            'status'  => 200,
            'headers' => ['Content-Type' => 'application/json', 'Mcp-Session-Id' => $session],
            'body'    => self::rpc($id, ['protocolVersion' => '2025-06-18', 'capabilities' => ['tools' => []]]),
        ];
    }

    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $h) {
            if (stripos($h, $name . ':') === 0) {
                return trim(substr($h, strlen($name) + 1));
            }
        }
        return null;
    }

    private function client(\Closure $transport, ?array &$forces = null): McpHttpClient
    {
        $forces = [];
        return new McpHttpClient(DriveMcp::URL, function (bool $force) use (&$forces): string {
            $forces[] = $force;
            return $force ? 'jeton-neuf' : 'jeton-1';
        }, $transport);
    }

    // ---------- Client MCP : protocole ----------

    public function testInitialiseUneFoisPuisPorteSessionEtVersion(): void
    {
        $sse = "event: message\ndata: " . json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => []])
            . "\n\nevent: message\ndata: " . self::rpc(2, ['content' => [['type' => 'text', 'text' => '{"files":[]}']]]) . "\n\n";
        $c = $this->client($this->transport([
            self::initOk(),
            ['status' => 202, 'body' => ''],
            ['status' => 200, 'headers' => ['content-type' => 'text/event-stream'], 'body' => $sse],
            ['status' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => self::rpc(3, ['tools' => [['name' => 'search_files']]])],
        ]));

        $res = $c->callTool('search_files', ['query' => 'x']);
        $this->assertSame(['files' => []], McpHttpClient::toolPayload($res), 'La réponse vient du flux SSE, après une notification du serveur.');
        $this->assertCount(1, $c->listTools());

        $this->assertSame('initialize', $this->sent[0]['body']['method']);
        $this->assertNull(self::header($this->sent[0]['headers'], 'MCP-Protocol-Version'), 'Pas de version négociée avant l\'initialisation.');
        $this->assertSame('notifications/initialized', $this->sent[1]['body']['method']);
        $this->assertArrayNotHasKey('id', $this->sent[1]['body'], 'Une notification ne porte pas d\'identifiant.');
        foreach ([2, 3] as $i) {
            $this->assertSame('sess-1', self::header($this->sent[$i]['headers'], 'Mcp-Session-Id'));
            $this->assertSame('2025-06-18', self::header($this->sent[$i]['headers'], 'MCP-Protocol-Version'));
            $this->assertSame('Bearer jeton-1', self::header($this->sent[$i]['headers'], 'Authorization'));
            $this->assertStringContainsString('text/event-stream', (string)self::header($this->sent[$i]['headers'], 'Accept'));
        }
        $this->assertCount(4, $this->sent, 'Une seule initialisation par client.');
    }

    public function testUn401EstRejoueUneFoisAvecUnJetonRafraichi(): void
    {
        $c = $this->client($this->transport([
            ['status' => 401, 'body' => '{"error":"invalid_token"}'],
            self::initOk(),
            ['status' => 202, 'body' => ''],
            ['status' => 200, 'body' => self::rpc(2, ['tools' => []])],
        ]), $forces);
        $this->assertSame([], $c->listTools());
        // Rafraîchi UNE fois après le 401 ; ensuite le fournisseur rend le jeton
        // en cache (dans la vraie vie : celui qui vient d'être rafraîchi).
        $this->assertSame([false, true, false, false], $forces);
        $this->assertSame('Bearer jeton-neuf', self::header($this->sent[1]['headers'], 'Authorization'));
    }

    public function testUn401QuiPersisteNEstPasUneConnexionRevoquee(): void
    {
        $c = $this->client($this->transport([
            ['status' => 401, 'body' => '{}'],
            ['status' => 401, 'body' => '{"error":{"code":401,"message":"Request had invalid authentication credentials."}}'],
        ]));
        try {
            $c->listTools();
            $this->fail('Un 401 persistant doit lever.');
        } catch (McpException $e) {
            $this->assertSame(McpException::UNAUTHORIZED, $e->kind);
            $this->assertSame(401, $e->status);
        }
        // Garde sur le CODE : le client ne touche jamais à la connexion Drive
        // (markRevoked couperait aussi la recherche par l'API, qui marche).
        $src = (string)file_get_contents(ROOT . '/src/Connectors/McpHttpClient.php');
        $this->assertStringNotContainsString('markRevoked', $src);
        $this->assertStringNotContainsString('UserDriveToken', $src);
    }

    public function testServiceNonActiveNommeLeProjetEtLaPageDActivation(): void
    {
        $body = (string)json_encode(['error' => [
            'code'    => 403,
            'message' => 'Drive MCP API has not been used in project 988105215539 before or it is disabled.',
            'status'  => 'PERMISSION_DENIED',
            'details' => [[
                '@type'    => 'type.googleapis.com/google.rpc.ErrorInfo',
                'reason'   => 'SERVICE_DISABLED',
                'metadata' => [
                    'consumer'      => 'projects/988105215539',
                    'service'       => 'drivemcp.googleapis.com',
                    'activationUrl' => 'https://console.developers.google.com/apis/api/drivemcp.googleapis.com/overview?project=988105215539',
                ],
            ]],
        ]], JSON_UNESCAPED_SLASHES);
        $c = $this->client($this->transport([['status' => 403, 'body' => $body]]));
        try {
            $c->listTools();
            $this->fail('Le refus doit lever.');
        } catch (McpException $e) {
            $this->assertSame(McpException::DISABLED, $e->kind);
            $this->assertSame('988105215539', $e->project);
            $this->assertSame('https://console.developers.google.com/apis/api/drivemcp.googleapis.com/overview?project=988105215539', $e->activationUrl);
            $this->assertStringContainsString('988105215539', DriveMcp::explain($e));
        }
    }

    public function testLAdresseDActivationNeVientQueDeLaConsoleGoogle(): void
    {
        $this->assertSame('', McpHttpClient::activationUrl('{"activationUrl":"https://evil.example/console.cloud.google.com/x"}'));
        $this->assertSame('https://console.cloud.google.com/apis/library/drivemcp.googleapis.com', McpHttpClient::activationUrl('voir https://console.cloud.google.com/apis/library/drivemcp.googleapis.com" ensuite'));
        // Corps JSON qui écrit les « / » en « \/ ».
        $this->assertSame('https://console.developers.google.com/apis/api/drivemcp.googleapis.com/overview?project=1',
            McpHttpClient::activationUrl(json_encode(['activationUrl' => 'https://console.developers.google.com/apis/api/drivemcp.googleapis.com/overview?project=1'])));
    }

    public function testUneSessionExpireeEstReouverteUneFois(): void
    {
        $c = $this->client($this->transport([
            self::initOk('ancienne'),
            ['status' => 202, 'body' => ''],
            ['status' => 404, 'body' => '{}'],
            self::initOk('nouvelle', 3),
            ['status' => 202, 'body' => ''],
            ['status' => 200, 'body' => self::rpc(4, ['tools' => [['name' => 'a'], ['name' => 'b']]])],
        ]));
        $this->assertCount(2, $c->listTools());
        $this->assertSame('ancienne', self::header($this->sent[2]['headers'], 'Mcp-Session-Id'));
        $this->assertNull(self::header($this->sent[3]['headers'], 'Mcp-Session-Id'), 'Nouvelle initialisation sans l\'ancienne session.');
        $this->assertSame('nouvelle', self::header($this->sent[5]['headers'], 'Mcp-Session-Id'));
    }

    public function testErreurJsonRpcEtPanneReseau(): void
    {
        $c = $this->client($this->transport([
            self::initOk(),
            ['status' => 202, 'body' => ''],
            ['status' => 200, 'body' => (string)json_encode(['jsonrpc' => '2.0', 'id' => 2, 'error' => ['code' => -32602, 'message' => 'Invalid query']])],
        ]));
        try {
            $c->callTool('search_files', []);
            $this->fail();
        } catch (McpException $e) {
            $this->assertSame(McpException::RPC, $e->kind);
            $this->assertStringContainsString('Invalid query', $e->getMessage());
        }

        $c = $this->client($this->transport([['status' => 0, 'body' => false]]));
        try {
            $c->listTools();
            $this->fail();
        } catch (McpException $e) {
            $this->assertSame(McpException::NETWORK, $e->kind);
        }
    }

    public function testContenuDUnResultatDOutil(): void
    {
        $this->assertSame(['files' => [1]], McpHttpClient::toolPayload(['structuredContent' => ['files' => [1]], 'content' => [['type' => 'text', 'text' => 'x']]]));
        $this->assertSame(['files' => [2]], McpHttpClient::toolPayload(['content' => [['type' => 'text', 'text' => '{"files":[2]}']]]));
        $this->assertSame(['texte' => 'Pas de JSON'], McpHttpClient::toolPayload(['content' => [['type' => 'text', 'text' => 'Pas de JSON']]]));
        $this->assertSame([], McpHttpClient::toolPayload([]));
    }

    // ---------- Filtres ----------

    public function testLesDatesSontLuesDansLeFuseauEtLaBorneDeFinEstIncluse(): void
    {
        $f = DriveSearchFilters::fromArgs(['modifie_apres' => '2026-03-01', 'modifie_avant' => '2026-03-31'], 'Europe/Paris');
        $this->assertSame('2026-02-28T23:00:00Z', $f['after']);
        $this->assertSame('2026-03-31T22:00:00Z', $f['before'], 'Fin exclusive au lendemain, heure d\'été comprise.');
    }

    public function testUneValeurIllisibleEstRefuseeAuModele(): void
    {
        foreach ([
            ['modifie_apres' => '01/03/2026'],
            ['modifie_avant' => '2026-02-30'],
            ['type_fichier' => 'tableau'],
            ['proprietaire' => 'Paul'],
            ['partage_par' => 'moi'],
            ['tri' => 'date'],
            ['modifie_apres' => '2026-04-01', 'modifie_avant' => '2026-03-01'],
        ] as $args) {
            try {
                DriveSearchFilters::fromArgs($args);
                $this->fail('Refus attendu : ' . json_encode($args));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testLesFiltresSEcriventDansLesDeuxLangages(): void
    {
        $f = DriveSearchFilters::fromArgs([
            'type_fichier'      => 'tableur',
            'modifie_apres'     => '2026-01-01',
            'proprietaire'      => 'moi',
            'partage_par'       => 'Paul.Martin@Exemple.fr',
            'partages_avec_moi' => 'true',
            'suivis'            => true,
        ]);
        $mcp = implode(' and ', DriveSearchFilters::mcpClauses($f));
        $this->assertStringContainsString("mimeType = 'application/vnd.google-apps.spreadsheet'", $mcp);
        $this->assertStringContainsString("mimeType = 'text/csv'", $mcp);
        $this->assertStringContainsString("modifiedTime >= '2026-01-01T00:00:00Z'", $mcp);
        $this->assertStringContainsString("owner = 'me'", $mcp);
        $this->assertStringContainsString("sharedFrom = 'paul.martin@exemple.fr'", $mcp);
        $this->assertStringContainsString('sharedWithMe = true', $mcp);
        $this->assertStringContainsString('starred = true', $mcp);

        $rest = DriveSearchFilters::restClauses($f);
        $this->assertStringContainsString("'me' in owners", $rest['clause']);
        $this->assertStringNotContainsString('sharedFrom', $rest['clause'], 'L\'API Drive ne connaît pas sharedFrom.');
        $this->assertSame(['partage_par'], $rest['unsupported']);

        $img = DriveSearchFilters::mcpClauses(DriveSearchFilters::fromArgs(['type_fichier' => 'image']));
        $this->assertSame(["mimeType contains 'image/'"], $img);
        $this->assertTrue(DriveSearchFilters::isEmpty(DriveSearchFilters::fromArgs(['tri' => 'modification'])), 'Un tri n\'est pas un filtre.');
    }

    // ---------- Moteur MCP de Google ----------

    public function testLaRequeteCouvreLesDeuxFormesEtLeSousArbre(): void
    {
        $tokens = UserDriveService::searchTokens('Réunion Durand');
        $q = DriveMcp::buildQuery($tokens, true, 'abc123', 'fichier', DriveSearchFilters::fromArgs(['type_fichier' => 'pdf']));
        $this->assertSame(
            "((fullText contains 'Réunion' or fullText contains 'reunion') and (fullText contains 'Durand' or fullText contains 'durand'))"
            . " and 'abc123' in ancestors and mimeType != 'application/vnd.google-apps.folder'"
            . " and mimeType = 'application/pdf' and trashed = false",
            $q
        );
        $this->assertStringContainsString(' or (fullText', DriveMcp::buildQuery($tokens, false, '', '', DriveSearchFilters::fromArgs([])));
        $this->assertSame("fullText contains 'l\\'été' and trashed = false", DriveMcp::buildQuery([['brut' => "l'été", 'norme' => "l'été"]], true, '', '', DriveSearchFilters::fromArgs([])));
        $this->assertSame('sharedWithMe = true and trashed = false', DriveMcp::buildQuery([], true, '', '', DriveSearchFilters::fromArgs(['partages_avec_moi' => true])));
    }

    public function testUnFichierDuServeurPrendLaFormeDeLaRecherche(): void
    {
        $row = DriveMcp::mapFile([
            'id'                    => 'f1',
            'title'                 => 'Devis Durand.pdf',
            'mimeType'              => 'application/pdf',
            'modifiedTime'          => '2026-03-12T09:00:00Z',
            'fileSize'              => '20480',
            'contentSnippet'        => "<b>Devis</b>   n° 42\n pour la société Durand " . str_repeat('lorem ipsum ', 80),
            'ownerName'             => 'Paul Martin',
            'owner'                 => 'paul@exemple.fr',
            'lastModifyingUserName' => 'Axel',
            'viewUrl'               => 'https://drive.google.com/file/d/f1/view',
            'starred'               => true,
        ]);
        foreach (['id', 'nom', 'type', 'modifie', 'taille', 'dossier', 'lisible'] as $k) {
            $this->assertArrayHasKey($k, $row, 'Clé lue par les filtres de workflow et la consigne : ' . $k);
        }
        $this->assertSame('PDF', $row['type']);
        $this->assertSame(20480, $row['taille']);
        $this->assertTrue($row['lisible']);
        $this->assertFalse($row['dossier']);
        $this->assertStringStartsWith('Devis n° 42 pour la société Durand', $row['extrait']);
        $this->assertLessThanOrEqual(DriveMcp::SNIPPET_MAX + 1, mb_strlen($row['extrait']));
        $this->assertSame('Paul Martin', $row['proprietaire']);
        $this->assertSame('Axel', $row['modifie_par']);
        $this->assertSame('https://drive.google.com/file/d/f1/view', $row['lien']);
        $this->assertTrue($row['suivi']);
        $this->assertArrayNotHasKey('consulte', $row, 'Une clé vide est omise.');

        $folder = DriveMcp::mapFile(['id' => 'd1', 'title' => 'INITECH', 'mimeType' => UserDriveService::MIME_FOLDER, 'viewUrl' => 'javascript:alert(1)']);
        $this->assertTrue($folder['dossier']);
        $this->assertFalse($folder['lisible']);
        $this->assertArrayNotHasKey('lien', $folder, 'Un lien qui n\'est pas https ne passe pas.');
    }

    public function testRechercheDeBoutEnBoutAvecSecondePasse(): void
    {
        $files = ['files' => [
            ['id' => 'a', 'title' => 'Compte rendu salon', 'mimeType' => 'application/vnd.google-apps.document'],
            ['id' => 'b', 'title' => 'salon', 'mimeType' => UserDriveService::MIME_FOLDER],
        ]];
        $mcp = DriveMcp::forDrive($this->createDriveStub(), $this->transport([
            self::initOk(),
            ['status' => 202, 'body' => ''],
            ['status' => 200, 'body' => self::rpc(2, ['structuredContent' => ['files' => []]])],
            ['status' => 200, 'body' => self::rpc(3, ['structuredContent' => $files])],
        ]));
        $rows = $mcp->search(UserDriveService::searchTokens('salon Lyon'), 5, '', '', DriveSearchFilters::fromArgs(['tri' => 'modification']));

        $this->assertSame(['a', 'b'], array_column($rows, 'id'), 'Ordre de pertinence de Google gardé (aucun titre égal à la requête).');
        $q1 = $this->sent[2]['body']['params']['arguments'];
        $q2 = $this->sent[3]['body']['params']['arguments'];
        $this->assertStringContainsString(' and (fullText', $q1['query']);
        $this->assertStringContainsString(' or (fullText', $q2['query'], 'Seconde passe : au moins un mot.');
        $this->assertSame('modifiedTime desc', $q1['orderBy']);
        $this->assertSame('BRIEF', $q1['snippetVerbosity']);
        $this->assertTrue($q1['includeRichMetadata']);
        $this->assertSame(5, $q1['pageSize']);
    }

    public function testLeTitreExactPasseEnTete(): void
    {
        $tokens = UserDriveService::searchTokens('initech');
        $rows = DriveMcp::exactTitleFirst([
            ['id' => '1', 'nom' => 'Notes INITECH 2026'],
            ['id' => '2', 'nom' => 'INITECH'],
            ['id' => '3', 'nom' => 'initech.docx'],
        ], $tokens);
        $this->assertSame(['2', '3', '1'], array_column($rows, 'id'));
    }

    public function testUnOutilEnErreurDevientUnRepli(): void
    {
        $this->expectException(McpException::class);
        DriveMcp::filesFrom(['isError' => true, 'content' => [['type' => 'text', 'text' => 'Invalid query syntax']]]);
    }

    public function testLesRecentsSuiventLOrdreDemande(): void
    {
        $mcp = DriveMcp::forDrive($this->createDriveStub(), $this->transport([
            self::initOk(),
            ['status' => 202, 'body' => ''],
            ['status' => 200, 'body' => self::rpc(2, ['structuredContent' => ['files' => [['id' => 'r', 'title' => 'Budget', 'mimeType' => 'application/pdf']]]])],
        ]));
        $rows = $mcp->recent(3, 'modifies_par_moi');
        $this->assertSame('r', $rows[0]['id']);
        $this->assertSame('list_recent_files', $this->sent[2]['body']['params']['name']);
        $this->assertSame('lastModifiedByMe', $this->sent[2]['body']['params']['arguments']['orderBy']);
        $this->assertSame(array_keys(DriveMcp::RECENT_ORDERS), array_keys(UserDriveService::RECENT_ORDER_BY), 'Mêmes ordres pour les deux moteurs.');
    }

    public function testExplicationsPourLAdministrateur(): void
    {
        $this->assertStringContainsString('AI-powered agent', DriveMcp::explain(new McpException(McpException::UNAUTHORIZED, 'x', 401)));
        $this->assertStringContainsString('AI-powered agent', DriveMcp::explain(new McpException(McpException::FORBIDDEN, 'x', 403)));
        $this->assertStringContainsString('drivemcp.googleapis.com', DriveMcp::explain(new McpException(McpException::NETWORK, 'x')));
        $this->assertSame('988105215539', DriveMcp::projectNumber('988105215539-abcdef.apps.googleusercontent.com'));
        $this->assertSame('', DriveMcp::projectNumber(''));
    }

    // ---------- Aiguillage ----------

    public function testLeServeurMcpServAvantLApi(): void
    {
        $restCalled = false;
        $out = DriveSearch::execute(
            ['requete' => 'devis', 'dossier' => '01-CLIENTS', 'type_fichier' => 'pdf'],
            SearchScope::none(),
            'Europe/Paris',
            function (array $tokens, int $limit, string $folderId, string $type, array $filters): array {
                $this->assertSame('devis', $tokens[0]['norme']);
                $this->assertSame('ID-CLIENTS', $folderId, 'Le dossier est résolu puis passé en identifiant (sous-arbre).');
                $this->assertSame('pdf', $filters['kind']);
                return [['id' => 'x', 'nom' => 'Devis.pdf', 'type' => 'PDF', 'dossier' => false]];
            },
            function () use (&$restCalled): array {
                $restCalled = true;
                return [];
            },
            static fn(string $dossier): string => 'ID-CLIENTS'
        );
        $this->assertFalse($restCalled);
        $this->assertSame('x', $out['resultats'][0]['id']);
    }

    public function testUnRefusDuServeurMcpRetombeSurLApiAvecLesMemesFiltres(): void
    {
        $out = DriveSearch::execute(
            ['requete' => 'devis', 'partage_par' => 'paul@exemple.fr', 'modifie_apres' => '2026-03-01', 'tri' => 'modification'],
            SearchScope::none(),
            'UTC',
            static function (): array {
                throw new McpException(McpException::UNAUTHORIZED, 'refusé', 401);
            },
            function (string $query, int $limit, string $dossier, string $type, string $clause): array {
                $this->assertSame('devis', $query);
                $this->assertSame("modifiedTime >= '2026-03-01T00:00:00Z'", $clause);
                return [
                    ['id' => 'ancien', 'modifie' => '2026-03-02T00:00:00Z'],
                    ['id' => 'recent', 'modifie' => '2026-04-02T00:00:00Z'],
                ];
            },
            static fn(string $d): string => '',
            static fn(): bool => true
        );
        $this->assertSame(['recent', 'ancien'], array_column($out['resultats'], 'id'), 'Tri demandé rejoué sur la page de l\'API.');
        $this->assertStringContainsString('partage_par', $out['note']);
        $this->assertStringContainsString('INCOMPLÈTE', $out['note']);
    }

    public function testRienADemanderOuUnFiltreIllisible(): void
    {
        $never = static fn(): array => throw new \LogicException('aucun moteur ne doit être appelé');
        $out = DriveSearch::execute([], SearchScope::none(), 'UTC', $never, $never, static fn(): string => '');
        $this->assertArrayHasKey('error', $out);
        $out = DriveSearch::execute(['requete' => 'x', 'modifie_apres' => 'hier'], SearchScope::none(), 'UTC', $never, $never, static fn(): string => '');
        $this->assertStringContainsString('AAAA-MM-JJ', $out['error']);

        // Une connexion révoquée (RuntimeException du service) revient au modèle.
        $out = DriveSearch::execute(['requete' => 'x'], SearchScope::none(), 'UTC', null,
            static fn(): array => throw new \RuntimeException('Connexion Google Drive expirée'), static fn(): string => '');
        $this->assertSame('Connexion Google Drive expirée', $out['error']);
    }

    public function testFiltresSeulsSansMotCle(): void
    {
        $out = DriveSearch::execute(['type_fichier' => 'presentation', 'modifie_apres' => '2026-11-01'], SearchScope::none(), 'UTC', null,
            function (string $query, int $limit, string $dossier, string $type, string $clause): array {
                $this->assertSame('', $query);
                $this->assertStringContainsString('application/vnd.google-apps.presentation', $clause);
                return [];
            }, static fn(): string => '');
        $this->assertSame([], $out['resultats']);
    }

    // ---------- Câblage ----------

    public function testCablage(): void
    {
        $classes = (string)file_get_contents(ROOT . '/config/classes.php');
        $boot    = (string)file_get_contents(ROOT . '/tests/bootstrap.php');
        foreach (['src/Connectors/McpException.php', 'src/Connectors/McpHttpClient.php', 'src/Drive/DriveSearchFilters.php', 'src/Drive/DriveMcp.php', 'src/Drive/DriveSearch.php'] as $f) {
            $this->assertStringContainsString($f, $classes);
            $this->assertStringContainsString('/' . $f, $boot);
        }
        $this->assertStringContainsString('src/Controllers/GoogleMcpController.php', $classes);

        $routes = (string)file_get_contents(ROOT . '/public/index.php');
        $this->assertStringContainsString("'/admin/connectors/google-mcp',", $routes);
        $this->assertStringContainsString("'/admin/connectors/google-mcp/settings'", $routes);
        $this->assertStringContainsString("'/admin/connectors/google-mcp/test'", $routes);
        // Ancienne adresse de la page (Drive seul) : redirigée.
        $this->assertStringContainsString("'/admin/connectors/drive',                [GoogleMcpController::class, 'legacyDrive']", $routes);

        $drive = ConnectorRegistry::row(ConnectorRegistry::DRIVE);
        $this->assertSame('/admin/connectors/google-mcp#drive', $drive['settings_url']);

        $tools = (string)file_get_contents(ROOT . '/src/Agent/Tools/DriveTools.php');
        $this->assertStringContainsString("'name'        => 'fichiers_recents_google_drive'", $tools);
        $this->assertStringContainsString("\$toolHandlers['fichiers_recents_google_drive']", $tools);
        $this->assertStringContainsString('DriveSearch::recent(', $tools);
        $this->assertStringContainsString("'enum'        => array_keys(DriveSearchFilters::KINDS)", $tools);

        $chat = (string)file_get_contents(ROOT . '/src/Controllers/ChatController.php');
        $this->assertStringContainsString("'drive_recent'              => 'Fichiers récents de Google Drive'", $chat);
        $this->assertStringContainsString("'fichiers_recents_google_drive' => ['t' => 'drive_recent'", $chat);
        $this->assertStringContainsString('drive_recent:', (string)file_get_contents(ROOT . '/public/assets/js/chat.js'));

        // Éteint par défaut : il faut un réglage côté Google pour qu'il réponde.
        $this->assertSame(DriveMcp::SETTING, GoogleMcp::SERVICES[GoogleMcp::DRIVE]['setting']);
        $this->assertSame(DriveMcp::URL, GoogleMcp::url(GoogleMcp::DRIVE));
        $src = (string)file_get_contents(ROOT . '/src/Connectors/GoogleMcp.php');
        $this->assertStringContainsString("Settings::get(self::SERVICES[\$service]['setting'], '0') === '1'", $src);
        $this->assertSame('https://drivemcp.googleapis.com/mcp/v1', DriveMcp::URL);
    }

    private function createDriveStub(): UserDriveService
    {
        return new class extends UserDriveService {
            public function __construct()
            {
                parent::__construct(1, 'r', 'jeton', '2099-01-01 00:00:00', '', 'test@exemple.fr');
            }

            public function mcpAccessToken(bool $force = false): string
            {
                return 'jeton';
            }
        };
    }
}
