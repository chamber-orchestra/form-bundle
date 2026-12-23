<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\FormBundle\Attribute\ApiPayload;
use ChamberOrchestra\FormBundle\Attribute\ApiQuery;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\Constraints as Assert;

final class ApiInputTest extends KernelTestCase
{
    private HttpKernelInterface $http;

    protected function setUp(): void
    {
        $this->http = self::bootKernel();
    }

    private function call(callable $controller, string $body = '{}', string $url = '/', string $type = 'application/json', ?int $length = null, array $bag = [], string $method = 'POST'): Response
    {
        $request = Request::create($url, $method, $bag, [], [], ['CONTENT_TYPE' => $type, 'CONTENT_LENGTH' => (string) ($length ?? \strlen($body))], $body);
        $request->attributes->set('_controller', $controller);
        $request->attributes->set('_format', 'json');

        return $this->http->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
    }

    public function testArgumentsAndJsonSuffixIgnoreTheFormBag(): void
    {
        $controller = static fn (#[ApiPayload] PayloadFixture $input, #[ApiQuery] FilterFixture $filter) => new JsonResponse([$input->name, $filter->page]);
        $response = $this->call($controller, '{"name":"api"}', '/?page=3', 'application/vnd.example+json', bag: ['name' => 'wrong']);
        self::assertSame('["api",3]', $response->getContent());
        self::assertSame('["api",1]', $this->call($controller, '{"name":"api"}')->getContent());
    }

    public function testValidationAndExtraFieldsUseTheBundleEnvelope(): void
    {
        $controller = static fn (#[ApiPayload] PayloadFixture $input) => self::fail('Invalid DTO reached controller.');
        foreach (['{"name":""}' => 'name', '{"name":"x","role":"admin"}' => 'role', '{"name":[]}' => 'name'] as $raw => $path) {
            $response = $this->call($controller, $raw);
            self::assertSame(422, $response->getStatusCode());
            self::assertStringStartsWith('application/problem+json', $response->headers->get('Content-Type'));
            $error = \json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame('Validation Failed', $error['title']);
            self::assertSame('https://symfony.com/errors/validation', $error['type']);
            self::assertNotEmpty($error['detail']);
            self::assertSame($path, $error['violations'][0]['propertyPath']);
            self::assertSame($path, $error['violations'][0]['id']);
            if ('{"name":""}' === $raw) {
                self::assertSame('urn:uuid:'.Assert\NotBlank::IS_BLANK_ERROR, $error['violations'][0]['type']);
            }
        }
    }

    public function testQueryStringAndNestedPaths(): void
    {
        $query = static fn (#[ApiQuery] FilterFixture $filter) => self::fail();
        foreach (['/?page=-1', '/?unknown=1', '/?page=xyz'] as $url) {
            self::assertSame(422, $this->call($query, url: $url)->getStatusCode());
        }
        $controller = static fn (#[ApiPayload] NestedFixture $input) => self::fail();
        $response = $this->call($controller, '{"item":{"name":""}}');
        $field = \json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['violations'][0];
        self::assertSame('item.name', $field['propertyPath']);
        self::assertSame('item_name', $field['id']);
    }

    public function testRequiredFieldAndNumericKeysFailGracefully(): void
    {
        $controller = static fn (#[ApiPayload] NestedFixture $input) => self::fail();
        foreach (['{}', '{"item":{"name":"x"},"123":true}'] as $body) {
            $response = $this->call($controller, $body);
            self::assertSame(422, $response->getStatusCode());
            $problem = \json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertNotEmpty($problem['violations']);
            self::assertStringNotContainsString(PayloadFixture::class, $problem['detail']);
        }
    }

    public function testQueryKeyAndNativeAttributeDiscovery(): void
    {
        $controller = static fn (#[ApiQuery(key: 'filter')] FilterFixture $filter, #[ApiPayload] PayloadFixture $input) => new JsonResponse([$filter->page, $input->name]);
        [$query, $body] = new \ReflectionFunction($controller)->getParameters();
        $queryMapping = $query->getAttributes(MapQueryString::class, \ReflectionAttribute::IS_INSTANCEOF)[0]->newInstance();
        $bodyMapping = $body->getAttributes(MapRequestPayload::class, \ReflectionAttribute::IS_INSTANCEOF)[0]->newInstance();
        self::assertSame('filter', $queryMapping->key);
        self::assertSame(422, $queryMapping->validationFailedStatusCode);
        self::assertSame('json', $bodyMapping->acceptFormat);
        self::assertSame(422, $bodyMapping->validationFailedStatusCode);
        self::assertSame('[2," x "]', $this->call($controller, '{"name":" x "}', '/?filter[page]=2&other=1')->getContent());
        self::assertSame(422, $this->call($controller, '{"name":"x"}', '/?filter[role]=1')->getStatusCode());
    }

    public function testGetAndValidationGroups(): void
    {
        $query = static fn (#[ApiQuery] FilterFixture $input) => new JsonResponse($input->page);
        self::assertSame('3', $this->call($query, url: '/?page=3', method: 'GET')->getContent());

        $controller = static fn (#[ApiPayload(validationGroups: ['publish'])] GroupFixture $input) => new JsonResponse($input->name);
        self::assertSame(422, $this->call($controller, '{"name":""}')->getStatusCode());
        self::assertSame('"ok"', $this->call($controller, '{"name":"ok"}')->getContent());
    }

    public function testTransportErrorsBeforeController(): void
    {
        $controller = static fn (#[ApiPayload] PayloadFixture $input) => self::fail();
        foreach ([['{', 'application/json', null, 400], ['null', 'application/json', null, 400], ['[]', 'application/json', null, 400], ['{}', 'text/html', null, 415], ['{}', 'application/json', 2147483647, 413]] as [$body, $type, $length, $expected]) {
            if (413 === $expected && !new \Symfony\Component\Form\Util\ServerParams()->getPostMaxSize()) {
                continue;
            }
            try {
                $this->call($controller, $body, type: $type, length: $length);
                self::fail('Expected transport failure');
            } catch (HttpExceptionInterface $exception) {
                self::assertSame($expected, $exception->getStatusCode());
            }
        }
    }

    public function testStandardAttributesKeepNativeBehaviour(): void
    {
        $controller = static fn (#[MapRequestPayload] PayloadFixture $input) => new JsonResponse($input->name);
        self::assertSame('"abc"', $this->call($controller, '{"name":"abc","extra":true}')->getContent());
        $query = static fn (#[MapQueryString] FilterFixture $filter) => self::fail();
        try {
            $this->call($query, url: '/?page=-1');
            self::fail('Expected the Symfony default status.');
        } catch (HttpExceptionInterface $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }
}

final readonly class PayloadFixture
{
    public function __construct(#[Assert\NotBlank] public string $name = '')
    {
    }
}

final readonly class FilterFixture
{
    public function __construct(#[Assert\Positive] public int $page = 1)
    {
    }
}

final readonly class NestedFixture
{
    public function __construct(#[Assert\Valid] public PayloadFixture $item)
    {
    }
}

final readonly class GroupFixture
{
    public function __construct(#[Assert\NotBlank(groups: ['publish'])] public string $name)
    {
    }
}
