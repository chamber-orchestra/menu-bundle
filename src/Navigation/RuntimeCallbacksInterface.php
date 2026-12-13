<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\MenuBundle\Navigation;

use ChamberOrchestra\MenuBundle\Menu\MenuBuilder;

/**
 * Optional for cacheable navigations with expensive build(): on a cache hit with closure options
 * (badge, visible, counters) the factory calls buildCallbacks() instead of build().
 *
 * It must add the same item names in the same order as build() (duplicate siblings are matched by
 * occurrence) and attach the same closure options, but without the expensive work (queries, API calls).
 */
interface RuntimeCallbacksInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function buildCallbacks(MenuBuilder $builder, array $options = []): void;
}
