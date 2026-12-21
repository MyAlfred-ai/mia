<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Connecteur SharePoint du chat : logique PURE du service, appels Graph
 * rejoués sans réseau (sous-classe qui remplace `send`, `fetchUnauthenticated`
 * et `pause`), fournisseur d'outils et câblage dans l'application.
 *
 * Les gardes visent ce que dit la documentation Microsoft Graph (relue le
 * 2026-12-17) et les règles de MIA :
 *  - permissions les plus étroites (Sites.Read.All, Sites.ReadWrite.All ;
 *    jamais Files.*, qui ouvrirait le OneDrive personnel) ;
 *  - une création n'écrase JAMAIS un fichier existant ; une modification,
 *    un déplacement, une suppression refusent un élément changé depuis la
 *    carte (If-Match / eTag) ;
 *  - un déplacement ne change pas de bibliothèque (Graph ne le fait pas) ;
 *  - la copie est asynchrone, suivie SANS jeton ;
 *  - un téléchargement passe par l'adresse pré-authentifiée, SANS jeton ;
 *  - toute écriture passe par la file d'approbation, et une suppression n'est
 *    jamais exécutée sans carte (même « sans validation »).
 */
final class UserSharePointServiceTest extends TestCase
{
    private const GRAPH  = 'https://graph.microsoft.com/v1.0';
    private const SITE   = 'contoso.sharepoint.com,11111111-1111-1111-1111-111111111111,22222222-2222-2222-2222-222222222222';
    private const DRIVE  = 'b!AbCdEf123_xyz-Q';
    private const DRIVE2 = 'b!AutreBiblio_42';
    private const ROOT   = '01ROOTROOTROOT';
    private const FILE   = '01FILEFILEFILE';
    private const FOLDER = '01FOLDERFOLDER';
    private const LIST   = '33333333-3333-3333-3333-333333333333';
    private const ALL    = 'Sites.Read.All Sites.ReadWrite.All User.Read offline_access';

    private static function lire(string $chemin): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/' . ltrim($chemin, '/'));
    }

    /**
     * Service dont les appels Graph sont servis par `$routes` (préfixe
     * « MÉTHODE url » → réponse JSON, entier = statut d'erreur, closure,
     * exception, ou `['__headers' => […]]` pour une réponse 202 vide ; le
     * préfixe le plus LONG l'emporte). Chaque appel est noté.
     */
    private static function service(array $routes, string $scope = self::ALL): UserSharePointService
    {
        uksort($routes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        return new class($routes, $scope) extends UserSharePointService {
            public array $calls = [];
            public array $fetched = [];
            public array $downloads = [];
            public int $pauses = 0;

            public function __construct(private array $routes, string $scope)
            {
                parent::__construct(1, 'refresh', 'access', null, $scope, 'alex@example.com');
            }

            protected function send(string $method, string $url, ?array $json = null, array $headers = [], ?string $bytes = null): string
            {
                $this->calls[] = ['method' => $method, 'url' => $url, 'json' => $json, 'headers' => $headers, 'bytes' => $bytes];
                $this->lastResponseHeaders = [];
                foreach ($this->routes as $prefix => $r) {
                    if (!str_starts_with($method . ' ' . $url, $prefix)) {
                        continue;
                    }
                    if ($r instanceof \Closure) {
                        $r = $r($url, $json, $headers, $bytes);
                    }
                    if ($r instanceof \Throwable) {
                        throw $r;
                    }
                    if (is_int($r)) {
                        $this->lastHttpStatus = $r;
                        throw new \RuntimeException('HTTP ' . $r);
                    }
                    $this->lastHttpStatus = 200;
                    if (is_array($r) && isset($r['__headers'])) {
                        $this->lastHttpStatus = 202;
                        $this->lastResponseHeaders = $r['__headers'];
                        return '';
                    }
                    return (string)json_encode($r);
                }
                throw new \RuntimeException('Appel inattendu : ' . $method . ' ' . $url);
            }

            protected function fetchUnauthenticated(string $url, int $maxBytes): array
            {
                $this->fetched[] = $url;
                return $this->downloads[$url] ?? [404, ''];
            }

            protected function pause(int $seconds): void
            {
                $this->pauses++;
            }
        };
    }

    /** Racine de la bibliothèque « Documents partagés » et la liste des bibliothèques du site. */
    private static function libraryRoutes(): array
    {
        return [
            'GET ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/root' => [
                'id' => self::ROOT, 'name' => 'root', 'root' => new \stdClass(), 'folder' => ['childCount' => 2],
                'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Documents%20partages',
                'parentReference' => ['driveId' => self::DRIVE, 'siteId' => self::SITE],
            ],
            'GET ' . self::GRAPH . '/sites/' . rawurlencode(self::SITE) . '/drives' => ['value' => [
                ['id' => self::DRIVE, 'name' => 'Documents partagés', 'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Documents%20partages'],
                ['id' => self::DRIVE2, 'name' => 'Archives', 'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Archives'],
            ]],
        ];
    }

    private static function fileItem(array $extra = []): array
    {
        return $extra + [
            'id' => self::FILE, 'name' => 'Procedure.md', 'size' => 42, 'eTag' => '"{ETAG-1},3"',
            'file' => ['mimeType' => 'text/markdown'],
            'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Documents%20partages/Procedure.md',
            'parentReference' => ['driveId' => self::DRIVE, 'siteId' => self::SITE, 'path' => '/drives/' . self::DRIVE . '/root:'],
            '@microsoft.graph.downloadUrl' => 'https://contoso.sharepoint.com/_layouts/15/download.aspx?UniqueId=x&tempauth=abc',
        ];
    }

    private static function folderItem(string $drive = self::DRIVE, string $id = self::FOLDER): array
    {
        return [
            'id' => $id, 'name' => 'Procédures', 'eTag' => '"{ETAG-F},1"', 'folder' => ['childCount' => 4],
            'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Documents%20partages/Procedures',
            'parentReference' => ['driveId' => $drive, 'siteId' => self::SITE, 'path' => '/drives/' . $drive . '/root:'],
        ];
    }

    private static function itemRoute(string $drive, string $id, array $item): array
    {
        return ['GET ' . self::GRAPH . '/drives/' . rawurlencode($drive) . '/items/' . rawurlencode($id) => $item];
    }

    private static function columns(): array
    {
        return [
            ['name' => 'Title', 'displayName' => 'Titre', 'text' => ['maxLength' => 255], 'required' => true],
            ['name' => 'Montant', 'displayName' => 'Montant', 'currency' => new \stdClass()],
            ['name' => 'Statut', 'displayName' => 'Statut', 'choice' => ['choices' => ['Ouvert', 'Clos']]],
            ['name' => 'Echeance', 'displayName' => 'Échéance', 'dateTime' => ['format' => 'dateOnly']],
            ['name' => 'RdvLe', 'displayName' => 'Rendez-vous', 'dateTime' => ['format' => 'dateTime']],
            ['name' => 'Urgent', 'displayName' => 'Urgent', 'boolean' => new \stdClass()],
            ['name' => 'Client', 'displayName' => 'Client', 'lookup' => ['listId' => 'x']],
            ['name' => 'Total', 'displayName' => 'Total', 'calculated' => ['formula' => '=Montant*2'], 'readOnly' => true],
            ['name' => 'Modified', 'displayName' => 'Modifié', 'dateTime' => new \stdClass(), 'readOnly' => true],
            ['name' => '_UIVersionString', 'displayName' => 'Version', 'text' => new \stdClass()],
            ['name' => 'Cache', 'displayName' => 'Caché', 'text' => new \stdClass(), 'hidden' => true],
        ];
    }

    /** @return list<array> */
    private static function cols(): array
    {
        return array_values(array_filter(array_map([UserSharePointService::class, 'summarizeColumn'],
            json_decode((string)json_encode(self::columns()), true))));
    }

    // ===================== Permissions =====================

    public function testLesPermissionsSontLesPlusEtroites(): void
    {
        $this->assertSame(['offline_access', 'User.Read', 'Sites.Read.All', 'Sites.ReadWrite.All'], MicrosoftSharePointOAuth::SCOPES);
        foreach (MicrosoftSharePointOAuth::SCOPES as $s) {
            $this->assertStringNotContainsString('Files.', $s, 'Files.* ouvrirait aussi le OneDrive personnel.');
            $this->assertStringNotContainsString('FullControl', $s);
            $this->assertStringNotContainsString('Manage', $s);
        }
        $this->assertSame('mssharepoint_', MicrosoftSharePointOAuth::STATE_PREFIX);
        $this->assertTrue(is_subclass_of(MicrosoftSharePointOAuth::class, MicrosoftUserOAuth::class));

        $this->assertTrue(UserSharePointService::grantsRead('Sites.Read.All User.Read'));
        $this->assertFalse(UserSharePointService::grantsWrite('Sites.Read.All User.Read'));
        $this->assertTrue(UserSharePointService::grantsRead('https://graph.microsoft.com/Sites.ReadWrite.All'));
        $this->assertTrue(UserSharePointService::grantsWrite('https://graph.microsoft.com/Sites.ReadWrite.All offline_access'));
        $this->assertFalse(UserSharePointService::grantsRead('Files.Read.All User.Read'));

        // La colonne `provider` de user_drive_tokens est un VARCHAR(20).
        $this->assertLessThanOrEqual(20, strlen(UserDriveToken::PROVIDER_SHAREPOINT));
    }

    // ===================== Références et adresses =====================

    public function testLesReferencesSeComposentEtSeRelisent(): void
    {
        $ref = UserSharePointService::composeRef('doc', self::DRIVE, self::FILE);
        $this->assertSame(['kind' => 'doc', 'drive' => self::DRIVE, 'item' => self::FILE], UserSharePointService::parseRef($ref));
        $this->assertSame(['kind' => 'site', 'site' => self::SITE], UserSharePointService::parseRef('site~' . self::SITE));
        $this->assertSame(['kind' => 'element', 'site' => self::SITE, 'list' => self::LIST, 'element' => '12'],
            UserSharePointService::parseRef('element~' . self::SITE . '~' . self::LIST . '~12'));

        foreach (['', 'doc~' . self::DRIVE, 'doc~a b~c', 'site~a/b', 'inconnu~x', 'Procédure qualité', 'https://contoso.sharepoint.com/x'] as $pas) {
            $this->assertNull(UserSharePointService::parseRef($pas), "« $pas » n'est pas une référence.");
        }
    }

    public function testLesAdressesSharePointSontLues(): void
    {
        $p = UserSharePointService::parseSharePointUrl('https://contoso.sharepoint.com/sites/Qualite/Documents%20partages/Procedures/P1.docx');
        $this->assertSame(['contoso.sharepoint.com', '/sites/Qualite', '/Documents partages/Procedures/P1.docx', false],
            [$p['host'], $p['site_path'], $p['rest'], $p['sharing']]);

        // Vue d'une bibliothèque : le dossier vient du paramètre `id`.
        $p = UserSharePointService::parseSharePointUrl('https://contoso.sharepoint.com/sites/Qualite/Documents%20partages/Forms/AllItems.aspx?id=%2Fsites%2FQualite%2FDocuments%20partages%2F2026');
        $this->assertSame('/Documents partages/2026', $p['rest']);

        // Page Office en ligne : l'identifiant unique du document.
        $p = UserSharePointService::parseSharePointUrl('https://contoso.sharepoint.com/sites/Qualite/_layouts/15/Doc.aspx?sourcedoc=%7B12345678-1234-1234-1234-123456789ABC%7D&file=P1.docx');
        $this->assertSame('12345678-1234-1234-1234-123456789ABC', $p['doc_guid']);

        // Lien de partage → API « shares » ; lien DIRECT « /:w:/r/ » → chemin réel.
        $this->assertTrue(UserSharePointService::parseSharePointUrl('https://contoso.sharepoint.com/:w:/s/Qualite/EabcDEF123')['sharing']);
        $p = UserSharePointService::parseSharePointUrl('https://contoso.sharepoint.com/:w:/r/sites/Qualite/_layouts/15/Doc.aspx?sourcedoc=%7B12345678-1234-1234-1234-123456789ABC%7D');
        $this->assertFalse($p['sharing']);
        $this->assertSame('/sites/Qualite', $p['site_path']);
        $this->assertSame('12345678-1234-1234-1234-123456789ABC', $p['doc_guid']);

        // Élément d'une liste.
        $p = UserSharePointService::parseSharePointUrl('https://contoso.sharepoint.com/sites/Qualite/Lists/Incidents/DispForm.aspx?ID=12');
        $this->assertSame(['/Lists/Incidents/DispForm.aspx', '12'], [$p['rest'], $p['list_item']]);

        foreach (['https://evil.example/sites/x', 'http://contoso.sharepoint.com/sites/x',
                  'https://contoso.sharepoint.com.evil.example/x', 'javascript:alert(1)'] as $pas) {
            $this->assertNull(UserSharePointService::parseSharePointUrl($pas), $pas);
        }
    }

    public function testUnePageSuivanteNeQuittePasGraph(): void
    {
        $this->assertSame('', UserSharePointService::nextPage(['@odata.nextLink' => 'https://evil.example/v1.0/x']));
        $this->assertSame(self::GRAPH . '/drives/x/root/children?$skiptoken=1',
            UserSharePointService::nextPage(['@odata.nextLink' => self::GRAPH . '/drives/x/root/children?$skiptoken=1']));
    }

    // ===================== Lecture =====================

    public function testLaRecherchePasseParGraphEtNettoieLesExtraits(): void
    {
        $this->assertSame('Procédure qualité pour…', UserSharePointService::cleanSummary('Procédure <c0>qualité</c0> pour<ddd/>'));
        $this->assertSame('driveItem', UserSharePointService::searchEntity('fichiers'));
        $this->assertSame('listItem', UserSharePointService::searchEntity('éléments'));
        $this->assertSame('list', UserSharePointService::searchEntity('listes'));

        $requetes = [];
        $svc = self::service([
            'POST ' . self::GRAPH . '/search/query' => function (string $u, ?array $json) use (&$requetes): array {
                $requetes[] = $json;
                return ['value' => [['hitsContainers' => [[
                    'total' => 3, 'moreResultsAvailable' => true,
                    'hits' => [
                        ['summary' => 'La <c0>procédure</c0> qualité<ddd/>', 'resource' => [
                            '@odata.type' => '#microsoft.graph.driveItem', 'id' => self::FILE, 'name' => 'Procedure.docx',
                            'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Documents%20partages/Procedures/Procedure.docx',
                            'parentReference' => ['driveId' => self::DRIVE, 'siteId' => self::SITE],
                            'file' => ['mimeType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
                            'lastModifiedDateTime' => '2026-12-01T10:00:00Z',
                        ]],
                        ['resource' => [
                            '@odata.type' => '#microsoft.graph.listItem', 'id' => 'x',
                            'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Lists/Incidents/DispForm.aspx?ID=7',
                            'parentReference' => ['siteId' => self::SITE],
                            'sharepointIds' => ['listId' => self::LIST, 'listItemId' => '7'],
                        ]],
                        ['resource' => ['@odata.type' => '#microsoft.graph.listItem', 'id' => 'y',
                            'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Lists/Incidents/DispForm.aspx?ID=8']],
                    ],
                ]]]]];
            },
        ]);
        $r = $svc->search('procédure qualité');
        $this->assertSame('driveItem', $requetes[0]['requests'][0]['entityTypes'][0]);
        $this->assertSame('procédure qualité', $requetes[0]['requests'][0]['query']['queryString']);
        $this->assertSame([3, true], [$r['total'], $r['plus']]);
        $this->assertSame('doc~' . self::DRIVE . '~' . self::FILE, $r['resultats'][0]['ref']);
        $this->assertSame('Qualite › Documents partages › Procedures', $r['resultats'][0]['emplacement']);
        $this->assertSame('La procédure qualité…', $r['resultats'][0]['extrait']);
        $this->assertSame('element~' . self::SITE . '~' . self::LIST . '~7', $r['resultats'][1]['ref']);
        // Sans identifiants : l'adresse, que les outils savent résoudre.
        $this->assertStringStartsWith('https://contoso.sharepoint.com/', $r['resultats'][2]['ref']);

        $this->expectException(\RuntimeException::class);
        $svc->search('   ');
    }

    public function testUneRechercheBorneeAUnSiteAjouteSonChemin(): void
    {
        $requetes = [];
        $svc = self::service([
            'GET ' . self::GRAPH . '/sites/' . rawurlencode(self::SITE) . '?' => [
                'id' => self::SITE, 'displayName' => 'Qualité', 'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite'],
            'POST ' . self::GRAPH . '/search/query' => function (string $u, ?array $json) use (&$requetes): array {
                $requetes[] = $json;
                return ['value' => []];
            },
        ]);
        $r = $svc->search('audit', 'fichiers', 'site~' . self::SITE);
        $this->assertSame('audit path:"https://contoso.sharepoint.com/sites/Qualite"', $requetes[0]['requests'][0]['query']['queryString']);
        $this->assertSame('Qualité', $r['site']);
    }

    public function testParcourirUneBibliothequeRangeLesDossiersDabord(): void
    {
        $svc = self::service(self::libraryRoutes() + [
            'GET ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::ROOT . '/children' => [
                'value' => [self::fileItem(), self::folderItem()],
                '@odata.nextLink' => 'https://evil.example/suite',
            ],
        ]);
        $r = $svc->browse('bib~' . self::DRIVE);
        $this->assertSame(['bib~' . self::DRIVE, 'Documents partagés', 'bibliothèque'],
            [$r['emplacement']['ref'], $r['emplacement']['nom'], $r['emplacement']['type']]);
        $this->assertSame(['Procédures', 'Procedure.md'], array_column($r['elements'], 'nom'));
        $this->assertSame('dossier', $r['elements'][0]['type']);
        $this->assertSame(4, $r['elements'][0]['elements']);
        $appels = array_column($svc->calls, 'url');
        $this->assertNotContains('https://evil.example/suite', $appels, 'Une page suivante hors Graph n\'est jamais suivie.');
    }

    public function testUnFichierSeTelechargeSansJeton(): void
    {
        $svc = self::service(self::itemRoute(self::DRIVE, self::FILE, self::fileItem()));
        $url = self::fileItem()['@microsoft.graph.downloadUrl'];
        $svc->downloads[$url] = [200, "# Procédure\n\nÉtape 1 : vérifier."];
        $r = $svc->readFile('doc~' . self::DRIVE . '~' . self::FILE, 2000);
        $this->assertSame([$url], $svc->fetched);
        $this->assertNotContains($url, array_column($svc->calls, 'url'), 'Le téléchargement ne passe jamais par le transport à jeton.');
        $this->assertStringContainsString('Étape 1', $r['contenu']);
        $this->assertSame('Procedure.md', $r['nom']);

        // Trop lourd : refusé AVANT le téléchargement.
        $gros = self::service(self::itemRoute(self::DRIVE, self::FILE, self::fileItem(['size' => UserSharePointService::MAX_READ_BYTES + 1])));
        try {
            $gros->readFile('doc~' . self::DRIVE . '~' . self::FILE, 2000);
            $this->fail('Un fichier trop lourd doit être refusé.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('trop volumineux', $e->getMessage());
        }
        $this->assertSame([], $gros->fetched);
    }

    public function testUnDossierNeSeLitPas(): void
    {
        $svc = self::service(self::itemRoute(self::DRIVE, self::FOLDER, self::folderItem()));
        $this->expectExceptionMessageMatches('/DOSSIER/');
        $svc->readFile('doc~' . self::DRIVE . '~' . self::FOLDER, 2000);
    }

    // ===================== Colonnes de liste =====================

    public function testLesColonnesSystemeEtCalculeesNeSontPasModifiables(): void
    {
        $byName = array_column(self::cols(), null, 'name');
        $this->assertTrue($byName['Title']['writable']);
        $this->assertTrue($byName['Montant']['writable']);
        $this->assertFalse($byName['Client']['writable'], 'Une colonne liée ne s\'écrit pas ici.');
        $this->assertFalse($byName['Total']['writable'], 'Une colonne calculée ne s\'écrit pas.');
        $this->assertFalse($byName['Modified']['visible'], 'Colonne système.');
        $this->assertFalse($byName['_UIVersionString']['visible']);
        $this->assertFalse($byName['Cache']['visible']);
        $this->assertSame(['Ouvert', 'Clos'], $byName['Statut']['choices']);
        $this->assertTrue($byName['Echeance']['date_only']);
    }

    public function testLesChampsSontTypesCommeGraphLesAttend(): void
    {
        [$f, $err] = UserSharePointService::prepareFields(self::cols(), [
            'Titre'       => 'Fuite atelier 2',
            'montant'     => '1 234,50',
            'Statut'      => 'clos',
            'Échéance'    => '2026-12-31',
            'Rendez-vous' => '2026-12-17 14:00',
            'Urgent'      => 'oui',
        ], true, 'Europe/Paris');
        $this->assertSame([], $err);
        $this->assertSame([
            'Title'    => 'Fuite atelier 2',
            'Montant'  => 1234.5,
            'Statut'   => 'Clos',
            'Echeance' => '2026-12-31T12:00:00Z',
            'RdvLe'    => '2026-12-17T13:00:00Z',
            'Urgent'   => true,
        ], $f);

        // Refus expliqués : colonne inconnue (qui nomme les modifiables), liée, choix hors liste, nombre illisible.
        [, $err] = UserSharePointService::prepareFields(self::cols(), [
            'Couleur' => 'bleu', 'Client' => '3', 'Statut' => 'Perdu', 'Montant' => 'beaucoup', 'Urgent' => 'peut-être',
        ], false, 'Europe/Paris');
        $tout = implode(' ', $err);
        $this->assertStringContainsString('Colonne inconnue : « Couleur »', $tout);
        $this->assertStringContainsString('« Titre »', $tout);
        $this->assertStringContainsString('« Client »', $tout);
        $this->assertStringContainsString('Ouvert, Clos', $tout);
        $this->assertStringContainsString('attend un nombre', $tout);
        $this->assertStringContainsString('oui ou non', $tout);

        // Création : l'obligatoire manque ; modification : une valeur vide efface.
        [, $err] = UserSharePointService::prepareFields(self::cols(), ['Montant' => '5'], true, 'UTC');
        $this->assertStringContainsString('« Titre » est obligatoire', implode(' ', $err));
        [$f, $err] = UserSharePointService::prepareFields(self::cols(), ['Statut' => ''], false, 'UTC');
        $this->assertSame([[], ['Statut' => null]], [$err, $f]);

        $this->assertSame([], UserSharePointService::parseFields(''));
        $this->assertSame(['Titre' => 'x'], UserSharePointService::parseFields('{"Titre":"x"}'));
        $this->expectException(\RuntimeException::class);
        UserSharePointService::parseFields(['a', 'b']);
    }

    // ===================== Écriture : avant la carte =====================

    private static function turn(array &$deposes, string $tz = 'Europe/Paris'): AgentTurn
    {
        return new AgentTurn(1, 2, [], 1000, static function (array $e): void {},
            function (string $t, array $a, ?array $r) use (&$deposes): array {
                $deposes[] = [$t, $a, $r];
                return ['statut' => 'en_attente_approbation'];
            }, $tz);
    }

    public function testSansDroitDEcritureAucunOutilDEcriture(): void
    {
        $deposes = [];
        $outils = new SharePointTools(self::turn($deposes), self::service([], 'Sites.Read.All User.Read'));
        $noms = array_column($outils->definitions(), 'name');
        foreach (UserSharePointService::WRITE_TOOLS as $tool) {
            $this->assertNotContains($tool, $noms);
            $this->assertArrayNotHasKey($tool, $outils->handlers());
        }
        $this->assertContains('rechercher_sharepoint', $noms);
        $this->assertSame('sharepoint', $outils->connector());
        $this->assertStringContainsString('lecture seule', SharePointTools::guidanceFor(false));
    }

    public function testCreerUnFichierDeposeUneCarteSansRienEcrire(): void
    {
        $deposes = [];
        $svc = self::service(self::libraryRoutes() + [
            'GET ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::ROOT . ':/Note.md' => 404,
            'GET ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::ROOT . ':/Existant.md' => ['id' => 'x'],
        ]);
        $h = (new SharePointTools(self::turn($deposes), $svc))->handlers();

        $h[UserSharePointService::TOOL_CREATE_FILE](['dossier' => 'bib~' . self::DRIVE, 'nom' => 'Note.md', 'contenu' => '# Note']);
        $this->assertSame(UserSharePointService::TOOL_CREATE_FILE, $deposes[0][0]);
        $this->assertSame(['dossier' => 'bib~' . self::DRIVE, 'nom' => 'Note.md', 'contenu' => '# Note'], $deposes[0][1]);
        $preview = $deposes[0][2]['preview'];
        $this->assertSame('Créer un fichier dans SharePoint', $preview['action']);
        $this->assertSame('/assets/img/sharepoint.svg', $preview['icone']);
        $this->assertContains('Emplacement : « Documents partagés ».', $preview['impacts']);

        // Jamais d'écrasement : un nom pris est refusé AVANT la carte.
        $r = $h[UserSharePointService::TOOL_CREATE_FILE](['dossier' => 'bib~' . self::DRIVE, 'nom' => 'Existant.md', 'contenu' => 'x']);
        $this->assertArrayHasKey('error', $r);
        $this->assertStringContainsString('existe déjà', $r['error']);
        // Nom refusé par SharePoint, format inconnu.
        $this->assertArrayHasKey('error', $h[UserSharePointService::TOOL_CREATE_FILE](['dossier' => 'bib~' . self::DRIVE, 'nom' => 'a:b.md', 'contenu' => 'x']));
        $this->assertArrayHasKey('error', $h[UserSharePointService::TOOL_CREATE_FILE](['dossier' => 'bib~' . self::DRIVE, 'nom' => 'sans-extension', 'contenu' => 'x']));
        $this->assertCount(1, $deposes);

        foreach ($svc->calls as $c) {
            $this->assertSame('GET', $c['method'], 'Rien ne s\'écrit avant le clic « Approuver ».');
        }
    }

    public function testModifierUnPassageCompteSesOccurrencesAvantLaCarte(): void
    {
        $deposes = [];
        $svc = self::service(self::itemRoute(self::DRIVE, self::FILE, self::fileItem()));
        $svc->downloads[self::fileItem()['@microsoft.graph.downloadUrl']] = [200, "v1\nv1\nfin"];
        $h = (new SharePointTools(self::turn($deposes), $svc))->handlers();

        $h[UserSharePointService::TOOL_UPDATE_FILE](['fichier' => 'doc~' . self::DRIVE . '~' . self::FILE,
            'mode' => 'remplacer_texte', 'rechercher' => 'v1', 'contenu' => 'v2']);
        $this->assertSame('"{ETAG-1},3"', $deposes[0][1]['_etag'], 'L\'eTag voyage avec la carte (If-Match à l\'exécution).');
        $this->assertContains('« v1 » sera remplacé (2 occurrences).', $deposes[0][2]['preview']['impacts']);

        $r = $h[UserSharePointService::TOOL_UPDATE_FILE](['fichier' => 'doc~' . self::DRIVE . '~' . self::FILE,
            'mode' => 'remplacer_texte', 'rechercher' => 'absent', 'contenu' => 'x']);
        $this->assertStringContainsString('Passage introuvable', $r['error']);
        $this->assertCount(1, $deposes);
    }

    public function testLaRacineDUneBibliothequeNeSeSupprimePas(): void
    {
        $deposes = [];
        $svc = self::service(self::libraryRoutes() + self::itemRoute(self::DRIVE, self::FOLDER, self::folderItem()));
        $h = (new SharePointTools(self::turn($deposes), $svc))->handlers();

        $r = $h[UserSharePointService::TOOL_DELETE](['element' => 'bib~' . self::DRIVE]);
        $this->assertStringContainsString('bibliothèque de documents entière', $r['error']);

        $h[UserSharePointService::TOOL_DELETE](['element' => 'doc~' . self::DRIVE . '~' . self::FOLDER]);
        $preview = $deposes[0][2]['preview'];
        $this->assertSame('Supprimer un dossier SharePoint', $preview['action']);
        $this->assertContains('Tout son contenu (4 éléments au premier niveau) part avec lui.', $preview['impacts']);
        $this->assertContains('Il ira dans la corbeille du site SharePoint, d\'où il pourra être restauré.', $preview['impacts']);
    }

    public function testDeplacerVersUneAutreBibliothequeEstRefuseAvantLaCarte(): void
    {
        $deposes = [];
        $svc = self::service(self::libraryRoutes()
            + self::itemRoute(self::DRIVE, self::FILE, self::fileItem())
            + self::itemRoute(self::DRIVE2, self::FOLDER, self::folderItem(self::DRIVE2)));
        $h = (new SharePointTools(self::turn($deposes), $svc))->handlers();
        $r = $h[UserSharePointService::TOOL_MOVE](['element' => 'doc~' . self::DRIVE . '~' . self::FILE,
            'destination' => 'doc~' . self::DRIVE2 . '~' . self::FOLDER]);
        $this->assertSame(UserSharePointService::MSG_CROSS_DRIVE, $r['error']);
        $this->assertSame([], $deposes);
    }

    // ===================== Écriture : au clic « Approuver » =====================

    public function testCreerNEcraseJamaisUnFichier(): void
    {
        $svc = self::service(self::libraryRoutes() + [
            'GET ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::ROOT . ':/Note.md' => 404,
            'PUT ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::ROOT . ':/Note.md:/content' => [
                'id' => 'NEW1', 'name' => 'Note.md', 'webUrl' => 'https://contoso.sharepoint.com/x/Note.md'],
        ]);
        $r = $svc->execute(UserSharePointService::TOOL_CREATE_FILE, ['dossier' => 'bib~' . self::DRIVE, 'nom' => 'Note.md', 'contenu' => '# Note']);
        $this->assertSame('doc~' . self::DRIVE . '~NEW1', $r['ref']);
        $put = array_values(array_filter($svc->calls, static fn(array $c): bool => $c['method'] === 'PUT'))[0];
        $this->assertStringStartsWith('# Note', (string)$put['bytes']);

        // Apparu entre la carte et le clic : rien n'est écrit.
        $pris = self::service(self::libraryRoutes() + [
            'GET ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::ROOT . ':/Note.md' => ['id' => 'x'],
        ]);
        try {
            $pris->execute(UserSharePointService::TOOL_CREATE_FILE, ['dossier' => 'bib~' . self::DRIVE, 'nom' => 'Note.md', 'contenu' => 'x']);
            $this->fail('Un fichier existant ne doit jamais être écrasé.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rien n\'a été écrit', $e->getMessage());
        }
        $this->assertSame([], array_filter($pris->calls, static fn(array $c): bool => $c['method'] !== 'GET'));
    }

    public function testUnElementChangeDepuisLaCarteNEstPasTouche(): void
    {
        $svc = self::service(self::itemRoute(self::DRIVE, self::FILE, self::fileItem(['eTag' => '"{ETAG-1},4"'])));
        try {
            $svc->execute(UserSharePointService::TOOL_UPDATE_FILE, ['fichier' => 'doc~' . self::DRIVE . '~' . self::FILE,
                'mode' => 'remplacer_tout', 'contenu' => 'x', '_etag' => '"{ETAG-1},3"']);
            $this->fail('Un fichier modifié depuis la carte ne doit pas être écrasé.');
        } catch (\RuntimeException $e) {
            $this->assertSame(UserSharePointService::MSG_CHANGED, $e->getMessage());
        }
        $this->assertSame([], array_filter($svc->calls, static fn(array $c): bool => $c['method'] !== 'GET'));
    }

    public function testAjouterAUnFichierTexteGardeSonContenu(): void
    {
        $item = self::fileItem();
        $svc = self::service(self::itemRoute(self::DRIVE, self::FILE, $item) + [
            'PUT ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::FILE . '/content' => ['id' => self::FILE],
        ]);
        $svc->downloads[$item['@microsoft.graph.downloadUrl']] = [200, "\xEF\xBB\xBFligne 1"];
        $svc->execute(UserSharePointService::TOOL_UPDATE_FILE, ['fichier' => 'doc~' . self::DRIVE . '~' . self::FILE,
            'mode' => 'ajouter', 'contenu' => 'ligne 2', '_etag' => $item['eTag']]);
        $put = array_values(array_filter($svc->calls, static fn(array $c): bool => $c['method'] === 'PUT'))[0];
        $this->assertSame("\xEF\xBB\xBFligne 1\nligne 2", $put['bytes'], 'BOM gardé, une ligne ajoutée à la fin.');

        $this->assertSame("a\r\nb\r\nc", UserSharePointService::editText("a\r\nb", 'ajouter', 'c'));
        $this->assertSame('x Y x', UserSharePointService::editText('x y x', 'remplacer_texte', 'Y', 'y'));
        $this->expectExceptionMessageMatches('/UTF-8/');
        UserSharePointService::editText("\xE9t\xE9", 'ajouter', 'x');
    }

    public function testDeplacerEnvoieIfMatchEtResteDansLaBibliotheque(): void
    {
        $patches = [];
        $svc = self::service(self::itemRoute(self::DRIVE, self::FILE, self::fileItem())
            + self::itemRoute(self::DRIVE, self::FOLDER, self::folderItem()) + [
            'PATCH ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::FILE
                => function (string $u, ?array $json, array $headers) use (&$patches): array {
                    $patches[] = [$json, $headers];
                    return ['id' => self::FILE, 'name' => 'Procedure.md', 'webUrl' => 'https://x'];
                },
        ]);
        $r = $svc->execute(UserSharePointService::TOOL_MOVE, ['element' => 'doc~' . self::DRIVE . '~' . self::FILE,
            'destination' => 'doc~' . self::DRIVE . '~' . self::FOLDER, '_etag' => '"{ETAG-1},3"']);
        $this->assertSame(['parentReference' => ['id' => self::FOLDER]], $patches[0][0]);
        $this->assertSame(['If-Match: "{ETAG-1},3"'], $patches[0][1]);
        $this->assertSame('« Procedure.md » déplacé dans « Procédures » sur SharePoint.', $r['message']);
    }

    public function testLaCopieEstSuivieSansJetonEtNEcrasePas(): void
    {
        $monitor = 'https://contoso.sharepoint.com/_api/v2.0/monitor/abc';
        $copies = [];
        $svc = self::service(self::itemRoute(self::DRIVE, self::FILE, self::fileItem())
            + self::itemRoute(self::DRIVE2, self::FOLDER, self::folderItem(self::DRIVE2)) + [
            'POST ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::FILE . '/copy'
                => function (string $u, ?array $json) use (&$copies, $monitor): array {
                    $copies[] = [$u, $json];
                    return ['__headers' => ['HTTP/1.1 202 Accepted', 'Location: ' . $monitor]];
                },
        ]);
        $svc->downloads[$monitor] = [200, json_encode(['status' => 'completed', 'resourceId' => 'COPY1'])];
        $r = $svc->execute(UserSharePointService::TOOL_COPY, ['element' => 'doc~' . self::DRIVE . '~' . self::FILE,
            'destination' => 'doc~' . self::DRIVE2 . '~' . self::FOLDER]);
        $this->assertStringContainsString('@microsoft.graph.conflictBehavior=fail', $copies[0][0], 'Conflit = échec, jamais un écrasement.');
        $this->assertSame(['driveId' => self::DRIVE2, 'id' => self::FOLDER], $copies[0][1]['parentReference']);
        $this->assertSame([$monitor], $svc->fetched);
        $this->assertSame('doc~' . self::DRIVE2 . '~COPY1', $r['ref']);
        $this->assertNotContains($monitor, array_column($svc->calls, 'url'), 'Le suivi ne porte jamais le jeton.');

        $this->assertSame('en_cours', UserSharePointService::copyStatus(202, '{"status":"inProgress"}')['statut']);
        $echec = UserSharePointService::copyStatus(200, '{"status":"failed","error":{"code":"nameAlreadyExists"}}');
        $this->assertSame('echec', $echec['statut']);
        $this->assertStringContainsString('nouveau_nom', $echec['erreur']);
    }

    public function testSupprimerMetALaCorbeilleAvecIfMatch(): void
    {
        $deletes = [];
        $svc = self::service(self::itemRoute(self::DRIVE, self::FILE, self::fileItem()) + [
            'DELETE ' . self::GRAPH . '/drives/' . rawurlencode(self::DRIVE) . '/items/' . self::FILE
                => function (string $u, ?array $j, array $headers) use (&$deletes): array {
                    $deletes[] = $headers;
                    return [];
                },
        ]);
        $r = $svc->execute(UserSharePointService::TOOL_DELETE, ['element' => 'doc~' . self::DRIVE . '~' . self::FILE, '_etag' => '"{ETAG-1},3"']);
        $this->assertSame([['If-Match: "{ETAG-1},3"']], $deletes);
        $this->assertTrue($r['supprime']);
        $this->assertStringContainsString('corbeille', $r['message']);

        // Lecture seule : aucune écriture, même par un appel direct.
        $lecture = self::service([], 'Sites.Read.All');
        $this->expectExceptionMessage(UserSharePointService::MSG_RECONNECT_WRITE);
        $lecture->execute(UserSharePointService::TOOL_DELETE, ['element' => 'doc~' . self::DRIVE . '~' . self::FILE]);
    }

    public function testUnElementDeListeSEcritParSesNomsInternes(): void
    {
        $posts = [];
        $svc = self::service([
            'GET ' . self::GRAPH . '/sites/' . rawurlencode(self::SITE) . '/lists/' . self::LIST . '?' => [
                'id' => self::LIST, 'displayName' => 'Incidents', 'webUrl' => 'https://contoso.sharepoint.com/sites/Qualite/Lists/Incidents',
                'list' => ['template' => 'genericList'], 'columns' => self::columns()],
            'POST ' . self::GRAPH . '/sites/' . rawurlencode(self::SITE) . '/lists/' . self::LIST . '/items'
                => function (string $u, ?array $json) use (&$posts): array {
                    $posts[] = $json;
                    return ['id' => '15', 'webUrl' => 'https://x'];
                },
        ]);
        $svc->setTimeZone('Europe/Paris');
        $r = $svc->execute(UserSharePointService::TOOL_CREATE_ITEM, ['liste' => 'liste~' . self::SITE . '~' . self::LIST,
            'champs' => ['Titre' => 'Fuite', 'Statut' => 'ouvert']]);
        $this->assertEquals(['fields' => (object)['Title' => 'Fuite', 'Statut' => 'Ouvert']], $posts[0]);
        $this->assertSame('element~' . self::SITE . '~' . self::LIST . '~15', $r['ref']);
    }

    public function testUneBibliothequeNEstPasUneListe(): void
    {
        $svc = self::service([
            'GET ' . self::GRAPH . '/sites/' . rawurlencode(self::SITE) . '/lists/' . self::LIST . '?' => [
                'id' => self::LIST, 'displayName' => 'Documents', 'list' => ['template' => 'documentLibrary'], 'columns' => []],
        ]);
        $this->expectExceptionMessageMatches('/bibliothèque de documents/');
        $svc->readList('liste~' . self::SITE . '~' . self::LIST);
    }

    // ===================== Formes pures =====================

    public function testLesNomsRefusesParSharePointSontRefusesAvant(): void
    {
        $this->assertSame('Compte rendu 2026.docx', UserSharePointService::validName('  Compte rendu 2026.docx '));
        foreach (['', 'a"b', 'a*b', 'a:b', 'a<b', 'a>b', 'a?b', 'a/b', 'a\\b', 'a|b', "a\tb", 'fini.', '~$verrou.docx', 'CON', 'desktop.ini'] as $nom) {
            try {
                UserSharePointService::validName($nom);
                $this->fail("« $nom » aurait dû être refusé.");
            } catch (\RuntimeException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame([], UserSharePointService::ifMatch(''));
        $this->assertSame([], UserSharePointService::ifMatch("\"a\"\r\nX: y"), 'Aucune injection d\'en-tête.');
        $this->assertSame('https://m', UserSharePointService::headerValue(['HTTP/1.1 202', 'location: https://m'], 'Location'));
        $this->assertSame(UserSharePointService::MODE_ALL, UserSharePointService::normalizeMode('remplacer tout'));
    }

    public function testChaqueEcritureAUneCarteLisible(): void
    {
        foreach (UserSharePointService::WRITE_TOOLS as $tool) {
            $p = UserSharePointService::actionPreview($tool, ['nom' => 'x.md', 'contenu' => 'y', 'mode' => 'ajouter'], ['nom' => 'x.md', 'liste' => 'Incidents']);
            $this->assertNotSame('', $p['action'], $tool);
            $this->assertNotSame('Action SharePoint', $p['action'], "$tool n'a pas d'intitulé propre.");
            $this->assertSame('/assets/img/sharepoint.svg', $p['icone']);
            $this->assertNotSame([], $p['impacts'], "$tool : la carte doit dire ce qui va changer.");
        }
        $p = UserSharePointService::actionPreview(UserSharePointService::TOOL_DELETE_ITEM, [], ['nom' => 'Fuite', 'liste' => 'Incidents']);
        $this->assertStringContainsString('définitive', implode(' ', $p['impacts']));
    }

    // ===================== Garde-fous sur le code =====================

    /** Code PHP sans ses commentaires. */
    private static function code(string $chemin): string
    {
        $out = '';
        foreach (token_get_all(self::lire($chemin)) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($t) ? $t[1] : $t;
        }
        return $out;
    }

    public function testRienNeSEcritHorsDuClicApprouver(): void
    {
        $outils = self::code('src/Agent/Tools/SharePointTools.php');
        $this->assertStringNotContainsString('->execute(', $outils, 'Les outils déposent des cartes, ils n\'exécutent rien.');
        $this->assertSame(1, substr_count(self::code('src/Controllers/ChatController.php'), '$sp->execute('),
            'Seule l\'approbation (approveSharePointAction) exécute une écriture SharePoint.');

        $svc = self::code('src/SharePoint/UserSharePointService.php');
        $this->assertSame(2, substr_count($svc, "'DELETE'"), 'Deux suppressions : un fichier ou dossier, un élément de liste.');
        foreach (['/permissions', '/invite', '/restore', 'createLink', 'Files.ReadWrite', '/checkin', '/checkout'] as $absent) {
            $this->assertStringNotContainsString($absent, $svc, "« $absent » : hors du périmètre du connecteur.");
        }

        // Une suppression n'est jamais exécutée sans carte, même « sans validation ».
        foreach (UserSharePointService::DELETE_TOOLS as $tool) {
            $this->assertFalse(Scheduler::autoExecutable($tool, [], []), $tool);
        }
        $this->assertTrue(Scheduler::autoExecutable(UserSharePointService::TOOL_CREATE_FILE, [], []));
    }

    // ===================== Câblage =====================

    public function testLeConnecteurEstCableDeBoutEnBout(): void
    {
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';
        $this->assertSame(UserSharePointService::class, ConnectorRegistry::serviceClass('sharepoint'));
        $this->assertSame(MicrosoftSharePointOAuth::class, ConnectorRegistry::oauthClass('sharepoint'));
        $this->assertSame(UserDriveToken::PROVIDER_SHAREPOINT, ConnectorRegistry::tokenProvider('sharepoint'));
        $this->assertSame('microsoft', ConnectorRegistry::row('sharepoint')['family'] ?? null);
        $this->assertTrue(ConnectorRegistry::isChatConnector('sharepoint'));
        $this->assertContains('mssharepoint_', SsoRegistry::CONNECTOR_PREFIXES);
        $this->assertSame(['Sites.Read.All', 'Sites.ReadWrite.All'], ConnectorRegistry::delegatedScopes('microsoft')['SharePoint'] ?? null,
            'La page Authentification doit nommer les permissions à déclarer sur l\'application Azure.');
        $this->assertSame('sharepoint_access', Scheduler::ACCESS_FLAGS['sharepoint']);
        $this->assertSame('sharepoint', WorkflowSpec::ACTION_TARGETS['sharepoint']);
        $this->assertContains('sharepoint', ConnectorRegistry::defaultTriggers('sharepoint'));

        $auth = self::lire('src/Controllers/AuthController.php');
        $this->assertStringContainsString("str_starts_with((string)\$state, 'mssharepoint_')", $auth);
        $this->assertStringContainsString('->sharepointCallback()', $auth);
        // Avant OneDrive (« onedrive_ ») et avant le SSO.
        $this->assertLessThan(strpos($auth, "MicrosoftOAuth::STATE_PREFIX"), strpos($auth, "'mssharepoint_'"));

        $index = self::lire('public/index.php');
        foreach (["'/settings/sharepoint/connect'", "'/settings/sharepoint/callback'", "'/settings/sharepoint/disconnect'"] as $route) {
            $this->assertStringContainsString($route, $index);
        }

        $chat = self::lire('src/Controllers/ChatController.php');
        foreach ([
            "\$_POST['sharepoint_access']",
            'ConnectorRegistry::SHAREPOINT',
            'new SharePointTools($turn, $service)',
            'approveSharePointAction(',
            'UserSharePointService::WRITE_TOOLS',
        ] as $attendu) {
            $this->assertStringContainsString($attendu, $chat);
        }

        $this->assertStringContainsString("'toggle'    => 'sharepointAccessToggle'", self::lire('templates/chat/index.php'));
        $js = self::lire('public/assets/js/chat.js');
        $this->assertStringContainsString("fd.append('sharepoint_access'", $js);
        $this->assertStringContainsString("plusMenuSharePointRow", $js);
        $this->assertStringContainsString('sharepoint_read:', $js);
        $this->assertStringContainsString("connectorRule('sharepoint'", self::lire('public/assets/js/tool-suggest.js'));
        $this->assertStringContainsString('a[href^="/settings/sharepoint/connect"]', self::lire('public/assets/js/native-bridge.js'));
        $this->assertStringContainsString('id="connector-sharepoint"', self::lire('templates/settings/connections.php'));
        $this->assertFileExists(dirname(__DIR__, 2) . '/public/assets/img/sharepoint.svg');

        foreach (['config/classes.php', 'tests/bootstrap.php'] as $f) {
            $src = self::lire($f);
            $this->assertLessThan(strpos($src, '/src/SharePoint/UserSharePointService.php'), strpos($src, '/src/Connectors/MicrosoftUserApiService.php'), $f);
            $this->assertLessThan(strpos($src, '/src/SharePoint/UserSharePointService.php'), strpos($src, '/src/Outlook/UserOutlookCalendarService.php'), $f);
            $this->assertLessThan(strpos($src, '/src/Auth/MicrosoftSharePointOAuth.php'), strpos($src, '/src/Auth/MicrosoftUserOAuth.php'), $f);
            $this->assertLessThan(strpos($src, '/src/Agent/Tools/SharePointTools.php'), strpos($src, '/src/Agent/AbstractToolProvider.php'), $f);
        }

        // Mémoire de conversation : le fichier lu est rappelé au tour suivant.
        $e = ConnectorContext::entryForTool('lire_fichier_sharepoint', ['fichier' => 'procédure'],
            ['ref' => 'doc~' . self::DRIVE . '~' . self::FILE, 'nom' => 'Procedure.md', 'type' => 'Markdown']);
        $this->assertSame(['sp_item', 'sharepoint', 'doc~' . self::DRIVE . '~' . self::FILE, 'Procedure.md'],
            [$e['kind'], $e['connector'], $e['ref'], $e['name']]);

        // Trace : le nom RÉSOLU.
        $trace = ChatController::actionEntryForTool('lire_fichier_sharepoint', ['fichier' => 'procédure'], ['nom' => 'Procedure.md']);
        $this->assertSame(['sharepoint_read', 'Procedure.md'], [$trace['t'], $trace['d']]);

        // Idée de saisie et recherche multi-sources.
        $this->assertContains('sharepoint', array_column(ComposerHints::forChat(['connectors' => ['sharepoint']]), 'g'));
        $sp = new class {};
        $this->assertArrayHasKey('sharepoint', IntentTools::searchableSources(['sharepoint' => $sp], false));
    }

    public function testLHistoriqueDUnWorkflowMontreLesNomsPasLesReferences(): void
    {
        $preview = UserSharePointService::actionPreview(UserSharePointService::TOOL_CREATE_ITEM,
            ['liste' => 'liste~' . self::SITE . '~' . self::LIST],
            ['liste' => 'Incidents', 'champs' => ['Titre' => 'Fuite']]);
        $html = WorkflowContentView::action(['tool' => UserSharePointService::TOOL_CREATE_ITEM,
            'args' => ['liste' => 'liste~' . self::SITE . '~' . self::LIST, 'champs' => ['Title' => 'Fuite']],
            'preview' => $preview, 'url' => 'https://contoso.sharepoint.com/sites/Qualite/Lists/Incidents/DispForm.aspx?ID=15']);
        $this->assertStringNotContainsString('liste~', $html, 'Une référence interne n\'apparaît jamais dans l\'historique.');
        $this->assertStringContainsString('Incidents', $html);
        $this->assertStringContainsString('Titre : Fuite', $html);
        $this->assertStringContainsString('Ouvrir dans SharePoint', $html);
    }
}
