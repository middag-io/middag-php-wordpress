<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Validation\App\src;

use DateTimeInterface;
use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/** Answers with what the code received. */
#[AsController]
#[Csrf(disabled: true)]
#[Auth(login: false)]
final class InputController
{
    private const array STRICT = ['allow_extra_attributes' => false];

    #[Route('/event/person', methods: ['POST'])]
    public function personOfAnotherSystem(#[MapRequestPayload] Person $person): JsonResponse
    {
        return $this->received($person);
    }

    #[Route('/json/person', methods: ['POST'])]
    public function person(#[MapRequestPayload(serializationContext: self::STRICT)] Person $person): JsonResponse
    {
        return $this->received($person);
    }

    #[Route('/json/contract', methods: ['POST'])]
    public function contract(#[MapRequestPayload(serializationContext: self::STRICT)] Contract $contract): JsonResponse
    {
        return $this->received($contract);
    }

    #[Route('/form/person', methods: ['POST'])]
    public function personForm(PersonForm $form): JsonResponse
    {
        return $this->submitted($form);
    }

    #[Route('/form/contract', methods: ['POST'])]
    public function contractForm(ContractForm $form): JsonResponse
    {
        return $this->submitted($form);
    }

    private function received(object $input): JsonResponse
    {
        return new JsonResponse(['value' => (object) array_map(
            static fn (mixed $value): mixed => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value,
            get_object_vars($input),
        )]);
    }

    private function submitted(AbstractForm $form): JsonResponse
    {
        return $form->isSubmittedAndValid()
            ? new JsonResponse(['value' => (object) $form->validated()])
            : new JsonResponse(['errors' => $form->errors()], 422);
    }
}
