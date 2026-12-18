<?php

namespace SalvatoreCervone\BackupDatabase\Drivers;

use Carbon\Carbon;
use Illuminate\Process\Exceptions\ProcessTimedOutException as IlluminateProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use SalvatoreCervone\BackupDatabase\Contracts\BackupDriver;
use SalvatoreCervone\BackupDatabase\Exceptions\DriverException;
use SalvatoreCervone\BackupDatabase\Support\EncodingHelper;
use SalvatoreCervone\BackupDatabase\Support\SensitiveDataRedactor;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;

class SqlSrvDriver implements BackupDriver
{
    public function backup(array $config): array
    {
        $dbhost = $config['db_host'];
        $dbname = $config['db_name'];
        $username = $config['db_username'];
        $password = $config['db_password'];
        $destinationPath = $config['destinationpath'];
        $daily = $config['daily'];
        $datetimeFormat = $config['datetimeFormat'] ?? 'Y-m-d_H-i';
        $binPath = config('backup-database.bin_paths.sqlcmd', '/opt/mssql-tools18/bin/sqlcmd');
        $compression = $config['compression'] ?? config('backup-database.mssql_compression', false);

        $name = $dbname.($daily ? '_'.Carbon::now()->format($datetimeFormat) : '').'.bak';
        $fullDestination = $destinationPath.$name;

        // Convert to Windows-style path for SQL Server (it runs on the DB server, not the web server)
        $sqlPath = str_replace('/', '\\', $fullDestination);

        // Sanitize: escape single quotes in the path to prevent SQL injection
        $sqlPath = str_replace("'", "''", $sqlPath);

        // Use QUOTENAME-style brackets for the database name (already standard T-SQL)
        $withOptions = 'INIT';
        if ($compression) {
            $withOptions .= ', COMPRESSION';
        }

        $script = "BACKUP DATABASE [{$this->sanitizeDbName($dbname)}] TO DISK = N'{$sqlPath}' WITH {$withOptions}";

        Log::info("SqlSrvDriver: Esecuzione backup per {$dbname} con script: {$script}");

        try {
            $result = Process::env([
                'SQLCMDPASSWORD' => (string) ($password ?? ''),
            ])->run([
                $binPath,
                '-S', $dbhost,
                '-U', $username,
                '-C',
                '-b',
                '-Q', $script,
            ]);
        } catch (IlluminateProcessTimedOutException|SymfonyProcessTimedOutException $e) {
            throw new DriverException("Timeout durante il backup MSSQL per il database {$dbname}.", 0, $e);
        }

        $output = SensitiveDataRedactor::redact(EncodingHelper::toUtf8(trim($result->output())), [$password]);
        $errorOutput = SensitiveDataRedactor::redact(EncodingHelper::toUtf8(trim($result->errorOutput())), [$password]);
        $fullOutput = trim($output.($errorOutput ? "\n".$errorOutput : ''));

        Log::info("SqlSrvDriver output per {$dbname}: ".($fullOutput ?: '(nessun output)'));

        $hasError = $result->failed()
            || str_starts_with($output, 'Messaggio')
            || str_contains($output, 'Msg ')
            || str_contains($output, 'Error');

        if (! $hasError && $result->successful()) {
            return [
                'status' => true,
                'message' => $fullOutput ?: 'Backup completato con successo.',
                'file' => $name,
            ];
        }

        throw new DriverException($fullOutput ?: 'Errore durante il backup MSSQL.');
    }

    public function restore(array $config, string $backupFilePath): array
    {
        $dbhost = $config['db_host'];
        $dbname = $config['db_name'];
        $username = $config['db_username'];
        $password = $config['db_password'];
        $binPath = config('backup-database.bin_paths.sqlcmd', '/opt/mssql-tools18/bin/sqlcmd');

        $sqlPath = str_replace('/', '\\', $backupFilePath);

        // Sanitize: escape single quotes in the path
        $sqlPath = str_replace("'", "''", $sqlPath);
        $safeDbName = $this->sanitizeDbName($dbname);

        // Comando per ripristinare sovrascrivendo (WITH REPLACE) e chiudendo le connessioni (ALTER DATABASE ... SET SINGLE_USER)
        $script = "ALTER DATABASE [{$safeDbName}] SET SINGLE_USER WITH ROLLBACK IMMEDIATE; ".
                  "RESTORE DATABASE [{$safeDbName}] FROM DISK = N'{$sqlPath}' WITH REPLACE; ".
                  "ALTER DATABASE [{$safeDbName}] SET MULTI_USER;";

        Log::info("SqlSrvDriver: Avvio ripristino per {$dbname} da {$backupFilePath} con script: {$script}");

        try {
            $result = Process::env([
                'SQLCMDPASSWORD' => (string) ($password ?? ''),
            ])->run([
                $binPath,
                '-S', $dbhost,
                '-U', $username,
                '-C',
                '-b',
                '-Q', $script,
            ]);
        } catch (IlluminateProcessTimedOutException|SymfonyProcessTimedOutException $e) {
            throw new DriverException("Timeout durante il ripristino MSSQL per il database {$dbname}.", 0, $e);
        }

        $output = SensitiveDataRedactor::redact(EncodingHelper::toUtf8(trim($result->output())), [$password]);
        $errorOutput = SensitiveDataRedactor::redact(EncodingHelper::toUtf8(trim($result->errorOutput())), [$password]);
        $fullOutput = trim($output.($errorOutput ? "\n".$errorOutput : ''));

        Log::info("SqlSrvDriver output ripristino per {$dbname}: ".($fullOutput ?: '(nessun output)'));

        $hasError = $result->failed()
            || str_starts_with($output, 'Messaggio')
            || str_contains($output, 'Msg ')
            || str_contains($output, 'Error');

        if (! $hasError && $result->successful()) {
            return [
                'status' => true,
                'message' => 'Ripristino completato con successo: '.$fullOutput,
            ];
        }

        throw new DriverException($fullOutput ?: 'Errore durante il ripristino MSSQL.');
    }

    /**
     * Verify the integrity of a backup file without restoring it.
     *
     * Uses RESTORE VERIFYONLY to check that the backup set is complete
     * and that all volumes are readable.
     *
     * @param  array  $config  Database connection configuration
     * @param  string  $backupFilePath  Full path to the backup file
     * @return array Result with 'status' and 'message' keys
     */
    public function verify(array $config, string $backupFilePath): array
    {
        $dbhost = $config['db_host'];
        $username = $config['db_username'];
        $password = $config['db_password'];
        $binPath = config('backup-database.bin_paths.sqlcmd', '/opt/mssql-tools18/bin/sqlcmd');

        $sqlPath = str_replace('/', '\\', $backupFilePath);
        $sqlPath = str_replace("'", "''", $sqlPath);

        $script = "RESTORE VERIFYONLY FROM DISK = N'{$sqlPath}'";

        Log::info("SqlSrvDriver: Verifica integrità backup da {$backupFilePath}");

        try {
            $result = Process::env([
                'SQLCMDPASSWORD' => (string) ($password ?? ''),
            ])->run([
                $binPath,
                '-S', $dbhost,
                '-U', $username,
                '-C',
                '-Q', $script,
            ]);
        } catch (IlluminateProcessTimedOutException|SymfonyProcessTimedOutException) {
            return [
                'status' => false,
                'message' => 'Verifica fallita: timeout durante la verifica del backup MSSQL.',
            ];
        }

        if ($result->successful()) {
            return [
                'status' => true,
                'message' => 'Verifica completata: il backup è valido.',
            ];
        }

        $error = SensitiveDataRedactor::redact(
            EncodingHelper::toUtf8($result->errorOutput() ?: 'Backup corrotto o non leggibile.'),
            [$password]
        );

        return [
            'status' => false,
            'message' => 'Verifica fallita: '.$error,
        ];
    }

    /**
     * Sanitize a database name by removing characters that could break T-SQL bracket notation.
     * Brackets [ ] are the standard way to quote identifiers in T-SQL.
     * A closing bracket ] inside the name must be escaped as ]].
     */
    protected function sanitizeDbName(string $dbName): string
    {
        // Remove null bytes
        $dbName = str_replace("\0", '', $dbName);

        // Escape closing brackets (T-SQL escaping: ] becomes ]])
        return str_replace(']', ']]', $dbName);
    }
}
