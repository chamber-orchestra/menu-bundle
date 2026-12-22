<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\MenuBundle\Menu;

use ChamberOrchestra\MenuBundle\Exception\LogicException;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

/**
 * @implements \IteratorAggregate<int, Item>
 */
class Item implements \Countable, \IteratorAggregate
{
    /** @var ArrayCollection<int, Item> */
    private ArrayCollection $children;
    private bool $section;
    /** @var list<list<string|int>> paths of Closure options dropped by serialization and not yet restored */
    private array $pendingClosures = [];
    /** @var array<string, mixed> */
    private array $options = [
        'uri' => null,
        'attributes' => [],
    ];

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(private string $name, array $options = [], bool $section = false)
    {
        $this->children = new ArrayCollection();
        if ([] !== $options) {
            /** @var array<string, mixed> $merged */
            $merged = \array_replace_recursive($this->options, $options);
            $this->options = $merged;
        }
        $this->section = $section;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLabel(): string
    {
        /** @var string $label */
        $label = $this->options['label'] ?? '';

        return $label;
    }

    public function setLabel(string $label): self
    {
        $this->options['label'] = $label;

        return $this;
    }

    public function getUri(): ?string
    {
        $uri = $this->options['uri'] ?? null;

        /** @var string|null $result */
        $result = $uri;

        return $result;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        /** @var list<string> $roles */
        $roles = $this->options['roles'] ?? [];

        return $roles;
    }

    public function getOption(string $name, mixed $default = null): mixed
    {
        return \array_key_exists($name, $this->options) ? $this->options[$name] : $default;
    }

    public function add(self $item, bool $prepend = false): self
    {
        if (true === $prepend) {
            $this->children = new ArrayCollection([$item, ...$this->children->toArray()]);

            return $this;
        }

        $this->children->add($item);

        return $this;
    }

    /**
     * @return Collection<int, Item>
     */
    public function getChildren(): Collection
    {
        return $this->children;
    }

    public function getFirstChild(): ?self
    {
        return $this->children->first() ?: null;
    }

    public function getLastChild(): ?self
    {
        return $this->children->last() ?: null;
    }

    public function count(): int
    {
        return $this->children->count();
    }

    public function getIterator(): \Traversable
    {
        return $this->children->getIterator();
    }

    public function isSection(): bool
    {
        return $this->section;
    }

    public function getExtra(string $key, mixed $default = null): mixed
    {
        /** @var array<string, mixed> $extras */
        $extras = $this->options['extras'] ?? [];

        return \array_key_exists($key, $extras) ? $extras[$key] : $default;
    }

    public function setExtra(string $key, mixed $value): self
    {
        if (\is_array($this->options['extras'] ?? null)) {
            $this->options['extras'][$key] = $value;

            return $this;
        }

        /** @var array<string, mixed> $extras */
        $extras = $this->options['extras'] ?? [];
        $extras[$key] = $value;
        $this->options['extras'] = $extras;

        return $this;
    }

    public function getBadge(): ?int
    {
        /** @var array<string, mixed> $extras */
        $extras = $this->options['extras'] ?? [];
        $badge = $extras['badge'] ?? null;

        return \is_int($badge) ? $badge : null;
    }

    public function hasPendingClosures(): bool
    {
        return [] !== $this->pendingClosures;
    }

    /**
     * Restores Closure options dropped by serialization from a freshly built equivalent item.
     */
    public function restoreClosures(self $fresh): void
    {
        foreach ($this->pendingClosures as $path) {
            if (1 === \count($path) && \array_key_exists($path[0], $fresh->options)) {
                $this->options[$path[0]] = $fresh->options[$path[0]];
                continue;
            }

            $value = $fresh->options;
            foreach ($path as $segment) {
                if (!\is_array($value) || !\array_key_exists($segment, $value)) {
                    throw new LogicException(\sprintf('Cached item "%s" lost runtime option "%s" which the rebuilt navigation does not provide; invalidate the navigation cache.', $this->name, \implode('.', $path)));
                }
                $value = $value[$segment];
            }

            $target = &$this->options;
            foreach ($path as $segment) {
                /** @var array<mixed> $target */
                $target = &$target[$segment];
            }
            $target = $value;
            unset($target);
        }
        $this->pendingClosures = [];
    }

    /**
     * Closures cannot be serialized: they are stripped here and their paths recorded,
     * so the cache holds only the static tree and runtime options are restored on a hit.
     *
     * @param array<mixed>           $options
     * @param list<list<string|int>> $paths
     * @param list<string|int>       $prefix
     *
     * @return array<mixed>
     */
    private static function stripClosures(array $options, array &$paths, array &$prefix = []): array
    {
        foreach ($options as $key => $value) {
            if ($value instanceof \Closure) {
                $paths[] = [...$prefix, $key];
                $options[$key] = null; // placeholder keeps key order
            } elseif (\is_array($value) && [] !== $value) {
                // Keep static branches shared with the live item via copy-on-write.
                $before = \count($paths);
                // Keep one stack while walking static branches. Snapshot it only
                // when a closure actually needs its path recorded.
                $prefix[] = $key;
                $stripped = self::stripClosures($value, $paths, $prefix);
                \array_pop($prefix);
                if (\count($paths) !== $before) {
                    $options[$key] = $stripped;
                }
            }
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $paths = $this->pendingClosures;
        /** @var array<string, mixed> $options */
        $options = self::stripClosures($this->options, $paths);

        return [
            'name' => $this->name,
            'children' => $this->children->toArray(),
            'options' => $options,
            'section' => $this->section,
            'closures' => $paths,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        /** @var string $name */
        $name = $data['name'];
        $this->name = $name;
        /** @var list<Item> $children */
        $children = $data['children'];
        $this->children = new ArrayCollection($children);
        /** @var array<string, mixed> $options */
        $options = $data['options'];
        $this->options = $options;
        /** @var bool $section */
        $section = $data['section'];
        $this->section = $section;
        /** @var list<list<string|int>> $closures */
        $closures = $data['closures'] ?? [];
        $this->pendingClosures = $closures;
    }
}
