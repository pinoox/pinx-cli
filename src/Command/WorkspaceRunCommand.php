<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Command;

use Pinoox\PinxCli\Support\ConsoleEncoding;
use Pinoox\PinxCli\Support\PlatformCommandArguments;
use Pinoox\PinxCli\Support\WorkspaceApp;
use Pinoox\PinxCli\Support\WorkspaceContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'workspace:run',
    description: 'Run a command across workspace apps in topological dependency order',
    aliases: ['ws:run'],
)]
final class WorkspaceRunCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('cmd', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Command and arguments to run for each app (use -- before flags)')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Workspace or platform directory')
            ->addOption('apps', null, InputOption::VALUE_REQUIRED, 'Comma-separated subset of packages')
            ->addOption('reverse', null, InputOption::VALUE_NONE, 'Run in reverse dependency order (useful for reset/rollback)')
            ->addOption('shell', null, InputOption::VALUE_NONE, 'Run as a raw shell command inside each app directory (instead of pinx/pinoox)')
            ->addOption('theme', null, InputOption::VALUE_NONE, 'With --shell, execute inside each app active theme directory')
            ->addOption('continue-on-error', null, InputOption::VALUE_NONE, 'Continue running remaining apps if one fails')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print planned execution order and commands without running them')
            ->setHelp(<<<'HELP'
Runs a command across every app (or --apps=...) in dependency order.

Examples:
  pinx ws:run test
  pinx ws:run migrate --apps=com_app_a,com_app_b
  pinx ws:run --shell -- git status -s
  pinx ws:run --shell --theme -- pnpm build
  pinx ws:run --dry-run fe:build
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = $input->getOption('path');
        $workspace = WorkspaceContext::find(is_string($path) && trim($path) !== '' ? trim($path) : null);

        if ($workspace === null) {
            $io->error('No multi-app workspace or Pinoox platform was found from the current directory.');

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
        $order = (bool) $input->getOption('reverse')
            ? array_reverse($topo['order'])
            : $topo['order'];

        if ($topo['cycle'] !== []) {
            $io->warning('Circular dependency detected (' . implode(', ', $topo['cycle']) . '); running remaining apps alphabetically.');
        }

        /** @var list<string> $cmdArgs */
        $cmdArgs = array_values(array_map('strval', (array) $input->getArgument('cmd')));
        $useShell = (bool) $input->getOption('shell');
        $inTheme = (bool) $input->getOption('theme');
        $dryRun = (bool) $input->getOption('dry-run');
        $continueOnError = (bool) $input->getOption('continue-on-error');

        $io->title(sprintf('Workspace Run (%d app(s))', count($order)));
        $io->writeln('Order: ' . implode(' -> ', $order));
        $io->newLine();

        $rows = [];
        $failures = 0;

        foreach ($order as $index => $pkg) {
            $app = $workspace->apps[$pkg];
            [$process, $cwd, $display] = $this->buildProcess($workspace, $app, $cmdArgs, $useShell, $inTheme);

            if ($process === null) {
                $rows[] = [$pkg, 'SKIPPED', $display];
                continue;
            }

            $io->section(sprintf('[%d/%d] %s', $index + 1, count($order), $pkg));
            $io->writeln('  cwd: ' . $cwd);
            $io->writeln('  cmd: ' . $display);

            if ($dryRun) {
                $rows[] = [$pkg, 'DRY-RUN', $display];
                continue;
            }

            $exitCode = $process->run(static function (string $type, string $buffer) use ($output): void {
                ConsoleEncoding::ensureUtf8();
                $output->write($buffer);
            });

            $ok = $exitCode === 0;
            $rows[] = [$pkg, $ok ? 'OK' : 'FAILED (' . $exitCode . ')', $display];

            if (!$ok) {
                $failures++;
                if (!$continueOnError) {
                    break;
                }
            }
        }

        $io->section('Workspace Run Summary');
        $io->table(['Package', 'Result', 'Command'], $rows);

        if ($failures > 0) {
            $io->error(sprintf('%d app(s) failed.', $failures));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $cmdArgs
     * @return array{0: ?Process, 1: string, 2: string}
     */
    private function buildProcess(
        WorkspaceContext $workspace,
        WorkspaceApp $app,
        array $cmdArgs,
        bool $useShell,
        bool $inTheme,
    ): array {
        if ($useShell) {
            $cwd = $inTheme ? $app->activeThemePath() : $app->path;
            if ($cwd === null || !is_dir($cwd)) {
                return [null, $app->path, 'No active theme directory'];
            }

            $commandLine = count($cmdArgs) === 1
                ? $cmdArgs[0]
                : implode(' ', array_map(
                    static fn (string $part): string => str_contains($part, ' ') ? '"' . $part . '"' : $part,
                    $cmdArgs,
                ));

            $process = Process::fromShellCommandline($commandLine, $cwd, null, null, null);

            return [$process, $cwd, $commandLine];
        }

        if ($workspace->platform !== null) {
            $normalized = PlatformCommandArguments::normalize($cmdArgs);
            $command = array_merge([PHP_BINARY, $workspace->platform->pinooxScript()], $normalized, [$app->package]);
            $process = new Process($command, $workspace->platform->root, null, null, null);

            return [$process, $workspace->platform->root, 'php pinoox ' . implode(' ', [...$normalized, $app->package])];
        }

        $pinxBin = dirname(__DIR__, 2) . '/bin/pinx';
        $command = array_merge([PHP_BINARY, $pinxBin], $cmdArgs);
        $process = new Process($command, $app->path, null, null, null);

        return [$process, $app->path, 'pinx ' . implode(' ', $cmdArgs)];
    }
}
