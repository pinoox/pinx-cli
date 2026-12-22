<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Command;

use Pinoox\PinxCli\Support\WorkspaceContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'workspace:list',
    description: 'List Pinoox apps discovered in a multi-app workspace or platform',
    aliases: ['ws:list', 'ws:ls'],
)]
final class WorkspaceListCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Workspace or platform directory to scan')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output machine-readable JSON')
            ->setHelp(<<<'HELP'
Lists all Pinoox apps discovered in a sibling-app workspace (or platform apps/ tree)
along with version, frontend stack, declared depends, and transport bindings.

Examples:
  pinx workspace:list
  pinx ws:ls --json
  pinx ws:ls --path=/path/to/workspace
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

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode([
                'name' => $workspace->name,
                'root' => $workspace->root,
                'mode' => $workspace->mode,
                'dev_mode' => $workspace->devMode,
                'host' => $workspace->host,
                'port' => $workspace->port,
                'domain' => $workspace->domain,
                'has_manifest' => $workspace->hasManifest,
                'count' => count($workspace->apps),
                'apps' => array_values(array_map(
                    static fn ($app): array => $app->toArray(),
                    $workspace->apps,
                )),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }

        $io->title(sprintf('Pinoox %s (%d apps)', ucfirst($workspace->mode), count($workspace->apps)));
        $io->writeln('Root: ' . $workspace->root);
        if ($workspace->hasManifest) {
            $io->writeln(sprintf(
                'Config: pinx.workspace.json (mode: %s, gateway: http://%s:%d)',
                $workspace->devMode,
                $workspace->domain ?: $workspace->host,
                $workspace->port,
            ));
        }
        $io->newLine();

        $rows = [];
        foreach ($workspace->apps as $app) {
            $deps = array_map(
                static fn (array $d): string => $d['package'] . ($d['optional'] ? ' [opt]' : ''),
                $app->depends,
            );
            $transport = [];
            foreach ($app->transport as $k => $v) {
                $transport[] = $k . '->' . $v;
            }

            $frontend = $app->theme !== null
                ? ($app->frontendStack ?? 'twig') . ' (' . $app->theme . ')'
                : ($app->frontendStack ?? '-');

            $rows[] = [
                $app->package,
                $app->route ?? '-',
                $app->port !== null ? (string) $app->port : '-',
                $app->version,
                $frontend,
                $deps !== [] ? implode(', ', $deps) : '-',
                $transport !== [] ? implode(', ', $transport) : '-',
                $app->hasTests ? 'yes' : 'no',
                $app->hasMigrations ? 'yes' : 'no',
            ];
        }

        $io->table(['Package', 'Route', 'Port', 'Version', 'Frontend', 'Depends', 'Transport', 'Tests', 'Migrations'], $rows);

        return Command::SUCCESS;
    }
}
