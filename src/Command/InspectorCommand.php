<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Command;

use Pinoox\PinxCli\Support\ProjectRoot;
use Pinoox\PinxCli\Support\WorkspaceContext;
use Pinoox\PinxCli\Support\Inspector\InspectorServer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'inspector',
    description: 'Start Pinx Inspector, a local development dashboard for the current app or workspace',
)]
final class InspectorCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'App or workspace directory')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Inspector host', '127.0.0.1')
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'Inspector port', '8010')
            ->addOption('open', 'o', InputOption::VALUE_NONE, 'Open Inspector in the browser');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $startDir = $input->getOption('path');
        $startDir = is_string($startDir) && trim($startDir) !== '' ? trim($startDir) : null;

        try {
            $workspaceLabel = null;
            $root = ProjectRoot::find($startDir);

            if ($root === null) {
                $workspace = WorkspaceContext::find($startDir);
                if ($workspace !== null && $workspace->apps !== []) {
                    $root = $workspace->syncRuntimeHost(array_keys($workspace->apps));
                    $workspaceLabel = sprintf(
                        '%s (%d apps)',
                        $workspace->name ?? basename($workspace->root),
                        count($workspace->apps),
                    );
                } else {
                    $root = ProjectRoot::require($startDir);
                }
            }

            $server = new InspectorServer();
            $host = (string) $input->getOption('host');
            $port = $server->findPort($host, (int) $input->getOption('port'));
            $url = $server->url($host, $port);
            $process = $server->process($root, $host, $port);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success('Pinx Inspector started.');
        if ($workspaceLabel !== null) {
            $io->text('Workspace: ' . $workspaceLabel);
        }
        $io->text($url);

        if ($input->getOption('open')) {
            $server->openBrowser($url);
        }

        return $process->run(function (string $type, string $buffer) use ($output): void {
            if ($output->isVerbose()) {
                $output->write($buffer);
            }
        });
    }
}
