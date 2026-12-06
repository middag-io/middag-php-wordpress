<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Translation;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Translation\TranslationProbeInterface;
use Stringable;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Contracts\Translation\TranslatorTrait;
use Translation_Entry;

/**
 * The WordPress translator (WP-012, "Translation").
 *
 * It implements the Symfony Contracts translator and the framework's probe
 * over the catalogue of the product's text domain:
 *
 * - the text domain defaults to the component name, the plugin slug; a null
 *   domain, `messages` and `validators` mean it; the text domain itself and the
 *   listed extra domains are read as they are; any other domain is never read;
 * - `has()` asks the catalogue (`get_translations_for_domain()`), never compares
 *   `__()` with the id; an id with a pipe is looked up by its singular;
 * - `trans()` formats an unknown id with `TranslatorTrait` and calls no
 *   WordPress function; a known id goes through `_n()` or `__()`, so the site's
 *   `gettext` filters apply;
 * - a locale other than `determine_locale()` runs the lookup between
 *   `switch_to_locale()` and `restore_previous_locale()`; a locale that is not
 *   installed gives the formatted id;
 * - before `init` nothing touches a catalogue.
 *
 * `TranslatorBagInterface` is not implemented.
 *
 * @api
 */
final readonly class WpTranslator implements TranslatorInterface, TranslationProbeInterface
{
    /** The domains that mean the product's own text domain. */
    private const array PRODUCT_DOMAINS = ['messages', 'validators'];

    private string $textDomain;

    /** @var list<string> */
    private array $extraDomains;

    /** The formatter of an unknown id: pipe plural by `%count%`, literal placeholders. */
    private TranslatorInterface $formatter;

    /**
     * @param HostComponentContextInterface $component    the product's component context
     * @param null|string                   $textDomain   the product's text domain; default: the component name
     * @param list<string>                  $extraDomains text domains of the product's own libraries
     */
    public function __construct(
        HostComponentContextInterface $component,
        ?string $textDomain = null,
        array $extraDomains = [],
    ) {
        $this->textDomain = $textDomain ?? $component->componentName();
        $this->extraDomains = array_values($extraDomains);
        $this->formatter = new class implements TranslatorInterface {
            use TranslatorTrait;
        };
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $textDomain = $this->textDomainOf($domain);

        if ($textDomain === null || !$this->ready()) {
            return $this->format($id, $parameters, $locale);
        }

        $translated = $this->inLocale($locale, function () use ($id, $parameters, $textDomain): ?string {
            if (!$this->inCatalogue($id, $textDomain)) {
                return null;
            }

            $count = $parameters['%count%'] ?? null;

            if (is_numeric($count) && str_contains($id, '|')) {
                [$singular, $plural] = explode('|', $id, 2);

                return _n($singular, $plural, (int) $count, $textDomain);
            }

            return __($id, $textDomain);
        });

        if ($translated === null) {
            return $this->format($id, $parameters, $locale);
        }

        return strtr($translated, $this->replacements($parameters));
    }

    public function getLocale(): string
    {
        return determine_locale();
    }

    public function has(string $id, ?string $domain = null, ?string $locale = null): bool
    {
        $textDomain = $this->textDomainOf($domain);

        if ($textDomain === null || !$this->ready()) {
            return false;
        }

        return $this->inLocale($locale, fn (): bool => $this->inCatalogue($id, $textDomain)) ?? false;
    }

    /**
     * The text domain a domain argument reads, or null when it is not one of the product's.
     */
    private function textDomainOf(?string $domain): ?string
    {
        if ($domain === null || \in_array($domain, self::PRODUCT_DOMAINS, true) || $domain === $this->textDomain) {
            return $this->textDomain;
        }

        return \in_array($domain, $this->extraDomains, true) ? $domain : null;
    }

    /**
     * Catalogues are loaded on `init`: before it nothing is read, so the
     * early-translation notice of WordPress is never triggered.
     */
    private function ready(): bool
    {
        return did_action('init') > 0;
    }

    private function inCatalogue(string $id, string $textDomain): bool
    {
        $singular = explode('|', $id, 2)[0];

        $entry = new Translation_Entry(['singular' => $singular]);

        return get_translations_for_domain($textDomain)->translate_entry($entry) !== false;
    }

    /**
     * Run `$lookup` in `$locale`: as it is when the locale is the current one,
     * between a switch and its restore otherwise. A locale that is not
     * installed runs nothing and gives null.
     *
     * @template T
     *
     * @param callable(): T $lookup
     *
     * @return null|T
     */
    private function inLocale(?string $locale, callable $lookup): mixed
    {
        if ($locale === null || $locale === determine_locale()) {
            return $lookup();
        }

        if (!switch_to_locale($locale)) {
            return null;
        }

        try {
            return $lookup();
        } finally {
            restore_previous_locale();
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function format(string $id, array $parameters, ?string $locale): string
    {
        return $this->formatter->trans($id, $this->replacements($parameters), null, $locale ?? $this->getLocale());
    }

    /**
     * Each parameter stringified, keyed as given: `%name%` and `{{ name }}` alike.
     *
     * @param array<string, mixed> $parameters
     *
     * @return array<string, string>
     */
    private function replacements(array $parameters): array
    {
        $replacements = [];

        foreach ($parameters as $name => $value) {
            $replacements[(string) $name] = match (true) {
                \is_scalar($value), $value === null => (string) $value,
                $value instanceof Stringable => (string) $value,
                default => '',
            };
        }

        return $replacements;
    }
}
