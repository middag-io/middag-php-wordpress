<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Client;

use Composer\InstalledVersions;
use Middag\Framework\Http\Client\GuardedHttpClient;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-023: the WordPress client runs on a `symfony/http-client` major whose
 * redirect loop the framework compared with GuardedHttpClient's own.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class ReviewedVendorMajorTest extends TestCase
{
    #[Test]
    public function theInstalledHttpClientMajorWasReviewed(): void
    {
        $version = (string) InstalledVersions::getVersion('symfony/http-client');
        $major = (int) explode('.', ltrim($version, 'v'))[0];

        self::assertContains($major, GuardedHttpClient::REVIEWED_MAJORS, sprintf('symfony/http-client %s is not a reviewed major of GuardedHttpClient.', $version));

        $declared = json_decode((string) file_get_contents(\dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR)['require']['symfony/http-client'] ?? '';

        foreach (explode('||', (string) $declared) as $constraint) {
            self::assertMatchesRegularExpression('/^\s*\^(\d+)\./', $constraint);
            preg_match('/\^(\d+)\./', $constraint, $match);
            self::assertContains((int) $match[1], GuardedHttpClient::REVIEWED_MAJORS, 'composer.json allows a symfony/http-client major the guarded client was not reviewed against: ' . trim($constraint));
        }
    }
}
