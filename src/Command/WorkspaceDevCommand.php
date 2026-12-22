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
    /** @var list<string> */
    private const APP_COLORS = ['cyan', 'green', 'yellow', 'magenta', 'blue'];

    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Workspace directory')
            ->addOption('apps', null, InputOption::VALUE_REQUIRED, 'Comma-separated subset of app packages to run (defaults to all)')
            ->addOption('mode', 'm', InputOption::VALUE_REQUIRED, 'Routing mode: gateway (single origin with path routes) or ports (dedicated port per app)')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Bind host (defaults to pinx.workspace.json host or 127.0.0.1)')
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'Gateway port in gateway mode (defaults to pinx.workspace.json port or 8000)')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Local hostname for browser URLs')
            ->addOption('install', null, InputOption::VALUE_NONE, 'Automatically install missing frontend dependencies (node_modules) before starting')
            ->addOption('no-frontend', null, InputOption::VALUE_NONE, 'Start PHP server(s) only without Vite HMR')
            ->addOption('verbose-vite', null, InputOption::VALUE_NONE, 'Show full Vite dev server output')
            ->addOption('network', 'N', InputOption::VALUE_NONE, 'Bind servers on LAN (0.0.0.0)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print planned URLs and commands without starting servers')
            ->setHelp(<<<'HELP'
Starts multiple related Single-App projects together using `pinx.workspace.json`.

Modes:
  gateway  One shared PHP server (e.g. http://127.0.0.1:8000) routing every app by its
           configured route (/account, /developer, /market, ...) + parallel Vite HMR.
           Recommended for same-origin SSO cookies and relative cross-app URLs.
  ports    Starts each selected app on its own configured port (8001, 8002, 8003, ...)
           with sibling routing and AppDevRegistry discovery.

Examples:
  pinx ws:dev
  pinx ws:dev --apps=com_pinoox_account,com_pinoox_developer,com_pinoox_market
  pinx ws:dev --apps=com_pinoox_account,com_pinoox_developer,com_pinoox_market --install
  pinx ws:dev --mode=ports --apps=com_pinoox_account,com_pinoox_developer
  pinx ws:dev --no-frontend
  pinx ws:dev --verbose-vite
  pinx ws:dev --dry-run
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ConsoleEncoding::ensureUtf8();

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
        $install = (bool) $input->getOption('install');
        $noFrontend = (bool) $input->getOption('no-frontend');
        $verboseVite = (bool) $input->getOption('verbose-vite');
        $dryRun = (bool) $input->getOption('dry-run');

        if ($mode === WorkspaceContext::DEV_MODE_GATEWAY) {
            return $this->runGatewayMode(
                $io,
                $output,
                $workspace,
                $ordered,
                $host,
                $gatewayPort,
                $domain,
                $install,
                $noFrontend,
                $verboseVite,
                $dryRun,
            );
        }

        return $this->runPortsMode(
            $io,
            $output,
            $workspace,
            $ordered,
            $host,
            $install,
            $noFrontend,
            $verboseVite,
            $dryRun,
        );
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
        bool $install,
        bool $noFrontend,
        bool $verboseVite,
        bool $dryRun,
    ): int {
        $displayHost = ($domain !== null && trim($domain) !== '')
            ? trim($domain)
            : (($host === '0.0.0.0' || $host === '[::]') ? '127.0.0.1' : $host);
        $gatewayOrigin = ($port === 80) ? 'http://' . $displayHost : 'http://' . $displayHost . ':' . $port;

        $this->renderHeader(
            $output,
            $workspace,
            'gateway',
            $packages,
            [
                'Gateway' => '<fg=cyan;options=bold>' . $gatewayOrigin . '</>',
                'Inspector' => '<fg=magenta>' . $gatewayOrigin . '/~inspector</>',
                'Database' => '<fg=gray>' . $this->databaseSummary($workspace) . '</>',
            ],
        );

        $rows = [];
        $vitePackages = [];
        /** @var list<WorkspaceApp> $missingDeps */
        $missingDeps = [];
        /** @var list<string> $vitePortPairs */
        $vitePortPairs = [];

        foreach ($packages as $index => $pkg) {
            $app = $workspace->apps[$pkg];
            $color = self::APP_COLORS[$index % count(self::APP_COLORS)];
            $hasVite = !$noFrontend && $app->hasThemePackageJson;
            $hasNodeModules = $hasVite && $app->hasThemeNodeModules();

            if ($hasVite) {
                $vitePackages[] = $pkg;
                if (!$hasNodeModules) {
                    $missingDeps[] = $app;
                }
                if ($app->vitePort !== null && $app->vitePort > 0) {
                    $vitePortPairs[] = $pkg . ':' . $app->vitePort;
                }
            }

            $rows[] = [
                'dotColor' => $color,
                'app' => $pkg,
                'col2' => $app->defaultRoute(),
                'url' => $app->gatewayUrl($host, $port, $domain),
                'frontend' => $this->formatFrontendCell($app, $hasVite, $hasNodeModules, $noFrontend, $install),
            ];
        }

        $this->renderAppGrid($output, ['App', 'Route', 'Local URL', 'Frontend'], $rows);

        if ($dryRun) {
            $output->writeln(sprintf(
                '  <fg=gray>Dry-run: would start gateway on</> <fg=cyan>%s</> <fg=gray>with %s.</>',
                $gatewayOrigin,
                $vitePackages !== [] ? 'Vite HMR for ' . implode(', ', $vitePackages) : 'PHP server only',
            ));
            $output->writeln('');

            return Command::SUCCESS;
        }

        if ($missingDeps !== [] && !$install) {
            $this->renderMissingNodeModulesBlock($output, $missingDeps, $packages, WorkspaceContext::DEV_MODE_GATEWAY);

            return Command::FAILURE;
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

            $output->writeln(sprintf(
                '  <fg=gray>Starting PHP gateway on</> <fg=cyan>%s</> <fg=gray>(no frontend HMR)...</>',
                $gatewayOrigin,
            ));
            $output->writeln('');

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
        if ($install) {
            $args[] = '--install';
        }
        if ($verboseVite) {
            $args[] = '--verbose-vite';
        }

        $extraEnv = [
            'PINOOX_VITE_HMR' => '1',
            'PINOOX_DEV_COMPACT_BANNER' => '1',
            'SERVER_APP' => '',
            'PINOOX_SERVE_APP' => '',
        ];
        if ($vitePortPairs !== []) {
            $extraEnv['PINOOX_VITE_PORTS'] = implode(',', $vitePortPairs);
        }
        if ($verboseVite) {
            $extraEnv['PINOOX_VERBOSE_VITE'] = '1';
        }

        return $runner->run($args, $output, $extraEnv) === 0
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
        bool $install,
        bool $noFrontend,
        bool $verboseVite,
        bool $dryRun,
    ): int {
        $this->renderHeader(
            $output,
            $workspace,
            'ports',
            $packages,
            [
                'Bind Host' => '<fg=cyan>' . $host . '</>',
                'Database' => '<fg=gray>' . $this->databaseSummary($workspace) . '</>',
            ],
        );

        $pinxBin = dirname(__DIR__, 2) . '/bin/pinx';
        $plans = [];
        $rows = [];
        /** @var list<WorkspaceApp> $missingDeps */
        $missingDeps = [];

        foreach ($packages as $index => $pkg) {
            $app = $workspace->apps[$pkg];
            $color = self::APP_COLORS[$index % count(self::APP_COLORS)];
            $appPort = $workspace->portForApp($app, $index);
            $withFrontend = !$noFrontend && $app->hasThemePackageJson;
            $hasNodeModules = $withFrontend && $app->hasThemeNodeModules();

            if ($withFrontend && !$hasNodeModules) {
                $missingDeps[] = $app;
            }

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
                    if ($verboseVite) {
                        $cmd[] = '--verbose-vite';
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
                'color' => $color,
                'withFrontend' => $withFrontend,
                'cmd' => $cmd,
            ];

            $rows[] = [
                'dotColor' => $color,
                'app' => $pkg,
                'col2' => ':' . $appPort,
                'url' => $app->portUrl($host, $appPort),
                'frontend' => $this->formatFrontendCell($app, $withFrontend, $hasNodeModules, $noFrontend, $install),
            ];
        }

        $this->renderAppGrid($output, ['App', 'Port', 'Local URL', 'Frontend'], $rows);

        if ($dryRun) {
            foreach ($plans as $plan) {
                $output->writeln(sprintf(
                    '  <fg=%s>[%s]</> <fg=gray>%s</>',
                    $plan['color'],
                    $plan['app']->shortName(),
                    implode(' ', $plan['cmd']),
                ));
            }
            $output->writeln('');

            return Command::SUCCESS;
        }

        if ($missingDeps !== [] && !$install) {
            $this->renderMissingNodeModulesBlock($output, $missingDeps, $packages, WorkspaceContext::DEV_MODE_PORTS);

            return Command::FAILURE;
        }

        if ($missingDeps !== [] && $install) {
            foreach ($missingDeps as $app) {
                $output->writeln(sprintf(
                    '  <fg=cyan>%s</> Installing frontend dependencies for <fg=white;options=bold>%s</> <fg=gray>(theme/%s)</>...',
                    $this->arrowIcon(),
                    $app->package,
                    $app->theme ?? 'default',
                ));
                $installCode = (new PincoreRunner($app->path))->run(['fe', $app->package, 'install'], $output);
                if ($installCode !== 0) {
                    $io->error(sprintf('Failed to install frontend dependencies for %s (exit %d).', $app->package, $installCode));

                    return Command::FAILURE;
                }
            }
            $output->writeln('');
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

        $output->writeln(sprintf('  <fg=gray>Starting %d app server(s)...</>', count($plans)));

        foreach ($plans as $plan) {
            /** @var WorkspaceApp $app */
            $app = $plan['app'];
            $env = array_merge($_ENV, [
                'PINOOX_BASE_PATH' => $app->path,
                'PINOOX_VITE_HMR' => $plan['withFrontend'] ? '1' : '0',
                'PINOOX_DEV_COMPACT_BANNER' => '1',
                'SERVER_APP' => '',
                'PINOOX_SERVE_APP' => '',
            ], ConsoleEncoding::processEnv());

            if ($app->vitePort !== null && $app->vitePort > 0) {
                $env['PINOOX_VITE_PORTS'] = $app->package . ':' . $app->vitePort;
            }
            if ($verboseVite) {
                $env['PINOOX_VERBOSE_VITE'] = '1';
            }

            $process = new Process($plan['cmd'], $app->path, $env, null, null);
            $color = $plan['color'];
            $tag = str_pad('[' . $app->shortName() . ']', 13);
            $process->start(static function (string $type, string $buffer) use ($output, $tag, $color): void {
                ConsoleEncoding::ensureUtf8();
                foreach (preg_split('/\r\n|\r|\n/', $buffer) ?: [] as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '') {
                        continue;
                    }
                    $output->writeln(sprintf('  <fg=%s;options=bold>%s</> %s', $color, $tag, $trimmed));
                }
            });

            $processes[$app->package] = $process;
        }

        $output->writeln('  <fg=gray>Press Ctrl+C to stop all running workspace servers.</>');
        $output->writeln('');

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
                    $output->writeln(sprintf('  <fg=red>%s [%s] exited with code %d.</>', $this->errIcon(), $pkg, $code));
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

    /**
     * @param list<string> $selectedPackages
     * @param array<string, string> $meta
     */
    private function renderHeader(
        OutputInterface $output,
        WorkspaceContext $workspace,
        string $mode,
        array $selectedPackages,
        array $meta,
    ): void {
        $dot = $this->sepDot();
        $workspaceName = $workspace->name ?? basename($workspace->root);
        $totalApps = count($workspace->apps);
        $shortList = array_map(
            static fn (string $pkg): string => $workspace->apps[$pkg]->shortName(),
            $selectedPackages,
        );

        $output->writeln('');
        $output->writeln(sprintf(
            '  <bg=cyan;fg=black;options=bold> PINX WORKSPACE </>  <fg=white;options=bold>%s</> <fg=gray>%s %s mode</>',
            $workspaceName,
            $dot,
            $mode,
        ));
        $output->writeln('');

        foreach ($meta as $label => $value) {
            $output->writeln(sprintf('  <fg=gray>%s</>  %s', str_pad($label, 10), $value));
        }

        $output->writeln(sprintf(
            '  <fg=gray>%s</>  <fg=white>%d</> <fg=gray>of %d (%s)</>',
            str_pad('Apps', 10),
            count($selectedPackages),
            $totalApps,
            implode(', ', $shortList),
        ));
        $output->writeln('');
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: string} $headers
     * @param list<array{dotColor: string, app: string, col2: string, url: string, frontend: array{plain: string, formatted: string}}> $rows
     */
    private function renderAppGrid(OutputInterface $output, array $headers, array $rows): void
    {
        $w0 = max(strlen($headers[0]), ...array_map(static fn (array $r): int => strlen($r['app']) + 2, $rows));
        $w1 = max(strlen($headers[1]), ...array_map(static fn (array $r): int => strlen($r['col2']), $rows));
        $w2 = max(strlen($headers[2]), ...array_map(static fn (array $r): int => strlen($r['url']), $rows));
        $w3 = max(strlen($headers[3]), ...array_map(static fn (array $r): int => mb_strlen($r['frontend']['plain']), $rows));

        $ruleChar = $this->isAsciiUi() ? '-' : '─';
        $bullet = $this->isAsciiUi() ? '*' : '●';

        $output->writeln(sprintf(
            '  <fg=gray>%s  %s  %s  %s</>',
            str_pad($headers[0], $w0),
            str_pad($headers[1], $w1),
            str_pad($headers[2], $w2),
            $headers[3],
        ));
        $output->writeln(sprintf(
            '  <fg=gray>%s  %s  %s  %s</>',
            str_repeat($ruleChar, $w0),
            str_repeat($ruleChar, $w1),
            str_repeat($ruleChar, $w2),
            str_repeat($ruleChar, $w3),
        ));

        foreach ($rows as $row) {
            $appPad = str_repeat(' ', max(0, $w0 - (strlen($row['app']) + 2)));
            $col2Pad = str_repeat(' ', max(0, $w1 - strlen($row['col2'])));
            $urlPad = str_repeat(' ', max(0, $w2 - strlen($row['url'])));

            $output->writeln(sprintf(
                '  <fg=%s>%s</> <fg=white;options=bold>%s</>%s  <fg=yellow>%s</>%s  <fg=cyan>%s</>%s  %s',
                $row['dotColor'],
                $bullet,
                $row['app'],
                $appPad,
                $row['col2'],
                $col2Pad,
                $row['url'],
                $urlPad,
                $row['frontend']['formatted'],
            ));
        }

        $output->writeln('');
    }

    /**
     * @return array{plain: string, formatted: string}
     */
    private function formatFrontendCell(
        WorkspaceApp $app,
        bool $withVite,
        bool $hasNodeModules,
        bool $noFrontend,
        bool $willInstall,
    ): array {
        if ($noFrontend) {
            return [
                'plain' => 'php only',
                'formatted' => '<fg=gray>php only</>',
            ];
        }

        if (!$withVite) {
            return [
                'plain' => 'twig / static',
                'formatted' => '<fg=gray>twig / static</>',
            ];
        }

        $portText = $app->vitePort !== null ? ' :' . $app->vitePort : '';
        $themeText = $app->theme !== null && $app->theme !== '' ? ' (' . $app->theme . ')' : '';
        $dot = $this->sepDot();

        if ($hasNodeModules) {
            $icon = $this->okIcon();
            $plain = sprintf('vite%s%s %s', $portText, $themeText, $icon);

            return [
                'plain' => $plain,
                'formatted' => sprintf(
                    '<fg=magenta>vite%s</><fg=gray>%s</> <fg=green>%s</>',
                    $portText,
                    $themeText,
                    $icon,
                ),
            ];
        }

        if ($willInstall) {
            $plain = sprintf('vite%s%s %s will install', $portText, $themeText, $dot);

            return [
                'plain' => $plain,
                'formatted' => sprintf(
                    '<fg=magenta>vite%s</><fg=gray>%s</> <fg=cyan>%s will install</>',
                    $portText,
                    $themeText,
                    $dot,
                ),
            ];
        }

        $plain = sprintf('vite%s%s %s missing node_modules', $portText, $themeText, $dot);

        return [
            'plain' => $plain,
            'formatted' => sprintf(
                '<fg=magenta>vite%s</><fg=gray>%s</> <fg=yellow>%s missing node_modules</>',
                $portText,
                $themeText,
                $dot,
            ),
        ];
    }

    /**
     * @param list<WorkspaceApp> $missingDeps
     * @param list<string> $selectedPackages
     */
    private function renderMissingNodeModulesBlock(
        OutputInterface $output,
        array $missingDeps,
        array $selectedPackages,
        string $mode,
    ): void {
        $arrow = $this->arrowIcon();
        $appsFlag = '--apps=' . implode(',', $selectedPackages);
        $modeFlag = $mode === WorkspaceContext::DEV_MODE_PORTS ? ' --mode=ports' : '';

        $output->writeln(sprintf(
            '  <fg=red;options=bold>%s Frontend dependencies (node_modules) are not installed for %d app(s):</>',
            $this->errIcon(),
            count($missingDeps),
        ));

        foreach ($missingDeps as $app) {
            $output->writeln(sprintf(
                '    <fg=red>-</> <fg=white;options=bold>%s</> <fg=gray>(%s/theme/%s)</>',
                $app->package,
                basename($app->path),
                $app->theme ?? 'default',
            ));
        }

        $output->writeln('');
        $output->writeln('  <fg=cyan;options=bold>How to fix:</>');
        $output->writeln(sprintf(
            '    <fg=green>%s</> Install & start now:   <fg=yellow>pinx ws:dev%s %s --install</>',
            $arrow,
            $modeFlag,
            $appsFlag,
        ));
        $output->writeln(sprintf(
            '    <fg=green>%s</> Install all themes:    <fg=yellow>pinx ws:run -- fe:install</>',
            $arrow,
        ));
        $output->writeln(sprintf(
            '    <fg=green>%s</> Run PHP only (no HMR): <fg=yellow>pinx ws:dev%s %s --no-frontend</>',
            $arrow,
            $modeFlag,
            $appsFlag,
        ));
        $output->writeln('');
    }

    private function databaseSummary(WorkspaceContext $workspace): string
    {
        $conn = $workspace->sharedEnv['DB_CONNECTION'] ?? 'devdb';
        if ($conn === 'devdb') {
            $path = $workspace->sharedEnv['DEVDB_PATH'] ?? '.pinx-workspace/storage/devdb';

            return $path . ' (shared DevDB)';
        }

        return $conn;
    }

    private function isAsciiUi(): bool
    {
        return ConsoleEncoding::prefersAsciiUi();
    }

    private function okIcon(): string
    {
        return $this->isAsciiUi() ? 'OK' : '✓';
    }

    private function errIcon(): string
    {
        return $this->isAsciiUi() ? 'ERR' : '✗';
    }

    private function arrowIcon(): string
    {
        return $this->isAsciiUi() ? '>' : '▸';
    }

    private function sepDot(): string
    {
        return $this->isAsciiUi() ? '-' : '·';
    }
}
