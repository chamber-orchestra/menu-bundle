<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\MenuBundle;

use ChamberOrchestra\MenuBundle\Exception\LogicException;
use ChamberOrchestra\MenuBundle\Factory\Extension\RuntimeExtensionInterface;
use ChamberOrchestra\MenuBundle\Factory\Factory;
use ChamberOrchestra\MenuBundle\Menu\Item;
use ChamberOrchestra\MenuBundle\Menu\MenuBuilder;
use ChamberOrchestra\MenuBundle\Navigation\NavigationInterface;
use ChamberOrchestra\MenuBundle\Navigation\RuntimeCallbacksInterface;
use ChamberOrchestra\MenuBundle\Registry\NavigationRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;

class NavigationFactory implements ResetInterface
{
    /** @var array<string, Item> */
    private array $built = [];
    /** @var array<string, mixed> */
    private array $options = [
        'namespace' => '$NAVIGATION$',
    ];
    private readonly CacheInterface $cache;
    private int $nextCacheWarning = 0;
    /** @var list<RuntimeExtensionInterface> */
    private array $runtimeExtensions = [];

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly NavigationRegistry $registry,
        private readonly Factory $factory,
        ?CacheInterface $cache = null,
        array $options = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->cache = $cache ?? new TagAwareAdapter(new ArrayAdapter());
        $this->options = \array_replace($this->options, $options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function create(NavigationInterface|string $nav, array $options): Item
    {
        if (\is_string($nav)) {
            $nav = $this->registry->get($nav);
        }

        if (!$nav->isCacheable() || ([] !== $options && !self::canCacheOptions($options))) {
            $builder = $this->createNewBuilder();
            $nav->build($builder, $options);
            $built = $builder->build();
            $this->applyRuntimeExtensions($built);

            return $built;
        }

        $key = $this->createCacheKey($nav, $options);

        if (isset($this->built[$key])) {
            return $this->built[$key];
        }

        $miss = false;
        $cached = $this->cache->get(
            $key,
            function (ItemInterface $item) use ($nav, $options, &$miss): Item {
                $miss = true;
                $nav->configureCacheItem($item);

                $builder = $this->createNewBuilder();
                $nav->build($builder, $options);

                return $builder->build();
            },
            $nav->getCacheBeta(),
            $metadata,
        );

        if ($metadata[ItemInterface::METADATA_SAVE_FAILED] ?? false) {
            $this->reportFailedSave();
        }

        if (!$miss && $this->hasPendingClosures($cached)) {
            // Closures are not serializable: take them from a fresh build, the static tree stays cached.
            $builder = $this->createNewBuilder();
            $nav instanceof RuntimeCallbacksInterface ? $nav->buildCallbacks($builder, $options) : $nav->build($builder, $options);
            $this->restoreClosures($cached, $builder->build());
        }

        $this->applyRuntimeExtensions($cached);

        return $this->built[$key] = $cached;
    }

    public function reset(): void
    {
        $this->built = [];
    }

    private function reportFailedSave(): void
    {
        $now = \time();
        if (null === $this->logger || $now < $this->nextCacheWarning) {
            return;
        }

        $this->nextCacheWarning = $now + 60;
        try {
            $this->logger->warning('Failed to save a navigation cache entry.', []);
        } catch (\Throwable) {
            // Keep the tree available when cache and log writes both fail.
        }
    }

    /**
     * @param iterable<RuntimeExtensionInterface> $extensions
     */
    public function addRuntimeExtensions(iterable $extensions): void
    {
        foreach ($extensions as $extension) {
            $this->runtimeExtensions[] = $extension;
        }
    }

    /**
     * ArrayCollection returns its backing array by value with copy-on-write. Avoid
     * allocating an iterator per node while retaining custom Item iterators.
     *
     * @return iterable<int, Item>
     */
    private static function children(Item $item): iterable
    {
        return Item::class === $item::class ? $item->getChildren()->toArray() : $item;
    }

    private function hasPendingClosures(Item $item): bool
    {
        if ($item->hasPendingClosures()) {
            return true;
        }

        foreach (self::children($item) as $child) {
            if ($this->hasPendingClosures($child)) {
                return true;
            }
        }

        return false;
    }

    private function restoreClosures(Item $cached, Item $fresh): void
    {
        if ($cached->hasPendingClosures()) {
            $cached->restoreClosures($fresh);
        }

        if (Item::class === $cached::class && 0 === $cached->count()) {
            return;
        }

        // Siblings may share a name: match by name plus occurrence number.
        // Only allocate a list for names that occur more than once.
        $first = [];
        $duplicates = [];
        $seen = [];
        foreach (self::children($fresh) as $child) {
            $name = $child->getName();
            if (isset($first[$name])) {
                $duplicates[$name][] = $child;
            } else {
                $first[$name] = $child;
            }
        }

        foreach (self::children($cached) as $child) {
            $name = $child->getName();
            $index = $seen[$name] = ($seen[$name] ?? -1) + 1;
            $match = 0 === $index ? ($first[$name] ?? null) : ($duplicates[$name][$index - 1] ?? null);
            if (null === $match) {
                throw new LogicException(\sprintf('Cached item "%s" (occurrence %d) is missing in the rebuilt navigation; invalidate the navigation cache.', $name, $index + 1));
            }
            $this->restoreClosures($child, $match);
        }
    }

    private function applyRuntimeExtensions(Item $item): void
    {
        if ([] === $this->runtimeExtensions) {
            return;
        }

        foreach ($this->runtimeExtensions as $extension) {
            $extension->processItem($item);
        }

        foreach (self::children($item) as $child) {
            $this->applyRuntimeExtensions($child);
        }
    }

    private function createNewBuilder(): MenuBuilder
    {
        return new MenuBuilder($this->factory);
    }

    /**
     * Only flat context values and lists such as role names have predictable
     * cache identities. Never invoke serialization hooks on caller objects.
     *
     * @param array<string, mixed> $options
     */
    private static function canCacheOptions(array $options): bool
    {
        foreach ($options as $value) {
            if (null === $value || \is_string($value) || \is_int($value) || \is_bool($value)) {
                continue;
            }
            if (!\is_array($value) || !\array_is_list($value)) {
                return false;
            }
            foreach ($value as $entry) {
                if (!\is_string($entry) && !\is_int($entry)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param array<string, mixed> $options */
    private function createCacheKey(NavigationInterface $nav, array $options): string
    {
        // Old entries can contain a tree built with a different options array.
        return 'v4.'.\hash('xxh128', \serialize(
            [$this->options['namespace'], $nav::class, $nav->getCacheKey(), $options],
        ));
    }
}
