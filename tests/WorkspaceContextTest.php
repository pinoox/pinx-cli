<?php

declare(strict_types=1);

use Pinoox\PinxCli\Command\WorkspaceDepsCommand;
use Pinoox\PinxCli\Command\WorkspaceDevCommand;
use Pinoox\PinxCli\Command\WorkspaceListCommand;
use Pinoox\PinxCli\Command\WorkspaceRunCommand;
use Pinoox\PinxCli\Command\WorkspaceSyncCommand;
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
    ws_assert(PlatformContext::isPinxLocalCommand(['ws:sync']), 'ws:sync must remain local');
    ws_assert(PlatformContext::isPinxLocalCommand(['ws:dev']), 'ws:dev must remain local');

    // Rich pinx.workspace.json with routes, ports, shared_env & ws:dev --dry-run
    file_put_contents($tmp . '/com_alpha/app.php', <<<'PHP'
<?php
return [
    'package' => 'com_alpha',
    'name' => 'Alpha',
    'version-code' => 2,
    'theme' => 'default',
    'frontend' => ['stack' => 'vue'],
];
PHP);
    file_put_contents($tmp . '/pinx.workspace.json', json_encode([
        'name' => 'demo-ws',
        'mode' => 'gateway',
        'host' => '127.0.0.1',
        'port' => 8000,
        'shared_env' => ['APP_ENV' => 'development', 'DB_CONNECTION' => 'devdb'],
        'apps' => [
            'com_alpha' => ['path' => 'com_alpha', 'route' => '/alpha', 'port' => 8001, 'vite_port' => 5171],
            'com_beta' => ['path' => 'com_beta', 'route' => '/beta', 'port' => 8002],
            'com_gamma' => ['path' => 'com_gamma', 'route' => '/', 'port' => 8003],
        ],
    ], JSON_PRETTY_PRINT));

    $wsManifest = WorkspaceContext::fromDirectory($tmp);
    ws_assert($wsManifest !== null && $wsManifest->hasManifest === true, 'Manifest workspace should load');
    ws_assert($wsManifest->name === 'demo-ws', 'Workspace name should load');
    ws_assert($wsManifest->apps['com_alpha']->route === '/alpha', 'Alpha route should load');
    ws_assert($wsManifest->apps['com_alpha']->port === 8001, 'Alpha port should load');
    ws_assert($wsManifest->apps['com_alpha']->vitePort === 5171, 'Alpha vite_port should load');
    ws_assert($wsManifest->apps['com_alpha']->shortName() === 'alpha', 'Alpha shortName should be alpha');
    ws_assert($wsManifest->apps['com_alpha']->hasThemeNodeModules() === false, 'Alpha node_modules should be missing initially');
    ws_assert($wsManifest->inspectIssues() === [], 'Rich workspace manifest should be healthy');

    $devTester = new CommandTester(new WorkspaceDevCommand());
    ws_assert($devTester->execute(['--path' => $tmp, '--dry-run' => true]) === Command::SUCCESS, 'ws:dev gateway dry-run should succeed');
    ws_assert(str_contains($devTester->getDisplay(), 'http://127.0.0.1:8000/alpha'), 'Gateway URL should appear in output');
    ws_assert(str_contains($devTester->getDisplay(), 'missing node_modules'), 'Dry-run should indicate missing node_modules');

    // Without --install and without --dry-run, missing node_modules should fail fast with clear guidance
    ws_assert($devTester->execute(['--path' => $tmp]) === Command::FAILURE, 'ws:dev should fail fast when node_modules is missing');
    ws_assert(str_contains($devTester->getDisplay(), '--install'), 'Failure guidance should suggest --install');

    // Create node_modules and verify hasThemeNodeModules flips to true
    mkdir($tmp . '/com_alpha/theme/default/node_modules', 0777, true);
    ws_assert($wsManifest->apps['com_alpha']->hasThemeNodeModules() === true, 'Alpha node_modules should be detected once installed');

    ws_assert($devTester->execute(['--path' => $tmp, '--mode' => 'ports', '--apps' => 'com_alpha,com_beta', '--dry-run' => true]) === Command::SUCCESS, 'ws:dev ports dry-run should succeed');
    ws_assert(str_contains($devTester->getDisplay(), 'http://127.0.0.1:8001/'), 'Alpha port URL should appear');
    ws_assert(str_contains($devTester->getDisplay(), 'http://127.0.0.1:8002/'), 'Beta port URL should appear');

    // Sync workspace and check sibling apps.config.php + app-router.config.php
    $syncTester = new CommandTester(new WorkspaceSyncCommand());
    ws_assert($syncTester->execute(['--path' => $tmp]) === Command::SUCCESS, 'ws:sync should succeed');
    ws_assert(is_file($tmp . '/com_beta/index.php'), 'ws:sync should scaffold index.php');
    ws_assert(is_file($tmp . '/com_beta/platform/apps.config.php'), 'ws:sync should write platform/apps.config.php');
    $betaAppsCfg = file_get_contents($tmp . '/com_beta/platform/apps.config.php');
    ws_assert(is_string($betaAppsCfg) && str_contains($betaAppsCfg, "'com_alpha'"), 'com_beta should link sibling com_alpha');
    $betaRouterCfg = file_get_contents($tmp . '/com_beta/platform/app-router.config.php');
    ws_assert(is_string($betaRouterCfg) && str_contains($betaRouterCfg, "'/alpha' => 'com_alpha'"), 'com_beta router should expose sibling /alpha route');

    // Minimal zero-boilerplate pinx.workspace.json: only "root" specified; everything else auto-detected
    file_put_contents($tmp . '/pinx.workspace.json', json_encode([
        'root' => 'com_gamma',
    ], JSON_PRETTY_PRINT));

    $wsMinimal = WorkspaceContext::fromDirectory($tmp);
    ws_assert($wsMinimal !== null && $wsMinimal->hasManifest === true, 'Minimal manifest should load');
    ws_assert(count($wsMinimal->apps) === 3, 'Minimal manifest should auto-discover all 3 sibling apps');
    ws_assert($wsMinimal->apps['com_gamma']->defaultRoute() === '/', 'Root app should mount at /');
    ws_assert($wsMinimal->apps['com_alpha']->defaultRoute() === '/alpha', 'Alpha route should auto-resolve to /alpha');
    ws_assert($wsMinimal->apps['com_beta']->defaultRoute() === '/beta', 'Beta route should auto-resolve to /beta');
    ws_assert($wsMinimal->port === 8000, 'Default gateway port should be 8000');
    ws_assert($wsMinimal->portForApp($wsMinimal->apps['com_gamma']) === 8001, 'Root app should auto-get port 8001');
    ws_assert($wsMinimal->portForApp($wsMinimal->apps['com_alpha']) === 8002, 'Alpha should auto-get port 8002');
    ws_assert($wsMinimal->portForApp($wsMinimal->apps['com_beta']) === 8003, 'Beta should auto-get port 8003');
    ws_assert(($wsMinimal->sharedEnv['DB_CONNECTION'] ?? null) === 'devdb', 'Default shared_env should use devdb');

    // Shorthand apps override + exclude
    file_put_contents($tmp . '/pinx.workspace.json', json_encode([
        'apps' => [
            'com_gamma' => '/',
            'com_alpha' => '/auth',
        ],
        'exclude' => ['com_beta'],
    ], JSON_PRETTY_PRINT));

    $wsShort = WorkspaceContext::fromDirectory($tmp);
    ws_assert($wsShort !== null && count($wsShort->apps) === 2, 'Excluded app should be omitted');
    ws_assert($wsShort->apps['com_gamma']->defaultRoute() === '/', 'Shorthand string route / should apply');
    ws_assert($wsShort->apps['com_alpha']->defaultRoute() === '/auth', 'Shorthand string route /auth should apply');
} finally {
    ws_rmdir($tmp);
}

echo 'WorkspaceContext checks passed' . PHP_EOL;
