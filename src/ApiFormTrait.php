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
use Symfony\Component\Form\Util\ServerParams;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * @phpstan-require-extends AbstractController
 */
trait ApiFormTrait
{
    use FormTrait;

    /**
     * Build a fresh Symfony Form with application-owned data and options, including for PATCH.
     *
     * @param class-string<\Symfony\Component\Form\FormTypeInterface<mixed>> $type
     * @param array<string,mixed>                                            $options
     */
    protected function handleApiForm(string $type, ?callable $callable = null, mixed $data = null, array $options = []): Response|ViewInterface
    {
        if (null === $this->getCurrentRequest()) {
            throw new \LogicException('Cannot handle API call without an active request.');
        }
        $form = $this->container->get('form.factory')->create($type, $data, $options);

        return $this->handleApiCall($form, $callable);
    }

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

            // the request handler is bypassed, so reproduce its post_max_size check (CSRF skips validation when exceeded)
            if ($this->createServerParams()->hasPostMaxSizeBeenExceeded()) {
                throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The request body exceeds post_max_size.');
            }

            // PATCH keeps omitted fields; POST/PUT replace the whole form
            $form->submit($this->convertRequestToArray($request), 'PATCH' !== $request->getMethod());
        } else {
            $form->handleRequest($request);
        }

        if (!$form->isSubmitted()) {
            throw $this->createSubmittedFormRequiredException($form::class);
        }

        return $this->onFormSubmitted($form, $callable);
    }

    /** Overridable seam: post_max_size is PHP_INI_PERDIR and cannot be changed at runtime. */
    protected function createServerParams(): ServerParams
    {
        return new ServerParams($this->container->get('request_stack'));
    }

    /** @return array<string, mixed> */
    private function convertRequestToArray(Request $request): array
    {
        // JSON bodies ignore the request bag (no contract for mixing); multipart/urlencoded use it.
        // Uploaded files replace body values with the same key.
        $data = $request->request->all();
        $format = $request->getContentTypeFormat();
        if ('json' === $format || 'json' === Request::getStructuredSuffixFormat($request->headers->get('CONTENT_TYPE'))) {
            $data = [];
            if ('' !== $request->getContent()) {
                try {
                    $data = $request->toArray();
                } catch (\Throwable $e) {
                    throw new BadRequestHttpException('Could not convert content into valid JSON.', $e);
                }
            }
        } elseif ('form' !== $format && '' !== $request->getContent()) {
            throw new UnsupportedMediaTypeHttpException('Unsupported request content type.');
        }

        return \array_replace_recursive($data, $request->files->all());
    }
}
