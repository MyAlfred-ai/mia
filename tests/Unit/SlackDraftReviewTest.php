<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once ROOT . '/src/Controllers/ChatController.php';

/**
 * Carte de RELECTURE d'un message Slack avant sa publication.
 *
 * Le problème résolu : la carte d'approbation montrait le canal et 280
 * caractères de mrkdwn brut (astérisques, `<url|libellé>`), et corriger un mot
 * obligeait à le redemander au modèle. Désormais la carte montre le message en
 * entier, mis en forme comme Slack l'affichera, modifiable en place ou
 * réécrit par MIA, puis publié d'un clic — la version affichée, enregistrée
 * avant toute publication.
 *
 * 1. Conversions mrkdwn ↔ Markdown ↔ HTML (pures), dont l'aller-retour.
 * 2. Bloc `slack` de l'aperçu, modification, amélioration (pures).
 * 3. Le même aller-retour à travers le VRAI convertisseur de l'éditeur
 *    (chat.js, exécuté sous node).
 * 4. Câblage : route, contrôleur, carte, chargement, docs.
 */
final class SlackDraftReviewTest extends TestCase
{
    /** Ce que le modèle écrit (Markdown), tel qu'il arrive au handler. */
    private const CORPUS = [
        "**Compte rendu**\n\n- point *important*\n- [le doc](https://ex.fr/a_b_c)",
        "# Titre\nTexte avec `code_x` et ~~barré~~.",
        "a & b < c > d",
        "> une citation\n> sur deux lignes\n\nSuite du message",
        "```\nif (a < b) { x = **y**; }\n```\n\nFin _italique_ et snake_case_name",
        "1. un\n2. deux",
        "Contact : [Marie](mailto:marie@ex.fr) et https://ex.fr/page",
        "**Budget** : 12 000 € — *à valider* avant jeudi !",
        "Bonjour l'équipe,\n\nLa livraison passe à **jeudi**.\nMerci de prévenir vos clients.",
    ];

    private static function lire(string $chemin): string
    {
        return (string)file_get_contents(ROOT . '/' . $chemin);
    }

    // ---------------------------------------------------------------------
    // 1. Conversions
    // ---------------------------------------------------------------------

    public function testLeMarkdownDUnMessageRedonneExactementLeMemeMessage(): void
    {
        foreach (self::CORPUS as $md) {
            $mrkdwn = SlackMrkdwn::toMrkdwn($md);
            $this->assertSame(
                $mrkdwn,
                SlackMrkdwn::toMrkdwn(SlackMrkdwn::toMarkdown($mrkdwn)),
                'Un texte non retouché doit repartir à l\'identique : ' . $md
            );
        }
    }

    public function testLeMarkdownRendLesMarquesQueLeModeleEcrit(): void
    {
        $md = SlackMrkdwn::toMarkdown("*Titre*\n\n• point _important_ ~barré~\n• <https://ex.fr|le doc> &amp; &lt;b&gt;");
        $this->assertSame("**Titre**\n\n- point *important* ~~barré~~\n- [le doc](https://ex.fr) & <b>", $md);
        // Les mentions (que le modèle ne peut pas écrire) deviennent lisibles.
        $this->assertSame('Merci @Marie dans #général', SlackMrkdwn::toMarkdown('Merci <@U01ABC|Marie> dans <#C02XYZ|général>'));
    }

    public function testLeRenduMontreLeMessageCommeSlackSansRienLaisserEntrer(): void
    {
        $html = SlackMrkdwn::toHtml(SlackMrkdwn::toMrkdwn(self::CORPUS[0]));
        $this->assertSame('<p><strong>Compte rendu</strong></p><ul><li>point <em>important</em></li><li><a href="https://ex.fr/a_b_c">le doc</a></li></ul>', $html);

        $this->assertSame('<blockquote>une citation<br>sur deux lignes</blockquote><p>Suite du message</p>',
            SlackMrkdwn::toHtml(SlackMrkdwn::toMrkdwn(self::CORPUS[3])));
        $this->assertStringContainsString('<pre><code>if (a &lt; b) { x = **y**; }</code></pre>',
            SlackMrkdwn::toHtml(SlackMrkdwn::toMrkdwn(self::CORPUS[4])));
        $this->assertStringContainsString('<code>code_x</code>', SlackMrkdwn::toHtml(SlackMrkdwn::toMrkdwn(self::CORPUS[1])));
        $this->assertStringContainsString('<del>barré</del>', SlackMrkdwn::toHtml(SlackMrkdwn::toMrkdwn(self::CORPUS[1])));
        $this->assertStringContainsString('<a href="https://ex.fr/page">https://ex.fr/page</a>', SlackMrkdwn::toHtml(SlackMrkdwn::toMrkdwn(self::CORPUS[6])));

        // Mentions lisibles ; rien d'actif ne passe.
        $piege = SlackMrkdwn::toHtml('Salut <@U01ABC|Marie> <!here> <javascript:alert(1)|clic> &lt;script&gt;alert(1)&lt;/script&gt; <https://a.fr?x=1&amp;y=2|lien>');
        $this->assertStringContainsString('<span class="slack-mention">@Marie</span>', $piege);
        $this->assertStringContainsString('<span class="slack-mention">@here</span>', $piege);
        $this->assertStringNotContainsString('href="javascript', $piege);
        $this->assertStringNotContainsString('<script', $piege);
        $this->assertStringContainsString('<a href="https://a.fr?x=1&amp;y=2">lien</a>', $piege);
        $this->assertSame('', SlackMrkdwn::toHtml("  \n "));
    }

    // ---------------------------------------------------------------------
    // 2. Bloc de l'aperçu, modification, amélioration
    // ---------------------------------------------------------------------

    public function testLaCarteMontreLeMessageEnEntierEtOuIlPart(): void
    {
        $long = str_repeat('Une phrase du message. ', 40);
        $args = UserSlackService::normalizePostArgs(['canal' => 'projet-x', 'texte' => "**Point**\n\n" . $long]);
        $preview = UserSlackService::actionPreview(SlackDraftReview::TOOL, $args);

        $s = $preview['slack'];
        $this->assertSame('#projet-x', $s['destination']);
        $this->assertFalse($s['direct']);
        $this->assertFalse($s['fil']);
        $this->assertSame($args['texte'], $s['texte'], 'Le texte ENTIER, pas un extrait.');
        $this->assertStringContainsString('<strong>Point</strong>', $s['texte_html']);
        $this->assertStringStartsWith('**Point**', $s['texte_md']);
        $this->assertTrue($s['modifiable']);
        $this->assertFalse($s['tronque']);
        $this->assertSame(array_keys(MailDraftReview::PRESETS), array_column($s['presets'], 'key'), 'Mêmes préréglages que l\'email.');
        $this->assertSame(1, $s['version']);
        // L'extrait des autres lecteurs reste.
        $this->assertLessThanOrEqual(281, mb_strlen((string)$preview['apercu']));

        // Message direct, dans un fil, fichiers d'un workflow.
        $direct = SlackDraftReview::block([
            'personne'   => UserSlackService::personRef('U01ABC', 'Marie Dupont'),
            'texte'      => 'Coucou',
            'repondre_a' => '1720000000.123456',
            WorkflowDeliveries::ATTACH_KEY => [['run_id' => 3, 'piece' => 'rapport', 'name' => 'rapport.pdf']],
        ]);
        $this->assertSame('Marie Dupont', $direct['destination']);
        $this->assertTrue($direct['direct']);
        $this->assertTrue($direct['fil']);
        $this->assertSame(['rapport.pdf'], $direct['fichiers']);

        // Trop long pour être relu en riche : texte brut, non modifiable ici.
        $tresLong = SlackDraftReview::block(['canal' => 'x', 'texte' => str_repeat('ab ', 3700)]);
        $this->assertFalse($tresLong['tronque']);
        $this->assertFalse($tresLong['modifiable']);
        $this->assertSame('', $tresLong['texte_html']);
        $enorme = SlackDraftReview::block(['canal' => 'x', 'texte' => str_repeat('b', SlackDraftReview::TEXTE_APERCU_MAX + 50)]);
        $this->assertTrue($enorme['tronque']);
        $this->assertSame(SlackDraftReview::TEXTE_APERCU_MAX, strlen($enorme['texte']));

        // Compté en octets : un message d'émojis ne fait jamais déborder la
        // colonne de l'aperçu (TEXT, 64 Ko), et un caractère n'est jamais coupé.
        foreach ([3000, 20000] as $n) {
            $emojis  = ['canal' => 'x', 'texte' => str_repeat('🚀 *ok* ', $n)];
            $preview = UserSlackService::actionPreview(SlackDraftReview::TOOL, $emojis);
            $this->assertLessThan(60000, strlen((string)json_encode($preview, JSON_UNESCAPED_UNICODE)));
            $this->assertTrue(mb_check_encoding($preview['slack']['texte'], 'UTF-8'));
        }
    }

    public function testUneRetoucheNeChangeQueLeTexteEtLeConvertitUneFois(): void
    {
        $args = [
            'canal'      => '#projet-x',
            'personne'   => '',
            'texte'      => '*Avant*',
            'repondre_a' => '1720000000.123456',
            WorkflowDeliveries::ATTACH_KEY => [['run_id' => 3, 'piece' => 'p', 'name' => 'p.pdf']],
        ];
        $edit = SlackDraftReview::applyEdit($args, ['texte' => "**Après** la *retouche* — [doc](https://ex.fr)"]);
        $this->assertSame('*Après* la _retouche_ — <https://ex.fr|doc>', $edit['texte']);
        $this->assertSame('#projet-x', $edit['canal']);
        $this->assertSame('1720000000.123456', $edit['repondre_a']);
        $this->assertSame($args[WorkflowDeliveries::ATTACH_KEY], $edit[WorkflowDeliveries::ATTACH_KEY]);
        // Ce que publie le service : la version retouchée, sans reconversion.
        $this->assertSame($edit['texte'], UserSlackService::assertPostArgs($edit)['texte']);

        // Texte absent du POST : inchangé.
        $this->assertSame($args, SlackDraftReview::applyEdit($args, []));

        // Vide : refusé, sauf si des fichiers partent avec le message.
        $sansFichier = $args;
        unset($sansFichier[WorkflowDeliveries::ATTACH_KEY]);
        try {
            SlackDraftReview::applyEdit($sansFichier, ['texte' => "  \n "]);
            $this->fail('Un message vide doit être refusé.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Le message est vide.', $e->getMessage());
        }
        $this->assertSame('', SlackDraftReview::applyEdit($args, ['texte' => ''])['texte']);
    }

    public function testChaqueRevisionEstNumeroteeDepuisLaPrecedente(): void
    {
        $preview = UserSlackService::actionPreview(SlackDraftReview::TOOL, ['canal' => 'x', 'texte' => 'a']);
        $v2 = SlackDraftReview::withRevision($preview, $preview, 'Modifié à la main');
        $this->assertSame(2, $v2['slack']['version']);
        $this->assertSame('Modifié à la main', $v2['slack']['revision']);
        $v3 = SlackDraftReview::withRevision($preview, $v2, 'Amélioré par MIA : plus court');
        $this->assertSame(3, $v3['slack']['version']);
        $this->assertSame(['x' => 1], SlackDraftReview::withRevision(['x' => 1], $v2, 'n'), 'Sans bloc slack : intact.');
    }

    public function testLAmeliorationDitOuPartLeMessageEtCeQuOnVeut(): void
    {
        $args = ['personne' => UserSlackService::personRef('U01ABC', 'Marie'), 'texte' => '*Coucou* _toi_'];
        $prompt = SlackDraftReview::improvementPrompt($args, 'Plus court', "Utilisateur : écris à Marie\n");
        $this->assertStringContainsString('message direct à Marie', $prompt['user']);
        $this->assertStringContainsString('**Coucou** *toi*', $prompt['user'], 'Le modèle relit du Markdown, pas du mrkdwn.');
        $this->assertStringContainsString('« Plus court »', $prompt['user']);
        $this->assertStringContainsString('écris à Marie', $prompt['user']);
        $this->assertStringContainsString('{"corps": "…"}', $prompt['system']);
        // Sa réponse se lit par le lecteur de l'email, et se pose convertie.
        $parsed = MailDraftReview::parseImprovedJson('{"corps": "**Salut** Marie"}');
        $this->assertSame('*Salut* Marie', SlackDraftReview::withText($args, (string)$parsed['corps'])['texte']);
    }

    public function testLeModeleNeRecopiePasLeMessageDansSaReponse(): void
    {
        $slack = ChatController::pendingWriteMessage(false, false, true);
        $this->assertStringContainsString('NE RECOPIE PAS le message', $slack);
        $this->assertStringContainsString('carte de relecture', $slack);
        $this->assertStringContainsString("n'affirme JAMAIS que le message est parti", $slack);
        $this->assertStringContainsString('tu ne peux ni approuver', ChatController::pendingWriteMessage(false, true, true), 'Conversation vocale : même invite.');
        $this->assertSame(ChatController::pendingWriteMessage(false), ChatController::pendingWriteMessage(false, false, false));
        $this->assertStringContainsString('sans recopier le message', SlackTools::guidanceFor(true, false));
    }

    public function testLisLeLitLeMessageEnEntier(): void
    {
        $texte = 'La livraison passe à jeudi, prévenez vos clients et confirmez la date.';
        $preview = UserSlackService::actionPreview(SlackDraftReview::TOOL, UserSlackService::normalizePostArgs(['canal' => 'projet-x', 'texte' => '**' . $texte . '**']));
        $lu = SpeechSynthesizer::cardText($preview);
        $this->assertStringContainsString('Message Slack pour #projet-x.', $lu);
        $this->assertStringContainsString($texte, $lu);
        $this->assertStringNotContainsString('*', $lu);
    }

    // ---------------------------------------------------------------------
    // 3. Le convertisseur de l'éditeur (chat.js), exécuté sous node
    // ---------------------------------------------------------------------

    public function testUnMessageRelusDansLaCarteRepartALIdentique(): void
    {
        $node = self::node();
        if ($node === null) {
            $this->markTestSkipped('node introuvable.');
        }
        $chat = self::lire('public/assets/js/chat.js');

        $cas = [];
        foreach (self::CORPUS as $md) {
            $mrkdwn = SlackMrkdwn::toMrkdwn($md);
            $cas[] = ['mrkdwn' => $mrkdwn, 'html' => SlackMrkdwn::toHtml($mrkdwn)];
        }
        // Une retouche faite dans l'éditeur (un mot ajouté, du gras posé à la main).
        $cas[] = ['mrkdwn' => '*Livraison* jeudi — <https://ex.fr|suivi>', 'html' => '<p><b>Livraison</b> jeudi <i>matin</i> — <a href="https://ex.fr">suivi</a></p><div>Merci&nbsp;!</div>'];

        $script = self::miniDom()
            . self::constanteJs($chat, 'SLACK_MD_BLOCKS') . "\n"
            . self::fonctionJs($chat, 'mailMdWrap') . "\n"
            . self::fonctionJs($chat, 'slackMdInline') . "\n"
            . self::fonctionJs($chat, 'slackHtmlToMarkdown') . "\n"
            . 'const cas = ' . json_encode($cas, JSON_UNESCAPED_UNICODE) . ";\n"
            . "process.stdout.write(JSON.stringify(cas.map(c => slackHtmlToMarkdown(parse(c.html)))));\n";
        $sorties = self::executerJs($node, $script);

        foreach (self::CORPUS as $i => $md) {
            $this->assertSame($cas[$i]['mrkdwn'], SlackMrkdwn::toMrkdwn((string)$sorties[$i]),
                "Aperçu → éditeur → publication doit redonner le même message : $md\nMarkdown lu : " . $sorties[$i]);
        }
        $retouche = SlackMrkdwn::toMrkdwn((string)$sorties[count(self::CORPUS)]);
        $this->assertSame("*Livraison* jeudi _matin_ — <https://ex.fr|suivi>\n\nMerci !", str_replace("\u{00A0}", ' ', $retouche));
    }

    // ---------------------------------------------------------------------
    // 4. Câblage
    // ---------------------------------------------------------------------

    public function testLaRouteEtLeControleurReprennentLeCircuitDeLEmail(): void
    {
        $this->assertStringContainsString("\$router->post('/chat/{id}/slack-draft/revise', [ChatController::class, 'reviseSlackDraft']);", self::lire('public/index.php'));
        $this->assertTrue(method_exists(ChatController::class, 'reviseSlackDraft'));

        $src = self::lire('src/Controllers/ChatController.php');
        $debut = strpos($src, 'public function reviseSlackDraft(');
        $this->assertIsInt($debut);
        $corps = substr($src, $debut, (int)strpos($src, "\n    }\n", $debut) - $debut);
        // Une action Slack en attente, de CETTE conversation ; rien n'est publié.
        $this->assertStringContainsString('DrivePendingAction::findPending($actionId, (int)$user[\'id\'], $convId)', $corps);
        $this->assertStringContainsString('SlackDraftReview::isSlackTool($tool)', $corps);
        $this->assertStringContainsString('DrivePendingAction::updatePending(', $corps);
        $this->assertStringContainsString('Provenance::carry(', $corps);
        $this->assertStringNotContainsString('postMessage', $corps);
        // Quota AVANT l'appel payant.
        $this->assertLessThan(strpos($corps, '$this->improveSlackDraft('), strpos($corps, 'isCreditQuotaExceeded'));
        // Réécriture comptée au grand livre, avec le modèle de la conversation.
        $improve = substr($src, (int)strpos($src, 'private function improveSlackDraft('), 2500);
        $this->assertStringContainsString('$this->resolveHelperLlm($conv, false)', $improve);
        $this->assertStringContainsString('UsageSource::MAIL_ASSIST', $improve);
        $this->assertStringContainsString('LlmErrorPresenter::parse($raw)', $improve);
        // Le modèle ne recopie pas le message déposé.
        $this->assertStringContainsString('self::pendingWriteMessage($mailService !== null, $voiceMode, SlackDraftReview::isSlackTool($tool))', $src);
    }

    public function testLaCarteEnregistreLaRetoucheAvantDePublier(): void
    {
        $js = self::lire('public/assets/js/chat.js');
        $render = self::fonctionJs($js, 'renderDriveConfirmCard');
        $this->assertStringContainsString('if (data.slack && typeof data.slack === \'object\') {', $render);
        $this->assertStringContainsString('return renderSlackDraftCard(target, data);', $render);

        // Publier (clic, voix, lot) : le texte modifié part d'abord, refusé = rien ne part.
        $resolve = self::fonctionJs($js, 'resolveDriveAction');
        $flush = strpos($resolve, 'flushSlackDraftEdits(card)');
        $this->assertIsInt($flush);
        $this->assertLessThan(strpos($resolve, "b.disabled = true"), $flush);
        $this->assertStringContainsString("return 'refused'", $resolve);
        $this->assertStringContainsString('lockSlackDraftEditor(card)', $resolve);
        $this->assertStringContainsString('flushSlackDraftEdits(card)', self::fonctionJs($js, 'resolveDriveBatch'));
        $this->assertStringContainsString("paintSlackDraftCard(card, 'preview', { error: msg })", self::fonctionJs($js, 'applyDriveDecision'));

        $paint = self::fonctionJs($js, 'paintSlackDraftCard');
        $this->assertStringContainsString('contenteditable="true"', $paint);
        $this->assertStringContainsString('slackDraftActionsHtml(card, mode)', $paint);
        $actions = self::fonctionJs($js, 'slackDraftActionsHtml');
        foreach (['data-act="approve"', 'data-act="improve"', 'data-act="undo"', 'data-act="cancel"'] as $bouton) {
            $this->assertStringContainsString($bouton, $actions);
        }
        $this->assertStringContainsString("t('Publier')", self::fonctionJs($js, 'slackDraftPublishLabel'));
        $this->assertStringContainsString('/slack-draft/revise', self::fonctionJs($js, 'saveSlackDraftText'));
        $this->assertStringContainsString('/slack-draft/revise', self::fonctionJs($js, 'reviseSlackDraft'));

        $css = self::lire('public/assets/css/main.css');
        $this->assertStringContainsString('.slack-draft-card {', $css);
        $this->assertStringContainsString('.slack-draft-body .slack-mention', $css);
    }

    public function testLaClasseEstChargeeDesDeuxCotesEtDocumentee(): void
    {
        $this->assertStringContainsString("require ROOT . '/src/Slack/SlackDraftReview.php';", self::lire('config/classes.php'));
        $this->assertStringContainsString("'/src/Slack/SlackDraftReview.php',", self::lire('tests/bootstrap.php'));
        $classes = self::lire('config/classes.php');
        $this->assertLessThan(strpos($classes, 'SlackDraftReview.php'), strpos($classes, 'MailDraftReview.php'));

        $this->assertStringContainsString('carte de relecture', self::lire('docs/user/fonctionnalites/connecteurs/travailler-avec-slack.md'));
        $this->assertStringContainsString('**Publier**', self::lire('docs/GUIDE-UTILISATEUR.md'));
        $this->assertStringContainsString('id: slack-relire-retoucher-avant-publication', self::lire('docs/NOUVEAUTES.md'));
    }

    // ---------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------

    /** Un DOM minimal : de quoi faire tourner le convertisseur de l'éditeur sur un HTML contrôlé. */
    private static function miniDom(): string
    {
        return <<<'JS'
const Node = { ELEMENT_NODE: 1, TEXT_NODE: 3 };
const ENT = { '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#039;': "'", '&nbsp;': ' ' };
const decode = s => s.replace(/&(amp|lt|gt|quot|#039|nbsp);/g, m => ENT[m]);
function text(v) { return { nodeType: 3, nodeValue: v, cloneNode() { return text(v); } }; }
function mk(tag) {
    const n = {
        nodeType: 1, tagName: tag.toUpperCase(), attrs: {}, childNodes: [],
        appendChild(c) { this.childNodes.push(c); return c; },
        getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
        get children() { return this.childNodes.filter(c => c.nodeType === 1); },
        get textContent() { return this.childNodes.map(c => c.nodeType === 3 ? c.nodeValue : c.textContent).join(''); },
        cloneNode(deep) {
            const c = mk(tag);
            c.attrs = Object.assign({}, this.attrs);
            if (deep) this.childNodes.forEach(ch => c.appendChild(ch.cloneNode(true)));
            return c;
        },
    };
    return n;
}
const document = { createElement: mk };
function parse(html) {
    const root = mk('div');
    const stack = [root];
    const re = /<(\/?)([a-z0-9]+)([^>]*)>|([^<]+)/gi;
    let m;
    while ((m = re.exec(html))) {
        if (m[4] !== undefined) { stack[stack.length - 1].appendChild(text(decode(m[4]))); continue; }
        if (m[1] === '/') { stack.pop(); continue; }
        const node = mk(m[2].toLowerCase());
        const attr = /([a-z-]+)="([^"]*)"/gi;
        let a;
        while ((a = attr.exec(m[3]))) node.attrs[a[1]] = decode(a[2]);
        stack[stack.length - 1].appendChild(node);
        if (node.tagName !== 'BR') stack.push(node);
    }
    return root;
}

JS;
    }

    /** Une fonction de premier niveau de chat.js, accolades équilibrées. */
    private static function fonctionJs(string $source, string $nom): string
    {
        $debut = strpos($source, 'function ' . $nom . '(');
        self::assertIsInt($debut, "Fonction $nom introuvable dans chat.js.");
        if (substr($source, $debut - 6, 6) === 'async ') {
            $debut -= 6;
        }
        // Le corps s'ouvre après la liste des paramètres (`opts = {}` en porte une).
        $ouvre = strpos($source, ") {\n", $debut) + 2;
        $niveau = 0;
        for ($i = $ouvre, $n = strlen($source); $i < $n; $i++) {
            if ($source[$i] === '{') {
                $niveau++;
            } elseif ($source[$i] === '}') {
                $niveau--;
                if ($niveau === 0) {
                    return substr($source, $debut, $i - $debut + 1);
                }
            }
        }
        self::fail("Fonction $nom : accolades non équilibrées.");
    }

    /** Une constante d'une ligne (`const NOM = …;`). */
    private static function constanteJs(string $source, string $nom): string
    {
        $trouve = preg_match('/^const ' . preg_quote($nom, '/') . ' = .*;$/m', $source, $m);
        self::assertSame(1, $trouve, "Constante $nom introuvable dans chat.js.");
        return $m[0];
    }

    /** @return array<int|string, mixed> */
    private static function executerJs(string $node, string $script): array
    {
        $fichier = tempnam(sys_get_temp_dir(), 'mia-slack-js-');
        file_put_contents($fichier, $script);
        try {
            $processus = proc_open([$node, $fichier], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);
            if (!is_resource($processus)) {
                self::fail('Impossible de lancer node.');
            }
            $sortie  = stream_get_contents($tubes[1]);
            $erreurs = stream_get_contents($tubes[2]);
            fclose($tubes[1]);
            fclose($tubes[2]);
            $code = proc_close($processus);
        } finally {
            @unlink($fichier);
        }
        $resultat = json_decode((string)$sortie, true);
        if ($code !== 0 || !is_array($resultat)) {
            self::fail("chat.js a échoué sous node (code $code) :\n" . $erreurs);
        }
        return $resultat;
    }

    private static function node(): ?string
    {
        $explicite = getenv('NODE_BINARY');
        if (is_string($explicite) && $explicite !== '' && is_executable($explicite)) {
            return $explicite;
        }
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dir) {
            $candidat = rtrim($dir, '/') . '/node';
            if ($dir !== '' && is_executable($candidat)) {
                return $candidat;
            }
        }
        return null;
    }
}
