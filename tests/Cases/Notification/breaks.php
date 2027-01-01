<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'the address of the team is not used' => [
        'by' => ['n54'],
        ['src/Mail/WpSafeDestinationTransport.php', 'if ($environment === null || $environment === \'production\') {', 'if ($this->team() instanceof Address || $environment === null || $environment === \'production\') {'],
    ],
    'with no address of the team the message goes to the person' => [
        'by' => ['n55', 'n56'],
        ['src/Mail/WpSafeDestinationTransport.php', 'if ($environment === null || $environment === \'production\') {', 'if (!$this->team() instanceof Address || $environment === null || $environment === \'production\') {'],
    ],
    'nothing is sent' => [
        ['src/Mail/WpMailTransport.php', '$sent = wp_mail($to, (string) $email->getSubject(), $html ?? $text ?? \'\', $headers, $attachments);', '$sent = true;'],
    ],
];
