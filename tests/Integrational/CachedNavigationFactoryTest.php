<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\MenuBundle\Factory\Extension\BadgeExtension;
use ChamberOrchestra\MenuBundle\Factory\Factory;
use ChamberOrchestra\MenuBundle\Menu\MenuBuilder;
use ChamberOrchestra\MenuBundle\Navigation\AbstractCachedNavigation;
use ChamberOrchestra\MenuBundle\Navigation\ClosureNavigation;
use ChamberOrchestra\MenuBundle\Navigation\RuntimeCallbacksInterface;
use ChamberOrchestra\MenuBundle\NavigationFactory;
use ChamberOrchestra\MenuBundle\Registry\NavigationRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Tests NavigationFactory with real PSR-6 ArrayAdapter cache.
 */
final class CachedNavigationFactoryTest extends TestCase
{
    private Factory $factory;
    private CacheInterface $cache;
    private NavigationRegistry $registry;

    protected function setUp(): void
    {
        $this->factory = new Factory();
        $this->cache = new TagAwareAdapter(new ArrayAdapter());
        $this->registry = $this->createStub(NavigationRegistry::class);
    }

    #[Test]
    public function buildContextSeparatesLocalAndSharedCacheEntries(): void
    {
        $calls = 0;
        $nav = new ClosureNavigation(static function (MenuBuilder $builder, array $options) use (&$calls): void {
            ++$calls;
            $builder->add($options['section'].'-'.$options['locale'].'-'.\implode(',', $options['roles']));
        }, 'main', 60);
        $factory = $this->makeFactory($this->cache);
        $contexts = [
            ['section' => 'sales', 'locale' => 'en', 'roles' => ['admin']],
            ['section' => 'help', 'locale' => 'en', 'roles' => ['admin']],
            ['section' => 'sales', 'locale' => 'fr', 'roles' => ['admin']],
            ['section' => 'sales', 'locale' => 'en', 'roles' => ['reader', 'guest']],
        ];
        $expected = ['sales-en-admin', 'help-en-admin', 'sales-fr-admin', 'sales-en-reader,guest'];
        foreach ($contexts as $index => $context) {
            $item = $factory->create($nav, $context);
            self::assertSame($expected[$index], $item->getFirstChild()->getName());
            self::assertSame($item, $factory->create($nav, $context));
        }
        $factory->reset();
        foreach (\array_reverse($contexts, true) as $index => $context) {
            self::assertSame($expected[$index], $factory->create($nav, $context)->getFirstChild()->getName());
        }
        self::assertSame(4, $calls);
    }

    #[Test]
    public function dynamicBuildOptionsAreNeverSerializedOrShared(): void
    {
        $nav = new ClosureNavigation(static function (MenuBuilder $builder, array $options): void {
            $builder->add($options['label']());
        }, 'dynamic', 60);
        $factory = $this->makeFactory($this->cache);
        foreach (['private', 'public'] as $label) {
            $item = $factory->create($nav, ['label' => static fn (): string => $label]);
            self::assertSame($label, $item->getFirstChild()->getName());
        }
    }

    #[Test]
    public function failedWritesReturnTheTreeAndWarnOnceEvenAcrossResets(): void
    {
        $cache = new class(new ArrayAdapter()) extends TagAwareAdapter {
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Failed to save a navigation cache entry.', [])
            ->willThrowException(new \RuntimeException('disk full'));
        $factory = new NavigationFactory($this->registry, $this->factory, $cache, logger: $logger);
        $nav = $this->makeNav();
        $tree = $factory->create($nav, []);
        self::assertCount(1, $tree);
        self::assertSame($tree, $factory->create($nav, []));
        $factory->reset();
        self::assertCount(1, $factory->create($nav, []));
        self::assertSame(2, $nav->buildCount);
    }

    #[Test]
    public function successfulWritesAndHitsStaySilent(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $factory = new NavigationFactory($this->registry, $this->factory, $this->cache, logger: $logger);
        $nav = $this->makeNav();
        $factory->create($nav, []);
        $factory->reset();
        $factory->create($nav, []);
        self::assertSame(1, $nav->buildCount);
    }

    #[Test]
    public function navigationDedupedWithinSameFactoryInstance(): void
    {
        $nav = $this->makeNav();

        $factory = $this->makeFactory();
        $factory->create($nav, []);
        $factory->create($nav, []);

        self::assertSame(1, $nav->buildCount, 'Within-request dedup must prevent duplicate builds');
    }

    #[Test]
    public function navigationServedFromPsrCacheOnSubsequentRequests(): void
    {
        $nav = $this->makeNav();

        // Simulate two separate requests (two factory instances, shared PSR-6 cache)
        $this->makeFactory($this->cache)->create($nav, []);
        $this->makeFactory($this->cache)->create($nav, []);

        self::assertSame(1, $nav->buildCount, 'PSR-6 cache must serve the tree on the second request');
    }

    #[Test]
    public function psrCachePreservesItemTreeStructure(): void
    {
        $nav = new class extends AbstractCachedNavigation {
            public function build(MenuBuilder $builder, array $options = []): void
            {
                $builder
                    ->add('parent', ['label' => 'Parent'], section: true)
                    ->children()
                        ->add('child', ['label' => 'Child'])
                    ->end();
            }
        };

        // First request: builds and caches
        $this->makeFactory($this->cache)->create($nav, []);

        // Second request: deserializes from cache
        $restored = $this->makeFactory($this->cache)->create($nav, []);

        $parent = $restored->getFirstChild();
        self::assertSame('Parent', $parent->getLabel());
        self::assertTrue($parent->isSection());
        self::assertSame('child', $parent->getFirstChild()->getName());
    }

    #[Test]
    public function differentNavigationClassesAreCachedSeparately(): void
    {
        $nav1 = new class extends AbstractCachedNavigation {
            public int $buildCount = 0;

            public function build(MenuBuilder $builder, array $options = []): void
            {
                ++$this->buildCount;
                $builder->add('nav1_item');
            }
        };

        $nav2 = new class extends AbstractCachedNavigation {
            public int $buildCount = 0;

            public function build(MenuBuilder $builder, array $options = []): void
            {
                ++$this->buildCount;
                $builder->add('nav2_item');
            }
        };

        $factory = $this->makeFactory($this->cache);
        $root1 = $factory->create($nav1, []);
        $root2 = $factory->create($nav2, []);

        self::assertSame('nav1_item', $root1->getFirstChild()->getName());
        self::assertSame('nav2_item', $root2->getFirstChild()->getName());
    }

    #[Test]
    public function withoutPsrCacheStillDedupesWithinRequest(): void
    {
        $nav = $this->makeNav();
        $factory = $this->makeFactory();

        $root1 = $factory->create($nav, []);
        $root2 = $factory->create($nav, []);

        self::assertSame($root1, $root2, 'Same item instance returned from in-memory dedup');
    }

    #[Test]
    public function closureNavigationsWithDifferentCacheKeysAreBuiltSeparately(): void
    {
        $a = new ClosureNavigation(static fn (MenuBuilder $b) => $b->add('a'), 'key_a', 60);
        $b = new ClosureNavigation(static fn (MenuBuilder $b) => $b->add('b'), 'key_b', 60);

        $factory = $this->makeFactory($this->cache);

        self::assertSame('a', $factory->create($a, [])->getFirstChild()->getName());
        self::assertSame('b', $factory->create($b, [])->getFirstChild()->getName());
        self::assertSame('a', $factory->create($a, [])->getFirstChild()->getName(), 'Repeated A is a hit');

        $factory->reset();
        self::assertSame('b', $factory->create($b, [])->getFirstChild()->getName(), 'Works after reset');
    }

    #[Test]
    public function cacheKeysDifferingOnlyByPunctuationAreIndependent(): void
    {
        $a = new ClosureNavigation(static fn (MenuBuilder $b) => $b->add('a'), 'score@1', 60);
        $b = new ClosureNavigation(static fn (MenuBuilder $b) => $b->add('b'), 'score:1', 60);

        $factory = $this->makeFactory($this->cache);
        self::assertSame('a', $factory->create($a, [])->getFirstChild()->getName());
        self::assertSame('b', $factory->create($b, [])->getFirstChild()->getName());

        $other = $this->makeFactory($this->cache);
        self::assertSame('b', $other->create($b, [])->getFirstChild()->getName());
        self::assertSame('a', $other->create($a, [])->getFirstChild()->getName());
    }

    #[Test]
    public function reorderedSiblingsKeepCallbacksByNameAndOccurrence(): void
    {
        $rows = [['dup', 1], ['0', 2], ['dup', 3], ['00', 4], ['dup', 5]];
        $nav = new ClosureNavigation(static function (MenuBuilder $builder) use (&$rows): void {
            foreach ($rows as [$name, $badge]) {
                $builder->add($name, ['badge' => static fn (): int => $badge]);
            }
        }, 'reordered', 60);

        $this->makeFactory($this->cache)->create($nav, []);
        $rows = [['00', 40], ['dup', 10], ['dup', 30], ['dup', 50], ['0', 20]];
        $factory = $this->makeFactory($this->cache);
        $factory->addRuntimeExtensions([new BadgeExtension()]);
        $badges = [];
        foreach ($factory->create($nav, []) as $item) {
            $badges[] = $item->getBadge();
        }
        self::assertSame([10, 20, 30, 40, 50], $badges);
    }

    #[Test]
    public function duplicateSiblingNamesKeepTheirOwnClosuresAfterCacheHit(): void
    {
        $nav = new ClosureNavigation(static function (MenuBuilder $b): void {
            $b->add('dup', ['badge' => static fn (): int => 11, 'visible' => static fn (): bool => true]);
            $b->add('dup', ['badge' => static fn (): int => 22, 'visible' => static fn (): bool => false]);
        }, 'dups', 60);

        $this->makeFactory($this->cache)->create($nav, []);
        $factory = $this->makeFactory($this->cache);
        $factory->addRuntimeExtensions([new BadgeExtension()]);
        $root = $factory->create($nav, []);

        $badges = [];
        foreach ($root as $child) {
            $badges[] = $child->getBadge();
        }
        self::assertSame([11, 22], $badges);
    }

    #[Test]
    public function cacheKeysDifferingByInvalidUtf8BytesAreIndependent(): void
    {
        $a = new ClosureNavigation(static fn (MenuBuilder $b) => $b->add('a'), "k\xFF", 60);
        $b = new ClosureNavigation(static fn (MenuBuilder $b) => $b->add('b'), "k\xFE", 60);

        $factory = $this->makeFactory($this->cache);
        self::assertSame('a', $factory->create($a, [])->getFirstChild()->getName());
        self::assertSame('b', $factory->create($b, [])->getFirstChild()->getName());
        self::assertSame('a', $this->makeFactory($this->cache)->create($a, [])->getFirstChild()->getName());
    }

    #[Test]
    public function cacheHitWithClosuresUsesCheapCallbacksInsteadOfFullBuild(): void
    {
        $nav = new class extends AbstractCachedNavigation implements RuntimeCallbacksInterface {
            public int $builds = 0;
            public int $callbackBuilds = 0;

            public function build(MenuBuilder $builder, array $options = []): void
            {
                ++$this->builds; // stands for DB queries
                $this->buildCallbacks($builder);
            }

            public function buildCallbacks(MenuBuilder $builder, array $options = []): void
            {
                ++$this->callbackBuilds;
                $builder->add('dup', ['badge' => static fn (): int => 11]);
                $builder->add('dup', ['badge' => static fn (): int => 22]);
            }
        };

        $this->makeFactory($this->cache)->create($nav, []);
        $factory = $this->makeFactory($this->cache);
        $factory->addRuntimeExtensions([new BadgeExtension()]);
        $factory->create($nav, []);
        $factory->reset();
        $root = $factory->create($nav, []);

        self::assertSame(1, $nav->builds, 'Cache hits must not run the expensive build()');
        self::assertSame(3, $nav->callbackBuilds, '1 inside build() on the miss + 1 per hit (hit, hit after reset)');
        $badges = [];
        foreach ($root as $child) {
            $badges[] = $child->getBadge();
        }
        self::assertSame([11, 22], $badges);
    }

    private function makeNav(): AbstractCachedNavigation
    {
        return new class extends AbstractCachedNavigation {
            public int $buildCount = 0;

            public function build(MenuBuilder $builder, array $options = []): void
            {
                ++$this->buildCount;
                $builder->add('item', ['label' => 'Item']);
            }
        };
    }

    private function makeFactory(?CacheInterface $cache = null): NavigationFactory
    {
        return new NavigationFactory($this->registry, $this->factory, $cache);
    }
}
