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

use Middag\Framework\Mail\Transport\AbstractHostTransport;
use Middag\WordPress\Support\HookSupport;
use ReflectionProperty;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Mime\Part\TextPart;
use WP_Error;

/**
 * The WordPress mail transport (WP-012, "Mail"): one `wp_mail()` call per
 * message, under Symfony's `Mailer`.
 *
 * The framework's checks run first (an `Email`, every envelope recipient in
 * To, Cc or Bcc, no CR or LF in a header). This transport then refuses, before
 * `wp_mail()` is called, an inline part, an attachment that is not readable or
 * whose path has `..` or a NUL byte, and a `Sender` or envelope sender that
 * differs from the From address, because `wp_mail()` cannot honour any of
 * them on every supported core.
 *
 * Nothing is partly sent, and every hook it adds for the call is removed in a
 * `finally`.
 *
 * @api
 */
final class WpMailTransport extends AbstractHostTransport
{
    /** Headers `wp_mail()` writes itself, or the transport writes from the `Email`. */
    private const array OWN_HEADERS = [
        'to', 'subject', 'date', 'message-id', 'mime-version', 'content-type', 'content-transfer-encoding',
        'from', 'reply-to', 'cc', 'bcc', 'sender',
    ];

    public function __toString(): string
    {
        return 'wordpress://wp_mail';
    }

    /**
     * `wp_mail()` takes To, Cc and Bcc.
     *
     * @return list<Address>
     */
    protected function acceptedRecipients(Email $email): array
    {
        return array_values([...$email->getTo(), ...$email->getCc(), ...$email->getBcc()]);
    }

    protected function deliver(Email $email, Envelope $envelope): void
    {
        $from = $email->getFrom()[0] ?? null;
        $this->assertSender($email, $envelope, $from);

        $parts = $this->attachmentParts($email);
        $html = $this->bodyOf($email->getHtmlBody());
        $text = $this->bodyOf($email->getTextBody());
        $headers = $this->headerLines($email, $html !== null);
        $to = array_map(static fn (Address $address): string => $address->toString(), $email->getTo());
        $temporary = [];
        $failure = null;
        $sent = false;

        $captureFailure = static function (WP_Error $error) use (&$failure): void {
            $failure = $error;
        };
        $altBody = static function (object $mailer) use ($html, $text): void {
            if ($html !== null && $text !== null && property_exists($mailer, 'Body') && $mailer->Body === $html) {
                $mailer->AltBody = $text;
            }
        };

        try {
            $attachments = $this->attachmentFiles($parts, $temporary);

            HookSupport::addAction('wp_mail_failed', $captureFailure);
            if ($html !== null && $text !== null) {
                HookSupport::addAction('phpmailer_init', $altBody);
            }

            try {
                $sent = wp_mail($to, (string) $email->getSubject(), $html ?? $text ?? '', $headers, $attachments);
            } finally {
                HookSupport::removeAction('wp_mail_failed', $captureFailure);
                HookSupport::removeAction('phpmailer_init', $altBody);
            }
        } finally {
            foreach ($temporary as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        if (!$sent) {
            $recipients = implode(', ', array_map(static fn (Address $address): string => $address->getAddress(), $envelope->getRecipients()));
            $reason = $failure instanceof WP_Error ? $failure->get_error_message() : 'wp_mail() returned false';

            throw new TransportException(sprintf('wp_mail() could not send the message to %s: %s', $recipients, $reason));
        }
    }

    private function assertSender(Email $email, Envelope $envelope, ?Address $from): void
    {
        $fromAddress = $from instanceof Address ? strtolower($from->getAddress()) : null;

        foreach ([$email->getSender(), $envelope->getSender()] as $sender) {
            if ($sender instanceof Address && strtolower($sender->getAddress()) !== $fromAddress) {
                throw new TransportException(sprintf('wp_mail() has no return-path: the sender "%s" must be the From address.', $sender->getAddress()));
            }
        }
    }

    /**
     * @return list<DataPart>
     */
    private function attachmentParts(Email $email): array
    {
        $parts = [];

        foreach ($email->getAttachments() as $part) {
            if ($part->getDisposition() === 'inline') {
                throw new TransportException(sprintf('wp_mail() cannot send the inline part "%s" on every supported core.', (string) $part->getFilename()));
            }

            $file = $this->fileOf($part);

            if ($file instanceof File) {
                $path = $file->getPath();

                if (str_contains($path, '..') || str_contains($path, "\0") || !is_file($path) || !is_readable($path)) {
                    throw new TransportException(sprintf('The attachment "%s" is not a readable file.', (string) $part->getFilename()));
                }
            }

            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * The attachments as `wp_mail()` takes them: file name => path. A part
     * whose body is in memory is written to a temporary file, listed in
     * `$temporary` so the caller deletes it, also on failure.
     *
     * @param list<DataPart> $parts
     * @param list<string>   $temporary
     *
     * @return array<string, string>
     */
    private function attachmentFiles(array $parts, array &$temporary): array
    {
        $files = [];

        foreach ($parts as $index => $part) {
            $name = $part->getFilename() ?? 'attachment-' . $index;
            $file = $this->fileOf($part);

            if ($file instanceof File) {
                $files[$name] = $file->getPath();

                continue;
            }

            if (!\function_exists('wp_tempnam') && \defined('ABSPATH')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }

            $path = wp_tempnam($name, get_temp_dir());
            $temporary[] = $path;

            if (file_put_contents($path, $part->getBody()) === false) {
                throw new TransportException(sprintf('The attachment "%s" could not be written to a temporary file.', $name));
            }

            $files[$name] = $path;
        }

        return $files;
    }

    /**
     * Symfony keeps the file of a part private; the transport reads it to send
     * the part by path.
     */
    private function fileOf(DataPart $part): ?File
    {
        $body = (new ReflectionProperty(TextPart::class, 'body'))->getValue($part);

        return $body instanceof File ? $body : null;
    }

    /**
     * @return list<string>
     */
    private function headerLines(Email $email, bool $html): array
    {
        $lines = [$html ? 'Content-Type: text/html; charset=UTF-8' : 'Content-Type: text/plain; charset=UTF-8'];

        foreach (['From' => $email->getFrom(), 'Reply-To' => $email->getReplyTo(), 'Cc' => $email->getCc(), 'Bcc' => $email->getBcc()] as $name => $addresses) {
            foreach ($addresses as $address) {
                $lines[] = $name . ': ' . $this->formatAddress($name, $address);
            }
        }

        foreach ($email->getHeaders()->all() as $header) {
            if (!\in_array(strtolower($header->getName()), self::OWN_HEADERS, true)) {
                $lines[] = $header->getName() . ': ' . $header->getBodyAsString();
            }
        }

        return $lines;
    }

    /**
     * An address as one RFC 5322 mailbox: the display name in a quoted string,
     * with an inner quote or backslash escaped. `wp_mail()` splits Reply-To,
     * Cc and Bcc on every comma and ignores quoting (`pluggable.php:367-374`),
     * so a comma in one of those names would add a recipient beyond the
     * envelope: it is refused. CR, LF and NUL have no safe encoding and are
     * refused in every name.
     *
     * @throws TransportException when the display name cannot be sent safely
     */
    private function formatAddress(string $header, Address $address): string
    {
        $displayName = $address->getName();

        if ($displayName === '') {
            return $address->getAddress();
        }

        if (strpbrk($displayName, "\r\n\0") !== false) {
            throw new TransportException(sprintf('The %s display name must not contain CR, LF or NUL.', $header));
        }

        if ($header !== 'From' && str_contains($displayName, ',')) {
            throw new TransportException(sprintf('The %s display name "%s" contains a comma, which wp_mail() would read as a second address.', $header, $displayName));
        }

        return '"' . addcslashes($displayName, '"\\') . '" <' . $address->getAddress() . '>';
    }

    /**
     * @param null|resource|string $body
     */
    private function bodyOf(mixed $body): ?string
    {
        if (\is_resource($body)) {
            return (string) stream_get_contents($body);
        }

        return \is_string($body) ? $body : null;
    }
}
