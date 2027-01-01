#!/usr/bin/env bash
# Runs a plugin of the library inside the test case of WordPress itself
# (WP_UnitTestCase), from the package of the same WordPress major. It has an
# older PHPUnit, so its dependencies are apart. Takes the variables of the
# integration suite (tests/Integration/README.md).
set -euo pipefail

: "${WORDPRESS_DIR:?}" "${WORDPRESS_MAJOR:?}" "${WORDPRESS_DB_NAME:?}" "${WORDPRESS_DB_USER:?}" "${WORDPRESS_DB_HOST:?}"

cd "$(dirname "$0")/../tests/WpUnitTestCase"
composer update --no-interaction --no-progress --with "wp-phpunit/wp-phpunit:~${WORDPRESS_MAJOR}.0"
../../.cache/wp-unit-test-case/bin/phpunit
