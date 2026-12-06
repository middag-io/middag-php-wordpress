<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Mail;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Builds an `Email` from a template file of the product (WP-012, item 11). It
 * sends nothing: the caller sets recipients, subject and From and sends it
 * through Symfony's `MailerInterface::send()`.
 *
 * The template is looked up in `<basePath>/templates/emails/<template>.php`,
 * then in `<stylesheet directory>/templates/emails/<template>.php`;
 * `plain/<template>.php` beside it gives the text body. A template renders in
 * an isolated scope that sees only `$view`. A missing or throwing template
 * throws after its output buffer is discarded: there is never an empty body.
 *
 * @api
 */
final readonly class EmailTemplateBuilder
{
    private const string NAME_PATTERN = '#^[a-z0-9_-]+(/[a-z0-9_-]+)*$#D';

    public function __construct(
        private HostComponentContextInterface $component,
    ) {}

    /**
     * @param array<string, mixed> $data the template's `$view`
     *
     * @throws MiddagInfrastructureException for a bad name, a missing template or a template that throws
     */
    public function build(string $template, array $data = []): Email
    {
        if (preg_match(self::NAME_PATTERN, $template) !== 1) {
            throw new MiddagInfrastructureException(sprintf(
                'The mail template name "%s" must match [a-z0-9_-]+(/[a-z0-9_-]+)*.',
                substr(preg_replace('/[^\x20-\x7E]/', '?', $template) ?? '', 0, 64),
            ));
        }

        foreach ($this->roots() as $root) {
            $html = $root . '/' . $template . '.php';

            if (!is_file($html)) {
                continue;
            }

            $email = (new Email())->html($this->render($html, $data));
            $plain = $root . '/plain/' . $template . '.php';

            if (is_file($plain)) {
                $email->text($this->render($plain, $data));
            }

            return $email;
        }

        throw new MiddagInfrastructureException(sprintf('The mail template "%s" of %s was not found.', $template, $this->component->componentName()));
    }

    /**
     * @return list<string>
     */
    private function roots(): array
    {
        $roots = [];
        $base = $this->component->basePath();

        if ($base !== null && $base !== '') {
            $roots[] = rtrim($base, '/\\') . '/templates/emails';
        }

        $roots[] = rtrim(get_stylesheet_directory(), '/\\') . '/templates/emails';

        return $roots;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $path, array $data): string
    {
        $level = ob_get_level();
        ob_start();

        try {
            (static function (string $__template, array $view): void {
                include $__template;
            })($path, $data);
        } catch (Throwable $throwable) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            throw new MiddagInfrastructureException(sprintf('The mail template "%s" failed: %s', basename($path), $throwable->getMessage()), 0, $throwable);
        }

        $output = (string) ob_get_clean();

        if ($output === '') {
            throw new MiddagInfrastructureException(sprintf('The mail template "%s" rendered an empty body.', basename($path)));
        }

        return $output;
    }
}
