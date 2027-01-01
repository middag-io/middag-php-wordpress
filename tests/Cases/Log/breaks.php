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
    'what is secret is written' => [
        ['src/Logging/WpSecretRedactor.php', 'return $this->redactCookies($this->redactor->redact($context));', 'return $context;'],
    ],
    'the fields of the line are lost' => [
        ['src/Logging/WpErrorLogLogger.php', '$this->encodeContext($leftover),', "'{}',"],
    ],
];
