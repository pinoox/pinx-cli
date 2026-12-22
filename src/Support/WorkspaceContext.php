<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Support;

use Pinoox\PinxCli\Support\Manifest\ManifestLabel;

/**
 * Discovers and analyzes a multi-app Pinoox workspace (sibling app folders,
 * optional pinx.workspace.json, or a Pinoox platform apps/ tree).
 */
final class WorkspaceContext
{
    public const MODE_WORKSPACE = 'workspace';

    public const MODE_PLATFORM = 'platform';

    public const DEV_MODE_GATEWAY = 'gateway';

    public const DEV_MODE_PORTS = 'ports';

    /** @var list<string> */
    private const RESERVED_TRANSPORTS = ['local', 'platform', 'host'];

    /**
     * @param array<string, WorkspaceApp> $apps keyed by package name
     * @param array<string, string> $sharedEnv
     */
    public function __construct(
        public readonly string $root,
        public readonly string $mode,
        public readonly array $apps,
        public readonly ?PlatformContext $platform = null,
        public readonly ?string $name = null,
        public readonly string $devMode = self::DEV_MODE_GATEWAY,
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 8000,
        public readonly ?string $domain = null,
        public readonly array $sharedEnv = [],
        public readonly bool $hasManifest = false,
    ) {
    }

    public static function find(?string $start = null): ?self
    {
        $dir = $start ?? getcwd() ?: null;

        if ($dir === null) {
            return null;
        }

        $dir = ProjectRoot::normalize($dir);

        while ($dir !== '' && $dir !== '/') {
            $context = self::fromDirectory($dir);

            if ($context !== null) {
                return $context;
            }

            $parent = dirname($dir);

            if ($parent === $dir) {
                break;
            }

            $dir = $parent;
        }

        return null;
    }

    public static function fromDirectory(string $dir): ?self
    {
        $dir = ProjectRoot::normalize($dir);

        // 1. Explicit pinx.workspace.json
        $manifestFile = $dir . '/pinx.workspace.json';
        if (is_file($manifestFile)) {
            $manifest = self::readWorkspaceManifest($manifestFile);
            $devMode = strtolower(trim((string) ($manifest['mode'] ?? self::DEV_MODE_GATEWAY)));
            if (!in_array($devMode, [self::DEV_MODE_GATEWAY, self::DEV_MODE_PORTS], true)) {
                $devMode = self::DEV_MODE_GATEWAY;
            }

            $sharedEnv = [
                'APP_ENV' => 'development',
                'DB_CONNECTION' => 'devdb',
            ];
            if (isset($manifest['shared_env']) && is_array($manifest['shared_env'])) {
                foreach ($manifest['shared_env'] as $k => $v) {
                    if (is_string($k) && trim($k) !== '' && (is_string($v) || is_numeric($v) || is_bool($v))) {
                        $sharedEnv[trim($k)] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
                    }
                }
            }

            $gatewayPort = is_numeric($manifest['port'] ?? null) && (int) $manifest['port'] > 0
                ? (int) $manifest['port']
                : 8000;
            $apps = self::loadFromWorkspaceManifest($dir, $manifest);
            $platform = self::detectPlatformAt($dir);

            return new self(
                root: $dir,
                mode: $platform !== null ? self::MODE_PLATFORM : self::MODE_WORKSPACE,
                apps: $apps,
                platform: $platform,
                name: is_string($manifest['name'] ?? null) && trim($manifest['name']) !== ''
                    ? trim($manifest['name'])
                    : basename($dir),
                devMode: $devMode,
                host: is_string($manifest['host'] ?? null) && trim($manifest['host']) !== ''
                    ? trim($manifest['host'])
                    : '127.0.0.1',
                port: $gatewayPort,
                domain: is_string($manifest['domain'] ?? null) && trim($manifest['domain']) !== ''
                    ? trim($manifest['domain'])
                    : null,
                sharedEnv: $sharedEnv,
                hasManifest: true,
            );
        }

        // 2. Platform root (apps/*/app.php + pinoox launcher)
        $platform = self::detectPlatformAt($dir);
        if ($platform !== null) {
            $apps = self::scanAppsDirectory($dir . '/apps');

            return new self(
                root: $dir,
                mode: self::MODE_PLATFORM,
                apps: $apps,
                platform: $platform,
                name: basename($dir),
            );
        }

        // 3. Sibling multi-app directory (2+ immediate subdirectories with app.php)
        if (!is_file($dir . '/app.php')) {
            $apps = self::scanAppsDirectory($dir);
            if (count($apps) >= 2) {
                return new self(
                    root: $dir,
                    mode: self::MODE_WORKSPACE,
                    apps: $apps,
                    platform: null,
                    name: basename($dir),
                );
            }
        }

        return null;
    }

    public function runtimeHostDir(): string
    {
        return $this->root . '/.pinx-workspace';
    }

    public function sharedDevDbPath(): string
    {
        return $this->runtimeHostDir() . '/storage/devdb';
    }

    /**
     * Find the first app directory that has vendor/autoload.php installed.
     */
    public function findVendorHostApp(): ?WorkspaceApp
    {
        foreach ($this->apps as $app) {
            if (is_file($app->path . '/vendor/autoload.php')) {
                return $app;
            }
        }

        return null;
    }

    /**
     * Resolve effective standalone port for an app in `--mode=ports`.
     * Uses explicit `port` when configured; otherwise assigns a deterministic
     * collision-free port starting at `gateway_port + 1` (root `/` app first).
     */
    public function portForApp(WorkspaceApp $app, int $index = 0): int
    {
        if ($app->port !== null && $app->port > 0) {
            return $app->port;
        }

        $resolved = $this->resolvedPortMap();

        return $resolved[$app->package] ?? ($this->port + 1 + $index);
    }

    /**
     * Deterministic port map for all apps in the workspace.
     *
     * @return array<string, int>
     */
    public function resolvedPortMap(): array
    {
        $used = [$this->port => true];
        $ports = [];

        foreach ($this->apps as $pkg => $app) {
            if ($app->port !== null && $app->port > 0) {
                $ports[$pkg] = $app->port;
                $used[$app->port] = true;
            }
        }

        // Order unpinned apps deterministically: root '/' app first, then alphabetical
        $unpinned = [];
        foreach ($this->apps as $pkg => $app) {
            if (!isset($ports[$pkg])) {
                $unpinned[] = $app;
            }
        }

        usort($unpinned, static function (WorkspaceApp $a, WorkspaceApp $b): int {
            $aRoot = $a->defaultRoute() === '/' ? 0 : 1;
            $bRoot = $b->defaultRoute() === '/' ? 0 : 1;

            return $aRoot <=> $bRoot ?: strcmp($a->package, $b->package);
        });

        $next = $this->port + 1;
        foreach ($unpinned as $app) {
            while (isset($used[$next])) {
                $next++;
            }
            $ports[$app->package] = $next;
            $used[$next] = true;
            $next++;
        }

        return $ports;
    }

    /**
     * Generate/refresh the lightweight `.pinx-workspace/` gateway host directory
     * so `pinx ws:dev --mode=gateway` serves all workspace apps on one origin.
     *
     * @param list<string>|null $routePackages optional subset of apps to mount (defaults to all)
     */
    public function syncRuntimeHost(?array $routePackages = null): string
    {
        $vendorApp = $this->findVendorHostApp();
        if ($vendorApp === null) {
            throw new \RuntimeException(
                'No workspace app has Composer dependencies installed (vendor/autoload.php). '
                . 'Run `composer install` in at least one app or `pinx ws:sync` first.',
            );
        }

        $hostDir = $this->runtimeHostDir();
        foreach ([
            $hostDir,
            $hostDir . '/vendor',
            $hostDir . '/platform',
            $hostDir . '/platform/launcher',
            $hostDir . '/storage',
            $hostDir . '/storage/local',
            $hostDir . '/storage/public',
            $hostDir . '/storage/tmp',
            $hostDir . '/storage/database',
            $hostDir . '/storage/logs',
            $hostDir . '/storage/sessions',
            $hostDir . '/storage/devdb',
            $hostDir . '/pinker',
        ] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
        }

        // Proxy vendor/autoload.php from the first app with vendor installed (zero duplication)
        $vendorAppRel = basename($vendorApp->path);
        $autoloadProxy = <<<PHP
<?php

return require dirname(__DIR__, 2) . '/{$vendorAppRel}/vendor/autoload.php';

PHP;
        file_put_contents($hostDir . '/vendor/autoload.php', $autoloadProxy);

        // Resolve core path via the vendor app
        $corePath = CorePath::resolve($vendorApp->path);

        // Launcher files
        $corePathHelper = <<<PHP
<?php

if (!function_exists('pinoox_resolve_configured_core_path')) {
    function pinoox_resolve_configured_core_path(string \$projectRoot): string
    {
        \$envCore = getenv('PINOOX_CORE_PATH');
        if (is_string(\$envCore) && trim(\$envCore) !== '') {
            return rtrim(str_replace('\\\\', '/', trim(\$envCore)), '/');
        }

        return '{$corePath}';
    }
}

PHP;
        file_put_contents($hostDir . '/platform/launcher/core-path.php', $corePathHelper);

        $bootstrap = <<<'PHP'
<?php

$projectRoot = rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/');
defined('PINOOX_BASE_PATH') || define('PINOOX_BASE_PATH', $projectRoot);

require_once __DIR__ . '/core-path.php';
$corePath = pinoox_resolve_configured_core_path($projectRoot);

require_once rtrim($corePath, '/\\') . '/launcher/bootstrap.php';

PHP;
        file_put_contents($hostDir . '/platform/launcher/bootstrap.php', $bootstrap);

        // Copy server.php from template or vendor app
        $serverSource = $vendorApp->path . '/platform/launcher/server.php';
        if (is_file($serverSource)) {
            copy($serverSource, $hostDir . '/platform/launcher/server.php');
        } elseif (TemplatePath::hasLocal() && is_file(TemplatePath::skeletonDir() . '/platform/launcher/server.php')) {
            copy(TemplatePath::skeletonDir() . '/platform/launcher/server.php', $hostDir . '/platform/launcher/server.php');
        }

        file_put_contents($hostDir . '/index.php', "<?php\n\ninclude_once __DIR__ . '/platform/launcher/bootstrap.php';\n");
        file_put_contents($hostDir . '/platform/pinoox.config.php', "<?php\n\nreturn [\n    'version_code' => 0,\n    'version_name' => 'workspace',\n];\n");
        file_put_contents($hostDir . '/platform/domain.config.php', "<?php\n\nreturn [\n    'default' => env('PINOOX_DOMAIN', null),\n    'hosts' => [],\n];\n");

        // platform/apps.config.php — all workspace apps
        $pkgLines = [];
        foreach ($this->apps as $pkg => $app) {
            $rel = $this->relativePathFromRoot($app->path);
            $pkgLines[] = sprintf("        '%s' => dirname(__DIR__, 2) . '/%s',", addslashes($pkg), addslashes($rel));
        }
        $appsConfig = "<?php\n\nreturn [\n    'packages' => [\n" . implode("\n", $pkgLines) . "\n    ],\n];\n";
        file_put_contents($hostDir . '/platform/apps.config.php', $appsConfig);

        // platform/app-router.config.php — longest prefix first, '/' last
        $selectedPackages = $routePackages ?? array_keys($this->apps);
        $routes = [];
        foreach ($selectedPackages as $pkg) {
            $app = $this->apps[$pkg] ?? null;
            if ($app === null) {
                continue;
            }
            $routes[$app->defaultRoute()] = $pkg;
        }

        // Also ensure root '/' exists if another workspace app owns '/'
        if (!isset($routes['/'])) {
            foreach ($this->apps as $pkg => $app) {
                if ($app->defaultRoute() === '/') {
                    $routes['/'] = $pkg;
                    break;
                }
            }
        }

        uksort($routes, static function (string $a, string $b): int {
            if ($a === '/') {
                return 1;
            }
            if ($b === '/') {
                return -1;
            }

            return strlen($b) <=> strlen($a) ?: strcmp($a, $b);
        });

        $routeLines = [];
        foreach ($routes as $route => $pkg) {
            $routeLines[] = sprintf("    '%s' => '%s',", addslashes($route), addslashes($pkg));
        }
        $routerConfig = "<?php\n\nreturn [\n" . implode("\n", $routeLines) . "\n];\n";
        file_put_contents($hostDir . '/platform/app-router.config.php', $routerConfig);

        // Shared .env for gateway host
        $envMap = array_merge([
            'APP_ENV' => 'development',
            'DB_CONNECTION' => 'devdb',
            'PINOOX_CORE_PATH' => $corePath,
            'PINOOX_PROJECT_CONFIG_PATH' => 'platform',
            'PINOOX_PROJECT_REGISTRY_PATH' => 'platform/apps.config.php',
        ], $this->sharedEnv);

        if (($envMap['DB_CONNECTION'] ?? '') === 'devdb' && empty($envMap['DEVDB_PATH'])) {
            $envMap['DEVDB_PATH'] = $this->sharedDevDbPath();
        }

        $envLines = [];
        foreach ($envMap as $k => $v) {
            $envLines[] = $k . '=' . $v;
        }
        file_put_contents($hostDir . '/.env', implode(PHP_EOL, $envLines) . PHP_EOL);

        // Minimal composer.json marker so pincore recognizes host root cleanly
        if (!is_file($hostDir . '/composer.json')) {
            file_put_contents($hostDir . '/composer.json', json_encode([
                'name' => 'pinoox/workspace-runtime',
                'private' => true,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        }

        return $hostDir;
    }

    /**
     * @return list<string>
     */
    public function packages(): array
    {
        $packages = array_keys($this->apps);
        sort($packages);

        return $packages;
    }

    /**
     * Filter packages from a comma-separated list (or return all when empty).
     *
     * @return list<string>
     */
    public function filterPackages(?string $csv): array
    {
        if ($csv === null || trim($csv) === '') {
            return $this->packages();
        }

        $requested = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $csv)),
            static fn (string $pkg): bool => $pkg !== '',
        )));

        if ($requested === []) {
            return $this->packages();
        }

        foreach ($requested as $pkg) {
            if (!isset($this->apps[$pkg])) {
                throw new \InvalidArgumentException(sprintf("App '%s' was not found in workspace %s.", $pkg, $this->root));
            }
        }

        return $requested;
    }

    /**
     * Compute topological install/build order using Kahn's algorithm.
     *
     * @param list<string>|null $packages
     * @return array{order: list<string>, cycle: list<string>}
     */
    public function sortTopological(?array $packages = null): array
    {
        $packages ??= $this->packages();
        $packages = array_values(array_unique($packages));

        if ($packages === []) {
            return ['order' => [], 'cycle' => []];
        }

        $set = array_fill_keys($packages, true);
        $incoming = array_fill_keys($packages, 0);
        $dependents = array_fill_keys($packages, []);

        foreach ($packages as $package) {
            $app = $this->apps[$package] ?? null;
            if ($app === null) {
                continue;
            }

            $deps = [];
            foreach ($app->depends as $rule) {
                if ($rule['optional']) {
                    continue;
                }

                $depPkg = $rule['package'];
                if ($depPkg !== $package && isset($set[$depPkg])) {
                    $deps[] = $depPkg;
                }
            }

            foreach (array_unique($deps) as $depPkg) {
                $dependents[$depPkg][] = $package;
                $incoming[$package]++;
            }
        }

        $queue = [];
        foreach ($incoming as $pkg => $deg) {
            if ($deg === 0) {
                $queue[] = $pkg;
            }
        }
        sort($queue);

        $ordered = [];
        while ($queue !== []) {
            $pkg = array_shift($queue);
            $ordered[] = $pkg;

            foreach ($dependents[$pkg] as $dependent) {
                $incoming[$dependent]--;
                if ($incoming[$dependent] === 0) {
                    $queue[] = $dependent;
                    sort($queue);
                }
            }
        }

        $remaining = array_values(array_diff($packages, $ordered));
        sort($remaining);

        return [
            'order' => array_merge($ordered, $remaining),
            'cycle' => $remaining,
        ];
    }

    /**
     * Apps in this workspace that declare a required dependency on $package.
     *
     * @return list<string>
     */
    public function dependents(string $package): array
    {
        $result = [];

        foreach ($this->apps as $name => $app) {
            if ($name === $package) {
                continue;
            }

            foreach ($app->depends as $rule) {
                if (!$rule['optional'] && $rule['package'] === $package) {
                    $result[] = $name;
                    break;
                }
            }
        }

        sort($result);

        return $result;
    }

    /**
     * Collect dependency, version, transport, route/port conflict, and cycle issues.
     *
     * @param list<string>|null $packages
     * @return list<string>
     */
    public function inspectIssues(?array $packages = null): array
    {
        $packages ??= $this->packages();
        $issues = [];

        $topo = $this->sortTopological($packages);
        if ($topo['cycle'] !== []) {
            $issues[] = 'Circular app dependency detected: ' . implode(', ', $topo['cycle']);
        }

        $seenRoutes = [];
        $seenPorts = [];

        foreach ($packages as $package) {
            $app = $this->apps[$package] ?? null;
            if ($app === null) {
                continue;
            }

            if ($app->route !== null && $app->route !== '') {
                $r = $app->defaultRoute();
                if (isset($seenRoutes[$r])) {
                    $issues[] = sprintf('Duplicate route "%s" assigned to %s and %s', $r, $seenRoutes[$r], $package);
                } else {
                    $seenRoutes[$r] = $package;
                }
            }

            if ($app->port !== null && $app->port > 0) {
                if (isset($seenPorts[$app->port])) {
                    $issues[] = sprintf('Duplicate port %d assigned to %s and %s', $app->port, $seenPorts[$app->port], $package);
                } else {
                    $seenPorts[$app->port] = $package;
                }
            }

            foreach ($app->depends as $rule) {
                if ($rule['optional']) {
                    continue;
                }

                $target = $this->apps[$rule['package']] ?? null;
                if ($target === null) {
                    $issues[] = sprintf('%s requires "%s" (not found in workspace)', $package, $rule['package']);
                    continue;
                }

                if ($rule['min_code'] !== null && $target->versionCode < $rule['min_code']) {
                    $issues[] = sprintf(
                        '%s requires "%s" version_code >= %d (found %d)',
                        $package,
                        $rule['package'],
                        $rule['min_code'],
                        $target->versionCode,
                    );
                }
            }

            foreach ($app->transport as $key => $target) {
                if (in_array($target, self::RESERVED_TRANSPORTS, true)) {
                    continue;
                }

                if (!isset($this->apps[$target])) {
                    $issues[] = sprintf('%s transport.%s points to missing app "%s"', $package, $key, $target);
                }
            }
        }

        return $issues;
    }

    public function relativePathFromRoot(string $absolutePath): string
    {
        $normalized = ProjectRoot::normalize($absolutePath);
        $prefix = $this->root . '/';

        return str_starts_with($normalized, $prefix)
            ? substr($normalized, strlen($prefix))
            : basename($normalized);
    }

    /**
     * @return array<string, mixed>
     */
    private static function readWorkspaceManifest(string $manifestFile): array
    {
        $raw = @file_get_contents($manifestFile);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $decoded
     * @return array<string, WorkspaceApp>
     */
    private static function loadFromWorkspaceManifest(string $root, array $decoded): array
    {
        $entries = $decoded['apps'] ?? $decoded['packages'] ?? null;
        $isExplicitList = is_array($entries) && $entries !== [] && array_is_list($entries);
        $shouldDiscover = array_key_exists('discover', $decoded)
            ? (bool) $decoded['discover']
            : !$isExplicitList;

        $excluded = [];
        if (isset($decoded['exclude']) && is_array($decoded['exclude'])) {
            foreach ($decoded['exclude'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $excluded[trim($item)] = true;
                }
            }
        }

        /** @var array<string, array{dir: string, overrides: array<string, mixed>}> $resolved */
        $resolved = [];

        // 1. Auto-discover sibling apps (or platform apps/) unless disabled
        if ($shouldDiscover) {
            $scanBase = is_dir($root . '/apps') ? $root . '/apps' : $root;
            foreach (self::scanAppsDirectory($scanBase) as $pkg => $discoveredApp) {
                $dirName = basename($discoveredApp->path);
                if (isset($excluded[$pkg]) || isset($excluded[$dirName])) {
                    continue;
                }

                $resolved[$pkg] = [
                    'dir' => $discoveredApp->path,
                    'overrides' => [],
                ];
            }
        }

        // 2. Apply explicit `apps` list or associative overrides
        if (is_array($entries) && $entries !== []) {
            if (array_is_list($entries)) {
                foreach ($entries as $entry) {
                    if (!is_string($entry) || trim($entry) === '') {
                        continue;
                    }

                    $pattern = $root . '/' . ltrim(str_replace('\\', '/', trim($entry)), '/');
                    $matched = strpbrk($pattern, '*?[') !== false ? (glob($pattern, GLOB_ONLYDIR) ?: []) : [$pattern];

                    foreach ($matched as $appDir) {
                        $probe = self::loadApp($appDir);
                        if ($probe !== null && !isset($excluded[$probe->package]) && !isset($excluded[basename($probe->path)])) {
                            $resolved[$probe->package] = [
                                'dir' => $probe->path,
                                'overrides' => $resolved[$probe->package]['overrides'] ?? [],
                            ];
                        }
                    }
                }
            } else {
                foreach ($entries as $key => $meta) {
                    if (!is_string($key) || trim($key) === '') {
                        continue;
                    }

                    $key = trim($key);
                    $overrides = [];
                    $relPath = null;

                    if (is_string($meta)) {
                        $val = trim($meta);
                        if (str_starts_with($val, '/')) {
                            // Shorthand: "com_pinoox_hub": "/"
                            $overrides['route'] = $val;
                        } elseif ($val !== '') {
                            // Shorthand path: "com_pinoox_ext": "../external_app"
                            $relPath = $val;
                        }
                    } elseif (is_array($meta)) {
                        $overrides = $meta;
                        if (is_string($meta['path'] ?? null) && trim($meta['path']) !== '') {
                            $relPath = trim($meta['path']);
                        }
                    }

                    if ($relPath !== null) {
                        $appDir = self::resolveEntryPath($root, $relPath);
                    } elseif (isset($resolved[$key])) {
                        $appDir = $resolved[$key]['dir'];
                    } else {
                        $appDir = self::resolveEntryPath($root, $key);
                    }

                    $probe = self::loadApp($appDir, $overrides);
                    if ($probe !== null) {
                        $pkg = $probe->package;
                        $resolved[$pkg] = [
                            'dir' => $probe->path,
                            'overrides' => array_merge($resolved[$pkg]['overrides'] ?? [], $overrides),
                        ];
                    }
                }
            }
        }

        // 3. Apply top-level `"root": "com_pinoox_hub"` shortcut (mounts app at "/")
        $rootApp = is_string($decoded['root'] ?? null) ? trim($decoded['root']) : '';
        if ($rootApp !== '' && isset($resolved[$rootApp]) && !isset($resolved[$rootApp]['overrides']['route'])) {
            $resolved[$rootApp]['overrides']['route'] = '/';
        }

        // 4. Apply top-level `"routes"` map (supports both "/route": "pkg" and "pkg": "/route")
        if (isset($decoded['routes']) && is_array($decoded['routes'])) {
            foreach ($decoded['routes'] as $k => $v) {
                if (!is_string($k) || !is_string($v)) {
                    continue;
                }
                $k = trim($k);
                $v = trim($v);
                if ($k === '' || $v === '') {
                    continue;
                }

                if (str_starts_with($k, '/') && isset($resolved[$v])) {
                    $resolved[$v]['overrides']['route'] = $k;
                } elseif (str_starts_with($v, '/') && isset($resolved[$k])) {
                    $resolved[$k]['overrides']['route'] = $v;
                }
            }
        }

        $apps = [];
        foreach ($resolved as $pkg => $item) {
            $app = self::loadApp($item['dir'], $item['overrides']);
            if ($app !== null) {
                $apps[$app->package] = $app;
            }
        }

        ksort($apps);

        return $apps;
    }

    private static function resolveEntryPath(string $root, string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        if (preg_match('/^[A-Za-z]:\//', $normalized) === 1 || str_starts_with($normalized, '/')) {
            return ProjectRoot::normalize($normalized);
        }

        $joined = $root . '/' . ltrim($normalized, '/');
        $real = realpath($joined);

        return ProjectRoot::normalize($real !== false ? $real : $joined);
    }

    /**
     * @return array<string, WorkspaceApp>
     */
    private static function scanAppsDirectory(string $baseDir): array
    {
        if (!is_dir($baseDir)) {
            return [];
        }

        $apps = [];

        foreach (scandir($baseDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $subDir = $baseDir . '/' . $entry;
            if (!is_dir($subDir) || !is_file($subDir . '/app.php')) {
                continue;
            }

            $app = self::loadApp($subDir);
            if ($app !== null) {
                $apps[$app->package] = $app;
            }
        }

        ksort($apps);

        return $apps;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private static function loadApp(string $appDir, array $overrides = []): ?WorkspaceApp
    {
        $appDir = ProjectRoot::normalize($appDir);
        $manifest = $appDir . '/app.php';

        if (!is_file($manifest)) {
            return null;
        }

        try {
            $config = (static function (string $file): mixed {
                return require $file;
            })($manifest);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($config)) {
            return null;
        }

        $package = $config['package'] ?? null;
        if (!is_string($package) || trim($package) === '') {
            $package = basename($appDir);
        } else {
            $package = trim($package);
        }

        $locale = is_string($config['lang'] ?? null) && $config['lang'] !== '' ? $config['lang'] : 'en';
        $langPaths = is_dir($appDir . '/lang') ? [$appDir . '/lang'] : [];
        $name = self::resolveAppName($config, $package, $langPaths, $locale);

        $theme = is_string($config['theme'] ?? null) && trim($config['theme']) !== ''
            ? trim($config['theme'])
            : null;
        $frontendStack = is_string($config['frontend']['stack'] ?? null) && trim($config['frontend']['stack']) !== ''
            ? trim($config['frontend']['stack'])
            : null;
        $hasThemePackageJson = $theme !== null && is_file($appDir . '/theme/' . $theme . '/package.json');

        $route = is_string($overrides['route'] ?? null) && trim($overrides['route']) !== ''
            ? trim($overrides['route'])
            : null;
        $port = is_numeric($overrides['port'] ?? null) && (int) $overrides['port'] > 0
            ? (int) $overrides['port']
            : null;
        $vitePort = is_numeric($overrides['vite_port'] ?? null) && (int) $overrides['vite_port'] > 0
            ? (int) $overrides['vite_port']
            : null;
        $domain = is_string($overrides['domain'] ?? null) && trim($overrides['domain']) !== ''
            ? trim($overrides['domain'])
            : null;

        return new WorkspaceApp(
            package: $package,
            path: $appDir,
            name: $name,
            version: is_string($config['version-name'] ?? null) && $config['version-name'] !== ''
                ? $config['version-name']
                : '-',
            versionCode: is_numeric($config['version-code'] ?? null) ? (int) $config['version-code'] : 0,
            enabled: filter_var($config['enable'] ?? true, FILTER_VALIDATE_BOOLEAN),
            theme: $theme,
            frontendStack: $frontendStack,
            depends: self::normalizeDepends($config['depends'] ?? []),
            transport: self::normalizeTransport($config['transport'] ?? []),
            hasTests: is_dir($appDir . '/tests'),
            hasMigrations: is_dir($appDir . '/database/migrations'),
            hasThemePackageJson: $hasThemePackageJson,
            route: $route,
            port: $port,
            vitePort: $vitePort,
            domain: $domain,
        );
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $langPaths
     */
    private static function resolveAppName(array $config, string $package, array $langPaths, string $locale): string
    {
        foreach (['title', 'name'] as $field) {
            if (!array_key_exists($field, $config)) {
                continue;
            }

            $fallback = is_string($config['name'] ?? null) && !ManifestLabel::isLangRef($config['name'])
                ? $config['name']
                : $package;
            $resolved = ManifestLabel::resolve($config[$field], $langPaths, $locale, $fallback, $locale);

            if ($resolved !== '') {
                return $resolved;
            }
        }

        return $package;
    }

    /**
     * @return list<array{package: string, optional: bool, min_code: ?int}>
     */
    private static function normalizeDepends(mixed $depends): array
    {
        if (!is_array($depends) || $depends === []) {
            return [];
        }

        $rules = [];

        if (array_is_list($depends)) {
            foreach ($depends as $pkg) {
                if (is_string($pkg) && trim($pkg) !== '') {
                    $rules[] = ['package' => trim($pkg), 'optional' => false, 'min_code' => null];
                }
            }

            return $rules;
        }

        foreach ($depends as $pkg => $constraint) {
            if (is_int($pkg) && is_string($constraint) && trim($constraint) !== '') {
                $rules[] = ['package' => trim($constraint), 'optional' => false, 'min_code' => null];
                continue;
            }

            if (!is_string($pkg) || trim($pkg) === '') {
                continue;
            }

            $optional = false;
            $minCode = null;

            if (is_array($constraint)) {
                $optional = (bool) ($constraint['optional'] ?? false);
                if (isset($constraint['min_code'])) {
                    $minCode = max(0, (int) $constraint['min_code']);
                } elseif (isset($constraint['version_code'])) {
                    $minCode = max(0, (int) $constraint['version_code']);
                }
            } elseif (is_int($constraint)) {
                $minCode = max(0, $constraint);
            } elseif (is_string($constraint)) {
                if (preg_match('/^>=?\s*(\d+)$/', trim($constraint), $m) === 1) {
                    $minCode = (int) $m[1];
                } elseif (ctype_digit(trim($constraint))) {
                    $minCode = (int) trim($constraint);
                }
            }

            $rules[] = [
                'package' => trim($pkg),
                'optional' => $optional,
                'min_code' => $minCode,
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeTransport(mixed $transport): array
    {
        if (!is_array($transport)) {
            return [];
        }

        $result = [];

        foreach ($transport as $key => $value) {
            if (is_string($key) && is_string($value) && trim($value) !== '') {
                $result[$key] = trim($value);
            }
        }

        return $result;
    }

    private static function detectPlatformAt(string $dir): ?PlatformContext
    {
        if (!is_dir($dir . '/apps')) {
            return null;
        }

        if (!is_file($dir . '/pinoox') && !is_file($dir . '/platform/launcher/bootstrap.php')) {
            return null;
        }

        return new PlatformContext($dir);
    }
}
