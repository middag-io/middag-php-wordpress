<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use LogicException;
use WP_REST_Request;

/**
 * REST request double with the accessors the request factory reads. The
 * value-reading accessors the factory must never call throw.
 *
 * @internal
 */
final class ConfigurableRestRequest extends WP_REST_Request
{
    /** @var array<string, mixed> */
    public array $query = [];

    /** @var array<string, mixed> */
    public array $bodyParams = [];

    /** @var array<string, mixed> */
    public array $files = [];

    /** @var array<string, mixed> */
    public array $urlParams = [];

    /** @var array<string, list<string>> */
    public array $restHeaders = [];

    public string $rawBody = '';

    public function get_query_params(): array
    {
        return $this->query;
    }

    public function get_body_params(): array
    {
        return $this->bodyParams;
    }

    public function get_file_params(): array
    {
        return $this->files;
    }

    public function get_url_params(): array
    {
        return $this->urlParams;
    }

    public function get_headers(): array
    {
        return $this->restHeaders;
    }

    public function get_body(): string
    {
        return $this->rawBody;
    }

    public function get_param($key): mixed
    {
        throw new LogicException('get_param() must never be called.');
    }

    public function get_params(): array
    {
        throw new LogicException('get_params() must never be called.');
    }

    public function get_json_params(): ?array
    {
        throw new LogicException('get_json_params() must never be called.');
    }
}
