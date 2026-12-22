<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit;

use ChamberOrchestra\FormBundle\ApiFormTrait;
use ChamberOrchestra\FormBundle\Exception\SubmittedFormRequiredException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ApiFormTraitTest extends TestCase
{
    public function testConvertRequestToArrayMergesJsonAndFiles(): void
    {
        $host = new class {
            use ApiFormTrait;

            public function exposeConvertRequestToArray(Request $request): array
            {
                return $this->convertRequestToArray($request);
            }
        };

        $request = Request::create(
            '/test',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            \json_encode(['payload' => ['id' => 1]], \JSON_THROW_ON_ERROR)
        );
        $file = new UploadedFile(__FILE__, 'upload.txt', test: true);
        $request->files->set('file', $file);

        $result = $host->exposeConvertRequestToArray($request);

        self::assertSame(['payload' => ['id' => 1], 'file' => $file], $result);
    }

    public function testConvertRequestToArrayUsesRequestBagForMultipartAndFilesWin(): void
    {
        $host = new class {
            use ApiFormTrait;

            public function exposeConvertRequestToArray(Request $request): array
            {
                return $this->convertRequestToArray($request);
            }
        };

        $request = Request::create('/test', 'POST', ['title' => 'T', 'a' => ['b' => '1', 'file' => 'x'], '_token' => 't']);
        $file = new UploadedFile(__FILE__, 'upload.txt', test: true);
        $request->files->set('a', ['file' => $file]);

        self::assertSame(
            ['title' => 'T', 'a' => ['b' => '1', 'file' => $file], '_token' => 't'],
            $host->exposeConvertRequestToArray($request)
        );
    }

    public function testConvertRequestToArrayThrowsOnInvalidJson(): void
    {
        $host = new class {
            use ApiFormTrait;

            public function exposeConvertRequestToArray(Request $request): array
            {
                return $this->convertRequestToArray($request);
            }
        };

        $request = Request::create(
            '/test',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{'
        );

        $this->expectException(BadRequestHttpException::class);

        $host->exposeConvertRequestToArray($request);
    }

    /** @return iterable<string, array{string}> */
    public static function scalarJsonBodies(): iterable
    {
        yield 'zero' => ['0'];
        yield 'false' => ['false'];
        yield 'null' => ['null'];
        yield 'one' => ['1'];
        yield 'string' => ['"x"'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scalarJsonBodies')]
    public function testConvertRequestToArrayRejectsScalarJsonBodies(string $body): void
    {
        $host = new class {
            use ApiFormTrait;

            public function exposeConvertRequestToArray(Request $request): array
            {
                return $this->convertRequestToArray($request);
            }
        };

        $request = Request::create('/test', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        $this->expectException(BadRequestHttpException::class);

        $host->exposeConvertRequestToArray($request);
    }

    public function testConvertRequestToArrayWithFilesOnly(): void
    {
        $host = new class {
            use ApiFormTrait;

            public function exposeConvertRequestToArray(Request $request): array
            {
                return $this->convertRequestToArray($request);
            }
        };

        $request = Request::create('/test', 'POST');
        $file = new UploadedFile(__FILE__, 'upload.txt', test: true);
        $request->files->set('file', $file);

        $result = $host->exposeConvertRequestToArray($request);

        self::assertSame(['file' => $file], $result);
    }

    public function testPatchKeepsOmittedFieldsAndAppliesExplicitNull(): void
    {
        $form = Forms::createFormFactory()->create(ApiFormTraitTestPatchForm::class, ['title' => 'old', 'body' => 'keep', 'meta' => ['a' => 'A', 'b' => 'B']], ['method' => 'PATCH']);
        $this->createHost('PATCH', '{"title":null,"meta":{"a":"new"}}')->exposeHandleApiCall($form);

        self::assertSame(['title' => null, 'body' => 'keep', 'meta' => ['a' => 'new', 'b' => 'B']], $form->getData());
    }

    public function testPostReplacesOmittedFields(): void
    {
        $form = Forms::createFormFactory()->create(ApiFormTraitTestPatchForm::class, ['title' => 'old', 'body' => 'keep', 'meta' => ['a' => 'A', 'b' => 'B']], ['method' => 'POST']);
        $this->createHost('POST', '{"title":"t"}')->exposeHandleApiCall($form);

        self::assertNull($form->getData()['body']);
    }

    /** @return iterable<string, array{string}> */
    public static function jsonTypes(): iterable
    {
        yield 'plain' => ['application/json'];
        yield 'charset' => ['application/json; charset=utf-8'];
        yield 'vnd.api' => ['application/vnd.api+json'];
        yield 'ld' => ['application/ld+json'];
        yield 'problem' => ['application/problem+json'];
        yield 'merge-patch' => ['application/merge-patch+json'];
        yield 'upper' => ['Application/VND.API+JSON; charset=UTF-8'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jsonTypes')]
    public function testJsonFamilyBodiesAreDecoded(string $type): void
    {
        $request = Request::create('/t', 'POST', [], [], [], ['CONTENT_TYPE' => $type], '{"name":"x"}');

        self::assertSame(['name' => 'x'], $this->convert($request));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jsonTypes')]
    public function testMalformedJsonFamilyBodyIsRejected(string $type): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->convert(Request::create('/t', 'POST', [], [], [], ['CONTENT_TYPE' => $type], '{'));
    }

    /** @return iterable<string, array{string}> */
    public static function unsupportedTypes(): iterable
    {
        yield 'xml' => ['application/xml'];
        yield 'text' => ['text/plain'];
        yield 'octet' => ['application/octet-stream'];
        yield 'xml suffix' => ['application/atom+xml'];
        yield 'none' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsupportedTypes')]
    public function testUnsupportedNonEmptyBodyIsRejectedNotSubmittedAsEmpty(string $type): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException::class);
        $this->convert(Request::create('/t', 'POST', [], [], [], ['CONTENT_TYPE' => $type], 'data'));
    }

    public function testEmptyBodiesAndUrlencodedAreAccepted(): void
    {
        self::assertSame([], $this->convert(Request::create('/t', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/vnd.api+json'])));
        self::assertSame([], $this->convert(Request::create('/t', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'])));
        self::assertSame(['a' => '1'], $this->convert(Request::create('/t', 'POST', ['a' => '1'])));
    }

    public function testJsonFamilyIgnoresStrayRequestBag(): void
    {
        $request = Request::create('/t', 'POST', ['a' => 'bag'], [], [], ['CONTENT_TYPE' => 'application/ld+json'], '{"a":"json"}');

        self::assertSame(['a' => 'json'], $this->convert($request));
    }

    private function convert(Request $request): array
    {
        $host = new class {
            use ApiFormTrait;

            public function exposeConvertRequestToArray(Request $request): array
            {
                return $this->convertRequestToArray($request);
            }
        };

        return $host->exposeConvertRequestToArray($request);
    }

    public function testHandleApiCallThrowsOnNullRequest(): void
    {
        $stack = new RequestStack();

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
            'request_stack' => $stack,
        });

        $host = new class($container) {
            use ApiFormTrait;

            protected \Psr\Container\ContainerInterface $container;

            public function __construct(ContainerInterface $container)
            {
                $this->container = $container;
            }

            public function exposeHandleApiCall(FormInterface|string $form): mixed
            {
                return $this->handleApiCall($form);
            }
        };

        $form = $this->createStub(FormInterface::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot handle API call without an active request.');

        $host->exposeHandleApiCall($form);
    }

    public static function wrongMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'PUT' => ['PUT'];
        yield 'DELETE' => ['DELETE'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wrongMethods')]
    public function testMutationFormWithWrongHttpMethodDoesNotInvokeCallback(string $method): void
    {
        $called = false;
        $host = $this->createHost($method);

        try {
            $host->exposeHandleApiCall(
                Forms::createFormFactory()->create(ApiFormTraitTestMutationForm::class),
                static function () use (&$called) {
                    $called = true;

                    return new Response();
                }
            );
            self::fail('Expected SubmittedFormRequiredException.');
        } catch (SubmittedFormRequiredException) {
        }

        self::assertFalse($called);
    }

    public function testMutationFormWithConfiguredMethodInvokesCallback(): void
    {
        $called = false;
        $host = $this->createHost('PATCH');

        $host->exposeHandleApiCall(
            Forms::createFormFactory()->create(ApiFormTraitTestMutationForm::class, null, ['method' => 'PATCH']),
            static function () use (&$called) {
                $called = true;

                return new Response();
            }
        );

        self::assertTrue($called);
    }

    private function createHost(string $method, string $body = '{"name":"x"}'): object
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/test', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body));
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
            'request_stack' => $stack,
        });

        return new class($container) {
            use ApiFormTrait;

            protected \Psr\Container\ContainerInterface $container;

            public function __construct(ContainerInterface $container)
            {
                $this->container = $container;
            }

            public function exposeHandleApiCall(FormInterface|string $form, ?callable $callable = null): mixed
            {
                return $this->handleApiCall($form, $callable);
            }
        };
    }
}

final class ApiFormTraitTestMutationForm extends \ChamberOrchestra\FormBundle\Type\Api\MutationForm
{
    public function buildForm(\Symfony\Component\Form\FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', \Symfony\Component\Form\Extension\Core\Type\TextType::class);
    }
}

final class ApiFormTraitTestPatchForm extends \ChamberOrchestra\FormBundle\Type\Api\MutationForm
{
    public function buildForm(\Symfony\Component\Form\FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', \Symfony\Component\Form\Extension\Core\Type\TextType::class, ['required' => false])
            ->add('body', \Symfony\Component\Form\Extension\Core\Type\TextType::class, ['required' => false])
            ->add('meta', \Symfony\Component\Form\Extension\Core\Type\FormType::class, ['compound' => true, 'required' => false])
        ;
        $builder->get('meta')->add('a', \Symfony\Component\Form\Extension\Core\Type\TextType::class, ['required' => false]);
        $builder->get('meta')->add('b', \Symfony\Component\Form\Extension\Core\Type\TextType::class, ['required' => false]);
    }
}
