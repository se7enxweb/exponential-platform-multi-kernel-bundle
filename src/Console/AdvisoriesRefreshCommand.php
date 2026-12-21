<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Doctor\AdvisoryReference;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * `exponential:kernel:advisories:refresh`: rebuilds the fork-evidence reference that
 * `kernel:doctor` compares Composer advisory ignores with, from the nexus projects' composer.json
 * (a file or a URL).
 *
 * It only changes the reference: the project's composer.json, and with it Composer's advisory
 * block, is never touched. Entries that do not name the 7x fork release with the fix are left
 * out and reported. A token for a private source is read from an environment variable and only
 * sent to that source.
 */
final class AdvisoriesRefreshCommand extends Command
{
    /**
     * @readonly
     */
    private string $projectDir;
    /** @var string */
    protected static $defaultName = 'exponential:kernel:advisories:refresh';

    /** @var string */
    protected static $defaultDescription = 'Refreshes the fork-evidence reference list of documented advisory ignores';

    public const DEFAULT_SOURCE = 'https://raw.githubusercontent.com/se7enxweb/cjw-exponential-platform-nexus/master/composer.json';

    private const MAX_BYTES = 2097152;

    public function __construct(
        string $projectDir
    ) {
        $this->projectDir = $projectDir;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:advisories:refresh'));
        $this
            ->setName((string) self::$defaultName)
            ->setDescription((string) self::$defaultDescription)
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Source composer.json: a file or an https:// URL', self::DEFAULT_SOURCE)
            ->addOption('token-env', null, InputOption::VALUE_REQUIRED, 'Environment variable with a token for a private https source (sent as a bearer token)')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Where to write the reference (default: config/exponential_multi_kernel/fork-evidence.json)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the changes, write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $from = (string) $input->getOption('from');
        $target = (string) ($input->getOption('output') ?? rtrim($this->projectDir, '/') . '/' . AdvisoryReference::PROJECT_FILE);

        try {
            $json = $this->read($from, $input->getOption('token-env'));
            $built = AdvisoryReference::fromComposerJson($json);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }
        if ([] === $built['entries']) {
            $output->writeln('<error>The source has no documented entries; the reference is left as it is.</error>');

            return ExitCode::REFUSED;
        }

        $current = AdvisoryReference::effective($this->projectDir);
        $diff = AdvisoryReference::diff(AdvisoryReference::entries($current), $built['entries']);
        $output->writeln(sprintf('Source:   %s', $from));
        $output->writeln(sprintf('Current:  %s (%d entries)', $current, \count(AdvisoryReference::entries($current))));
        $output->writeln(sprintf('New:      %d documented entries; %d added, %d removed, %d changed', \count($built['entries']), \count($diff['added']), \count($diff['removed']), \count($diff['changed'])));
        foreach (['added', 'removed', 'changed'] as $kind) {
            foreach ($diff[$kind] as $id) {
                $output->writeln(sprintf('  %-8s %s', $kind, $id));
            }
        }
        foreach ($built['rejected'] as $id => $why) {
            $output->writeln(sprintf('<comment>  left out %s: %s</comment>', $id, $why));
        }

        if ($input->getOption('dry-run')) {
            $output->writeln('Dry run: nothing written.');

            return ExitCode::OK;
        }
        $source = preg_match('#^https?://#', $from) ? (string) preg_replace('#^(https?://)[^/@]*@#', '$1', $from) : basename($from);
        (new Filesystem())->dumpFile($target, AdvisoryReference::encode($built['entries'], $source, hash('sha256', $json), gmdate('Y-m-d')));
        $output->writeln(sprintf('Written:  %s. The project\'s composer.json is unchanged; run exponential:kernel:doctor to compare.', $target));

        return [] !== $built['rejected'] ? ExitCode::WARNINGS : ExitCode::OK;
    }

    /**
     * @param mixed $tokenEnv
     */
    private function read(string $from, $tokenEnv): string
    {
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $from)) {
            if (!is_file($from) || filesize($from) > self::MAX_BYTES) {
                throw new \RuntimeException(sprintf('Cannot read %s.', $from));
            }

            return (string) file_get_contents($from);
        }
        if (0 !== strncmp($from, 'https://', strlen('https://'))) {
            throw new \RuntimeException('Only https:// sources are read.');
        }
        $headers = ['User-Agent: exponential-mkb', 'Accept: application/json, text/plain'];
        if (null !== $tokenEnv && '' !== (string) $tokenEnv) {
            $token = getenv((string) $tokenEnv);
            if (false === $token || '' === $token) {
                throw new \RuntimeException(sprintf('Environment variable %s is empty.', (string) $tokenEnv));
            }
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $context = stream_context_create([
            'http' => ['header' => implode("\r\n", $headers), 'timeout' => 20, 'follow_location' => 0, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = false;
        $status = 0;
        $handle = @fopen($from, 'r', false, $context);
        if (false !== $handle) {
            foreach ((array) (stream_get_meta_data($handle)['wrapper_data'] ?? []) as $line) {
                if (\is_string($line) && preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                }
            }
            $body = stream_get_contents($handle, self::MAX_BYTES + 1);
            fclose($handle);
        }
        if (false === $body || 200 !== $status) {
            throw new \RuntimeException(sprintf('Fetching %s failed (HTTP %d). A private source needs --token-env.', $from, $status));
        }
        if (\strlen($body) > self::MAX_BYTES) {
            throw new \RuntimeException('The source is larger than 2 MiB; refused.');
        }

        return $body;
    }
}
