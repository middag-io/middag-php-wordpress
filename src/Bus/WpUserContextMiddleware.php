<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\Framework\Bus\Context\UserContextStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Runs a received message as the user of its `UserContextStamp` (WP-010,
 * rule 11), between `failed_message_processing_middleware` and
 * `send_message`, so it applies before every handler, on a queued run and on
 * a retry from the failure transport alike.
 *
 * A message without a user runs with no user. A stamp whose id is not an
 * integer above zero, or names no WordPress user, throws
 * `UnrecoverableMessageHandlingException`: no handler runs and the Worker
 * hands the message to the official failure listener, stamp unchanged. So does
 * a stamp of a person who acted as another within a limit: WordPress has no
 * such limit to rebuild. The previous user is restored in a `finally`.
 *
 * @internal
 */
final class WpUserContextMiddleware implements MiddlewareInterface
{
    public const string ID = 'wp_user_context';

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (!$envelope->last(ReceivedStamp::class) instanceof ReceivedStamp) {
            return $stack->next()->handle($envelope, $stack);
        }

        $context = $envelope->last(UserContextStamp::class);

        if (($context?->getImpersonation()->limit ?? []) !== []) {
            // Run without the limit, the message would do more than the person was let to do.
            throw new UnrecoverableMessageHandlingException(sprintf('%s was sent by a person who acted as another, with a limit that WordPress cannot rebuild.', $envelope->getMessage()::class));
        }

        $id = $context?->getUserId();
        $userId = 0;

        if ($id !== null) {
            $userId = WpUserId::wordPressUser($id) ?? throw new UnrecoverableMessageHandlingException(sprintf(
                'The user context of %s (%s) is not a WordPress user id.',
                $envelope->getMessage()::class,
                get_debug_type($id),
            ));

            if (get_userdata($userId) === false) {
                throw new UnrecoverableMessageHandlingException(sprintf('The user %d of %s does not exist.', $userId, $envelope->getMessage()::class));
            }
        }

        $previous = wp_get_current_user()->ID;
        wp_set_current_user($userId);

        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            wp_set_current_user($previous);
        }
    }
}
