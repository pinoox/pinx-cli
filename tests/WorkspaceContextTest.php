<?php

declare(strict_types=1);

use Pinoox\PinxCli\Command\WorkspaceDepsCommand;
use Pinoox\PinxCli\Command\WorkspaceListCommand;
use Pinoox\PinxCli\Command\WorkspaceRunCommand;
use Pinoox\PinxCli\Support\PlatformContext;
use Pinoox\PinxCli\Support\WorkspaceContext;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

require __DIR__ . '/../vendor/autoload.php';

function ws_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, 'FAILED: ' . $message . PHP_EOL);
        exit(1);
    }
}

function ws_rmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

$tmp = sys_get_temp_dir() . '/pinx-ws-test-' . uniqid('', true);
mkdir($tmp . '/com_alpha/theme/default', 0777, true);
mkdir($tmp . '/com_beta/database/migrations', 0777, true);
mkdir($tmp . '/com_gamma/tests', 0777, true);

file_put_contents($tmp . '/com_alpha/app.php', <<<'PHP'
<?php
return [
    'package' => 'com_alpha',
    'name' => 'Alpha',
    'version-name' => '1.0.0',
    'version-code' => 2,
    'theme' => 'default',
    'frontend' => ['stack' => 'vue'],
];
PHP);
file_put_contents($tmp . '/com_alpha/theme/default/package.json', '{"name":"alpha-theme"}');

file_put_contents($tmp . '/com_beta/app.php', <<<'PHP'
<?php
return [
    'package' => 'com_beta',
    'name' => 'Beta',
    'version-name' => '1.2.0',
    'version-code' => 3,
    'depends' => ['com_alpha' => '>=2'],
    'transport' => ['user' => 'com_alpha'],
];
PHP);

file_put_contents($tmp . '/com_gamma/app.php', <<<'PHP'
<?php
return [
    'package' => 'com_gamma',
    'name' => 'Gamma',
    'version-name' => '2.0.0',
    'version-code' => 5,
    'depends' => ['com_beta'],
    'transport' => ['user' => 'com_alpha'],
];
PHP);

try {
    $ws = WorkspaceContext::fromDirectory($tmp);
    ws_assert($ws !== null, 'WorkspaceContext should discover sibling apps');
    ws_assert($ws->mode === WorkspaceContext::MODE_WORKSPACE, 'Mode should be workspace');
    ws_assert(count($ws->apps) === 3, 'Expected 3 apps');

    $topo = $ws->sortTopological();
    ws_assert($topo['cycle'] === [], 'No cycle expected');
    ws_assert($topo['order'] === ['com_alpha', 'com_beta', 'com_gamma'], 'Expected topological order alpha -> beta -> gamma');
    ws_assert($ws->dependents('com_alpha') === ['com_beta'], 'Expected com_beta to depend on com_alpha');
    ws_assert($ws->inspectIssues() === [], 'Expected zero issues');

    // WorkspaceListCommand --json
    $listTester = new CommandTester(new WorkspaceListCommand());
    ws_assert($listTester->execute(['--path' => $tmp, '--json' => true]) === Command::SUCCESS, 'workspace:list should succeed');
    $listJson = json_decode($listTester->getDisplay(), true);
    ws_assert(is_array($listJson) && $listJson['count'] === 3, 'workspace:list JSON should list 3 apps');

    // WorkspaceDepsCommand --json
    $depsTester = new CommandTester(new WorkspaceDepsCommand());
    ws_assert($depsTester->execute(['--path' => $tmp, '--json' => true]) === Command::SUCCESS, 'workspace:deps should succeed');
    $depsJson = json_decode($depsTester->getDisplay(), true);
    ws_assert($depsJson['healthy'] === true, 'workspace:deps should be healthy');
    ws_assert($depsJson['order'] === ['com_alpha', 'com_beta', 'com_gamma'], 'workspace:deps order mismatch');

    // WorkspaceRunCommand --dry-run --reverse
    $runTester = new CommandTester(new WorkspaceRunCommand());
    $runCode = $runTester->execute([
        'cmd' => ['test'],
        '--path' => $tmp,
        '--reverse' => true,
        '--dry-run' => true,
    ]);
    ws_assert($runCode === Command::SUCCESS, 'workspace:run --dry-run should succeed');
    ws_assert(str_contains($runTester->getDisplay(), 'com_gamma -> com_beta -> com_alpha'), 'Reverse order should be gamma -> beta -> alpha');

    // Introduce circular dependency & verify failure detection
    file_put_contents($tmp . '/com_alpha/app.php', <<<'PHP'
<?php
return [
    'package' => 'com_alpha',
    'name' => 'Alpha',
    'version-code' => 2,
    'depends' => ['com_gamma'],
];
PHP);

    $wsCycle = WorkspaceContext::fromDirectory($tmp);
    ws_assert($wsCycle !== null, 'Cycle workspace should load');
    $cycleTopo = $wsCycle->sortTopological();
    ws_assert(count($cycleTopo['cycle']) === 3, 'Cycle should detect all 3 packages');
    ws_assert($depsTester->execute(['--path' => $tmp, '--json' => true]) === Command::FAILURE, 'workspace:deps should fail on cycle');

    // Verify workspace commands remain local in PlatformContext
    ws_assert(PlatformContext::isPinxLocalCommand(['ws:list']), 'ws:list must remain local');
    ws_assert(PlatformContext::isPinxLocalCommand(['workspace:deps']), 'workspace:deps must remain local');
    ws_assert(PlatformContext::isPinxLocalCommand(['ws:run', 'test']), 'ws:run must remain local');
} finally {
    ws_rmdir($tmp);
}

echo 'WorkspaceContext checks passed' . PHP_EOL;
