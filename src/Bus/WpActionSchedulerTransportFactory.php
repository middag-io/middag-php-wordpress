<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\WordPress\Exception\WordPressConfigurationException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The factory of the DSN `wp-action-scheduler://default` (WP-010, rule 1).
 * The transport name comes from `transport_name`, the key the messenger
 * configurator sets; the hook and the group derive from the component.
 *
 * @internal
 *
 * @implements TransportFactoryInterface<WpActionSchedulerTransport>
 */
final readonly class WpActionSchedulerTransportFactory implements TransportFactoryInterface
{
    public const string SCHEME = 'wp-action-scheduler://';

    private const string TRANSPORT_NAME = '/^[a-z][a-z0-9_-]{0,39}$/D';

    public function __construct(private string $component) {}

    public function supports(string $dsn, array $options): bool
    {
        return str_starts_with($dsn, self::SCHEME);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws WordPressConfigurationException for another host, any DSN or transport option, or a missing or invalid transport name
     */
    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        if ($dsn !== self::SCHEME . 'default') {
            throw new WordPressConfigurationException(sprintf('The Action Scheduler transport takes the DSN "%sdefault" with no path, query or credentials; "%s" given.', self::SCHEME, $dsn));
        }

        $name = self::transportName($options);

        return new WpActionSchedulerTransport($name, WpMessengerHooks::hookFor($this->component), $this->component, $serializer);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function transportName(array $options): string
    {
        $name = $options['transport_name'] ?? null;
        unset($options['transport_name']);

        if ($options !== []) {
            throw new WordPressConfigurationException(sprintf('A WordPress transport takes no options; got "%s".', implode('", "', array_keys($options))));
        }

        if (!\is_string($name) || preg_match(self::TRANSPORT_NAME, $name) !== 1) {
            throw new WordPressConfigurationException('A WordPress transport needs a transport name matching ^[a-z][a-z0-9_-]{0,39}$.');
        }

        return $name;
    }
}
