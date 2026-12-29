<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Language;

use DateTimeZone;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Shared\Date\IsoDateParser;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Language\App\src\ChosenZone;
use Middag\Framework\Tests\Cases\Language\App\src\LabelForm;
use Middag\Framework\Tests\Cases\Language\App\src\Services;
use Middag\Framework\Tests\Cases\Language\Told;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\Framework\Translation\Console\CompareTranslationsCommand;
use Middag\Ui\Shared\Enum\RenderTarget;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Writes the texts of the cases in the `languages/` of a plugin, and asks the
 * library for them. The key of a text is the one of the reference language.
 *
 * Two ways in: the translator that a service of the application receives, and the
 * label of a field, which the library translates when it draws the form.
 */
final class LanguageAdapter
{
    public const string SERVICE = 'service';

    public const string LABEL = 'label';

    private Told $told;

    private ?Services $services = null;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $path, private readonly TemporaryProject $project)
    {
        $this->told = new Told();
        mkdir($project->directory . '/languages');

        foreach ($suite['texts'] as $language => $texts) {
            $this->catalogue($language, $texts);
        }
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function text(array $step): array
    {
        $this->services ??= $this->servicesOf($this->project);
        $locale = self::locale($step['language']);
        // In WordPress the text of the reference language is the key.
        [$key, $values] = $this->asWordPressAsks($step['key'], $step['values'] ?? []);

        if ($this->path === self::SERVICE) {
            $text = $this->services->translator->trans($key, $values, locale: $locale);
        } else {
            LabelForm::$key = $key;
            switch_to_locale($locale);
            $page = json_encode($this->services->renderers->get(RenderTarget::Props)->render($this->services->form), JSON_THROW_ON_ERROR);
            $text = json_decode($page, true, 512, JSON_THROW_ON_ERROR)['props']['schema'][0]['props']['label'];
        }

        $told = array_map(function (string $line): string {
            [$language, $text] = explode(' ', $line, 2);

            return ($language === 'en-US' ? 'en' : $language) . ' ' . $this->keyOf($text);
        }, $this->told->texts);

        // The names go back to how the case writes them: here a text has them as %name%.
        return ['text' => preg_replace('/%(\w+)%/', '{$1}', $text), 'told' => $told];
    }

    /**
     * The command that stops a publication.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function compare(array $step): array
    {
        $console = new CommandTester(new CompareTranslationsCommand());
        $console->execute(['folder' => $this->project->directory . '/languages', '--reference' => 'en_US', '--format' => 'json']);
        $languages = array_column(json_decode($console->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['different'], null, 'language');

        // The keys of the case are the texts of the reference language here.
        return array_map(
            fn (mixed $texts): mixed => is_array($texts) ? array_map(fn (string $text): string => $this->keyOf($text), $texts) : $texts,
            $languages[self::locale($step['language'])] ?? [],
        );
    }

    /**
     * With no host, nobody turns a zone on but the application.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function typed(array $step): array
    {
        update_option('timezone_string', $step['host'] ?? 'UTC');
        ChosenZone::$name = $step['chosen'] ?? null;
        $project = TemporaryProject::from(FrameworkCases::folder() . '/Language/App');

        try {
            $instant = (new IsoDateParser($this->servicesOf($project)->zone))->parseFormInput($step['text']);
        } finally {
            $project->remove();
            ChosenZone::$name = null;
        }

        return ['at' => $instant?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
    }

    private function servicesOf(TemporaryProject $project): Services
    {
        (new ApplicationTester($this->console($project)))->run(['command' => 'services']);

        return Services::$received;
    }

    private function console(TemporaryProject $project): Application
    {
        $console = Applications::start(
            projectDir: $project->directory,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $this->told,
            rateLimit: null,
        )->console();
        $console->setAutoExit(false);

        return $console;
    }

    /**
     * The files of a language as WordPress has them: the one that it reads, and
     * the one of the translator. A text with one form and many has the two as its key.
     *
     * @param array<string, array<string, string>|string> $texts
     */
    private function catalogue(string $language, array $texts): void
    {
        $folder = "{$this->project->directory}/languages/proof-" . self::locale($language);
        $messages = [];
        $lines = ["msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n"];

        foreach ($texts as $name => $text) {
            $source = $this->suite['texts'][$this->suite['reference']][$name] ?? $name;
            $forms = is_array($text) ? array_values(array_map(self::withNames(...), $text)) : [self::withNames($text)];
            $keys = is_array($source) ? array_values(array_map(self::withNames(...), $source)) : [self::withNames($source)];
            $messages[implode("\0", $keys)] = implode("\0", $forms);
            $lines[] = 'msgid "' . $keys[0] . "\"\n" . (isset($keys[1]) ? "msgid_plural \"{$keys[1]}\"\nmsgstr[0] \"{$forms[0]}\"\nmsgstr[1] \"{$forms[1]}\"\n" : "msgstr \"{$forms[0]}\"\n");
        }

        file_put_contents("{$folder}.l10n.php", '<?php return ' . var_export([
            'domain' => 'proof',
            'plural-forms' => 'nplurals=2; plural=(' . ($language === 'pt-BR' ? 'n > 1' : 'n != 1') . ');',
            'messages' => $messages,
        ], true) . ';');
        file_put_contents("{$folder}.po", implode("\n", $lines));
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array{string, array<string, mixed>}
     */
    private function asWordPressAsks(string $name, array $values): array
    {
        $source = $this->suite['texts'][$this->suite['reference']][$name] ?? $name;
        $named = [];

        foreach ($values as $value => $content) {
            $named["%{$value}%"] = $content;
        }

        return is_array($source)
            ? [implode('|', array_map(self::withNames(...), $source)), $named + ['%count%' => $values['n']]]
            : [self::withNames($source), $named];
    }

    private static function withNames(string $text): string
    {
        return (string) preg_replace('/\{(\w+)\}/', '%$1%', $text);
    }

    private function keyOf(string $text): string
    {
        foreach ($this->suite['texts'][$this->suite['reference']] as $name => $source) {
            if (is_string($source) && self::withNames($source) === $text) {
                return $name;
            }
        }

        return $text;
    }

    private static function locale(string $language): string
    {
        return $language === 'en' ? 'en_US' : str_replace('-', '_', $language);
    }
}
