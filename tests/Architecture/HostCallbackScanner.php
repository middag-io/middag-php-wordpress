<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Bus\WpHostEventBridge;
use Middag\WordPress\Cron\CronRegistrar;
use Middag\WordPress\Database\LateClearings;
use Middag\WordPress\Definition\DefinitionRegistrar;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpHookSnapshot;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Settings\SettingsRegistrar;
use Middag\WordPress\Support\AdminSupport;
use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Support\LifecycleSupport;
use Middag\WordPress\Support\PostTypeSupport;
use Middag\WordPress\Support\PrivacySupport;
use Middag\WordPress\Support\SettingsSupport;
use Middag\WordPress\Support\ShortcodeSupport;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ClosureUse;
use PhpParser\Node\ComplexType;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds every WordPress callback a source tree registers and classifies it
 * by the closed callback table of WP-008, rule 24, by static analysis: no
 * list of callbacks is kept by hand.
 *
 * A registration is a call to one of the library's registration seams
 * ({@see self::SINKS}). The hook is read from the call (a string, a
 * constant, a concatenation, a method that returns one); the callback is
 * resolved to its body (a closure, an arrow function, a first-class
 * callable or `[$this, 'method']`, a variable assigned one of those, or the
 * method that builds it). A callback that comes from a caller (a
 * parameter, a property) is forwarded: the seam that forwards it must be on
 * {@see self::FORWARDERS}. A raw WordPress registration function outside its
 * seam, and a registration function the library does not offer, are
 * findings.
 *
 * The reads of a callback are collected over everything it reaches in the
 * tree: the calls on `$this`, on a typed property, on the result of a typed
 * method and on a class of the tree.
 *
 * @internal
 */
final class HostCallbackScanner
{
    public const string USER = 'user';

    public const string ENTRY = 'entry';

    public const string SYSTEM = 'system';

    public const string SCREEN = 'screen';

    /**
     * WP-008, rule 24, for the hooks the library registers. A key that ends
     * with `*` matches a prefix. A hook not on the table is a user callback.
     *
     * - user: calls `WpCallbackGate`, or is registered by an entry class
     *   and enters the kernel;
     * - entry: a hook an entry adds for its own request, only from an entry class;
     * - system: reads no request input and no current user;
     * - screen: reads no request input.
     */
    public const array TABLE = [
        'admin_post_*' => self::USER,
        'wp_ajax_*' => self::USER,
        'heartbeat_received' => self::USER,
        'heartbeat_nopriv_received' => self::USER,
        'shortcode' => self::USER,
        'admin menu page' => self::USER,
        'wp_privacy_personal_data_exporters' => self::USER,
        'wp_privacy_personal_data_erasers' => self::USER,
        'rest_authentication_errors' => self::ENTRY,
        'rest_pre_dispatch' => self::ENTRY,
        'rest_post_dispatch' => self::ENTRY,
        'rest_pre_serve_request' => self::ENTRY,
        'query_vars' => self::ENTRY,
        'redirect_canonical' => self::ENTRY,
        'shutdown' => self::ENTRY,
        'wp_login' => self::SYSTEM,
        'set_logged_in_cookie' => self::SYSTEM,
        'wp_logout' => self::SYSTEM,
        'middaglib_session_gc_*' => self::SYSTEM,
        'cron_schedules' => self::SYSTEM,
        'pre_schedule_event' => self::SYSTEM,
        'pre_reschedule_event' => self::SYSTEM,
        'pre_unschedule_event' => self::SYSTEM,
        'pre_clear_scheduled_hook' => self::SYSTEM,
        'pre_unschedule_hook' => self::SYSTEM,
        // WP-010: the task of a queued message and the ticks and reconcile of
        // the recurring commands, each named `<component>_...`, and the
        // redelivery hooks of Action Scheduler.
        '*_messenger_envelope' => self::SYSTEM,
        '*_recurring_*' => self::SYSTEM,
        'action_scheduler_before_execute' => self::SYSTEM,
        'action_scheduler_failed_execution' => self::SYSTEM,
        'action_scheduler_unexpected_shutdown' => self::SYSTEM,
        'action_scheduler_failed_action' => self::SYSTEM,
        'action_scheduler_before_process_queue' => self::SYSTEM,
        // WP-011, "Multisite": a site created or deleted on the network.
        'wp_initialize_site' => self::SYSTEM,
        'wp_uninitialize_site' => self::SYSTEM,
        'wpmu_drop_tables' => self::SYSTEM,
        'activation' => self::SYSTEM,
        'deactivation' => self::SYSTEM,
        'wp_mail_failed' => self::SYSTEM,
        'phpmailer_init' => self::SYSTEM,
        'http_api_curl' => self::SYSTEM,
        // WP-012: the schema adapter's watch over the statements of its own
        // dbDelta() run, added before the run and removed after it.
        'query' => self::SYSTEM,
        'option_page_capability_*' => self::SYSTEM,
        'own hook' => self::SYSTEM,
        'admin_notices' => self::SCREEN,
        'network_admin_notices' => self::SCREEN,
        'site_status_tests' => self::SCREEN,
        'settings section' => self::SCREEN,
        'settings field' => self::SCREEN,
        'settings sanitize' => self::SCREEN,
    ];

    /**
     * A hook of the table that is a system one when this class adds it: its
     * callback is plumbing of the library, and no entry.
     *
     * @var array<string, string> class => hook
     */
    public const array SYSTEM_IN = [LateClearings::class => 'shutdown'];

    /** The classes that enter the kernel with a `Request` (WP-008, rules 16 to 23). */
    public const array ENTRY_CLASSES = [AdminRouteRegistrar::class, WpRestKernel::class, PublicRouteRegistrar::class];

    /**
     * The registration seams: the hook (an argument index, or the fixed name
     * of what the seam registers) and the callback argument (index and
     * name, with the array key for an argument that is an array of options).
     *
     * @var array<string, array{0: int|string, 1: int, 2: string, 3?: string}>
     */
    public const array SINKS = [
        HookSupport::class . '::addAction' => [0, 1, 'callback'],
        HookSupport::class . '::addFilter' => [0, 1, 'callback'],
        ShortcodeSupport::class . '::add' => ['shortcode', 1, 'callback'],
        ShortcodeSupport::class . '::restore' => ['shortcode', 1, 'callback'],
        AdminSupport::class . '::addMenuPage' => ['admin menu page', 4, 'render'],
        AdminSupport::class . '::addSubmenuPage' => ['admin menu page', 5, 'render'],
        SettingsSupport::class . '::addSection' => ['settings section', 2, 'callback'],
        SettingsSupport::class . '::addField' => ['settings field', 2, 'callback'],
        SettingsSupport::class . '::registerSetting' => ['settings sanitize', 2, 'args', 'sanitize_callback'],
        PrivacySupport::class . '::registerExporters' => ['wp_privacy_personal_data_exporters', 0, 'callback'],
        PrivacySupport::class . '::registerErasers' => ['wp_privacy_personal_data_erasers', 0, 'callback'],
        LifecycleSupport::class . '::registerActivation' => ['activation', 1, 'callback'],
        LifecycleSupport::class . '::registerDeactivation' => ['deactivation', 1, 'callback'],
        PostTypeSupport::class . '::registerPostType' => ['post type meta box', 1, 'args', 'register_meta_box_cb'],
        PostTypeSupport::class . '::registerTaxonomy' => ['taxonomy meta box', 2, 'args', 'meta_box_cb'],
    ];

    /**
     * The methods that register a callback their caller gives, and who
     * answers for it: a plugin's hook, shortcode, cron task or host event
     * listener is the plugin's callback, which calls the gate itself
     * (README, "Callbacks outside the kernel"); the snapshot puts back a
     * shortcode a module replaced.
     *
     * @var list<string>
     */
    public const array FORWARDERS = [
        WpKernel::class . '::on',
        WpKernel::class . '::shortcode',
        DefinitionRegistrar::class . '::registerShortcode',
        CronRegistrar::class . '::register',
        WpHostEventBridge::class . '::listen',
        WpHookSnapshot::class . '::revert',
        // A Settings field's render, staged by SettingsPageRegistrar.
        SettingsRegistrar::class . '::register',
        // A post type's or taxonomy's meta box callback, from the arguments
        // of the plugin's definition.
        DefinitionRegistrar::class . '::register',
    ];

    /** The raw WordPress registration functions and the one file each may be called in. */
    public const array RAW = [
        'add_action' => 'Support/HookSupport.php',
        'add_filter' => 'Support/HookSupport.php',
        'add_shortcode' => 'Support/ShortcodeSupport.php',
        'add_menu_page' => 'Support/AdminSupport.php',
        'add_submenu_page' => 'Support/AdminSupport.php',
        'register_setting' => 'Support/SettingsSupport.php',
        'add_settings_section' => 'Support/SettingsSupport.php',
        'add_settings_field' => 'Support/SettingsSupport.php',
        'register_activation_hook' => 'Support/LifecycleSupport.php',
        'register_deactivation_hook' => 'Support/LifecycleSupport.php',
        'register_rest_route' => 'Http/WpRestKernel.php',
        'register_post_type' => 'Support/PostTypeSupport.php',
        'register_taxonomy' => 'Support/PostTypeSupport.php',
    ];

    /**
     * WordPress functions that register a user callback the library has no
     * gated seam for: none may be called (WP-008, rule 24).
     */
    public const array REFUSED = [
        'register_block_type', 'register_block_type_from_metadata', 'register_rest_field', 'register_meta',
        'register_post_meta', 'register_term_meta', 'register_uninstall_hook', 'add_meta_box', 'wp_add_dashboard_widget',
        'add_options_page', 'add_management_page', 'add_theme_page', 'add_plugins_page', 'add_users_page',
        'add_dashboard_page', 'add_posts_page', 'add_media_page', 'add_links_page', 'add_pages_page', 'add_comments_page',
        'register_widget', 'wp_register_sidebar_widget', 'wp_register_widget_control',
        'wp_register_ability', 'register_block_bindings_source', 'add_feed',
    ];

    /** Functions that read the current user. */
    public const array USER_READS = ['wp_get_current_user', 'get_current_user_id', 'is_user_logged_in', 'current_user_can', 'current_user_can_for_site', 'current_user_can_for_blog', 'is_super_admin'];

    /** Functions and superglobals that read the request. */
    public const array REQUEST_FUNCTIONS = ['getallheaders', 'apache_request_headers', 'filter_input', 'filter_input_array', 'wp_get_session_token', 'wp_get_referer', 'wp_get_raw_referer'];

    public const array SUPERGLOBALS = ['_GET', '_POST', '_REQUEST', '_COOKIE', '_FILES', '_SERVER', '_ENV'];

    /** @var array<string, Class_> */
    private array $classes = [];

    /** @var array<string, list<string>> the interfaces and parent class each class and interface of the tree names */
    private array $supertypes = [];

    /** @var array<string, string> the file of each class */
    private array $files = [];

    /** @var list<array{file: string, line: int, owner: string, hook: string, class: string, callback: 'forwarded'|list<Node>, site: string}> */
    private array $registrations = [];

    /** @var list<string> */
    private array $findings = [];

    private readonly NodeFinder $finder;

    /**
     * @param array<string, string> $sources PHP sources keyed by the path relative to the tree root
     */
    public function __construct(array $sources)
    {
        $this->finder = new NodeFinder();
        $parser = (new ParserFactory())->createForHostVersion();
        $trees = [];

        foreach ($sources as $file => $source) {
            $traverser = new NodeTraverser(new NameResolver(), new ParentConnectingVisitor());
            $trees[$file] = $traverser->traverse($parser->parse($source) ?? []);

            foreach ($this->finder->findInstanceOf($trees[$file], Class_::class) as $class) {
                if ($class->namespacedName instanceof Name) {
                    $this->classes[$class->namespacedName->toString()] = $class;
                    $this->files[$class->namespacedName->toString()] = $file;
                    $this->supertypes[$class->namespacedName->toString()] = array_map(static fn (Name $n): string => $n->toString(), [...$class->implements, ...($class->extends instanceof Name ? [$class->extends] : [])]);
                }
            }

            foreach ($this->finder->findInstanceOf($trees[$file], Interface_::class) as $interface) {
                if ($interface->namespacedName instanceof Name) {
                    $this->supertypes[$interface->namespacedName->toString()] = array_map(static fn (Name $n): string => $n->toString(), $interface->extends);
                }
            }
        }

        foreach ($trees as $file => $nodes) {
            $this->scan($file, $nodes);
        }
    }

    /**
     * The tree of `src/`.
     */
    public static function source(): self
    {
        $root = \dirname(__DIR__, 2) . '/src/';
        $sources = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $sources[substr($file->getPathname(), \strlen($root))] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($sources);

        return new self($sources);
    }

    /**
     * The class of a hook on the table; a hook not on it is a user callback.
     */
    public static function classify(string $hook): string
    {
        foreach (self::TABLE as $pattern => $class) {
            if ($pattern === $hook || (str_ends_with($pattern, '*') && str_starts_with($hook, substr($pattern, 0, -1)))) {
                return $class;
            }
        }

        return self::USER;
    }

    /**
     * @return list<array{file: string, line: int, owner: string, hook: string, class: string, callback: 'forwarded'|list<Node>, site: string}>
     */
    public function registrations(): array
    {
        return $this->registrations;
    }

    /**
     * The registrations that are not where the table allows them: a raw
     * WordPress registration outside its seam, a refused registration
     * function, a forwarded callback outside {@see self::FORWARDERS}, an
     * entry hook outside an entry class.
     *
     * @return list<string>
     */
    public function misplaced(): array
    {
        $findings = $this->findings;

        foreach ($this->registrations as $registration) {
            if ($registration['callback'] === 'forwarded' && !\in_array($registration['owner'], self::FORWARDERS, true)) {
                $findings[] = $registration['site'] . ' registers a callback its caller gives on "' . $registration['hook'] . '" outside the forwarding seams';
            }

            if ($registration['class'] === self::ENTRY && !$this->isEntry($registration['owner'])) {
                $findings[] = $registration['site'] . ' adds the entry hook "' . $registration['hook'] . '" outside an entry class';
            }
        }

        return $findings;
    }

    /**
     * The user callbacks that neither call the gate nor enter the kernel.
     *
     * @return list<string>
     */
    public function ungated(): array
    {
        $findings = [];

        foreach ($this->registrations as $registration) {
            if ($registration['class'] !== self::USER || $registration['callback'] === 'forwarded' || $this->isEntry($registration['owner'])) {
                continue;
            }

            if (!$this->callsTheGate($registration['callback'], $registration['owner'])) {
                $findings[] = $registration['site'] . ' registers a user callback on "' . $registration['hook'] . '" that does not call ' . WpCallbackGate::class;
            }
        }

        return $findings;
    }

    /**
     * The reads of every callback of the given classes, as
     * `site hook: read @ file:line`.
     *
     * @param list<string> $classes
     * @param list<string> $kinds   'request' and/or 'user'
     *
     * @return list<string>
     */
    public function reads(array $classes, array $kinds): array
    {
        $findings = [];

        foreach ($this->registrations as $registration) {
            if (!\in_array($registration['class'], $classes, true) || $registration['callback'] === 'forwarded') {
                continue;
            }

            foreach ($this->readsOf($registration['callback'], $registration['owner']) as [$kind, $what, $where]) {
                if (\in_array($kind, $kinds, true)) {
                    $findings[] = $registration['site'] . ' "' . $registration['hook'] . '": ' . $what . ' @ ' . $where;
                }
            }
        }

        return array_values(array_unique($findings));
    }

    /**
     * Each `wp_get_session_token()` call a callback of the given classes
     * reaches, with the call it is an argument of.
     *
     * @param list<string> $classes
     *
     * @return list<array{hook: string, owner: string, where: string, argumentOf: null|string}>
     */
    public function sessionTokenReads(array $classes): array
    {
        $reads = [];

        foreach ($this->registrations as $registration) {
            if (!\in_array($registration['class'], $classes, true) || $registration['callback'] === 'forwarded') {
                continue;
            }

            foreach ($this->reach($registration['callback'], $registration['owner']) as [$node, $owner]) {
                foreach ($this->finder->find([$node], static fn (Node $n): bool => $n instanceof FuncCall && $n->name instanceof Name && strtolower($n->name->toString()) === 'wp_get_session_token') as $call) {
                    $parent = $call->getAttribute('parent');
                    $outer = $parent instanceof Arg ? $parent->getAttribute('parent') : null;
                    $reads[] = [
                        'hook' => $registration['hook'],
                        'owner' => $owner,
                        'where' => ($this->files[$this->classOf($owner)] ?? '?') . ':' . $call->getStartLine(),
                        'argumentOf' => $outer instanceof MethodCall && $outer->name instanceof Identifier ? $outer->name->toString() : null,
                    ];
                }
            }
        }

        return array_values(array_unique($reads, SORT_REGULAR));
    }

    // ------------------------------------------------------------------
    // Scan
    // ------------------------------------------------------------------

    /**
     * @param list<Node> $nodes
     */
    private function scan(string $file, array $nodes): void
    {
        foreach ($this->finder->find($nodes, static fn (Node $n): bool => $n instanceof StaticCall || $n instanceof FuncCall) as $call) {
            $owner = $this->ownerOf($call);

            if ($call instanceof FuncCall) {
                $this->raw($file, $call, $owner);

                continue;
            }

            if (!$call instanceof StaticCall || !$call->name instanceof Identifier || !$call->class instanceof Name) {
                continue;
            }

            $sink = $this->resolveClass($call->class, $owner) . '::' . $call->name->toString();

            if (!isset(self::SINKS[$sink]) || isset(self::SINKS[$owner])) {
                // Not a seam, or the seam's own wrapper forwarding its parameter.
                continue;
            }

            [$hookSpec, $index, $name] = self::SINKS[$sink];
            $key = self::SINKS[$sink][3] ?? null;
            $site = $file . ':' . $call->getStartLine();
            $hooks = \is_int($hookSpec) ? $this->hooks($this->argument($call, $hookSpec, 'hook'), $owner) : [$hookSpec];
            $callbackExpr = $this->argument($call, $index, $name);

            if ($key !== null && $callbackExpr instanceof Array_) {
                // Literal options: the callback is the key's value, or none.
                $callbackExpr = $this->item($callbackExpr, $key);

                if (!$callbackExpr instanceof Expr) {
                    continue;
                }

                $callback = $this->resolveCallback($callbackExpr, $owner, $call);
            } elseif ($key !== null) {
                // Options the caller builds: whatever callback they hold is the caller's.
                $callback = 'forwarded';
            } else {
                $callback = $callbackExpr instanceof Expr ? $this->resolveCallback($callbackExpr, $owner, $call) : 'forwarded';
            }

            foreach ($hooks as $hook) {
                $class = $hook === '?' && \is_int($hookSpec) && $this->isOwnHook($this->argument($call, $hookSpec, 'hook'), $owner) || (self::SYSTEM_IN[$this->classOf($owner)] ?? null) === $hook ? self::SYSTEM : self::classify($hook);

                $this->registrations[] = ['file' => $file, 'line' => $call->getStartLine(), 'owner' => $owner, 'hook' => $hook, 'class' => $class, 'callback' => $callback, 'site' => $site . ' (' . $owner . ')'];
            }
        }
    }

    private function raw(string $file, FuncCall $call, string $owner): void
    {
        $function = $this->functionName($call);

        if ($function === null) {
            return;
        }

        if (\in_array($function, ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array'], true)) {
            $target = $call->getArgs()[0]->value ?? null;
            $function = $target instanceof String_ ? strtolower(ltrim($target->value, '\\')) : null;

            if ($function === null) {
                return;
            }
        }

        if (\in_array($function, self::REFUSED, true)) {
            $this->findings[] = $file . ':' . $call->getStartLine() . ' (' . $owner . ') calls ' . $function . '(), a user callback the library has no gated seam for';
        } elseif (isset(self::RAW[$function]) && self::RAW[$function] !== $file) {
            $this->findings[] = $file . ':' . $call->getStartLine() . ' (' . $owner . ') calls ' . $function . '() outside ' . self::RAW[$function];
        }
    }

    /**
     * The function a call names: a name, a string, or a variable last
     * assigned a string.
     */
    private function functionName(FuncCall $call): ?string
    {
        $name = $call->name;

        if ($name instanceof Variable && \is_string($name->name)) {
            $name = $this->assignment($name->name, $call);
        }

        return match (true) {
            $name instanceof Name => strtolower($name->toString()),
            $name instanceof String_ => strtolower(ltrim($name->value, '\\')),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /**
     * The names a hook expression can take; `*` stands for a dynamic tail
     * and `?` for a name that cannot be read.
     *
     * @return list<string>
     */
    private function hooks(?Expr $expr, string $owner, int $depth = 0): array
    {
        if (!$expr instanceof Expr || $depth > 5) {
            return ['?'];
        }

        if ($expr instanceof String_) {
            return [$expr->value];
        }

        if ($expr instanceof Ternary && $expr->if instanceof Expr) {
            return [...$this->hooks($expr->if, $owner, $depth + 1), ...$this->hooks($expr->else, $owner, $depth + 1)];
        }

        if ($expr instanceof Concat) {
            $names = [];

            foreach ($this->hooks($expr->left, $owner, $depth + 1) as $left) {
                // A name built on the component, `<component>_messenger_envelope`:
                // the unknown head becomes a leading `*` when the tail is known.
                if ($left === '?') {
                    $names = [];

                    foreach ($this->hooks($expr->right, $owner, $depth + 1) as $right) {
                        if ($right === '?' || str_starts_with($right, '*')) {
                            return ['?'];
                        }

                        $names[] = '*' . $right;
                    }

                    return $names;
                }

                foreach ($this->hooks($expr->right, $owner, $depth + 1) as $right) {
                    $names[] = str_ends_with($left, '*') ? $left : ($right === '?' ? $left . '*' : $left . $right);
                }
            }

            return $names;
        }

        if ($expr instanceof ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Identifier) {
            $class = $this->classes[$this->resolveClass($expr->class, $owner)] ?? null;

            foreach ($class?->getConstants() ?? [] as $constants) {
                foreach ($constants->consts as $constant) {
                    if ($constant->name->toString() === $expr->name->toString()) {
                        return $this->hooks($constant->value, $this->resolveClass($expr->class, $owner) . '::', $depth + 1);
                    }
                }
            }

            return ['?'];
        }

        if ($expr instanceof MethodCall || $expr instanceof StaticCall) {
            $method = $this->method($expr, $owner);
            $returns = $method instanceof ClassMethod ? $this->finder->findInstanceOf($method->stmts ?? [], Return_::class) : [];

            if (\count($returns) === 1 && $returns[0]->expr instanceof Expr) {
                return $this->hooks($returns[0]->expr, $this->ownerOfMethod($method), $depth + 1);
            }
        }

        return ['?'];
    }

    /**
     * Whether the hook expression is one the same class fires itself
     * (`HookSupport::doAction()` or `applyFilters()` with the same
     * expression): the callback runs when the library calls it.
     */
    private function isOwnHook(?Expr $expr, string $owner): bool
    {
        $class = $this->classes[$this->classOf($owner)] ?? null;

        if (!$expr instanceof Expr || !$class instanceof Class_) {
            return false;
        }

        $printer = new Standard();
        $printed = $printer->prettyPrintExpr($expr);

        foreach ($this->finder->findInstanceOf($class->stmts, StaticCall::class) as $call) {
            if ($call->class instanceof Name && $call->name instanceof Identifier
                && $this->resolveClass($call->class, $owner) === HookSupport::class
                && \in_array($call->name->toString(), ['doAction', 'applyFilters'], true)
                && ($first = $call->getArgs()[0] ?? null) instanceof Arg
                && $printer->prettyPrintExpr($first->value) === $printed) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Callbacks
    // ------------------------------------------------------------------

    /**
     * The body nodes of a callback expression, or 'forwarded' when it comes
     * from the caller.
     *
     * @return 'forwarded'|list<Node>
     */
    private function resolveCallback(Expr $expr, string $owner, Node $at): array|string
    {
        if ($expr instanceof Closure || $expr instanceof ArrowFunction) {
            return [$expr];
        }

        if ($expr instanceof MethodCall || $expr instanceof StaticCall || $expr instanceof NullsafeMethodCall) {
            // A first-class callable, or a method of the tree that builds the callback.
            $method = $this->method($expr, $owner);

            return $method instanceof ClassMethod ? [$method] : 'forwarded';
        }

        if ($expr instanceof Array_ && \count($expr->items) === 2) {
            $target = $expr->items[0]?->value;
            $name = $expr->items[1]?->value;

            if ($name instanceof String_ && $target instanceof Variable && $target->name === 'this') {
                $method = $this->methodOf($this->classOf($owner), $name->value);

                return $method instanceof ClassMethod ? [$method] : 'forwarded';
            }
        }

        if ($expr instanceof Variable && \is_string($expr->name)) {
            $assigned = $this->assignment($expr->name, $at);

            return $assigned instanceof Expr ? $this->resolveCallback($assigned, $owner, $assigned) : 'forwarded';
        }

        return 'forwarded';
    }

    /**
     * @param list<Node> $body
     */
    private function callsTheGate(array $body, string $owner): bool
    {
        foreach ($body as $node) {
            $nodeOwner = $node instanceof ClassMethod ? $this->ownerOfMethod($node) : $owner;

            foreach ($this->finder->find([$node], static fn (Node $n): bool => $n instanceof MethodCall && $n->name instanceof Identifier && \in_array($n->name->toString(), ['enforce', 'decide', 'isGranted'], true)) as $call) {
                // enforce() ends a refused request itself; the answer of
                // isGranted() and decide() gates nothing when it is dropped.
                $dropped = $call->getAttribute('parent') instanceof Expression && $call instanceof MethodCall && $call->name instanceof Identifier && $call->name->toString() !== 'enforce';

                if ($call instanceof MethodCall && !$dropped && $this->typeOf($call->var, $nodeOwner, $call) === WpCallbackGate::class) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Every node a callback reaches in the tree, with the method it belongs to.
     *
     * @param list<Node> $body
     *
     * @return list<array{0: Node, 1: string}>
     */
    private function reach(array $body, string $owner): array
    {
        $queue = [];

        foreach ($body as $node) {
            $queue[] = [$node, $node instanceof ClassMethod ? $this->ownerOfMethod($node) : $owner];
        }

        $seen = [];
        $reached = [];

        while ($queue !== []) {
            [$node, $nodeOwner] = array_shift($queue);
            $id = spl_object_id($node);

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $reached[] = [$node, $nodeOwner];

            foreach ($this->finder->find([$node], static fn (Node $n): bool => $n instanceof MethodCall || $n instanceof NullsafeMethodCall || $n instanceof StaticCall) as $call) {
                \assert($call instanceof MethodCall || $call instanceof NullsafeMethodCall || $call instanceof StaticCall);
                foreach ($this->methods($call, $nodeOwner) as $method) {
                    $queue[] = [$method, $this->ownerOfMethod($method)];
                }
            }
        }

        return $reached;
    }

    /**
     * @param list<Node> $body
     *
     * @return list<array{0: 'request'|'user', 1: string, 2: string}>
     */
    private function readsOf(array $body, string $owner): array
    {
        $reads = [];

        foreach ($this->reach($body, $owner) as [$node, $nodeOwner]) {
            $where = ($this->files[$this->classOf($nodeOwner)] ?? '?') . ':';

            foreach ($this->finder->find([$node], static fn (Node $n): bool => true) as $n) {
                if ($n instanceof Variable && \is_string($n->name) && \in_array($n->name, self::SUPERGLOBALS, true)) {
                    $reads[] = ['request', '$' . $n->name, $where . $n->getStartLine()];
                } elseif ($n instanceof ArrayDimFetch && $n->var instanceof Variable && $n->var->name === 'GLOBALS' && $n->dim instanceof String_ && \in_array($n->dim->value, self::SUPERGLOBALS, true)) {
                    $reads[] = ['request', '$GLOBALS[' . $n->dim->value . ']', $where . $n->getStartLine()];
                } elseif ($n instanceof String_ && str_contains(strtolower($n->value), 'php://input')) {
                    $reads[] = ['request', 'php://input', $where . $n->getStartLine()];
                } elseif ($n instanceof FuncCall && $n->name instanceof Name) {
                    $function = strtolower($n->name->toString());

                    if (\in_array($function, self::REQUEST_FUNCTIONS, true)) {
                        $reads[] = ['request', $function . '()', $where . $n->getStartLine()];
                    }

                    if (\in_array($function, self::USER_READS, true)) {
                        $reads[] = ['user', $function . '()', $where . $n->getStartLine()];
                    }
                } elseif (($n instanceof MethodCall || $n instanceof StaticCall) && $n->name instanceof Identifier && \in_array($n->name->toString(), ['createFromGlobals', 'fromGlobals', 'getMainRequest', 'getCurrentRequest'], true)) {
                    $reads[] = ['request', $n->name->toString() . '()', $where . $n->getStartLine()];
                }
            }
        }

        return $reads;
    }

    // ------------------------------------------------------------------
    // Types and methods
    // ------------------------------------------------------------------

    private function method(MethodCall|NullsafeMethodCall|StaticCall $call, string $owner): ?ClassMethod
    {
        if (!$call->name instanceof Identifier) {
            return null;
        }

        $class = $call instanceof StaticCall
            ? ($call->class instanceof Name ? $this->resolveClass($call->class, $owner) : null)
            : $this->typeOf($call->var, $owner, $call);

        return $class === null ? null : $this->methodOf($class, $call->name->toString());
    }

    /**
     * The methods a call can run: the method of the class it names and, for
     * an interface or a parent class, the method of every class of the tree
     * below it.
     *
     * @return list<ClassMethod>
     */
    private function methods(MethodCall|NullsafeMethodCall|StaticCall $call, string $owner): array
    {
        if (!$call->name instanceof Identifier) {
            return [];
        }

        $type = $call instanceof StaticCall
            ? ($call->class instanceof Name ? $this->resolveClass($call->class, $owner) : null)
            : $this->typeOf($call->var, $owner, $call);

        if ($type === null) {
            return [];
        }

        $methods = [];

        foreach ([$type, ...$this->subtypes($type)] as $class) {
            $method = $this->methodOf($class, $call->name->toString());

            if ($method instanceof ClassMethod) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    /**
     * Every class and interface of the tree that implements or extends a
     * type, directly or not.
     *
     * @return list<string>
     */
    private function subtypes(string $type): array
    {
        $found = [];
        $queue = [$type];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($this->supertypes as $class => $supertypes) {
                if (!isset($found[$class]) && \in_array($current, $supertypes, true)) {
                    $found[$class] = true;
                    $queue[] = $class;
                }
            }
        }

        return array_keys($found);
    }

    private function methodOf(string $class, string $name): ?ClassMethod
    {
        $node = $this->classes[$class] ?? null;
        $method = $node?->getMethod($name) ?? $node?->getMethod(strtolower($name));

        return $method instanceof ClassMethod ? $method : null;
    }

    /**
     * The class an expression holds, when the tree declares it.
     */
    private function typeOf(Expr $expr, string $owner, Node $at, int $depth = 0): ?string
    {
        if ($depth > 5) {
            return null;
        }

        $class = $this->classOf($owner);

        if ($expr instanceof Variable && $expr->name === 'this') {
            return $class;
        }

        if ($expr instanceof PropertyFetch && $expr->var instanceof Variable && $expr->var->name === 'this' && $expr->name instanceof Identifier) {
            return $this->propertyType($class, $expr->name->toString());
        }

        if ($expr instanceof New_ && $expr->class instanceof Name) {
            return $this->resolveClass($expr->class, $owner);
        }

        if ($expr instanceof MethodCall || $expr instanceof StaticCall) {
            $method = $this->method($expr, $owner);

            return $method instanceof ClassMethod ? $this->typeName($method->returnType, $this->ownerOfMethod($method)) : null;
        }

        if ($expr instanceof Variable && \is_string($expr->name)) {
            $assigned = $this->assignment($expr->name, $at);

            if ($assigned instanceof Expr) {
                return $this->typeOf($assigned, $owner, $assigned, $depth + 1);
            }

            $function = $this->enclosing($at, ClassMethod::class);

            foreach ($function instanceof ClassMethod ? $function->params : [] as $param) {
                if ($param->var instanceof Variable && $param->var->name === $expr->name) {
                    return $this->typeName($param->type, $owner);
                }
            }
        }

        return null;
    }

    private function propertyType(?string $class, string $name): ?string
    {
        $node = $class === null ? null : ($this->classes[$class] ?? null);

        if (!$node instanceof Class_) {
            return null;
        }

        $property = $node->getProperty($name);

        if ($property instanceof Property) {
            return $this->typeName($property->type, $class . '::');
        }

        foreach ($node->getMethod('__construct')?->params ?? [] as $param) {
            if ($param->flags !== 0 && $param->var instanceof Variable && $param->var->name === $name) {
                return $this->typeName($param->type, $class . '::');
            }
        }

        return null;
    }

    private function typeName(ComplexType|Identifier|Name|null $type, string $owner): ?string
    {
        if ($type instanceof NullableType) {
            $type = $type->type;
        }

        if ($type instanceof UnionType) {
            $names = array_values(array_filter($type->types, static fn (Node $t): bool => $t instanceof Name));
            $type = \count($names) === 1 ? $names[0] : null;
        }

        return $type instanceof Name ? $this->resolveClass($type, $owner) : null;
    }

    /**
     * The expression last assigned to a variable before a node, in the
     * function that encloses it or, for a closure's `use` variable, in the
     * function around the closure.
     */
    private function assignment(string $variable, Node $at): ?Expr
    {
        $function = $this->enclosing($at, FunctionLike::class);

        while ($function instanceof FunctionLike) {
            $found = null;

            foreach ($this->finder->findInstanceOf($function->getStmts() ?? [], Assign::class) as $assign) {
                if ($assign->var instanceof Variable && $assign->var->name === $variable && $assign->getStartLine() <= $at->getStartLine()) {
                    $found = $assign->expr;
                }
            }

            if ($found instanceof Expr) {
                return $found;
            }

            $uses = $function instanceof Closure ? array_map(static fn (ClosureUse $use): mixed => $use->var->name, $function->uses) : [];

            if (!$function instanceof ArrowFunction && !\in_array($variable, $uses, true)) {
                return null;
            }

            $function = $this->enclosing($function, FunctionLike::class);
        }

        return null;
    }

    /**
     * @template T of Node
     *
     * @param class-string<T> $type
     *
     * @return null|T
     */
    private function enclosing(Node $node, string $type): ?Node
    {
        $parent = $node->getAttribute('parent');

        while ($parent instanceof Node) {
            if ($parent instanceof $type) {
                return $parent;
            }

            $parent = $parent->getAttribute('parent');
        }

        return null;
    }

    /**
     * `Class::method` of the method around a node, or `Class::` outside one.
     */
    private function ownerOf(Node $node): string
    {
        $method = $this->enclosing($node, ClassMethod::class);

        if ($method instanceof ClassMethod) {
            return $this->ownerOfMethod($method);
        }

        $class = $this->enclosing($node, Class_::class);

        return ($class?->namespacedName?->toString() ?? '') . '::';
    }

    private function ownerOfMethod(ClassMethod $method): string
    {
        $class = $this->enclosing($method, Class_::class);

        return ($class?->namespacedName?->toString() ?? '') . '::' . $method->name->toString();
    }

    private function classOf(string $owner): string
    {
        return explode('::', $owner)[0];
    }

    private function resolveClass(Name $name, string $owner): string
    {
        return \in_array(strtolower($name->toString()), ['self', 'static'], true) ? $this->classOf($owner) : $name->toString();
    }

    private function isEntry(string $owner): bool
    {
        return \in_array($this->classOf($owner), self::ENTRY_CLASSES, true);
    }

    private function argument(StaticCall $call, int $index, string $name): ?Expr
    {
        foreach ($call->getArgs() as $position => $arg) {
            if ($arg->name instanceof Identifier ? $arg->name->toString() === $name : $position === $index) {
                return $arg->value;
            }
        }

        return null;
    }

    private function item(Array_ $array, string $key): ?Expr
    {
        foreach ($array->items as $item) {
            if ($item?->key instanceof String_ && $item->key->value === $key) {
                return $item->value;
            }
        }

        return null;
    }
}
