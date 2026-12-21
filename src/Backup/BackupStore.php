<?php

declare(strict_types=1);

/**
 * Archives de sauvegarde gardées SUR LE SERVEUR (`storage/backups`, volume
 * `storage_backups`, réservé à www-data : une archive porte des secrets).
 *
 * Deux sortes, chacune limitée aux KEEP plus récentes :
 * - `auto-…`  : copie de l'état prise juste avant chaque restauration — c'est
 *               elle qui permet de revenir en arrière ;
 * - `envoi-…` : archive envoyée depuis l'écran, par morceaux (appendChunk) :
 *               une sauvegarde plus lourde que la limite d'envoi de PHP se
 *               restaure quand même.
 *
 * Un nom d'archive vient du navigateur : il n'est jamais employé sans passer
 * par isValidName() et path() (motif strict, fichier existant, dans le dossier).
 */
final class BackupUploadOffsetException extends \RuntimeException
{
    public function __construct(public readonly int $received)
    {
        parent::__construct('offset');
    }
}

final class BackupStore
{
    public const DIR = 'storage/backups';

    public const KIND_AUTO   = 'auto';
    public const KIND_UPLOAD = 'envoi';

    /** Archives gardées par sorte. */
    public const KEEP = 3;

    /** Taille d'un morceau envoyé par l'écran (sous post_max_size). */
    public const CHUNK_BYTES = 8 * 1024 * 1024;

    /** Plus grosse archive acceptée par envoi. */
    public const MAX_UPLOAD_BYTES = 20 * 1024 * 1024 * 1024;

    /** Un envoi abandonné depuis plus longtemps est effacé. */
    private const PART_TTL = 86400;

    /** Marge gardée libre sur le disque à l'envoi. */
    private const DISK_MARGIN = 50 * 1024 * 1024;

    private const NAME_PATTERN = '/^(auto|envoi)-\d{8}-\d{6}-[0-9a-f]{8}\.zip$/';
    private const ID_PATTERN   = '/^[0-9a-f]{32}$/';

    /** Dossier des archives (tests : un dossier temporaire). */
    private static ?string $dir = null;

    public static function overrideDir(?string $dir): void
    {
        self::$dir = $dir === null ? null : rtrim($dir, '/');
    }

    /** Dossier des archives, créé au besoin. */
    public static function dir(): string
    {
        $dir = self::$dir ?? (ROOT . '/' . self::DIR);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException(t('Dossier des sauvegardes impossible à créer ({dossier}).', ['dossier' => self::DIR]));
        }
        return $dir;
    }

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    public static function kindOf(string $name): string
    {
        return str_starts_with($name, self::KIND_AUTO . '-') ? self::KIND_AUTO : self::KIND_UPLOAD;
    }

    /** Chemin d'une archive du serveur, ou null (nom refusé, fichier absent). */
    public static function path(string $name): ?string
    {
        if (!self::isValidName($name)) {
            return null;
        }
        try {
            $dir = self::dir();
        } catch (\Throwable) {
            return null;
        }
        $path = $dir . '/' . $name;
        $real = realpath($path);
        $base = realpath($dir);
        if ($real === false || $base === false || dirname($real) !== $base || !is_file($real)) {
            return null;
        }
        return $real;
    }

    public static function newName(string $kind): string
    {
        $kind = $kind === self::KIND_AUTO ? self::KIND_AUTO : self::KIND_UPLOAD;
        return $kind . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.zip';
    }

    /** Copie de l'état actuel, prise avant une restauration. Rend son nom. */
    public static function snapshot(): string
    {
        $dir  = self::dir();
        $tmp  = $dir . '/.tmp-' . bin2hex(random_bytes(8)) . '.zip';
        $name = self::newName(self::KIND_AUTO);
        try {
            BackupService::export($tmp);
            if (!@rename($tmp, $dir . '/' . $name)) {
                throw new \RuntimeException(t('Archive impossible à ranger dans {dossier}.', ['dossier' => self::DIR]));
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        @chmod($dir . '/' . $name, 0660);
        return $name;
    }

    /**
     * Range une archive envoyée d'un bloc (formulaire classique). Elle doit
     * être une sauvegarde lisible, sinon elle est effacée. Rend son nom.
     */
    public static function storeUpload(string $tmp, bool $isUploadedFile = true): string
    {
        $dir  = self::dir();
        $name = self::newName(self::KIND_UPLOAD);
        $dest = $dir . '/' . $name;
        $ok   = $isUploadedFile ? @move_uploaded_file($tmp, $dest) : @rename($tmp, $dest);
        if (!$ok) {
            throw new \RuntimeException(t('Archive impossible à ranger dans {dossier}.', ['dossier' => self::DIR]));
        }
        return self::accept($name);
    }

    /**
     * Ajoute un morceau d'une archive envoyée par l'écran. Le morceau doit
     * commencer exactement où le précédent s'est arrêté, sinon
     * BackupUploadOffsetException dit où reprendre. Le dernier morceau range
     * l'archive (vérifiée) sous son nom définitif.
     *
     * @return array{done: bool, received: int, name?: string}
     */
    public static function appendChunk(string $id, int $offset, int $total, string $data): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException(t('Envoi refusé : identifiant invalide.'));
        }
        if ($total <= 0 || $total > self::MAX_UPLOAD_BYTES) {
            throw new \InvalidArgumentException(t('Archive trop volumineuse ({taille} au plus).', [
                'taille' => Format::sizeShort(self::MAX_UPLOAD_BYTES),
            ]));
        }
        $len = strlen($data);
        if ($len === 0 || $len > self::CHUNK_BYTES || $offset < 0 || $offset + $len > $total) {
            throw new \InvalidArgumentException(t('Envoi refusé : morceau invalide.'));
        }

        $dir  = self::dir();
        $part = $dir . '/.part-' . $id;
        if ($offset === 0) {
            self::cleanParts();
            if (is_file($part)) {
                @unlink($part); // l'envoi repart du début
            }
            $free = @disk_free_space($dir);
            if ($free !== false && $total + self::DISK_MARGIN > $free) {
                throw new \RuntimeException(t('Place insuffisante sur le disque du serveur ({besoin} nécessaires, {libre} libres).', [
                    'besoin' => Format::sizeShort($total),
                    'libre'  => Format::sizeShort((int)$free),
                ]));
            }
        }

        clearstatcache(true, $part);
        $have = is_file($part) ? (int)filesize($part) : 0;
        if ($have !== $offset) {
            throw new BackupUploadOffsetException($have);
        }
        if (@file_put_contents($part, $data, FILE_APPEND | LOCK_EX) !== $len) {
            throw new \RuntimeException(t('Écriture de l\'archive impossible sur le serveur.'));
        }
        $have += $len;
        if ($have < $total) {
            return ['done' => false, 'received' => $have];
        }

        $name = self::newName(self::KIND_UPLOAD);
        if (!@rename($part, $dir . '/' . $name)) {
            @unlink($part);
            throw new \RuntimeException(t('Archive impossible à ranger dans {dossier}.', ['dossier' => self::DIR]));
        }
        return ['done' => true, 'received' => $have, 'name' => self::accept($name)];
    }

    /** Vérifie qu'une archive rangée est une sauvegarde lisible ; sinon l'efface et lève. */
    private static function accept(string $name): string
    {
        $path = self::dir() . '/' . $name;
        @chmod($path, 0660);
        try {
            BackupService::inspect($path);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        self::prune(self::KIND_UPLOAD, [$name]);
        return $name;
    }

    /**
     * Archives du serveur, la plus récente d'abord, avec ce que dit leur
     * manifeste (null si illisible).
     *
     * @return list<array{name:string, kind:string, size:int, mtime:int, manifest:?array}>
     */
    public static function list(): array
    {
        $dir = self::dir();
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (!self::isValidName($name) || !is_file($dir . '/' . $name)) {
                continue;
            }
            $path = $dir . '/' . $name;
            try {
                $manifest = BackupService::inspect($path);
            } catch (\Throwable) {
                $manifest = null;
            }
            $out[] = [
                'name'     => $name,
                'kind'     => self::kindOf($name),
                'size'     => (int)filesize($path),
                'mtime'    => (int)filemtime($path),
                'manifest' => $manifest,
            ];
        }
        usort($out, static fn(array $a, array $b): int => [$b['mtime'], $b['name']] <=> [$a['mtime'], $a['name']]);
        return $out;
    }

    /** Ne garde que les KEEP archives les plus récentes d'une sorte (plus celles de $keep). */
    public static function prune(string $kind, array $keep = []): void
    {
        $seen = 0;
        foreach (self::list() as $archive) {
            if ($archive['kind'] !== $kind) {
                continue;
            }
            $seen++;
            if ($seen <= self::KEEP || in_array($archive['name'], $keep, true)) {
                continue;
            }
            @unlink(self::dir() . '/' . $archive['name']);
        }
    }

    /** Efface les envois abandonnés et les copies temporaires oubliées. */
    private static function cleanParts(): void
    {
        $dir = self::dir();
        foreach (scandir($dir) ?: [] as $name) {
            if (!str_starts_with($name, '.part-') && !str_starts_with($name, '.tmp-')) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_file($path) && filemtime($path) < time() - self::PART_TTL) {
                @unlink($path);
            }
        }
    }
}
