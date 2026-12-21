<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Fiche illustrée : offre, lecture du bloc ```fiche et rattachement aux pages du tour. */
final class RichResultsTest extends TestCase
{
    public function testParseLitLesCasPartages(): void
    {
        $cases = json_decode((string)file_get_contents(ROOT . '/tests/Fixtures/fiche-cases.json'), true);
        $this->assertNotEmpty($cases);
        foreach ($cases as $case) {
            $this->assertSame($case['sortie'], RichResults::parse($case['entree']), $case['nom']);
        }
    }

    public function testPickRefuseUneAdresseHorsDesPagesDuTour(): void
    {
        $pages = ['https://fr.wikipedia.org/wiki/Tour_Eiffel', 'https://www.toureiffel.paris/fr'];
        $this->assertNull(RichResults::pick('https://evil.example/x.png', $pages));
        $this->assertNull(RichResults::pick('', $pages));
        $this->assertNull(RichResults::pick('Tour Eiffel', $pages), 'Un nom avec espace n\'est pas une adresse.');
        $this->assertNull(RichResults::pick('x', []));
    }

    public function testPickExactPuisPrefixe(): void
    {
        $pages = ['https://fr.wikipedia.org/wiki/Paris', 'https://fr.wikipedia.org/wiki/Tour_Eiffel/'];
        $this->assertSame('https://fr.wikipedia.org/wiki/Tour_Eiffel/', RichResults::pick('FR.wikipedia.org/wiki/tour_eiffel', $pages));
        $this->assertSame('https://fr.wikipedia.org/wiki/Paris', RichResults::pick('https://www.fr.wikipedia.org/wiki/Paris/', $pages));
        $this->assertSame('https://fr.wikipedia.org/wiki/Tour_Eiffel/', RichResults::pick('fr.wikipedia.org/wiki/Tour_Eiffel', $pages));
    }

    public function testPickParNomDeSite(): void
    {
        $pages = ['https://a.org/1', 'https://www.toureiffel.paris/fr', 'https://toureiffel.paris/en'];
        $this->assertSame('https://www.toureiffel.paris/fr', RichResults::pick('toureiffel.paris', $pages));
        $this->assertSame('https://www.toureiffel.paris/fr', RichResults::pick('https://www.toureiffel.paris', $pages));
        $this->assertSame('https://a.org/1', RichResults::pick('A.org', $pages));
    }

    /**
     * Une désignation écrite en lien Markdown (GPT) ou suivie d'un renvoi
     * (Claude) désigne la page de son adresse cible : jamais une fiche qui
     * perd son image pour une syntaxe.
     */
    public function testPickLitUnLienOuUnRenvoi(): void
    {
        $pages = ['https://fr.wikipedia.org/wiki/Tour_Eiffel', 'https://www.toureiffel.paris/fr'];
        $this->assertSame($pages[0], RichResults::pick('[fr.wikipedia.org/wiki/Tour_Eiffel](https://fr.wikipedia.org/wiki/Tour_Eiffel)', $pages));
        $this->assertSame($pages[0], RichResults::pick('fr.wikipedia.org/wiki/Tour_Eiffel [1](https://fr.wikipedia.org/wiki/Tour_Eiffel)', $pages));
        $this->assertSame($pages[1], RichResults::pick('[Site officiel](https://www.toureiffel.paris/fr)', $pages));
        $this->assertSame($pages[0], RichResults::pick('fr.wikipedia.org/wiki/Tour_Eiffel [2]', $pages));
        $this->assertNull(RichResults::pick('[x](https://evil.example/x.png)', $pages), 'Un lien hors des pages du tour reste refusé.');

        // De bout en bout : la fiche de GPT garde ses images.
        $reply = "```fiche\ntitre: [Tour Eiffel](https://fr.wikipedia.org/wiki/Tour_Eiffel)\n"
            . "image: [fr.wikipedia.org/wiki/Tour_Eiffel](https://fr.wikipedia.org/wiki/Tour_Eiffel)\n"
            . "images: [toureiffel.paris](https://www.toureiffel.paris/fr)\n"
            . "- Hauteur: 330 m ([fr.wikipedia.org](https://fr.wikipedia.org/wiki/Tour_Eiffel))\n"
            . "source: fr.wikipedia.org/wiki/Tour_Eiffel [1](https://fr.wikipedia.org/wiki/Tour_Eiffel)\n```";
        $this->assertSame(['image' => $pages[0], 'images' => [$pages[1]], 'source' => $pages[0]], RichResults::designate($reply, $pages));
    }

    /**
     * R30 : une page DÉSIGNÉE n'est jamais remplacée par une autre page du
     * même site — image et source d'un autre article. Le repli « même site »
     * ne vaut que pour une désignation sans chemin, ou un site qui n'a qu'une
     * page dans le tour.
     */
    public function testPickNeRemplacePasUnePageParUneAutreDuMemeSite(): void
    {
        $wiki = ['https://fr.wikipedia.org/wiki/Millau', 'https://fr.wikipedia.org/wiki/A75'];
        $this->assertNull(RichResults::pick('fr.wikipedia.org/wiki/Viaduc_de_Millau', $wiki), 'Article absent du tour : ignoré.');
        $this->assertNull(RichResults::pick('https://fr.wikipedia.org/wiki/Viaduc_de_Millau', $wiki));

        // Désignation sans chemin : la première page du site.
        $this->assertSame($wiki[0], RichResults::pick('fr.wikipedia.org', $wiki));
        $this->assertSame($wiki[0], RichResults::pick('https://www.fr.wikipedia.org/', $wiki));

        // Le site n'a qu'une page dans le tour : c'est elle.
        $pages = ['https://www.eiffage.com/realisations/millau', 'https://fr.wikipedia.org/wiki/Millau', 'https://fr.wikipedia.org/wiki/A75'];
        $this->assertSame($pages[0], RichResults::pick('eiffage.com/projets/viaduc', $pages));
        $this->assertNull(RichResults::pick('fr.wikipedia.org/wiki/Viaduc', $pages));
    }

    /** Adresse encodée (titre accentué), ancre, préfixe : la page désignée est trouvée. */
    public function testPickDecodeEtCompareALaFrontiere(): void
    {
        $pages = [
            'https://fr.wikipedia.org/wiki/Ch%C3%A2teau_de_Versailles',
            'https://fr.wikipedia.org/wiki/Versailles',
            'https://www.eiffage.com/realisations/millau',
        ];
        $this->assertSame($pages[0], RichResults::pick('fr.wikipedia.org/wiki/Château_de_Versailles', $pages), 'La recherche rend l\'adresse encodée.');
        $this->assertSame($pages[0], RichResults::pick('https://fr.wikipedia.org/wiki/Ch%C3%A2teau_de_Versailles', $pages));
        $this->assertSame($pages[0], RichResults::pick('fr.wikipedia.org/wiki/ch%c3%a2teau_de_versailles', $pages));
        $this->assertSame($pages[1], RichResults::pick('fr.wikipedia.org/wiki/Versailles#Histoire', $pages), 'Une ancre trouve sa page.');
        $this->assertSame($pages[1], RichResults::pick('fr.wikipedia.org/wiki/Versailles?uselang=fr', $pages));
        $this->assertSame($pages[2], RichResults::pick('eiffage.com/realisations', $pages), 'Une désignation plus courte trouve la page qui la prolonge.');
        $this->assertNull(RichResults::pick('fr.wikipedia.org/wiki/Versaille', $pages), 'Jamais au milieu d\'un mot.');
        $this->assertNull(RichResults::pick('fr.wikipedia.org/wiki/Château', $pages), 'Ni au milieu d\'un titre.');
    }

    public function testDesignateNeGardeQueLesPagesDuTour(): void
    {
        $pages = ['https://fr.wikipedia.org/wiki/Viaduc_de_Millau', 'https://www.leviaducdemillau.com/', 'https://www.eiffage.com/millau'];
        $reply = "```fiche\ntitre: Viaduc\nimage: fr.wikipedia.org/wiki/Viaduc_de_Millau\n"
            . "images: leviaducdemillau.com, fr.wikipedia.org, eiffage.com\n"
            . "- Hauteur: 343 m\nsource: https://evil.example/x.png\n```\nTexte.";
        $this->assertSame([
            'image'  => $pages[0],
            'images' => [$pages[1], $pages[2]],
            'source' => null,
        ], RichResults::designate($reply, $pages), 'Hors des pages : ignoré ; la page de l\'image principale n\'est pas répétée.');

        $this->assertNull(RichResults::designate("```fiche\ntitre: X\nimage: inconnu.example\n- A: b\n```", $pages), 'Rien ne correspond : aucune fiche.');
        $this->assertNull(RichResults::designate('Réponse sans fiche.', $pages));
        $this->assertNull(RichResults::designate($reply, []), 'Aucune page dans le tour.');

        // Une seule désignation qui tient suffit.
        $this->assertSame(['image' => null, 'images' => [], 'source' => $pages[2]],
            RichResults::designate("```fiche\ntitre: X\n- A: b\nsource: eiffage.com\n```", $pages));
    }

    /**
     * « Et des chats » (recette, 2026-12-11) : les pages désignées (Unsplash,
     * Pexels) refusent MIA, la fiche restait vide. La fiche nomme désormais
     * des photos à chercher sur Wikimedia Commons : elle est rangée même
     * quand aucune page ne correspond, et même sans aucune page dans le tour.
     */
    public function testUneFicheQuiNommeDesPhotosEstRangee(): void
    {
        $pages = ['https://unsplash.com/fr/s/photos/chat', 'https://fr.wikipedia.org/wiki/Chat'];
        $reply = "```fiche\ntitre: Chats\nphotos: domestic cat ; tabby cat; ;\nimage: pexels.com\n- Espèce: Felis catus\nsource: fr.wikipedia.org/wiki/Chat\n```\nVoici.";
        $this->assertSame([
            'image' => null, 'images' => [], 'source' => $pages[1], 'photos' => ['domestic cat', 'tabby cat'],
        ], RichResults::designate($reply, $pages));

        $seules = "```fiche\ntitre: Chats\nphotos: domestic cat\n- Espèce: Felis catus\n```";
        $this->assertSame(['image' => null, 'images' => [], 'source' => null, 'photos' => ['domestic cat']], RichResults::designate($seules, []));
        $this->assertNull(RichResults::designate("```fiche\ntitre: Chats\nphotos: ; de\n- A: b\n```", []), 'Aucune recherche significative.');

        $stored = RichResults::forStorage(['sources' => [], 'found' => []], $seules, true, true);
        $this->assertSame(['domestic cat'], $stored['fiche']['photos'] ?? null);
    }

    public function testLaConsigneDitQuandChercherDesPhotos(): void
    {
        $p = RichResults::promptFragment();
        $this->assertStringContainsString('pour toute demande d\'images', $p);
        $this->assertStringContainsString('Laisse-la de côté pour une entreprise', $p, 'Une petite entreprise n\'a pas de photo libre : un homonyme viendrait à sa place.');
        $this->assertStringContainsString('MÊME pour une demande d\'images', $p, '« montre-moi des images de Acme » (recette, 2026-12-12) donnait des cartes du village de Remilly-Acme.');
        $this->assertStringContainsString('pages de leur propre site', $p);
        $this->assertStringContainsString('Wikimedia Commons', $p);
        $this->assertStringContainsString('EN ANGLAIS', $p);
        $this->assertStringContainsString('séparées par « ; »', $p);
        $this->assertStringContainsString('photos: Eiffel Tower', $p, 'L\'exemple la montre.');
        $this->assertMatchesRegularExpression('/Unsplash, Pexels/u', $p, 'Les sites de photos ne se désignent pas.');
        $this->assertSame(['Eiffel Tower'], RichResults::parse(substr($p, (int)strpos($p, '```fiche')))['photos'] ?? null,
            'L\'exemple de la consigne se lit comme le modèle l\'écrira.');
    }

    public function testForStorageRangeLaFicheSansRangerLesPagesTrouvees(): void
    {
        $cited = ['url' => 'https://a.fr/1', 'title' => 'A', 'snippet' => '', 'site' => 'a.fr'];
        $found = ['url' => 'https://b.fr/2', 'title' => 'B', 'snippet' => '', 'site' => 'b.fr'];
        $reply = "```fiche\ntitre: X\nimage: b.fr\n- A: b\nsource: a.fr\n```";

        $stored = RichResults::forStorage(['sources' => [$cited], 'found' => [$found]], $reply, true, true);
        $this->assertSame(['sources' => [$cited], 'found' => [], 'fiche' => ['image' => 'https://b.fr/2', 'images' => [], 'source' => 'https://a.fr/1']], $stored);
        $this->assertStringNotContainsString('"B"', (string)json_encode($stored), 'Les pages trouvées ne sont pas rangées.');

        // Aucune source citée : la fiche est rangée quand même (le job doit lire ses images).
        $this->assertSame(['sources' => [], 'found' => [], 'fiche' => ['image' => 'https://b.fr/2', 'images' => [], 'source' => null]],
            RichResults::forStorage(['sources' => [], 'found' => [$found]], $reply, true, true));

        // Interrupteur coupé : aucune fiche, les sources comme avant.
        $this->assertSame(['sources' => [$cited], 'found' => []], RichResults::forStorage(['sources' => [$cited], 'found' => [$found]], $reply, false, true));
        $this->assertNull(RichResults::forStorage(['sources' => [], 'found' => [$found]], $reply, false, true));

        // Consigne non offerte pour ce tour (voix, tâche, modèle qui ne la reçoit
        // pas) : une fiche écrite d'elle-même n'est pas rangée — aucune image
        // n'est téléchargée pour elle, l'écran l'affiche en texte.
        $this->assertSame(['sources' => [$cited], 'found' => []], RichResults::forStorage(['sources' => [$cited], 'found' => [$found]], $reply, true, false));
        $this->assertNull(RichResults::forStorage(['sources' => [], 'found' => [$found]], $reply, true, false));

        // Sans fiche, ou sans rien : comme SourceList::forStorage.
        $this->assertSame(['sources' => [$cited], 'found' => []], RichResults::forStorage(['sources' => [$cited], 'found' => [$found]], 'Texte.', true, true));
        $this->assertNull(RichResults::forStorage(null, $reply, true, true));
    }

    public function testLaConsigneDitLEssentiel(): void
    {
        $p = RichResults::promptFragment();
        foreach (['```fiche', 'titre:', 'sous-titre:', 'image:', 'images:', 'source:', 'jamais une adresse d\'image', 'N\'invente rien', 'aucun lien ni renvoi [n] dans le bloc'] as $needle) {
            $this->assertStringContainsString($needle, $p);
        }
    }

    /**
     * « Peux-tu m'afficher des images de ces trois tableaux ? » (recette,
     * 2026-12-11) : le modèle écrivait des images Markdown d'autres sites, que
     * l'écran masque jusqu'au clic (sécurité : chat.js). Une demande d'images
     * passe par la fiche, dont MIA télécharge elle-même les images.
     */
    public function testUneDemandeDImagesPasseParLaFiche(): void
    {
        $p = RichResults::promptFragment();
        $this->assertStringContainsString('demande d\'images', $p);
        $this->assertStringContainsString('même pour plusieurs', $p);
        $this->assertStringContainsString('![', $p, 'L\'image Markdown d\'un autre site est nommée pour être interdite.');
        $this->assertMatchesRegularExpression('/N\'écris JAMAIS d\'image/u', $p);
        $this->assertStringContainsString('jusqu\'au clic', $p, 'Le modèle sait pourquoi : elle ne s\'afficherait pas.');
    }

    public function testUneFicheNEstPasLueALaVoix(): void
    {
        $reply = "Voici.\n```fiche\ntitre: Tour Eiffel\n- Hauteur: 330 m\nsource: fr.wikipedia.org\n```\nBonne visite.";
        $spoken = SpeechSynthesizer::speakableText($reply);
        $this->assertStringNotContainsString('Eiffel', $spoken);
        $this->assertStringNotContainsString('330', $spoken);
        $this->assertStringContainsString('Bonne visite', $spoken);
    }
}
