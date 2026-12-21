<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * « Améliorer avec MIA » — les pièces citées par un texte que MIA réécrit
 * (WorkflowImproveCitations), et l'ordre des propositions (celui du
 * workflow, du début à la fin).
 *
 * Une citation déformée n'est pas une faute de style : c'est une pièce que la
 * brique ne lit plus. Le modèle recopie volontiers `@[Nom]` (l'éditeur),
 * `[clé]` (la description), `@{Nom}` ou le nom entre guillemets.
 */
final class WorkflowImproveCitationsTest extends TestCase
{
    protected function setUp(): void
    {
        I18n::use('fr');
    }

    private static function def(): array
    {
        return WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text', 'required' => true]]],
            'nodes' => [
                ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume @{depart}.',
                 'output' => ['key' => 'resume', 'name' => 'Résumé de la demande', 'form' => 'text']],
                ['key' => 'chiffre', 'type' => 'step', 'title' => 'Chiffrage', 'instruction' => 'Chiffre à partir de @{resume}.',
                 'output' => ['key' => 'fiche', 'name' => 'Fiche devis', 'form' => 'fiche', 'fields' => [
                     ['key' => 'montant', 'label' => 'Montant HT', 'type' => 'number'],
                     ['key' => 'delai', 'label' => 'Délai', 'type' => 'text'],
                 ]]],
                ['key' => 'redac', 'type' => 'step', 'title' => 'Rédaction',
                 'instruction' => 'Rédige le devis pour @{depart.client} : @{fiche.montant} HT, à partir de @{resume}.',
                 'output' => ['key' => 'texte', 'name' => 'Devis', 'form' => 'text']],
                ['key' => 'tri', 'type' => 'condition', 'title' => 'Gros devis ?', 'mode' => 'question',
                 'question' => 'Le montant de @{fiche} dépasse-t-il 10 000 € ?',
                 'yes' => ['then' => 'continue', 'nodes' => []], 'no' => ['then' => 'continue']],
                ['key' => 'relire', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['texte'], 'note' => 'Vérifiez @{texte}.'],
            ],
        ]);
    }

    private static function ctx(): array
    {
        return ['llms' => ['openai::gpt-5.5' => 'GPT-5.5'], 'default_llm' => 'openai::gpt-5.5', 'tool_llms' => ['openai::gpt-5.5'],
            'profiles' => [], 'sources' => [], 'kbs' => [], 'tools' => [], 'workflows' => []];
    }

    private static function avail(string $key): array
    {
        return WorkflowSpec::available(self::def(), $key);
    }

    // ------------------------------------------------------------------
    // Réparer : les formes que le modèle écrit à la place de @{clé}
    // ------------------------------------------------------------------

    public function testLesFormesCourantesRedeviennentLaCitationExacte(): void
    {
        $a = self::avail('redac');
        $cases = [
            'Lis @[Résumé de la demande].'            => 'Lis @{resume}.',
            'Lis @{Résumé de la demande}.'            => 'Lis @{resume}.',
            'Lis @{RESUME}.'                          => 'Lis @{resume}.',
            'Lis [resume] puis [Fiche devis].'        => 'Lis @{resume} puis @{fiche}.',
            'Lis @resume.'                            => 'Lis @{resume}.',
            'Montant : @{fiche.Montant HT}.'          => 'Montant : @{fiche.montant}.',
            'Montant : @[Fiche devis › Montant HT].'  => 'Montant : @{fiche.montant}.',
            'Montant : @[Fiche devis.Délai].'         => 'Montant : @{fiche.delai}.',
            'Client : @{Informations de départ.Client}' => 'Client : @{depart.client}',
            'Client : @fiche.delai'                   => 'Client : @{fiche.delai}',
        ];
        foreach ($cases as $in => $want) {
            $this->assertSame($want, WorkflowImproveCitations::repair($in, $a), $in);
        }
    }

    public function testCeQuiNEstPasUneCitationResteTelQuel(): void
    {
        $a = self::avail('redac');
        foreach ([
            'Écris à devis@resume.fr.',                 // adresse email
            'Voir [la grille](https://exemple.fr).',    // lien Markdown
            'Champ [à compléter] par vous.',            // crochets ordinaires
            'Déjà juste : @{resume} et @{fiche.montant}.',
            'Lis @{texte}.',                            // pas encore remise à ce point : `problem` le dira
            'Prix : @{fiche.prix}.',                    // champ inconnu : `problem` le dira
        ] as $text) {
            $this->assertSame($text, WorkflowImproveCitations::repair($text, $a), $text);
        }
    }

    public function testDeuxPiecesDuMemeNomNeSontPasDepartagees(): void
    {
        $pieces = [
            'a' => ['name' => 'Synthèse', 'fields' => []],
            'b' => ['name' => 'Synthese', 'fields' => []],
        ];
        $this->assertSame('Lis @[Synthèse].', WorkflowImproveCitations::repair('Lis @[Synthèse].', $pieces));
    }

    public function testUnePieceEcriteEnToutesLettresRedevientSaCitation(): void
    {
        $a = self::avail('redac');
        $old = 'Rédige pour @{depart.client} à partir de @{resume}.';
        $this->assertSame(
            'Rédige un devis clair à partir de @{resume}.',
            WorkflowImproveCitations::restore($old, 'Rédige un devis clair à partir de « Résumé de la demande ».', $a)
        );
        $this->assertSame('Lis @{resume}.', WorkflowImproveCitations::restore($old, 'Lis "Résumé de la demande".', $a));
        // Déjà citée : rien ne bouge.
        $this->assertSame('Lis @{resume} (« Résumé de la demande »).', WorkflowImproveCitations::restore($old, 'Lis @{resume} (« Résumé de la demande »).', $a));
    }

    // ------------------------------------------------------------------
    // Vérifier : ce qui reste faux
    // ------------------------------------------------------------------

    public function testUneCitationFausseEstNommee(): void
    {
        $a = self::avail('redac');
        $all = WorkflowSpec::pieces(self::def());
        $this->assertNull(WorkflowImproveCitations::problem('Lis @{resume}, @{fiche.delai} et @{depart.client}.', $a, $all));
        $this->assertSame('Le texte cite « Devis », qui n’existe pas encore à ce point du workflow.',
            WorkflowImproveCitations::problem('Relis @{texte}.', $a, $all));
        $this->assertSame('Le texte cite « inconnue », qui n’est pas une pièce que cette brique peut lire.',
            WorkflowImproveCitations::problem('Lis @{inconnue}.', $a, $all));
        $this->assertSame('Le texte cite le champ « prix » de « Fiche devis », qui n’existe pas.',
            WorkflowImproveCitations::problem('Prix : @{fiche.prix}.', $a, $all));
        $this->assertSame('Le texte cite « Note interne », qui n’est pas une pièce que cette brique peut lire.',
            WorkflowImproveCitations::problem('Lis @[Note interne].', $a, $all));
    }

    public function testUnePieceQuiNEstPlusCiteeEstSignalee(): void
    {
        $a = self::avail('redac');
        $old = 'Rédige pour @{depart.client} : @{fiche.montant}, à partir de @{resume}.';
        $this->assertSame('Résumé de la demande', WorkflowImproveCitations::dropped($old, 'Rédige pour @{depart.client} : @{fiche.montant}.', [], $a));
        $this->assertNull(WorkflowImproveCitations::dropped($old, 'Rédige pour @{depart} : @{fiche}, à partir de @{resume}.', [], $a),
            'La pièce entière vaut ses champs, et inversement.');
        $this->assertNull(WorkflowImproveCitations::dropped($old, 'Rédige pour @{depart.client} : @{fiche.montant}.', ['resume'], $a),
            'Lue par « lit aussi » : la brique la lit toujours.');
    }

    // ------------------------------------------------------------------
    // Dans les opérations de MIA
    // ------------------------------------------------------------------

    public function testUneConsigneReecriteEstRepareeAvantDEtreAppliquee(): void
    {
        $res = WorkflowImproveOps::apply(self::def(), ['type' => 'consigne', 'brique' => 'redac',
            'texte' => 'Rédige un devis pour @[Informations de départ › Client] : @{fiche.Montant HT} HT, délai [fiche.delai], à partir de « Résumé de la demande ».'], self::ctx());
        $this->assertNull($res['error'], (string)$res['error']);
        $this->assertSame('Rédige un devis pour @{depart.client} : @{fiche.montant} HT, délai @{fiche.delai}, à partir de @{resume}.',
            WorkflowSpec::node($res['def'], 'redac')['instruction']);
        $this->assertContains('resume', WorkflowSpec::readsOf($res['def'], WorkflowSpec::node($res['def'], 'redac')), 'La brique lit toujours le résumé.');
    }

    public function testUneConsigneQuiCiteFauxOuPerdUnePieceEstRefusee(): void
    {
        $def = self::def();
        $refused = static fn(string $texte): ?string => WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'redac', 'texte' => $texte], self::ctx())['error'];
        $this->assertSame('Le texte cite le champ « prix » de « Fiche devis », qui n’existe pas.',
            $refused('Rédige pour @{depart.client} : @{fiche.prix}, à partir de @{resume}.'));
        $this->assertSame('Le nouveau texte ne cite plus « Résumé de la demande » : la brique ne la lirait plus.',
            $refused('Rédige un beau devis pour @{depart.client} : @{fiche.montant} HT.'));
        $this->assertSame('Le texte cite « Devis », qui n’existe pas encore à ce point du workflow.',
            $refused('Rédige @{texte} pour @{depart.client} : @{fiche.montant}, à partir de @{resume}.'));
        // La question d'une condition aussi ; la note d'une validation ne fait que nommer.
        $this->assertNotNull(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'tri', 'texte' => 'Le montant dépasse-t-il 10 000 € ?'], self::ctx())['error']);
        $this->assertNull(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'relire', 'texte' => 'Vérifiez les prix.'], self::ctx())['error']);
    }

    public function testDefaireNEstJamaisBloqueParLesCitations(): void
    {
        // L'inverse remet le texte d'avant tel quel, même s'il citait mal.
        $def = self::def();
        $def['nodes'][2]['instruction'] = 'Ancien texte sans citation.';
        $def = WorkflowSpec::normalize($def);
        $res = WorkflowImproveOps::revert($def, ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Vieux @[Brouillon perdu].'], self::ctx());
        $this->assertNull($res['error'], (string)$res['error']);
    }

    public function testUneCleTechniqueDeChampSEcritParSonLibelle(): void
    {
        $fields = [
            ['key' => 'montant_estime', 'label' => 'Montant estimé'],
            ['key' => 'date_limite', 'label' => 'Date limite de remise'],
            ['key' => 'exigences', 'label' => 'Exigences techniques'],
            ['key' => 'fh5v4d', 'label' => 'Client'],
        ];
        $text = WorkflowImproveCitations::labelFields(
            '- montant_estime : le montant ; date_limite, exigences, fh5v4d. Cite @{synthese.montant_estime} et « montant_estime », pas xmontant_estime.',
            $fields
        );
        $this->assertSame(
            '- « Montant estimé » : le montant ; « Date limite de remise », exigences, « Client ». Cite @{synthese.montant_estime} et « Montant estimé », pas xmontant_estime.',
            $text,
            'Une clé à « _ » ou à chiffre devient son libellé ; un mot ordinaire, une citation et un autre mot restent.'
        );
        // Rien à remplacer : le texte revient tel quel.
        $this->assertSame('Texte simple.', WorkflowImproveCitations::labelFields('Texte simple.', $fields));
        $this->assertSame('montant_estime', WorkflowImproveCitations::labelFields('montant_estime', []));

        // À l'analyse : les champs de la pièce que la brique remet — et ceux des pièces qu'elle lit — sont nommés comme dans l'éditeur.
        $def = self::def();
        $def['nodes'][1]['output']['fields'][] = ['key' => 'remise_pct', 'label' => 'Remise accordée', 'type' => 'number'];
        $def = WorkflowSpec::normalize($def);
        $fixed = WorkflowImproveCitations::repairProposals($def, [
            ['id' => 1, 'title' => 'Structurer', 'criteria' => ['quality'], 'why' => '', 'after' => null,
             'op' => ['type' => 'consigne', 'brique' => 'chiffre', 'texte' => 'Chiffre à partir de @{resume} : renseigne remise_pct.']],
            ['id' => 2, 'title' => 'Préciser', 'criteria' => ['quality'], 'why' => '', 'after' => null,
             'op' => ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige pour @{depart.client} avec @{fiche.montant} et @{resume} ; rappelle remise_pct.']],
        ]);
        $this->assertSame('Chiffre à partir de @{resume} : renseigne « Remise accordée ».', $fixed[0]['op']['texte']);
        $this->assertSame('Rédige pour @{depart.client} avec @{fiche.montant} et @{resume} ; rappelle « Remise accordée ».', $fixed[1]['op']['texte']);
        // Le prompt nomme les champs d'une pièce par leur libellé, et le demande.
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Workflow/WorkflowImprove.php');
        $this->assertStringContainsString('nomme-le par son libellé entre guillemets', $src);
        $this->assertStringNotContainsString("\$f['key'] . ' « ' . \$f['label']", $src, 'La liste des champs d’une pièce ne donne plus la clé.');
    }

    public function testLaCarteMontreLesVraiesPieces(): void
    {
        $proposals = [[
            'id' => 1, 'title' => 'Plus précis', 'criteria' => ['quality'], 'why' => '', 'after' => null,
            'op' => ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige pour @[Informations de départ › Client] : @{fiche.Montant HT}, à partir de @[Résumé de la demande].'],
        ]];
        $fixed = WorkflowImproveCitations::repairProposals(self::def(), $proposals);
        $this->assertSame('Rédige pour @{depart.client} : @{fiche.montant}, à partir de @{resume}.', $fixed[0]['op']['texte']);
        $card = WorkflowImproveView::card($fixed[0], self::def(), self::ctx(), ['letters' => [1 => 'A']]);
        $kept = array_values(array_filter($card['change']['diff'], static fn(array $s): bool => $s['op'] !== 'del'));
        $after = implode('', array_column($kept, 'text'));
        $this->assertStringNotContainsString('@[', $after);
        $this->assertStringNotContainsString('@{', $after);
        // Chaque pièce citée est une pastille à son nom, comme dans le champ de l'éditeur.
        $cites = array_column(array_filter($kept, static fn(array $s): bool => !empty($s['cite'])), 'text');
        $this->assertSame(['Informations de départ › Client', 'Fiche devis › Montant HT', 'Résumé de la demande'], $cites, 'La carte nomme la pièce, comme l’éditeur.');
        // L'analyse répare avant de vérifier et d'enregistrer.
        $this->assertStringContainsString("WorkflowImproveCitations::repairProposals(\$def, \$parsed['proposals'])",
            (string)file_get_contents(dirname(__DIR__, 2) . '/src/Workflow/WorkflowImproveRun.php'));
    }

    public function testUneBriqueNouvelleQuiCiteFauxEstRefusee(): void
    {
        $why = WorkflowImproveOps::apply(self::def(), ['type' => 'ajouter', 'apres' => 'chiffre', 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Contrôle', 'consigne' => 'Contrôle @{fiche.prix}.',
        ]], self::ctx())['error'];
        $this->assertSame('Le texte cite le champ « prix » de « Fiche devis », qui n’existe pas.', $why);
    }

    public function testLeModeleVoitLesCitationsExactes(): void
    {
        $user = WorkflowImprove::prompt(['criteria' => ['quality'], 'text' => '', 'runs' => false, 'remarks' => false], self::def(), [], self::ctx())['user'];
        $this->assertStringContainsString('@{resume} « Résumé de la demande »', $user);
        $this->assertStringContainsString('@{fiche.montant} « Montant HT »', $user);
        $this->assertStringContainsString('@{depart.client} « Client »', $user);
        $system = WorkflowImprove::prompt(['criteria' => ['quality'], 'text' => '', 'runs' => false, 'remarks' => false], self::def(), [], self::ctx())['system'];
        $this->assertStringContainsString('jamais son nom en toutes lettres, entre crochets, entre guillemets ou en @[…]', $system);
    }

    public function testLesRefusSontTraduits(): void
    {
        $dict = (array)(require dirname(__DIR__, 2) . '/lang/en.php');
        foreach ([
            'Le texte cite « {cite} », qui n’est pas une pièce que cette brique peut lire.',
            'Le texte cite « {nom} », qui n’existe pas encore à ce point du workflow.',
            'Le texte cite le champ « {champ} » de « {nom} », qui n’existe pas.',
            'Le nouveau texte ne cite plus « {nom} » : la brique ne la lirait plus.',
        ] as $key) {
            $this->assertArrayHasKey($key, $dict, $key);
        }
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString("require ROOT . '/src/Workflow/WorkflowImproveCitations.php';", (string)file_get_contents($root . '/config/classes.php'));
        $this->assertStringContainsString("'/src/Workflow/WorkflowImproveCitations.php'", (string)file_get_contents($root . '/tests/bootstrap.php'));
    }

    // ------------------------------------------------------------------
    // L'ordre des propositions : celui du workflow
    // ------------------------------------------------------------------

    private static function proposal(string $title, array $op, ?int $after = null): array
    {
        return ['titre' => $title, 'criteres' => ['quality'], 'pourquoi' => 'w', 'preuves' => [], 'operation' => $op, 'apres_proposition' => $after];
    }

    /** @return list<string> titres, dans l'ordre rendu */
    private static function order(array $props, array $keys): array
    {
        $res = WorkflowImprove::parse((string)json_encode(['propositions' => $props], JSON_UNESCAPED_UNICODE), ['quality'], $keys);
        return array_column($res['proposals'], 'title');
    }

    public function testLesPropositionsSuiventLOrdreDuWorkflow(): void
    {
        $keys = array_column(WorkflowSpec::flatNodes(self::def()), 'key');
        $brick = ['type' => 'etape', 'titre' => 'Contrôle', 'consigne' => 'Contrôle @{fiche}.'];
        $res = WorkflowImprove::parse((string)json_encode(['propositions' => [
            self::proposal('Validation', ['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => 7]),
            self::proposal('Rédaction', ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'x']),
            self::proposal('Sur la brique ajoutée', ['type' => 'consigne', 'brique' => '@5', 'texte' => 'y']),
            self::proposal('Synthèse', ['type' => 'erreur', 'brique' => 'synth', 'essais' => 1, 'ensuite' => 'stop']),
            self::proposal('Après le chiffrage', ['type' => 'ajouter', 'apres' => 'chiffre', 'brique_nouvelle' => $brick]),
            self::proposal('En tête', ['type' => 'ajouter', 'apres' => 'début', 'brique_nouvelle' => $brick]),
        ]], JSON_UNESCAPED_UNICODE), ['quality'], $keys);
        $this->assertSame(
            ['En tête', 'Synthèse', 'Après le chiffrage', 'Sur la brique ajoutée', 'Rédaction', 'Validation'],
            array_column($res['proposals'], 'title'),
            'Du début du workflow à la fin ; une brique ajoutée après celle qu’elle suit.'
        );
        // Renumérotées dans cet ordre : A, B, C… suivent le rail ; « @n » et « après » suivent.
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($res['proposals'], 'id'));
        $byTitle = array_column($res['proposals'], null, 'title');
        $this->assertSame('@3', $byTitle['Sur la brique ajoutée']['op']['brique']);
        $this->assertSame(3, $byTitle['Sur la brique ajoutée']['after']);
    }

    public function testUneDependanceRestePremiere(): void
    {
        $keys = array_column(WorkflowSpec::flatNodes(self::def()), 'key');
        // « Synthèse » (début du rail) dépend de « Validation » (fin) : elle passe après.
        $this->assertSame(['Rédaction', 'Validation', 'Synthèse'], self::order([
            self::proposal('Validation', ['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => 7]),
            self::proposal('Synthèse', ['type' => 'erreur', 'brique' => 'synth', 'essais' => 1, 'ensuite' => 'stop'], 1),
            self::proposal('Rédaction', ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'x']),
        ], $keys));
        // Deux propositions sur la même brique : l'ordre du modèle (la plus utile d'abord).
        $this->assertSame(['Deuxième', 'Première'], array_reverse(self::order([
            self::proposal('Première', ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'x']),
            self::proposal('Deuxième', ['type' => 'erreur', 'brique' => 'redac', 'essais' => 1, 'ensuite' => 'stop']),
        ], $keys)));
        // Une brique inconnue : à la fin.
        $this->assertSame(['Rédaction', 'Inconnue'], self::order([
            self::proposal('Inconnue', ['type' => 'consigne', 'brique' => 'nulle_part', 'texte' => 'x']),
            self::proposal('Rédaction', ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'x']),
        ], $keys));
    }
}
