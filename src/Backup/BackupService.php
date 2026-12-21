<?php

declare(strict_types=1);

/**
 * Sauvegarde / restauration complète de la configuration MIA.
 *
 * Périmètre : utilisateurs (comptes, rôles, quotas, connexions),
 * groupes et leurs droits, assistants (avec documents de référence et
 * liaisons), bases de connaissances (documents, extraits, partages, config de
 * sync), outils, clés API et paramètres de l'application — PLUS les fichiers
 * associés (documents, avatars, logos).
 *
 * PRINCIPE « toujours à jour » : les tables exportées ne sont PAS listées une
 * à une — on exporte TOUTES les tables du schéma SAUF une liste d'exclusion
 * explicite (données conversationnelles, historiques de consommation, files
 * éphémères). Une table ajoutée par une future migration est donc incluse
 * d'office, sans toucher à ce module. Le test de contrat
 * (BackupContractTest) casse si une exclusion référence une table disparue.
 *
 * Ce qui n'est PAS sauvegardé, à dessein :
 * - conversations, messages et partages de créations (données d'usage, pas de
 *   configuration — et volumineuses) ;
 * - journaux de consommation et résultats de tests (historique) ;
 * - files de jobs et actions en attente (éphémères) ;
 * - les vecteurs Qdrant : reconstructibles depuis les extraits MySQL — la
 *   restauration enfile automatiquement une réindexation par base.
 *
 * Les secrets (clés API, jetons OAuth) sont exportés tels quels, CHIFFRÉS
 * avec l'ENCRYPTION_KEY de l'instance : une restauration sur une instance
 * dont la clé diffère les rend illisibles (à re-saisir).
 *
 * Format : archive ZIP — manifest.json + tables/<table>.jsonl (une ligne JSON
 * par enregistrement) + files/<dossier relatif>/… pour les fichiers.
 *
 * L'ARCHIVE N'EST JAMAIS CRUE SUR PAROLE à la restauration (elle peut venir
 * d'ailleurs, ou avoir été retouchée) :
 * - seules les colonnes qui existent dans le schéma sont insérées — un nom de
 *   colonne n'entre jamais tel quel dans une requête, et une colonne
 *   supprimée ou renommée depuis la sauvegarde est ignorée au lieu de faire
 *   échouer toute la restauration ;
 * - un fichier n'est écrit que sous un dossier déclaré, sans `..`, et dans les
 *   dossiers servis par le web (avatars, logos) seulement s'il est une image :
 *   un script glissé dans l'archive y serait exécuté par le serveur web ;
 * - les comptes de l'archive sont comparés à ceux qui ont des données
 *   personnelles en place (conversations, mémoire, tâches, workflows…), liées
 *   par leur NUMÉRO : si le compte n°3 est une autre personne dans l'archive,
 *   la restauration est refusée — elle donnerait les conversations de l'un à
 *   l'autre.
 *
 * TOUT OU RIEN, base ET fichiers : les fichiers sont d'abord écrits à côté
 * (`.mia-restore-new`), la base est remplacée dans une transaction, puis les
 * dossiers sont échangés par renommage AVANT la validation de la transaction ;
 * un échec remet les fichiers d'avant en place et annule la transaction.
 */
class BackupService
{
    /** Version du format d'archive (incrémenter si la structure change). */
    public const FORMAT = 1;

    /**
     * Tables JAMAIS exportées. Tout le reste du schéma l'est —
     * y compris les tables futures.
     */
    public const EXCLUDED_TABLES = [
        'schema_migrations',            // l'instance cible gère ses propres migrations
        'async_jobs',                   // file de jobs éphémère
        'job_events',                   // flux rejouable des jobs
        'drive_pending_actions',        // approbations en attente (TTL 30 min)
        'conversations',                // données conversationnelles, pas de la config
        'messages',
        'creation_shares',
        'conversation_context_summaries', // résumés du début des longues conversations : du contenu, pas de la config
        // Liées à une conversation (bases cochées, objets des connecteurs
        // touchés : noms de fichiers, objets d'emails) : sans les conversations,
        // restaurées sur celles d'une autre instance, elles feraient entrer les
        // fichiers et les emails d'une personne dans la conversation d'une autre.
        'conversation_connector_refs',
        'conversation_knowledge_bases',
        // Tables de travail d'une conversation (collectes d'emails, de fichiers,
        // de lignes de classeurs) : du contenu, effacé avec la conversation.
        'work_tables',
        'work_table_rows',
        'usage_logs',                   // historique de consommation
        'tool_usage_logs',
        'tool_usage_backfill_markers',
        'tool_test_runs',               // historique des tests d'outils
        'tool_test_items',
        'agent_turn_stats',             // télémétrie de l'agent : mesures de l'instance d'origine
        // Tâches programmées : des demandes PERSONNELLES (consignes, sources),
        // proches des conversations qu'elles alimentent — et une restauration
        // ne doit jamais relancer des exécutions automatiques ailleurs.
        'scheduled_tasks',
        'scheduled_task_runs',          // historique des exécutions
        // Appareils inscrits aux notifications : liés aux clés de CETTE
        // instance (non exportées non plus) — inutilisables ailleurs.
        'push_subscriptions',
        // Workflows : PERSONNELS comme les tâches programmées (un workflow
        // programmé restauré ailleurs repartirait tout seul), et leurs
        // exécutions sont du contenu, comme les conversations qu'elles écrivent.
        'workflows',
        'workflow_runs',
        'workflow_run_steps',
        'workflow_artifacts',
        'workflow_versions',
        'workflow_improvements',
        // Gestes comptés par la mémoire (MemorySignals) : personnels, sans
        // texte, et liés aux conversations de l'instance d'origine.
        'memory_signal_events',
        // Boîtes mail suivies en push : abonnements ouverts chez Google et
        // Microsoft pour l'adresse de CETTE instance, recréés d'eux-mêmes.
        'mail_push_subscriptions',
        // Nouveautés majeures vues par chaque personne : un état d'écran, pas
        // de la configuration — restauré ailleurs, il ferait taire la fenêtre
        // « Quoi de neuf » chez des personnes qui ne l'ont jamais vue là.
        'user_feature_news',
        // Mémoire de MIA : ce que MIA sait de chaque personne est STRICTEMENT
        // personnel, comme ses conversations — un administrateur qui télécharge
        // la sauvegarde ne doit pas pouvoir le lire. Une restauration ne touche
        // pas aux souvenirs en place (une ancienne archive qui les contient
        // n'est pas relue pour cette table).
        'user_memories',
        // Questions de MIA : le journal des questions posées à chaque
        // personne et de ses réponses — personnel, comme la mémoire.
        'user_memory_questions',
        // Apprentissage de la mémoire : repères de lecture des conversations
        // (qui ne sont pas exportées) — sans objet ailleurs.
        'conversation_memory_scans',
        // Claude dans Office : jetons personnels, des identifiants de chacun
        // (empreintes seulement) — régénérés en un clic, jamais transportés.
        'office_addin_tokens',
    ];

    /**
     * Comptes retirés par une restauration alors qu'ils avaient des données
     * personnelles en place (numéro → adresse, identifiants) : ces données
     * restent, rattachées à un numéro sans compte. Une restauration qui
     * ramène le même numéro vérifie que c'est la même personne (cf.
     * identityCheck). Propre à l'instance : jamais exporté, gardé en place.
     */
    public const SETTING_DETACHED = 'backup_detached_accounts';

    /** Clés de settings éphémères, retirées de l'export. */
    public const EXCLUDED_SETTINGS_KEYS = [
        'job_worker_heartbeat_at',
        'job_maintenance_at',
        'app_code_version',
        // Dépense du mois mémorisée par le budget IA : propre à l'instance
        // d'origine (son grand livre n'est pas exporté), recalculée d'elle-même.
        'ai_budget_memo_json',
        // Paire VAPID des notifications : propre à l'instance. Restaurée
        // ailleurs, elle y enverrait au nom de l'instance d'origine ; l'instance
        // cible crée la sienne au premier besoin.
        'push_vapid_public',
        'push_vapid_private_enc',
        // Dernier entretien quotidien de la mémoire (MemoryLearner::maintain).
        'memory_maintained_at',
        // Dernière synchronisation des notifications des boîtes mail (MailPush).
        'mail_push_sync_at',
        // Adresse secrète de l'abonnement push Gmail : celle de CETTE instance,
        // que Google Cloud appelle — l'instance cible crée la sienne.
        'gmail_push_token_enc',
        // Dates d'arrêt relevées chez l'éditeur et état du relevé
        // (LlmShutdownWatch) : propres au compte de l'instance, relevées de
        // nouveau dans la journée — l'instance cible garde les siennes.
        'llm_api_shutdowns',
        'llm_api_shutdowns_check',
        // Comptes détachés par une restauration (cf. SETTING_DETACHED).
        self::SETTING_DETACHED,
        // Refus d'un fournisseur constatés par CETTE instance (crédit épuisé,
        // clé refusée — ProviderIncident) : restaurés, de vieilles alertes
        // reviendraient sur les points à régler et le bouton du micro.
        'llm_provider_incidents',
        // Dernier essai des serveurs MCP de Google (GoogleMcp) : celui de
        // l'instance qui restaure, avec SES connexions.
        'google_mcp_last_probe',
    ];

    /**
     * Réglages dont la valeur ne doit jamais RECULER à la restauration : on
     * garde la plus avancée des deux (celle en place ou celle de l'archive).
     * La révision du manifeste de Claude dans Office (OfficeAddin) : le Centre
     * d'administration Microsoft 365 ignore un dépôt à une version déjà vue —
     * revenue en arrière, la mise à jour suivante du manifeste passerait
     * inaperçue ; à l'inverse, sur une instance neuve qui reprend l'identifiant
     * du manifeste, la révision de l'archive doit suivre.
     */
    public const MONOTONIC_SETTINGS_KEYS = [
        'office_addin_manifest_version',
    ];

    /**
     * Dossiers de fichiers embarqués dans l'archive (relatifs à ROOT).
     * Les médias générés (images/vidéos des conversations) sont exclus,
     * comme les conversations elles-mêmes.
     */
    public const FILE_DIRS = [
        'storage/profile_documents',
        'storage/knowledge_bases',
        'public/assets/img/profils',
        'public/assets/img/branding',
        // Modèles PowerPoint et Word de l'entreprise (Organisation → Entreprise).
        'storage/branding',
    ];

    /**
     * Dossiers SERVIS PAR LE WEB : à la restauration, seules ces extensions y
     * sont écrites (celles que l'application y dépose elle-même). Apache sert
     * un fichier existant sans passer par l'application : un `.php` glissé
     * dans une archive y serait exécuté.
     */
    public const PUBLIC_FILE_TYPES = [
        'public/assets/img/profils'  => ['png', 'jpg', 'jpeg', 'gif', 'webp'],
        'public/assets/img/branding' => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'],
    ];

    /** Fichier vide versionné par git dans les dossiers publics : toujours admis. */
    private const KEEP_FILE = '.gitkeep';

    /** Dossier de travail d'une restauration : les fichiers de l'archive. */
    public const STAGING_NEW = '.mia-restore-new';

    /** Dossier de travail d'une restauration : les fichiers d'avant. */
    public const STAGING_OLD = '.mia-restore-old';

    /** Posé dans STAGING_OLD une fois la base validée : il peut partir. */
    private const COMMITTED_MARK = '.mia-restore-committed';

    /** Préfixe des dossiers de travail : jamais exportés, jamais restaurés. */
    private const STAGING_PREFIX = '.mia-restore-';

    /** Verrou MySQL : une seule restauration à la fois. */
    private const LOCK = 'mia_backup_restore';

    /** Marge gardée libre sur le disque pendant la restauration. */
    private const DISK_MARGIN = 50 * 1024 * 1024;

    /** Racine des dossiers de fichiers (tests : un dossier temporaire). */
    private static ?string $root = null;

    public static function overrideRoot(?string $root): void
    {
        self::$root = $root === null ? null : rtrim($root, '/');
    }

    public static function root(): string
    {
        return self::$root ?? ROOT;
    }

    /** Tables réellement exportées : tout le schéma moins les exclusions. */
    public static function coveredTables(): array
    {
        $db     = Database::getInstance();
        $tables = $db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        return array_values(array_filter(
            array_map('strval', $tables),
            static fn(string $t): bool => !in_array($t, self::EXCLUDED_TABLES, true)
        ));
    }

    /**
     * Une ligne de table en JSON. Jamais `false` : un texte qui n'est pas de
     * l'UTF-8 valide est réparé (caractère de remplacement) et signalé par
     * $repaired, au lieu de devenir une ligne vide perdue à la restauration.
     */
    public static function encodeRow(array $row, ?bool &$repaired = null): string
    {
        $repaired = false;
        try {
            return json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $repaired = true;
            return json_encode(
                $row,
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            );
        }
    }

    /**
     * La plus avancée de deux révisions `{"rev": n, …}` (JSON) : celle en
     * place si elle dépasse celle de l'archive, sinon celle de l'archive.
     * Une valeur illisible compte pour zéro ; deux absentes donnent null.
     */
    public static function laterRevision(?string $current, ?string $restored): ?string
    {
        $rev = static function (?string $value): int {
            $data = json_decode((string)$value, true);
            return is_array($data) ? (int)($data['rev'] ?? 0) : 0;
        };
        if ($restored === null || $restored === '') {
            return ($current === null || $current === '') ? null : $current;
        }
        return ($current !== null && $current !== '' && $rev($current) > $rev($restored)) ? $current : $restored;
    }

    /**
     * Construit l'archive et renvoie son chemin. Sans $dest : un fichier
     * temporaire, à supprimer par l'appelant après envoi. Lève en cas d'échec.
     */
    public static function export(?string $dest = null): string
    {
        $db      = Database::getInstance();
        $zipPath = $dest ?? (tempnam(sys_get_temp_dir(), 'mia_backup_') ?: '');
        if ($zipPath === '') {
            throw new \RuntimeException(t('Impossible de créer le fichier temporaire.'));
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException(t("Impossible de créer l'archive ZIP."));
        }

        $tmpFiles = [];
        // Lecture sur une connexion à part, au fil de l'eau (une grosse table
        // n'est jamais en mémoire d'un bloc), dans UN instantané : toutes les
        // tables telles qu'elles étaient au même instant, même si l'instance
        // écrit pendant l'export.
        $reader = null;
        try {
            $reader = Database::streamingConnection();
            $reader->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $tables   = self::coveredTables();
            $counts   = [];
            $repaired = [];

            foreach ($tables as $table) {
                // Un .jsonl temporaire par table, écrit ligne à ligne.
                $tmp = tempnam(sys_get_temp_dir(), 'mia_tbl_') ?: '';
                if ($tmp === '') {
                    throw new \RuntimeException(t('Fichier temporaire indisponible.'));
                }
                $tmpFiles[] = $tmp;
                $fh = fopen($tmp, 'wb');
                if ($fh === false) {
                    throw new \RuntimeException(t('Écriture temporaire impossible.'));
                }

                $n    = 0;
                $stmt = $reader->query('SELECT * FROM `' . $table . '`');
                while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                    if ($table === 'settings'
                        && in_array((string)($row['key'] ?? ''), self::EXCLUDED_SETTINGS_KEYS, true)) {
                        continue;
                    }
                    $line = self::encodeRow($row, $fixed);
                    if ($fixed) {
                        $repaired[$table] = ($repaired[$table] ?? 0) + 1;
                    }
                    if (fwrite($fh, $line . "\n") === false) {
                        throw new \RuntimeException(t('Écriture temporaire impossible.'));
                    }
                    $n++;
                }
                $stmt->closeCursor();
                fclose($fh);
                $counts[$table] = $n;
                $zip->addFile($tmp, 'tables/' . $table . '.jsonl');
            }
            foreach ($repaired as $table => $n) {
                error_log('[Sauvegarde] ' . $n . ' ligne(s) de ' . $table . ' portaient un texte mal encodé, réparé à l\'export.');
            }

            // Fichiers associés (documents, avatars, logos).
            $fileCount = 0;
            $root      = self::root();
            foreach (self::FILE_DIRS as $dir) {
                $abs = $root . '/' . $dir;
                if (!is_dir($abs)) {
                    continue;
                }
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS)
                );
                foreach ($it as $file) {
                    if (!$file->isFile()) {
                        continue;
                    }
                    $sub = ltrim(substr((string)$file->getPathname(), strlen($abs)), '/');
                    if (self::isStagingPath($sub)) {
                        continue; // reste d'une restauration interrompue
                    }
                    $zip->addFile((string)$file->getPathname(), 'files/' . $dir . '/' . $sub);
                    $fileCount++;
                }
            }

            $latestMigration = (string)($db->query(
                'SELECT MAX(filename) FROM schema_migrations'
            )->fetchColumn() ?: '');

            $manifest = [
                'format'           => self::FORMAT,
                'app_version'      => defined('APP_VERSION') ? APP_VERSION : '?',
                'created_at'       => gmdate('c'),
                'latest_migration' => $latestMigration,
                'tables'           => $counts,
                'dirs'             => self::FILE_DIRS,
                'files'            => $fileCount,
            ];
            if ($repaired !== []) {
                $manifest['repaired'] = $repaired;
            }
            $zip->addFromString('manifest.json', (string)json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            if (!$zip->close()) {
                throw new \RuntimeException(t("Finalisation de l'archive impossible."));
            }
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($zipPath);
            throw $e;
        } finally {
            if ($reader !== null) {
                try {
                    $reader->exec('COMMIT');
                } catch (\Throwable) {
                    // connexion de lecture seule : rien à valider
                }
                $reader = null;
            }
            // Les temporaires ne peuvent partir qu'APRÈS close() (ZipArchive
            // les lit à la finalisation).
            foreach ($tmpFiles as $tmp) {
                @unlink($tmp);
            }
        }

        return $zipPath;
    }

    /** Nom de téléchargement proposé pour l'archive. */
    public static function suggestedFileName(): string
    {
        $app = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)Settings::get('app_name', 'MIA')) ?: 'MIA';
        return sprintf('%s-sauvegarde-%s.zip', $app, date('Y-m-d-His'));
    }

    /**
     * Lit le manifest d'une archive sans rien restaurer. Lève si l'archive
     * est illisible ou d'un format inconnu.
     */
    public static function inspect(string $zipPath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException(t('Archive illisible (fichier corrompu ou pas un ZIP).'));
        }
        try {
            $raw = $zip->getFromName('manifest.json');
            if ($raw === false) {
                throw new \RuntimeException(t("Archive sans manifest.json — ce n'est pas une sauvegarde MIA."));
            }
            $manifest = json_decode((string)$raw, true);
            if (!is_array($manifest) || (int)($manifest['format'] ?? 0) < 1) {
                throw new \RuntimeException(t('Manifest illisible.'));
            }
            if ((int)$manifest['format'] > self::FORMAT) {
                throw new \RuntimeException(t("Sauvegarde d'un format plus récent que cette version de l'application — mettez d'abord l'application à jour."));
            }
            return $manifest;
        } finally {
            $zip->close();
        }
    }

    // ------------------------------------------------------------------
    // Règles de la restauration (pures, testées sans base)
    // ------------------------------------------------------------------

    /**
     * Ce fichier de l'archive peut-il être écrit ? null = oui ; sinon le
     * motif : `name` (nom refusé : `..`, chemin absolu, caractère de contrôle,
     * dossier de travail), `dir` (hors des dossiers déclarés), `type`
     * (extension refusée dans un dossier servi par le web).
     *
     * @param string       $rel  chemin relatif à la racine (« storage/… »)
     * @param list<string> $dirs dossiers déclarés par l'archive ET connus ici
     */
    public static function fileRejection(string $rel, array $dirs): ?string
    {
        if ($rel === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $rel) === 1) {
            return 'name';
        }
        foreach (explode('/', $rel) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || str_starts_with($segment, self::STAGING_PREFIX)) {
                return 'name';
            }
        }
        $dir = self::dirOf($rel, $dirs);
        if ($dir === null) {
            return 'dir';
        }
        $types = self::PUBLIC_FILE_TYPES[$dir] ?? null;
        if ($types !== null) {
            $base = basename($rel);
            $ext  = strtolower((string)pathinfo($base, PATHINFO_EXTENSION));
            if ($base !== self::KEEP_FILE && !in_array($ext, $types, true)) {
                return 'type';
            }
        }
        return null;
    }

    /** Dossier déclaré qui contient ce chemin (le plus long), sinon null. */
    private static function dirOf(string $rel, array $dirs): ?string
    {
        $found = null;
        foreach ($dirs as $dir) {
            if (str_starts_with($rel, $dir . '/') && strlen($rel) > strlen($dir) + 1
                && ($found === null || strlen($dir) > strlen($found))) {
                $found = $dir;
            }
        }
        return $found;
    }

    /** Un segment du chemin est-il un dossier de travail de restauration ? */
    private static function isStagingPath(string $sub): bool
    {
        foreach (explode('/', $sub) as $segment) {
            if (str_starts_with($segment, self::STAGING_PREFIX)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ne garde d'une ligne de l'archive que les colonnes qui existent dans la
     * table. Les autres sont notées dans $ignored (colonne supprimée ou
     * renommée depuis la sauvegarde, ou nom forgé). Une valeur qui n'est pas
     * scalaire rend la ligne illisible.
     *
     * @param list<string>         $columns colonnes réelles de la table
     * @param array<string, true>  $ignored
     */
    public static function filterColumns(array $row, array $columns, array &$ignored): array
    {
        $kept = [];
        foreach ($row as $col => $value) {
            $col = (string)$col;
            if (!in_array($col, $columns, true)) {
                $ignored[$col] = true;
                continue;
            }
            if (is_array($value)) {
                throw new \InvalidArgumentException('valeur non scalaire');
            }
            $kept[$col] = is_bool($value) ? (int)$value : $value;
        }
        return $kept;
    }

    /** Deux comptes désignent-ils la même personne ? (adresse, identifiant Google, identité SSO) */
    public static function samePerson(array $a, array $b): bool
    {
        $ea = self::normalizeEmail((string)($a['email'] ?? ''));
        $eb = self::normalizeEmail((string)($b['email'] ?? ''));
        if ($ea !== '' && $ea === $eb) {
            return true;
        }
        $ga = trim((string)($a['google_id'] ?? ''));
        $gb = trim((string)($b['google_id'] ?? ''));
        if ($ga !== '' && $ga === $gb) {
            return true;
        }
        $ia = array_values(array_filter(array_map('strval', (array)($a['identities'] ?? []))));
        $ib = array_values(array_filter(array_map('strval', (array)($b['identities'] ?? []))));
        return array_intersect($ia, $ib) !== [];
    }

    private static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Les données personnelles en place (conversations, mémoire, tâches,
     * workflows, jetons… — tables NON restaurées) sont liées aux comptes par
     * leur numéro, et la restauration remplace les comptes par numéro.
     *
     * - un compte qui a des données ici et dont le numéro désigne une AUTRE
     *   personne dans l'archive → conflit (ses conversations passeraient à
     *   l'autre) ;
     * - des données dont le compte n'existe plus (détaché par une restauration
     *   précédente, cf. $detached) → même vérification avec ce qu'on en a
     *   gardé ; sans rien de gardé, la personne est inconnue → conflit ;
     * - un compte qui a des données ici et que l'archive ne contient pas →
     *   détaché : le compte part, ses données restent, sans personne.
     *
     * @param list<int>                 $owners   numéros qui ont des données personnelles
     * @param array<int, array>         $current  comptes en place (email, google_id, identities)
     * @param array<int, array>         $archive  comptes de l'archive
     * @param array<int, array>         $detached comptes détachés par une restauration précédente
     * @return array{conflicts: list<array{id:int, here:string, archive:string}>, detached: list<int>}
     */
    public static function identityCheck(array $owners, array $current, array $archive, array $detached): array
    {
        $conflicts = [];
        $leaving   = [];
        foreach (array_values(array_unique(array_map('intval', $owners))) as $id) {
            if ($id <= 0) {
                continue;
            }
            $here = $current[$id] ?? $detached[$id] ?? null;
            if (isset($archive[$id])) {
                if ($here === null || !self::samePerson($here, $archive[$id])) {
                    $conflicts[] = [
                        'id'      => $id,
                        'here'    => (string)($here['email'] ?? ''),
                        'archive' => (string)($archive[$id]['email'] ?? ''),
                    ];
                }
            } elseif (isset($current[$id])) {
                $leaving[] = $id;
            }
        }
        sort($leaving);
        return ['conflicts' => $conflicts, 'detached' => $leaving];
    }

    /** Message présentable d'un refus pour conflit d'identité (trois exemples au plus). */
    public static function conflictMessage(array $conflicts): string
    {
        $examples = [];
        foreach (array_slice($conflicts, 0, 3) as $c) {
            $examples[] = t('compte n°{id} : {ici} ici, {archive} dans la sauvegarde', [
                'id'      => (int)$c['id'],
                'ici'     => $c['here'] !== '' ? $c['here'] : t('compte inconnu'),
                'archive' => $c['archive'] !== '' ? $c['archive'] : t('sans adresse'),
            ]);
        }
        return t("Cette sauvegarde ne correspond pas aux comptes de cette instance ({exemples}). La restaurer donnerait les conversations, la mémoire et les tâches d'une personne à une autre. Restaurez-la sur une instance neuve.", [
            'exemples' => implode(' ; ', $examples)
                . (count($conflicts) > 3 ? ' ; ' . t('{n} autres', ['n' => count($conflicts) - 3]) : ''),
        ]);
    }

    // ------------------------------------------------------------------
    // Restauration
    // ------------------------------------------------------------------

    /**
     * Restaure une archive : REMPLACE le contenu des tables couvertes et des
     * dossiers de fichiers par celui de la sauvegarde. Tout ou rien, base ET
     * fichiers. Une copie de l'état actuel est gardée sur le serveur avant
     * toute écriture (BackupStore), sauf `snapshot` à false.
     *
     * @param array{snapshot?: bool, keep?: list<string>} $options
     *        keep = archives du serveur à ne pas élaguer (celle qu'on restaure)
     * @return array{tables:array<string,int>, skipped:list<string>, files:int, reindexed:int,
     *               ignored_files:list<array{path:string, reason:string}>,
     *               ignored_columns:array<string, list<string>>,
     *               detached:list<string>, snapshot:?string}
     */
    public static function import(string $zipPath, array $options = []): array
    {
        $manifest = self::inspect($zipPath);

        // Refus d'une sauvegarde issue d'un schéma PLUS RÉCENT. L'inverse
        // (sauvegarde plus ancienne) passe : les colonnes ajoutées depuis
        // prennent leur défaut, celles retirées depuis sont ignorées.
        $db     = Database::getInstance();
        $latest = (string)($db->query('SELECT MAX(filename) FROM schema_migrations')->fetchColumn() ?: '');
        $backupMigration = (string)($manifest['latest_migration'] ?? '');
        if ($backupMigration !== '' && strcmp($backupMigration, $latest) > 0) {
            throw new \RuntimeException(t(
                "Sauvegarde issue d'une version plus récente du schéma ({sauvegarde} > {instance}) — mettez d'abord l'application à jour.",
                ['sauvegarde' => $backupMigration, 'instance' => $latest]
            ));
        }

        if ((int)$db->query("SELECT GET_LOCK('" . self::LOCK . "', 0)")->fetchColumn() !== 1) {
            throw new \RuntimeException(t('Une restauration est déjà en cours. Attendez sa fin.'));
        }

        $zip = new \ZipArchive();
        try {
            if ($zip->open($zipPath) !== true) {
                throw new \RuntimeException(t('Archive illisible.'));
            }

            // 1. Personne ne doit hériter des données d'une autre.
            $identity = self::checkIdentities($db, $zip);

            // 2. Copie de l'état actuel, avant toute écriture.
            $snapshot = null;
            if (($options['snapshot'] ?? true) === true) {
                try {
                    $snapshot = BackupStore::snapshot();
                } catch (\Throwable $e) {
                    error_log('[Sauvegarde] copie avant restauration : ' . $e->getMessage());
                    throw new \RuntimeException(t("Copie de l'état actuel impossible ({erreur}) : la restauration n'a pas été lancée.", [
                        'erreur' => $e->getMessage(),
                    ]));
                }
            }

            // 3. Fichiers écrits À CÔTÉ des dossiers en service.
            $dirs = array_values(array_intersect(
                array_map('strval', (array)($manifest['dirs'] ?? [])),
                self::FILE_DIRS
            ));
            $ignoredFiles = [];
            self::prepareDirs($dirs);
            try {
                $files = self::stageFiles($zip, $dirs, $ignoredFiles);
            } catch (\Throwable $e) {
                self::dropStaging($dirs);
                throw $e;
            }

            // 4. Base dans une transaction ; 5. échange des dossiers AVANT la
            // validation ; un échec de l'un ou de l'autre défait les deux.
            [$restored, $skipped, $ignoredColumns] = self::restoreTables($db, $zip, $dirs, $identity);
        } finally {
            if ($zip->filename !== '') {
                @$zip->close();
            }
            $db->query("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }

        // Les réglages viennent d'être remplacés sous le cache mémoire.
        Settings::refresh();

        // Les vecteurs Qdrant ne voyagent pas : réindexation de chaque base
        // depuis ses extraits MySQL, en tâche de fond (dedup_key = pas de
        // doublon si une réindexation est déjà en file). Une base en direct
        // (MyBrain) ou une table n'a rien à réindexer.
        $reindexed = 0;
        try {
            $kbIds = $db->query("SELECT id FROM knowledge_bases WHERE backend = 'local'")->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($kbIds as $kbId) {
                JobQueue::enqueueMaintenance('kb_reindex', (int)$kbId, 'Réindexation base #' . (int)$kbId);
                $reindexed++;
            }
        } catch (\Throwable $e) {
            error_log('[Sauvegarde] réindexation post-restauration : ' . $e->getMessage());
        }

        try {
            $keep = array_values(array_filter(array_merge((array)($options['keep'] ?? []), [$snapshot])));
            BackupStore::prune(BackupStore::KIND_AUTO, $keep);
        } catch (\Throwable $e) {
            error_log('[Sauvegarde] élagage des copies : ' . $e->getMessage());
        }

        $columns = [];
        foreach ($ignoredColumns as $table => $cols) {
            $columns[$table] = array_keys($cols);
        }

        return [
            'tables'          => $restored,
            'skipped'         => $skipped,
            'files'           => $files,
            'reindexed'       => $reindexed,
            'ignored_files'   => $ignoredFiles,
            'ignored_columns' => $columns,
            'detached'        => array_values(array_map(
                static fn(int $id): string => (string)($identity['current'][$id]['email'] ?? ('#' . $id)),
                $identity['detached']
            )),
            'snapshot'        => $snapshot,
        ];
    }

    /**
     * Vérifie que la restauration ne donne les données personnelles de
     * personne à quelqu'un d'autre (cf. identityCheck). Lève sur conflit.
     *
     * @return array{detached: list<int>, current: array<int, array>, archive: array<int, array>|null, tombstones: array<int, array>}
     */
    private static function checkIdentities(\PDO $db, \ZipArchive $zip): array
    {
        $tombstones = self::detachedAccounts();
        // Une archive sans table des comptes ne touche pas aux comptes.
        if ($zip->locateName('tables/users.jsonl') === false) {
            return ['detached' => [], 'current' => [], 'archive' => null, 'tombstones' => $tombstones];
        }

        $current = [];
        foreach ($db->query('SELECT id, email, google_id FROM users')->fetchAll(\PDO::FETCH_ASSOC) as $u) {
            $current[(int)$u['id']] = ['email' => (string)$u['email'], 'google_id' => (string)($u['google_id'] ?? ''), 'identities' => []];
        }
        if (self::tableExists($db, 'user_identities')) {
            foreach ($db->query('SELECT user_id, provider, subject FROM user_identities')->fetchAll(\PDO::FETCH_ASSOC) as $i) {
                if (isset($current[(int)$i['user_id']])) {
                    $current[(int)$i['user_id']]['identities'][] = $i['provider'] . '|' . $i['subject'];
                }
            }
        }

        $archive = [];
        foreach (self::readTable($zip, 'users') as $u) {
            $archive[(int)($u['id'] ?? 0)] = [
                'email'      => (string)($u['email'] ?? ''),
                'google_id'  => (string)($u['google_id'] ?? ''),
                'identities' => [],
            ];
        }
        foreach (self::readTable($zip, 'user_identities') as $i) {
            $uid = (int)($i['user_id'] ?? 0);
            if (isset($archive[$uid])) {
                $archive[$uid]['identities'][] = ($i['provider'] ?? '') . '|' . ($i['subject'] ?? '');
            }
        }

        $result = self::identityCheck(self::personalOwners($db), $current, $archive, $tombstones);
        if ($result['conflicts'] !== []) {
            throw new \RuntimeException(self::conflictMessage($result['conflicts']));
        }
        return ['detached' => $result['detached'], 'current' => $current, 'archive' => $archive, 'tombstones' => $tombstones];
    }

    /**
     * Numéros des comptes qui ont des données dans une table NON restaurée
     * (colonne user_id) — dérivé du schéma : une future table personnelle
     * exclue de la sauvegarde est comptée d'office.
     *
     * @return list<int>
     */
    private static function personalOwners(\PDO $db): array
    {
        $in   = implode(',', array_fill(0, count(self::EXCLUDED_TABLES), '?'));
        $stmt = $db->prepare(
            "SELECT TABLE_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'user_id' AND TABLE_NAME IN ($in)"
        );
        $stmt->execute(self::EXCLUDED_TABLES);
        $owners = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            if (!in_array($table, self::EXCLUDED_TABLES, true)) {
                continue;
            }
            foreach ($db->query('SELECT DISTINCT user_id FROM `' . $table . '` WHERE user_id IS NOT NULL')->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $owners[(int)$id] = true;
            }
        }
        return array_keys($owners);
    }

    /** @return array<int, array> comptes détachés par une restauration précédente */
    private static function detachedAccounts(): array
    {
        $raw = json_decode((string)Settings::get(self::SETTING_DETACHED, ''), true);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $id => $entry) {
            if ((int)$id > 0 && is_array($entry)) {
                $out[(int)$id] = $entry;
            }
        }
        return $out;
    }

    /** @return iterable<array> lignes d'une table de l'archive (vide si absente) */
    private static function readTable(\ZipArchive $zip, string $table): iterable
    {
        $stream = $zip->getStream('tables/' . $table . '.jsonl');
        if ($stream === false) {
            return;
        }
        try {
            while (($line = fgets($stream)) !== false) {
                $row = json_decode(trim($line), true);
                if (is_array($row) && $row !== []) {
                    yield $row;
                }
            }
        } finally {
            fclose($stream);
        }
    }

    private static function tableExists(\PDO $db, string $table): bool
    {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /** @return list<string> colonnes réelles d'une table */
    private static function tableColumns(\PDO $db, string $table): array
    {
        return array_map(
            'strval',
            array_column($db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(\PDO::FETCH_ASSOC), 'Field')
        );
    }

    /**
     * Base de données : DELETE + INSERT dans une transaction, puis échange
     * des dossiers de fichiers, puis validation. Un échec annule les deux.
     *
     * @return array{0: array<string,int>, 1: list<string>, 2: array<string, array<string, true>>}
     */
    private static function restoreTables(\PDO $db, \ZipArchive $zip, array $dirs, array $identity): array
    {
        $restored = [];
        $skipped  = [];
        $ignored  = [];
        $journal  = [];
        $swapped  = false;

        $covered = self::coveredTables();
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        $db->beginTransaction();
        try {
            foreach ($covered as $table) {
                if ($zip->locateName('tables/' . $table . '.jsonl') === false) {
                    // Table apparue depuis la sauvegarde : on n'y touche pas.
                    $skipped[] = $table;
                    continue;
                }
                $monotonic = [];
                if ($table === 'settings') {
                    $keys = implode(',', array_fill(0, count(self::MONOTONIC_SETTINGS_KEYS), '?'));
                    $read = $db->prepare('SELECT `key`, `value` FROM `settings` WHERE `key` IN (' . $keys . ')');
                    $read->execute(self::MONOTONIC_SETTINGS_KEYS);
                    $monotonic = $read->fetchAll(\PDO::FETCH_KEY_PAIR);
                    // Les clés propres à CETTE instance (battements,
                    // version, paire VAPID des notifications…) ne sont
                    // jamais dans l'archive : elles restent en place.
                    $in = implode(',', array_fill(0, count(self::EXCLUDED_SETTINGS_KEYS), '?'));
                    $db->prepare('DELETE FROM `settings` WHERE `key` NOT IN (' . $in . ')')
                       ->execute(self::EXCLUDED_SETTINGS_KEYS);
                } else {
                    $db->exec('DELETE FROM `' . $table . '`');
                }

                $columns  = self::tableColumns($db, $table);
                $n        = 0;
                $prepared = [];
                foreach (self::readTable($zip, $table) as $row) {
                    if ($table === 'settings'
                        && in_array((string)($row['key'] ?? ''), self::EXCLUDED_SETTINGS_KEYS, true)) {
                        continue; // gardée en place (cf. plus haut)
                    }
                    $ignoredHere = [];
                    try {
                        $row = self::filterColumns($row, $columns, $ignoredHere);
                    } catch (\InvalidArgumentException) {
                        throw new \RuntimeException(t('Ligne illisible dans la table {table} de la sauvegarde.', ['table' => $table]));
                    }
                    foreach ($ignoredHere as $col => $_) {
                        $ignored[$table][$col] = true;
                    }
                    if ($row === []) {
                        continue;
                    }
                    // Requête préparée par combinaison de colonnes — des noms
                    // RÉELS de la table, jamais ceux de l'archive.
                    $cols = array_keys($row);
                    $sig  = implode(',', $cols);
                    if (!isset($prepared[$sig])) {
                        $prepared[$sig] = $db->prepare(
                            'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES ('
                            . rtrim(str_repeat('?,', count($cols)), ',') . ')'
                        );
                    }
                    $prepared[$sig]->execute(array_values($row));
                    $n++;
                }
                $restored[$table] = $n;

                if ($table === 'settings') {
                    self::keepLaterRevisions($db, $monotonic);
                }
            }

            if ($identity['archive'] !== null) {
                self::saveDetached($identity);
            }

            // Échange des dossiers : toujours dans la transaction, pour que
            // l'échec de l'un défasse l'autre.
            $journal = self::swapIn($dirs);
            $swapped = true;
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $back = self::swapBack($journal);
            self::dropStaging($dirs);
            $db->exec('SET FOREIGN_KEY_CHECKS=1');
            if (!$back) {
                throw new \RuntimeException(
                    $e->getMessage() . ' ' . t("Attention : certains fichiers d'avant n'ont pas pu être remis en place — voyez le journal."),
                    0,
                    $e
                );
            }
            throw $e;
        }
        $db->exec('SET FOREIGN_KEY_CHECKS=1');

        if ($swapped) {
            self::dropOld($dirs);
        }
        return [$restored, $skipped, $ignored];
    }

    /** Réglages qui ne reculent jamais (MONOTONIC_SETTINGS_KEYS) : la plus avancée des deux valeurs. */
    private static function keepLaterRevisions(\PDO $db, array $before): void
    {
        foreach (self::MONOTONIC_SETTINGS_KEYS as $key) {
            $read = $db->prepare('SELECT `value` FROM `settings` WHERE `key` = ?');
            $read->execute([$key]);
            $restored = $read->fetchColumn();
            $keep = self::laterRevision(
                isset($before[$key]) ? (string)$before[$key] : null,
                $restored === false ? null : (string)$restored
            );
            if ($keep !== null && $keep !== ($restored === false ? null : (string)$restored)) {
                $db->prepare('INSERT INTO `settings` (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
                   ->execute([$key, $keep]);
            }
        }
    }

    /**
     * Comptes détachés : on retire ceux que l'archive ramène (vérifiés : même
     * personne) et on ajoute ceux qui partent avec des données en place.
     */
    private static function saveDetached(array $identity): void
    {
        $map = $identity['tombstones'];
        foreach (array_keys((array)$identity['archive']) as $id) {
            unset($map[$id]);
        }
        $now = gmdate('c');
        foreach ($identity['detached'] as $id) {
            $map[$id] = ($identity['current'][$id] ?? []) + ['at' => $now];
        }
        Settings::set(self::SETTING_DETACHED, $map === [] ? '' : json_encode($map, JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------------
    // Fichiers : préparation à côté, échange, retour en arrière
    // ------------------------------------------------------------------

    /**
     * Crée les dossiers manquants et retire les restes d'une restauration
     * précédente. Un ancien dossier « d'avant » qui n'a pas été marqué comme
     * remplaçable (restauration interrompue pendant l'échange) n'est JAMAIS
     * supprimé : il peut contenir les seuls fichiers en service.
     */
    private static function prepareDirs(array $dirs): void
    {
        $root = self::root();
        foreach ($dirs as $dir) {
            $abs = $root . '/' . $dir;
            if (!is_dir($abs) && !@mkdir($abs, 0775, true) && !is_dir($abs)) {
                throw new \RuntimeException(t('Dossier {dossier} impossible à créer.', ['dossier' => $dir]));
            }
            $old = $abs . '/' . self::STAGING_OLD;
            if (is_dir($old)) {
                if (!is_file($old . '/' . self::COMMITTED_MARK)) {
                    throw new \RuntimeException(t('Une restauration précédente a été interrompue : le dossier {dossier} est à vérifier avant toute nouvelle restauration.', [
                        'dossier' => $dir . '/' . self::STAGING_OLD,
                    ]));
                }
                self::removeTree($old);
            }
            self::removeTree($abs . '/' . self::STAGING_NEW);
        }
    }

    /**
     * Écrit les fichiers de l'archive dans `<dossier>/.mia-restore-new`.
     * Vérifie d'abord la place libre, puis chaque fichier écrit (taille
     * exacte). Les fichiers refusés sont notés, jamais écrits.
     *
     * @param list<array{path:string, reason:string}> $ignored
     */
    private static function stageFiles(\ZipArchive $zip, array $dirs, array &$ignored): int
    {
        $root    = self::root();
        $entries = [];
        $need    = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string)($stat['name'] ?? '');
            if (!str_starts_with($name, 'files/') || str_ends_with($name, '/')) {
                continue;
            }
            $rel    = substr($name, strlen('files/'));
            $reason = self::fileRejection($rel, $dirs);
            if ($reason !== null) {
                $ignored[] = ['path' => $rel, 'reason' => $reason];
                continue;
            }
            $dir       = (string)self::dirOf($rel, $dirs);
            $size      = (int)($stat['size'] ?? 0);
            $entries[] = [$i, $rel, $dir, $size];
            $need[$dir] = ($need[$dir] ?? 0) + $size;
        }

        foreach ($need as $dir => $bytes) {
            $free = @disk_free_space($root . '/' . $dir);
            if ($free !== false && $bytes + self::DISK_MARGIN > $free) {
                throw new \RuntimeException(t('Place insuffisante sur le disque pour {dossier} ({besoin} nécessaires, {libre} libres).', [
                    'dossier' => $dir,
                    'besoin'  => Format::sizeShort((int)$bytes),
                    'libre'   => Format::sizeShort((int)$free),
                ]));
            }
        }

        foreach ($dirs as $dir) {
            $staging = $root . '/' . $dir . '/' . self::STAGING_NEW;
            if (!@mkdir($staging, 0775, true) && !is_dir($staging)) {
                throw new \RuntimeException(t('Dossier {dossier} impossible à créer.', ['dossier' => $dir . '/' . self::STAGING_NEW]));
            }
        }

        $count = 0;
        foreach ($entries as [$index, $rel, $dir, $size]) {
            $dest = $root . '/' . $dir . '/' . self::STAGING_NEW . substr($rel, strlen($dir));
            $parent = dirname($dest);
            if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
                throw new \RuntimeException(t('Écriture de {fichier} impossible.', ['fichier' => $rel]));
            }
            $in  = $zip->getStream((string)$zip->getNameIndex($index));
            $out = @fopen($dest, 'wb');
            $written = false;
            if ($in !== false && $out !== false) {
                // Au plus la taille annoncée + 1 : une entrée qui en écrit
                // davantage (archive forgée) est refusée sans remplir le disque.
                $written = stream_copy_to_stream($in, $out, $size + 1);
            }
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            if ($written !== $size) {
                throw new \RuntimeException(t('Écriture de {fichier} impossible.', ['fichier' => $rel]));
            }
            $count++;
        }
        return $count;
    }

    /**
     * Met les fichiers de l'archive en service : ce qui est dans le dossier
     * part dans `.mia-restore-old`, ce qui est dans `.mia-restore-new` prend
     * sa place. Des renommages, dans le même volume — jamais une copie.
     *
     * @return list<array{0:string, 1:string, 2:string}> journal (sens, dossier, nom) pour swapBack
     */
    private static function swapIn(array $dirs): array
    {
        $root    = self::root();
        $journal = [];
        try {
            foreach ($dirs as $dir) {
                $abs = $root . '/' . $dir;
                $new = $abs . '/' . self::STAGING_NEW;
                $old = $abs . '/' . self::STAGING_OLD;
                if (!@mkdir($old, 0775) && !is_dir($old)) {
                    throw new \RuntimeException(t('Dossier {dossier} impossible à créer.', ['dossier' => $dir . '/' . self::STAGING_OLD]));
                }
                foreach (self::children($abs) as $name) {
                    if (!@rename($abs . '/' . $name, $old . '/' . $name)) {
                        throw new \RuntimeException(t('Mise en place des fichiers impossible dans {dossier}.', ['dossier' => $dir]));
                    }
                    $journal[] = ['out', $abs, $name];
                }
                foreach (self::children($new) as $name) {
                    if (!@rename($new . '/' . $name, $abs . '/' . $name)) {
                        throw new \RuntimeException(t('Mise en place des fichiers impossible dans {dossier}.', ['dossier' => $dir]));
                    }
                    $journal[] = ['in', $abs, $name];
                }
                @rmdir($new);
            }
        } catch (\Throwable $e) {
            self::swapBack($journal);
            throw $e;
        }
        return $journal;
    }

    /** Défait swapIn, dans l'ordre inverse. Rend false si un fichier n'a pas pu revenir. */
    private static function swapBack(array $journal): bool
    {
        $ok = true;
        foreach (array_reverse($journal) as [$way, $abs, $name]) {
            $new = $abs . '/' . self::STAGING_NEW;
            $old = $abs . '/' . self::STAGING_OLD;
            if ($way === 'in') {
                if (!is_dir($new)) {
                    @mkdir($new, 0775);
                }
                $ok = @rename($abs . '/' . $name, $new . '/' . $name) && $ok;
            } else {
                $ok = @rename($old . '/' . $name, $abs . '/' . $name) && $ok;
            }
            if (!$ok) {
                error_log('[Sauvegarde] retour en arrière impossible pour ' . $abs . '/' . $name);
            }
        }
        foreach (array_unique(array_column($journal, 1)) as $abs) {
            @rmdir($abs . '/' . self::STAGING_OLD); // seulement s'il est vide
        }
        return $ok;
    }

    /** Base validée : les fichiers d'avant peuvent partir. */
    private static function dropOld(array $dirs): void
    {
        $root = self::root();
        foreach ($dirs as $dir) {
            $old = $root . '/' . $dir . '/' . self::STAGING_OLD;
            if (!is_dir($old)) {
                continue;
            }
            @touch($old . '/' . self::COMMITTED_MARK);
            if (!self::removeTree($old)) {
                error_log('[Sauvegarde] fichiers d\'avant non supprimés : ' . $old);
            }
        }
    }

    private static function dropStaging(array $dirs): void
    {
        $root = self::root();
        foreach ($dirs as $dir) {
            self::removeTree($root . '/' . $dir . '/' . self::STAGING_NEW);
        }
    }

    /** @return list<string> entrées d'un dossier, sans les dossiers de travail */
    private static function children(string $dir): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, self::STAGING_PREFIX)) {
                continue;
            }
            $out[] = $name;
        }
        return $out;
    }

    /** Supprime un dossier et son contenu, sans suivre les liens. Rend false si quelque chose reste. */
    private static function removeTree(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            return @unlink($path);
        }
        if (!is_dir($path)) {
            return true;
        }
        $ok = true;
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $ok = self::removeTree($path . '/' . $name) && $ok;
            }
        }
        return @rmdir($path) && $ok;
    }
}
