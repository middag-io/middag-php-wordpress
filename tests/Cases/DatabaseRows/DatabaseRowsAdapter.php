<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\DatabaseRows;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Query\Expression;
use Middag\Framework\Persistence\Query\ListReader;
use Middag\Framework\Persistence\Query\Page;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Tests\Cases\DatabaseRows\App\src\Document;
use Middag\Framework\Tests\Cases\DatabaseRows\App\src\Folder;
use Middag\WordPress\Tests\Cases\DatabaseRows\App\Services;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\Site;
use Throwable;

/**
 * A table declared with the attributes of the library, made when the plugin starts,
 * written with a model, and read in pages by {@see ListReader}.
 */
final class DatabaseRowsAdapter
{
    /** The application stays alive as long as its connection is used. */
    private readonly StandaloneApp $application;

    private readonly ConnectionAdapterInterface $connection;

    private readonly ListReader $lists;

    /** @var array{ModelQuery<Document>, int} the list of the last step, and its page */
    private array $last;

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, string $folder)
    {
        Site::start(new Plugin($folder, code: ['Middag\WordPress\Tests\Cases\DatabaseRows\App\\' => __DIR__ . '/App'], entries: [Services::class], tables: [Folder::class, Document::class], options: ['schemaVersion' => 1]));
        $this->connection = CaseKernel::get(Services::class)->connection;
        Model::resetSlot();
        Model::setConnection($this->connection);
        $this->lists = new ListReader($suite['page'], $suite['page_max']);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function add(array $step): array
    {
        $row = array_diff_key($step, ['op' => true, 'expect' => true]) + ['customer' => 'a'];

        try {
            Document::create($row);
        } catch (MiddagDuplicateRecordException) {
            return ['error' => 'repeated'];
        } catch (Throwable $throwable) {
            // The library has one class for every other refusal, and no word for its kind.
            return ['error' => $throwable->getMessage()];
        }

        return ['id' => Document::find($step['id'])?->id];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function count(array $step): array
    {
        return ['count' => $this->ofTheCustomer()->count()];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function total(array $step): array
    {
        $rows = (new QueryBuilder('document', $this->connection))
            ->select('currency', new Expression('SUM(amount) AS total'))
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();

        return ['total' => array_map(static fn (array $row): string => "{$row['currency']} {$row['total']}", $rows)];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function list(array $step): array
    {
        return $this->page($this->ofTheCustomer()->orderBy('title'), 1, $step['size'] ?? null);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function next(array $step): array
    {
        return $this->page($this->last[0], $this->last[1] + 1, $step['size'] ?? null);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function search(array $step): array
    {
        // In Postgres `like` tells a capital letter from a small one, and the rule is of the size.
        return $this->page($this->ofTheCustomer()->where(new Expression('LOWER(title)'), 'like', '%' . strtolower($step['text']) . '%')->orderBy('title'), 1, $step['size'] ?? null);
    }

    /** @return ModelQuery<Document> */
    private function ofTheCustomer(): ModelQuery
    {
        return Document::query()->where('customer', 'a');
    }

    /**
     * @param ModelQuery<Document> $query
     *
     * @return array<string, mixed>
     */
    private function page(ModelQuery $query, int $number, ?int $size): array
    {
        $this->last = [$query, $number];

        /** @var Page<Document> $page */
        $page = $this->lists->read($query, $number, $size);

        return [
            'ids' => array_map(static fn (Document $document): string => $document->id, $page->items()),
            'size' => $page->perpage(),
            'count' => $page->total(),
            'more' => $page->page() < $page->pages(),
        ];
    }
}
