<?php

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public function __construct(private mixed $data = null, private int $status = 200, private array $headers = []) {}

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function set_data(mixed $data): void
        {
            $this->data = $data;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        public function set_status(int $code): void
        {
            $this->status = $code;
        }

        public function get_headers(): array
        {
            return $this->headers;
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }
    }
}

if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        private array $params = [];

        private array $headers = [];

        private string $method = 'GET';

        private string $route = '';

        private ?array $jsonParams = null;

        /** The matched route's args, as WordPress hands them to the handler. */
        private array $attributes = [];

        public function get_attributes(): array
        {
            return $this->attributes;
        }

        public function set_attributes(array $attributes): void
        {
            $this->attributes = $attributes;
        }

        public function get_route(): string
        {
            return $this->route;
        }

        public function set_route(string $route): void
        {
            $this->route = $route;
        }

        public function get_method(): string
        {
            return $this->method;
        }

        public function set_method(string $method): void
        {
            $this->method = $method;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        public function set_param(string $key, mixed $value): void
        {
            $this->params[$key] = $value;
        }

        public function get_header(string $key): ?string
        {
            $normalized = strtolower(str_replace('_', '-', $key));

            return $this->headers[$normalized] ?? null;
        }

        public function set_header(string $key, string $value): void
        {
            $normalized = strtolower(str_replace('_', '-', $key));
            $this->headers[$normalized] = $value;
        }

        public function get_json_params(): ?array
        {
            return $this->jsonParams;
        }

        public function set_json_params(?array $params): void
        {
            $this->jsonParams = $params;
        }
    }
}

// Stubbed untrailingslashit(), as WordPress's.
if (!function_exists('untrailingslashit')) {
    function untrailingslashit(string $value): string
    {
        return rtrim($value, '/\\');
    }
}

if (!class_exists('WP_REST_Server')) {
    class WP_REST_Server
    {
        public const string ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
    }
}

// Stubbed register_rest_route() — records registrations in $__wp_test_rest_routes.
if (!function_exists('register_rest_route')) {
    function register_rest_route(string $route_namespace, string $route, array $args = []): bool
    {
        $GLOBALS['__wp_test_rest_routes'][] = [
            'namespace' => $route_namespace,
            'route' => $route,
            'args' => $args,
        ];

        return true;
    }
}

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        public function __construct(
            private readonly string $code = '',
            private readonly string $message = '',
            private readonly mixed $data = '',
        ) {}

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        public function get_error_data(): mixed
        {
            return $this->data;
        }
    }
}

if (!class_exists('WP_Post')) {
    class WP_Post
    {
        public int $ID = 0;

        public string $post_title = '';

        public string $post_type = 'post';

        public string $post_status = 'publish';

        public int $post_author = 0;

        public int $post_parent = 0;
    }
}

if (!class_exists('WP_Query')) {
    class WP_Query
    {
        public array $posts = [];

        public int $found_posts = 0;

        public int $max_num_pages = 0;

        public int $post_count = 0;

        /**
         * @param array<string, mixed> $query_vars
         */
        public array $query_vars = [];

        public function __construct(array $query = [])
        {
            if ([] !== $query) {
                $this->query_vars = $query;
            }

            // Tests inject a canned result set via $__wp_test_wp_query_result.
            $canned = $GLOBALS['__wp_test_wp_query_result'] ?? null;
            if (is_array($canned)) {
                $this->posts = $canned['posts'] ?? [];
                $this->found_posts = (int) ($canned['found_posts'] ?? count($this->posts));
                $this->max_num_pages = (int) ($canned['max_num_pages'] ?? 0);
                $this->post_count = (int) ($canned['post_count'] ?? count($this->posts));
            }
        }
    }
}

if (!function_exists('get_post')) {
    // Stubbed get_post() — resolves a WP_Post from global $__wp_test_posts by ID.
    function get_post(mixed $post = null): ?WP_Post
    {
        $resolved = $GLOBALS['__wp_test_posts'][(int) $post] ?? null;

        return $resolved instanceof WP_Post ? $resolved : null;
    }
}

// ─── wpdb stub ────────────────────────────────────────────────────────────────

if (!class_exists('wpdb')) {
    // WordPress marks wpdb so too: the adapter keeps the transaction state of
    // the connection on it.
    #[AllowDynamicProperties]
    class wpdb
    {
        public string $prefix = 'wp_';

        /** The network's base prefix, as wpdb::set_prefix() sets it: the prefix of the main site. */
        public string $base_prefix = 'wp_';

        /** The options table, as wpdb::set_prefix() names it. */
        public string $options = 'wp_options';

        /** The connection charset, as wpdb::init_charset() sets it. */
        public string $charset = 'utf8mb4';

        public int $insert_id = 0;

        public string $last_error = '';

        /** The last query wpdb::query() ran, as WordPress keeps it. */
        public string $last_query = '';

        /** @var null|array<int, array<string, mixed>> Mock results for get_results() */
        public ?array $mock_results = null;

        /** @var null|array<string, mixed> Mock row for get_row() */
        public ?array $mock_row = null;

        /** @var null|string Mock value for get_var() */
        public ?string $mock_var = null;

        /** @var list<mixed> Mock column for get_col() */
        public array $mock_col = [];

        /** @var array<int, array{method: string, args: array<int, mixed>}> Recorded calls */
        public array $calls = [];

        /** Whether other code opened a transaction on the connection. */
        public bool $open_elsewhere = false;

        /** @var list<string> SQL each query method sent to the database, after the `query` filter */
        public array $sent = [];

        /** @var list<mixed> Each value passed to _real_escape() */
        public array $escaped = [];

        private string $charset_collate = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';

        public function get_charset_collate(): string
        {
            return $this->charset_collate;
        }

        /**
         * Mirrors `wpdb::_real_escape()`: `mysqli_real_escape_string()`
         * (backslash before NUL, LF, CR, backslash, quotes and Ctrl-Z) and then
         * `add_placeholder_escape()`, which swaps every `%` for the
         * placeholder-escape string.
         */
        public function _real_escape(mixed $data): string
        {
            $this->escaped[] = $data;

            if (!is_scalar($data)) {
                return '';
            }

            $escaped = strtr((string) $data, [
                "\0" => '\0',
                "\n" => '\n',
                "\r" => '\r',
                '\\' => '\\\\',
                "'" => "\\'",
                '"' => '\"',
                "\x1a" => '\Z',
            ]);

            return $this->add_placeholder_escape($escaped);
        }

        /**
         * Mirrors `wpdb::placeholder_escape()`: a fixed `{hash}` here (random per
         * request in WordPress), and it adds remove_placeholder_escape() to the
         * `query` filter at priority 0 when it is not there, in `$wp_filter`,
         * where `remove_filter()` can take it out again.
         */
        public function placeholder_escape(): string
        {
            if (!$this->placeholderFilterAdded()) {
                __wp_test_wp_filter_add('query', [$this, 'remove_placeholder_escape'], 0, 1);
            }

            return '{' . hash('sha256', 'wpdb-stub-placeholder-escape') . '}';
        }

        public function add_placeholder_escape(string $query): string
        {
            return str_replace('%', $this->placeholder_escape(), $query);
        }

        public function remove_placeholder_escape(string $query): string
        {
            return str_replace($this->placeholder_escape(), '%', $query);
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
        }

        /**
         * Reads `%` as the real `wpdb::prepare()` does with its defaults
         * (`allow_unsafe_unquoted_parameters` true, `class-wpdb.php` 6.2+):
         * `%%` is one literal `%`, a `%` that starts no placeholder is literal,
         * a bare `%s` is quoted and escaped (an existing `'%s'` or `"%s"` is
         * unquoted first), a numbered `%N$s` goes unquoted, `%d` is an int and
         * `%f` a float. Placeholders are read inside quoted runs too.
         */
        public function prepare(string $query, mixed ...$args): string
        {
            $this->calls[] = ['method' => 'prepare', 'args' => func_get_args()];

            if ($args === []) {
                return $query;
            }

            $flat = [];
            foreach ($args as $arg) {
                if (is_array($arg)) {
                    $flat = array_merge($flat, $arg);
                } else {
                    $flat[] = $arg;
                }
            }

            $query = str_replace(["'%s'", '"%s"'], '%s', $query);
            $next = 0;

            return (string) preg_replace_callback(
                '/%%|%(?:([1-9][0-9]*)\$)?([sdfF])|%/',
                static function (array $match) use ($flat, &$next): string {
                    if (!isset($match[2])) {
                        return '%';
                    }

                    $index = ($match[1] ?? '') !== '' ? (int) $match[1] - 1 : $next++;
                    $value = $flat[$index] ?? null;

                    return match ($match[2]) {
                        'd' => (string) (int) $value,
                        'f', 'F' => sprintf('%F', (float) $value),
                        default => $value === null
                            ? 'NULL'
                            : (($match[1] ?? '') !== '' ? (string) $value : "'" . addslashes((string) $value) . "'"),
                    };
                },
                $query,
            );
        }

        public function insert(string $table, array $data, mixed $format = null): false|int
        {
            $this->calls[] = ['method' => 'insert', 'args' => [$table, $data, $format]];

            return 1;
        }

        public function update(string $table, array $data, array $where, mixed $format = null, mixed $where_format = null): false|int
        {
            $this->calls[] = ['method' => 'update', 'args' => [$table, $data, $where, $format, $where_format]];

            return 1;
        }

        public function delete(string $table, array $where, mixed $where_format = null): false|int
        {
            $this->calls[] = ['method' => 'delete', 'args' => [$table, $where, $where_format]];

            // The options table reads and writes the stubbed options, so a
            // conditional delete of an option behaves as on a database.
            if ($table === $this->options && isset($where['option_name'])) {
                $name = (string) $where['option_name'];

                if (!\array_key_exists($name, $GLOBALS['__wp_test_options'] ?? [])
                    || (\array_key_exists('option_value', $where) && (string) $GLOBALS['__wp_test_options'][$name] !== (string) $where['option_value'])) {
                    return 0;
                }

                unset($GLOBALS['__wp_test_options'][$name]);
            }

            return 1;
        }

        public function get_row(?string $query = null, string $output = 'OBJECT', int $y = 0): mixed
        {
            $this->calls[] = ['method' => 'get_row', 'args' => [$query, $output, $y]];
            $this->send($query);

            return $this->mock_row;
        }

        public function get_results(?string $query = null, string $output = 'OBJECT'): ?array
        {
            $this->calls[] = ['method' => 'get_results', 'args' => [$query, $output]];
            $this->send($query);

            return $this->mock_results;
        }

        public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
        {
            $this->calls[] = ['method' => 'get_var', 'args' => [$query, $x, $y]];
            $this->send($query);

            if ($this->optionStatement((string) $query, $value)) {
                return $value;
            }

            return $this->mock_var;
        }

        /**
         * @return list<mixed>
         */
        public function get_col(?string $query = null, int $x = 0): array
        {
            $this->calls[] = ['method' => 'get_col', 'args' => [$query, $x]];
            $this->send($query);

            return $this->mock_col;
        }

        public function query(string $query): bool|int
        {
            if ($this->answers($query, $answer)) {
                return $answer;
            }

            $this->calls[] = ['method' => 'query', 'args' => [$query]];
            $this->send($query);

            if ($this->optionStatement($query, $rows)) {
                return $rows;
            }

            return 1;
        }

        public function suppress_errors(bool $suppress = true): bool
        {
            return false;
        }

        /**
         * Answers the question of the library about an open transaction, which
         * no list of the sent statements has, and takes the random part of the
         * names of its savepoints away.
         */
        protected function answers(string &$query, mixed &$answer): bool
        {
            $query = (string) preg_replace('/^((?:ROLLBACK TO |RELEASE )?SAVEPOINT wp_adapter_sp_\d+)_[0-9a-f]{8}$/', '$1', $query);

            if (preg_match('/^(RELEASE )?SAVEPOINT (middaglib_ask_[0-9a-f]{8})$/', $query, $m) !== 1) {
                return false;
            }

            $answer = $m[1] === '' || $this->open_elsewhere ? 1 : false;
            $this->last_error = $answer === false ? "SAVEPOINT {$m[2]} does not exist" : $this->last_error;

            return true;
        }

        /**
         * The options table reads and writes the stubbed options for the two
         * statements of a claim: `INSERT IGNORE` of a row (1 row, or 0 when
         * the option exists, as on a database) and the `SELECT option_value`
         * of one option (null when it does not exist).
         */
        protected function optionStatement(string $query, mixed &$result): bool
        {
            // A named lock is free here, as there is one connection, unless a
            // test gives the answer: '0' for held by another, null for none.
            if (preg_match('/^SELECT (GET|RELEASE)_LOCK\(/', $query) === 1) {
                $result = array_key_exists('__wp_test_named_lock', $GLOBALS) ? $GLOBALS['__wp_test_named_lock'] : '1';

                return true;
            }

            $table = preg_quote($this->options, '/');

            if (preg_match("/^INSERT IGNORE INTO `{$table}` \\(`option_name`, `option_value`, `autoload`\\) VALUES \\('((?:[^'\\\\]|\\\\.)*)', '((?:[^'\\\\]|\\\\.)*)', '[a-z]+'\\)$/", $query, $m) === 1) {
                $name = stripslashes($m[1]);

                if (array_key_exists($name, $GLOBALS['__wp_test_options'] ?? [])) {
                    $result = 0;

                    return true;
                }

                $GLOBALS['__wp_test_options'][$name] = stripslashes($m[2]);
                $result = 1;

                return true;
            }

            if (preg_match("/^SELECT option_value FROM `{$table}` WHERE option_name = '((?:[^'\\\\]|\\\\.)*)'$/", $query, $m) === 1) {
                $value = $GLOBALS['__wp_test_options'][stripslashes($m[1])] ?? null;
                $result = $value === null ? null : (string) $value;

                return true;
            }

            return false;
        }

        /**
         * Mirrors `wpdb::query()`, which `get_row()`, `get_results()`,
         * `get_var()` and `get_col()` call: the SQL runs through the `query` filter, where
         * remove_placeholder_escape() (priority 0), unless it was removed,
         * restores every `%`.
         */
        private function send(?string $query): void
        {
            if ($query === null) {
                return;
            }

            if ($this->placeholderFilterAdded()) {
                $query = $this->remove_placeholder_escape($query);
            }

            $this->sent[] = (string) apply_filters('query', $query);
        }

        private function placeholderFilterAdded(): bool
        {
            $id = (string) _wp_filter_build_unique_id('query', [$this, 'remove_placeholder_escape'], 0);

            return isset($GLOBALS['wp_filter']['query']->callbacks[0][$id]);
        }
    }
}

// ─── WordPress function stubs ─────────────────────────────────────────────────

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (!defined('ABSPATH')) {
    // Per-process temp dir, not a shared fixed path: a stale /tmp/wordpress
    // owned by another local user (different uid/gid) breaks writes here.
    define('ABSPATH', rtrim(sys_get_temp_dir(), '/') . '/wp-test-' . getmypid() . '/');
}

if (!defined('WPINC')) {
    define('WPINC', 'wp-includes');
}

if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}

// Stubbed get_current_user_id() — returns value from global $__wp_test_user_id.
if (!function_exists('get_current_user_id')) {
    function get_current_user_id(): int
    {
        return $GLOBALS['__wp_test_user_id'] ?? 0;
    }
}

// Stubbed get_option() — reads from global $__wp_test_options.
if (!function_exists('get_option')) {
    function get_option(string $option, mixed $default_value = false): mixed
    {
        return $GLOBALS['__wp_test_options'][$option] ?? $default_value;
    }
}

// Stubbed update_option() — writes to global $__wp_test_options and records
// the autoload flag in $__wp_test_option_autoload.
if (!function_exists('update_option')) {
    function update_option(string $option, mixed $value, bool|string|null $autoload = null): bool
    {
        $GLOBALS['__wp_test_options'][$option] = $value;
        $GLOBALS['__wp_test_option_autoload'][$option] = $autoload;

        return true;
    }
}

// Stubbed get_transient() — reads from global $__wp_test_transients.
if (!function_exists('get_transient')) {
    function get_transient(string $transient): mixed
    {
        // An expiration is honoured as WordPress does: a transient past its
        // deadline reads as missing.
        $deadline = $GLOBALS['__wp_test_transient_deadline'][$transient] ?? 0;

        if ($deadline > 0 && $deadline <= microtime(true)) {
            return false;
        }

        return $GLOBALS['__wp_test_transients'][$transient] ?? false;
    }
}

// Stubbed set_transient() — writes to global $__wp_test_transients.
if (!function_exists('set_transient')) {
    function set_transient(string $transient, mixed $value, int $expiration = 0): bool
    {
        $GLOBALS['__wp_test_transients'][$transient] = $value;
        $GLOBALS['__wp_test_transient_expiry'][$transient] = $expiration;
        $GLOBALS['__wp_test_transient_deadline'][$transient] = $expiration > 0 ? microtime(true) + $expiration : 0;

        return true;
    }
}

// Stubbed wp_schedule_single_event() — records calls in global
// $__wp_test_scheduled_events and adds the event to the cron array of
// _get_cron_array(), keyed as WordPress keys it.
if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event(int $timestamp, string $hook, array $args = [], bool $wp_error = false): bool
    {
        $GLOBALS['__wp_test_scheduled_events'][] = [
            'timestamp' => $timestamp,
            'hook' => $hook,
            'args' => $args,
        ];
        $GLOBALS['__wp_test_cron'][$timestamp][$hook][md5(serialize($args))] = ['schedule' => false, 'args' => $args];

        return true;
    }
}

// Stubbed _get_cron_array() — the events the stubs scheduled.
if (!function_exists('_get_cron_array')) {
    function _get_cron_array(): array
    {
        return $GLOBALS['__wp_test_cron'] ?? [];
    }
}

// Stubbed wp_unschedule_hook() — records the hook in $__wp_test_unscheduled_hooks
// and removes its events from the cron array.
if (!function_exists('wp_unschedule_hook')) {
    function wp_unschedule_hook(string $hook, bool $wp_error = false): false|int
    {
        $GLOBALS['__wp_test_unscheduled_hooks'][] = $hook;

        foreach ($GLOBALS['__wp_test_cron'] ?? [] as $timestamp => $hooks) {
            unset($GLOBALS['__wp_test_cron'][$timestamp][$hook]);
        }

        return 0;
    }
}

// Stubbed get_userdata() — reads $__wp_test_userdata[$id].
if (!function_exists('get_userdata')) {
    function get_userdata(int $user_id): false|WP_User
    {
        return $GLOBALS['__wp_test_userdata'][$user_id] ?? false;
    }
}

// Stubbed wp_set_current_user() — records the id in $__wp_test_set_user and
// makes wp_get_current_user() answer that user.
if (!function_exists('wp_set_current_user')) {
    function wp_set_current_user(int $id, string $name = ''): WP_User
    {
        $GLOBALS['__wp_test_set_user'][] = $id;
        $user = $GLOBALS['__wp_test_userdata'][$id] ?? new WP_User();
        $user->ID = $id;
        $GLOBALS['__wp_test_current_user'] = $user;

        return $user;
    }
}

// Stubbed as_enqueue_async_action() (Action Scheduler) — records calls in
// global $__wp_test_as_actions and returns an incrementing action id, unless a
// test forces a specific result via $__wp_test_as_action_id_override (e.g. 0,
// mirroring Action Scheduler's own failure-to-enqueue return value).
if (!function_exists('as_enqueue_async_action')) {
    function as_enqueue_async_action(string $hook, array $args = [], string $group = '', bool $unique = false, int $priority = 10): int
    {
        $GLOBALS['__wp_test_as_actions'][] = [
            'hook' => $hook,
            'args' => $args,
            'group' => $group,
        ];

        return $GLOBALS['__wp_test_as_action_id_override'] ?? count($GLOBALS['__wp_test_as_actions']);
    }
}

// Stubbed wp_enqueue_script() — records calls in global $__wp_test_enqueued_scripts.
if (!function_exists('wp_enqueue_script')) {
    function wp_enqueue_script(string $handle, string $src = '', array $deps = [], bool|string|null $ver = false, array|bool $args = []): void
    {
        $GLOBALS['__wp_test_enqueued_scripts'][$handle] = [
            'src' => $src,
            'deps' => $deps,
            'ver' => $ver,
            'args' => $args,
        ];
    }
}

// Stubbed wp_enqueue_style() — records calls in global $__wp_test_enqueued_styles.
if (!function_exists('wp_enqueue_style')) {
    function wp_enqueue_style(string $handle, string $src = '', array $deps = [], bool|string|null $ver = false, string $media = 'all'): void
    {
        $GLOBALS['__wp_test_enqueued_styles'][$handle] = [
            'src' => $src,
            'deps' => $deps,
            'ver' => $ver,
            'media' => $media,
        ];
    }
}

// Stubbed is_wp_error() — checks if value is a WP_Error instance.
if (!function_exists('is_wp_error')) {
    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof WP_Error;
    }
}

/*
 * Stubbed apply_filters() — looks up $GLOBALS['__middag_test_wp_filters'][$tag];
 * if a callable, invokes it with ($value, ...$args); otherwise returns the value
 * directly. When no entry exists, returns $value unchanged.
 */
if (!function_exists('apply_filters')) {
    function apply_filters(string $hook_name, mixed $value, mixed ...$args): mixed
    {
        $registry = $GLOBALS['__middag_test_wp_filters'] ?? [];

        if (!array_key_exists($hook_name, $registry)) {
            return $value;
        }

        $callback = $registry[$hook_name];

        return is_callable($callback) ? $callback($value, ...$args) : $callback;
    }
}

// Stubbed get_stylesheet() — returns the value of $GLOBALS['__middag_test_wp_stylesheet'].
if (!function_exists('get_stylesheet')) {
    function get_stylesheet(): string
    {
        return (string) ($GLOBALS['__middag_test_wp_stylesheet'] ?? '');
    }
}

// Stubbed get_stylesheet_directory() — returns $GLOBALS['__middag_test_wp_stylesheet_directory'].
if (!function_exists('get_stylesheet_directory')) {
    function get_stylesheet_directory(): string
    {
        return (string) ($GLOBALS['__middag_test_wp_stylesheet_directory'] ?? '/var/www/themes/active');
    }
}

// ─── Support-layer stubs (WP-01A) ───────────────────────────────────────────────

if (!class_exists('WP_User')) {
    class WP_User
    {
        /** @var array<int, string> */
        public array $roles = [];

        public int $ID = 0;

        public string $user_login = '';

        public string $display_name = '';

        public string $user_email = '';

        public string $user_pass = '';

        public function __construct(int $id = 0)
        {
            if (0 !== $id) {
                $this->ID = $id;
            }
        }
    }
}

// Stubbed WP_Hook — the shape of $wp_filter entries the boot snapshot reads.
if (!class_exists('WP_Hook')) {
    final class WP_Hook
    {
        /** @var array<int, array<string, array{function: callable, accepted_args: int}>> */
        public $callbacks = [];
    }
}

// Stubbed _wp_filter_build_unique_id() — WordPress's own id rule.
if (!function_exists('_wp_filter_build_unique_id')) {
    function _wp_filter_build_unique_id($hook_name, $callback, $priority): ?string
    {
        if (is_string($callback)) {
            return $callback;
        }

        if (is_object($callback)) {
            $callback = [$callback, ''];
        } else {
            $callback = (array) $callback;
        }

        if (is_object($callback[0])) {
            return spl_object_id($callback[0]) . $callback[1];
        }

        if (is_string($callback[0])) {
            return $callback[0] . '::' . $callback[1];
        }

        return null;
    }
}

// Mirror of a stubbed hook registration in $wp_filter, the global WordPress keeps.
if (!function_exists('__wp_test_wp_filter_add')) {
    function __wp_test_wp_filter_add(string $hook_name, callable $callback, int $priority, int $accepted_args): void
    {
        $GLOBALS['wp_filter'][$hook_name] ??= new WP_Hook();

        $GLOBALS['wp_filter'][$hook_name]->callbacks[$priority][(string) _wp_filter_build_unique_id($hook_name, $callback, $priority)] = [
            'function' => $callback,
            'accepted_args' => $accepted_args,
        ];
    }
}

// Stubbed add_action() — records calls in global $__wp_test_actions.
if (!function_exists('add_action')) {
    function add_action(string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        $GLOBALS['__wp_test_actions'][$hook_name][] = [
            'callback' => $callback,
            'priority' => $priority,
            'accepted_args' => $accepted_args,
        ];
        __wp_test_wp_filter_add($hook_name, $callback, $priority, $accepted_args);

        return true;
    }
}

// Stubbed do_action() — records dispatches in global $__wp_test_dispatched AND
// invokes callbacks registered through the add_action() stub, mirroring real
// WP semantics closely enough for bridge/dispatch tests.
if (!function_exists('do_action')) {
    function do_action(string $hook_name, mixed ...$arg): void
    {
        $GLOBALS['__wp_test_dispatched'][] = ['hook' => $hook_name, 'args' => $arg];

        foreach ($GLOBALS['__wp_test_actions'][$hook_name] ?? [] as $registered) {
            $accepted = $registered['accepted_args'];
            ($registered['callback'])(...array_slice($arg, 0, $accepted));
        }
    }
}

// Stubbed remove_action() — drops the matching callback/priority pair from
// global $__wp_test_actions; returns whether a callback was removed (mirrors
// real WP semantics).
if (!function_exists('remove_action')) {
    function remove_action(string $hook_name, callable $callback, int $priority = 10): bool
    {
        if (isset($GLOBALS['wp_filter'][$hook_name])) {
            unset($GLOBALS['wp_filter'][$hook_name]->callbacks[$priority][(string) _wp_filter_build_unique_id($hook_name, $callback, $priority)]);
        }

        foreach ($GLOBALS['__wp_test_actions'][$hook_name] ?? [] as $index => $registered) {
            if ($registered['callback'] === $callback && $registered['priority'] === $priority) {
                unset($GLOBALS['__wp_test_actions'][$hook_name][$index]);

                return true;
            }
        }

        return false;
    }
}

// Stubbed add_filter() — records calls in global $__wp_test_filters.
if (!function_exists('add_filter')) {
    function add_filter(string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        $GLOBALS['__wp_test_filters'][$hook_name][] = [
            'callback' => $callback,
            'priority' => $priority,
            'accepted_args' => $accepted_args,
        ];
        __wp_test_wp_filter_add($hook_name, $callback, $priority, $accepted_args);

        return true;
    }
}

// Stubbed remove_filter() — drops the callback from $wp_filter and from both
// recording globals, as WordPress's remove_filter() serves actions too.
if (!function_exists('remove_filter')) {
    function remove_filter($hook_name, $callback, $priority = 10): bool
    {
        $id = (string) _wp_filter_build_unique_id($hook_name, $callback, $priority);
        $found = isset($GLOBALS['wp_filter'][$hook_name]->callbacks[$priority][$id]);
        if ($found) {
            unset($GLOBALS['wp_filter'][$hook_name]->callbacks[$priority][$id]);
        }

        foreach (['__wp_test_actions', '__wp_test_filters'] as $registry) {
            foreach ($GLOBALS[$registry][$hook_name] ?? [] as $index => $registered) {
                if ($registered['callback'] === $callback && $registered['priority'] === $priority) {
                    unset($GLOBALS[$registry][$hook_name][$index]);
                }
            }
        }

        return $found;
    }
}

// Stubbed is_multisite() — reads global $__wp_test_multisite.
if (!function_exists('is_multisite')) {
    function is_multisite(): bool
    {
        return (bool) ($GLOBALS['__wp_test_multisite'] ?? false);
    }
}

// Stubbed wp_mail() — records calls in global $__wp_test_mail; result is
// configurable via $__wp_test_mail_result (defaults to true).
if (!function_exists('wp_mail')) {
    function wp_mail(array|string $to, string $subject, string $message, array|string $headers = '', array $attachments = []): bool
    {
        // A callable another plugin runs during the call (a nested mail).
        if (isset($GLOBALS['__wp_test_mail_during']) && is_callable($GLOBALS['__wp_test_mail_during'])) {
            $during = $GLOBALS['__wp_test_mail_during'];
            unset($GLOBALS['__wp_test_mail_during']);
            $during();
        }

        // The PHPMailer stand-in: phpmailer_init sees the message as Body.
        $phpmailer = new stdClass();
        $phpmailer->Body = $message;
        $phpmailer->AltBody = '';

        $attachmentsExisted = array_map('is_file', $attachments);

        // A `pre_wp_mail` filter answers before PHPMailer is made.
        if ($GLOBALS['__wp_test_mail_uses_mailer'] ?? true) {
            do_action('phpmailer_init', $phpmailer);
        }

        $GLOBALS['__wp_test_mail'][] = [
            'to' => $to,
            'subject' => $subject,
            'message' => $message,
            'headers' => $headers,
            'attachments' => $attachments,
            'attachments_existed' => $attachmentsExisted,
            'alt_body' => $phpmailer->AltBody,
        ];

        $result = (bool) ($GLOBALS['__wp_test_mail_result'] ?? true);

        if (!$result) {
            do_action('wp_mail_failed', new WP_Error('wp_mail_failed', (string) ($GLOBALS['__wp_test_mail_error'] ?? 'Could not instantiate mail function.')));
        }

        return $result;
    }
}

// Stubbed get_temp_dir(): $__wp_test_temp_dir, default the system temp dir.
if (!function_exists('get_temp_dir')) {
    function get_temp_dir(): string
    {
        return rtrim((string) ($GLOBALS['__wp_test_temp_dir'] ?? sys_get_temp_dir()), '/') . '/';
    }
}

// Stubbed wp_tempnam(): a real empty file in the given directory.
if (!function_exists('wp_tempnam')) {
    function wp_tempnam(string $filename = '', string $dir = ''): string
    {
        $path = tempnam($dir !== '' ? $dir : get_temp_dir(), 'wpt');

        return is_string($path) ? $path : '';
    }
}

// Stubbed wp_redirect() — records calls in global $__wp_test_redirects; result
// configurable via $__wp_test_redirect_result (defaults to true, mirroring a
// successful redirect header being sent).
if (!function_exists('wp_redirect')) {
    function wp_redirect(string $location, int $status = 302): bool
    {
        $GLOBALS['__wp_test_redirects'][] = [
            'location' => $location,
            'status' => $status,
        ];

        return (bool) ($GLOBALS['__wp_test_redirect_result'] ?? true);
    }
}

// Stubbed wp_next_scheduled() — reads from global $__wp_test_next_scheduled.
if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled(string $hook, array $args = []): false|int
    {
        return $GLOBALS['__wp_test_next_scheduled'][$hook] ?? false;
    }
}

// Stubbed wp_get_schedule() — reads $__wp_test_schedule[$hook].
if (!function_exists('wp_get_schedule')) {
    function wp_get_schedule(string $hook, array $args = []): false|string
    {
        return $GLOBALS['__wp_test_schedule'][$hook] ?? false;
    }
}

// Stubbed wp_schedule_event() — records calls in global $__wp_test_recurring_events.
if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = []): bool
    {
        $GLOBALS['__wp_test_recurring_events'][] = [
            'timestamp' => $timestamp,
            'recurrence' => $recurrence,
            'hook' => $hook,
            'args' => $args,
        ];

        return true;
    }
}

// Stubbed wp_unschedule_event() — records calls in global $__wp_test_unscheduled_events.
if (!function_exists('wp_unschedule_event')) {
    function wp_unschedule_event(int $timestamp, string $hook, array $args = []): bool
    {
        $GLOBALS['__wp_test_unscheduled_events'][] = [
            'timestamp' => $timestamp,
            'hook' => $hook,
            'args' => $args,
        ];
        unset($GLOBALS['__wp_test_cron'][$timestamp][$hook][md5(serialize($args))]);

        return true;
    }
}

// Stubbed wp_clear_scheduled_hook() — records the hook in global $__wp_test_cleared_hooks.
if (!function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook(string $hook, array $args = [], bool $wp_error = false): false|int
    {
        $GLOBALS['__wp_test_cleared_hooks'][] = $hook;

        return 1;
    }
}

// Stubbed current_user_can() — reads capability map from global $__wp_test_caps.
if (!function_exists('current_user_can')) {
    function current_user_can(string $capability, mixed ...$args): bool
    {
        // Record each call (capability + extra args) so tests can assert a
        // meta-capability object id was forwarded. Additive; does not change
        // the map-driven return value.
        $GLOBALS['__wp_test_cap_calls'][] = ['capability' => $capability, 'args' => $args];

        return (bool) ($GLOBALS['__wp_test_caps'][$capability] ?? false);
    }
}

// Stubbed user_can() — reads a per-user capability map from global
// $__wp_test_user_caps[userId][capability] and records each call (user id,
// capability and extra args) so tests can assert which user was checked and
// which object id was forwarded.
if (!function_exists('user_can')) {
    function user_can(int|WP_User $user, string $capability, mixed ...$args): bool
    {
        $userId = $user instanceof WP_User ? $user->ID : $user;
        $GLOBALS['__wp_test_user_can_calls'][] = ['user' => $userId, 'capability' => $capability, 'args' => $args];

        return (bool) ($GLOBALS['__wp_test_user_caps'][$userId][$capability] ?? false);
    }
}

// Stubbed wp_get_current_user() — returns global $__wp_test_current_user or an
// anonymous WP_User (ID 0).
if (!function_exists('wp_get_current_user')) {
    function wp_get_current_user(): WP_User
    {
        return $GLOBALS['__wp_test_current_user'] ?? new WP_User();
    }
}

// The nonce of WordPress (wp-includes/pluggable.php:2468-2545), opt-in with
// $__wp_test_nonce_hashed: an HMAC over the tick, the action, the current
// user id and the session token of the login cookie, cut to ten characters;
// valid for the current tick (1) and the one before (2). A tick is half the
// lifetime of a day; $__wp_test_time_offset moves the clock.
if (!function_exists('__wp_test_nonce_tick')) {
    function __wp_test_nonce_tick(): int
    {
        return (int) ceil((time() + (int) ($GLOBALS['__wp_test_time_offset'] ?? 0)) / (86400 / 2));
    }
}

if (!function_exists('__wp_test_hashed_nonce')) {
    function __wp_test_hashed_nonce(int $tick, string $action): string
    {
        $data = $tick . '|' . $action . '|' . get_current_user_id() . '|' . wp_get_session_token();

        return substr(hash_hmac('md5', $data, 'test-nonce-key|test-nonce-salt'), -12, 10);
    }
}

// Stubbed wp_create_nonce() — returns a per-action token from
// $GLOBALS['__wp_test_nonces'] when present, else a deterministic default.
// Pairs with wp_verify_nonce() below so a created nonce verifies for its action.
if (!function_exists('wp_create_nonce')) {
    function wp_create_nonce(string $action = '-1'): string
    {
        if (!empty($GLOBALS['__wp_test_nonce_hashed'])) {
            return __wp_test_hashed_nonce(__wp_test_nonce_tick(), $action);
        }

        return $GLOBALS['__wp_test_nonces'][$action] ?? ('nonce-' . $action);
    }
}

// Stubbed wp_nonce_url() — appends the nonce of the action as a query
// argument, as add_query_arg() does in WordPress (without the HTML escape).
if (!function_exists('wp_nonce_url')) {
    function wp_nonce_url($actionurl, $action = -1, $name = '_wpnonce'): string
    {
        $actionurl = (string) $actionurl;

        return $actionurl . (str_contains($actionurl, '?') ? '&' : '?') . rawurlencode((string) $name) . '=' . rawurlencode(wp_create_nonce((string) $action));
    }
}

// Stubbed wp_verify_nonce() — returns 1 when $nonce matches the action's token
// (per wp_create_nonce() above), false otherwise. Real WP returns 1|2|false.
if (!function_exists('wp_verify_nonce')) {
    function wp_verify_nonce(string $nonce, string $action = '-1'): false|int
    {
        if (!empty($GLOBALS['__wp_test_nonce_hashed'])) {
            $tick = __wp_test_nonce_tick();

            if ($nonce !== '' && hash_equals(__wp_test_hashed_nonce($tick, $action), $nonce)) {
                return 1;
            }

            return $nonce !== '' && hash_equals(__wp_test_hashed_nonce($tick - 1, $action), $nonce) ? 2 : false;
        }

        $expected = $GLOBALS['__wp_test_nonces'][$action] ?? ('nonce-' . $action);

        return hash_equals($expected, $nonce) ? 1 : false;
    }
}

// ─── Plugin lifecycle stubs (WP-06) ──────────────────────────────────────────

// Stubbed register_activation_hook() — records callbacks per plugin file in
// global $__wp_test_activation_hooks (keyed by file, mirroring add_action).
if (!function_exists('register_activation_hook')) {
    function register_activation_hook(string $file, callable $callback): void
    {
        $GLOBALS['__wp_test_activation_hooks'][$file][] = $callback;
    }
}

// Stubbed register_deactivation_hook() — records callbacks per plugin file in
// global $__wp_test_deactivation_hooks (keyed by file, mirroring add_action).
if (!function_exists('register_deactivation_hook')) {
    function register_deactivation_hook(string $file, callable $callback): void
    {
        $GLOBALS['__wp_test_deactivation_hooks'][$file][] = $callback;
    }
}

// ─── Roles/caps write-side stubs (WP-07) ─────────────────────────────────────────

// Stubbed WP_Role — capability mutations write to the public $capabilities map so
// tests can assert grants/revokes directly. Mirrors the real WP_Role surface used
// by CapabilitySupport (add_cap/remove_cap + $name/$capabilities).
if (!class_exists('WP_Role', false)) {
    class WP_Role
    {
        /** @var array<string, bool> capability name => granted */
        public array $capabilities;

        public string $name;

        /**
         * @param array<int, string>|array<string, bool> $capabilities
         */
        public function __construct(string $role, array $capabilities)
        {
            $this->name = trim($role);
            foreach ($capabilities as $key => $value) {
                if (is_int($key)) {
                    $this->capabilities[(string) $value] = true;
                } else {
                    $this->capabilities[$key] = (bool) $value;
                }
            }
        }

        public function add_cap(string $cap, bool $grant = true): void
        {
            $this->capabilities[$cap] = $grant;
        }

        public function remove_cap(string $cap): void
        {
            unset($this->capabilities[$cap]);
        }

        public function has_cap(string $cap): bool
        {
            return !empty($this->capabilities[$cap]);
        }
    }
}

// Stubbed get_role() — resolves from the global $__wp_test_roles registry.
if (!function_exists('get_role')) {
    function get_role(string $role): ?WP_Role
    {
        return $GLOBALS['__wp_test_roles'][$role] ?? null;
    }
}

// Stubbed add_role() — registers a new role in $__wp_test_roles; returns the
// WP_Role when added or null when the role already exists (mirrors real WP).
if (!function_exists('add_role')) {
    function add_role(string $role, string $display_name, array $capabilities = []): ?WP_Role
    {
        if (isset($GLOBALS['__wp_test_roles'][$role])) {
            return null;
        }

        $object = new WP_Role($role, $capabilities);
        $GLOBALS['__wp_test_roles'][$role] = $object;

        return $object;
    }
}

// Stubbed remove_role() — drops the role from $__wp_test_roles.
if (!function_exists('remove_role')) {
    function remove_role(string $role): void
    {
        unset($GLOBALS['__wp_test_roles'][$role]);
    }
}

// ─── Sanitize/escape stubs (WP-04) ───────────────────────────────────────────

// Stubbed sanitize_text_field() — strips tags and collapses all whitespace
// (incl. newlines) to single spaces, then trims. Mirrors WP behavior closely
// enough for delegation assertions.
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string
    {
        $stripped = strip_tags($str);
        $collapsed = preg_replace('/[\r\n\t ]+/', ' ', $stripped) ?? $stripped;

        return trim($collapsed);
    }
}

// Stubbed sanitize_textarea_field() — strips tags, collapses spaces/tabs but
// preserves newlines, then trims.
if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field(string $str): string
    {
        $stripped = strip_tags($str);
        $collapsed = preg_replace('/[ \t]+/', ' ', $stripped) ?? $stripped;

        return trim($collapsed);
    }
}

// Stubbed sanitize_key() — lowercases and keeps only [a-z0-9_-].
if (!function_exists('sanitize_key')) {
    function sanitize_key(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }
}

// Stubbed sanitize_email() — keeps a basic local@domain shape, drops anything
// else; returns '' when no valid email survives.
if (!function_exists('sanitize_email')) {
    function sanitize_email(string $email): string
    {
        $clean = (string) preg_replace('/[^a-zA-Z0-9.@_+\-]/', '', $email);

        return filter_var($clean, FILTER_VALIDATE_EMAIL) === false ? '' : $clean;
    }
}

// Stubbed wp_kses_post() — drops all tags except a tiny allowlist (<b>,<strong>,
// <em>,<a>,<p>) so tests can prove disallowed markup (e.g. <script>) is removed
// while allowed markup survives.
if (!function_exists('wp_kses_post')) {
    function wp_kses_post(string $data): string
    {
        return strip_tags($data, '<b><strong><em><a><p>');
    }
}

// Stubbed wp_kses() — strips to the caller-provided allowlist. Accepts the WP
// array-of-elements shape OR a context-name string; ignores attributes
// (sufficient for delegation/coverage assertions).
if (!function_exists('wp_kses')) {
    function wp_kses(string $content, array|string $allowed_html, array $allowed_protocols = []): string
    {
        if (is_string($allowed_html)) {
            // Context name (e.g. 'post'): approximate with the post allowlist.
            return strip_tags($content, '<b><strong><em><a><p>');
        }

        $tags = '';
        foreach (array_keys($allowed_html) as $tag) {
            $tags .= '<' . $tag . '>';
        }

        return strip_tags($content, $tags);
    }
}

// Stubbed esc_html() — HTML-escapes text (quotes included).
if (!function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

// Stubbed esc_attr() — HTML-attribute-escapes text (quotes included).
if (!function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

// Stubbed esc_url() — drops disallowed schemes (anything outside the allowlist),
// otherwise returns the URL. Default allowlist: http/https/mailto.
if (!function_exists('esc_url')) {
    function esc_url(string $url, ?array $protocols = null, string $_context = 'display'): string
    {
        $allowed = $protocols ?? ['http', 'https', 'mailto'];
        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (is_string($scheme) && !in_array(strtolower($scheme), $allowed, true)) {
            return '';
        }

        return $url;
    }
}

// Stubbed wp_json_encode() — thin json_encode() so render-boundary output can
// be asserted without the WordPress runtime.
if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): false|string
    {
        return json_encode($value, $flags, $depth);
    }
}

// ─── Settings API stubs (WP-05) ───────────────────────────────────────────────

// Stubbed register_setting() — records calls in global $__wp_test_settings.
if (!function_exists('register_setting')) {
    function register_setting(string $option_group, string $option_name, array $args = []): void
    {
        $GLOBALS['__wp_test_settings'][$option_name] = [
            'group' => $option_group,
            'args' => $args,
        ];
    }
}

// Stubbed add_settings_section() — records calls in global $__wp_test_settings_sections.
if (!function_exists('add_settings_section')) {
    function add_settings_section(string $id, string $title, callable $callback, string $page, array $args = []): void
    {
        $GLOBALS['__wp_test_settings_sections'][$id] = [
            'title' => $title,
            'callback' => $callback,
            'page' => $page,
            'args' => $args,
        ];
    }
}

// Stubbed add_settings_field() — records calls in global $__wp_test_settings_fields.
if (!function_exists('add_settings_field')) {
    function add_settings_field(string $id, string $title, callable $callback, string $page, string $section = 'default', array $args = []): void
    {
        $GLOBALS['__wp_test_settings_fields'][$id] = [
            'title' => $title,
            'callback' => $callback,
            'page' => $page,
            'section' => $section,
            'args' => $args,
        ];
    }
}

// ─── Privacy seam stubs (WP-09) ─────────────────────────────────────────────

// Stubbed wp_add_privacy_policy_content() — records calls in global
// $__wp_test_privacy_policy_content.
if (!function_exists('wp_add_privacy_policy_content')) {
    function wp_add_privacy_policy_content(string $plugin_name, string $policy_text): void
    {
        $GLOBALS['__wp_test_privacy_policy_content'][] = [
            'plugin_name' => $plugin_name,
            'policy_text' => $policy_text,
        ];
    }
}

// Stubbed register_post_type() — records calls in global $__wp_test_post_types.
if (!function_exists('register_post_type')) {
    function register_post_type(string $post_type, array $args = []): void
    {
        $GLOBALS['__wp_test_post_types'][$post_type] = $args;
    }
}

// Stubbed register_taxonomy() — records calls in global $__wp_test_taxonomies.
if (!function_exists('register_taxonomy')) {
    function register_taxonomy(string $taxonomy, array|string $object_type, array $args = []): void
    {
        $GLOBALS['__wp_test_taxonomies'][$taxonomy] = [
            'object_type' => $object_type,
            'args' => $args,
        ];
    }
}

// Stubbed wp_installing() — reads global $__wp_test_installing.
if (!function_exists('wp_installing')) {
    function wp_installing(?bool $is_installing = null): bool
    {
        return (bool) ($GLOBALS['__wp_test_installing'] ?? false);
    }
}

// Stubbed delete_transient() — removes from global $__wp_test_transients.
if (!function_exists('delete_transient')) {
    function delete_transient(string $transient): bool
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        // True: the database keeps the row, as with one that another connection holds.
        $refused = $GLOBALS['__wp_test_transient_delete_refused'] ?? false;

        // WordPress keeps no connection, and says nothing, when it could not open it again.
        if ($wpdb instanceof wpdb && property_exists($wpdb, 'dbh') && $wpdb->dbh === null) {
            $wpdb->last_error = '';

            return false;
        }

        if ($wpdb instanceof wpdb) {
            $wpdb->last_error = $refused ? 'Lock wait timeout exceeded; try restarting transaction' : '';
        }

        if ($refused) {
            return false;
        }

        $existed = isset($GLOBALS['__wp_test_transients'][$transient]);
        unset($GLOBALS['__wp_test_transients'][$transient]);

        return $existed;
    }
}

// Stubbed site transients — backed by global $__wp_test_site_transients.
// $__wp_test_site_transient_fails makes set_site_transient() report failure.
if (!function_exists('get_site_transient')) {
    function get_site_transient(string $transient): mixed
    {
        return $GLOBALS['__wp_test_site_transients'][$transient] ?? false;
    }
}

if (!function_exists('set_site_transient')) {
    function set_site_transient(string $transient, mixed $value, int $expiration = 0): bool
    {
        if ($GLOBALS['__wp_test_site_transient_fails'] ?? false) {
            return false;
        }

        $GLOBALS['__wp_test_site_transients'][$transient] = $value;
        $GLOBALS['__wp_test_site_transient_expiry'][$transient] = $expiration;

        return true;
    }
}

if (!function_exists('delete_site_transient')) {
    function delete_site_transient(string $transient): bool
    {
        $existed = isset($GLOBALS['__wp_test_site_transients'][$transient]);
        unset($GLOBALS['__wp_test_site_transients'][$transient]);

        return $existed;
    }
}

// Stubbed Object Cache API — backed by global $__wp_test_object_cache.
if (!function_exists('wp_cache_get')) {
    function wp_cache_get(string $key, string $group = '', bool $force = false, ?bool &$found = null): mixed
    {
        // With its server off, a drop-in finds nothing.
        if ($GLOBALS['__wp_test_object_cache_off'] ?? false) {
            $found = false;

            return false;
        }

        // An expiration is honoured as a persistent drop-in does.
        $deadline = $GLOBALS['__wp_test_object_cache_deadline'][$group][$key] ?? 0;

        if ($deadline > 0 && $deadline <= microtime(true)) {
            $found = false;

            return false;
        }

        $found = isset($GLOBALS['__wp_test_object_cache'][$group][$key]);

        return $GLOBALS['__wp_test_object_cache'][$group][$key] ?? false;
    }
}
if (!function_exists('wp_cache_set')) {
    function wp_cache_set(string $key, mixed $data, string $group = '', int $expire = 0): bool
    {
        // True: the server behind the drop-in is off.
        if ($GLOBALS['__wp_test_object_cache_off'] ?? false) {
            return false;
        }

        $GLOBALS['__wp_test_object_cache'][$group][$key] = $data;
        $GLOBALS['__wp_test_object_cache_expire'][$group][$key] = $expire;
        $GLOBALS['__wp_test_object_cache_deadline'][$group][$key] = $expire > 0 ? microtime(true) + $expire : 0;

        return true;
    }
}
if (!function_exists('wp_cache_delete')) {
    function wp_cache_delete(string $key, string $group = ''): bool
    {
        if ($GLOBALS['__wp_test_object_cache_off'] ?? false) {
            return false;
        }

        $existed = isset($GLOBALS['__wp_test_object_cache'][$group][$key]);
        unset($GLOBALS['__wp_test_object_cache'][$group][$key]);

        return $existed;
    }
}
if (!function_exists('wp_using_ext_object_cache')) {
    // Reads $__wp_test_ext_object_cache; every call is counted in $__wp_test_ext_object_cache_calls.
    function wp_using_ext_object_cache(?bool $using = null): bool
    {
        $GLOBALS['__wp_test_ext_object_cache_calls'] = ($GLOBALS['__wp_test_ext_object_cache_calls'] ?? 0) + 1;

        return (bool) ($GLOBALS['__wp_test_ext_object_cache'] ?? false);
    }
}
if (!function_exists('wp_cache_flush_group')) {
    function wp_cache_flush_group(string $group): bool
    {
        $GLOBALS['__wp_test_cache_flushes'][] = 'group:' . $group;

        return true;
    }
}
if (!function_exists('wp_cache_flush')) {
    function wp_cache_flush(): bool
    {
        $GLOBALS['__wp_test_cache_flushes'][] = 'all';
        $GLOBALS['__wp_test_object_cache'] = [];

        return true;
    }
}

// Stubbed Shortcode API — backed by global $__wp_test_shortcodes.
if (!function_exists('add_shortcode')) {
    function add_shortcode(string $tag, callable $callback): void
    {
        $GLOBALS['__wp_test_shortcodes'][$tag] = $callback;
        $GLOBALS['shortcode_tags'][$tag] = $callback;
    }
}
if (!function_exists('remove_shortcode')) {
    function remove_shortcode(string $tag): void
    {
        unset($GLOBALS['__wp_test_shortcodes'][$tag], $GLOBALS['shortcode_tags'][$tag]);
    }
}
if (!function_exists('do_shortcode')) {
    function do_shortcode(string $content): string
    {
        return $content;
    }
}

// Stubbed HTTP API — records requests in $__wp_test_http_requests; response
// configurable via $__wp_test_http_response (array or WP_Error).
if (!function_exists('wp_remote_request')) {
    function wp_remote_request(string $url, array $args = []): mixed
    {
        $GLOBALS['__wp_test_http_requests'][] = ['url' => $url, 'args' => $args];

        // Simulate WP_Http's cURL transport firing `http_api_curl`: when a
        // handle is configured via $__wp_test_http_curl_handle, dispatch it to
        // every callback registered on the action (mTLS one-shot hook path).
        if (isset($GLOBALS['__wp_test_http_curl_handle'])) {
            foreach ($GLOBALS['__wp_test_actions']['http_api_curl'] ?? [] as $registered) {
                ($registered['callback'])($GLOBALS['__wp_test_http_curl_handle']);
            }
        }

        return $GLOBALS['__wp_test_http_response'] ?? [
            'response' => ['code' => 200, 'message' => 'OK'],
            'headers' => [],
            'body' => '',
        ];
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code(mixed $response): int|string
    {
        return is_array($response) ? ($response['response']['code'] ?? '') : '';
    }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body(mixed $response): string
    {
        return is_array($response) ? (string) ($response['body'] ?? '') : '';
    }
}
if (!function_exists('wp_remote_retrieve_headers')) {
    function wp_remote_retrieve_headers(mixed $response): array
    {
        return is_array($response) ? (array) ($response['headers'] ?? []) : [];
    }
}

// Stubbed generic Metadata API — backed by $__wp_test_metadata[type][id][key].
if (!function_exists('get_metadata')) {
    function get_metadata(string $meta_type, int $object_id, string $meta_key = '', bool $single = false): mixed
    {
        $value = $GLOBALS['__wp_test_metadata'][$meta_type][$object_id][$meta_key] ?? null;
        if ($value === null) {
            return $single ? '' : [];
        }

        return $single ? $value : [$value];
    }
}
if (!function_exists('update_metadata')) {
    // Like WordPress: returns the new meta ID (int) when the key is new, true on update.
    function update_metadata(string $meta_type, int $object_id, string $meta_key, mixed $meta_value): bool|int
    {
        $isNew = !array_key_exists($meta_key, $GLOBALS['__wp_test_metadata'][$meta_type][$object_id] ?? []);
        $GLOBALS['__wp_test_metadata'][$meta_type][$object_id][$meta_key] = $meta_value;

        return $isNew ? 7 : true;
    }
}
if (!function_exists('delete_metadata')) {
    function delete_metadata(string $meta_type, int $object_id, string $meta_key, mixed $meta_value = '', bool $delete_all = false): bool
    {
        $existed = isset($GLOBALS['__wp_test_metadata'][$meta_type][$object_id][$meta_key]);
        unset($GLOBALS['__wp_test_metadata'][$meta_type][$object_id][$meta_key]);

        return $existed;
    }
}

// Stubbed admin menu registration — records in $__wp_test_admin_menus.
if (!function_exists('add_menu_page')) {
    function add_menu_page(string $page_title, string $menu_title, string $capability, string $menu_slug, callable|string $callback = '', string $icon_url = '', ?int $position = null): string
    {
        $GLOBALS['__wp_test_admin_menus'][$menu_slug] = ['page_title' => $page_title, 'menu_title' => $menu_title, 'capability' => $capability, 'icon_url' => $icon_url, 'position' => $position];

        return 'toplevel_page_' . $menu_slug;
    }
}
if (!function_exists('add_submenu_page')) {
    function add_submenu_page(string $parent_slug, string $page_title, string $menu_title, string $capability, string $menu_slug, callable|string $callback = ''): string
    {
        $GLOBALS['__wp_test_admin_submenus'][$menu_slug] = ['parent_slug' => $parent_slug, 'page_title' => $page_title, 'menu_title' => $menu_title, 'capability' => $capability, 'callback' => $callback];

        return $parent_slug . '_page_' . $menu_slug;
    }
}

// Stubbed rewrite API — records rules in $__wp_test_rewrite_rules, counts
// flushes in $__wp_test_flush_rewrite, reads query vars from $__wp_test_query_vars.
if (!function_exists('add_rewrite_rule')) {
    function add_rewrite_rule(string $regex, string $query, string $after = 'top'): void
    {
        $GLOBALS['__wp_test_rewrite_rules'][] = ['regex' => $regex, 'query' => $query, 'after' => $after];
    }
}
if (!function_exists('flush_rewrite_rules')) {
    function flush_rewrite_rules(bool $hard = true): void
    {
        $GLOBALS['__wp_test_flush_rewrite'][] = $hard;
    }
}
if (!function_exists('get_query_var')) {
    function get_query_var(string $query_var, mixed $default_value = ''): mixed
    {
        return $GLOBALS['__wp_test_query_vars'][$query_var] ?? $default_value;
    }
}

// Stubbed WP — the request-parsing class whose global $wp carries the rule
// WordPress matched; a test sets request, matched_rule and matched_query.
if (!class_exists('WP')) {
    class WP
    {
        /** @var string */
        public $request = '';

        /** @var string */
        public $matched_rule = '';

        /** @var string */
        public $matched_query = '';
    }
}

// Stubbed wp_upload_dir() — configurable via $__wp_test_upload_dir.
if (!function_exists('wp_upload_dir')) {
    function wp_upload_dir(?string $time = null, bool $create_dir = true, bool $refresh_cache = false): array
    {
        return $GLOBALS['__wp_test_upload_dir'] ?? [
            'basedir' => sys_get_temp_dir() . '/middag-test-uploads',
            'baseurl' => 'http://example.test/wp-content/uploads',
        ];
    }
}

// ─── Gettext stubs (mirror-test batch B) ─────────────────────────────────────

// Stubbed __() — looks up $__wp_test_translations[domain][text]; falls back to
// the original text (real WP behaviour for untranslated strings).
if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $GLOBALS['__wp_test_translations'][$domain][$text] ?? $text;
    }
}

// Stubbed _n() — plural selection: a translation entry keyed "single|plural"
// may provide [singular, plural]; otherwise falls back to __() per form.
if (!function_exists('_n')) {
    function _n(string $single, string $plural, int $number, string $domain = 'default'): string
    {
        $entry = $GLOBALS['__wp_test_translations'][$domain][$single . '|' . $plural] ?? null;

        if (is_array($entry)) {
            return $number === 1 ? $entry[0] : $entry[1];
        }

        return $number === 1 ? __($single, $domain) : __($plural, $domain);
    }
}

// Stubbed did_action(): reads $__wp_test_did_action (hook => count); the same
// stub as in wp-request-stubs.php, so either file may load first.
if (!function_exists('did_action')) {
    function did_action(string $hook_name): int
    {
        return $GLOBALS['__wp_test_did_action'][$hook_name] ?? 0;
    }
}

// Stubbed wp_doing_cron(), doing_action() and wp_get_session_token():
// $__wp_test_doing_cron, $__wp_test_current_action and
// $__wp_test_session_token.
if (!function_exists('wp_doing_cron')) {
    function wp_doing_cron(): bool
    {
        return (bool) ($GLOBALS['__wp_test_doing_cron'] ?? false);
    }
}

// Stubbed _doing_it_wrong(): records each call in $__wp_test_doing_it_wrong
// as [function, message, version].
if (!function_exists('_doing_it_wrong')) {
    function _doing_it_wrong(string $function_name, string $message, string $version): void
    {
        $GLOBALS['__wp_test_doing_it_wrong'][] = [$function_name, $message, $version];
    }
}

// Stubbed is_admin(): $__wp_test_is_admin, false by default.
if (!function_exists('is_admin')) {
    function is_admin(): bool
    {
        return (bool) ($GLOBALS['__wp_test_is_admin'] ?? false);
    }
}

// Stubbed wp_doing_ajax(): $__wp_test_doing_ajax, false by default.
if (!function_exists('wp_doing_ajax')) {
    function wp_doing_ajax(): bool
    {
        return (bool) ($GLOBALS['__wp_test_doing_ajax'] ?? false);
    }
}

// Stubbed wp_is_fatal_error_handler_enabled(): $__wp_test_fatal_handler, true by default as in WordPress.
if (!function_exists('wp_is_fatal_error_handler_enabled')) {
    function wp_is_fatal_error_handler_enabled(): bool
    {
        return (bool) ($GLOBALS['__wp_test_fatal_handler'] ?? true);
    }
}

if (!function_exists('doing_action')) {
    function doing_action(?string $hook_name = null): bool
    {
        $current = $GLOBALS['__wp_test_current_action'] ?? null;

        return $hook_name === null ? $current !== null : $current === $hook_name;
    }
}

// Stubbed WP_Session_Tokens: the tokens of each user in $__wp_test_sessions.
if (!class_exists('WP_Session_Tokens')) {
    final class WP_Session_Tokens
    {
        private function __construct(private readonly int $user_id) {}

        public static function get_instance(int $user_id): self
        {
            return new self($user_id);
        }

        public function create(int $expiration): string
        {
            $token = bin2hex(random_bytes(21));
            $GLOBALS['__wp_test_sessions'][$this->user_id][$token] = $expiration;

            return $token;
        }

        public function verify(string $token): bool
        {
            return isset($GLOBALS['__wp_test_sessions'][$this->user_id][$token]);
        }

        public function destroy_others(string $token_to_keep): void
        {
            // As WordPress does: a token that is not one of the user keeps nothing.
            $GLOBALS['__wp_test_sessions'][$this->user_id] = array_intersect_key($GLOBALS['__wp_test_sessions'][$this->user_id] ?? [], [$token_to_keep => true]);
        }

        public function destroy_all(): void
        {
            unset($GLOBALS['__wp_test_sessions'][$this->user_id]);
        }
    }
}

if (!function_exists('wp_get_session_token')) {
    function wp_get_session_token(): string
    {
        return (string) ($GLOBALS['__wp_test_session_token'] ?? '');
    }
}

// Stubbed determine_locale(): $__wp_test_locale, default en_US.
if (!function_exists('determine_locale')) {
    function determine_locale(): string
    {
        return $GLOBALS['__wp_test_locale'] ?? 'en_US';
    }
}

// Stubbed switch_to_locale(): a locale listed in $__wp_test_locale_catalogues
// is installed; switching swaps $__wp_test_translations for its catalogues and
// pushes the previous state, which restore_previous_locale() pops. Every call
// is recorded in $__wp_test_locale_switches.
if (!function_exists('switch_to_locale')) {
    function switch_to_locale(string $locale): bool
    {
        $GLOBALS['__wp_test_locale_switches'][] = 'switch:' . $locale;

        if (!isset($GLOBALS['__wp_test_locale_catalogues'][$locale])) {
            return false;
        }

        $GLOBALS['__wp_test_locale_stack'][] = [determine_locale(), $GLOBALS['__wp_test_translations'] ?? []];
        $GLOBALS['__wp_test_locale'] = $locale;
        $GLOBALS['__wp_test_translations'] = $GLOBALS['__wp_test_locale_catalogues'][$locale];

        return true;
    }
}

if (!function_exists('restore_previous_locale')) {
    function restore_previous_locale(): false|string
    {
        $GLOBALS['__wp_test_locale_switches'][] = 'restore';
        $previous = array_pop($GLOBALS['__wp_test_locale_stack']);

        if (!is_array($previous)) {
            return false;
        }

        [$GLOBALS['__wp_test_locale'], $GLOBALS['__wp_test_translations']] = $previous;

        return $GLOBALS['__wp_test_locale'];
    }
}

if (!class_exists('Translation_Entry')) {
    class Translation_Entry
    {
        public ?string $singular = null;

        /** @param array<string, mixed> $args */
        public function __construct(array $args = [])
        {
            $this->singular = isset($args['singular']) && is_string($args['singular']) ? $args['singular'] : null;
        }
    }
}

// Catalogue of the stubs: $__wp_test_translations[domain][key], where key is a
// singular (value: its translation) or "single|plural" (value: [singular
// translation, plural translation]).
//
// __wp_test_catalogue_entry() finds the forms of one key exactly, as the l10n
// files of WordPress 6.5+ do ("single\0plural" or "single").
if (!function_exists('__wp_test_catalogue_entry')) {
    /** @return null|list<string> */
    function __wp_test_catalogue_entry(string $domain, string $key): ?array
    {
        $value = $GLOBALS['__wp_test_translations'][$domain][$key] ?? null;

        return match (true) {
            is_string($value) => [$value],
            is_array($value) => array_values(array_map('strval', $value)),
            default => null,
        };
    }
}

// __wp_test_catalogue_by_singular() finds the forms of the entry whose singular
// msgid is $singular, as the legacy Translations object keys its entries.
if (!function_exists('__wp_test_catalogue_by_singular')) {
    /** @return null|list<string> */
    function __wp_test_catalogue_by_singular(string $domain, string $singular): ?array
    {
        foreach (array_keys($GLOBALS['__wp_test_translations'][$domain] ?? []) as $key) {
            if (explode('|', (string) $key, 2)[0] === $singular) {
                return __wp_test_catalogue_entry($domain, (string) $key);
            }
        }

        return null;
    }
}

// The legacy gettext object (Translations, the parent of MO), with the public
// surface of wp-includes/pomo/translations.php: translate() and
// translate_plural() give the source back for a miss.
if (!class_exists('Translations')) {
    class Translations
    {
        public function __construct(private readonly string $domain = 'default') {}

        public function translate_entry(Translation_Entry &$entry): false|Translation_Entry
        {
            return $entry->singular !== null && __wp_test_catalogue_by_singular($this->domain, $entry->singular) !== null ? $entry : false;
        }

        public function translate(?string $singular, ?string $context = null): ?string
        {
            if ($singular === null) {
                return null;
            }

            return __wp_test_catalogue_by_singular($this->domain, $singular)[0] ?? $singular;
        }

        public function translate_plural(?string $singular, ?string $plural, float|int $count, ?string $context = null): ?string
        {
            $forms = $singular === null ? null : __wp_test_catalogue_by_singular($this->domain, $singular);

            if ($forms === null) {
                return (int) $count === 1 ? $singular : $plural;
            }

            return (int) $count === 1 ? $forms[0] : ($forms[1] ?? $forms[0]);
        }
    }
}

// The catalogue of a domain with nothing loaded (wp-includes/pomo/translations.php).
if (!class_exists('NOOP_Translations')) {
    class NOOP_Translations
    {
        public function translate_entry(Translation_Entry &$entry): false
        {
            return false;
        }

        public function translate(?string $singular, ?string $context = null): ?string
        {
            return $singular;
        }

        public function translate_plural(?string $singular, ?string $plural, float|int $count, ?string $context = null): ?string
        {
            return (int) $count === 1 ? $singular : $plural;
        }
    }
}

// The WordPress 6.5+ l10n controller (wp-includes/l10n/class-wp-translation-
// controller.php): translate() and translate_plural() give false for a miss;
// translate_plural() tries "single\0plural", then the singular alone.
if (!class_exists('WP_Translation_Controller')) {
    final class WP_Translation_Controller
    {
        private static ?self $instance = null;

        public static function get_instance(): self
        {
            return self::$instance ??= new self();
        }

        public function translate(string $text, string $context = '', string $textdomain = 'default', ?string $locale = null): false|string
        {
            return __wp_test_catalogue_entry($textdomain, $text)[0] ?? false;
        }

        /** @param array{0: string, 1: string} $plurals */
        public function translate_plural(array $plurals, int $number, string $context = '', string $textdomain = 'default', ?string $locale = null): false|string
        {
            $forms = __wp_test_catalogue_entry($textdomain, $plurals[0] . '|' . $plurals[1])
                ?? __wp_test_catalogue_entry($textdomain, $plurals[0]);

            if ($forms === null) {
                return false;
            }

            return $number === 1 ? $forms[0] : ($forms[1] ?? $forms[0]);
        }
    }
}

// WP_Translations (wp-includes/l10n/class-wp-translations.php), the view of the
// controller that get_translations_for_domain() returns for a domain loaded by
// it: translate(), translate_plural(), make_entry() and __get() only; it has
// no translate_entry().
if (!class_exists('WP_Translations')) {
    class WP_Translations
    {
        public function __construct(private readonly WP_Translation_Controller $controller, private readonly string $textdomain = 'default') {}

        public function __get(string $name): mixed
        {
            return $name === 'entries' || $name === 'headers' ? [] : null;
        }

        /** @return array{0: Translation_Entry, 1: string} */
        public function make_entry(string $original, string $translations): array
        {
            return [new Translation_Entry(['singular' => $original]), $translations];
        }

        public function translate(?string $singular, ?string $context = ''): ?string
        {
            if ($singular === null) {
                return null;
            }

            $translation = $this->controller->translate($singular, (string) $context, $this->textdomain);

            return $translation !== false ? $translation : $singular;
        }

        public function translate_plural(?string $singular, ?string $plural, float|int $count = 1, ?string $context = ''): ?string
        {
            if ($singular === null || $plural === null) {
                return $singular;
            }

            $translation = $this->controller->translate_plural([$singular, $plural], (int) $count, (string) $context, $this->textdomain);

            if ($translation !== false) {
                return $translation;
            }

            return (int) $count === 1 ? $singular : $plural;
        }
    }
}

// Stubbed get_translations_for_domain(): by $__wp_test_translations_format,
// 'l10n' (the default) gives a WP_Translations, as a domain loaded by WordPress
// 6.5+ does; 'mo' a legacy Translations; 'noop' a NOOP_Translations, as a
// domain with nothing loaded. Calls are counted in $__wp_test_catalogue_reads.
if (!function_exists('get_translations_for_domain')) {
    function get_translations_for_domain(string $domain): object
    {
        $GLOBALS['__wp_test_catalogue_reads'] = ($GLOBALS['__wp_test_catalogue_reads'] ?? 0) + 1;

        return match ($GLOBALS['__wp_test_translations_format'] ?? 'l10n') {
            'mo' => new Translations($domain),
            'noop' => new NOOP_Translations(),
            default => new WP_Translations(WP_Translation_Controller::get_instance(), $domain),
        };
    }
}

// ─── Users API stubs (mirror-test batch B) ───────────────────────────────────

// Stubbed get_user_by() — resolves from $__wp_test_users_by[field][value]
// (field lowercased so 'id'/'ID' both work, as in real WP).
if (!function_exists('get_user_by')) {
    function get_user_by(string $field, int|string $value): false|WP_User
    {
        $user = $GLOBALS['__wp_test_users_by'][strtolower($field)][(string) $value] ?? null;

        return $user instanceof WP_User ? $user : false;
    }
}

// Stubbed WP_User_Request and wp_get_user_request() — reads $__wp_test_user_requests[id].
if (!class_exists('WP_User_Request')) {
    class WP_User_Request
    {
        public string $email = '';

        // A string, as WordPress keeps it.
        public string $user_id = '0';
    }
}

if (!function_exists('wp_get_user_request')) {
    function wp_get_user_request(int $request_id): false|WP_User_Request
    {
        return $GLOBALS['__wp_test_user_requests'][$request_id] ?? false;
    }
}

// Stubbed WP_User_Query — records query vars in $__wp_test_user_queries;
// results/total configurable via $__wp_test_user_query_results / _total.
if (!class_exists('WP_User_Query')) {
    class WP_User_Query
    {
        public array $query_vars = [];

        public function __construct(array $query = [])
        {
            if ([] !== $query) {
                $this->query_vars = $query;
            }

            $GLOBALS['__wp_test_user_queries'][] = $query;
        }

        public function get_results(): array
        {
            return $GLOBALS['__wp_test_user_query_results'] ?? [];
        }

        public function get_total(): int
        {
            return (int) ($GLOBALS['__wp_test_user_query_total'] ?? count($this->get_results()));
        }
    }
}

// Stubbed wp_insert_user() — records in $__wp_test_inserted_users; result
// configurable via $__wp_test_insert_user_result (defaults to a fresh ID).
if (!function_exists('wp_insert_user')) {
    function wp_insert_user(array $userdata): int|WP_Error
    {
        $GLOBALS['__wp_test_inserted_users'][] = $userdata;

        return $GLOBALS['__wp_test_insert_user_result'] ?? count($GLOBALS['__wp_test_inserted_users']);
    }
}

// Stubbed wp_update_user() — records in $__wp_test_updated_users; result
// configurable via $__wp_test_update_user_result (defaults to the given ID).
if (!function_exists('wp_update_user')) {
    function wp_update_user(array $userdata): int|WP_Error
    {
        $GLOBALS['__wp_test_updated_users'][] = $userdata;

        return $GLOBALS['__wp_test_update_user_result'] ?? (int) ($userdata['ID'] ?? 0);
    }
}

// ─── User-meta stubs (mirror-test batch B) ───────────────────────────────────
// Backed by the same $__wp_test_metadata['user'] map as the generic Metadata
// API stubs above, so both seams observe one state.

// Stubbed delete_metadata_by_mid() — deletes the row through the global $wpdb, as WordPress does.
if (!function_exists('delete_metadata_by_mid')) {
    function delete_metadata_by_mid(string $meta_type, int $meta_id): bool
    {
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->{$meta_type . 'meta'} . ' WHERE umeta_id = %d', $meta_id)) > 0;
    }
}
if (!function_exists('get_user_meta')) {
    function get_user_meta(int $user_id, string $key = '', bool $single = false): mixed
    {
        if ($key === '') {
            $all = $GLOBALS['__wp_test_metadata']['user'][$user_id] ?? [];

            return array_map(static fn ($value): array => [$value], $all);
        }

        return get_metadata('user', $user_id, $key, $single);
    }
}
if (!function_exists('update_user_meta')) {
    function update_user_meta(int $user_id, string $meta_key, mixed $meta_value): bool|int
    {
        return update_metadata('user', $user_id, $meta_key, $meta_value);
    }
}
if (!function_exists('delete_user_meta')) {
    function delete_user_meta(int $user_id, string $meta_key): bool
    {
        return delete_metadata('user', $user_id, $meta_key);
    }
}

// ─── Post-meta stubs ─────────────────────────────────────────────────────────
// Backed by the same $__wp_test_metadata['post'] map as the generic Metadata
// API stubs above, so both seams observe one state.

if (!function_exists('get_post_meta')) {
    function get_post_meta(int $post_id, string $key = '', bool $single = false): mixed
    {
        if ($key === '') {
            $all = $GLOBALS['__wp_test_metadata']['post'][$post_id] ?? [];

            return array_map(static fn ($value): array => [$value], $all);
        }

        return get_metadata('post', $post_id, $key, $single);
    }
}
if (!function_exists('update_post_meta')) {
    function update_post_meta(int $post_id, string $meta_key, mixed $meta_value): bool|int
    {
        return update_metadata('post', $post_id, $meta_key, $meta_value);
    }
}
if (!function_exists('delete_post_meta')) {
    function delete_post_meta(int $post_id, string $meta_key): bool
    {
        return delete_metadata('post', $post_id, $meta_key);
    }
}
if (!function_exists('update_postmeta_cache')) {
    /**
     * @param int[] $post_ids
     */
    function update_postmeta_cache(array $post_ids): array
    {
        $GLOBALS['__wp_test_primed_postmeta'][] = $post_ids;

        return [];
    }
}
if (!function_exists('metadata_exists')) {
    function metadata_exists(string $meta_type, int $object_id, string $meta_key): bool
    {
        return isset($GLOBALS['__wp_test_metadata'][$meta_type][$object_id][$meta_key]);
    }
}
if (!function_exists('maybe_unserialize')) {
    function maybe_unserialize(mixed $data): mixed
    {
        if (is_string($data)) {
            $trimmed = trim($data);
            if ($trimmed === 'b:0;') {
                return false;
            }
            $unserialized = @unserialize($trimmed);
            if ($unserialized !== false) {
                return $unserialized;
            }
        }

        return $data;
    }
}

// Stubbed is_user_logged_in() — reads global $__wp_test_logged_in (default false).
if (!function_exists('is_user_logged_in')) {
    function is_user_logged_in(): bool
    {
        return (bool) ($GLOBALS['__wp_test_logged_in'] ?? false);
    }
}

// Stubbed is_super_admin(): reads $__wp_test_super_admins (list of ids).
if (!function_exists('is_super_admin')) {
    function is_super_admin(false|int $user_id = false): bool
    {
        return in_array($user_id === false ? get_current_user_id() : $user_id, $GLOBALS['__wp_test_super_admins'] ?? [], true);
    }
}

// Stubbed is_user_member_of_blog(): reads $__wp_test_blog_members (list of
// ids); every user is a member when the list is not set.
if (!function_exists('is_user_member_of_blog')) {
    function is_user_member_of_blog(int $user_id = 0, int $blog_id = 0): bool
    {
        return !isset($GLOBALS['__wp_test_blog_members']) || in_array($user_id, $GLOBALS['__wp_test_blog_members'], true);
    }
}

// Stubbed wp_login_url().
if (!function_exists('wp_login_url')) {
    function wp_login_url(string $redirect = '', bool $force_reauth = false): string
    {
        // As WordPress: the redirect target goes URL-encoded into redirect_to.
        return 'http://example.test/wp-login.php' . ($redirect === '' ? '' : '?redirect_to=' . urlencode($redirect));
    }
}

// Stubbed auth_redirect() — real WP redirects to wp-login and exits; here it
// records the redirect in global $__wp_test_auth_redirected so a test can assert
// the login gate fired, without terminating the process.
if (!function_exists('auth_redirect')) {
    function auth_redirect(): void
    {
        $GLOBALS['__wp_test_auth_redirected'] = true;
    }
}

// Stubbed wp_die() — real WP halts the request; here it throws WpDieSignal so a
// test can assert a capability denial (the message/args are carried on the
// exception for inspection).
if (!class_exists('WpDieSignal')) {
    class WpDieSignal extends RuntimeException
    {
        /** @param array<string, mixed> $args */
        public function __construct(public readonly string $wpMessage = '', public readonly array $wpArgs = [])
        {
            parent::__construct($wpMessage);
        }
    }
}
if (!function_exists('wp_die')) {
    /** @param array<string, mixed> $args */
    function wp_die(string $message = '', string $title = '', array $args = []): never
    {
        throw new WpDieSignal($message, $args);
    }
}

// ─── WP-CLI stub ─────────────────────────────────────────────────────────────

// Stubbed WP_CLI — records add_command() in $__wp_test_cli_commands, line() in
// $__wp_test_cli_lines and halt() in $__wp_test_cli_halt. Real WP-CLI exits on
// halt(); the stub returns so a test can assert the code. The WP_CLI constant is
// NOT defined here: a test that needs a WP-CLI context defines it in a separate
// process.
if (!class_exists('WP_CLI')) {
    class WP_CLI
    {
        /** @param array<string, mixed> $args */
        public static function add_command(string $name, mixed $callable, array $args = []): bool
        {
            $GLOBALS['__wp_test_cli_commands'][$name] = ['callable' => $callable, 'args' => $args];

            return true;
        }

        public static function line(string $message = ''): void
        {
            $GLOBALS['__wp_test_cli_lines'][] = $message;
        }

        public static function halt(int $return_code): void
        {
            $GLOBALS['__wp_test_cli_halt'] = $return_code;
        }
    }
}

// Stubbed current_action() — reads global $__wp_test_current_action.
if (!function_exists('current_action')) {
    function current_action(): false|string
    {
        return $GLOBALS['__wp_test_current_action'] ?? false;
    }
}

// Stubbed get_file_data() — reads the headers asked for from the file, as WordPress does.
if (!function_exists('get_file_data')) {
    function get_file_data(string $file, array $default_headers, string $context = ''): array
    {
        $data = is_file($file) ? (string) file_get_contents($file, false, null, 0, 8192) : '';
        $headers = [];

        foreach ($default_headers as $field => $regex) {
            $headers[$field] = preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote($regex, '/') . ':(.*)$/mi', $data, $match) === 1
                ? trim($match[1])
                : '';
        }

        return $headers;
    }
}

// Stubbed wp_salt() — a fixed per-scheme value, or the one a test sets in $__wp_test_salt.
if (!function_exists('wp_salt')) {
    function wp_salt(string $scheme = 'auth'): string
    {
        $salt = $GLOBALS['__wp_test_salt'][$scheme] ?? null;

        return is_string($salt) ? $salt : 'test-salt-' . $scheme;
    }
}

// Stubbed wp_get_environment_type() — the raw type a test sets, `production` by default.
if (!function_exists('wp_get_environment_type')) {
    function wp_get_environment_type(): string
    {
        $type = $GLOBALS['__wp_test_environment_type'] ?? 'production';

        return is_string($type) ? $type : 'production';
    }
}

// Stubbed wp_is_serving_rest_request(): $__wp_test_serving_rest.
if (!function_exists('wp_is_serving_rest_request')) {
    function wp_is_serving_rest_request(): bool
    {
        return (bool) ($GLOBALS['__wp_test_serving_rest'] ?? false);
    }
}

// Stubbed rest_get_authenticated_app_password(): $__wp_test_app_password, null by default.
if (!function_exists('rest_get_authenticated_app_password')) {
    function rest_get_authenticated_app_password(): ?string
    {
        $uuid = $GLOBALS['__wp_test_app_password'] ?? null;

        return \is_string($uuid) ? $uuid : null;
    }
}

// Stubbed wp_http_validate_url(): an http or https URL with a host and no
// user info passes, anything else is false. Only the unit suite runs on it:
// the destination guard is proved on a real WordPress in tests/Integration.
if (!function_exists('wp_http_validate_url')) {
    function wp_http_validate_url(mixed $url): false|string
    {
        if (!\is_string($url) || $url === '') {
            return false;
        }

        $parts = parse_url($url);

        if (!\is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return $url;
    }
}

// Stubbed _wp_http_get_object(): block_request() answers $__wp_test_block_request (false by default).
if (!function_exists('_wp_http_get_object')) {
    function _wp_http_get_object(): object
    {
        return new class {
            public function block_request(string $uri): bool
            {
                return (bool) ($GLOBALS['__wp_test_block_request'] ?? false);
            }
        };
    }
}

// Stubbed multisite. With $__wp_test_multisite true: the network's sites are
// $__wp_test_sites (list<int>, [1] by default), get_sites() records its
// arguments in $__wp_test_get_sites_args, switch_to_blog() records each switch
// in $__wp_test_switches and swaps $__wp_test_options with the site's own
// store in $__wp_test_site_options, and restore_current_blog() swaps back.
// Network options are $__wp_test_network_options. A switch also sets the
// global $wpdb's prefix to the site's (wp_ for site 1, wp_<id>_ otherwise).
if (!function_exists('get_current_network_id')) {
    function get_current_network_id(): int
    {
        return (int) ($GLOBALS['__wp_test_network_id'] ?? 1);
    }
}

if (!function_exists('__wp_test_site_prefix')) {
    function __wp_test_site_prefix(int $site_id): void
    {
        if (isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb']) && property_exists($GLOBALS['wpdb'], 'prefix')) {
            $GLOBALS['wpdb']->prefix = $site_id === 1 ? 'wp_' : 'wp_' . $site_id . '_';
        }
    }
}
if (!function_exists('get_sites')) {
    function get_sites(array $args = []): array
    {
        $GLOBALS['__wp_test_get_sites_args'][] = $args;

        return $GLOBALS['__wp_test_sites'] ?? [1];
    }
}

if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id(): int
    {
        return (int) ($GLOBALS['__wp_test_blog_id'] ?? 1);
    }
}

if (!function_exists('switch_to_blog')) {
    function switch_to_blog(int $new_blog_id, bool $deprecated = false): bool
    {
        $current = get_current_blog_id();
        $GLOBALS['__wp_test_site_options'][$current] = $GLOBALS['__wp_test_options'] ?? [];
        $GLOBALS['__wp_test_blog_stack'][] = $current;
        $GLOBALS['__wp_test_blog_id'] = $new_blog_id;
        $GLOBALS['__wp_test_options'] = $GLOBALS['__wp_test_site_options'][$new_blog_id] ?? [];
        $GLOBALS['__wp_test_switches'][] = $new_blog_id;
        __wp_test_site_prefix($new_blog_id);

        return true;
    }
}

if (!function_exists('restore_current_blog')) {
    function restore_current_blog(): bool
    {
        $stack = $GLOBALS['__wp_test_blog_stack'] ?? [];

        if ($stack === []) {
            return false;
        }

        $previous = array_pop($stack);
        $GLOBALS['__wp_test_blog_stack'] = $stack;
        $GLOBALS['__wp_test_site_options'][get_current_blog_id()] = $GLOBALS['__wp_test_options'] ?? [];
        $GLOBALS['__wp_test_blog_id'] = $previous;
        $GLOBALS['__wp_test_options'] = $GLOBALS['__wp_test_site_options'][$previous] ?? [];
        __wp_test_site_prefix($previous);

        return true;
    }
}

if (!function_exists('get_site_option')) {
    function get_site_option(string $option, mixed $default_value = false, bool $deprecated = true): mixed
    {
        return $GLOBALS['__wp_test_network_options'][$option] ?? $default_value;
    }
}

if (!function_exists('update_site_option')) {
    function update_site_option(string $option, mixed $value): bool
    {
        $GLOBALS['__wp_test_network_options'][$option] = $value;

        return true;
    }
}

if (!function_exists('delete_site_option')) {
    function delete_site_option(string $option): bool
    {
        unset($GLOBALS['__wp_test_network_options'][$option]);

        return true;
    }
}

if (!function_exists('wp_normalize_path')) {
    function wp_normalize_path(string $path): string
    {
        return (string) preg_replace('|(?<=.)/+|', '/', str_replace('\\', '/', $path));
    }
}

if (!function_exists('plugin_basename')) {
    // As WordPress: the path below a folder of plugins, or the whole path
    // without its first slash. `__wp_test_plugin_folders` lists the folders.
    function plugin_basename(string $file): string
    {
        $file = wp_normalize_path($file);

        foreach ($GLOBALS['__wp_test_plugin_folders'] ?? [] as $folder) {
            if (str_starts_with($file, $folder . '/')) {
                return substr($file, strlen($folder) + 1);
            }
        }

        return trim($file, '/');
    }
}

// Stubbed wp_timezone_string() and wp_timezone(), as WordPress writes them
// (functions.php): the `timezone_string` option, or the `gmt_offset` option as
// a `±HH:MM` offset when the site picked an offset instead of a city.
if (!function_exists('wp_timezone_string')) {
    function wp_timezone_string(): string
    {
        $timezoneString = get_option('timezone_string');

        if (\is_string($timezoneString) && '' !== $timezoneString) {
            return $timezoneString;
        }

        $offset = (float) get_option('gmt_offset');
        $hours = (int) $offset;
        $minutes = $offset - $hours;

        return \sprintf('%s%02d:%02d', $offset < 0 ? '-' : '+', abs($hours), abs($minutes * 60));
    }
}

if (!function_exists('wp_timezone')) {
    function wp_timezone(): DateTimeZone
    {
        return new DateTimeZone(wp_timezone_string());
    }
}
