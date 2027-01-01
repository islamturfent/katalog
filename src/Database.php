<?php
declare(strict_types=1);

namespace CatalogMatch;

use PDO;
use PDOException;

class Database
{
    private static ?PDO $pdo = null;
    private static array $config = [];

    public static function config(): array
    {
        if (empty(self::$config)) {
            self::$config = require dirname(__DIR__) . '/config/config.php';
        }
        return self::$config;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $cfg = self::config()['db'];
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            $cfg['port'],
            $cfg['database'],
            $cfg['charset']
        );

        try {
            self::$pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            // Auto-create database if missing on first hit
            if ((int)$e->getCode() === 1049 || str_contains($e->getMessage(), 'Unknown database')) {
                self::bootstrapSchema();
                self::$pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]);
            } else {
                throw $e;
            }
        }

        return self::$pdo;
    }

    public static function bootstrapSchema(): void
    {
        $cfg = self::config()['db'];
        $dsnNoDb = sprintf('mysql:host=%s;port=%d;charset=%s', $cfg['host'], $cfg['port'], $cfg['charset']);
        $pdo = new PDO($dsnNoDb, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $schemaSql = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
        if ($schemaSql === false) {
            throw new \RuntimeException('schema.sql dosyasi okunamadi.');
        }

        $pdo->exec($schemaSql);
    }

    public static function getSettings(): array
    {
        $pdo = self::pdo();
        $rows = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll();
        $defaults = [
            'ai_enabled'           => '0',
            'ai_provider'          => 'gemini',
            'ai_api_key'           => '',
            'ai_model'             => 'gemini-2.5-flash',
            'ai_base_url'          => '',
            'embedding_provider'   => 'local_hash',
            'auto_match_threshold' => (string)self::config()['defaults']['auto_match_threshold'],
            'review_threshold'     => (string)self::config()['defaults']['review_threshold'],
            'ai_ambiguity_low'     => (string)self::config()['defaults']['ai_ambiguity_low'],
            'ai_ambiguity_high'    => (string)self::config()['defaults']['ai_ambiguity_high'],
        ];
        foreach ($rows as $row) {
            $defaults[$row['setting_key']] = $row['setting_value'];
        }
        return $defaults;
    }

    public static function setSetting(string $key, string $value): void
    {
        $pdo = self::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->execute([':k' => $key, ':v' => $value]);
    }
}
