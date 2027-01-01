# Integration suite

The unit suite (`composer test`) boots on the hand-written stubs in
`tests/stubs`. This suite boots a real WordPress instead, on a real MySQL
or MariaDB database, and exercises the adapter against it: the `$wpdb` connection adapter
and SQL dialect, options and the Settings API, the hook bridge, WP-Cron
registration, attribute REST routes dispatched through the REST kernel,
text-domain translation, and the messenger (`tests/Integration/Bus`) on a
real Action Scheduler. It has its own configuration
(`phpunit.integration.xml`) and bootstrap; the unit suite excludes this
directory.

CI runs it once per supported WordPress major (the ones in the README), on the newest patch release of each, against each LTS series
of MySQL (8.0, 8.4) and MariaDB (10.11, 11.4).

## Order and coverage

`phpunit.integration.xml` runs the suite in the order the WordPress
consumers (the demo's WordPress shell and the WordPress boilerplate) use the
`@api` types, so a break in what they name shows first:

1. **Consumer surface** (`tests/Integration/Consumer`): the types the
   consumers name that no other test here reaches, wired as they wire them
   (`Consumer/Fixture/ConsumerKernel`): the admin menu with its fallback
   (`AdminRouteRegistrar`, `MenuPage`, `AdminPageFallbackInterface`), the
   capability registrar, the messenger's WP-CLI commands, the settings field
   types, the post type definitions, the privacy registrar with a provider
   factory, and the Action Scheduler check.
2. **Kernel and boot**: `WpKernel`, `WpBootstrap`, `WpPluginOptions`.
3. **HTTP entries and routing**: the router, the REST and front registrars,
   the controllers, the request factory, the session, the gate.
4. **Settings**, 5. **Messenger**, 6. **Database**, then the rest.

## Run it locally

1. Start a MySQL or MariaDB database, for example MySQL 8.4 (`mariadb:11.4`
   takes the same variables):

   ```bash
   docker run -d --name wp-integration-db -p 127.0.0.1:33306:3306 \
     -e MYSQL_DATABASE=wordpress -e MYSQL_USER=wordpress \
     -e MYSQL_PASSWORD=wordpress -e MYSQL_ROOT_PASSWORD=wordpress mysql:8.4
   ```

   One test makes the server only read for a moment, which its root alone may do.
   When its password is another one, say it in `WORDPRESS_DB_ROOT_PASSWORD`.

2. Download a WordPress major (the newest patch release, checksum verified)
   into `.wordpress/<major>` (gitignored). The script also installs Action
   Scheduler (version and SHA-256 pinned in the script) as a plugin of the
   tree, with a must-use loader that includes it before `plugins_loaded`, as
   a plugin does from its main file:

   ```bash
   bin/wp-integration-setup.sh 7.2
   ```

3. Run the suite:

   ```bash
   WORDPRESS_DIR="$PWD/.wordpress/7.2" WORDPRESS_MAJOR=7.2 \
   WORDPRESS_DB_HOST=127.0.0.1:33306 WORDPRESS_DB_NAME=wordpress \
   WORDPRESS_DB_USER=wordpress WORDPRESS_DB_PASSWORD=wordpress \
   composer test:integration
   ```

The bootstrap drops every table with the `wp_` prefix in that database and
installs a fresh site on each run, so point it at a database used for nothing
else. `WORDPRESS_DB_NAME`, `WORDPRESS_DB_USER` and `WORDPRESS_DB_HOST` are
required: the generated `wp-config.php` refuses to run without them instead of
falling back to a guessed database. `WORDPRESS_MAJOR` is optional; when set, a test asserts that the loaded
WordPress belongs to that major.

## A plugin inside `WP_UnitTestCase`

`tests/WpUnitTestCase` installs, activates and deletes a plugin inside the test
case of WordPress itself, which turns `autocommit` off, opens a transaction
before each test and undoes it after. It has dependencies of its own, because
that class needs PHPUnit 9. It takes the same variables and puts a site of its
own, `wputc_`, in the same database:

```bash
composer test:wp-unit-test-case
```

## The multisite suite

`tests/Integration/Multisite` runs the WP-011 multisite rules on a real
WordPress network: network activation and deactivation, a site created or
deleted on the network, the repair of a site whose activation failed when
the network created it, and the uninstall of every site. It has its own
configuration (`phpunit.multisite.xml`) and bootstrap, on the same tree and
database variables:

```bash
WORDPRESS_DIR="$PWD/.wordpress/7.2" WORDPRESS_MAJOR=7.2 \
WORDPRESS_DB_HOST=127.0.0.1:33306 WORDPRESS_DB_NAME=wordpress \
WORDPRESS_DB_USER=wordpress WORDPRESS_DB_PASSWORD=wordpress \
composer test:multisite
```

The bootstrap sets `WORDPRESS_MULTISITE=1`, so the generated `wp-config.php`
uses the table prefix `wpms_` and defines the network constants; its
installer drops every `wpms_` table, installs the first site, then the
network, as WordPress's own network setup does. The two suites can share one
database. A tree prepared before this suite existed needs
`bin/wp-integration-setup.sh` again, to rewrite its `wp-config.php`.

The HTTP client tests (`tests/Integration/Http/Client`) start two `php -S`
servers on one free port, on `127.0.0.1` and on `[::1]`, so the IPv6 loopback
must be up. They stub no WordPress function: the site's `home` and `siteurl`
are filtered to a name the system cannot resolve, and the guard's DNS seam
answers for it, so a request that reaches a server was connected to the
address the guard checked. The cases that need a constant WordPress reads once
(`WP_ACCESSIBLE_HOSTS`, `WP_PROXY_*`) run `Fixture/client-probe.php` in a
process of their own. One case lets curl try a public address that does not
answer on the test port, with a one-second timeout, and asserts that no local
server got the request.
