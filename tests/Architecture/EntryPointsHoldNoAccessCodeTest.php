<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use Middag\WordPress\Runtime\WpKernel;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * WP-008 rule 26: the plugin main file, `uninstall.php` and the lifecycle
 * hooks call the plugin kernel's static entries, and those entries hold no
 * access code: activation, deactivation and uninstall are system callbacks
 * (rule 24), which read no request input and no current user and decide
 * nothing. The lifecycle entries of {@see WpKernel} and the private steps
 * they run are read token by token, and so are the plugin files of the
 * fixtures, which stand for a plugin's main file.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class EntryPointsHoldNoAccessCodeTest extends TestCase
{
    /** The functions that read the user, the capability or the nonce. */
    private const array ACCESS_FUNCTIONS = [
        'auth_redirect', 'check_admin_referer', 'check_ajax_referer', 'current_user_can', 'get_current_user_id',
        'is_super_admin', 'is_user_logged_in', 'user_can', 'wp_get_current_user', 'wp_verify_nonce',
    ];

    /** The classes that decide access. */
    private const array ACCESS_CLASSES = ['AccessGate', 'WpAuthenticator', 'WpCallbackGate', 'WpCapabilityChecker', 'WpNonceVerifier'];

    /** The request input. */
    private const array REQUEST_VARIABLES = ['$_COOKIE', '$_FILES', '$_GET', '$_POST', '$_REQUEST', '$_SERVER'];

    /** The lifecycle entries of the base kernel and the private steps they run. */
    private const array LIFECYCLE_METHODS = ['init', 'activate', 'deactivate', 'uninstall', 'upgradeSchema', 'lifecycleCache', 'containerDirectory', 'rewriteFingerprintOption', 'pluginOptions'];

    #[Test]
    public function theMainFileUninstallAndActivationHoldNoAccessCode(): void
    {
        $sources = [];

        foreach (self::LIFECYCLE_METHODS as $name) {
            $method = new ReflectionMethod(WpKernel::class, $name);
            $lines = \array_slice(file((string) $method->getFileName()) ?: [], $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
            $sources['WpKernel::' . $name . '()'] = '<?php ' . implode('', $lines);
        }

        foreach ([...glob(__DIR__ . '/../Runtime/Fixture/plugins/*/*.php') ?: [], __DIR__ . '/../Runtime/Fixture/acme-fixture.php'] as $file) {
            $sources[basename($file)] = (string) file_get_contents($file);
        }

        self::assertGreaterThan(\count(self::LIFECYCLE_METHODS), \count($sources));

        $found = [];

        foreach ($sources as $where => $source) {
            foreach ($this->accessTokens($source) as $token) {
                $found[] = $where . ': ' . $token;
            }
        }

        self::assertSame([], $found, 'An entry point holds access code.');
    }

    #[Test]
    public function theScanFindsAccessCode(): void
    {
        self::assertSame(
            ['current_user_can', '$_GET', 'WpCallbackGate'],
            $this->accessTokens('<?php if (current_user_can("x") && $_GET) { WpCallbackGate::class; } // is_user_logged_in()'),
        );
    }

    /**
     * The access tokens of a source: a call of an access function, a request
     * variable, a name of an access class. Comments are not read.
     *
     * @return list<string>
     */
    private function accessTokens(string $source): array
    {
        $tokens = PhpToken::tokenize($source);
        $found = [];

        foreach ($tokens as $token) {
            if ($token->is(T_VARIABLE) && \in_array($token->text, self::REQUEST_VARIABLES, true)) {
                $found[] = $token->text;

                continue;
            }

            if (!$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }

            $name = ltrim((string) strrchr('\\' . $token->text, '\\'), '\\');

            if (\in_array(strtolower($name), self::ACCESS_FUNCTIONS, true) || \in_array($name, self::ACCESS_CLASSES, true)) {
                $found[] = $name;
            }
        }

        return $found;
    }
}
