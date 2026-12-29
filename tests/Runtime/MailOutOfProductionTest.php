<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use wpdb;

/**
 * A plugin whose site WordPress says is not production, from its boot to
 * `wp_mail()`: the class alone is in `tests/Mail/WpSafeDestinationTransportTest`.
 *
 * @internal
 */
final class MailOutOfProductionTest extends TestCase
{
    protected function setUp(): void
    {
        $this->clean();
        $GLOBALS['wpdb'] = new wpdb();
        $GLOBALS['__wp_test_options'] = ['home' => 'https://site.test', 'siteurl' => 'https://site.test', 'middaglib_mail_safe_address' => 'team@example.org'];
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    #[Test]
    public function onlyTheTeamReceivesTheMailOfThePluginAndTheAdministratorIsTold(): void
    {
        $GLOBALS['__wp_test_environment_type'] = 'staging';

        self::assertSame(['team@example.org'], $this->recipients());
        self::assertTrue($this->isTold('admin_notices'));
    }

    #[Test]
    public function inProductionTheCustomerReceivesItAndThereIsNoNotice(): void
    {
        $GLOBALS['__wp_test_environment_type'] = 'production';

        self::assertSame(['customer@example.org'], $this->recipients());
        self::assertFalse($this->isTold('admin_notices'));
    }

    #[Test]
    public function onANetworkTheNoticeIsInTheScreensOfTheNetwork(): void
    {
        $GLOBALS['__wp_test_environment_type'] = 'staging';
        $GLOBALS['__wp_test_multisite'] = true;
        $GLOBALS['__wp_test_caps'] = ['manage_network_plugins' => true, 'activate_plugins' => true];
        AcmeKernel::init();

        self::assertTrue($this->isTold('network_admin_notices'));
        self::assertFalse($this->isTold('admin_notices'));
    }

    /** @return list<string> who `wp_mail()` was asked to send to */
    private function recipients(): array
    {
        AcmeKernel::init();
        $transport = AcmeKernel::get(TransportInterface::class);
        self::assertInstanceOf(TransportInterface::class, $transport);
        $transport->send((new Email())->from('from@example.org')->to('customer@example.org')->subject('Hello')->text('Text'));

        self::assertCount(1, $GLOBALS['__wp_test_mail'] ?? []);

        return array_values((array) $GLOBALS['__wp_test_mail'][0]['to']);
    }

    private function isTold(string $hook): bool
    {
        ob_start();
        do_action($hook);

        return str_contains((string) ob_get_clean(), 'do not reach its customers');
    }

    private function clean(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_environment_type'], $GLOBALS['__wp_test_multisite'], $GLOBALS['__wp_test_mail'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_actions'], $GLOBALS['wpdb'], $GLOBALS['__wp_test_filters']);
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
    }
}
