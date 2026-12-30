<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Config;

use Middag\Framework\Kernel\ConfigOrigin;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Enum\ConfigSource;
use Middag\WordPress\Logging\LoggerWithoutContainer;
use Middag\WordPress\Support\OptionSupport;
use Middag\WordPress\Support\TransientSupport;

/**
 * WordPress adapter for config resolution.
 *
 * Resolution hierarchy: env var → wp_options → default. The kernel gives the
 * prefixes of the plugin, made of its component name ({@see forComponent()}), and
 * a plugin that wants others registers this class with its own pair. An object
 * made by hand with no prefix reads the names that every such plugin shares,
 * `MIDDAGLIB_` for env vars and `middaglib_` for options: a neutral marker with
 * no brand of any consumer, including MIDDAG itself. Env vars can be set via
 * wp-config.php putenv(), a .env file (phpdotenv), Docker ENV, or server
 * configuration (Apache/Nginx SetEnv).
 *
 * Public surface: the consumer's composition root registers it for the framework
 * `ConfigResolverInterface`, passing its own env/option prefixes.
 *
 * @api
 */
final readonly class WpConfigResolver implements ConfigResolverInterface
{
    private const string SHARED_ENV_PREFIX = 'MIDDAGLIB_';

    private const string SHARED_OPTION_PREFIX = 'middaglib_';

    /**
     * @param bool $readsSharedNames whether a name that the plugin does not have under its own prefixes is read under the shared ones
     */
    public function __construct(
        private string $envPrefix = self::SHARED_ENV_PREFIX,
        private string $optionPrefix = self::SHARED_OPTION_PREFIX,
        private bool $readsSharedNames = false,
    ) {}

    /**
     * The prefixes that a component has when its plugin says none: `acme-shop`
     * reads `ACME_SHOP_*` and `acme_shop_*`. What is only under the shared names,
     * where every plugin read before 2.0.0-rc.23, still answers, and the log says so.
     */
    public static function forComponent(string $component): self
    {
        return new self(...self::argumentsOf($component));
    }

    /**
     * The arguments of {@see forComponent()}, for a definition of the container.
     *
     * @return array{string, string, true}
     *
     * @internal
     */
    public static function argumentsOf(string $component): array
    {
        $prefix = str_replace('-', '_', strtolower($component)) . '_';

        return [strtoupper($prefix), $prefix, true];
    }

    /**
     * The first source that has a value answers: the entity's own variable,
     * the entity's own option, the global variable, the global option, and
     * then `$default`. A blank value counts as no value, so a person who
     * clears a field gets the default back; with `$allowEmpty` it is a value
     * like any other.
     */
    public function get(string $key, ?string $entitySlug = null, string $default = '', bool $allowEmpty = false): string
    {
        foreach ($this->values($key, $entitySlug) as [, , $value]) {
            if ($value !== '' || $allowEmpty) {
                return $value;
            }
        }

        return $default;
    }

    public function has(string $key, ?string $entitySlug = null): bool
    {
        return $this->get($key, $entitySlug) !== '';
    }

    /**
     * The source that {@see get()} uses for this setting, and never its value.
     * A variable is `Environment`, an option is `Screen`. A blank value counts
     * as none, unless `$allowEmpty` says, as in {@see get()}, that it is an
     * answer for this setting.
     */
    public function origin(string $key, ?string $entitySlug = null, bool $allowEmpty = false): ConfigOrigin
    {
        $winner = null;
        $overridden = [];

        foreach ($this->values($key, $entitySlug) as [$source, $name, $value]) {
            if ($value === '' && !$allowEmpty) {
                continue;
            }

            if ($winner === null) {
                $winner = [$source, $name];
            } elseif ($source !== $winner[0] && !\in_array($source, $overridden, true)) {
                $overridden[] = $source;
            }
        }

        return $winner === null ? new ConfigOrigin(ConfigSource::Default) : new ConfigOrigin($winner[0], $winner[1], $overridden);
    }

    /**
     * What each source holds for the setting, in the order they answer; a
     * source that holds nothing is not in the list.
     *
     * @return iterable<array{ConfigSource, string, string}> the source, the name in it and the value
     */
    private function values(string $key, ?string $entitySlug): iterable
    {
        foreach ($entitySlug === null ? [$key] : [$key . '_' . $entitySlug, $key] as $fullKey) {
            $variable = $this->variable($this->envPrefix, $fullKey);
            $option = $this->option($this->optionPrefix, $fullKey);

            if ($variable !== null) {
                yield $variable;
            } elseif ($this->readsSharedNames && ($shared = $this->variable(self::SHARED_ENV_PREFIX, $fullKey)) !== null) {
                // A variable wins over an option under any name: who set the
                // server did not rename it yet.
                $this->tellSharedName($shared[1], $this->envPrefix . strtoupper($fullKey));

                yield $shared;
            }

            if ($option !== null) {
                // A blank one too: somebody cleared the setting, and the old
                // option does not come back.
                yield $option;
            } elseif ($this->readsSharedNames && ($shared = $this->option(self::SHARED_OPTION_PREFIX, $fullKey)) !== null) {
                $this->tellSharedName($shared[1], $this->optionPrefix . strtolower($fullKey));

                yield $shared;
            }
        }
    }

    /**
     * @return null|array{ConfigSource, string, string}
     */
    private function variable(string $prefix, string $key): ?array
    {
        $name = $prefix . strtoupper($key);
        $value = getenv($name);

        return $value === false ? null : [ConfigSource::Environment, $name, $value];
    }

    /**
     * @return null|array{ConfigSource, string, string}
     */
    private function option(string $prefix, string $key): ?array
    {
        $name = $prefix . strtolower($key);
        $value = OptionSupport::get($name);

        return \is_string($value) ? [ConfigSource::Screen, $name, $value] : null;
    }

    /**
     * Once a day for each setting, and never its value: a page may read it many times.
     */
    private function tellSharedName(string $name, string $own): void
    {
        $told = $this->optionPrefix . 'shared_' . md5($name);

        if (TransientSupport::get($told) !== false) {
            return;
        }

        TransientSupport::set($told, 1, 86_400);
        LoggerWithoutContainer::create()->warning('The setting {name} was read under a name that every plugin of this library shares. Save it as {own}, and remove the old one when no other plugin uses it.', [
            'name' => $name,
            'own' => $own,
        ]);
    }
}
