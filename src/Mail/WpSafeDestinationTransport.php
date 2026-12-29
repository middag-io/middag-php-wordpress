<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Mail;

use Closure;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\WordPress\Runtime\WpEnvironment;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\ExceptionInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Keeps the e-mails of a site that is not production away from the customers.
 *
 * Where WordPress says another environment (`WP_ENVIRONMENT_TYPE`), every
 * message goes to the address of the team, the setting {@see SETTING} of the
 * plugin, and to nobody else. With no such address, or with one that is not an
 * address, nothing is sent, and the log has a line. In production, and where
 * nobody says the environment, which WordPress takes for production, the message
 * goes on as it is.
 *
 * It is around whatever transport the plugin bound. An e-mail
 * that a plugin hands straight to WordPress does not pass here.
 *
 * @internal
 */
final readonly class WpSafeDestinationTransport implements TransportInterface
{
    /** The setting with the address of the team, read by the `ConfigResolverInterface` of the plugin. */
    public const string SETTING = 'mail_safe_address';

    /** Outside the decorators of the plugin, and inside the refusal of an open transaction. */
    public const int PRIORITY = -1000;

    /**
     * @param null|Closure(): ?string $environment what WordPress says; for tests
     */
    public function __construct(
        private TransportInterface $transport,
        private ConfigResolverInterface $config,
        private LoggerInterface $logger,
        private ?Closure $environment = null,
    ) {}

    public function __toString(): string
    {
        return (string) $this->transport;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $environment = $this->environment instanceof Closure ? ($this->environment)() : WpEnvironment::hint();

        if ($environment === null || $environment === 'production') {
            return $this->transport->send($message, $envelope);
        }

        // `environment` is a key that the log keeps for itself.
        $context = ['marked_as' => $environment];

        if (!$message instanceof Email) {
            $this->logger->warning('An e-mail was not sent: the site is marked as {marked_as}, and the recipients of a message that is not an Email cannot be changed.', $context);

            return null;
        }

        $team = $this->team();

        if (!$team instanceof Address) {
            $this->logger->warning('An e-mail was not sent: the site is marked as {marked_as}, and the setting ' . self::SETTING . ' has no valid address.', $context);

            return null;
        }

        $envelope ??= Envelope::create($message);
        $copy = clone $message;
        $copy->to($team);
        $copy->getHeaders()->remove('Cc');
        $copy->getHeaders()->remove('Bcc');

        return $this->transport->send($copy, new Envelope($envelope->getSender(), [$team]));
    }

    private function team(): ?Address
    {
        $address = trim($this->config->get(self::SETTING));

        if ($address === '') {
            return null;
        }

        try {
            // `Team <team@example.org>` too.
            return Address::create($address);
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
