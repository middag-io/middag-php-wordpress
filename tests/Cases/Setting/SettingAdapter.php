<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Setting;

use Middag\WordPress\Config\WpConfigResolver;

/**
 * Reads with the resolver of a plugin: a variable of the environment, and then the
 * option that a screen of the administration saved.
 *
 * The library has no declaration of a setting. The type and the default are said
 * by who reads, so they are here, and nothing is refused. It reads no file, so what
 * a case has there is not given.
 */
final class SettingAdapter
{
    private const string VARIABLE = 'CASES_CASE_';

    private const string OPTION = 'proof_case_';

    /** @var list<string> */
    private array $variables = [];

    /** @var list<string> */
    private array $options = [];

    private readonly WpConfigResolver $resolver;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite)
    {
        $this->resolver = new WpConfigResolver(self::VARIABLE, self::OPTION);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function load(array $step): array
    {
        $this->clear();
        $sources = array_column($step['sources'], 1, 0);

        foreach ($sources['environment'] as $name => $value) {
            $this->variable($name, $value);
        }

        foreach ($sources['screen'] ?? [] as $name => $value) {
            $this->save($name, $value);
        }

        // Nothing says that what was loaded is good.
        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function value(array $step): array
    {
        $setting = $this->suite['settings'][$step['name']];
        // Who reads says that an empty one is an answer. A list with nothing is one.
        $blank = $setting['blank'] ?? $setting['type'] === 'list';
        $origin = $this->resolver->origin($step['name'], allowEmpty: $blank);

        return [
            'value' => $this->typed($setting['type'], $this->resolver->get($step['name'], default: $this->text($setting['default'] ?? ''), allowEmpty: $blank)),
            'origin' => $origin->source->value,
            'overridden' => array_column($origin->overridden, 'value'),
        ];
    }

    public function clear(): void
    {
        array_map(static fn (string $name): bool => putenv($name), $this->variables);
        array_map(delete_option(...), $this->options);
        [$this->variables, $this->options] = [[], []];
    }

    private function variable(string $name, string $value): void
    {
        $this->variables[] = $name = self::VARIABLE . strtoupper($name);
        putenv("{$name}={$value}");
    }

    /** As the settings page of WordPress does: the texts of a form go to `update_option()`. */
    private function save(string $name, mixed $value): void
    {
        $this->options[] = $name = self::OPTION . $name;
        update_option($name, $this->text($value));
        // Who reads is another request.
        wp_cache_flush();
    }

    private function text(mixed $value): string
    {
        return is_bool($value) ? ($value ? '1' : '0') : (is_array($value) ? implode(',', $value) : (string) $value);
    }

    private function typed(string $type, string $value): mixed
    {
        return match ($type) {
            'integer' => (int) $value,
            'boolean' => (bool) $value,
            'list' => $value === '' ? [] : explode(',', $value),
            default => $value,
        };
    }
}
