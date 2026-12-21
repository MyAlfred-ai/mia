<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Connexion sans clic depuis le portail interne (`/auth/login?sso=google`).
 *
 * Le même code tourne chez des clients qui se connectent par Microsoft ou par
 * mot de passe : le départ direct vers Google est donc un OPT-IN porté par
 * l'URL, jamais un comportement par défaut. Trois invariants :
 *  - sans le signal exact, rien ne change (la page de connexion s'affiche) ;
 *  - seule une vraie navigation de page est redirigée hors de l'application ;
 *  - un retour en erreur ne relance jamais le départ (pas de boucle).
 */
final class ConnexionSansClicTest extends TestCase
{
    private const NAVIGATION = true;
    private const WEB        = false; // pas l'application mobile

    /** @var array<string, mixed>|null */
    private ?array $cacheAvant = null;
    private bool $chargeAvant = false;
    /** @var array<string, mixed> */
    private array $sessionAvant = [];

    protected function setUp(): void
    {
        $this->cacheAvant   = (new \ReflectionProperty(Settings::class, 'cache'))->getValue();
        $this->chargeAvant  = (bool)(new \ReflectionProperty(Settings::class, 'loaded'))->getValue();
        $this->sessionAvant = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Settings::class, 'cache'))->setValue(null, $this->cacheAvant ?? []);
        (new \ReflectionProperty(Settings::class, 'loaded'))->setValue(null, $this->chargeAvant);
        $_SESSION = $this->sessionAvant;
    }

    /** Pose les réglages en mémoire (aucune base). @param array<string, mixed> $valeurs */
    private static function reglages(array $valeurs): void
    {
        (new \ReflectionProperty(Settings::class, 'cache'))->setValue(null, $valeurs);
        (new \ReflectionProperty(Settings::class, 'loaded'))->setValue(null, true);
    }

    /** Google activé et configuré, comme sur l'instance interne. */
    private static function googlePret(string $active = '1'): void
    {
        self::reglages([
            SsoRegistry::SETTING_GOOGLE_ENABLED => $active,
            SsoRegistry::SETTING_GOOGLE_CLIENT  => 'client-mia.apps.googleusercontent.com',
            SsoRegistry::SETTING_GOOGLE_SECRET  => Encryption::encrypt('secret-de-test'),
        ]);
    }

    /** @return array<string, string> */
    private static function parametres(string $url): array
    {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        return $q;
    }

    private static function decide(array $query, bool $navigation = self::NAVIGATION, bool $native = self::WEB, array $utilisables = [SsoRegistry::GOOGLE]): ?string
    {
        return SsoRegistry::portalSilentProvider($query, $navigation, $native, $utilisables);
    }

    // ---- Le signal ---------------------------------------------------------

    public function testLeSignalDuPortailDeclencheLeDepartVersGoogle(): void
    {
        $this->assertSame('sso', SsoRegistry::PORTAL_PARAM);
        $this->assertSame(SsoRegistry::GOOGLE, self::decide(['sso' => 'google']));
    }

    public function testSansSignalLaPageDeConnexionSAfficheCommeAvant(): void
    {
        // Le comportement par défaut de TOUTES les instances : une visite
        // directe ne part jamais seule chez un fournisseur.
        $this->assertNull(self::decide([]));
        $this->assertNull(self::decide(['email' => 'a@exemple.fr']));
    }

    public function testSeulLeSignalExactEstReconnu(): void
    {
        foreach (['', '1', 'true', 'Google', 'GOOGLE', ' google', 'google ', 'gmail', 'password', 'auto'] as $valeur) {
            $this->assertNull(self::decide(['sso' => $valeur]), 'Signal refusé attendu pour « ' . $valeur . ' ».');
        }
        // `?sso[]=google` : PHP livre un tableau, pas une chaîne.
        $this->assertNull(self::decide(['sso' => ['google']]));
    }

    public function testMicrosoftNEstJamaisLanceSansClic(): void
    {
        // Hors périmètre : chez un client Entra, la page de connexion reste
        // l'entrée, même si quelqu'un écrit `?sso=microsoft`.
        $this->assertNull(self::decide(['sso' => 'microsoft'], utilisables: [SsoRegistry::GOOGLE, SsoRegistry::MICROSOFT]));
        $this->assertNull(self::decide(['sso' => 'google'], utilisables: [SsoRegistry::MICROSOFT]));
    }

    // ---- Google doit être activé ET configuré ------------------------------

    public function testGoogleIndisponibleLeSignalEstIgnore(): void
    {
        // Instance sans Google (désactivé, ou sans identifiants) : on montre
        // la page de connexion normale plutôt qu'un écran d'erreur Google.
        $this->assertNull(self::decide(['sso' => 'google'], utilisables: []));
    }

    // ---- Pas de boucle -----------------------------------------------------

    public function testUnRetourEnErreurNeRelanceJamaisLeDepart(): void
    {
        // Ceinture et bretelles : les redirections d'erreur ne portent pas le
        // signal (cf. SsoCablageTest), et même s'il s'y trouvait, la présence
        // d'un `error` suffit à afficher la page avec son message.
        foreach (['oauth_denied', 'oauth_failed', 'inactive', 'domain_denied', 'too_many_attempts', ''] as $erreur) {
            $this->assertNull(self::decide(['sso' => 'google', 'error' => $erreur]));
        }
    }

    // ---- Seules les vraies navigations -------------------------------------

    public function testUneRequeteDeScriptNEstJamaisRedirigee(): void
    {
        $this->assertNull(self::decide(['sso' => 'google'], navigation: false));
    }

    public function testLApplicationMobileGardeSaPageDeConnexion(): void
    {
        // Google refuse sa page de connexion dans une WebView
        // (disallowed_useragent) : l'application passe par son bouton natif.
        $this->assertNull(self::decide(['sso' => 'google'], native: true));
    }

    public function testNavigationDePageReconnueParSecFetchMode(): void
    {
        $this->assertTrue(SsoRegistry::isPageNavigation('GET', 'navigate', 'text/html,application/xhtml+xml'));
        // L'en-tête tranche quand il existe, quel que soit Accept.
        $this->assertTrue(SsoRegistry::isPageNavigation('GET', 'navigate', '*/*'));
        foreach (['cors', 'same-origin', 'no-cors', 'websocket'] as $mode) {
            $this->assertFalse(
                SsoRegistry::isPageNavigation('GET', $mode, 'text/html'),
                'fetch() en mode ' . $mode . ' : jamais de redirection vers un autre site.'
            );
        }
    }

    public function testSansSecFetchModeAcceptDecide(): void
    {
        // Navigateurs anciens et WebViews qui n'envoient pas Sec-Fetch-Mode.
        $this->assertTrue(SsoRegistry::isPageNavigation('GET', null, 'text/html,application/xhtml+xml,*/*;q=0.8'));
        $this->assertTrue(SsoRegistry::isPageNavigation('GET', '', 'TEXT/HTML'));
        $this->assertFalse(SsoRegistry::isPageNavigation('GET', null, 'application/json'));
        $this->assertFalse(SsoRegistry::isPageNavigation('GET', null, '*/*'));
        $this->assertFalse(SsoRegistry::isPageNavigation('GET', null, ''));
    }

    public function testSeulUnGetEstUneNavigation(): void
    {
        foreach (['POST', 'HEAD', 'PUT', 'DELETE', 'OPTIONS', ''] as $methode) {
            $this->assertFalse(SsoRegistry::isPageNavigation($methode, 'navigate', 'text/html'));
        }
    }

    // ---- La demande envoyée à Google ---------------------------------------

    public function testLaDemandeSansClicNePortePasDePrompt(): void
    {
        // Sans `prompt`, Google revient aussitôt quand une seule session est
        // ouverte — c'est tout l'objet de l'arrivée depuis le portail.
        $params = GoogleOAuth::authParams('client-id', 'https://mia.exemple.fr/auth/callback', 'sso_google_abc', false);

        $this->assertArrayNotHasKey('prompt', $params);
        $this->assertSame('sso_google_abc', $params['state']);
    }

    public function testLeBoutonDeLaPageDeConnexionGardeLeChoixDuCompte(): void
    {
        // Le bouton manuel doit toujours permettre de changer de compte : sa
        // demande reste, clé pour clé et dans le même ordre, celle d'avant.
        $params = GoogleOAuth::authParams('client-id', 'https://mia.exemple.fr/auth/callback', 'sso_google_abc', true);

        $this->assertSame([
            'client_id'     => 'client-id',
            'redirect_uri'  => 'https://mia.exemple.fr/auth/callback',
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'state'         => 'sso_google_abc',
            'prompt'        => 'select_account',
        ], $params);
    }

    public function testLesDeuxDemandesNeDifferentQueParLePrompt(): void
    {
        $manuelle = GoogleOAuth::authParams('c', 'https://x/auth/callback', 's', true);
        $sansClic = GoogleOAuth::authParams('c', 'https://x/auth/callback', 's', false);

        unset($manuelle['prompt']);
        $this->assertSame($manuelle, $sansClic);
    }

    // ---- De bout en bout, réglages en mémoire (ni base ni réseau) ----------

    public function testLeRegistreDecideSurLesReglagesReels(): void
    {
        self::googlePret();
        $this->assertSame(
            SsoRegistry::GOOGLE,
            self::decide(['sso' => 'google'], utilisables: SsoRegistry::usableProviders())
        );

        // Identifiants présents mais connexion par Google ÉTEINTE en
        // administration : le signal du portail ne la rallume pas.
        self::googlePret('0');
        $this->assertNull(self::decide(['sso' => 'google'], utilisables: SsoRegistry::usableProviders()));
    }

    public function testLUrlSansClicGardeLeStateEtPerdLePrompt(): void
    {
        self::googlePret();
        $_SESSION = [];

        $url = GoogleOAuth::getAuthUrl(false);
        $q   = self::parametres($url);

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        $this->assertArrayNotHasKey('prompt', $q);
        $this->assertSame('client-mia.apps.googleusercontent.com', $q['client_id']);
        $this->assertSame(SsoRegistry::redirectUri(), $q['redirect_uri']);
        // Même state que le bouton : préfixé, déposé en session, donc reconnu
        // et vérifié par le callback unique sans rien y changer.
        $this->assertMatchesRegularExpression('/^sso_google_[0-9a-f]{32}$/', $q['state']);
        $this->assertSame($q['state'], Session::get('oauth_state'));
        $this->assertSame(SsoRegistry::GOOGLE, SsoRegistry::providerFromState($q['state']));
    }

    public function testLUrlDuBoutonGardeLePrompt(): void
    {
        self::googlePret();
        $_SESSION = [];

        $provider = SsoRegistry::provider(SsoRegistry::GOOGLE);
        $this->assertNotNull($provider);
        $q = self::parametres($provider->authUrl());

        $this->assertSame('select_account', $q['prompt']);
        $this->assertSame($q['state'], Session::get('oauth_state'));
    }

    public function testLeChoixDuCompteResteLeDefautDeGetAuthUrl(): void
    {
        // GoogleSsoProvider::authUrl() — donc le bouton — appelle getAuthUrl()
        // sans argument : le défaut ne doit jamais devenir « sans clic ».
        $parametre = (new ReflectionMethod(GoogleOAuth::class, 'getAuthUrl'))->getParameters()[0];

        $this->assertTrue($parametre->isDefaultValueAvailable());
        $this->assertTrue($parametre->getDefaultValue());
    }
}
