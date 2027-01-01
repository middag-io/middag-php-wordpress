<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Customer;

use LogicException;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Cases\Customer\App\src\Contract;
use Middag\Framework\Tests\Cases\Customer\App\src\CustomerScope;
use Middag\Framework\Tests\Cases\Customer\App\src\Payment;
use Middag\Framework\Tests\Cases\Customer\App\src\Services;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\Site;
use Throwable;

/**
 * Reads and writes with the models of a plugin. Each class has
 * the filter of the customer on it, with `#[ScopedBy]`.
 */
final class CustomerAdapter
{
    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, string $folder)
    {
        Site::start(new Plugin($folder, code: ['Middag\Framework\Tests\Cases\Customer\App\src\\' => FrameworkCases::folder() . '/Customer/App/src'], entries: [Services::class]));
        $connection = CaseKernel::get(Services::class)->connection;
        $connection->execute("CREATE TABLE {$connection->dialect()->table('contract')} (id VARCHAR(20) PRIMARY KEY, customer VARCHAR(20) NOT NULL, title VARCHAR(100) NOT NULL)");
        $connection->execute("CREATE TABLE {$connection->dialect()->table('payment')} (id VARCHAR(20) PRIMARY KEY, customer VARCHAR(20) NOT NULL, contract VARCHAR(20) NOT NULL)");
        Model::resetSlot();
        Model::setConnection($connection);

        foreach ($suite['data']['contract'] as [$customer, $id, $title]) {
            $connection->insert('contract', ['id' => $id, 'customer' => $customer, 'title' => $title]);
        }

        foreach ($suite['data']['payment'] as [$customer, $id, $contract]) {
            $connection->insert('payment', ['id' => $id, 'customer' => $customer, 'contract' => $contract]);
        }
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function request(array $step): array
    {
        CustomerScope::$customer = $step['customer'];

        return match ($step['do']) {
            'list' => ['ids' => Contract::query()->orderBy('id')->pluck('id')],
            'count' => ['count' => Contract::query()->count()],
            'get' => $this->found($step['id'], static fn (Contract $contract): array => ['title' => $contract->title]),
            'change' => $this->byId($step['id'], static function (Contract $contract) use ($step): void {
                $contract->fill($step['set'])->save();
            }, $step['set']),
            'remove' => $this->byId($step['id'], static function (Contract $contract): void {
                $contract->delete();
            }),
            'related' => $this->found($step['id'], static fn (Contract $contract): array => ['ids' => $contract->payments()->getResults()->map(static fn (Payment $payment): string => $payment->id)->all()]),
            'search' => ['ids' => $this->search($step['any'])],
            default => throw new LogicException("No operation for {$step['do']}."),
        };
    }

    /** @param callable(Contract): array<string, mixed> $answer @return array<string, mixed> */
    private function found(string $id, callable $answer): array
    {
        $contract = Contract::find($id);

        return $contract instanceof Contract ? $answer($contract) : ['error' => 'not_found'];
    }

    /**
     * The three ways to write by id: read first, by a condition, and with a model
     * that somebody read before, for another customer. One that writes is enough
     * to fail.
     *
     * @param callable(Contract): void  $write
     * @param null|array<string, mixed> $set
     *
     * @return array<string, mixed>
     */
    private function byId(string $id, callable $write, ?array $set = null): array
    {
        $byCondition = Contract::query()->where('id', $id);
        $written = $set === null ? $byCondition->delete() : $byCondition->update($set);
        $contract = Contract::find($id);

        if ($contract instanceof Contract) {
            $write($contract);
            ++$written;
        }

        $customer = CustomerScope::$customer;
        CustomerScope::$customer = 'b';
        $kept = Contract::find($id);
        CustomerScope::$customer = $customer;

        if ($kept instanceof Contract) {
            try {
                $write($kept);
            } catch (Throwable) {
                // Refused with an error, or with no row written: the next step reads the row.
            }
        }

        return $written === 0 ? ['error' => 'not_found'] : ['written' => $written];
    }

    /**
     * @param list<string> $titles
     *
     * @return list<string>
     */
    private function search(array $titles): array
    {
        $query = Contract::query()->orderBy('id');

        foreach ($titles as $title) {
            $query->orWhere('title', $title);
        }

        return $query->pluck('id');
    }
}
