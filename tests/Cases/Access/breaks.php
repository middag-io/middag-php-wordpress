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
    'the permission of the person is not asked' => [
        ['src/Security/WpCapabilityChecker.php', '                return current_user_can($capability);', '                return true;'],
    ],
    'the sessions of a person do not end' => [
        ['src/Http/Auth/WpAuthenticator.php', '$sessions->destroy_all();', ''],
    ],
    'a route that does not say who may enter is taken' => [
        'by' => ['thePluginDoesNotStartWithARouteThatHasNoDeclaration'],
        ['src/Http/WpRestKernel.php', 'if ($requirements->source !== AccessSource::OptOut && $requirements->requirements === []) {', 'if (false) {'],
        ['src/Http/DependencyInjection/WpAccessPass.php', "if (\$requirements->source !== AccessSource::OptOut && \$requirements->requirements === []) {\n                    \$errors->add(new LogicException(sprintf(\n                        'The REST", "if (false) {\n                    \$errors->add(new LogicException(sprintf(\n                        'The REST"],
    ],
];
