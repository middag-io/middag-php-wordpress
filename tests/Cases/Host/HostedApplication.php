<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use Closure;
use FilesystemIterator;
use LogicException;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Runtime\WpBootstrap;
use PHPMailer\PHPMailer\PHPMailer;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The application of a set as a plugin of WordPress: its classes are the module
 * of the plugin, its `config/services.php` is what the plugin registers, and its
 * routes are routes of the REST API.
 *
 * A class of the set that WordPress needs in another way is in `tests/Cases/<Set>/App`,
 * with the same name, and takes the place of the other. `config.php` there takes the
 * place of `config/services.php`.
 */
final class HostedApplication implements RunningApplication
{
    private const string FACADE = AbstractFacade::class;

    /** In a request of a real site (`web.php`): the hooks of WordPress are the ones of that request. */
    public static bool $inSite = false;

    /** @var array<string, object> what the container takes from the test */
    private static array $given = [];

    /** @var list<class-string> */
    private readonly array $classes;

    private readonly Plugin $plugin;

    /**
     * @param array<string, mixed>     $options the ones of `StandaloneApp::create()` that a plugin has
     * @param class-string<CaseKernel> $kernel  another one, for a second plugin in the same request
     */
    public function __construct(string $folder, array $options, Plugin $more = new Plugin(''), private readonly string $kernel = CaseKernel::class)
    {
        self::$given = array_filter(['logger' => $options['logger'] ?? null, 'policy' => $options['failurePolicy'] ?? null]);
        $namespace = self::namespaceOf("{$folder}/src");
        self::putTheOnesOfWordPress($namespace, "{$folder}/src");
        $this->classes = self::classes($namespace, "{$folder}/src");
        $transports = array_map(
            static fn (TransportOptions $transport): TransportOptions => new TransportOptions(
                str_contains($transport->dsn, 'failed') ? 'wp-failure://default?table=proof_messenger_failures' : 'wp-action-scheduler://default',
                $transport->options,
                $transport->serializer,
                $transport->retryStrategy,
            ),
            $options['transports'] ?? [],
        );
        $commands = $this->with(AsCommand::class);
        $controllers = $this->controllers();
        $this->plugin = new Plugin(
            $folder,
            code: ["{$namespace}\\" => "{$folder}/src"] + $more->code,
            entries: [...$commands, ...$more->entries],
            services: function (ContainerBuilder $builder) use ($folder, $options, $controllers, $more): void {
                if (isset(self::$given['logger'])) {
                    $builder->register(WpBootstrap::INNER_LOGGER_ID, LoggerInterface::class)->setFactory([self::class, 'given'])->setArguments(['logger']);
                }

                if (isset(self::$given['policy'])) {
                    $builder->register(BootFailurePolicyInterface::class, BootFailurePolicyInterface::class)->setFactory([self::class, 'given'])->setArguments(['policy']);
                }

                foreach ($controllers as $controller) {
                    $builder->getDefinition($controller)->addTag(WpBootstrap::REST_CONTROLLER_TAG);
                }

                if (is_file("{$folder}/config/services.php")) {
                    (new PhpFileLoader($builder, new FileLocator("{$folder}/config"), $options['environment'] ?? 'test'))->load('services.php');
                }

                if ($more->services instanceof Closure) {
                    ($more->services)($builder);
                }
            },
            wire: function (CaseKernel $kernel) use ($controllers, $more, $options): void {
                if ($controllers !== []) {
                    $kernel->hook('rest_api_init', static function () use ($controllers, $kernel): void {
                        $registrar = $kernel::get(RestRouteAttributeRegistrar::class);
                        array_map($registrar->addController(...), $controllers);
                        $registrar->register();
                    });
                }
                if (isset($options['mailerDsn'])) {
                    self::mailBy($options['mailerDsn'], $kernel);
                }
                if ($more->wire instanceof Closure) {
                    ($more->wire)($kernel);
                }
            },
            tables: $more->tables,
            capabilities: $more->capabilities,
            messenger: new MessengerOptions(transports: $transports, failureTransport: $options['failureTransport'] ?? null, routing: $options['routing'] ?? []),
            options: $more->options + ($transports === [] ? [] : ['schemaVersion' => 1, 'failureTable' => true]),
            name: $more->name,
        );
        file_put_contents("{$folder}/{$more->name}.php", "<?php\n/*\nPlugin Name: Proof\nVersion: " . ($options['version'] ?? ($options['inertia'] ?? null)?->version ?? '1.0.0') . "\n*/\n");

        // The address of the team, which the plugin reads as one of its settings.
        update_option('proof_mail_safe_address', $options['mailSafeAddress'] ?? '');

        // What the site says: the variable that WordPress reads. `test` is not a word of it.
        $environment = $options['environment'] ?? null;
        if (defined('WP_RUN_CORE_TESTS')) {
            // The process of the tests reads it again in each case, and where nobody says it WordPress keeps the last one.
            putenv('WP_ENVIRONMENT_TYPE=production');
            wp_get_environment_type();
        }

        putenv($environment === null || $environment === 'test' ? 'WP_ENVIRONMENT_TYPE' : 'WP_ENVIRONMENT_TYPE=' . ($environment === 'prod' ? 'production' : $environment));

        try {
            // It is another process, so nothing of the one before is there.
            if (!self::$inSite) {
                Site::forget();
            }
            Site::start($this->plugin, $this->kernel);
        } catch (KernelBootException $exception) {
            // The cause is what the log of the site has, and what the case asks for.
            throw Site::cause($exception);
        }
    }

    /** What the container receives from the test. */
    public static function given(string $name): object
    {
        return self::$given[$name] ?? throw new LogicException("The test gave no {$name}.");
    }

    /** The commands of the plugin, in a console of the test: WordPress has none of its own. */
    public function console(): Application
    {
        $console = new Application();

        foreach ($this->with(AsCommand::class) as $command) {
            $service = CaseKernel::get($command);
            if ($service instanceof Command) {
                $console->addCommand($service);
            }
        }

        return $console;
    }

    public function container(): ContainerInterface
    {
        return CaseKernel::container();
    }

    /** Each request is a new one, as in a server: WordPress and the plugin start again. */
    public function handle(Request $request): Response
    {
        Site::forget();
        Site::start($this->plugin, $this->kernel);

        return RestCall::send($request, '/' . $this->plugin->name . '/v1');
    }

    public function terminate(Request $request, Response $response): void
    {
        // What WordPress does with its own buffers is not of the plugin.
        remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        do_action('shutdown');
    }

    /** The mail server that the site is configured with, by the action that the plugins of SMTP use. */
    private static function mailBy(string $dsn, CaseKernel $kernel): void
    {
        if ($dsn === 'null://null') {
            // What a plugin that turns the mail off does.
            $kernel->hook('pre_wp_mail', static fn (): bool => true);

            return;
        }

        $kernel->hook('phpmailer_init', static function (PHPMailer $mailer) use ($dsn): void {
            $mailer->isSMTP();
            $mailer->Host = (string) parse_url($dsn, PHP_URL_HOST);
            $mailer->Port = (int) parse_url($dsn, PHP_URL_PORT);
            $mailer->SMTPAutoTLS = false;
            $mailer->Timeout = 1;
            $mailer->getSMTPInstance()->Timelimit = 1;
        });
    }

    /**
     * @param class-string $attribute
     *
     * @return list<class-string>
     */
    private function with(string $attribute): array
    {
        return array_values(array_filter($this->classes, static fn (string $class): bool => (new ReflectionClass($class))->getAttributes($attribute) !== []));
    }

    /** @return list<class-string> */
    private function controllers(): array
    {
        return array_values(array_filter($this->classes, static function (string $class): bool {
            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                if ($method->getAttributes(Route::class) !== []) {
                    return true;
                }
            }

            return false;
        }));
    }

    private static function namespaceOf(string $source): string
    {
        foreach (self::files($source) as $path) {
            if (preg_match('/^namespace ([^;]+);/m', (string) file_get_contents($path), $match) === 1) {
                $below = trim(str_replace('/', '\\', substr(dirname($path), strlen($source))), '\\');

                return $below === '' ? $match[1] : substr($match[1], 0, -strlen($below) - 1);
            }
        }

        throw new LogicException("There is no class in {$source}.");
    }

    private static function putTheOnesOfWordPress(string $namespace, string $source): void
    {
        // Middag\Framework\Tests\Cases\<Set>\App\src
        $set = explode('\\', $namespace)[4] ?? '';
        $own = dirname(__DIR__) . "/{$set}/App";

        foreach (is_dir($own) ? self::files($own) : [] as $path) {
            copy($path, dirname($source) . substr($path, strlen($own)));
        }

        // A plugin has one base for its facades, so that two plugins do not mix.
        foreach (self::files($source) as $path) {
            $code = (string) file_get_contents($path);
            if (str_contains($code, self::FACADE)) {
                file_put_contents($path, str_replace(self::FACADE, CaseFacade::class, $code));
            }
        }
    }

    /** @return list<class-string> */
    private static function classes(string $namespace, string $source): array
    {
        $names = array_map(static fn (string $path): string => $namespace . str_replace('/', '\\', substr($path, strlen($source), -4)), self::files($source));

        return array_values(array_filter($names, class_exists(...)));
    }

    /** @return list<string> */
    private static function files(string $folder): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
