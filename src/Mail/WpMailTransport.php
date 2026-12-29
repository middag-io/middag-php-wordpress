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

use Middag\Framework\Mail\RefusedRecipientsException;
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
use Throwable;
use WP_Error;

/**
 * The WordPress mail transport (WP-012, "Mail"): one `wp_mail()` call per
 * message, under Symfony's `Mailer`.
 *
 * The framework's checks run first (an `Email`, every envelope recipient in
 * To, Cc or Bcc, no CR or LF in a header). This transport then refuses, before
 * `wp_mail()` is called, an inline part, an attachment that is not readable or
 * whose path has `..` or a NUL byte, more than one From address, an address
 * that `wp_mail()` would split or reparse, a From display name with `<`, `>`
 * or `"`, a `Return-Path` or `Resent-*` header, and a `Sender` or envelope
 * sender that differs from the From address, because `wp_mail()` cannot
 * honour any of them on every supported core.
 *
 * The text of a failure says what went wrong and never an address, a display
 * name or the subject: it ends in a log.
 *
 * When `wp_mail()` fails, the exception is a {@see RefusedRecipientsException}:
 * `refused` has the recipients that the text of the failure names, which is all
 * that WordPress says, and `unknown` has the others, who may have received it.
 *
 * WordPress keeps one PHPMailer for the whole process. When a message of this
 * transport fails, the SMTP connection of that PHPMailer is closed, so the next
 * message of the process does not go into one that stopped in the middle.
 *
 * This transport sends no part of a message, and every hook it adds for the call is removed in a
 * `finally`.
 *
 * @api
 */
final class WpMailTransport extends AbstractHostTransport
{
    /**
     * A character `wp_mail()` splits a header on, or that only a quoted local
     * part or a domain literal can carry: a comma, a quote, a bracket, a
     * parenthesis, an angle bracket, a semicolon, a backslash, whitespace or a
     * control character.
     */
    private const string UNSAFE_ADDRESS = '/[,"\[\]()<>;\\\\\x00-\x20\x7F\p{Z}]/u';

    /** An address inside a text: up to what cannot be in one, so a longer address is never read as a shorter one. */
    private const string ADDRESS = '/[^\s<>()\[\],;:"]+@[^\s<>()\[\],;:"\']+/';

    /**
     * The header names the transport hands to `wp_mail()`: letters, digits and
     * hyphens. Symfony accepts any of `!` to `~` (a `:` too), and `wp_mail()`
     * splits each line on its first `:`, so a name such as `Bcc:x` would be
     * read as a Bcc header.
     */
    private const string SAFE_HEADER_NAME = '/^[A-Za-z0-9-]+$/D';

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
        $this->assertAddresses($email);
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
        $isMailerUsed = false;

        $markMailer = static function () use (&$isMailerUsed): void {
            $isMailerUsed = true;
        };
        $captureFailure = static function (WP_Error $error) use (&$failure): void {
            $failure = $error;
        };
        $altBody = static function (object $mailer) use ($html, $text): void {
            if ($html !== null && $text !== null && property_exists($mailer, 'Body') && property_exists($mailer, 'AltBody') && $mailer->Body === $html) {
                $mailer->AltBody = $text;
            }
        };

        try {
            $attachments = $this->attachmentFiles($parts, $temporary);

            HookSupport::addAction('wp_mail_failed', $captureFailure);
            HookSupport::addAction('phpmailer_init', $markMailer);
            if ($html !== null && $text !== null) {
                HookSupport::addAction('phpmailer_init', $altBody);
            }

            try {
                $sent = wp_mail($to, (string) $email->getSubject(), $html ?? $text ?? '', $headers, $attachments);
            } finally {
                HookSupport::removeAction('wp_mail_failed', $captureFailure);
                HookSupport::removeAction('phpmailer_init', $markMailer);

                // A send that WordPress did not make by PHPMailer has no connection of it.
                if (!$sent && $isMailerUsed) {
                    $this->closeConnection($GLOBALS['phpmailer'] ?? null);
                }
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
            $reason = $failure instanceof WP_Error ? $failure->get_error_message() : 'wp_mail() returned false';

            $refused = $this->refused($reason, $envelope);

            throw new RefusedRecipientsException(
                $refused,
                unknown: array_values(array_filter($envelope->getRecipients(), static fn (Address $recipient): bool => !\in_array($recipient, $refused, true))),
                reason: 'wp_mail() could not send the message: ' . $this->withoutPersonalData($reason, $email),
            );
        }
    }

    /**
     * Closes the SMTP connection of PHPMailer, and changes no setting of it. Not by
     * its `smtpClose()`, which says goodbye first: a server that does not answer
     * would make the request wait its whole limit once more. A mailer of the host
     * that is not a PHPMailer, or one that does not send by SMTP, is left alone.
     */
    private function closeConnection(mixed $mailer): void
    {
        if (!\is_object($mailer) || ($mailer->Mailer ?? null) !== 'smtp' || !method_exists($mailer, 'getSMTPInstance')) {
            return;
        }

        try {
            $connection = $mailer->getSMTPInstance();

            if (\is_object($connection) && method_exists($connection, 'close')) {
                $connection->close();
            }
        } catch (Throwable) {
            // The mailer may be a class of the host. Who sent hears why the message failed, and not this.
        }
    }

    /**
     * `wp_mail()` splits To, Cc, Bcc and Reply-To on every comma and ignores
     * quoting (`pluggable.php:367-374`), so an address with a quoted local part
     * or a domain literal (`"x,eve@evil.test,y"@example.com`) would add a
     * recipient beyond the envelope and drop the approved one. Every address
     * of From, To, Cc, Bcc and Reply-To is refused when it holds such a
     * character. `wp_mail()` keeps the last From line while the sender check
     * reads the first, so more than one From address is refused too.
     *
     * @throws TransportException when an address cannot be sent safely
     */
    private function assertAddresses(Email $email): void
    {
        if (\count($email->getFrom()) > 1) {
            throw new TransportException('wp_mail() sends one From address: the message has more than one.');
        }

        foreach (['From' => $email->getFrom(), 'To' => $email->getTo(), 'Cc' => $email->getCc(), 'Bcc' => $email->getBcc(), 'Reply-To' => $email->getReplyTo()] as $header => $addresses) {
            foreach ($addresses as $address) {
                if (preg_match(self::UNSAFE_ADDRESS, $address->getAddress()) !== 0) {
                    throw new TransportException(sprintf('An address of %s contains a character that wp_mail() would read as a second address or cannot parse.', $header));
                }
            }
        }
    }

    /**
     * The recipients that the text of the failure names. WordPress says nothing
     * else about who was refused, and the message may have reached the others:
     * PHPMailer sends to who the server accepted, and only then fails.
     *
     * @return list<Address>
     */
    private function refused(string $reason, Envelope $envelope): array
    {
        // An apostrophe is part of an address, and a quote around it too: both ways are read.
        preg_match_all(self::ADDRESS, strtolower($reason), $found);
        $named = array_map(static fn (string $address): string => rtrim($address, '.'), $found[0]);
        $named = [...$named, ...array_map(static fn (string $address): string => ltrim($address, "'"), $named)];
        $sender = strtolower($envelope->getSender()->getAddress());

        return array_values(array_filter($envelope->getRecipients(), static function (Address $recipient) use ($named, $sender): bool {
            $address = strtolower($recipient->getAddress());

            // A text that names the sender may be about the sender.
            return $address !== $sender && \in_array($address, $named, true);
        }));
    }

    /**
     * What WordPress or the mailer says about a failure may repeat an address
     * or the subject, and the text of an exception ends in a log.
     */
    private function withoutPersonalData(string $reason, Email $email): string
    {
        // The addresses first: a name or the subject may be a piece of one.
        $reason = (string) preg_replace(self::ADDRESS, '[address]', $reason);
        $hidden = [[trim((string) $email->getSubject()), '[subject]']];

        foreach ([...$email->getFrom(), ...$email->getTo(), ...$email->getCc(), ...$email->getBcc(), ...$email->getReplyTo()] as $address) {
            $hidden[] = [trim($address->getName()), '[name]'];
        }

        // The longest first, so a short one does not leave a piece of another.
        usort($hidden, static fn (array $a, array $b): int => \strlen($b[0]) <=> \strlen($a[0]));

        foreach ($hidden as [$text, $label]) {
            if ($text !== '') {
                $reason = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($text, '/') . '(?![\p{L}\p{N}])/iu', $label, $reason) ?? str_ireplace($text, $label, $reason);
            }
        }

        return $reason;
    }

    private function assertSender(Email $email, Envelope $envelope, ?Address $from): void
    {
        $fromAddress = $from instanceof Address ? strtolower($from->getAddress()) : null;

        foreach ([$email->getSender(), $envelope->getSender()] as $sender) {
            if ($sender instanceof Address && strtolower($sender->getAddress()) !== $fromAddress) {
                throw new TransportException('wp_mail() has no return-path: the sender must be the From address.');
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
     * `$temporary` so the caller deletes it, also on failure. Two parts with
     * one file name are refused: a refusal is better than a silent drop.
     *
     * @param list<DataPart> $parts
     * @param list<string>   $temporary
     *
     * @return array<string, string>
     *
     * @throws TransportException when two attachments share a file name, or a part cannot be written
     */
    private function attachmentFiles(array $parts, array &$temporary): array
    {
        $files = [];

        foreach ($parts as $index => $part) {
            $name = $part->getFilename() ?? 'attachment-' . $index;

            // wp_mail() keys the attachments by file name: a second one with
            // the same name would replace the first without a word.
            if (isset($files[$name])) {
                throw new TransportException(sprintf('Two attachments are named "%s": wp_mail() takes attachments keyed by file name and would send only one.', addcslashes($name, "\0..\37\177")));
            }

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
     * Every line is one header: the name is checked against
     * `SAFE_HEADER_NAME` before anything else, so `wp_mail()` splits it where
     * the transport did, and a value holds no CR, LF or NUL once encoded
     * (Symfony folds a long encoded value over several lines).
     *
     * @return list<string>
     *
     * @throws TransportException when a header cannot be sent as one line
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
            if (preg_match(self::SAFE_HEADER_NAME, $header->getName()) !== 1) {
                throw new TransportException(sprintf('wp_mail() cannot send the header "%s": a header name holds only letters, digits and hyphens, and wp_mail() reads a name up to its first ":".', addcslashes($header->getName(), "\0..\37\177")));
            }

            $name = strtolower($header->getName());
            if ($name === 'return-path' || str_starts_with($name, 'resent-')) {
                throw new TransportException(sprintf('wp_mail() cannot send the %s header: a sendmail -t delivery may take the return path or the recipients from it.', $header->getName()));
            }

            if (\in_array($name, self::OWN_HEADERS, true)) {
                continue;
            }

            $value = $header->getBodyAsString();
            if (strpbrk($value, "\r\n\0") !== false) {
                throw new TransportException(sprintf('wp_mail() cannot send the %s header: its encoded value spans more than one line, which wp_mail() drops or could read as a new header.', $header->getName()));
            }

            $lines[] = $header->getName() . ': ' . $value;
        }

        return $lines;
    }

    /**
     * An address as one RFC 5322 mailbox: the display name in a quoted string,
     * with an inner quote or backslash escaped. `wp_mail()` splits Reply-To,
     * Cc and Bcc on every comma and ignores quoting (`pluggable.php:367-374`),
     * so a comma in one of those names would add a recipient beyond the
     * envelope: it is refused. `wp_mail()` reads the From name up to the
     * first `<` and strips every `"` (`pluggable.php:330-341`), so `<`, `>` and
     * `"` in the From name are refused. CR, LF and NUL have no safe encoding
     * and are refused in every name.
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

        if ($header === 'From' && strpbrk($displayName, '<>"') !== false) {
            throw new TransportException('The From display name contains <, > or ", which wp_mail() cannot parse in the From header.');
        }

        if ($header !== 'From' && str_contains($displayName, ',')) {
            throw new TransportException(sprintf('A display name of %s contains a comma, which wp_mail() would read as a second address.', $header));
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
