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
    name: 'workspace:deps',
    description: 'Inspect app dependency graph, transport links, and topological order across a workspace',
    aliases: ['ws:deps'],
)]
final class WorkspaceDepsCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Workspace or platform directory to scan')
            ->addOption('apps', null, InputOption::VALUE_REQUIRED, 'Comma-separated subset of packages to inspect')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output machine-readable JSON')
            ->setHelp(<<<'HELP'
Analyzes declared `depends` and `transport` relationships across all apps in a workspace,
computes topological order, and flags missing or circular dependencies.

Examples:
  pinx workspace:deps
  pinx ws:deps --json
  pinx ws:deps --apps=com_app_a,com_app_b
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
        $issues = $workspace->inspectIssues($packages);

        $items = [];
        foreach ($topo['order'] as $pkg) {
            $app = $workspace->apps[$pkg];
            $items[] = [
                'package' => $pkg,
                'depends' => $app->depends,
                'dependents' => $workspace->dependents($pkg),
                'transport' => $app->transport,
            ];
        }

        $payload = [
            'root' => $workspace->root,
            'mode' => $workspace->mode,
            'healthy' => $issues === [],
            'order' => $topo['order'],
            'cycle' => $topo['cycle'],
            'issues' => $issues,
            'apps' => $items,
        ];

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return $issues === [] ? Command::SUCCESS : Command::FAILURE;
        }

        $io->title('Workspace Dependency & Transport Graph');

        $rows = [];
        foreach ($items as $item) {
            $deps = array_map(
                static fn (array $d): string => $d['package']
                    . ($d['min_code'] !== null ? ' (>=' . $d['min_code'] . ')' : '')
                    . ($d['optional'] ? ' [opt]' : ''),
                $item['depends'],
            );
            $transport = [];
            foreach ($item['transport'] as $k => $v) {
                $transport[] = $k . ' -> ' . $v;
            }

            $rows[] = [
                $item['package'],
                $deps !== [] ? implode(', ', $deps) : '-',
                $item['dependents'] !== [] ? implode(', ', $item['dependents']) : '-',
                $transport !== [] ? implode(', ', $transport) : '-',
            ];
        }

        $io->table(['Package', 'Depends on', 'Required by', 'Transport'], $rows);

        if ($topo['cycle'] === [] && count($topo['order']) > 1) {
            $io->section('Topological Order');
            $io->writeln('  ' . implode(' -> ', $topo['order']));
            $io->newLine();
        }

        if ($issues !== []) {
            $io->error($issues);

            return Command::FAILURE;
        }

        $io->success('All workspace dependencies and transport references are valid.');

        return Command::SUCCESS;
    }
}
