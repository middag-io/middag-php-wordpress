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
    'nobody is told of a key that no language has' => [
        'by' => ['l03'],
        ['src/Translation/WpTranslator.php', '$this->missing->nowhere($id, $domain ?? \'messages\', $locale ?? $this->getLocale());', ''],
    ],
    'another translator is made, which writes no value' => [
        'by' => ['l04', 'l05', 'l06', 'l07'],
        ['src/Translation/WpTranslator.php', 'return strtr($translated, $this->replacements($parameters));', 'return $translated;'],
    ],
];
