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
            'depends' => $this->depends,
            'transport' => $this->transport,
            'has_tests' => $this->hasTests,
            'has_migrations' => $this->hasMigrations,
            'has_theme_package_json' => $this->hasThemePackageJson,
        ];
    }
}
