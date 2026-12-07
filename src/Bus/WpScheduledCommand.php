<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

/**
 * One recurring declaration as WordPress runs it (WP-010, rule 23). The hook
 * is `<component>_recurring_<hash>`, `hash` the first 8 hex of the
 * fingerprint, so each declaration is its own hook.
 *
 * @api
 */
final readonly class WpScheduledCommand
{
    /**
     * @param class-string $commandClass
     */
    public function __construct(
        public string $hook,
        public string $hash,
        public WpScheduleTarget $target,
        public string $commandClass,
        public string $fingerprint,
        public ?string $cron = null,
        public ?int $intervalSeconds = null,
        public ?string $every = null,
        public ?string $intervalKey = null,
    ) {}

    /**
     * The scalar form the container compiles.
     *
     * @return array{hook: string, hash: string, target: string, commandClass: class-string, fingerprint: string, cron: ?string, intervalSeconds: ?int, every: ?string, intervalKey: ?string}
     */
    public function toArray(): array
    {
        return [
            'hook' => $this->hook,
            'hash' => $this->hash,
            'target' => $this->target->value,
            'commandClass' => $this->commandClass,
            'fingerprint' => $this->fingerprint,
            'cron' => $this->cron,
            'intervalSeconds' => $this->intervalSeconds,
            'every' => $this->every,
            'intervalKey' => $this->intervalKey,
        ];
    }

    /**
     * @param array{hook: string, hash: string, target: string, commandClass: class-string, fingerprint: string, cron: ?string, intervalSeconds: ?int, every: ?string, intervalKey: ?string} $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            $row['hook'],
            $row['hash'],
            WpScheduleTarget::from($row['target']),
            $row['commandClass'],
            $row['fingerprint'],
            $row['cron'],
            $row['intervalSeconds'],
            $row['every'],
            $row['intervalKey'],
        );
    }
}
