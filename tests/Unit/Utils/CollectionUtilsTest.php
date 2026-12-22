<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Utils;

use ChamberOrchestra\FormBundle\Utils\CollectionUtils;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

final class CollectionUtilsTest extends TestCase
{
    public function testSparseTargetCollectionAndCustomIterationOrder(): void
    {
        $source = new ArrayCollection([4 => 'keep', 9 => 'old']);
        CollectionUtils::sync($source, new ArrayCollection([20 => 'new', 4 => 'keep', 99 => 'new']));
        self::assertSame([4 => 'keep', 10 => 'new'], $source->toArray());

        $custom = new class(['ignored']) extends ArrayCollection {
            public function getIterator(): \ArrayIterator
            {
                return new \ArrayIterator(['visible']);
            }
        };
        CollectionUtils::sync($source, $custom);
        self::assertSame([11 => 'visible'], $source->toArray());
    }

    public function testSyncAddsAndRemovesItems(): void
    {
        $source = new ArrayCollection([1, 2, 3]);
        $target = [2, 3, 4];

        CollectionUtils::sync($source, $target);

        self::assertSame([2, 3, 4], \array_values($source->toArray()));
    }

    public function testSyncDoesNotUseQuadraticContains(): void
    {
        $source = new class([1, 2, 3]) extends ArrayCollection {
            public int $containsCalls = 0;

            public function contains(mixed $element): bool
            {
                ++$this->containsCalls;

                return parent::contains($element);
            }
        };

        CollectionUtils::sync($source, [2, 3, 4]);

        self::assertSame(0, $source->containsCalls);
    }

    public function testSyncKeepsObjectIdentityNotEquality(): void
    {
        $a = new \stdClass();
        $a->id = 1;
        $sameId = new \stdClass();
        $sameId->id = 1;
        $source = new ArrayCollection([$a]);

        CollectionUtils::sync($source, [$sameId]);

        self::assertSame([$sameId], \array_values($source->toArray()));
    }

    public function testSyncIsStrictAcrossTypes(): void
    {
        $source = new ArrayCollection([1, '2', true, null, 1.5, [1]]);

        CollectionUtils::sync($source, ['1', 2, 1, 1.5, [1], [2]]);

        // strictly equal elements are kept, loosely equal ones (1 vs '1', true) are replaced
        self::assertSame([1, 1.5, [1], '1', 2, [2]], \array_values($source->toArray()));
    }

    public function testSyncKeepsRetainedOrderAndKeysAndAddsDuplicatesOnce(): void
    {
        $source = new ArrayCollection(['x' => 'a', 'y' => 'b', 'z' => 'c']);

        CollectionUtils::sync($source, ['c', 'a', 'd', 'd']);

        self::assertSame(['x' => 'a', 'z' => 'c', 0 => 'd'], $source->toArray());
    }

    public function testSyncRemovesNonReflexiveValuesByKey(): void
    {
        $source = new ArrayCollection(['left' => \NAN, 'right' => 3.5]);

        CollectionUtils::sync($source, [3.5]);

        self::assertSame(['right' => 3.5], $source->toArray());
    }

    public function testSyncKeepsDistinctNumericStringsAndSparseKeys(): void
    {
        $source = new ArrayCollection(['keep' => '1', 5 => 1, 11 => '1', 24 => '01', 30 => 0]);

        CollectionUtils::sync($source, (static function () {
            yield 'same' => '1';
            yield 'same' => '0';
            yield 'same' => '0';
            yield 'same' => -1;
        })());

        self::assertSame(['keep' => '1', 11 => '1', 31 => '0', 32 => -1], $source->toArray());
    }

    public function testObjectSyncPreservesSparseKeysAndRepeatedExistingReferences(): void
    {
        $keep = new \stdClass();
        $drop = new \stdClass();
        $new = new \stdClass();
        $source = new ArrayCollection([3 => $drop, 'left' => $keep, 11 => $keep, 16 => $drop]);
        CollectionUtils::sync($source, ['new' => $new, 5 => $keep, 6 => $new]);

        self::assertSame(['left' => $keep, 11 => $keep, 17 => $new], $source->toArray());
    }

    public function testObjectSyncPreservesCustomRemovalHooks(): void
    {
        $source = new class([new \stdClass(), new \stdClass()]) extends ArrayCollection {
            public int $removals = 0;

            public function removeElement(mixed $element): bool
            {
                ++$this->removals;

                return parent::removeElement($element);
            }
        };
        CollectionUtils::sync($source, [$source->first()]);

        self::assertSame(1, $source->removals);
        self::assertCount(1, $source);
    }

    public function testMixedTargetUsesStrictComparisonWithoutPartialWrites(): void
    {
        $keep = new \stdClass();
        $new = new \stdClass();
        $source = new ArrayCollection([$keep, new \stdClass()]);
        CollectionUtils::sync($source, [$new, $keep, 1, '1', $new]);

        self::assertSame([0 => $keep, 2 => $new, 3 => 1, 4 => '1'], $source->toArray());
    }

    public function testSyncAcceptsGeneratorAndEmptyTargets(): void
    {
        $source = new ArrayCollection([1, 2]);
        CollectionUtils::sync($source, (static function () {
            yield 'k' => 2;
            yield 'k' => 3;
        })());
        self::assertSame([2, 3], \array_values($source->toArray()));

        CollectionUtils::sync($source, []);
        self::assertTrue($source->isEmpty());

        CollectionUtils::sync($source, new \ArrayIterator([5]));
        self::assertSame([5], \array_values($source->toArray()));
    }
}
