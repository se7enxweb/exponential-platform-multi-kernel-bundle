<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Runtime;

/**
 * PHP has one native session per process. A foreign kernel that starts its own native session
 * (Drupal, a Symfony app with native storage) fails with "already started" while the platform's
 * session is open, or worse, reads and writes the platform's session (MKB-R14).
 *
 * The switch closes the platform's session before the foreign code runs and reopens it, with the
 * same name, id, save handler and data, afterwards. The foreign session is closed (written) first.
 *
 * PHP cannot tell which save handler object is registered, so the caller passes a closure that
 * registers the platform's handler again (for Symfony: `$storage->setSaveHandler($storage->getSaveHandler())`).
 * Without one, the native handler named by session.save_handler is restored.
 */
final class NativeSessionSwitch
{
    /**
     * @var (\Closure(): void)|null
     *
     * @readonly
     */
    private ?\Closure $restoreHandler = null;
    /** @var array{name: string|false, id: string|false, handler: string|false, path: string|false, cookie: array<string, mixed>}|null */
    private ?array $saved = null;

    /** @param (\Closure(): void)|null $restoreHandler */
    public function __construct(?\Closure $restoreHandler = null)
    {
        $this->restoreHandler = $restoreHandler;
    }

    /** Closes the platform session, if one is open. */
    public function enter(): void
    {
        $this->saved = null;
        if (\PHP_SESSION_ACTIVE !== session_status()) {
            return;
        }
        $this->saved = [
            'name' => session_name(),
            'id' => session_id(),
            'handler' => ini_get('session.save_handler'),
            'path' => ini_get('session.save_path'),
            'cookie' => session_get_cookie_params(),
        ];
        session_write_close();
        unset($GLOBALS['_SESSION']);
        session_id('');
    }

    /** Closes whatever session the foreign code opened and reopens the platform's. */
    public function leave(): void
    {
        if (\PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        unset($GLOBALS['_SESSION']);
        if (null === $this->saved) {
            return;
        }
        $saved = $this->saved;
        $this->saved = null;

        if (null !== $this->restoreHandler) {
            ($this->restoreHandler)();
        } elseif (false !== $saved['handler'] && 'user' !== $saved['handler']) {
            ini_set('session.save_handler', $saved['handler']);
            if (false !== $saved['path']) {
                ini_set('session.save_path', $saved['path']);
            }
        }
        if (false !== $saved['name']) {
            session_name($saved['name']);
        }
        if (filter_var(ini_get('session.use_cookies'), FILTER_VALIDATE_BOOLEAN)) {
            session_set_cookie_params($saved['cookie']);
        }
        if (false !== $saved['id']) {
            session_id($saved['id']);
        }
        // The visitor already holds the platform cookie; do not send it again.
        session_start(['use_cookies' => 0, 'cache_limiter' => '']);
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function around(callable $callback)
    {
        $this->enter();
        try {
            return $callback();
        } finally {
            $this->leave();
        }
    }
}
