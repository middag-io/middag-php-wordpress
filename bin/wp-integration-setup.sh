#!/usr/bin/env bash
#
# Prepares a real WordPress tree for the integration suite.
#
# Usage: bin/wp-integration-setup.sh <major> [target-dir]
#
# Resolves the newest patch release of the WordPress major (for example 7.1
# gives 7.1.4) from the api.wordpress.org stable-check list, downloads the
# official zip from wordpress.org, verifies its SHA-1 against the published
# checksum, unpacks it into target-dir (default .wordpress/<major>) and writes
# a wp-config.php that reads the database settings from the environment:
# WORDPRESS_DB_HOST, WORDPRESS_DB_NAME, WORDPRESS_DB_USER and
# WORDPRESS_DB_PASSWORD. The database itself is installed by the integration
# bootstrap. With WORDPRESS_MULTISITE=1 the same tree runs as a network under
# the prefix wpms_ (phpunit.multisite.xml). It also installs Action Scheduler (the version and SHA-256 pinned
# below, from downloads.wordpress.org) as a plugin of the tree and a
# must-use loader that includes it before plugins_loaded, as a plugin that
# ships it does from its main file (WP-010). Prints the target directory on
# success.

set -euo pipefail

readonly STABLE_CHECK_URL='https://api.wordpress.org/core/stable-check/1.0/'
readonly DOWNLOAD_BASE_URL='https://wordpress.org'
readonly ACTION_SCHEDULER_VERSION='3.9.3'
readonly ACTION_SCHEDULER_SHA256='c4a441be948a1730ddc564607442e25e99c03e0f8ab2ee7719420545522112eb'
readonly ACTION_SCHEDULER_URL="https://downloads.wordpress.org/plugin/action-scheduler.${ACTION_SCHEDULER_VERSION}.zip"

die() {
    echo "wp-integration-setup: $*" >&2
    exit 1
}

major="${1:-}"
[[ "$major" =~ ^[0-9]+\.[0-9]+$ ]] || die "usage: $0 <major, for example 7.1> [target-dir]"

target="${2:-.wordpress/$major}"
php_bin="${PHP_BINARY:-php}"

command -v curl >/dev/null || die 'curl is required'
command -v unzip >/dev/null || die 'unzip is required'

# Newest release of the major: "7.1" itself or any "7.1.N".
version="$(curl -fsSL "$STABLE_CHECK_URL" | "$php_bin" -r '
    $major = $argv[1];
    $releases = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $matches = array_filter(
        array_map("strval", array_keys($releases)),
        static fn (string $v): bool => preg_match("/^" . preg_quote($major, "/") . "(\\.\\d+)?$/", $v) === 1,
    );
    usort($matches, "version_compare");
    echo end($matches) ?: "";
' "$major")"
[[ -n "$version" ]] || die "no WordPress release found for major $major"

if [[ -f "$target/wp-includes/version.php" ]] && grep -q "\$wp_version = '$version';" "$target/wp-includes/version.php"; then
    echo "WordPress $version already in $target" >&2
else
    mkdir -p "$(dirname "$target")"
    work="$(mktemp -d "${target%/}.download.XXXXXX")"
    trap 'rm -rf "$work"' EXIT

    zip="$work/wordpress-$version.zip"
    curl -fsSL -o "$zip" "$DOWNLOAD_BASE_URL/wordpress-$version.zip"
    expected="$(curl -fsSL "$DOWNLOAD_BASE_URL/wordpress-$version.zip.sha1" | tr -d '[:space:]')"
    actual="$("$php_bin" -r 'echo sha1_file($argv[1]);' "$zip")"
    [[ -n "$expected" && "$expected" == "$actual" ]] || die "SHA-1 mismatch for wordpress-$version.zip (expected $expected, got $actual)"

    unzip -q "$zip" -d "$work"
    rm -rf "$target"
    mv "$work/wordpress" "$target"
    echo "WordPress $version unpacked in $target" >&2
fi

# Action Scheduler, pinned by version and SHA-256.
as_dir="$target/wp-content/plugins/action-scheduler"
if [[ -f "$as_dir/action-scheduler.php" ]] && grep -q "Version: $ACTION_SCHEDULER_VERSION\$" "$as_dir/action-scheduler.php"; then
    echo "Action Scheduler $ACTION_SCHEDULER_VERSION already in $as_dir" >&2
else
    as_work="$(mktemp -d "${target%/}.action-scheduler.XXXXXX")"
    as_zip="$as_work/action-scheduler.zip"
    curl -fsSL -o "$as_zip" "$ACTION_SCHEDULER_URL"
    as_actual="$("$php_bin" -r 'echo hash_file("sha256", $argv[1]);' "$as_zip")"
    if [[ "$as_actual" != "$ACTION_SCHEDULER_SHA256" ]]; then
        rm -rf "$as_work"
        die "SHA-256 mismatch for action-scheduler $ACTION_SCHEDULER_VERSION (expected $ACTION_SCHEDULER_SHA256, got $as_actual)"
    fi
    unzip -q "$as_zip" -d "$as_work"
    rm -rf "$as_dir"
    mv "$as_work/action-scheduler" "$as_dir"
    rm -rf "$as_work"
    echo "Action Scheduler $ACTION_SCHEDULER_VERSION unpacked in $as_dir" >&2
fi

mkdir -p "$target/wp-content/mu-plugins"
cat >"$target/wp-content/mu-plugins/action-scheduler-loader.php" <<'PHP'
<?php

// Written by bin/wp-integration-setup.sh: loads Action Scheduler before
// plugins_loaded, as a plugin that ships it does from its main file. The
// installer of the suite runs without it.
if (!defined('WP_INSTALLING') || !WP_INSTALLING) {
    require_once WP_CONTENT_DIR . '/plugins/action-scheduler/action-scheduler.php';
}
PHP

cat >"$target/wp-config.php" <<'PHP'
<?php

// Written by bin/wp-integration-setup.sh for the integration suite and for the
// cases of tests/Cases, which have settings of their own.
if (getenv('CASES_CONFIG') !== false) {
    require_once getenv('CASES_CONFIG');

    return;
}

// The suite drops every table with the prefix below, so the database is never
// guessed: each connection setting must come from the environment.
foreach (['WORDPRESS_DB_NAME', 'WORDPRESS_DB_USER', 'WORDPRESS_DB_HOST'] as $name) {
    if (getenv($name) === false || getenv($name) === '') {
        fwrite(STDERR, $name . " is not set; refusing to guess the integration database.\n");
        exit(1);
    }
}

define('DB_NAME', getenv('WORDPRESS_DB_NAME'));
define('DB_USER', getenv('WORDPRESS_DB_USER'));
define('DB_PASSWORD', (string) getenv('WORDPRESS_DB_PASSWORD'));
define('DB_HOST', getenv('WORDPRESS_DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');

$table_prefix = 'wp_';

// The multisite suite (phpunit.multisite.xml) runs a network under its own
// prefix. Its installer installs the first site before MULTISITE exists, as
// WordPress's own network setup does.
if (getenv('WORDPRESS_MULTISITE') === '1') {
    $table_prefix = 'wpms_';

    if (!defined('MIDDAG_INSTALLING_FIRST_SITE')) {
        define('MULTISITE', true);
        define('SUBDOMAIN_INSTALL', false);
        define('DOMAIN_CURRENT_SITE', 'localhost');
        define('PATH_CURRENT_SITE', '/');
        define('SITE_ID_CURRENT_SITE', 1);
        define('BLOG_ID_CURRENT_SITE', 1);
    }
}

define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', true);
define('WP_DEBUG_LOG', false);
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

require_once ABSPATH . 'wp-settings.php';
PHP

echo "$target"
