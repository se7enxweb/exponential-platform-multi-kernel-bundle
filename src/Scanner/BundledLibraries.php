<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/**
 * Third-party libraries a kernel ships inside its own tree and loads only through an autoloader
 * that is registered after the platform's (CodeIgniter's ThirdParty/, Joomla's libraries/vendor/).
 * When the platform already has a class of the same name, the platform's copy is the one that
 * loads and the kernel's copy never does: no fatal error, but the kernel runs against the
 * platform's version of that library. Such class collisions are reported as "bundled", not as a
 * clash; `kernel:doctor` lists them so the versions can be compared.
 *
 * Functions and constants count as bundled only where the library tree has its own Composer
 * autoloader and the file is not one of its eager "files" (composer/autoload_files.php): such a
 * file only loads with its class. Eagerly loaded files keep their normal severity.
 *
 * Not listed on purpose: WordPress's bundled libraries (Requests, PHPMailer, SimplePie, ...).
 * WordPress loads them with require_once, not through an autoloader, so a class the platform
 * already loaded is a fatal "Cannot declare class" there.
 */
final class BundledLibraries
{
    /** @var array<string, list<string>> */
    public const array PATTERNS = [
        'codeigniter' => ['ThirdParty/*'],
        'joomla' => ['libraries/vendor/*'],
    ];

    /** @return list<string> */
    public static function patterns(?string $kernel): array
    {
        return null === $kernel ? [] : (self::PATTERNS[$kernel] ?? []);
    }
}
