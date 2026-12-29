<?php
declare(strict_types=1);
namespace App\Service;

/**
 * Runs the real Doctrine Migrations console commands in a subprocess, the
 * same commands an operator would run in a deploy. Used by the demo UI and
 * by the functional tests to prove migrate up/down for real.
 */
final class MigrationRunner
{
    public const BASELINE = 'DoctrineMigrations\\Version20260101000001';
    public const EXPAND = 'DoctrineMigrations\\Version20260101000002';
    public const CONTRACT = 'DoctrineMigrations\\Version20260101000003';

    public function __construct(
        private string $projectDir,
        private string $environment,
        private string $databaseUrl,
    ) {}

    /** @return array{command:string,exitCode:int,output:string} */
    public function migrateTo(string $version): array
    {
        return $this->run(['doctrine:migrations:migrate', $version, '--no-interaction', '--allow-no-migration']);
    }

    /** @return array{command:string,exitCode:int,output:string} */
    public function migrateLatest(): array
    {
        return $this->run(['doctrine:migrations:migrate', '--no-interaction', '--allow-no-migration']);
    }

    /** @param list<string> $args @return array{command:string,exitCode:int,output:string} */
    private function run(array $args): array
    {
        $command = array_merge([PHP_BINARY, $this->projectDir.'/bin/console'], $args);
        $env = array_merge(getenv() ?: [], [
            'APP_ENV' => $this->environment,
            'DATABASE_URL' => $this->databaseUrl,
        ]);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->projectDir, $env);
        if (!\is_resource($process)) {
            throw new \RuntimeException('Could not start the migrations console process.');
        }
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        return [
            'command' => 'php bin/console '.implode(' ', $args),
            'exitCode' => $exitCode,
            'output' => trim($output),
        ];
    }
}
