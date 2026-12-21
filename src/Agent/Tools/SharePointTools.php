<?php

declare(strict_types=1);

/**
 * Outils SharePoint du chat (OAuth délégué) : sites, recherche, parcours,
 * lecture de fichiers et de listes ; et, sous approbation, création,
 * modification, déplacement ou renommage, copie et suppression de fichiers,
 * de dossiers et d'éléments de liste.
 *
 * Même contrat que les autres fournisseurs : toute erreur revient AU MODÈLE
 * en ['error' => message FR], jamais une exception qui casserait le flux ;
 * toute écriture passe par la file d'approbation ($this->turn->queueWrite),
 * rien n'est exécuté pendant le flux. Chaque handler d'écriture RÉSOUT sa
 * cible avant la carte (nom réel, emplacement, nombre d'éléments d'un dossier,
 * eTag) : la carte nomme ce qui va changer, et l'exécution refuse d'agir sur
 * un élément modifié depuis (cf. UserSharePointService, piège 6).
 */
final class SharePointTools extends AbstractToolProvider
{
    public function __construct(AgentTurn $turn, private readonly UserSharePointService $sp)
    {
        parent::__construct($turn);
        // Dates lues et écrites dans le fuseau du navigateur.
        $sp->setTimeZone($turn->timeZone);
    }

    public function key(): string
    {
        return 'sharepoint';
    }

    public function connector(): ?string
    {
        return 'sharepoint';
    }

    public function definitions(): array
    {
        return self::definitionsFor($this->sp->canWrite());
    }

    public function guidance(): string
    {
        return self::guidanceFor($this->sp->canWrite());
    }

    public function externalContentTools(): array
    {
        return [
            'rechercher_sharepoint',
            'lister_sites_sharepoint',
            'parcourir_sharepoint',
            'lire_fichier_sharepoint',
            'lire_liste_sharepoint',
        ];
    }

    public function handlers(): array
    {
        $sp         = $this->sp;
        $textBudget = $this->turn->textBudget;
        $queue      = $this->turn->queueWrite;
        $h = [];

        $h['lister_sites_sharepoint'] = function (array $args) use ($sp) {
            $this->sseEmit(['phase' => 'sharepoint_search']);
            try {
                return self::hintIfEmpty($sp->listSites(self::str($args['recherche'] ?? ''), self::int($args['max_resultats'] ?? 20, 20)),
                    'sites', "Aucun site. Essaie un autre mot du nom du site, ou cherche directement le document avec rechercher_sharepoint.");
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
        };
        $h['rechercher_sharepoint'] = function (array $args) use ($sp) {
            $this->sseEmit(['phase' => 'sharepoint_search']);
            try {
                return self::hintIfEmpty($sp->search(
                    self::str($args['requete'] ?? ''),
                    self::str($args['type'] ?? 'fichiers'),
                    self::str($args['site'] ?? ''),
                    self::int($args['max_resultats'] ?? 10, 10)
                ), 'resultats', "Rien trouvé. Élargis : moins de mots, un synonyme, sans le site ; ou parcours le site "
                    . "(parcourir_sharepoint). La recherche ne voit que ce que l'utilisateur peut ouvrir, et un document "
                    . "très récent peut ne pas encore être indexé.");
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
        };
        $h['parcourir_sharepoint'] = function (array $args) use ($sp) {
            $this->sseEmit(['phase' => 'sharepoint_read']);
            try {
                return $sp->browse(
                    self::str($args['emplacement'] ?? ''),
                    self::str($args['filtre'] ?? ''),
                    self::int($args['max_resultats'] ?? 50, 50)
                );
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
        };
        $h['lire_fichier_sharepoint'] = function (array $args) use ($sp, $textBudget) {
            $this->sseEmit(['phase' => 'sharepoint_read']);
            try {
                return $sp->readFile(self::str($args['fichier'] ?? ''), $textBudget, self::partArg($args));
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
        };
        $h['lire_liste_sharepoint'] = function (array $args) use ($sp) {
            $this->sseEmit(['phase' => 'sharepoint_read']);
            try {
                $element = self::str($args['element'] ?? '');
                if ($element !== '') {
                    return $sp->readListItem($element);
                }
                return $sp->readList(
                    self::str($args['liste'] ?? ''),
                    self::str($args['filtre'] ?? ''),
                    self::int($args['max_resultats'] ?? 50, 50)
                );
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
        };

        if (!$sp->canWrite()) {
            return $h;
        }

        // Dépôt de la carte : l'aperçu est calculé ICI (le service est en
        // main), il voyage avec l'action (ChatController, comme les tâches
        // programmées et les connecteurs MCP).
        $deposit = static function (string $tool, array $args, array $ctx) use ($queue): array {
            return $queue($tool, $args, ['preview' => UserSharePointService::actionPreview($tool, $args, $ctx)]);
        };

        $h[UserSharePointService::TOOL_CREATE_FILE] = function (array $args) use ($sp, $deposit) {
            try {
                $folder  = $sp->inspectFolder(self::str($args['dossier'] ?? ''));
                $content = (string)($args['contenu'] ?? '');
                $file    = UserSharePointService::buildFile(self::str($args['nom'] ?? ''), $content);
                if ($sp->fileExists($folder['drive'], $folder['id'], $file->name)) {
                    return ['error' => 'Un fichier « ' . $file->name . ' » existe déjà dans « ' . $folder['nom'] . ' ». '
                        . 'Pour le changer, utilise modifier_fichier_sharepoint ; sinon choisis un autre nom.'];
                }
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_CREATE_FILE, [
                'dossier' => $folder['ref'],
                'nom'     => $file->name,
                'contenu' => $content,
            ], [
                'nom'     => $file->name,
                'dossier' => $folder['nom'],
                'lien'    => $folder['lien'],
                'format'  => FileFormats::get(FileFormats::extensionOf($file->name))['label'],
            ]);
        };

        $h[UserSharePointService::TOOL_UPDATE_FILE] = function (array $args) use ($sp, $deposit) {
            try {
                $item = $sp->inspectItem(self::str($args['fichier'] ?? ''), 'file');
                $mode = UserSharePointService::normalizeMode(self::str($args['mode'] ?? ''));
                $content = (string)($args['contenu'] ?? '');
                $search  = (string)($args['rechercher'] ?? '');
                $occurrences = 0;
                if ($mode === UserSharePointService::MODE_ALL) {
                    if (!UserSharePointService::isTextFile($item['nom'])) {
                        // Le document se refait depuis le texte : vérifié avant la carte.
                        UserSharePointService::buildFile($item['nom'], $content);
                    } elseif (trim($content) === '') {
                        return ['error' => 'Contenu vide : un fichier ne se vide pas ainsi (supprime-le si c\'est le but).'];
                    }
                } else {
                    if (!UserSharePointService::isTextFile($item['nom'])) {
                        return ['error' => '« ' . $item['nom'] . ' » n\'est pas un fichier texte : il ne se retouche pas '
                            . 'par morceaux. Propose mode=remplacer_tout (le document est refait entièrement, sa mise '
                            . 'en forme actuelle est perdue) seulement si l\'utilisateur le veut.'];
                    }
                    if ($mode === UserSharePointService::MODE_REPLACE) {
                        $occurrences = $sp->countInFile(self::str($args['fichier'] ?? ''), $search);
                        if ($occurrences === 0) {
                            return ['error' => 'Passage introuvable dans « ' . $item['nom'] . ' » : relis le fichier '
                                . '(lire_fichier_sharepoint) et recopie le passage exactement.'];
                        }
                    } elseif (trim($content) === '') {
                        return ['error' => 'Rien à ajouter (contenu vide).'];
                    }
                }
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_UPDATE_FILE, [
                'fichier'    => $item['ref'],
                'mode'       => $mode,
                'contenu'    => $content,
                'rechercher' => $search,
                '_etag'      => $item['etag'],
            ], [
                'nom'         => $item['nom'],
                'lien'        => $item['lien'],
                'occurrences' => $occurrences,
            ]);
        };

        $h[UserSharePointService::TOOL_CREATE_FOLDER] = function (array $args) use ($sp, $deposit) {
            try {
                $parent = $sp->inspectFolder(self::str($args['dossier'] ?? ''));
                $name   = UserSharePointService::validName(self::str($args['nom'] ?? ''));
                if ($sp->fileExists($parent['drive'], $parent['id'], $name)) {
                    return ['error' => 'Un élément « ' . $name . ' » existe déjà dans « ' . $parent['nom'] . ' ».'];
                }
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_CREATE_FOLDER,
                ['dossier' => $parent['ref'], 'nom' => $name],
                ['nom' => $name, 'dossier' => $parent['nom'], 'lien' => $parent['lien']]);
        };

        $h[UserSharePointService::TOOL_MOVE] = function (array $args) use ($sp, $deposit) {
            try {
                $item = $this->inspectMovable($sp, self::str($args['element'] ?? ''));
                $newName = self::str($args['nouveau_nom'] ?? '');
                if ($newName !== '') {
                    $newName = UserSharePointService::validName($newName);
                }
                $dest = null;
                if (self::str($args['destination'] ?? '') !== '') {
                    $dest = $sp->inspectFolder(self::str($args['destination']));
                    if ($dest['drive'] !== $item['drive']) {
                        return ['error' => UserSharePointService::MSG_CROSS_DRIVE];
                    }
                    if ($dest['id'] === $item['id']) {
                        return ['error' => 'Un dossier ne se déplace pas dans lui-même.'];
                    }
                }
                if ($newName === '' && $dest === null) {
                    return ['error' => 'Donne un nouveau nom (nouveau_nom) et/ou un dossier de destination (destination).'];
                }
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_MOVE, [
                'element'     => $item['ref'],
                'nouveau_nom' => $newName,
                'destination' => $dest['ref'] ?? '',
                '_etag'       => $item['etag'],
            ], [
                'nom'         => $item['nom'],
                'lien'        => $item['lien'],
                'destination' => $dest['nom'] ?? '',
            ]);
        };

        $h[UserSharePointService::TOOL_COPY] = function (array $args) use ($sp, $deposit) {
            try {
                $item = $this->inspectMovable($sp, self::str($args['element'] ?? ''));
                $dest = $sp->inspectFolder(self::str($args['destination'] ?? ''));
                $newName = self::str($args['nouveau_nom'] ?? '');
                if ($newName !== '') {
                    $newName = UserSharePointService::validName($newName);
                }
                if ($sp->fileExists($dest['drive'], $dest['id'], $newName !== '' ? $newName : $item['nom'])) {
                    return ['error' => 'Un élément « ' . ($newName !== '' ? $newName : $item['nom']) . ' » existe déjà dans « '
                        . $dest['nom'] . ' » : donne un autre nom à la copie (nouveau_nom).'];
                }
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_COPY, [
                'element'     => $item['ref'],
                'destination' => $dest['ref'],
                'nouveau_nom' => $newName,
            ], [
                'nom'         => $item['nom'],
                'lien'        => $item['lien'],
                'destination' => $dest['nom'],
            ]);
        };

        $h[UserSharePointService::TOOL_DELETE] = function (array $args) use ($sp, $deposit) {
            try {
                $item = $this->inspectMovable($sp, self::str($args['element'] ?? ''));
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_DELETE, [
                'element' => $item['ref'],
                '_etag'   => $item['etag'],
            ], [
                'nom'         => $item['emplacement'] !== '' ? $item['emplacement'] : $item['nom'],
                'lien'        => $item['lien'],
                'est_dossier' => $item['dossier'],
                'enfants'     => $item['enfants'],
            ]);
        };

        $h[UserSharePointService::TOOL_CREATE_ITEM] = function (array $args) use ($sp, $deposit) {
            try {
                $list   = $sp->inspectList(self::str($args['liste'] ?? ''));
                $champs = UserSharePointService::parseFields($args['champs'] ?? []);
                [, $errors] = UserSharePointService::prepareFields($list['colonnes'], $champs, true, $sp->timeZoneName());
                if ($errors !== []) {
                    return ['error' => implode(' ', $errors)];
                }
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_CREATE_ITEM, [
                'liste'  => $list['ref'],
                'champs' => $champs,
                'fuseau' => $this->turn->timeZone,
            ], [
                'liste'  => $list['nom'],
                'nom'    => $list['nom'],
                'lien'   => $list['lien'],
                'champs' => self::displayFields($list['colonnes'], $champs),
            ]);
        };

        $h[UserSharePointService::TOOL_UPDATE_ITEM] = function (array $args) use ($sp, $deposit) {
            try {
                $cur    = $sp->inspectListItem(self::str($args['element'] ?? ''));
                $champs = UserSharePointService::parseFields($args['champs'] ?? []);
                [, $errors] = UserSharePointService::prepareFields($cur['liste']['colonnes'], $champs, false, $sp->timeZoneName());
                if ($errors !== []) {
                    return ['error' => implode(' ', $errors)];
                }
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_UPDATE_ITEM, [
                'element' => $cur['ref'],
                'champs'  => $champs,
                'fuseau'  => $this->turn->timeZone,
                '_etag'   => $cur['etag'],
            ], [
                'nom'    => $cur['titre'],
                'liste'  => $cur['liste']['nom'],
                'lien'   => $cur['lien'],
                'champs' => self::displayFields($cur['liste']['colonnes'], $champs),
            ]);
        };

        $h[UserSharePointService::TOOL_DELETE_ITEM] = function (array $args) use ($sp, $deposit) {
            try {
                $cur = $sp->inspectListItem(self::str($args['element'] ?? ''));
            } catch (\RuntimeException $e) {
                return ['error' => $e->getMessage()];
            }
            return $deposit(UserSharePointService::TOOL_DELETE_ITEM, [
                'element' => $cur['ref'],
                '_etag'   => $cur['etag'],
            ], [
                'nom'    => $cur['titre'],
                'liste'  => $cur['liste']['nom'],
                'lien'   => $cur['lien'],
                'champs' => array_slice($cur['champs'], 0, 8, true),
            ]);
        };

        return $h;
    }

    /**
     * Fichier ou dossier qu'on peut déplacer, copier ou supprimer : jamais la
     * RACINE d'une bibliothèque (ce serait la bibliothèque entière).
     */
    private function inspectMovable(UserSharePointService $sp, string $ref): array
    {
        $item = $sp->inspectItem($ref, 'any');
        if ($item['racine']) {
            throw new \RuntimeException('C\'est une bibliothèque de documents entière : MIA ne la déplace, ne la copie '
                . 'ni ne la supprime. Désigne un fichier ou un dossier à l\'intérieur.');
        }
        return $item;
    }

    /** Champs donnés, sous le NOM AFFICHÉ de leur colonne (carte). Pure. */
    public static function displayFields(array $columns, array $champs): array
    {
        $out = [];
        foreach ($champs as $key => $value) {
            $label = (string)$key;
            foreach ($columns as $c) {
                if ($c['name'] === (string)$key || UserSharePointService::sameName($c['displayName'], (string)$key)) {
                    $label = $c['displayName'];
                    break;
                }
            }
            $out[$label] = is_scalar($value) || $value === null ? $value : json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? trim((string)$v) : '';
    }

    private static function int(mixed $v, int $default): int
    {
        return is_numeric($v) ? (int)$v : $default;
    }

    /** Définitions function-calling (selon le droit d'écriture accordé). Pure. */
    public static function definitionsFor(bool $canWrite): array
    {
        $ref = "Référence rendue par un autre outil SharePoint (site~…, bib~…, doc~…, liste~…, element~…), "
            . "adresse SharePoint collée par l'utilisateur, ou nom exact.";
        $defs = [
            [
                'name'        => 'lister_sites_sharepoint',
                'description' => "Liste des sites SharePoint de l'utilisateur : ceux qu'il suit (sans recherche), ou ceux "
                    . "dont le nom correspond. Point de départ pour parcourir un site.",
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'recherche'     => ['type' => 'string', 'description' => "Mots du nom du site (optionnel)."],
                        'max_resultats' => ['type' => 'integer', 'description' => "1 à 50. Défaut : 20."],
                    ],
                ],
            ],
            [
                'name'        => 'rechercher_sharepoint',
                'description' => "Recherche dans SharePoint ce que l'utilisateur peut ouvrir : fichiers et dossiers (par "
                    . "nom ET contenu), éléments de listes, ou listes. Renvoie pour chaque résultat sa référence (`ref`, "
                    . "à recopier telle quelle), son nom, son emplacement, sa date et un extrait.",
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'requete'       => ['type' => 'string', 'description' => "Mots-clés (syntaxe KQL acceptée : filetype:docx, author:…)."],
                        'type'          => ['type' => 'string', 'enum' => ['fichiers', 'elements', 'listes'], 'description' => "Défaut : fichiers."],
                        'site'          => ['type' => 'string', 'description' => "Restreindre à un site (référence site~…, adresse ou nom). Optionnel."],
                        'max_resultats' => ['type' => 'integer', 'description' => "1 à 25. Défaut : 10."],
                    ],
                    'required'   => ['requete'],
                ],
            ],
            [
                'name'        => 'parcourir_sharepoint',
                'description' => "Contenu d'un emplacement SharePoint : un SITE (ses bibliothèques de documents et ses "
                    . "listes), une BIBLIOTHÈQUE ou un DOSSIER (fichiers et sous-dossiers), une LISTE (ses éléments).",
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'emplacement'   => ['type' => 'string', 'description' => $ref],
                        'filtre'        => ['type' => 'string', 'description' => "Mots que le nom doit contenir (optionnel)."],
                        'max_resultats' => ['type' => 'integer', 'description' => "1 à 200. Défaut : 50."],
                    ],
                    'required'   => ['emplacement'],
                ],
            ],
            [
                'name'        => 'lire_fichier_sharepoint',
                'description' => "Lit le texte d'un fichier SharePoint (Word, Excel, PowerPoint, PDF, texte, CSV…). Un "
                    . "long fichier se lit par parties (`partie`).",
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'fichier' => ['type' => 'string', 'description' => $ref],
                        'partie'  => ['type' => 'integer', 'description' => "Partie à lire (1 par défaut ; la réponse dit combien il y en a)."],
                    ],
                    'required'   => ['fichier'],
                ],
            ],
            [
                'name'        => 'lire_liste_sharepoint',
                'description' => "Lit une liste SharePoint : ses colonnes (nom, type, modifiable) et ses éléments avec leurs "
                    . "valeurs ; ou un seul élément (paramètre element).",
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'liste'         => ['type' => 'string', 'description' => "Liste : " . $ref],
                        'element'       => ['type' => 'string', 'description' => "Un élément précis (référence element~…). Optionnel."],
                        'filtre'        => ['type' => 'string', 'description' => "Mots que l'élément doit contenir (optionnel)."],
                        'max_resultats' => ['type' => 'integer', 'description' => "1 à 200. Défaut : 50."],
                    ],
                ],
            ],
        ];
        if (!$canWrite) {
            return $defs;
        }
        $approval = " Soumis à l'approbation explicite de l'utilisateur (carte de confirmation) : rien n'est fait avant.";
        $defs[] = [
            'name'        => UserSharePointService::TOOL_CREATE_FILE,
            'description' => "Crée un fichier dans une bibliothèque ou un dossier SharePoint, à partir de ton texte : "
                . "Word (.docx) ou PDF depuis du Markdown, Excel (.xlsx) ou CSV depuis un tableau, PowerPoint (.pptx) "
                . "depuis le Markdown d'une présentation, Markdown, texte… Ne remplace jamais un fichier existant." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'dossier' => ['type' => 'string', 'description' => "Dossier ou bibliothèque de destination (un site = sa bibliothèque par défaut). " . $ref],
                    'nom'     => ['type' => 'string', 'description' => "Nom du fichier AVEC son extension (ex. « Compte rendu 2026-12-17.docx »)."],
                    'contenu' => ['type' => 'string', 'description' => "Contenu complet (Markdown pour un document, tableau CSV ou Markdown pour un classeur)."],
                ],
                'required'   => ['dossier', 'nom', 'contenu'],
            ],
        ];
        $defs[] = [
            'name'        => UserSharePointService::TOOL_UPDATE_FILE,
            'description' => "Modifie le contenu d'un fichier SharePoint existant. Fichier texte (txt, md, csv, json…) : "
                . "ajouter à la fin, remplacer un passage exact, ou tout remplacer. Document Word, Excel, PowerPoint, PDF : "
                . "seulement remplacer_tout (refait depuis ton texte, sa mise en forme actuelle est perdue — à dire)." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'fichier'    => ['type' => 'string', 'description' => $ref],
                    'mode'       => ['type' => 'string', 'enum' => UserSharePointService::MODES, 'description' => "Type de modification."],
                    'contenu'    => ['type' => 'string', 'description' => "Texte à ajouter, texte de remplacement, ou nouveau contenu complet."],
                    'rechercher' => ['type' => 'string', 'description' => "remplacer_texte : passage EXACT à remplacer (toutes ses occurrences)."],
                ],
                'required'   => ['fichier', 'mode', 'contenu'],
            ],
        ];
        $defs[] = [
            'name'        => UserSharePointService::TOOL_CREATE_FOLDER,
            'description' => "Crée un dossier dans une bibliothèque ou un dossier SharePoint." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'dossier' => ['type' => 'string', 'description' => "Dossier parent ou bibliothèque. " . $ref],
                    'nom'     => ['type' => 'string', 'description' => "Nom du nouveau dossier."],
                ],
                'required'   => ['dossier', 'nom'],
            ],
        ];
        $defs[] = [
            'name'        => UserSharePointService::TOOL_MOVE,
            'description' => "Renomme et/ou déplace un fichier ou un dossier SharePoint dans la MÊME bibliothèque (vers une "
                . "autre bibliothèque : copier puis supprimer)." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'element'     => ['type' => 'string', 'description' => "Fichier ou dossier. " . $ref],
                    'nouveau_nom' => ['type' => 'string', 'description' => "Nouveau nom (extension comprise pour un fichier). Optionnel."],
                    'destination' => ['type' => 'string', 'description' => "Dossier de destination (même bibliothèque). Optionnel."],
                ],
                'required'   => ['element'],
            ],
        ];
        $defs[] = [
            'name'        => UserSharePointService::TOOL_COPY,
            'description' => "Copie un fichier ou un dossier SharePoint vers un dossier (même bibliothèque, autre "
                . "bibliothèque ou autre site). Les autorisations et métadonnées ne suivent pas." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'element'     => ['type' => 'string', 'description' => "Fichier ou dossier à copier. " . $ref],
                    'destination' => ['type' => 'string', 'description' => "Dossier ou bibliothèque de destination. " . $ref],
                    'nouveau_nom' => ['type' => 'string', 'description' => "Nom de la copie. Optionnel."],
                ],
                'required'   => ['element', 'destination'],
            ],
        ];
        $defs[] = [
            'name'        => UserSharePointService::TOOL_DELETE,
            'description' => "Supprime un fichier ou un dossier SharePoint (et tout son contenu) : il va dans la corbeille "
                . "du site, d'où il peut être restauré. Uniquement sur demande explicite de l'utilisateur." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'element' => ['type' => 'string', 'description' => $ref],
                ],
                'required'   => ['element'],
            ],
        ];
        $champs = "Objet JSON écrit en TEXTE : {\"Colonne\": \"valeur\", …} — nom affiché ou nom interne des colonnes "
            . "modifiables (lire_liste_sharepoint les donne). Dates AAAA-MM-JJ ou AAAA-MM-JJ HH:MM, oui/non, nombres.";
        $defs[] = [
            'name'        => UserSharePointService::TOOL_CREATE_ITEM,
            'description' => "Ajoute un élément à une liste SharePoint." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'liste'  => ['type' => 'string', 'description' => $ref],
                    'champs' => ['type' => 'string', 'description' => $champs],
                ],
                'required'   => ['liste', 'champs'],
            ],
        ];
        $defs[] = [
            'name'        => UserSharePointService::TOOL_UPDATE_ITEM,
            'description' => "Modifie des colonnes d'un élément de liste SharePoint (seules celles données changent ; "
                . "une valeur vide efface)." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'element' => ['type' => 'string', 'description' => "Élément (référence element~… ou adresse)."],
                    'champs'  => ['type' => 'string', 'description' => $champs],
                ],
                'required'   => ['element', 'champs'],
            ],
        ];
        $defs[] = [
            'name'        => UserSharePointService::TOOL_DELETE_ITEM,
            'description' => "Supprime un élément d'une liste SharePoint. Uniquement sur demande explicite de "
                . "l'utilisateur." . $approval,
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'element' => ['type' => 'string', 'description' => "Élément (référence element~… ou adresse)."],
                ],
                'required'   => ['element'],
            ],
        ];
        return $defs;
    }

    /** Consigne ajoutée au system prompt quand les outils SharePoint sont disponibles. Pure. */
    public static function guidanceFor(bool $canWrite): string
    {
        $txt = "\n\nTu disposes d'outils SharePoint (sites, bibliothèques de documents, dossiers, fichiers, listes) qui "
            . "voient ce que l'utilisateur voit déjà dans SharePoint, avec ses droits. Pour trouver un document : "
            . "`rechercher_sharepoint` (mots du nom ou du contenu, `site` pour cibler), sinon parcours le site "
            . "(`lister_sites_sharepoint` puis `parcourir_sharepoint`). Lis avant de résumer ou de modifier "
            . "(`lire_fichier_sharepoint`, `lire_liste_sharepoint`). Chaque élément a une référence (`ref`, "
            . "« doc~… », « element~… »…) : recopie-la telle quelle d'un outil à l'autre ; une adresse SharePoint "
            . "collée par l'utilisateur s'emploie aussi. Si plusieurs éléments correspondent, nomme-les et demande "
            . "lequel plutôt que de choisir. Cite le lien (`lien`) des documents que tu rapportes. Si un outil renvoie "
            . "`error`, dis-le tel quel, sans inventer.";
        if ($canWrite) {
            $txt .= " Tu peux aussi créer, modifier, renommer, déplacer, copier et supprimer des fichiers et dossiers, "
                . "et ajouter, modifier ou supprimer des éléments de liste — uniquement sur demande claire de "
                . "l'utilisateur. IMPORTANT : chaque écriture est soumise à son approbation — l'outil renvoie "
                . "`en_attente_approbation` et une carte s'affiche sous ta réponse. N'affirme JAMAIS que c'est fait : "
                . "annonce ce qui attend son approbation. Une suppression ne se propose QUE si l'utilisateur la "
                . "demande explicitement ; jamais pour « faire de la place » ou « ranger » de ta propre initiative. "
                . "Avant de remplacer tout un document Word, Excel ou PowerPoint, préviens que sa mise en forme "
                . "actuelle sera perdue.";
        } else {
            $txt .= " Tu ne peux PAS écrire dans SharePoint : la connexion actuelle est en lecture seule. Si "
                . "l'utilisateur le demande, invite-le à reconnecter SharePoint dans Réglages → Comptes connectés.";
        }
        return $txt;
    }
}
