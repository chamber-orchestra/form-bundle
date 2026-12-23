<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FormBundle\EventListener;

use ChamberOrchestra\FormBundle\Attribute\ApiPayload;
use ChamberOrchestra\FormBundle\Attribute\ApiQuery;
use ChamberOrchestra\FormBundle\View\ValidationFailedView;
use ChamberOrchestra\FormBundle\View\ViolationView;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Form\Util\ServerParams;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Run after controller access checks and immediately before the standard payload listener. */
#[AsEventListener(event: ControllerArgumentsEvent::class, priority: -10099)]
final readonly class ApiInputListener
{
    public function __construct(
        #[AutowireLocator([
            'resolver' => new Autowire(service: 'argument_resolver.request_payload'),
            'validator' => '?'.ValidatorInterface::class,
        ])]
        private ContainerInterface $services,
    ) {
    }

    public function __invoke(ControllerArgumentsEvent $event): void
    {
        $arguments = $event->getArguments();
        $changed = false;
        foreach ($arguments as $i => $mapping) {
            if (!$mapping instanceof ApiPayload && !$mapping instanceof ApiQuery) {
                continue;
            }
            if (!$this->services->has('validator')) {
                throw new \LogicException('API input mapping requires Symfony validation.');
            }
            if ($mapping->metadata->isVariadic() || !\class_exists($mapping->metadata->getType() ?? '')) {
                throw new \LogicException('API input mapping requires one concrete DTO per argument.');
            }

            // Map only the opted-in argument. Leave any ordinary Symfony mappings untouched.
            $request = $mapping instanceof ApiPayload ? $this->jsonRequest($event->getRequest()) : $event->getRequest();
            if ($request === $event->getRequest()) {
                $input = clone $event;
                $input->setArguments([$mapping]);
            } else {
                $input = new ControllerArgumentsEvent(
                    $event->getKernel(),
                    $event->getController(),
                    [$mapping],
                    $request,
                    $event->getRequestType(),
                );
            }
            /** @var RequestPayloadValueResolver $resolver */
            $resolver = $this->services->get('resolver');
            try {
                $resolver->onKernelControllerArguments($input);
                $arguments[$i] = $input->getArguments()[0];
                $changed = true;
                continue;
            } catch (ExtraAttributesException $error) {
                $violations = self::fieldErrors($error->getExtraAttributes(), 'This attribute was not expected.');
            } catch (MissingConstructorArgumentsException $error) {
                $violations = self::fieldErrors($error->getMissingConstructorArguments(), 'This field is required.');
            } catch (HttpExceptionInterface $error) {
                if (422 !== $error->getStatusCode()) {
                    throw $error;
                }
                $violations = [];
                $failure = $error->getPrevious();
                if ($failure instanceof ValidationFailedException) {
                    foreach ($failure->getViolations() as $violation) {
                        $code = $violation->getCode();
                        $message = (string) $violation->getMessage();
                        // Serializer errors may include PHP class names or internal exception details.
                        if (null === $violation->getConstraint() && ('' === $violation->getPropertyPath() || \str_contains($message, '\\'))) {
                            $message = 'Invalid input.';
                        }
                        $violations[] = self::fieldError($violation->getPropertyPath(), $message, null === $code ? null : 'urn:uuid:'.$code);
                    }
                }
            }
            $view = new ValidationFailedView($violations ?: [self::fieldError('', 'Invalid input.')]);
            $event->setArguments([]);
            $event->setController(static fn (): ValidationFailedView => $view, $event->getAttributes('*'));

            return;
        }

        if ($changed) {
            $event->setArguments($arguments);
        }
    }

    private function jsonRequest(Request $request): Request
    {
        $max = new ServerParams()->getPostMaxSize();
        if ($max > 0 && (int) $request->headers->get('Content-Length') > $max) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The request body exceeds post_max_size.');
        }
        if ('json' !== $request->getContentTypeFormat() && 'json' !== Request::getStructuredSuffixFormat($request->headers->get('Content-Type'))) {
            throw new UnsupportedMediaTypeHttpException('Expected JSON.');
        }
        $body = $request->getContent();
        if ($max > 0 && \strlen($body) > $max) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The request body exceeds post_max_size.');
        }
        if ('{' !== ($body[\strspn($body, " \r\n\t")] ?? null)) {
            throw new BadRequestHttpException('Expected a JSON object.');
        }
        if ('json' === $request->getContentTypeFormat() && !$request->request->count() && !$request->files->count()) {
            return $request;
        }

        // The standard resolver prefers a populated form bag. A JSON endpoint must read only the body.
        $json = $request->duplicate(request: [], files: []);
        $json->headers->set('Content-Type', 'application/json');

        return $json;
    }

    /**
     * @param string[] $names
     *
     * @return list<ViolationView>
     */
    private static function fieldErrors(array $names, string $message): array
    {
        $out = [];
        foreach (\array_slice($names, 0, 50) as $name) {
            $out[] = self::fieldError(\ltrim($name, '$'), $message);
        }

        return $out;
    }

    private static function fieldError(string $path, string $message, ?string $type = null): ViolationView
    {
        $path = \trim(\str_replace(['[', ']'], ['.', ''], $path), '.');

        return new ViolationView(\str_replace('.', '_', $path), $message, [], $path, $type);
    }
}
