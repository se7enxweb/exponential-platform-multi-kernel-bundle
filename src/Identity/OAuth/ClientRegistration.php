<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity\OAuth;

use Exponential\MultiKernel\Add\AddRefusedException;
use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\System\CommandRunnerInterface;

/**
 * `kernel:add --identity=oauth` (MKB-R16): the instance becomes a public OAuth client of the
 * platform's Exponential (authorization code with PKCE S256, no secret), registered with
 * Exponential's own `exp:oauth:client create` (bin/php/expoauthclient.php, 6.0.15 and later).
 * The client id is fixed (`exp-mkb-<site>-<name>`), so a second run finds it instead of creating
 * another. A client is never deleted by a rollback: the command has no delete action; it is removed
 * in Setup > oAuth admin. PHP 7.4 syntax: every branch.
 */
final class ClientRegistration
{
    public const SCRIPT = 'bin/php/expoauthclient.php';

    /** @var CommandRunnerInterface */
    private $commands;

    /** @var string */
    private $php;

    public function __construct(CommandRunnerInterface $commands, string $php = PHP_BINARY)
    {
        $this->commands = $commands;
        $this->php = $php;
    }

    public static function clientId(string $site, string $name): string
    {
        $id = 'exp-mkb-' . strtolower((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $site . '-' . $name));

        return (string) substr(trim($id, '-'), 0, 64);
    }

    /**
     * @param list<string> $redirectUris
     *
     * @throws AddRefusedException when the Exponential installation cannot register clients
     */
    public function step(string $legacyRoot, string $clientId, string $displayName, array $redirectUris, ?string &$registered = null): AddStep
    {
        $legacyRoot = rtrim($legacyRoot, '/');
        if (!is_file($legacyRoot . '/' . self::SCRIPT)) {
            throw new AddRefusedException(sprintf('%s has no %s: --identity=oauth needs Exponential 6.0.15 or later (its OAuth server with PKCE). Pass --legacy-root, or use --identity=assertion.', $legacyRoot, self::SCRIPT));
        }
        if ([] === $redirectUris) {
            throw new AddRefusedException('--identity=oauth needs a redirect URI (--oauth-redirect-uri, or a public base URL).');
        }
        $base = ['env', '-C', $legacyRoot, $this->php, self::SCRIPT];
        // Exponential's scripts refuse to run as root unless told so (a container or a build host).
        $root = \function_exists('posix_geteuid') && 0 === posix_geteuid() ? ['--allow-root-user'] : [];
        $show = array_merge($base, ['show', $clientId, '--json'], $root);
        $create = array_merge($base, ['create', '--name=' . $displayName, '--public', '--client-id=' . $clientId, '--json'], $root);
        foreach ($redirectUris as $uri) {
            $create[] = '--redirect-uri=' . $uri;
        }
        $commands = $this->commands;

        return new AddStep(
            'oauth',
            sprintf('register the public OAuth client %s in Exponential (PKCE S256, redirect %s)', $clientId, implode(', ', $redirectUris)),
            ['client_id' => $clientId, 'redirect_uris' => $redirectUris, 'command' => implode(' ', \array_slice($create, 3))],
            static function () use ($commands, $show, $create, $clientId, &$registered): void {
                $existing = $commands->run($show);
                if (0 === $existing['code'] && null !== self::parseClientId($existing['output'])) {
                    $registered = 'existing';

                    return;
                }
                $result = $commands->run($create);
                $id = self::parseClientId($result['output']);
                if (0 !== $result['code'] || $id !== $clientId) {
                    throw new \RuntimeException('Exponential refused the OAuth client: ' . trim($result['output']));
                }
                $registered = 'created';
            },
        );
    }

    /** The client id in exp:oauth:client's JSON output, or null. */
    public static function parseClientId(string $output): ?string
    {
        $start = strpos($output, '{');
        if (false === $start) {
            return null;
        }
        $data = json_decode((string) substr($output, $start, (int) strrpos($output, '}') - $start + 1), true);
        if (!\is_array($data)) {
            return null;
        }
        $row = isset($data['client_id']) ? $data : ($data['client'] ?? ($data[0] ?? null));

        return \is_array($row) && \is_string($row['client_id'] ?? null) ? $row['client_id'] : null;
    }
}
