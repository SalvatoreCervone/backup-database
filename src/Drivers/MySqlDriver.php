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

class MySqlDriver implements BackupDriver
{
    public function backup(array $config): array
    {
        $dbhost = $config['db_host'];
        $dbport = $config['db_port'] ?? '3306';
        $dbname = $config['db_name'];
        $username = $config['db_username'];
        $password = $config['db_password'];
        $destinationPath = $config['destinationpath'];
        $daily = $config['daily'];
        $datetimeFormat = $config['datetimeFormat'] ?? 'Y-m-d_H-i';
        $binPath = config('backup-database.bin_paths.mysqldump', 'mysqldump');

        $name = $dbname.($daily ? '_'.Carbon::now()->format($datetimeFormat) : '').'.sql';
        $fullDestination = $destinationPath.$name;

        Log::info("MySqlDriver: Esecuzione backup per {$dbname}");

        try {
            $result = Process::env([
                'MYSQL_PWD' => (string) ($password ?? ''),
            ])->run([
                $binPath,
                "--user={$username}",
                "--host={$dbhost}",
                "--port={$dbport}",
                "--result-file={$fullDestination}",
                $dbname,
            ]);
        } catch (IlluminateProcessTimedOutException|SymfonyProcessTimedOutException $e) {
            throw new DriverException("Timeout durante il backup MySQL per il database {$dbname}.", 0, $e);
        }

        if ($result->successful()) {
            return [
                'status' => true,
                'message' => 'Backup completato con successo.',
                'file' => $name,
            ];
        }

        $error = SensitiveDataRedactor::redact(
            EncodingHelper::toUtf8(trim($result->errorOutput() ?: $result->output()) ?: 'Errore durante il backup MySQL.'),
            [$password]
        );
        throw new DriverException($error);
    }

    public function restore(array $config, string $backupFilePath): array
    {
        $dbhost = $config['db_host'];
        $dbport = $config['db_port'] ?? '3306';
        $dbname = $config['db_name'];
        $username = $config['db_username'];
        $password = $config['db_password'];
        $binPath = config('backup-database.bin_paths.mysql', 'mysql');

        Log::info("MySqlDriver: Avvio ripristino per {$dbname} da {$backupFilePath}");

        // Use shell redirection to stream the file directly to mysql client.
        // This avoids loading the entire dump file into PHP memory (which causes
        // OOM crashes on large databases). The mysql client reads from stdin via
        // the shell's file redirection, keeping memory usage constant.
        $escapedFile = escapeshellarg($backupFilePath);
        $escapedUser = escapeshellarg($username);
        $escapedHost = escapeshellarg($dbhost);
        $escapedPort = escapeshellarg($dbport);
        $escapedDb = escapeshellarg($dbname);
        $escapedBin = escapeshellarg($binPath);

        $command = "{$escapedBin} --user={$escapedUser} --host={$escapedHost} --port={$escapedPort} {$escapedDb} < {$escapedFile}";

        try {
            $result = Process::env([
                'MYSQL_PWD' => (string) ($password ?? ''),
            ])->run($command);
        } catch (IlluminateProcessTimedOutException|SymfonyProcessTimedOutException $e) {
            throw new DriverException("Timeout durante il ripristino MySQL per il database {$dbname}.", 0, $e);
        }

        if ($result->successful()) {
            return [
                'status' => true,
                'message' => 'Ripristino MySQL completato.',
            ];
        }

        $error = SensitiveDataRedactor::redact(
            EncodingHelper::toUtf8($result->errorOutput() ?: 'Errore durante il ripristino MySQL.'),
            [$password]
        );
        throw new DriverException($error);
    }
}
