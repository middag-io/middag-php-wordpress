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

use Closure;
use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Middag\Framework\Kernel\Version\LibraryVersionGuard;
use Middag\Framework\Kernel\Version\LibraryVersionMismatch;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpLibraryVersionNotice;
use Middag\WordPress\Tests\Runtime\Fixture\VersionKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * WP-011, "Library versions across products": the guard runs at boot over the
 * product's own vendor, the notice is the site's one channel for its result.
 *
 * @internal
 */
#[CoversClass(WpLibraryVersionNotice::class)]
#[CoversClass(WpKernel::class)]
final class WpLibraryVersionNoticeTest extends TestCase
{
    private const string LIB = 'middag-io/framework';

    private string $root = '';

    private string $log = '';

    private false|string $originalLog = false;

    /** @var list<ClassLoader> */
    private array $loaders = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/wp-version-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o777, true);
        $this->log = $this->root . '/error.log';
        $this->originalLog = ini_set('error_log', $this->log);
        $this->resetGlobals();
        WpKernel::resetAll();
        VersionKernel::$vendor = null;
        VersionKernel::$failBuild = false;
    }

    protected function tearDown(): void
    {
        foreach ($this->loaders as $loader) {
            $loader->unregister();
        }

        ini_set('error_log', (string) $this->originalLog);
        WpKernel::resetAll();
        $this->resetGlobals();
        VersionKernel::$vendor = null;
        VersionKernel::$failBuild = false;
        $this->remove($this->root);
    }

    #[Test]
    public function theGuardRunsBeforeTheContainer(): void
    {
        VersionKernel::$vendor = $this->vendor('own', [self::LIB => '1.0.0']);
        $this->register('own');
        $this->register($this->vendor('other', [self::LIB => '1.1.0']), true);

        VersionKernel::$failBuild = true;
        VersionKernel::init();

        self::assertCount(1, $this->stored(), 'the result is stored although the compile failed');
        self::assertStringContainsString('Product "versioned" ships middag-io/framework 1.0.0', $this->logText());
    }

    #[Test]
    public function aMismatchThatBreaksTheCompileIsStillReported(): void
    {
        VersionKernel::$vendor = $this->vendor('own', [self::LIB => '1.0.0']);
        $this->register('own');
        $this->register($this->vendor('other', [self::LIB => '2.0.0']), true);
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];

        VersionKernel::$failBuild = true;
        VersionKernel::init();

        $html = $this->renderAll('admin_notices');

        self::assertStringContainsString('middag-io/framework 1.0.0', $html);
        self::assertStringContainsString('failed to start', $html, 'the failure notice and the version notice both show');
    }

    #[Test]
    public function theGuardRunsOverTheProductsOwnVendor(): void
    {
        VersionKernel::$vendor = $this->vendor('own', [self::LIB => $this->realEntry()]);
        $this->register('own');
        $this->register($this->vendor('other', [self::LIB => $this->realEntry()]), true);

        VersionKernel::init();

        self::assertSame([], $this->stored(), 'the product vendor is registered and equal: no result');
        self::assertStringNotContainsString('could not be compared', $this->logText());
    }

    #[Test]
    public function aSiteWideVendorDirectoryIsAccepted(): void
    {
        $siteWide = $this->vendor('site', [self::LIB => $this->realEntry()]);
        $this->register('site');
        VersionKernel::$vendor = $siteWide;

        VersionKernel::init();

        self::assertSame([], $this->stored());
        self::assertStringNotContainsString('could not be compared', $this->logText());
    }

    #[Test]
    public function theProductKeepsRunning(): void
    {
        VersionKernel::$vendor = $this->vendor('own', [self::LIB => '1.0.0']);
        $this->register('own');
        $this->register($this->vendor('other', [self::LIB => '1.1.0']), true);

        VersionKernel::init();

        self::assertNotNull(VersionKernel::container(), 'a mismatch never stops the boot');
    }

    #[Test]
    public function noReadableSetIsUnverifiable(): void
    {
        $notice = $this->notice(static fn (): ?array => null);

        $results = $this->check($notice);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->isUnverifiable());
        self::assertCount(1, $this->stored());
        self::assertStringContainsString('could not be compared for product "acme"', $this->logText());
    }

    #[Test]
    public function anUnverifiableResultReachesTheNotice(): void
    {
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        $notice = $this->notice(static fn (): ?array => null);

        $html = $this->renderOf($notice);

        self::assertStringContainsString('The library versions could not be compared for the product &quot;acme&quot;.', $html);
    }

    #[Test]
    public function anUnreadableMiddagSetAddsUnverifiableBesideMismatches(): void
    {
        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $other = $this->vendor('other', [self::LIB => '1.1.0']);
        $broken = $this->root . '/broken';
        mkdir($broken . '/middag-io', 0o777, true);

        $results = $this->check($this->notice($this->sets($own, $other, $broken)), $own);

        $kinds = array_map(static fn (LibraryVersionMismatch $r): string => $r->kind, $results);
        sort($kinds);

        self::assertSame(['mismatch', 'unverifiable'], $kinds);
    }

    #[Test]
    public function anUnreadableThirdPartySetHidesNothing(): void
    {
        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $other = $this->vendor('other', [self::LIB => '1.1.0']);
        $thirdParty = $this->root . '/third';
        mkdir($thirdParty, 0o777, true);

        $results = $this->check($this->notice($this->sets($own, $other, $thirdParty)), $own);

        self::assertCount(1, $results);
        self::assertFalse($results[0]->isUnverifiable());
    }

    #[Test]
    public function onlySetsWithAMiddagPackageAreCompared(): void
    {
        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $hostVendor = $this->vendor('host', ['monolog/monolog' => '3.0.0']);

        self::assertSame([], $this->check($this->notice($this->sets($own, $hostVendor)), $own));
    }

    #[Test]
    public function polyfillsContractsAndDevRequirementsAreLeftOut(): void
    {
        $own = $this->vendor('own', [
            'symfony/polyfill-php84' => '1.30.0',
            'symfony/event-dispatcher-contracts' => '3.5.0',
            'symfony/var-dumper' => ['version' => '7.1.0', 'dev_requirement' => true],
        ]);
        $other = $this->vendor('other', [
            self::LIB => '1.0.0',
            'symfony/polyfill-php84' => '1.31.0',
            'symfony/event-dispatcher-contracts' => '3.6.0',
            'symfony/var-dumper' => ['version' => '7.3.0', 'dev_requirement' => true],
        ]);

        self::assertSame([], $this->check($this->notice($this->sets($own, $other)), $own));
    }

    #[Test]
    public function aSymfonyMinorDifferenceIsAnError(): void
    {
        $own = $this->vendor('own', ['symfony/http-foundation' => '7.1.4']);
        $other = $this->vendor('other', [self::LIB => '1.0.0', 'symfony/http-foundation' => '7.2.0']);

        $results = $this->check($this->notice($this->sets($own, $other)), $own);

        self::assertCount(1, $results);
        self::assertSame('symfony/http-foundation', $results[0]->package);
        self::assertStringContainsString('Product "acme" ships symfony/http-foundation 7.1.4', $this->logText());
    }

    #[Test]
    public function aSymfonyPatchDifferenceGivesNoNotice(): void
    {
        $own = $this->vendor('own', ['symfony/http-foundation' => '7.1.4']);
        $other = $this->vendor('other', [self::LIB => '1.0.0', 'symfony/http-foundation' => '7.1.9']);

        self::assertSame([], $this->check($this->notice($this->sets($own, $other)), $own));
        self::assertSame([], $this->stored());
    }

    #[Test]
    public function aForkWithTheSameVersionIsNotCompared(): void
    {
        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $other = $this->vendor('other', [self::LIB => '1.0.0']);

        self::assertSame([], $this->check($this->notice($this->sets($own, $other)), $own));
    }

    #[Test]
    public function aLowerVersionIsAnErrorNamingTheLowerProduct(): void
    {
        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $other = $this->vendor('other', [self::LIB => '1.2.0']);

        $results = $this->check($this->notice($this->sets($own, $other)), $own);

        self::assertSame('acme', $results[0]->lowerProduct);
        self::assertStringContainsString('the lower version comes from "acme"', $this->logText());
    }

    #[Test]
    public function theNoticeIsPersistedOnce(): void
    {
        $notice = new WpLibraryVersionNotice('acme', $this->root);
        $mismatch = LibraryVersionMismatch::mismatch('acme', self::LIB, '1.0.0', '1.1.0', 'acme', $this->root);

        self::assertTrue($notice->notify($mismatch));
        self::assertFalse($notice->notify($mismatch));
        self::assertCount(1, $this->stored());
        self::assertSame(0, $GLOBALS['__wp_test_site_transient_expiry'][WpLibraryVersionNotice::TRANSIENT], 'no expiry');
    }

    #[Test]
    public function aStandingMismatchIsLoggedOncePerSite(): void
    {
        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $other = $this->vendor('other', [self::LIB => '1.1.0']);

        $this->check($this->notice($this->sets($own, $other)), $own);
        $this->check($this->notice($this->sets($own, $other)), $own);

        self::assertSame(1, substr_count($this->logText(), 'ships middag-io/framework 1.0.0'));
    }

    #[Test]
    public function aFailingStoreReportsOncePerProcess(): void
    {
        $GLOBALS['__wp_test_site_transient_fails'] = true;
        $notice = new WpLibraryVersionNotice('acme', $this->root);
        $mismatch = LibraryVersionMismatch::mismatch('acme', self::LIB, '1.0.0', '1.1.0', 'acme', $this->root);

        self::assertTrue($notice->notify($mismatch));
        self::assertFalse($notice->notify($mismatch));
    }

    #[Test]
    public function aNonAdministratorNeverSeesTheNotice(): void
    {
        $notice = $this->mismatchNotice();

        self::assertSame('', $this->renderOf($notice));

        $GLOBALS['__wp_test_caps'] = ['edit_posts' => true];
        self::assertSame('', $this->renderOf($notice));

        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        self::assertStringContainsString('middag-io/framework', $this->renderOf($notice));
    }

    #[Test]
    public function theNoticeUsesTheNetworkHookOnANetwork(): void
    {
        $GLOBALS['__wp_test_multisite'] = true;
        $this->notice(static fn (): ?array => [])->register();

        self::assertArrayHasKey('network_admin_notices', $GLOBALS['__wp_test_actions']);
        self::assertArrayNotHasKey('admin_notices', $GLOBALS['__wp_test_actions']);

        $notice = $this->mismatchNotice();
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        self::assertSame('', $this->renderOf($notice), 'activate_plugins is not enough on a network');

        $GLOBALS['__wp_test_caps'] = ['manage_network_plugins' => true];
        self::assertStringContainsString('middag-io/framework', $this->renderOf($notice));
    }

    #[Test]
    public function theNoticeEscapesProductAndVersion(): void
    {
        $own = $this->vendor('own', [self::LIB => '<b>1.0.0</b>'], '<script>alert(1)</script>');
        $other = $this->vendor('other', [self::LIB => '2.0.0']);
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];

        $notice = new WpLibraryVersionNotice('<i>acme</i>', $own, $this->sets($own, $other));
        $html = $this->renderOf($notice);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<i>', $html);
        self::assertStringNotContainsString('<b>1.0.0', $html);
        self::assertStringContainsString('&lt;i&gt;acme&lt;/i&gt;', $html);
    }

    #[Test]
    public function theNoticeCarriesNoAbsolutePath(): void
    {
        $notice = $this->mismatchNotice();
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];

        $html = $this->renderOf($notice);

        self::assertStringNotContainsString($this->root, $html);
        self::assertStringNotContainsString($this->root, json_encode($this->stored(), \JSON_THROW_ON_ERROR));
        self::assertStringContainsString('a copy outside the site&#039;s plugins', $html);
    }

    #[Test]
    public function aCopyInsideThePluginDirectoryIsNamedByItsFolder(): void
    {
        if (!\defined('WP_PLUGIN_DIR')) {
            \define('WP_PLUGIN_DIR', $this->root . '/plugins');
        }

        $plugins = (string) \constant('WP_PLUGIN_DIR');

        if (!str_starts_with($plugins, sys_get_temp_dir())) {
            self::markTestSkipped('WP_PLUGIN_DIR is defined outside the test directory.');
        }

        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $other = $plugins . '/other-plugin/vendor';
        $this->writeVendor($other, [self::LIB => '1.3.0']);
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];

        $html = $this->renderOf(new WpLibraryVersionNotice('acme', $own, $this->sets($own, $other)));

        self::assertStringContainsString('the plugin &quot;other-plugin&quot;', $html);
        self::assertStringNotContainsString($plugins, $html);
    }

    #[Test]
    public function aSolvedMismatchLeavesTheScreen(): void
    {
        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $other = $this->vendor('other', [self::LIB => '1.1.0']);
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];

        $this->check($this->notice($this->sets($own, $other)), $own);
        self::assertCount(1, $this->stored());

        $this->writeVendor($other, [self::LIB => '1.0.0']);
        $notice = $this->notice($this->sets($own, $other), $own);

        self::assertSame('', $this->renderOf($notice));
        self::assertSame([], $this->stored());
    }

    #[Test]
    public function nothingReachesAnotherUsersResponse(): void
    {
        $notice = $this->mismatchNotice();
        $GLOBALS['__wp_test_caps'] = ['edit_posts' => true];

        ob_start();
        $notice->render();
        $out = (string) ob_get_clean();

        self::assertSame('', $out);
        self::assertArrayNotHasKey('__wp_test_headers', $GLOBALS);
    }

    // ------------------------------------------------------------------

    private function mismatchNotice(): WpLibraryVersionNotice
    {
        $own = $this->vendor('own', [self::LIB => '1.0.0']);
        $other = $this->vendor('other', [self::LIB => '1.1.0']);
        $notice = new WpLibraryVersionNotice('acme', $own, $this->sets($own, $other));
        $this->check($notice, $own);

        return $notice;
    }

    /**
     * @param null|Closure(): (null|array<string, null|array<mixed>>) $source
     */
    private function notice(?Closure $source, string $vendor = ''): WpLibraryVersionNotice
    {
        return new WpLibraryVersionNotice('acme', '' === $vendor ? $this->root : $vendor, $source);
    }

    /**
     * @return list<LibraryVersionMismatch>
     */
    private function check(WpLibraryVersionNotice $notice, string $vendor = ''): array
    {
        $source = (new ReflectionProperty($notice, 'source'))->getValue($notice);
        $results = (new LibraryVersionGuard(new ErrorLogFallbackLogger(), $notice, $source))->check('acme', '' === $vendor ? $this->root : $vendor);
        $notice->reconcile($results);

        return $results;
    }

    private function renderOf(WpLibraryVersionNotice $notice): string
    {
        ob_start();
        $notice->render();

        return (string) ob_get_clean();
    }

    private function renderAll(string $hook): string
    {
        ob_start();

        foreach ($GLOBALS['__wp_test_actions'][$hook] ?? [] as $registered) {
            ($registered['callback'])();
        }

        return (string) ob_get_clean();
    }

    /**
     * @return Closure(): array<string, array<mixed>>
     */
    private function sets(string ...$dirs): Closure
    {
        return function () use ($dirs): ?array {
            $sets = [];

            foreach ($dirs as $dir) {
                $file = $dir . '/composer/installed.php';
                $sets[$dir] = is_file($file) ? include $file : null;
            }

            return $sets;
        };
    }

    /**
     * @param array<string, array<string, mixed>|string> $versions
     */
    private function vendor(string $name, array $versions, string $rootName = ''): string
    {
        $dir = $this->root . '/' . $name;
        $this->writeVendor($dir, $versions, '' === $rootName ? 'vendor/' . $name : $rootName);

        return $dir;
    }

    /**
     * @param array<string, array<string, mixed>|string> $versions
     */
    private function writeVendor(string $dir, array $versions, string $rootName = 'vendor/other'): void
    {
        $rows = [];

        foreach ($versions as $package => $entry) {
            $rows[$package] = \is_array($entry) ? $entry : ['version' => $entry];
        }

        if (!is_dir($dir . '/composer')) {
            mkdir($dir . '/composer', 0o777, true);
        }

        file_put_contents($dir . '/composer/installed.php', '<?php return ' . var_export(['root' => ['name' => $rootName], 'versions' => $rows], true) . ';');
    }

    private function register(string $nameOrDir, bool $absolute = false): void
    {
        $dir = $absolute ? $nameOrDir : $this->root . '/' . $nameOrDir;
        $loader = new ClassLoader($dir);
        $loader->register();
        $this->loaders[] = $loader;
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        $value = $GLOBALS['__wp_test_site_transients'][WpLibraryVersionNotice::TRANSIENT] ?? [];

        return \is_array($value) ? $value : [];
    }

    /**
     * The entry of the framework as the running Composer reports it, so a set
     * built from it equals the test process's own vendor directory.
     *
     * @return array<string, mixed>
     */
    private function realEntry(): array
    {
        return InstalledVersions::getAllRawData()[0]['versions'][self::LIB];
    }

    private function logText(): string
    {
        return is_file($this->log) ? (string) file_get_contents($this->log) : '';
    }

    private function resetGlobals(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_caps'] = [];
        $GLOBALS['__wp_test_site_transients'] = [];
        $GLOBALS['__wp_test_site_transient_expiry'] = [];
        $GLOBALS['wp_filter'] = [];
        $GLOBALS['shortcode_tags'] = [];
        unset($GLOBALS['__wp_test_site_transient_fails'], $GLOBALS['__wp_test_multisite']);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                $this->remove($path . '/' . $entry);
            }
        }

        rmdir($path);
    }
}
