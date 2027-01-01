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
    'the id of a stranger is the one of the request' => [
        'by' => ['o03', 'o04'],
        ['src/Http/WpRequestIdListener.php', '$this->requestId->set(WpRequestId::current(),', '$this->requestId->set(RequestId::isValid($event->getRequest()->headers->get(RequestId::HEADER)) ? $event->getRequest()->headers->get(RequestId::HEADER) : WpRequestId::current(),'],
    ],
    'nothing is said at the start' => [
        'by' => ['o17'],
        ['src/Runtime/WpKernel.php', 'if ($reports instanceof ErrorReports) {
            $reports->warnWithoutDestination();', 'if (false) {
            $reports->warnWithoutDestination();'],
    ],
];
