<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FormBundle\Utils;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

final class CollectionUtils
{
    private function __construct()
    {
    }

    /**
     * Makes $source contain exactly the elements of $target (strict comparison, objects by identity),
     * keeping retained elements in place and appending new ones once. Membership checks are linear
     * for objects, integers, strings, booleans and null. Other values use strict scans.
     *
     * @template T
     *
     * @param Collection<array-key, T> $source
     * @param iterable<T>              $target
     */
    public static function sync(Collection $source, iterable $target): void
    {
        if (!\is_array($target)) {
            // Native ArrayCollection exposes its array by copy-on-write. Subclasses
            // can override iteration to filter or reorder their elements.
            $target = ArrayCollection::class === $target::class ? $target->toArray() : \iterator_to_array($target, false);
        }
        $current = $source->toArray();

        // Only the concrete ArrayCollection guarantees stable keys and no custom removal hooks.
        if (ArrayCollection::class === $source::class
            && ($current === $target || self::syncObjects($source, $current, $target))) {
            return;
        }

        // A single index distinguishes existing values (false) from requested ones (true).
        $present = [];
        $existingUnhashed = [];
        $wantedUnhashed = [];
        foreach ($current as $item) {
            $id = self::key($item);
            if (null === $id) {
                $existingUnhashed[] = $item;
            } else {
                $present[$id] = false;
            }
        }

        foreach ($target as $item) {
            $id = self::key($item);
            if (null === $id) {
                if (!\in_array($item, $existingUnhashed, true)) {
                    $source->add($item);
                    $existingUnhashed[] = $item;
                }
                $wantedUnhashed[] = $item;
            } else {
                if (!isset($present[$id])) {
                    $source->add($item);
                }
                $present[$id] = true;
            }
        }

        foreach ($current as $key => $item) {
            $id = self::key($item);
            if (null === $id ? \in_array($item, $wantedUnhashed, true) : $present[$id]) {
                continue;
            }
            if (ArrayCollection::class === $source::class) {
                $source->remove($key);
            } else {
                $source->removeElement($item);
            }
        }
    }

    /**
     * @template T
     *
     * @param Collection<array-key, T> $source
     * @param array<array-key, T>      $current
     * @param array<array-key, T>      $target
     */
    private static function syncObjects(Collection $source, array $current, array $target): bool
    {
        // Check the complete input before mutating the collection. Mixed values use the general path.
        $present = [];
        foreach ($current as $item) {
            if (!\is_object($item)) {
                return false;
            }
            $present[\spl_object_id($item)] = false;
        }
        foreach ($target as $item) {
            if (!\is_object($item)) {
                return false;
            }
        }

        foreach ($target as $item) {
            $id = \spl_object_id($item);
            if (!isset($present[$id])) {
                $source->add($item);
            }
            $present[$id] = true;
        }
        foreach ($current as $key => $item) {
            if (!$present[\spl_object_id($item)]) {
                $source->remove($key);
            }
        }

        return true;
    }

    private static function key(mixed $item): int|string|null
    {
        return match (true) {
            \is_int($item) => $item,
            \is_string($item) => 's'.$item,
            \is_object($item) => 'o'.\spl_object_id($item),
            \is_bool($item) => 'b'.(int) $item,
            null === $item => 'n',
            default => null,
        };
    }
}
