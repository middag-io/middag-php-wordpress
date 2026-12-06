<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Mail;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\WordPress\Mail\EmailTemplateBuilder;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-012, item 11.
 *
 * @internal
 */
#[CoversClass(EmailTemplateBuilder::class)]
final class EmailTemplateBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__middag_test_wp_stylesheet_directory'] = __DIR__ . '/Fixture/theme';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__middag_test_wp_stylesheet_directory']);
    }

    #[Test]
    public function buildsEmailAndThrowsOnMissingOrBrokenTemplate(): void
    {
        $builder = new EmailTemplateBuilder(new WpComponentContext('acme', '1.0.0', __DIR__ . '/Fixture'));

        $email = $builder->build('welcome', ['name' => 'Ada <b>']);
        self::assertSame("<p>Hello Ada &lt;b&gt;</p>\n", $email->getHtmlBody());
        self::assertSame('Hello Ada <b>', $email->getTextBody());
        self::assertSame([], $email->getTo(), 'the builder sets no recipient');

        self::assertSame("<p>Theme isolated</p>\n", $builder->build('themed')->getHtmlBody(), 'the theme is the second root');

        $level = ob_get_level();
        foreach (['missing', 'broken'] as $name) {
            try {
                $builder->build($name);
                self::fail($name . ' must throw.');
            } catch (MiddagInfrastructureException) {
                self::assertSame($level, ob_get_level(), 'the output buffer is discarded');
            }
        }
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function refusesTraversalInTemplateName(): void
    {
        $builder = new EmailTemplateBuilder(new WpComponentContext('acme', '1.0.0', __DIR__ . '/Fixture'));

        foreach (['../welcome', 'emails/../../welcome', '/etc/passwd', 'Welcome', 'welcome.php', "wel\0come", 'a//b'] as $name) {
            try {
                $builder->build($name);
                self::fail($name . ' must be refused.');
            } catch (MiddagInfrastructureException) {
            }
        }
    }
}
