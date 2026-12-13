<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\FormBundle\ApiFormTrait;
use ChamberOrchestra\FormBundle\Exception\SubmittedFormRequiredException;
use ChamberOrchestra\FormBundle\Type\Api\MutationForm;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\Util\ServerParams;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;
use Symfony\Component\Validator\Validation;

final class ApiMultipartCsrfTest extends TestCase
{
    private CsrfTokenManager $tokens;
    /** @var array<string, mixed>|null */
    private ?array $received = null;
    private string $file;
    private ?string $postMaxSize = null;

    protected function setUp(): void
    {
        $storage = new class implements TokenStorageInterface {
            /** @var array<string, string> */
            private array $data = [];

            public function getToken(string $tokenId): string
            {
                return $this->data[$tokenId] ?? throw new \Symfony\Component\Security\Csrf\Exception\TokenNotFoundException();
            }

            public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
            {
                $this->data[$tokenId] = $token;
            }

            public function removeToken(string $tokenId): ?string
            {
                $old = $this->data[$tokenId] ?? null;
                unset($this->data[$tokenId]);

                return $old;
            }

            public function hasToken(string $tokenId): bool
            {
                return isset($this->data[$tokenId]);
            }
        };
        $this->tokens = new CsrfTokenManager(new UriSafeTokenGenerator(), $storage);
        $this->file = \tempnam(\sys_get_temp_dir(), 'mp');
        \file_put_contents($this->file, 'hello');
    }

    protected function tearDown(): void
    {
        @\unlink($this->file);
    }

    public function testMultipartTextNestedFileAndValidTokenInvokeCallback(): void
    {
        $request = $this->multipart(['title' => 'T', 'address' => ['city' => 'Oslo'], '_token' => $this->token()]);

        $this->call($request);

        self::assertNotNull($this->received);
        self::assertSame('T', $this->received['title']);
        self::assertSame('Oslo', $this->received['address']['city']);
        self::assertInstanceOf(UploadedFile::class, $this->received['doc']);
    }

    public function testMultipartInvalidOrMissingTokenDoesNotInvokeCallback(): void
    {
        $this->call($this->multipart(['title' => 'T', '_token' => 'bad']));
        self::assertNull($this->received);

        $this->call($this->multipart(['title' => 'T']));
        self::assertNull($this->received);
    }

    public function testJsonWithTokenAndFiles(): void
    {
        $body = \json_encode(['title' => 'J', 'address' => ['city' => 'Rome'], '_token' => $this->token()], \JSON_THROW_ON_ERROR);
        $request = Request::create('/t', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $request->files->set('doc', new UploadedFile($this->file, 'a.txt', null, null, true));

        $this->call($request);

        self::assertSame('J', $this->received['title'] ?? null);
        self::assertInstanceOf(UploadedFile::class, $this->received['doc']);
    }

    public function testJsonIgnoresStrayRequestBagFields(): void
    {
        $body = \json_encode(['title' => 'J', '_token' => $this->token()], \JSON_THROW_ON_ERROR);
        $request = Request::create('/t', 'POST', ['title' => 'BAG'], [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        $this->call($request);

        self::assertSame('J', $this->received['title'] ?? null);
    }

    public function testFilesOnlyStillWorksWithoutCsrf(): void
    {
        $request = Request::create('/t', 'POST', [], [], ['doc' => new UploadedFile($this->file, 'a.txt', null, null, true)]);

        $this->call($request, false);

        self::assertInstanceOf(UploadedFile::class, $this->received['doc'] ?? null);
    }

    public function testFileReplacesConflictingBodyValue(): void
    {
        $request = $this->multipart(['title' => 'T', 'doc' => 'text-in-body', '_token' => $this->token()]);

        $this->call($request);

        self::assertInstanceOf(UploadedFile::class, $this->received['doc']);
    }

    public function testWrongMethodDoesNotInvokeCallback(): void
    {
        $request = $this->multipart(['title' => 'T', '_token' => $this->token()], 'PUT');

        try {
            $this->call($request);
            self::fail('Expected SubmittedFormRequiredException.');
        } catch (SubmittedFormRequiredException) {
        }

        self::assertNull($this->received);
    }

    public function testOversizedPostWithoutTokenIsRejectedWithoutCallback(): void
    {
        $this->setPostMaxSize('1K');
        try {
            foreach ([true, false] as $withToken) {
                $post = ['title' => 'T'] + ($withToken ? ['_token' => $this->token()] : []);
                $request = Request::create('/t', 'POST', $post, [], [], ['CONTENT_TYPE' => 'multipart/form-data', 'CONTENT_LENGTH' => 5000]);
                try {
                    $this->call($request);
                    self::fail('Expected 413.');
                } catch (HttpException $e) {
                    self::assertSame(413, $e->getStatusCode());
                }
                self::assertNull($this->received);
            }
        } finally {
            $this->postMaxSize = null;
        }
    }

    public function testPostWithinLimitAndUnlimitedPostMaxSizeAreAccepted(): void
    {
        foreach (['1K' => 500, '0' => 5000000, '-1' => 5000000] as $max => $length) {
            $this->setPostMaxSize((string) $max);
            try {
                $this->call(Request::create('/t', 'POST', ['title' => 'T', '_token' => $this->token()], [], [], ['CONTENT_TYPE' => 'multipart/form-data', 'CONTENT_LENGTH' => $length]));
            } finally {
                $this->postMaxSize = null;
            }
            self::assertSame('T', $this->received['title'] ?? null, "post_max_size=$max");
        }
    }

    public function testShorthandPostMaxSizeIsHonoured(): void
    {
        $this->setPostMaxSize('1M');
        try {
            $this->call(Request::create('/t', 'POST', ['title' => 'T', '_token' => $this->token()], [], [], ['CONTENT_TYPE' => 'multipart/form-data', 'CONTENT_LENGTH' => 1048576]));
            self::assertNotNull($this->received);
            $this->expectException(HttpException::class);
            $this->call(Request::create('/t', 'POST', ['title' => 'T'], [], [], ['CONTENT_TYPE' => 'multipart/form-data', 'CONTENT_LENGTH' => 1048577]));
        } finally {
            $this->postMaxSize = null;
        }
    }

    public function testRealValidatorExtensionKeepsCsrfWorking(): void
    {
        $this->call($this->multipart(['title' => 'T']), true, true);
        self::assertNull($this->received);
        $this->call($this->multipart(['title' => 'T', '_token' => $this->token()]), true, true);
        self::assertSame('T', $this->received['title'] ?? null);
    }

    private function setPostMaxSize(string $value): void
    {
        $this->postMaxSize = $value;
    }

    private function token(): string
    {
        return $this->tokens->getToken('multipart_form')->getValue();
    }

    /** @param array<string, mixed> $post */
    private function multipart(array $post, string $method = 'POST'): Request
    {
        return Request::create('/t', $method, $post, [], ['doc' => new UploadedFile($this->file, 'a.txt', null, null, true)], ['CONTENT_TYPE' => 'multipart/form-data']);
    }

    private function call(Request $request, bool $csrf = true, bool $validator = false): void
    {
        $this->received = null;
        $stack = new RequestStack();
        $stack->push($request);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id) => $stack);

        $host = new class($container) {
            use ApiFormTrait;

            protected \Psr\Container\ContainerInterface $container;

            public function __construct(ContainerInterface $container)
            {
                $this->container = $container;
            }

            public ?string $postMaxSize = null;

            protected function createServerParams(): ServerParams
            {
                $max = $this->postMaxSize;

                return new class($this->container->get('request_stack'), $max) extends ServerParams {
                    public function __construct(RequestStack $stack, private readonly ?string $max)
                    {
                        parent::__construct($stack);
                    }

                    public function getNormalizedIniPostMaxSize(): string
                    {
                        return $this->max ?? parent::getNormalizedIniPostMaxSize();
                    }
                };
            }

            public function run(FormInterface $form, callable $callable): mixed
            {
                return $this->handleApiCall($form, $callable);
            }
        };

        $builder = Forms::createFormFactoryBuilder()->addExtension(new HttpFoundationExtension())->addExtension(new CsrfExtension($this->tokens));
        if ($validator) {
            $builder->addExtension(new ValidatorExtension(Validation::createValidator()));
        }
        $factory = $builder->getFormFactory();
        $form = $factory->create(MultipartCsrfForm::class, null, ['csrf_protection' => $csrf]);

        $host->postMaxSize = $this->postMaxSize;
        $host->run($form, function (array $data) {
            $this->received = $data;

            return new Response();
        });
    }
}

final class MultipartCsrfForm extends MutationForm
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class)
            ->add('address', FormType::class, ['compound' => true])
            ->add('doc', FileType::class, ['required' => false]);
        $builder->get('address')->add('city', TextType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        parent::configureOptions($resolver);
        $resolver->setDefaults(['csrf_token_id' => 'multipart_form']);
    }
}
