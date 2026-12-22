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
    /** @var iterable<VoterInterface> */
    private iterable $voters = [];

    public function __construct()
    {
        $this->cache = new \WeakMap();
    }

    /**
     * @param iterable<VoterInterface> $voters
     */
    public function addVoters(iterable $voters): void
    {
        $this->voters = $voters;
    }

    public function isCurrent(Item $item): bool
    {
        if (null !== $cached = $this->cache[$item] ?? null) {
            return $cached;
        }

        $current = false;
        foreach ($this->voters as $voter) {
            $result = $voter->matchItem($item);
            if (null !== $result) {
                $current = $result;
                break;
            }
        }

        $this->cache[$item] = $current;

        return $current;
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
        $this->cache = new \WeakMap();
    }

    public function clear(): void
    {
        $this->reset();
    }
}
