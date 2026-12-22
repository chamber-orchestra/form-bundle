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
    /**
     * Makes $source contain exactly the elements of $target (strict comparison, objects by identity),
     * keeping retained elements in place and appending new ones once. O(n + m) membership checks.
     *
     * @template T
     *
     * @param Collection<array-key, T> $source
     * @param iterable<T>              $target
     */
    public static function sync(Collection $source, iterable $target): void
    {
        $target = \is_array($target) ? $target : \iterator_to_array($target, false);
        $current = $source->toArray();

        // Only the concrete ArrayCollection guarantees stable keys and no custom removal hooks.
        if (ArrayCollection::class === $source::class
            && ($current === $target || self::syncObjects($source, $current, $target))) {
            return;
        }

        $existing = new self($current);
        $wanted = new self($target);

        // add new (each distinct element once)
        foreach ($target as $item) {
            if (!$existing->has($item)) {
                $source->add($item);
                $existing->put($item);
            }
        }

        // remove old
        foreach ($current as $item) {
            if (!$wanted->has($item)) {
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

    /** @var array<string, true> */
    private array $hashed = [];
    /** @var list<mixed> */
    private array $unhashed = [];

    /** @param array<mixed> $items */
    private function __construct(array $items)
    {
        foreach ($items as $item) {
            $this->put($item);
        }
    }

    private function put(mixed $item): void
    {
        $key = self::key($item);
        if (null === $key) {
            $this->unhashed[] = $item;
        } else {
            $this->hashed[$key] = true;
        }
    }

    private function has(mixed $item): bool
    {
        $key = self::key($item);

        // shortcut: floats and arrays have no cheap strict-equality key and are scanned linearly
        return null === $key ? \in_array($item, $this->unhashed, true) : isset($this->hashed[$key]);
    }

    private static function key(mixed $item): ?string
    {
        return match (true) {
            \is_object($item) => 'o'.\spl_object_id($item),
            \is_int($item) => 'i'.$item,
            \is_string($item) => 's'.$item,
            \is_bool($item) => 'b'.(int) $item,
            null === $item => 'n',
            default => null,
        };
    }
}
