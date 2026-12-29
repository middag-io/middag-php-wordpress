<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'WordPress is not asked to send' => [
        ['src/Mail/WpMailTransport.php', '$sent = wp_mail($to, (string) $email->getSubject(), $html ?? $text ?? \'\', $headers, $attachments);', '$sent = true;'],
    ],
];
