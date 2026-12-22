<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Command;

use Pinoox\PinxCli\Support\ProjectScaffolder;
use Pinoox\PinxCli\Support\SingleAppRepairer;
use Pinoox\PinxCli\Support\WorkspaceApp;
use Pinoox\PinxCli\Support\WorkspaceContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'workspace:sync',
    description: 'Sync single-app infrastructure, sibling app links, and gateway runtime across a workspace',
    aliases: ['ws:sync'],
)]
final class WorkspaceSyncCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Workspace directory to sync')
            ->addOption('apps', null, InputOption::VALUE_REQUIRED, 'Comma-separated subset of packages to sync')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing Pinx support files')
            ->addOption('force-env', null, InputOption::VALUE_NONE, 'Overwrite shared_env keys inside existing app .env files')
            ->addOption('no-sibling-routes', null, InputOption::VALUE_NONE, 'Do not add sibling routes to each app platform/app-router.config.php')
            ->setHelp(<<<'HELP'
Ensures every app in the workspace has clean Single-App (pinx) infrastructure,
links sibling workspace apps in each app's platform/apps.config.php for cross-app
autoloading & transport, seeds missing shared_env keys, and updates the local
`.pinx-workspace/` gateway host runtime.

Examples:
  pinx ws:sync
  pinx ws:sync --apps=com_app_a,com_app_b
  pinx ws:sync --force
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = $input->getOption('path');
        $workspace = WorkspaceContext::find(is_string($path) && trim($path) !== '' ? trim($path) : null);

        if ($workspace === null) {
            $io->error('No multi-app workspace was found from the current directory.');

            return Command::FAILURE;
        }

        try {
            $appsOption = $input->getOption('apps');
            $packages = $workspace->filterPackages(is_string($appsOption) ? $appsOption : null);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $overwrite = (bool) $input->getOption('force');
        $forceEnv = (bool) $input->getOption('force-env');
        $withSiblingRoutes = !(bool) $input->getOption('no-sibling-routes');
        $repairer = new SingleAppRepairer();

        $io->title(sprintf('Workspace Sync (%d app(s))', count($packages)));

        $rows = [];
        foreach ($packages as $pkg) {
            $app = $workspace->apps[$pkg];
            $changed = $repairer->sync(
                projectRoot: $app->path,
                package: $app->package,
                displayName: $app->name,
                overwrite: $overwrite,
                output: $output,
            );

            // Ensure runtime storage directories exist
            foreach (ProjectScaffolder::runtimeDirectories() as $relDir) {
                $abs = $app->path . '/' . $relDir;
                if (!is_dir($abs)) {
                    mkdir($abs, 0777, true);
                }
            }

            // Link sibling workspace apps in platform/apps.config.php
            $this->writeSiblingAppsConfig($workspace, $app);
            if (!in_array('platform/apps.config.php', $changed, true)) {
                $changed[] = 'platform/apps.config.php';
            }

            // Configure platform/app-router.config.php (self at '/' + sibling non-root routes)
            $this->writeAppRouterConfig($workspace, $app, $withSiblingRoutes);
            if (!in_array('platform/app-router.config.php', $changed, true)) {
                $changed[] = 'platform/app-router.config.php';
            }

            // Seed shared_env defaults into .env
            $envSynced = $this->syncAppEnv($workspace, $app, $forceEnv);
            if ($envSynced) {
                $changed[] = '.env';
            }

            $rows[] = [
                $app->package,
                $app->defaultRoute(),
                (string) ($app->port ?? '-'),
                $changed !== [] ? implode(', ', $changed) : 'up to date',
            ];
        }

        $io->table(['Package', 'Route', 'Port', 'Synced'], $rows);

        if ($workspace->findVendorHostApp() !== null) {
            $hostDir = $workspace->syncRuntimeHost();
            $io->note('Gateway runtime refreshed at: ' . $hostDir);
        } else {
            $io->note('Run `composer install` inside workspace apps, then run `pinx ws:sync` or `pinx ws:dev` to activate the gateway runtime.');
        }

        $io->success('Workspace sync complete.');

        return Command::SUCCESS;
    }

    private function writeSiblingAppsConfig(WorkspaceContext $workspace, WorkspaceApp $current): void
    {
        $lines = [
            sprintf("        '%s' => '~',", addslashes($current->package)),
        ];

        foreach ($workspace->apps as $pkg => $sibling) {
            if ($pkg === $current->package) {
                continue;
            }

            $rel = $workspace->relativePathFromRoot($sibling->path);
            $lines[] = sprintf("        '%s' => dirname(__DIR__, 2) . '/%s',", addslashes($pkg), addslashes($rel));
        }

        $contents = "<?php\n\nreturn [\n    'packages' => [\n" . implode("\n", $lines) . "\n    ],\n];\n";
        $target = $current->path . '/platform/apps.config.php';
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        file_put_contents($target, $contents);
    }

    private function writeAppRouterConfig(WorkspaceContext $workspace, WorkspaceApp $current, bool $withSiblingRoutes): void
    {
        $routes = [];

        if ($withSiblingRoutes) {
            foreach ($workspace->apps as $pkg => $sibling) {
                if ($pkg === $current->package) {
                    continue;
                }

                $route = $sibling->defaultRoute();
                if ($route !== '/') {
                    $routes[$route] = $pkg;
                }
            }
        }

        uksort($routes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
        $routes['/'] = $current->package;

        $lines = [];
        foreach ($routes as $route => $pkg) {
            $lines[] = sprintf("    '%s' => '%s',", addslashes($route), addslashes($pkg));
        }

        $contents = "<?php\n\nreturn [\n" . implode("\n", $lines) . "\n];\n";
        $target = $current->path . '/platform/app-router.config.php';
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        file_put_contents($target, $contents);
    }

    private function syncAppEnv(WorkspaceContext $workspace, WorkspaceApp $app, bool $forceEnv): bool
    {
        $envFile = $app->path . '/.env';
        $desired = array_merge([
            'APP_ENV' => 'development',
            'DB_CONNECTION' => 'devdb',
            'PINX_PACKAGE' => $app->package,
            'SERVER_APP' => $app->package,
            'PINOOX_PROJECT_CONFIG_PATH' => 'platform',
            'PINOOX_PROJECT_REGISTRY_PATH' => 'platform/apps.config.php',
        ], $workspace->sharedEnv);

        if ($app->port !== null && $app->port > 0) {
            $desired['SERVER_PORT'] = (string) $app->port;
        }

        if (($desired['DB_CONNECTION'] ?? '') === 'devdb' && empty($desired['DEVDB_PATH'])) {
            $desired['DEVDB_PATH'] = $workspace->sharedDevDbPath();
        }

        $existingLines = is_file($envFile) ? (file($envFile, FILE_IGNORE_NEW_LINES) ?: []) : [];
        $existingKeys = [];
        $updated = [];
        $changed = !is_file($envFile);

        foreach ($existingLines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && !str_starts_with($trimmed, '#') && str_contains($trimmed, '=')) {
                [$k] = explode('=', $trimmed, 2);
                $k = trim($k);
                $existingKeys[$k] = true;

                if ($forceEnv && array_key_exists($k, $desired)) {
                    $newLine = $k . '=' . $desired[$k];
                    if ($line !== $newLine) {
                        $changed = true;
                    }
                    $updated[] = $newLine;
                    continue;
                }
            }

            $updated[] = $line;
        }

        foreach ($desired as $k => $v) {
            if (!isset($existingKeys[$k])) {
                $updated[] = $k . '=' . $v;
                $changed = true;
            }
        }

        if ($changed) {
            file_put_contents($envFile, implode(PHP_EOL, $updated) . PHP_EOL);
        }

        return $changed;
    }
}
