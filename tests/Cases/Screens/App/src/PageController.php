<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Screens\App\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Ui\Page\PageBuilder;
use Middag\Ui\Region\RegionBuilder;
use Symfony\Component\Routing\Attribute\Route;

/** A page that shows what a person typed. */
#[Auth(login: false)]
final class PageController extends AbstractController
{
    public static string $typed = '';

    #[Route('/record', methods: ['GET'])]
    public function record(): InertiaResponse
    {
        return InertiaAdapter::page(
            PageBuilder::page('record')
                ->title('Record')
                ->region('content', static fn (RegionBuilder $region): RegionBuilder => $region->detailPanel('note', [
                    ['id' => 'note', 'title' => 'Note', 'fields' => [['key' => 'text', 'label' => 'Text', 'value' => self::$typed]]],
                ]))
                ->build(),
        );
    }
}
