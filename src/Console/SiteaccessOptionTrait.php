<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * The platform's console already has a global --siteaccess option; a command that declared its
 * own would fail to load ("An option named siteaccess already exists"). The option is declared
 * only when the application does not provide it, and read the same way in both cases.
 */
trait SiteaccessOptionTrait
{
    public function setApplication(?Application $application = null): void
    {
        parent::setApplication($application);
        if (null !== $application && !$application->getDefinition()->hasOption('siteaccess') && !$this->getDefinition()->hasOption('siteaccess')) {
            $this->addOption('siteaccess', null, $this->siteaccessIsArray() ? InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY : InputOption::VALUE_REQUIRED, 'Siteaccess');
        }
    }

    /**
     * The platform adds its global --siteaccess when a command starts, after setApplication(); drop
     * ours then, before the definitions are merged.
     */
    public function mergeApplicationDefinition(bool $mergeArgs = true): void
    {
        $application = $this->getApplication();
        $definition = $this->getDefinition();
        if (null !== $application && $application->getDefinition()->hasOption('siteaccess') && $definition->hasOption('siteaccess')
            && $definition->getOption('siteaccess') !== $application->getDefinition()->getOption('siteaccess')) {
            $definition->setOptions(array_values(array_filter(
                $definition->getOptions(),
                static fn (InputOption $o): bool => 'siteaccess' !== $o->getName(),
            )));
        }
        parent::mergeApplicationDefinition($mergeArgs);
    }

    protected function siteaccessIsArray(): bool
    {
        return false;
    }

    /** @return list<string> */
    private function siteaccessValues(InputInterface $input): array
    {
        if (!$input->hasOption('siteaccess')) {
            return [];
        }
        $value = $input->getOption('siteaccess');

        return array_values(array_filter(array_map('strval', (array) $value), static fn (string $v): bool => '' !== $v));
    }
}
