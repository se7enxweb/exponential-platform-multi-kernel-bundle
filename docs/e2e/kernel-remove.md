# End to end: `exponential:kernel:remove` (2026-12-20)

Build host only: the DXP 6.x test project, a proxied WordPress instance `news` (directory
`wordpress/news` inside the project, table prefix `wp_news_`), two tables with that prefix in a
throwaway MariaDB.

1. `--purge --yes` without `--confirm-name`: refused, exit 2, nothing changed.
2. `--purge --yes --confirm-name=news`: backup (configuration file, `tables.sql` mode 0600,
   `manifest.json`), configuration, files moved into the backup, tables dropped. Exit 0.
3. Put back from the backup alone (move the directory back, copy the configuration back, load
   `tables.sql` with `PdoTableStore::restore()`): configuration byte-identical, every file's SHA-256
   identical, `CHECKSUM TABLE` identical.
4. `--refuse-if-data` on the Drupal instance (root outside the project): exit 2, configuration
   unchanged. The default (`--keep-data`) took out the registration only.

`PdoTableStore` round trip on its own (450 rows with `;`, newlines, the statement separator, quotes,
backslashes, 4-byte UTF-8, NULLs, a BLOB): dump, drop, restore, `CHECKSUM TABLE` identical.
