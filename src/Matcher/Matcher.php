<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\MenuBundle\Matcher;

use ChamberOrchestra\MenuBundle\Matcher\Voter\VoterInterface;
use ChamberOrchestra\MenuBundle\Menu\Item;
use Symfony\Contracts\Service\ResetInterface;

class Matcher implements ResetInterface
{
    /** @var \WeakMap<Item, bool> */
    private \WeakMap $cache;
    /** @var array<array-key, VoterInterface> */
    private array $voters = [];
    /** @var \IteratorAggregate<array-key, VoterInterface>|null */
    private ?\IteratorAggregate $source = null;
    /** @var \Generator<int, VoterInterface>|null */
    private ?\Generator $pending = null;

    public function __construct()
    {
        $this->cache = new \WeakMap();
    }

    /**
     * @param iterable<VoterInterface> $voters
     */
    public function addVoters(iterable $voters): void
    {
        $this->cache = new \WeakMap();
        $this->source = $voters instanceof \IteratorAggregate ? $voters : null;
        $this->voters = \is_array($voters) ? $voters : [];
        $this->pending = \is_array($voters) ? null : self::defer($voters);
    }

    /**
     * @param iterable<VoterInterface> $voters
     *
     * @return \Generator<int, VoterInterface>
     */
    private static function defer(iterable $voters): \Generator
    {
        foreach ($voters as $voter) {
            yield $voter;
        }
    }

    public function isCurrent(Item $item): bool
    {
        if (null !== $cached = $this->cache[$item] ?? null) {
            return $cached;
        }

        if (null !== $this->pending) {
            return $this->cache[$item] = $this->resolvePending($item, $this->pending);
        }

        foreach ($this->voters as $voter) {
            if (null !== $result = $voter->matchItem($item)) {
                return $this->cache[$item] = $result;
            }
        }

        return $this->cache[$item] = false;
    }

    /** @param \Generator<int, VoterInterface> $pending */
    private function resolvePending(Item $item, \Generator $pending): bool
    {
        // A voter can recursively match a different item and resolve more
        // services. Each call needs its own position in the shared list.
        for ($index = 0;; ++$index) {
            if (!isset($this->voters[$index])) {
                if ($index > 0) {
                    $pending->next();
                }
                if (!$pending->valid()) {
                    $this->pending = null;

                    return false;
                }
                $this->voters[] = $pending->current();
            }
            $voter = $this->voters[$index];
            if (null !== $result = $voter->matchItem($item)) {
                return $result;
            }
        }
    }

    public function isAncestor(Item $item, ?int $depth = null): bool
    {
        if (0 === $depth) {
            return false;
        }

        $childDepth = null === $depth ? null : $depth - 1;
        // Native items use ArrayCollection. Subclasses can supply a custom iteration order.
        $children = Item::class === $item::class ? $item->getChildren()->toArray() : $item->getChildren();
        if (null === $depth && self::class === $this::class) {
            return $this->hasCurrentBelow($children);
        }
        if (0 === $childDepth && self::class === $this::class) {
            foreach ($children as $child) {
                if ($this->isCurrent($child)) {
                    return true;
                }
            }

            return false;
        }

        foreach ($children as $child) {
            if ($this->isCurrent($child) || $this->isAncestor($child, $childDepth)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param iterable<int, Item> $children
     */
    private function hasCurrentBelow(iterable $children): bool
    {
        foreach ($children as $child) {
            if ($this->isCurrent($child)) {
                return true;
            }

            // The vote can change the tree. Read children once, after the vote,
            // and avoid another recursive frame for native leaves.
            $nested = Item::class === $child::class ? $child->getChildren()->toArray() : $child->getChildren();
            if ([] !== $nested && $this->hasCurrentBelow($nested)) {
                return true;
            }
        }

        return false;
    }

    public function reset(): void
    {
        if (null !== $this->source) {
            $this->voters = [];
            $this->pending = self::defer($this->source);
        }
        $this->cache = new \WeakMap();
    }

    public function clear(): void
    {
        $this->reset();
    }
}
