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
use Middag\WordPress\Support\OptionSupport;

/**
 * WordPress adapter for config resolution.
 *
 * Resolution hierarchy: env var → wp_options → default. The key prefixes are
 * configurable (defaults: `MIDDAGLIB_` for env vars, `middaglib_` for options)
 * — a neutral marker meaning "came from this library, no plugin prefix was
 * configured," carrying no brand of any consumer, including MIDDAG itself.
 * A real plugin wires its own prefixes explicitly in its composition root
 * (for example `ACME_`/`acme_`); every consumer plugin, MIDDAG's own plugins
 * included, passes its own pair the same way. Env vars can be set via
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
    public function __construct(
        private string $envPrefix = 'MIDDAGLIB_',
        private string $optionPrefix = 'middaglib_',
    ) {}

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
            $variable = $this->envPrefix . strtoupper($fullKey);
            $value = getenv($variable);

            if ($value !== false) {
                yield [ConfigSource::Environment, $variable, $value];
            }

            $option = $this->optionPrefix . strtolower($fullKey);
            $value = OptionSupport::get($option);

            if (\is_string($value)) {
                yield [ConfigSource::Screen, $option, $value];
            }
        }
    }
}
