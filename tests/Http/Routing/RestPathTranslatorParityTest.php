<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use Middag\WordPress\Http\Routing\RestPathTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The translated pattern accepts the paths the Symfony matcher accepts and
 * captures the same values.
 *
 * @internal
 */
#[CoversClass(RestPathTranslator::class)]
final class RestPathTranslatorParityTest extends TestCase
{
    /**
     * @param array<string, string> $requirements
     * @param array<string, mixed>  $defaults
     * @param list<string>          $candidates
     */
    #[Test]
    #[DataProvider('routes')]
    public function theTranslatedPatternAgreesWithTheSymfonyMatcher(string $path, array $requirements, array $defaults, array $candidates): void
    {
        $collection = new RouteCollection();
        $collection->add('r', new Route($path, $defaults, $requirements));

        $matcher = new UrlMatcher($collection, new RequestContext());
        $regex = '@^' . RestPathTranslator::toWordPress($path, $requirements, $defaults) . '$@';

        foreach ($candidates as $candidate) {
            try {
                $expected = $matcher->match($candidate);
                unset($expected['_route']);
            } catch (ExceptionInterface) {
                $expected = null;
            }

            $matched = preg_match($regex, $candidate, $captures) === 1;

            self::assertSame($expected !== null, $matched, sprintf('"%s" against %s', $candidate, $regex));

            if ($expected !== null) {
                foreach ($expected as $name => $value) {
                    if (isset($captures[$name]) && $captures[$name] !== '') {
                        self::assertSame((string) $value, $captures[$name], sprintf('capture "%s" of "%s"', $name, $candidate));
                    }
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, mixed>, list<string>}>
     */
    public static function routes(): iterable
    {
        yield 'requirement' => ['/notes/{id}', ['id' => '\d+'], [], ['/notes/42', '/notes/abc', '/notes/', '/notes/4/2', '/notes']];

        yield 'default requirement is one segment' => ['/notes/{slug}', [], [], ['/notes/a-b', '/notes/a/b', '/notes']];

        yield 'optional trailing placeholder' => ['/notes/{page}', ['page' => '\d+'], ['page' => 1], ['/notes', '/notes/3', '/notes/x', '/notes/3/4']];

        yield 'several optional placeholders' => ['/archive/{year}/{month}', ['year' => '\d{4}', 'month' => '\d{2}'], ['year' => '2026', 'month' => '01'], ['/archive', '/archive/2025', '/archive/2025/12', '/archive/25']];

        yield 'optional first placeholder keeps its separator' => ['/{id}', [], ['id' => 'home'], ['/', '/x', '/x/y']];

        yield 'escaped literal' => ['/feed.xml', [], [], ['/feed.xml', '/feedxxml', '/feed-xml']];

        yield 'escaped literals around a placeholder' => ['/v1.0/{id}+x', ['id' => '\d+'], [], ['/v1.0/5+x', '/v1x0/5+x', '/v1.0/5xx']];

        yield 'separator stops the default pattern' => ['/files/{name}.{ext}', [], ['ext' => 'txt'], ['/files/a.pdf', '/files/a', '/files/a.b.c', '/files/a/b.pdf']];

        yield 'requirement with a group' => ['/x/{kind}', ['kind' => '(a|b)'], [], ['/x/a', '/x/b', '/x/c']];
    }

    #[Test]
    public function anOptionalPlaceholderCarriesItsSeparator(): void
    {
        self::assertSame(
            '/notes(?:/(?P<page>\d+))?',
            RestPathTranslator::toWordPress('/notes/{page}', ['page' => '\d+'], ['page' => 1]),
        );
    }

    #[Test]
    public function literalTextIsEscaped(): void
    {
        self::assertSame('/feed\.xml', RestPathTranslator::toWordPress('/feed.xml'));
    }
}
