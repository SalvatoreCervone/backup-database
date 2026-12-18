<?php

namespace SalvatoreCervone\BackupDatabase\Support;

class SensitiveDataRedactor
{
    public const MASK = '***';

    /**
     * Redact passwords and sensitive CLI/connection-string credentials from a text string.
     *
     * @param  array<int, mixed>  $extraSecrets
     */
    public static function redact(string $text, array $extraSecrets = []): string
    {
        if ($text === '') {
            return '';
        }

        // Single-quoted shell arg (including escaped quotes '\'' ), double-quoted arg, or non-whitespace token
        $argPattern = "(?:'(?:[^']|'\\\\'')*'|\"(?:[^\"\\\\]|\\\\.)*\"|\\S+)";

        // 1. CLI flags: --password=VALUE (including shell-quoted '--password=VALUE') or --password VALUE
        $text = (string) preg_replace(
            "/'--password=(?:[^']|'\\\\'')*'/i",
            "'--password=".self::MASK."'",
            $text
        );
        $text = (string) preg_replace(
            '/"--password=(?:[^"\\\\]|\\\\.)*"/i',
            '"--password='.self::MASK.'"',
            $text
        );
        $text = (string) preg_replace(
            '/(?<![\'"])--password='.$argPattern.'/i',
            '--password='.self::MASK,
            $text
        );
        $text = (string) preg_replace(
            '/--password\s+'.$argPattern.'/i',
            '--password '.self::MASK,
            $text
        );

        // 2. CLI flag: -P VALUE (sqlcmd password flag, possibly quoted like '-P' 'secret')
        $text = (string) preg_replace(
            '/(?<=\s|^)(?:\'-P\'|"-P"|-P)\s+'.$argPattern.'/',
            "-P '".self::MASK."'",
            $text
        );

        // 3. CLI flag: -U user%password (smbclient credentials, quoted or unquoted)
        $text = (string) preg_replace(
            '/(?<=\s|^)(?:\'-U\'|"-U"|-U)\s+\'([^\'%]+)%(?:[^\\\']|\'\\\\\'\')*\'/',
            "-U '$1%".self::MASK."'",
            $text
        );
        $text = (string) preg_replace(
            '/(?<=\s|^)(?:\'-U\'|"-U"|-U)\s+"([^"%]+)%(?:[^"\\\\]|\\\\.)*"/',
            '-U "$1%'.self::MASK.'"',
            $text
        );
        $text = (string) preg_replace(
            '/(?<=\s|^)(?:\'-U\'|"-U"|-U)\s+([^\s\'"]+)%\S+/',
            '-U $1%'.self::MASK,
            $text
        );

        // 4. Connection string pairs: PWD=..., Password=...
        $text = (string) preg_replace(
            '/\b(PWD|Password)\s*=\s*([^;\s\'"]+)/i',
            '$1='.self::MASK,
            $text
        );

        // 5. URI credentials: scheme://user:password@host
        $text = (string) preg_replace(
            '/\b(https?|smb|mysql|sqlsrv|smtp|smtps):\/\/([^:\/\s@]+):([^@\/\s]+)@/i',
            '$1://$2:'.self::MASK.'@',
            $text
        );

        // 6. Exact replacement of known configured secrets (length >= 3 to avoid corrupting normal text)
        $secrets = self::collectSecrets($extraSecrets);
        if (! empty($secrets)) {
            $text = str_replace($secrets, self::MASK, $text);
        }

        return $text;
    }

    /**
     * Collect unique non-empty secret strings from explicit arguments and Laravel config.
     *
     * @param  array<int, mixed>  $extraSecrets
     * @return array<int, string>
     */
    protected static function collectSecrets(array $extraSecrets = []): array
    {
        $candidates = $extraSecrets;

        if (function_exists('config')) {
            try {
                $candidates[] = config('backup-database.smb_password');
                $candidates[] = config('mail.mailers.smtp.password');
                $candidates[] = config('mail.mailers.backup_database_smtp.password');

                $listConnections = config('backup-database.listconnections', []);
                if (is_array($listConnections)) {
                    foreach ($listConnections as $conn) {
                        if (is_array($conn) && isset($conn['db_password'])) {
                            $candidates[] = $conn['db_password'];
                        }
                    }
                }

                $dbConnections = config('database.connections', []);
                if (is_array($dbConnections)) {
                    foreach ($dbConnections as $conn) {
                        if (is_array($conn) && isset($conn['password'])) {
                            $candidates[] = $conn['password'];
                        }
                    }
                }
            } catch (\Throwable) {
                // Ignore if config container is not booted
            }
        }

        $secrets = [];
        foreach ($candidates as $candidate) {
            if (! is_string($candidate) && ! is_numeric($candidate)) {
                continue;
            }

            $value = (string) $candidate;
            if (strlen($value) >= 3) {
                $secrets[$value] = true;
            }
        }

        $unique = array_keys($secrets);
        usort($unique, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $unique;
    }
}
