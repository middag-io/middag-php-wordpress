<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Diagnostics;

use Middag\WordPress\Diagnostics\Contract\DiagnosticCheckInterface;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Logging\LoggerWithoutContainer;
use Middag\WordPress\Runtime\WpKernel;
use ReflectionClass;
use Throwable;

/**
 * Runs the built-in and the declared checks of one {@see PackageProbe}.
 *
 * Every check is isolated: an exception or error becomes a failed result for
 * that check and the next one still runs, so one broken package never hides
 * the state of the others.
 *
 * @internal
 */
final readonly class PackageInspector
{
    public function inspect(PackageProbe $probe): PackageReport
    {
        $results = [
            $this->guard('autoload', fn (): CheckResult => $this->autoload($probe)),
            $this->guard('kernel', fn (): CheckResult => $this->kernel($probe)),
            $this->version($probe),
        ];

        foreach ($probe->checks as $check) {
            $results[] = $this->runDeclared($check);
        }

        foreach ($this->kernelChecks($probe) as $result) {
            $results[] = $result;
        }

        return new PackageReport($probe->name, $probe->version, $results);
    }

    private function autoload(PackageProbe $probe): CheckResult
    {
        $class = $probe->autoloadClass();

        if ($class === null) {
            return CheckResult::warn('autoload', 'no entry class declared; autoloader not verified');
        }

        if (!class_exists($class) && !interface_exists($class)) {
            return CheckResult::fail('autoload', sprintf('%s does not resolve through the autoloader', $class));
        }

        $file = (new ReflectionClass($class))->getFileName();
        $message = sprintf('%s resolved from %s', $class, $file === false ? '(internal)' : $file);

        return $this->withAutoloaderPath($message, $probe->autoloaderPath);
    }

    private function withAutoloaderPath(string $message, ?string $autoloaderPath): CheckResult
    {
        if ($autoloaderPath === null) {
            return CheckResult::pass('autoload', $message);
        }

        if (!is_file($autoloaderPath)) {
            return CheckResult::fail('autoload', sprintf('%s, but the declared autoloader %s does not exist', $message, $autoloaderPath));
        }

        return CheckResult::pass('autoload', sprintf('%s via autoloader %s', $message, $autoloaderPath));
    }

    private function kernel(PackageProbe $probe): CheckResult
    {
        $class = $probe->kernelClass;

        if ($class === null) {
            return CheckResult::pass('kernel', 'no kernel declared');
        }

        if (!class_exists($class)) {
            return CheckResult::fail('kernel', sprintf('%s does not resolve through the autoloader', $class));
        }

        if (!is_subclass_of($class, WpKernel::class)) {
            return CheckResult::fail('kernel', sprintf('%s does not extend %s', $class, WpKernel::class));
        }

        try {
            $class::container();
        } catch (KernelBootException $kernelBootException) {
            return $kernelBootException->getPrevious() instanceof Throwable
                ? CheckResult::fail('kernel', sprintf('%s failed to boot (%s)', $class, $kernelBootException->getPrevious()::class))
                : CheckResult::fail('kernel', sprintf('%s is not booted', $class));
        }

        return CheckResult::pass('kernel', sprintf('%s booted', $class));
    }

    /**
     * The checks the kernel's options imply ({@see WpKernel::diagnosticChecks()}),
     * less those the probe already declares by name, run.
     *
     * @return list<CheckResult>
     */
    private function kernelChecks(PackageProbe $probe): array
    {
        $class = $probe->kernelClass;

        if ($class === null || !class_exists($class) || !is_subclass_of($class, WpKernel::class)) {
            return [];
        }

        try {
            $checks = $class::diagnosticChecks();
        } catch (Throwable $throwable) {
            return [CheckResult::fail('kernel-checks', sprintf('%s could not list its checks (%s)', $class, $throwable::class))];
        }

        $declared = array_map(fn (DiagnosticCheckInterface $check): string => $this->safeName($check), $probe->checks);

        $results = [];

        foreach ($checks as $check) {
            if (!\in_array($this->safeName($check), $declared, true)) {
                $results[] = $this->runDeclared($check);
            }
        }

        return $results;
    }

    private function version(PackageProbe $probe): CheckResult
    {
        return trim($probe->version) === ''
            ? CheckResult::warn('version', 'no version declared')
            : CheckResult::pass('version', $probe->version);
    }

    private function runDeclared(DiagnosticCheckInterface $check): CheckResult
    {
        try {
            return $check->run();
        } catch (Throwable $throwable) {
            return CheckResult::fail($this->safeName($check), $this->told($this->safeName($check), $throwable), $check->scope());
        }
    }

    /**
     * @param callable(): CheckResult $check
     */
    private function guard(string $name, callable $check): CheckResult
    {
        try {
            return $check();
        } catch (Throwable $throwable) {
            return CheckResult::fail($name, $this->told($name, $throwable));
        }
    }

    private function safeName(DiagnosticCheckInterface $check): string
    {
        try {
            return $check->name();
        } catch (Throwable) {
            return $check::class;
        }
    }

    /**
     * What the report says of an unexpected error, as the console of the plugin
     * does: its type, and the id of the line of the log that has the detail. The
     * report may stay in the log of a deployment, and the text of the error may
     * hold what nobody wrote for that reader.
     */
    private function told(string $check, Throwable $throwable): string
    {
        $id = WpRequestId::current();
        LoggerWithoutContainer::create()->error('The check {check} of the doctor failed, in the request {id}: {exception}', [
            'check' => $check,
            'id' => $id,
            'exception' => $throwable,
        ]);

        return sprintf('failed: %s. The log has the detail, under the request %s', get_debug_type($throwable), $id);
    }
}
