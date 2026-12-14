<?php

declare(strict_types=1);

namespace App;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;

/** Loads the release's .env. A parse error names the setting but never its value: cron mails the message. */
final class EnvFile
{
    /** @throws \InvalidArgumentException when .env cannot be parsed */
    public static function load(string $dir): void
    {
        try {
            Dotenv::createImmutable($dir)->safeLoad();
        } catch (InvalidFileException $e) {
            // Dotenv quotes the offending value; keep only its reason and find the setting line by line.
            $reason = preg_replace('/^Failed to parse dotenv file\.\s*|\s*at \[.*$/s', '', $e->getMessage());
            $key = self::firstBadKey((string) @file_get_contents($dir . '/.env'));
            throw new \InvalidArgumentException(
                '.env cannot be read: ' . rtrim((string) $reason, '.')
                . ($key !== null ? " in the line for {$key}" : '')
                . '. Values with spaces must be quoted ("...")',
                0,
                $e,
            );
        }
    }

    private static function firstBadKey(string $content): ?string
    {
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            try {
                Dotenv::parse($line);
            } catch (InvalidFileException) {
                return preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=/', $line, $m) ? $m[1] : null;
            }
        }

        return null;
    }
}
