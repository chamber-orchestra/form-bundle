<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FormBundle;

use ChamberOrchestra\FormBundle\Type\Api\MutationForm;
use ChamberOrchestra\ViewBundle\View\ViewInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @phpstan-require-extends AbstractController
 */
trait ApiFormTrait
{
    use FormTrait;

    protected function handleApiCall(FormInterface|string $form, ?callable $callable = null): Response|ViewInterface
    {
        $request = $this->getCurrentRequest();
        if (null === $request) {
            throw new \LogicException('Cannot handle API call without an active request.');
        }

        if (!$form instanceof FormInterface && \is_string($form)) {
            $form = $this->container->get('form.factory')->create($form);
        }

        if ($form->getConfig()->getType()->getInnerType() instanceof MutationForm) {
            // unlike handleRequest(), submit() does not look at the HTTP method: enforce the configured one
            if ($form->getConfig()->getMethod() !== $request->getMethod()) {
                throw $this->createSubmittedFormRequiredException($form::class);
            }

            $form->submit($this->convertRequestToArray($request));
        } else {
            $form->handleRequest($request);
        }

        if (!$form->isSubmitted()) {
            throw $this->createSubmittedFormRequiredException($form::class);
        }

        return $this->onFormSubmitted($form, $callable);
    }

    /** @return array<string, mixed> */
    private function convertRequestToArray(Request $request): array
    {
        // JSON bodies ignore the request bag (no contract for mixing); multipart/urlencoded use it.
        // Uploaded files replace body values with the same key.
        $data = $request->request->all();
        if ('json' === $request->getContentTypeFormat()) {
            $data = [];
            if ($request->getContent()) {
                try {
                    $data = $request->toArray();
                } catch (\Throwable $e) {
                    throw new BadRequestHttpException('Could not convert content into valid JSON.', $e);
                }
            }
        }

        return \array_replace_recursive($data, $request->files->all());
    }
}
