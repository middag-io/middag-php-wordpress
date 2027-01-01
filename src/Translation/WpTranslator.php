<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Translation;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Translation\MissingTexts;
use Middag\Framework\Translation\TranslationProbeInterface;
use NOOP_Translations;
use Stringable;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Contracts\Translation\TranslatorTrait;
use Translations;
use WP_Translation_Controller;
use WP_Translations;

/**
 * The WordPress translator (WP-012, "Translation").
 *
 * It implements the Symfony Contracts translator and the framework's probe
 * over the catalogue of the plugin's text domain:
 *
 * - the text domain defaults to the component name, the plugin slug; a null
 *   domain, `messages` and `validators` mean it; the text domain itself and the
 *   listed extra domains are read as they are; any other domain is never read;
 * - `has()` asks the catalogue (`get_translations_for_domain()`), never compares
 *   `__()` with the id; an id with a pipe is looked up as a plural entry;
 * - `trans()` formats an unknown id with `TranslatorTrait` and calls no
 *   WordPress function; a known id goes through `_n()` or `__()`, so the site's
 *   `gettext` filters apply;
 * - a locale other than `determine_locale()` runs the lookup between
 *   `switch_to_locale()` and `restore_previous_locale()`; a locale that is not
 *   installed gives the formatted id;
 * - an id that looks like a key (`order_saved`) and that the catalogue does not
 *   hold is told in the log, once for each version of the plugin and each
 *   language; a sentence is its own text, and is not;
 * - before `init` nothing touches a catalogue, and nothing is told.
 *
 * `TranslatorBagInterface` is not implemented.
 *
 * @api
 */
final readonly class WpTranslator implements TranslatorInterface, TranslationProbeInterface
{
    /** The domains that mean the plugin's own text domain. */
    private const array PLUGIN_DOMAINS = ['messages', 'validators'];

    private string $textDomain;

    /** @var list<string> */
    private array $extraDomains;

    /** The formatter of an unknown id: pipe plural by `%count%`, literal placeholders. */
    private TranslatorInterface $formatter;

    /**
     * @param HostComponentContextInterface $component    the plugin's component context
     * @param null|string                   $textDomain   the plugin's text domain; default: the component name
     * @param list<string>                  $extraDomains text domains of the plugin's own libraries
     * @param null|MissingTexts             $missing      says in the log, once, a key that no language has; the container gives it
     */
    public function __construct(
        HostComponentContextInterface $component,
        ?string $textDomain = null,
        array $extraDomains = [],
        private ?MissingTexts $missing = null,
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

        if (!$this->ready()) {
            return $this->format($id, $parameters, $locale);
        }

        if ($textDomain === null) {
            $this->missing?->nowhere($id, (string) $domain, $locale ?? $this->getLocale());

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
            // A locale that is not installed has no text, and the current one may have it.
            if ($this->missing instanceof MissingTexts && !$this->isKnown($id, $domain)) {
                $this->missing->nowhere($id, $domain ?? 'messages', $locale ?? $this->getLocale());
            }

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
        return $this->isKnown($id, $domain, $locale);
    }

    private function isKnown(string $id, ?string $domain, ?string $locale = null): bool
    {
        $textDomain = $this->textDomainOf($domain);

        if ($textDomain === null || !$this->ready()) {
            return false;
        }

        return $this->inLocale($locale, fn (): bool => $this->inCatalogue($id, $textDomain)) ?? false;
    }

    /**
     * The text domain a domain argument reads, or null when it is not one of the plugin's.
     */
    private function textDomainOf(?string $domain): ?string
    {
        if ($domain === null || \in_array($domain, self::PLUGIN_DOMAINS, true) || $domain === $this->textDomain) {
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

    /**
     * Whether the catalogue of `$textDomain` holds the id, asked through the
     * public translation API only.
     *
     * A domain loaded by the WordPress 6.5+ l10n controller answers with
     * `WP_Translations`, which has no `translate_entry()`; its controller
     * answers `false` for a string it does not hold, so an entry whose
     * translation equals its source still counts. Any other catalogue object
     * (the legacy `Translations`/`MO`, `NOOP_Translations` of an unloaded
     * domain, a loader on `override_load_textdomain`) is asked with
     * `translate()`/`translate_plural()` and holds the id when the answer
     * differs from the source.
     */
    private function inCatalogue(string $id, string $textDomain): bool
    {
        $forms = explode('|', $id, 2);

        /** @var object $translations */
        $translations = get_translations_for_domain($textDomain);

        if ($translations instanceof WP_Translations) {
            $controller = WP_Translation_Controller::get_instance();

            $translation = \count($forms) === 2
                ? $controller->translate_plural($forms, 1, '', $textDomain)
                : $controller->translate($id, '', $textDomain);

            return $translation !== false;
        }

        if (!$translations instanceof Translations && !$translations instanceof NOOP_Translations) {
            return false;
        }

        if (\count($forms) === 2) {
            [$singular, $plural] = $forms;

            return $translations->translate_plural($singular, $plural, 1) !== $singular
                || $translations->translate_plural($singular, $plural, 2) !== $plural;
        }

        return $translations->translate($id) !== $id;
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
