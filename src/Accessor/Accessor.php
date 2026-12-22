<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\MenuBundle\Accessor;

use ChamberOrchestra\MenuBundle\Menu\Item;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;

class Accessor implements ResetInterface
{
    /** @var array<string, bool> */
    private array $grants = [];
    /** @var \WeakMap<Item, bool> */
    private \WeakMap $map;

    public function __construct(private readonly AuthorizationCheckerInterface $authorizationChecker)
    {
        $this->map = new \WeakMap();
    }

    public function reset(): void
    {
        $this->grants = [];
        $this->map = new \WeakMap();
    }

    public function hasAccess(Item $item): bool
    {
        return $this->hasAccessToItem($item);
    }

    /**
     * @param Collection<int, Item> $items
     */
    public function hasAccessToChildren(Collection $items): bool
    {
        // Custom collections may filter their iterator independently of toArray().
        foreach (ArrayCollection::class === $items::class ? $items->toArray() : $items as $item) {
            if ($this->hasAccessToItem($item)) {
                return true;
            }
        }

        return false;
    }

    private function hasAccessToItem(Item $item): bool
    {
        return $this->map[$item] ??= $this->isGranted($item);
    }

    private function isGranted(Item $item): bool
    {
        foreach ($item->getRoles() as $role) {
            if (isset($this->grants[$role])) {
                if (!$this->grants[$role]) {
                    return false;
                }

                continue;
            }

            if (!($this->grants[$role] = $isGranted = $this->authorizationChecker->isGranted($role))) {
                return false;
            }
        }

        return true;
    }
}
