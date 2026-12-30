# The cases of middag-io/test-cases on WordPress

[`middag-io/test-cases`](https://github.com/middag-io/tests-middag-cases) says in
JSON what a library has to do, with no code. This folder runs them against this
library, on a real WordPress and a real database, with the classes of the same
folder of [`middag-io/framework`](https://github.com/middag-io/middag-php-framework/blob/main/tests/Cases/README.md).
That README says what a set, an adapter, `known()` and `elsewhere()` are. Here is
only what WordPress adds.

```bash
composer test:cases                          # every set
composer test:cases -- --testsuite queue     # one set
composer test:cases:break -- queue           # breaks the library on purpose, and says which cases notice
```

## What it needs

The archive of a release of the framework has no `tests/`, so after each install:

```bash
composer reinstall middag-io/framework --prefer-source
```

A WordPress with Action Scheduler, which the integration suite uses too:

```bash
bin/wp-integration-setup.sh 7.2 "$PWD/.wordpress/7.2"
```

And these variables:

| Variable | What it is |
|---|---|
| `WORDPRESS_DIR` | The folder of that WordPress. The files that the cases upload go beside it, so it is not under the temporary folder of the system, which the private store refuses. |
| `WORDPRESS_DB_HOST` | The server, such as `127.0.0.1:3306`. |
| `WORDPRESS_DB_USER`, `WORDPRESS_DB_PASSWORD` | Who may create a database: each process makes one of its own, and takes it away at the end. |
| `FAKETIME_LIBRARY` | The file of [libfaketime](https://github.com/wolfcw/libfaketime), only for `schedule`: each run is another process, and the database compares its hour. On Ubuntu it is in the package `libfaketime`. |

The extensions are `curl`, `intl`, `mysqli`, `pcntl`, `pdo_mysql` and `posix`. The
command turns the function `gethostbyname()` of PHP off, because WordPress asks it
for an address, and `Host/name-server.php` answers in its place.

## What is in the folder

| File | What it is |
|---|---|
| `Host` | WordPress in the place of an application with no host: `HostedApplication` makes a plugin of the application of a set, and `web.php` serves the site by HTTP. |
| `<Set>/<Set>CasesTest.php` | The test of the set, and what differs in WordPress. |
| `<Set>/<Set>Adapter.php` | Only where a step is not asked as with no host. The other sets use the adapter of the framework. |
| `<Set>/App/src` | A class of the application of the framework that has to be another one in WordPress. It has the same name, and is loaded in its place. |
| `<Set>/breaks.php` | What `composer test:cases:break` breaks, in `src/` of this library. A set with none runs only code of the framework, which has its own breaks. |

`ofTheFramework()` takes from the test of the framework what differs there too,
because the code that answers is the same. An entry written here is of WordPress.

`EverySetIsReadTest` compares the lists and the breaks with the package. The sets
`grants`, `password-hashing` and `rate-limit` are not here: in WordPress the roles
and the password are of the host, and this library has no limit of tries.
