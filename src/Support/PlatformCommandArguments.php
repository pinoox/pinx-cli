<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Support;

/**
 * Converts pinx-only command names to commands exposed by php pinoox.
 */
final class PlatformCommandArguments
{
    /**
     * @var array<string, list<string>>
     */
    private const COMMANDS = [
        'dr' => ['doctor'],
        'migrate:run' => ['migrate'],
        'migrate:st' => ['migrate:status'],
        'migrate:rb' => ['migrate:rollback'],
        'migrate:cr' => ['migrate:create'],
        'migrate:pl' => ['migrate', 'platform'],
        'migrate:rs' => ['migrate:reset'],
        'migrate:dp' => ['migrate:drop'],
        'migrate:fr' => ['migrate:fresh'],
        'deps:status' => ['deps', 'status'],
        'deps:st' => ['deps', 'status'],
        'deps:install' => ['deps', 'install'],
        'deps:i' => ['deps', 'install'],
        'deps:update' => ['deps', 'update'],
        'deps:up' => ['deps', 'update'],
        'fe:inf' => ['fe', 'info'],
        'fe:i' => ['fe:install'],
        'fe:b' => ['fe:build'],
        'fe:d' => ['dev'],
        'fe:dev:apps' => ['fe', 'dev:apps'],
        'fe:dev-apps' => ['fe', 'dev:apps'],
        'logs' => ['pinroll:logs'],
        'pinroll:log' => ['pinroll:logs'],
    ];

    /**
     * @param list<string> $args
     * @return list<string>
     */
    public static function normalize(array $args): array
    {
        foreach ($args as $index => $arg) {
            if (str_starts_with($arg, '-')) {
                continue;
            }

            if (isset(self::COMMANDS[$arg])) {
                array_splice($args, $index, 1, self::COMMANDS[$arg]);
            }

            break;
        }

        return array_values($args);
    }
}
