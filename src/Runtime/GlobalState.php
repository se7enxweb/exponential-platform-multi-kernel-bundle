<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Runtime;

/**
 * A snapshot of the process state a foreign kernel can change (MKB-R03): the superglobals, the
 * working directory, the error and exception handlers, locale, timezone, the output-buffer level,
 * the watched ini values and the session reference.
 */
final class GlobalState
{
    /**
     * @var array<string, array<mixed>>
     *
     * @readonly
     */
    public array $superglobals;
    /**
     * @readonly
     *
     * @var string|false
     */
    public $cwd;
    /**
     * @var mixed
     *
     * @readonly
     */
    public $errorHandler;
    /**
     * @var mixed
     *
     * @readonly
     */
    public $exceptionHandler;
    /**
     * @var array<int, string|false>
     *
     * @readonly
     */
    public array $locale;
    /**
     * @readonly
     */
    public string $timezone;
    /**
     * @readonly
     */
    public int $obLevel;
    /**
     * @var array<string, string|false>
     *
     * @readonly
     */
    public array $ini;
    /**
     * @readonly
     */
    public bool $sessionSet;
    /**
     * @readonly
     *
     * @var mixed
     */
    public $session;
    /**
     * Ini values a foreign kernel commonly changes.
     *
     * @var mixed[]
     */
    public const WATCHED_INI = [
        'display_errors',
        'error_reporting',
        'memory_limit',
        'max_execution_time',
        'default_charset',
        'precision',
        'serialize_precision',
        'session.name',
        'session.cookie_path',
        'session.cookie_domain',
        'session.save_handler',
        'session.save_path',
        'arg_separator.output',
        'url_rewriter.tags',
        'date.timezone',
    ];

    /**
     * @param array<string, array<mixed>> $superglobals
     * @param array<string, string|false> $ini
     * @param array<int, string|false>    $locale
     * @param mixed                       $errorHandler
     * @param mixed                       $exceptionHandler
     * @param string|false                $cwd
     * @param mixed                       $session
     */
    private function __construct(array $superglobals, $cwd, $errorHandler, $exceptionHandler, array $locale, string $timezone, int $obLevel, array $ini, bool $sessionSet, $session)
    {
        $this->superglobals = $superglobals;
        $this->cwd = $cwd;
        $this->errorHandler = $errorHandler;
        $this->exceptionHandler = $exceptionHandler;
        $this->locale = $locale;
        $this->timezone = $timezone;
        $this->obLevel = $obLevel;
        $this->ini = $ini;
        $this->sessionSet = $sessionSet;
        $this->session = $session;
    }

    public static function capture(): self
    {
        $errorHandler = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        $exceptionHandler = set_exception_handler(null);
        restore_exception_handler();

        $ini = [];
        foreach (self::WATCHED_INI as $key) {
            $ini[$key] = ini_get($key);
        }

        return new self(
            [
                '_SERVER' => $_SERVER,
                '_GET' => $_GET,
                '_POST' => $_POST,
                '_COOKIE' => $_COOKIE,
                '_FILES' => $_FILES,
                '_REQUEST' => $_REQUEST,
                '_ENV' => $_ENV,
            ],
            getcwd(),
            $errorHandler,
            $exceptionHandler,
            [
                LC_CTYPE => setlocale(LC_CTYPE, '0'),
                LC_NUMERIC => setlocale(LC_NUMERIC, '0'),
                LC_TIME => setlocale(LC_TIME, '0'),
                LC_COLLATE => setlocale(LC_COLLATE, '0'),
                LC_MONETARY => setlocale(LC_MONETARY, '0'),
                LC_MESSAGES => setlocale(LC_MESSAGES, '0'),
            ],
            date_default_timezone_get(),
            ob_get_level(),
            $ini,
            array_key_exists('_SESSION', $GLOBALS),
            $GLOBALS['_SESSION'] ?? null,
        );
    }

    /**
     * Restores this snapshot. Output buffers opened since the snapshot are closed and their content
     * is returned, so the caller decides what happens to it.
     */
    public function restore(bool $session = true): string
    {
        $leaked = '';
        while (ob_get_level() > $this->obLevel) {
            $leaked = (string) ob_get_clean() . $leaked;
        }

        $_SERVER = $this->superglobals['_SERVER'];
        $_GET = $this->superglobals['_GET'];
        $_POST = $this->superglobals['_POST'];
        $_COOKIE = $this->superglobals['_COOKIE'];
        $_FILES = $this->superglobals['_FILES'];
        $_REQUEST = $this->superglobals['_REQUEST'];
        $_ENV = $this->superglobals['_ENV'];

        // A kernel that shares the platform's session (legacy, through the legacy bridge) writes into
        // it on purpose; its callers restore everything but the session.
        if ($session) {
            if ($this->sessionSet) {
                $GLOBALS['_SESSION'] = $this->session;
            } else {
                unset($GLOBALS['_SESSION']);
            }
        }

        if (false !== $this->cwd && getcwd() !== $this->cwd) {
            chdir($this->cwd);
        }

        // Pop the handlers the foreign code pushed, so the stacks stay balanced in long-running
        // workers; push the platform's own back only if the foreign code popped below it.
        self::unwind(
            static function () {
                $current = set_error_handler(static fn (): bool => false);
                restore_error_handler();

                return $current;
            },
            static fn (): bool => restore_error_handler(),
            fn () => set_error_handler($this->errorHandler),
            $this->errorHandler,
        );
        self::unwind(
            static function () {
                $current = set_exception_handler(null);
                restore_exception_handler();

                return $current;
            },
            static fn (): bool => restore_exception_handler(),
            fn () => set_exception_handler($this->exceptionHandler),
            $this->exceptionHandler,
        );

        foreach ($this->locale as $category => $value) {
            if (false !== $value) {
                setlocale($category, $value);
            }
        }
        date_default_timezone_set($this->timezone);

        foreach ($this->ini as $key => $value) {
            if (false !== $value && ini_get($key) !== $value) {
                @ini_set($key, $value);
            }
        }

        return $leaked;
    }

    /**
     * @var int
     */
    private const MAX_UNWIND = 64;

    /**
     * @param mixed $saved
     */
    private static function unwind(\Closure $current, \Closure $pop, \Closure $push, $saved): void
    {
        for ($i = 0; $i < self::MAX_UNWIND; ++$i) {
            $now = $current();
            if ($now === $saved || (\is_array($now) && $now == $saved)) {
                return;
            }
            if (null === $now) {
                break;
            }
            $pop();
        }
        if (null !== $saved || null !== $current()) {
            $push();
        }
    }

    /**
     * Names the parts that differ from another snapshot ("_SERVER", "cwd", "error_handler", ...),
     * for diagnostics when a fingerprint does not match.
     *
     * @return list<string>
     */
    public function diff(self $other): array
    {
        $out = [];
        foreach ($this->superglobals as $name => $value) {
            if ($value !== ($other->superglobals[$name] ?? null)) {
                $keys = array_keys(array_diff_key($value, $other->superglobals[$name] ?? []) + array_diff_key($other->superglobals[$name] ?? [], $value));
                foreach ($value as $k => $v) {
                    if (\array_key_exists($k, $other->superglobals[$name] ?? []) && $other->superglobals[$name][$k] !== $v) {
                        $keys[] = $k;
                    }
                }
                $out[] = $name . '[' . implode(',', \array_slice($keys, 0, 10)) . ']';
            }
        }
        foreach (['cwd', 'locale', 'timezone', 'obLevel', 'ini', 'sessionSet', 'session'] as $p) {
            if ($this->{$p} !== $other->{$p}) {
                $out[] = $p;
            }
        }
        if ($this->errorHandler !== $other->errorHandler) {
            $out[] = 'error_handler';
        }
        if ($this->exceptionHandler !== $other->exceptionHandler) {
            $out[] = 'exception_handler';
        }

        return $out;
    }

    /**
     * A comparable fingerprint of the state, used by tests and by `kernel:doctor` to prove that
     * nothing leaked across a foreign call.
     */
    public function fingerprint(): string
    {
        $handler = static function ($h): string {
            if (null === $h) {
                return 'null';
            }
            if ($h instanceof \Closure) {
                return 'closure#' . spl_object_id($h);
            }
            if (\is_array($h)) {
                return (\is_object($h[0]) ? get_class($h[0]) . '#' . spl_object_id($h[0]) : (string) $h[0]) . '::' . $h[1];
            }

            return \is_object($h) ? get_class($h) . '#' . spl_object_id($h) : (string) $h;
        };

        return hash('sha256', serialize([
            $this->superglobals,
            $this->cwd,
            $handler($this->errorHandler),
            $handler($this->exceptionHandler),
            $this->locale,
            $this->timezone,
            $this->obLevel,
            $this->ini,
            $this->sessionSet,
            $this->session,
        ]));
    }
}
