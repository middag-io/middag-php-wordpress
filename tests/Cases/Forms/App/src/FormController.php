<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Forms\App\src;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\Renderer\RendererRegistry;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Ui\Shared\Enum\RenderTarget;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Answers with what the form says of itself. */
#[Csrf(disabled: true)]
#[Auth(login: false)]
final class FormController extends AbstractController
{
    public function __construct(private readonly RendererRegistry $renderers) {}

    #[Route('/enrolment', methods: ['POST'])]
    public function enrolment(EnrolmentForm $form): JsonResponse
    {
        return $this->told($form, $form->clearedFields());
    }

    #[Route('/transfer', methods: ['POST'])]
    public function transfer(TransferForm $form): JsonResponse
    {
        return $this->told($form, []);
    }

    #[Route('/condition', methods: ['POST'])]
    public function condition(ConditionForm $form): JsonResponse
    {
        return $this->told($form, []);
    }

    /** @param list<string> $cleared */
    private function told(AbstractForm $form, array $cleared): JsonResponse
    {
        return new JsonResponse([
            'ok' => $form->isSubmittedAndValid(),
            'errors' => array_keys($form->errors()),
            'values' => (object) $form->validated(),
            'cleared' => $cleared,
            'page' => $this->renderers->get(RenderTarget::Props)->render($form),
        ]);
    }
}
