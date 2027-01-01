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
    'the text of a person goes into the page as it is' => [
        ['src/Http/Inertia/WpInertiaConfiguration.php', '\'">\' . $json . \'</script>\'', '\'">\' . json_encode($page, JSON_UNESCAPED_SLASHES) . \'</script>\''],
    ],
];
