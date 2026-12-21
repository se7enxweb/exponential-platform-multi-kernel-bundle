<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Identity\RoleMap;
use Exponential\MultiKernel\Identity\UserSourceInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `exponential:kernel:sync-users <instance>` (MKB-R17): the link table of an instance, every
 * platform user with the upstream roles the instance's role map gives them, written to
 * var/multi-kernel/links/<instance>.json, where a companion or an import reads it. Only the id, the
 * login and the mapped roles: no names, no addresses. Users the map gives no role are listed as
 * unlinked. Disabled users are left out.
 */
final class SyncUsersCommand extends Command
{
    /**
     * @readonly
     */
    private ConfigFile $config;
    /**
     * @readonly
     */
    private ?UserSourceInterface $users;
    /**
     * @readonly
     */
    private string $projectDir;
    /** @var string */
    protected static $defaultName = 'exponential:kernel:sync-users';

    /** @var string */
    protected static $defaultDescription = 'Writes an instance\'s link table: platform users with the roles its role map gives them';

    public function __construct(ConfigFile $config, ?UserSourceInterface $users, string $projectDir)
    {
        $this->config = $config;
        $this->users = $users;
        $this->projectDir = $projectDir;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:sync-users'));
        $this->addArgument('instance', InputArgument::REQUIRED, 'The instance whose link table is written');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the table, write nothing');
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json', 'table');
        $this->addOption('output', null, InputOption::VALUE_REQUIRED, 'Where to write (default var/multi-kernel/links/<instance>.json)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('instance');
        $instance = $this->config->read()['instances'][$name] ?? null;
        if (!\is_array($instance)) {
            $output->writeln(sprintf('<error>Unknown instance "%s".</error>', $name));

            return ExitCode::REFUSED;
        }
        if (null === $this->users) {
            $output->writeln('<error>The platform has no user repository here.</error>');

            return ExitCode::REFUSED;
        }
        $table = self::table($name, (array) ($instance['identity']['role_map'] ?? []), $this->users->users());
        $json = (string) json_encode($table, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if ('json' === $input->getOption('format')) {
            $output->write($json);
        } else {
            (new Table($output))->setHeaders(['user id', 'login', 'roles'])->setRows(array_map(static fn (array $l): array => [$l['user_id'], $l['login'], [] === $l['roles'] ? '(unlinked)' : implode(', ', $l['roles'])], $table['links']))->render();
        }
        if ($input->getOption('dry-run')) {
            return ExitCode::OK;
        }
        $file = (string) ($input->getOption('output') ?? $this->projectDir . '/var/multi-kernel/links/' . $name . '.json');
        if (!is_dir(\dirname($file)) && !mkdir(\dirname($file), 0750, true) && !is_dir(\dirname($file))) {
            $output->writeln(sprintf('<error>Cannot create %s.</error>', \dirname($file)));

            return ExitCode::ERROR;
        }
        file_put_contents($file, $json);
        chmod($file, 0640);
        if ('json' !== $input->getOption('format')) {
            $output->writeln(sprintf('PASS %d users, %d linked, written to %s', $table['users'], $table['linked'], $file));
        }

        return ExitCode::OK;
    }

    /**
     * The link table, deterministic (sorted by user id): what the golden file compares.
     *
     * @param array<string, string|list<string>>                                             $roleMap
     * @param iterable<array{id: string, login: string, roles: list<string>, enabled: bool}> $users
     *
     * @return array{instance: string, role_map: array<string, list<string>>, users: int, linked: int, links: list<array{user_id: string, login: string, roles: list<string>}>}
     */
    public static function table(string $instance, array $roleMap, iterable $users): array
    {
        $map = new RoleMap($roleMap);
        $links = [];
        foreach ($users as $u) {
            if (!$u['enabled']) {
                continue;
            }
            $roles = $map->apply($u['roles']);
            sort($roles);
            $links[] = ['user_id' => $u['id'], 'login' => $u['login'], 'roles' => $roles];
        }
        usort($links, static fn (array $a, array $b): int => strnatcmp($a['user_id'], $b['user_id']));
        $normalized = [];
        foreach ($roleMap as $from => $to) {
            $normalized[(string) $from] = array_map('strval', (array) $to);
        }
        ksort($normalized);

        return [
            'instance' => $instance,
            'role_map' => $normalized,
            'users' => \count($links),
            'linked' => \count(array_filter($links, static fn (array $l): bool => [] !== $l['roles'])),
            'links' => $links,
        ];
    }
}
