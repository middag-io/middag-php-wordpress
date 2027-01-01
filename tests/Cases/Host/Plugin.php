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
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Security\WpCapabilityMap;

/** What the plugin of a case says to the library. */
final readonly class Plugin
{
    /**
     * @param string                $folder       the folder of the plugin
     * @param array<string, string> $code         the folders of its classes, by the namespace of each one
     * @param list<class-string>    $entries      what the test reads from its container
     * @param null|Closure          $services     receives the builder
     * @param null|Closure          $wire         receives the kernel, and hooks what the plugin hooks
     * @param list<class-string>    $tables       the classes with the attributes of a table
     * @param array<string, string> $capabilities
     * @param array<string, mixed>  $options      more arguments of {@see WpPluginOptions}
     */
    public function __construct(
        public string $folder,
        public array $code = [],
        public array $entries = [],
        public ?Closure $services = null,
        public ?Closure $wire = null,
        public array $tables = [],
        public array $capabilities = [],
        public MessengerOptions $messenger = new MessengerOptions(),
        public array $options = [],
        public string $name = 'proof',
    ) {}

    public function options(): WpPluginOptions
    {
        $file = "{$this->folder}/{$this->name}.php";

        if (!is_file($file)) {
            file_put_contents($file, "<?php\n/*\nPlugin Name: Proof\nVersion: 1.0.0\n*/\n");
        }

        return new WpPluginOptions(...$this->options + [
            'pluginFile' => $file,
            'componentName' => $this->name,
            'tablePrefix' => str_replace('-', '_', $this->name) . '_',
            'capabilities' => new WpCapabilityMap($this->capabilities, array_values($this->capabilities)),
            'vendorDirectory' => dirname(__DIR__, 3) . '/vendor',
        ]);
    }
}
