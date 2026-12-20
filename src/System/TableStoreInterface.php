<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/**
 * The tables an instance owns, by prefix (decision 6): listed, dumped before anything is dropped,
 * dropped, and loaded back from the dump when a purge is rolled back.
 */
interface TableStoreInterface extends TablePrefixCheckerInterface
{
    /**
     * Writes CREATE TABLE and INSERT statements for the tables to $file.
     *
     * @param list<string> $tables
     */
    public function dump(string $dsn, array $tables, string $file): void;

    /** @param list<string> $tables */
    public function drop(string $dsn, array $tables): void;

    /** Runs a dump written by dump() again. */
    public function restore(string $dsn, string $file): void;
}
