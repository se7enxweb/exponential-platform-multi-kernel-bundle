<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/** Lists the tables that already use a prefix, so a new instance never shares one (decision 6). */
interface TablePrefixCheckerInterface
{
    /**
     * @return list<string>|null the tables found, or null when the database cannot be checked
     */
    public function tablesWithPrefix(string $dsn, string $prefix): ?array;
}
