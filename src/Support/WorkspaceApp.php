<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Support;

/**
 * Metadata for a single Pinoox app discovered inside a multi-app workspace or platform.
 */
final class WorkspaceApp
{
    /**
     * @param list<array{package: string, optional: bool, min_code: ?int}> $depends
     * @param array<string, string> $transport
     */
    public function __construct(
        public readonly string $package,
        public readonly string $path,
        public readonly string $name,
        public readonly string $version,
        public readonly int $versionCode,
        public readonly bool $enabled,
        public readonly ?string $theme,
        public readonly ?string $frontendStack,
        public readonly array $depends,
        public readonly array $transport,
        public readonly bool $hasTests,
        public readonly bool $hasMigrations,
        public readonly bool $hasThemePackageJson,
        public readonly ?string $route = null,
        public readonly ?int $port = null,
        public readonly ?int $vitePort = null,
        public readonly ?string $domain = null,
    ) {
    }

    public function activeThemePath(): ?string
    {
        if ($this->theme === null || $this->theme === '') {
            return null;
        }

        $path = $this->path . '/theme/' . $this->theme;

        return is_dir($path) ? $path : null;
    }

    public function hasThemeNodeModules(): bool
    {
        $themePath = $this->activeThemePath();
        if ($themePath === null) {
            return false;
        }

        if (is_dir($themePath . '/node_modules')) {
            return true;
        }

        // Check enclosing JS workspace root (pnpm-workspace.yaml or workspaces package.json)
        $current = dirname($themePath);
        for ($depth = 0; $depth < 6; $depth++) {
            if (is_dir($current . '/node_modules') && (is_file($current . '/pnpm-workspace.yaml') || is_file($current . '/package.json'))) {
                return true;
            }

            $parent = dirname($current);
            if ($parent === $current || $parent === '' || $parent === '.') {
                break;
            }
            $current = $parent;
        }

        return false;
    }

    public function shortName(): string
    {
        $parts = array_values(array_filter(explode('_', $this->package)));

        return strtolower((string) (end($parts) ?: $this->package));
    }

    public function defaultRoute(): string
    {
        if ($this->route !== null && $this->route !== '') {
            $normalized = '/' . trim($this->route, '/');

            return $normalized === '/' ? '/' : $normalized;
        }

        $parts = array_values(array_filter(explode('_', $this->package)));
        $short = strtolower((string) (end($parts) ?: $this->package));

        return '/' . $short;
    }

    public function gatewayUrl(string $host = '127.0.0.1', int $port = 8000, ?string $domain = null): string
    {
        $displayHost = ($domain !== null && trim($domain) !== '')
            ? trim($domain)
            : (($host === '0.0.0.0' || $host === '[::]') ? '127.0.0.1' : $host);
        $origin = ($port === 80) ? 'http://' . $displayHost : 'http://' . $displayHost . ':' . $port;
        $route = $this->defaultRoute();

        return $route === '/' ? $origin . '/' : $origin . $route;
    }

    public function portUrl(string $host = '127.0.0.1', int $fallbackPort = 8001): string
    {
        $effectivePort = $this->port ?? $fallbackPort;
        $displayHost = ($this->domain !== null && trim($this->domain) !== '')
            ? trim($this->domain)
            : (($host === '0.0.0.0' || $host === '[::]') ? '127.0.0.1' : $host);

        return ($effectivePort === 80)
            ? 'http://' . $displayHost . '/'
            : 'http://' . $displayHost . ':' . $effectivePort . '/';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'package' => $this->package,
            'path' => $this->path,
            'name' => $this->name,
            'version' => $this->version,
            'version_code' => $this->versionCode,
            'enabled' => $this->enabled,
            'theme' => $this->theme,
            'frontend_stack' => $this->frontendStack,
            'route' => $this->route,
            'port' => $this->port,
            'vite_port' => $this->vitePort,
            'domain' => $this->domain,
            'depends' => $this->depends,
            'transport' => $this->transport,
            'has_tests' => $this->hasTests,
            'has_migrations' => $this->hasMigrations,
            'has_theme_package_json' => $this->hasThemePackageJson,
        ];
    }
}
