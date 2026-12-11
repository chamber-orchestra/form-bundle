<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Transformer;

use ChamberOrchestra\FormBundle\Exception\TransformationFailedException;
use ChamberOrchestra\FormBundle\Transformer\JsonStringToArrayTransformer;
use PHPUnit\Framework\TestCase;

final class JsonStringToArrayTransformerTest extends TestCase
{
    public function testTransformAndReverseTransform(): void
    {
        $transformer = new JsonStringToArrayTransformer();

        $json = $transformer->transform(['id' => 1]);
        $array = $transformer->reverseTransform('{"id":1}');

        self::assertSame('{"id":1}', $json);
        self::assertSame(['id' => 1], $array);
    }

    public function testReverseTransformRejectsInvalidJson(): void
    {
        $transformer = new JsonStringToArrayTransformer();

        $this->expectException(TransformationFailedException::class);

        $transformer->reverseTransform('{');
    }

    public function testTransformReturnsNullForNull(): void
    {
        $transformer = new JsonStringToArrayTransformer();

        self::assertNull($transformer->transform(null));
    }

    public function testReverseTransformReturnsNullForNull(): void
    {
        $transformer = new JsonStringToArrayTransformer();

        self::assertNull($transformer->reverseTransform(null));
    }

    public function testReverseTransformReturnsNullForEmptyString(): void
    {
        $transformer = new JsonStringToArrayTransformer();

        self::assertNull($transformer->reverseTransform(''));
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonArrayPayloads(): iterable
    {
        yield 'int' => ['123'];
        yield 'string' => ['"hello"'];
        yield 'bool' => ['true'];
        yield 'float' => ['1.5'];
        yield 'php int' => [123];
        yield 'php array' => [['a']];
        yield 'php bool' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonArrayPayloads')]
    public function testReverseTransformRejectsNonArrayJsonAndNonStringInput(mixed $input): void
    {
        $this->expectException(TransformationFailedException::class);

        (new JsonStringToArrayTransformer())->reverseTransform($input);
    }

    public function testReverseTransformKeepsBigIntegersAsStringsAndAssociativeArrays(): void
    {
        $result = (new JsonStringToArrayTransformer())->reverseTransform('{"id":12345678901234567890,"o":{"a":1},"l":[1,2]}');

        self::assertSame(['id' => '12345678901234567890', 'o' => ['a' => 1], 'l' => [1, 2]], $result);
    }
}
