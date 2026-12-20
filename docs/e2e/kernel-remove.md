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

## With a bridge's steps: Joomla outside the project (2026-12-20)

Joomla 6.2.2 with its root outside the project and 76 `jos_` tables in its own database
(`configuration.php`), the Joomla bridge installed in the test project:

1. The plan lists what the bridge found (`Bridge: Joomla database: 76 tables with prefix "jos_"`,
   `Bridge: Joomla companion plugin ...`) and the steps `backup`, `config`, `database` (dump, then
   drop), `companion` (move into the backup).
2. `--purge --yes --confirm-name=portal`: exit 0; no `jos_` table left; the plugin moved into the
   backup next to `database-joomla-database.sql`.
3. Put back from the backup alone: configuration byte-identical, plugin files identical,
   `CHECKSUM TABLE` of all 76 tables identical.

The bridges' own rules, unit-tested on every branch: a database of the instance's own is dumped
before it is dropped and loaded back in the rollback; the platform's own database is never
emptied; a non-MySQL database is named in the plan and left alone; a Drupal module or Joomla
plugin outside the project moves only when the database is purged too (a registered extension
that is missing breaks a site that keeps its database); a Laravel application outside the project
gets its middleware unregistered from `bootstrap/app.php`, backed up first.
