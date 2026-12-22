<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Command;

use Pinoox\PinxCli\Support\ConsoleEncoding;
use Pinoox\PinxCli\Support\PincoreRunner;
use Pinoox\PinxCli\Support\WorkspaceApp;
use Pinoox\PinxCli\Support\WorkspaceContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'workspace:dev',
    description: 'Start multiple related workspace apps together (unified gateway or per-app ports)',
    aliases: ['ws:dev'],
)]
final class WorkspaceDevCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Workspace directory')
            ->addOption('apps', null, InputOption::VALUE_REQUIRED, 'Comma-separated subset of app packages to run (defaults to all)')
            ->addOption('mode', 'm', InputOption::VALUE_REQUIRED, 'Routing mode: gateway (single origin with path routes) or ports (dedicated port per app)')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Bind host (defaults to pinx.workspace.json host or 127.0.0.1)')
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'Gateway port in gateway mode (defaults to pinx.workspace.json port or 8000)')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Local hostname for browser URLs')
            ->addOption('no-frontend', null, InputOption::VALUE_NONE, 'Start PHP server(s) only without Vite HMR')
            ->addOption('network', 'N', InputOption::VALUE_NONE, 'Bind servers on LAN (0.0.0.0)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print planned URLs and commands without starting servers')
            ->setHelp(<<<'HELP'
Starts multiple related Single-App projects together using `pinx.workspace.json`.

Modes:
  gateway  One shared PHP server (e.g. http://127.0.0.1:8000) routing every app by its
           configured route (/account, /developer, /market, ...) + parallel Vite HMR.
           Recommended for same-origin SSO cookies and relative cross-app URLs.
  ports    Starts each selected app on its own configured port (8001, 8002, 8003, ...)
           with automatic AppDevRegistry service discovery.

Examples:
  pinx ws:dev
  pinx ws:dev --apps=com_pinoox_account,com_pinoox_developer,com_pinoox_market
  pinx ws:dev --mode=ports --apps=com_pinoox_account,com_pinoox_developer
  pinx ws:dev --no-frontend
  pinx ws:dev --dry-run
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

        $topo = $workspace->sortTopological($packages);
        $ordered = $topo['order'];

        $modeOpt = strtolower(trim((string) ($input->getOption('mode') ?? '')));
        $mode = $modeOpt !== '' ? $modeOpt : $workspace->devMode;

        if (!in_array($mode, [WorkspaceContext::DEV_MODE_GATEWAY, WorkspaceContext::DEV_MODE_PORTS], true)) {
            $io->error(sprintf('Invalid --mode "%s". Use "gateway" or "ports".', $mode));

            return Command::FAILURE;
        }

        $hostOpt = trim((string) ($input->getOption('host') ?? ''));
        $host = (bool) $input->getOption('network')
            ? '0.0.0.0'
            : ($hostOpt !== '' ? $hostOpt : $workspace->host);
        $portOpt = $input->getOption('port');
        $gatewayPort = is_numeric($portOpt) && (int) $portOpt > 0 ? (int) $portOpt : $workspace->port;
        $domainOpt = trim((string) ($input->getOption('domain') ?? ''));
        $domain = $domainOpt !== '' ? $domainOpt : $workspace->domain;
        $noFrontend = (bool) $input->getOption('no-frontend');
        $dryRun = (bool) $input->getOption('dry-run');

        if ($mode === WorkspaceContext::DEV_MODE_GATEWAY) {
            return $this->runGatewayMode($io, $output, $workspace, $ordered, $host, $gatewayPort, $domain, $noFrontend, $dryRun);
        }

        return $this->runPortsMode($io, $output, $workspace, $ordered, $host, $noFrontend, $dryRun);
    }

    /**
     * @param list<string> $packages
     */
    private function runGatewayMode(
        SymfonyStyle $io,
        OutputInterface $output,
        WorkspaceContext $workspace,
        array $packages,
        string $host,
        int $port,
        ?string $domain,
        bool $noFrontend,
        bool $dryRun,
    ): int {
        $io->title(sprintf('Pinoox Workspace Dev — Gateway Mode (%d app(s))', count($packages)));

        $rows = [];
        $vitePackages = [];
        foreach ($packages as $pkg) {
            $app = $workspace->apps[$pkg];
            $hasVite = !$noFrontend && $app->hasThemePackageJson;
            if ($hasVite) {
                $vitePackages[] = $pkg;
            }

            $rows[] = [
                $pkg,
                $app->defaultRoute(),
                $app->gatewayUrl($host, $port, $domain),
                $hasVite ? ($app->vitePort !== null ? 'HMR :' . $app->vitePort : 'HMR (auto)') : ($noFrontend ? 'disabled' : 'twig/static'),
            ];
        }

        $io->table(['Package', 'Route', 'Local URL', 'Frontend'], $rows);

        if ($dryRun) {
            $io->note(sprintf(
                'Dry-run: would start shared gateway on http://%s:%d with %s',
                $host,
                $port,
                $vitePackages !== [] ? 'Vite HMR for ' . implode(', ', $vitePackages) : 'PHP serve only',
            ));

            return Command::SUCCESS;
        }

        try {
            $hostDir = $workspace->syncRuntimeHost($packages);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $runner = new PincoreRunner($hostDir);

        if ($vitePackages === []) {
            $args = [
                'serve',
                '--host=' . $host,
                '--port=' . $port,
            ];
            if ($domain !== null && $domain !== '') {
                $args[] = '--domain=' . $domain;
            }

            return $runner->run($args, $output, [
                'PINOOX_VITE_HMR' => '0',
                'SERVER_APP' => '',
                'PINOOX_SERVE_APP' => '',
            ]) === 0
                ? Command::SUCCESS
                : Command::FAILURE;
        }

        $args = [
            'fe',
            'dev:apps',
            '--apps=' . implode(',', $vitePackages),
            '--serve-app=platform',
            '--serve-host=' . $host,
            '--serve-port=' . $port,
        ];
        if ($domain !== null && $domain !== '') {
            $args[] = '--serve-domain=' . $domain;
        }

        return $runner->run($args, $output, [
            'PINOOX_VITE_HMR' => '1',
            'SERVER_APP' => '',
            'PINOOX_SERVE_APP' => '',
        ]) === 0
            ? Command::SUCCESS
            : Command::FAILURE;
    }

    /**
     * @param list<string> $packages
     */
    private function runPortsMode(
        SymfonyStyle $io,
        OutputInterface $output,
        WorkspaceContext $workspace,
        array $packages,
        string $host,
        bool $noFrontend,
        bool $dryRun,
    ): int {
        $io->title(sprintf('Pinoox Workspace Dev — Per-App Ports Mode (%d app(s))', count($packages)));

        $pinxBin = dirname(__DIR__, 2) . '/bin/pinx';
        $plans = [];
        $rows = [];

        foreach ($packages as $index => $pkg) {
            $app = $workspace->apps[$pkg];
            $appPort = $workspace->portForApp($app, $index);
            $withFrontend = !$noFrontend && $app->hasThemePackageJson;

            $pincoreBin = null;
            try {
                $pincoreBin = (new PincoreRunner($app->path))->binary();
            } catch (\Throwable) {
                $pincoreBin = null;
            }

            if ($pincoreBin !== null) {
                if (!$withFrontend) {
                    $cmd = [PHP_BINARY, $pincoreBin, 'serve', '--host=' . $host, '--port=' . $appPort];
                    if ($app->domain !== null && $app->domain !== '') {
                        $cmd[] = '--domain=' . $app->domain;
                    }
                } else {
                    $cmd = [PHP_BINARY, $pincoreBin, 'fe', $app->package, 'dev', '--serve-app=platform', '--serve-host=' . $host, '--serve-port=' . $appPort];
                    if ($app->domain !== null && $app->domain !== '') {
                        $cmd[] = '--serve-domain=' . $app->domain;
                    }
                }
            } else {
                $cmd = [PHP_BINARY, $pinxBin, 'dev', '--host=' . $host, '--port=' . $appPort];
                if (!$withFrontend) {
                    $cmd[] = '--no-frontend';
                }
                if ($app->domain !== null && $app->domain !== '') {
                    $cmd[] = '--domain=' . $app->domain;
                }
            }

            $plans[] = [
                'app' => $app,
                'port' => $appPort,
                'withFrontend' => $withFrontend,
                'cmd' => $cmd,
            ];

            $rows[] = [
                $pkg,
                (string) $appPort,
                $app->portUrl($host, $appPort),
                !$withFrontend ? 'PHP only' : 'PHP + Vite HMR',
            ];
        }

        $io->table(['Package', 'Port', 'Local URL', 'Mode'], $rows);

        if ($dryRun) {
            foreach ($plans as $plan) {
                $io->writeln(sprintf('  [%s] %s', $plan['app']->package, implode(' ', $plan['cmd'])));
            }

            return Command::SUCCESS;
        }

        /** @var array<string, Process> $processes */
        $processes = [];
        $stopAll = static function () use (&$processes): void {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(3);
                }
            }
        };

        register_shutdown_function($stopAll);

        $colors = ['cyan', 'green', 'yellow', 'magenta', 'blue'];
        foreach ($plans as $index => $plan) {
            /** @var WorkspaceApp $app */
            $app = $plan['app'];
            $env = array_merge($_ENV, [
                'PINOOX_BASE_PATH' => $app->path,
                'PINOOX_VITE_HMR' => $plan['withFrontend'] ? '1' : '0',
                'SERVER_APP' => '',
                'PINOOX_SERVE_APP' => '',
            ], ConsoleEncoding::processEnv());

            $process = new Process($plan['cmd'], $app->path, $env, null, null);
            $color = $colors[$index % count($colors)];
            $short = $app->package;
            $process->start(static function (string $type, string $buffer) use ($output, $short, $color): void {
                ConsoleEncoding::ensureUtf8();
                foreach (preg_split('/\r\n|\r|\n/', $buffer) ?: [] as $line) {
                    if ($line === '') {
                        continue;
                    }
                    $output->writeln(sprintf('<fg=%s>[%s]</> %s', $color, $short, $line));
                }
            });

            $processes[$app->package] = $process;
        }

        $io->note('Press Ctrl+C to stop all running workspace servers.');

        $exitCode = Command::SUCCESS;
        while ($processes !== []) {
            $anyRunning = false;
            foreach ($processes as $pkg => $process) {
                if ($process->isRunning()) {
                    $anyRunning = true;
                    continue;
                }

                $code = (int) ($process->getExitCode() ?? 0);
                if ($code !== 0) {
                    $exitCode = Command::FAILURE;
                    $io->warning(sprintf('%s exited with code %d.', $pkg, $code));
                }
                unset($processes[$pkg]);
            }

            if (!$anyRunning) {
                break;
            }

            usleep(150_000);
        }

        return $exitCode;
    }
}
