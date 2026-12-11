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
        $request->files->set('file', ['name' => 'upload.txt']);

        $result = $host->exposeConvertRequestToArray($request);

        self::assertSame(['payload' => ['id' => 1], 'file' => ['name' => 'upload.txt']], $result);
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
        $request->files->set('a', ['file' => ['name' => 'upload.txt']]);

        self::assertSame(
            ['title' => 'T', 'a' => ['b' => '1', 'file' => ['name' => 'upload.txt']], '_token' => 't'],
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
        $request->files->set('file', ['name' => 'upload.txt']);

        $result = $host->exposeConvertRequestToArray($request);

        self::assertSame(['file' => ['name' => 'upload.txt']], $result);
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

    private function createHost(string $method): object
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/test', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"name":"x"}'));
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
