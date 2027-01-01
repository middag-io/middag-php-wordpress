<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\UserInterface\App\src;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Persistence\Query\ListOrder;
use Middag\Framework\Persistence\Query\ListReader;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Ui\Table\CrudBuilder;
use Middag\Ui\Table\FilterDefinition;
use Middag\Ui\Table\Pagination;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The answers that the cases ask for, with nothing that the library does not write by itself. */
#[Auth(login: false)]
final class ScreenController extends AbstractController
{
    /** The site of `read_from`, in the file of cases. */
    private const string PARTNER = 'https://partner.example';

    public function __construct(private readonly ConnectionAdapterInterface $connection, private readonly ListReader $lists) {}

    #[Route('/screen', methods: ['GET'])]
    public function screen(): Response
    {
        return new Response('<p>screen</p>');
    }

    #[Route('/text', methods: ['GET'])]
    public function text(Request $request): Response
    {
        return new Response($request->query->getString('content'), $request->query->getInt('status'), ['Content-Type' => 'text/plain']);
    }

    #[Route('/shared', methods: ['GET'])]
    #[Cors(origins: [self::PARTNER])]
    public function shared(): JsonResponse
    {
        return new JsonResponse(['name' => 'Ana']);
    }

    /** A list with its order and its filters, read as the pages of the libraries say. */
    #[Route('/records', methods: ['GET'])]
    public function records(Request $request): JsonResponse
    {
        $state = $request->query->all(CrudBuilder::tableKey('records'));
        $order = (new ListOrder(['name' => 'name', 'date' => 'created_at'], 'date', 'desc'))->asked($state['sort'] ?? null, $state['direction'] ?? null);
        $query = new QueryBuilder('records', $this->connection);
        $filters = $state['filter'] ?? [];
        $page = $this->lists->read($order->applyTo(isset($filters['state']) ? $query->where('state', $filters['state']) : $query), (int) $state['page'], 3);

        return new JsonResponse(CrudBuilder::for('Record', 'records')
            ->columns(['name', 'date'])
            ->column('name', self::sortable(...))
            ->column('date', self::sortable(...))
            ->sort('date', 'desc')
            ->filters([new FilterDefinition(key: 'state', label: 'State')])
            ->build('index', [
                'rows' => $page->items(),
                'pagination' => new Pagination($page->page(), $page->perpage(), $page->total(), $page->pages()),
                'sort' => $order->toArray(),
                'filters' => $filters,
            ]));
    }

    /** @param array<string, mixed> $column */
    private static function sortable(array &$column): void
    {
        $column['sortable'] = true;
    }
}
