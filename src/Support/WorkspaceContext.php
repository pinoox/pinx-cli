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

    /** @var list<string> */
    private const RESERVED_TRANSPORTS = ['local', 'platform', 'host'];

    /**
     * @param array<string, WorkspaceApp> $apps keyed by package name
     */
    public function __construct(
        public readonly string $root,
        public readonly string $mode,
        public readonly array $apps,
        public readonly ?PlatformContext $platform = null,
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
            $apps = self::loadFromWorkspaceManifest($dir, $manifestFile);
            $platform = self::detectPlatformAt($dir);

            return new self(
                root: $dir,
                mode: $platform !== null ? self::MODE_PLATFORM : self::MODE_WORKSPACE,
                apps: $apps,
                platform: $platform,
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
                );
            }
        }

        return null;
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
     * Collect dependency, version, transport, and cycle issues across selected apps.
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

        foreach ($packages as $package) {
            $app = $this->apps[$package] ?? null;
            if ($app === null) {
                continue;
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

    /**
     * @return array<string, WorkspaceApp>
     */
    private static function loadFromWorkspaceManifest(string $root, string $manifestFile): array
    {
        $raw = @file_get_contents($manifestFile);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($decoded)) {
            return self::scanAppsDirectory($root);
        }

        $entries = $decoded['apps'] ?? $decoded['packages'] ?? null;
        if (!is_array($entries) || $entries === []) {
            return is_dir($root . '/apps')
                ? self::scanAppsDirectory($root . '/apps')
                : self::scanAppsDirectory($root);
        }

        $apps = [];
        foreach ($entries as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                continue;
            }

            $pattern = $root . '/' . ltrim(str_replace('\\', '/', trim($entry)), '/');
            $matched = strpbrk($pattern, '*?[') !== false ? (glob($pattern, GLOB_ONLYDIR) ?: []) : [$pattern];

            foreach ($matched as $appDir) {
                $app = self::loadApp($appDir);
                if ($app !== null) {
                    $apps[$app->package] = $app;
                }
            }
        }

        ksort($apps);

        return $apps;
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

    private static function loadApp(string $appDir): ?WorkspaceApp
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
