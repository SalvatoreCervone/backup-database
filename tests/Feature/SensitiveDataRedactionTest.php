<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use SalvatoreCervone\BackupDatabase\BackupDatabase;
use SalvatoreCervone\BackupDatabase\Drivers\Filesystem\LinuxSmbDriver;
use SalvatoreCervone\BackupDatabase\Drivers\MySqlDriver;
use SalvatoreCervone\BackupDatabase\Drivers\SqlSrvDriver;
use SalvatoreCervone\BackupDatabase\Mail\BackupFailedMail;
use SalvatoreCervone\BackupDatabase\Mail\BackupSuccessMail;
use SalvatoreCervone\BackupDatabase\Mail\BackupSummaryMail;
use SalvatoreCervone\BackupDatabase\Support\SensitiveDataRedactor;
use SalvatoreCervone\BackupDatabase\Tests\TestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;

uses(TestCase::class);

it('passes MySQL password via MYSQL_PWD environment variable instead of CLI args during backup and restore', function () {
    Process::fake();

    $driver = new MySqlDriver;

    $driver->backup([
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_name' => 'app_db',
        'db_username' => 'dbuser',
        'db_password' => 'MySuperSecretMysqlPass!',
        'destinationpath' => '/tmp/',
        'daily' => false,
    ]);

    $driver->restore([
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_name' => 'app_db',
        'db_username' => 'dbuser',
        'db_password' => 'MySuperSecretMysqlPass!',
    ], '/tmp/app_db.sql');

    Process::assertRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'mysqldump')
            && ! str_contains($command, 'MySuperSecretMysqlPass!')
            && ! str_contains($command, '--password')
            && ($process->environment['MYSQL_PWD'] ?? null) === 'MySuperSecretMysqlPass!';
    });

    Process::assertRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'mysql')
            && str_contains($command, '<')
            && ! str_contains($command, 'MySuperSecretMysqlPass!')
            && ! str_contains($command, '--password')
            && ($process->environment['MYSQL_PWD'] ?? null) === 'MySuperSecretMysqlPass!';
    });
});

it('passes SQL Server password via SQLCMDPASSWORD environment variable instead of -P flag', function () {
    Process::fake();

    $driver = new SqlSrvDriver;
    $config = [
        'db_host' => 'sql.internal',
        'db_name' => 'ERP_DB',
        'db_username' => 'sa',
        'db_password' => 'SqlSrvSecret#2026',
        'destinationpath' => '\\\\srv\\backups\\',
        'daily' => false,
    ];

    $driver->backup($config);
    $driver->restore($config, '\\\\srv\\backups\\ERP_DB.bak');
    $driver->verify($config, '\\\\srv\\backups\\ERP_DB.bak');

    Process::assertRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'BACKUP DATABASE')
            && ! str_contains($command, 'SqlSrvSecret#2026')
            && ! str_contains($command, ' -P ')
            && ($process->environment['SQLCMDPASSWORD'] ?? null) === 'SqlSrvSecret#2026';
    });

    Process::assertRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'RESTORE DATABASE')
            && ! str_contains($command, 'SqlSrvSecret#2026')
            && ! str_contains($command, ' -P ')
            && ($process->environment['SQLCMDPASSWORD'] ?? null) === 'SqlSrvSecret#2026';
    });

    Process::assertRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'RESTORE VERIFYONLY')
            && ! str_contains($command, 'SqlSrvSecret#2026')
            && ! str_contains($command, ' -P ')
            && ($process->environment['SQLCMDPASSWORD'] ?? null) === 'SqlSrvSecret#2026';
    });
});

it('passes SMB password via PASSWD environment variable instead of -U user%password', function () {
    config([
        'backup-database.smb_user' => 'backup_svc',
        'backup-database.smb_password' => 'SmbTopSecret!99',
    ]);

    Process::fake([
        '*' => Process::result(output: '', errorOutput: '', exitCode: 0),
    ]);

    $driver = new LinuxSmbDriver;
    $driver->listFiles('//10.0.0.5/backups/', '*.bak');
    $driver->deleteFile('//10.0.0.5/backups/old.bak');
    $driver->moveFile('//10.0.0.5/backups/a.bak', '//10.0.0.5/backups/trash/a.bak');

    Process::assertRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'smbclient')
            && ! str_contains($command, 'SmbTopSecret!99')
            && ! str_contains($command, 'backup_svc%')
            && ($process->environment['PASSWD'] ?? null) === 'SmbTopSecret!99';
    });
});

it('redacts CLI flags, connection strings, URI credentials, and configured passwords', function () {
    config([
        'backup-database.smb_password' => 'ConfiguredSmbPass',
        'database.connections.custom_conn' => [
            'password' => 'ConfiguredDbPass',
        ],
    ]);

    $sqlcmdTimeout = "The process \"'/opt/mssql-tools18/bin/sqlcmd' '-S' '10.0.0.1' '-U' 'sa' '-P' 'RawSqlPass123' '-C' '-b' '-Q' 'BACKUP DATABASE [ERP]'\" exceeded the timeout of 60 seconds.";
    $mysqldumpTimeout = "The process \"'mysqldump' '--user=root' '--password=RawMysqlPass456' '--host=127.0.0.1' 'app'\" exceeded the timeout of 60 seconds.";
    $smbTimeout = "The process \"'/usr/bin/smbclient' '//10.0.0.1/share' '-U' 'admin%RawSmbPass789' '-c' 'ls'\" exceeded the timeout of 60 seconds.";
    $connString = 'ODBC error: Server=db01;UID=sa;PWD=OdbcSecret!;Database=ERP; URL=mysql://root:UriSecret@127.0.0.1/app; extra=ConfiguredDbPass and ConfiguredSmbPass';

    $redactedSql = SensitiveDataRedactor::redact($sqlcmdTimeout);
    $redactedMysql = SensitiveDataRedactor::redact($mysqldumpTimeout);
    $redactedSmb = SensitiveDataRedactor::redact($smbTimeout);
    $redactedConn = SensitiveDataRedactor::redact($connString);

    expect($redactedSql)->not->toContain('RawSqlPass123')->toContain("-P '***'")
        ->and($redactedMysql)->not->toContain('RawMysqlPass456')->toContain("'--password=***'")
        ->and($redactedSmb)->not->toContain('RawSmbPass789')->toContain("-U 'admin%***'")
        ->and($redactedConn)
        ->not->toContain('OdbcSecret!')
        ->not->toContain('UriSecret')
        ->not->toContain('ConfiguredDbPass')
        ->not->toContain('ConfiguredSmbPass')
        ->toContain('PWD=***')
        ->toContain('mysql://root:***@127.0.0.1/app');
});

it('never exposes passwords in BackupFailedMail, BackupSummaryMail, or BackupSuccessMail HTML', function () {
    $rawLeak = "The process \"'/opt/mssql-tools18/bin/sqlcmd' '-S' '10.0.0.1' '-U' 'sa' '-P' 'LeakMeNot999' '-Q' 'BACKUP DATABASE [db]'\" exceeded the timeout of 60 seconds.";

    $failedMail = new BackupFailedMail([
        [
            'connection' => 'sqlsrv_prod',
            'status' => false,
            'file' => null,
            'message' => $rawLeak,
        ],
    ], [
        [
            'status' => false,
            'message' => "smbclient -U 'svc%SmbLeak888' failed",
        ],
    ]);

    $summaryMail = new BackupSummaryMail([
        [
            'connection' => 'mysql_prod',
            'status' => false,
            'file' => null,
            'message' => 'mysqldump --user=root --password=MysqlLeak777 failed',
        ],
    ]);

    $successMail = new BackupSuccessMail([
        [
            'connection' => 'mysql_prod',
            'file' => 'app.sql',
            'message' => 'Done with Password=SuccessLeak666;',
        ],
    ]);

    $failedHtml = $failedMail->render();
    $summaryHtml = $summaryMail->render();
    $successHtml = $successMail->render();

    expect($failedMail->errorMessage)->not->toContain('LeakMeNot999')
        ->and($failedHtml)->not->toContain('LeakMeNot999')->not->toContain('SmbLeak888')
        ->and($summaryHtml)->not->toContain('MysqlLeak777')
        ->and($successHtml)->not->toContain('SuccessLeak666');
});

it('sends a clean failure email without raw command line or password when a backup process times out', function () {
    Mail::fake();

    config([
        'mail.mailers.smtp.host' => 'smtp.example.com',
        'backup-database.notification_email' => 'ops@example.com',
        'backup-database.notifications.on_failure' => true,
        'backup-database.notifications.use_queue' => false,
        'backup-database.notifications.settings_path' => sys_get_temp_dir().'/backup-redaction-settings-'.uniqid().'.json',
        'backup-database.notifications.history_path' => sys_get_temp_dir().'/backup-redaction-history-'.uniqid().'.json',
        'backup-database.listconnections' => [
            [
                'connection' => 'sqlsrv_timeout',
                'destinationpath' => '/tmp/',
                'db_name' => 'BigDB',
                'daily' => false,
            ],
        ],
        'database.connections.sqlsrv_timeout' => [
            'driver' => 'sqlsrv',
            'host' => '10.0.0.10',
            'database' => 'BigDB',
            'username' => 'sa',
            'password' => 'UltraSecretTimeoutPass!',
        ],
    ]);

    Process::fake(function () {
        $symfonyProcess = new SymfonyProcess([
            '/opt/mssql-tools18/bin/sqlcmd',
            '-S', '10.0.0.10',
            '-U', 'sa',
            '-P', 'UltraSecretTimeoutPass!',
            '-Q', 'BACKUP DATABASE [BigDB]',
        ]);
        $symfonyProcess->setTimeout(60);

        throw new ProcessTimedOutException($symfonyProcess, ProcessTimedOutException::TYPE_GENERAL);
    });

    $service = new BackupDatabase;
    $results = $service->backup();

    expect($results[0]['status'])->toBeFalse()
        ->and($results[0]['message'])->not->toContain('UltraSecretTimeoutPass!')
        ->and($results[0]['message'])->not->toContain('BACKUP DATABASE')
        ->and($results[0]['message'])->toContain('Timeout');

    Mail::assertSent(BackupFailedMail::class, function (BackupFailedMail $mail) {
        $html = $mail->render();

        return ! str_contains($html, 'UltraSecretTimeoutPass!')
            && ! str_contains($html, 'BACKUP DATABASE')
            && str_contains($html, 'Timeout');
    });
});
