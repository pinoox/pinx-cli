<?php

declare(strict_types=1);

namespace Pinoox\PinxCli\Command;

use Pinoox\PinxCli\Support\AppContext;
use Pinoox\PinxCli\Support\PincoreActionCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(
    name: 'app:deps',
    description: 'Inspect declared app dependencies and transport links',
)]
final class AppDepsCommand extends PincoreActionCommand
{
    public function __construct()
    {
        parent::__construct(
            name: 'app:deps',
            description: 'Inspect declared app dependencies and transport links',
            defaultArgv: ['app:deps'],
            forwardOptionNames: ['json'],
            help: 'Example: pinx app:deps | pinx app:deps --json',
        );
    }

    protected function configureOptions(): void
    {
        $this->addForwardOptions([
            ['json', null, InputOption::VALUE_NONE, 'Output machine-readable JSON'],
        ]);
    }

    /**
     * @return list<string>
     */
    protected function pincoreArgv(AppContext $context, InputInterface $input): array
    {
        return ['app:deps', $context->package];
    }
}
