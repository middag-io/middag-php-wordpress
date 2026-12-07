<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Controller;

use Symfony\Contracts\Service\Attribute\Required;
use Psr\Container\ContainerInterface;
use Middag\Framework\Http\Contract\ContainerAwareInterface;
use LogicException;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Response\RestResponse;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Support\SanitizeSupport;
use Symfony\Component\HttpFoundation\Request;
use Throwable;
use WP_REST_Response;

/**
 * Base for WordPress REST controllers: readers of the request payload through
 * the sanitize seam, and required-field validation.
 *
 * It holds no access code: no permission callback, no authenticator and no
 * route helper. A route is declared by {@see RestControllerInterface::routes()}
 * or `#[Route]`, its access by `#[Auth]`, and {@see WpRestKernel} decides it
 * with the framework gate (WP-008, rules 16 to 19). An action reads the
 * request the factory built (`Request`), never `WP_REST_Request::get_param()`:
 * route captures are its named arguments, the query is `$request->query` and
 * the body is the payload these readers use.
 *
 * It implements the container role of the framework and no other
 * (FW-014, WP-001 rule 5): the REST stack hands it the request, and the
 * gate decides access, so it has no request role and no permission member.
 * It shares no parent with the page base {@see AbstractWpController}.
 *
 * @api
 */
abstract class AbstractWpRestController implements ContainerAwareInterface
{
    private ?ContainerInterface $container = null;

    /**
     * Store the container and return the previous one, as the framework's
     * `AbstractController::setContainer()` does.
     */
    #[Required]
    public function setContainer(ContainerInterface $container): ?ContainerInterface
    {
        $previous = $this->container;
        $this->container = $container;

        return $previous;
    }

    /**
     * The container set through {@see self::setContainer()}.
     *
     * @throws LogicException when no container was set
     */
    final protected function container(): ContainerInterface
    {
        return $this->container ?? throw new LogicException(\sprintf('"%s" has no container set; call setContainer() or let the container autowire it.', static::class));
    }

    /**
     * The decoded payload of the request (a JSON or form body), or an empty
     * array when the body is not a payload.
     *
     * @return array<string, mixed>
     */
    protected function getBody(Request $request): array
    {
        try {
            return $request->getPayload()->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * A single-line scalar of the payload, sanitized through the Sanitize seam
     * (strips tags and control whitespace).
     */
    protected function sanitizedText(Request $request, string $key, string $default = ''): string
    {
        $value = $this->getBody($request)[$key] ?? null;

        return \is_string($value) ? SanitizeSupport::text($value) : $default;
    }

    /**
     * A key or slug of the payload, sanitized through the Sanitize seam
     * (lowercase; alphanumerics, dashes, underscores only).
     */
    protected function sanitizedKey(Request $request, string $key, string $default = ''): string
    {
        $value = $this->getBody($request)[$key] ?? null;

        return \is_string($value) ? SanitizeSupport::key($value) : $default;
    }

    /**
     * An email of the payload, sanitized through the Sanitize seam; the
     * default when the value is missing or not a valid email.
     */
    protected function sanitizedEmail(Request $request, string $key, string $default = ''): string
    {
        $value = $this->getBody($request)[$key] ?? null;

        if (!\is_string($value)) {
            return $default;
        }

        $email = SanitizeSupport::email($value);

        return $email === '' ? $default : $email;
    }

    /**
     * A multi-line text of the payload, sanitized through the Sanitize seam,
     * newlines kept.
     */
    protected function sanitizedTextarea(Request $request, string $key, string $default = ''): string
    {
        $value = $this->getBody($request)[$key] ?? null;

        return \is_string($value) ? SanitizeSupport::textarea($value) : $default;
    }

    /**
     * An HTML value of the payload, filtered through the Sanitize seam
     * against the WordPress post-content allowlist (`wp_kses_post`).
     */
    protected function sanitizedHtml(Request $request, string $key, string $default = ''): string
    {
        $value = $this->getBody($request)[$key] ?? null;

        return \is_string($value) ? SanitizeSupport::ksesPost($value) : $default;
    }

    /**
     * Validate that the required fields are present in the data.
     *
     * @param array<string, mixed> $data
     * @param list<string>         $fields
     */
    protected function validateRequired(array $data, array $fields): ?WP_REST_Response
    {
        $missing = [];

        foreach ($fields as $field) {
            if (!isset($data[$field]) || (\is_string($data[$field]) && trim($data[$field]) === '')) {
                $missing[$field] = sprintf('The %s field is required.', $field);
            }
        }

        return $missing === [] ? null : RestResponse::validationError($missing);
    }
}
