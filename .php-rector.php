<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodeQuality\Rector\ClassConstFetch\VariableConstFetchToClassConstFetchRector;
use Rector\CodeQuality\Rector\Identical\SimplifyBoolIdenticalTrueRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveNullTagValueNodeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\Php55\Rector\FuncCall\GetCalledClassToStaticClassRector;
use Rector\Php73\Rector\FuncCall\RegexDashEscapeRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Privatization\Rector\ClassMethod\PrivatizeFinalClassMethodRector;
use Rector\Set\ValueObject\LevelSetList;
use Rector\Set\ValueObject\SetList;

$cacheDir = __DIR__ . '/.cache';
if (!is_dir($cacheDir) && (!mkdir($cacheDir, 0755, true) && !is_dir($cacheDir))) {
    throw new RuntimeException(sprintf('Directory "%s" was not created', $cacheDir));
}

return RectorConfig::configure()
    ->withCache(__DIR__ . '/.cache/rector')
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withRootFiles()
    ->withImportNames(removeUnusedImports: false)
    ->withIndent()
    ->withSets([
        LevelSetList::UP_TO_PHP_83,
        SetList::CODE_QUALITY,
        SetList::CODING_STYLE,
        SetList::DEAD_CODE,
        // SetList::NAMING, EARLY_RETURN and INSTANCEOF are not listed: rector 2.9
        // removes those constants (2.8 shipped NAMING as an empty set).
        SetList::PRIVATIZATION,
        SetList::TYPE_DECLARATION,
    ])
    // Versioned PHPUnit sets (PHPUNIT_120) were removed in rector 2.6 —
    // composer-based detection replaces them and follows the installed
    // phpunit version automatically.
    ->withComposerBased(phpunit: true)
    ->withSkip([
        // The task throws a reference to the log in place of the exception: Action Scheduler
        // writes what it receives, so the exception must not travel along.
        ThrowWithPreviousExceptionRector::class => [__DIR__ . '/src/Bus/WpMessengerTask.php'],
        // The class that the cases extend is in tests/ of the framework, which the archive of
        // a release does not have, so what they override would look private.
        PrivatizeFinalClassMethodRector::class => [__DIR__ . '/tests/Cases'],
        ArrayToFirstClassCallableRector::class,
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class,
        FunctionFirstClassCallableRector::class,
        GetCalledClassToStaticClassRector::class,
        RegexDashEscapeRector::class,
        RemoveEmptyClassMethodRector::class,
        RemoveNullTagValueNodeRector::class,
        RemoveUnusedPrivateMethodParameterRector::class,
        RemoveUnusedPrivateMethodRector::class,
        RemoveUnusedPrivatePropertyRector::class,
        RemoveUnusedVariableAssignRector::class,
        RemoveUselessParamTagRector::class,
        RemoveUselessReturnTagRector::class,
        RemoveUselessVarTagRector::class,
        VariableConstFetchToClassConstFetchRector::class,
        // wp_using_ext_object_cache() answers null before a drop-in was ever
        // loaded, though its stubs declare bool: the `=== true` is needed.
        SimplifyBoolIdenticalTrueRector::class => [
            __DIR__ . '/src/Cache/WpObjectCacheAdapter.php',
        ],
    ]);
