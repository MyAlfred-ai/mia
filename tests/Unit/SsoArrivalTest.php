<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Arrivée d'une identité SSO (SsoRegistry::ssoArrival) : connexion,
 * rapprochement avec un compte existant, création, ou refus.
 *
 * Ce que ces tests protègent : sur un annuaire Microsoft ouvert, l'adresse
 * e-mail du jeton n'atteste rien — n'importe qui crée un tenant et y déclare
 * l'adresse de son choix. Ni un domaine déclaré, ni la seule présence d'un
 * compte ne doivent suffire à donner accès.
 */
final class SsoArrivalTest extends TestCase
{
    private const ACTIF   = ['id' => 7, 'is_active' => 1];
    private const INACTIF = ['id' => 8, 'is_active' => 0];
    private const GUID    = '72f988bf-86f1-41af-91ab-2d7cd011db47';

    private static function arrivee(
        string $provider = SsoRegistry::MICROSOFT,
        bool $verifiee = false,
        ?array $parIdentite = null,
        ?array $parEmail = null,
        array $domaines = [],
        bool $tenantPrecis = false,
        string $email = 'alice@exemple.fr'
    ): string {
        return SsoRegistry::ssoArrival($provider, $email, $verifiee, $parIdentite, $parEmail, $domaines, $tenantPrecis);
    }

    // ---- Identité déjà rattachée ------------------------------------------

    public function testUneIdentiteDejaRattacheeSeConnecteQuelsQueSoientLesReglages(): void
    {
        // Annuaire ouvert, liste ne contenant pas son domaine, adresse non
        // attestée : changer les réglages n'éjecte personne.
        $this->assertSame(SsoRegistry::ARRIVEE_CONNEXION, self::arrivee(
            parIdentite: self::ACTIF,
            domaines: ['autre.fr']
        ));
        $this->assertSame(SsoRegistry::ARRIVEE_CONNEXION, self::arrivee(parIdentite: self::ACTIF, email: ''));
    }

    public function testUneIdentiteRattacheeAUnCompteInactifEstRefusee(): void
    {
        $this->assertSame('inactive', self::arrivee(parIdentite: self::INACTIF, verifiee: true));
        $this->assertSame('inactive', self::arrivee(parIdentite: ['id' => 9, 'is_active' => '0']));
    }

    // ---- Rapprochement avec un compte existant -----------------------------

    public function testUnDomaineDeclareNAttestePasLAdresse(): void
    {
        // L'ancien raccourci : liste non vide = attestation. Sur un annuaire
        // ouvert, un tenant tiers peut porter alice@exemple.fr.
        $this->assertSame('email_taken', self::arrivee(
            parEmail: self::ACTIF,
            domaines: ['exemple.fr']
        ));
        $this->assertSame('email_taken', self::arrivee(
            parEmail: self::ACTIF,
            domaines: ['exemple.fr'],
            tenantPrecis: true
        ), 'mapClaims atteste déjà l\'adresse sur un annuaire précis : non attestée = refus.');
    }

    public function testUneAdresseAttesteeRattacheLeCompteExistant(): void
    {
        $this->assertSame(SsoRegistry::ARRIVEE_RAPPROCHEMENT, self::arrivee(verifiee: true, parEmail: self::ACTIF));
        $this->assertSame(SsoRegistry::ARRIVEE_RAPPROCHEMENT, self::arrivee(
            provider: SsoRegistry::GOOGLE,
            verifiee: true,
            parEmail: self::ACTIF
        ));
    }

    public function testLeRapprochementGoogleExigeAussiLAttestation(): void
    {
        $this->assertSame('email_taken', self::arrivee(provider: SsoRegistry::GOOGLE, parEmail: self::ACTIF));
    }

    public function testUnCompteExistantInactifEstRefuseAvantRattachement(): void
    {
        $this->assertSame('inactive', self::arrivee(verifiee: true, parEmail: self::INACTIF));
    }

    public function testLaListeDeDomainesFiltreAussiLeRapprochement(): void
    {
        $this->assertSame('domain_denied', self::arrivee(
            verifiee: true,
            parEmail: self::ACTIF,
            domaines: ['autre.fr']
        ));
    }

    // ---- Création ----------------------------------------------------------

    public function testAnnuaireOuvertEtListeVideNeCreentPersonne(): void
    {
        $this->assertSame('domain_denied', self::arrivee(verifiee: true));
    }

    public function testAnnuaireOuvertDomaineListeMaisAdresseNonAttestee(): void
    {
        $this->assertSame('email_unverified', self::arrivee(domaines: ['exemple.fr']));
    }

    public function testAnnuaireOuvertDomaineListeEtAdresseAttestee(): void
    {
        $this->assertSame(SsoRegistry::ARRIVEE_CREATION, self::arrivee(verifiee: true, domaines: ['exemple.fr']));
    }

    public function testAnnuaireOuvertDomaineNonListe(): void
    {
        $this->assertSame('domain_denied', self::arrivee(verifiee: true, domaines: ['autre.fr']));
    }

    public function testAnnuairePrecisEtListeVideCreentTousSesUtilisateurs(): void
    {
        // Comportement dont dépendent les installations à annuaire unique.
        $this->assertSame(SsoRegistry::ARRIVEE_CREATION, self::arrivee(verifiee: true, tenantPrecis: true));
    }

    public function testGoogleGardeSesReglesDeCreation(): void
    {
        $this->assertSame(SsoRegistry::ARRIVEE_CREATION, self::arrivee(provider: SsoRegistry::GOOGLE));
        $this->assertSame(SsoRegistry::ARRIVEE_CREATION, self::arrivee(
            provider: SsoRegistry::GOOGLE,
            domaines: ['exemple.fr']
        ));
        $this->assertSame('domain_denied', self::arrivee(
            provider: SsoRegistry::GOOGLE,
            domaines: ['autre.fr']
        ));
    }

    public function testSansAdresseRienNeSeCreeNiNeSeRattache(): void
    {
        $this->assertSame('no_email', self::arrivee(verifiee: true, tenantPrecis: true, email: ''));
    }

    // ---- Précision du tenant -----------------------------------------------

    public function testSeulUnIdentifiantDAnnuaireEstPrecis(): void
    {
        $this->assertTrue(SsoRegistry::tenantIsPrecise(self::GUID));
        foreach (['common', 'organizations', 'consumers', 'contoso.onmicrosoft.com', ''] as $tenant) {
            $this->assertFalse(SsoRegistry::tenantIsPrecise($tenant), $tenant);
        }
    }
}
