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
use ChamberOrchestra\MenuBundle\Factory\Extension\CounterExtension;
use ChamberOrchestra\MenuBundle\Factory\Extension\RuntimeExtensionInterface;
use ChamberOrchestra\MenuBundle\Factory\Extension\VisibilityExtension;
use ChamberOrchestra\MenuBundle\Factory\Factory;
use ChamberOrchestra\MenuBundle\Menu\Item;
use ChamberOrchestra\MenuBundle\Menu\MenuBuilder;
use ChamberOrchestra\MenuBundle\Navigation\AbstractCachedNavigation;
use ChamberOrchestra\MenuBundle\Navigation\ClosureNavigation;
use ChamberOrchestra\MenuBundle\NavigationFactory;
use ChamberOrchestra\MenuBundle\Registry\NavigationRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Tests the post-cache RuntimeExtensionInterface pipeline.
 */
final class RuntimeExtensionTest extends TestCase
{
    private Factory $factory;
    private NavigationRegistry $registry;
    private CacheInterface $cache;

    protected function setUp(): void
    {
        $this->factory = new Factory();
        $this->registry = $this->createStub(NavigationRegistry::class);
        $this->cache = new TagAwareAdapter(new ArrayAdapter());
    }

    #[Test]
    public function skipTraversalWithoutExtensionsAndRespectCustomIteratorsWithExtensions(): void
    {
        $root = new class('root') extends Item {
            public int $iterations = 0;

            public function getIterator(): \Traversable
            {
                ++$this->iterations;

                yield new Item('virtual');
            }
        };
        $items = $this->createStub(Factory::class);
        $items->method('createItem')->willReturn($root);
        $factory = new NavigationFactory($this->registry, $items, $this->cache);
        $nav = new ClosureNavigation(static function (MenuBuilder $builder): void {
        });

        self::assertSame($root, $factory->create($nav, []));
        self::assertSame(0, $root->iterations);

        $extension = new class implements RuntimeExtensionInterface {
            public array $names = [];

            public function processItem(Item $item): void
            {
                $this->names[] = $item->getName();
            }
        };
        $factory->addRuntimeExtensions([$extension]);
        $factory->create($nav, []);
        self::assertSame(['root', 'virtual'], $extension->names);
        self::assertSame(1, $root->iterations);
    }

    #[Test]
    public function runtimeExtensionAppliesBadgeToItem(): void
    {
        $nav = new class extends AbstractCachedNavigation {
            public function build(MenuBuilder $builder, array $options = []): void
            {
                $builder->add('inbox', ['label' => 'Inbox']);
            }
        };

        $runtimeExt = new class implements RuntimeExtensionInterface {
            public function processItem(Item $item): void
            {
                if ('inbox' === $item->getName()) {
                    $item->setExtra('badge', 42);
                }
            }
        };

        $navFactory = $this->makeFactory($this->cache);
        $navFactory->addRuntimeExtensions([$runtimeExt]);
        $root = $navFactory->create($nav, []);

        self::assertSame(42, $root->getFirstChild()->getBadge());
    }

    #[Test]
    public function runtimeExtensionRunsOnEveryRequest(): void
    {
        $counter = new class {
            public int $count = 0;
        };

        $nav = new class extends AbstractCachedNavigation {
            public int $buildCount = 0;

            public function build(MenuBuilder $builder, array $options = []): void
            {
                ++$this->buildCount;
                $builder->add('scores', ['label' => 'Scores']);
            }
        };

        $runtimeExt = new class($counter) implements RuntimeExtensionInterface {
            public function __construct(private readonly object $counter)
            {
            }

            public function processItem(Item $item): void
            {
                if ('scores' === $item->getName()) {
                    ++$this->counter->count;
                    $item->setExtra('badge', $this->counter->count);
                }
            }
        };

        // First request
        $factory1 = $this->makeFactory($this->cache);
        $factory1->addRuntimeExtensions([$runtimeExt]);
        $root1 = $factory1->create($nav, []);

        // Second request (new factory, same PSR-6 cache)
        $factory2 = $this->makeFactory($this->cache);
        $factory2->addRuntimeExtensions([$runtimeExt]);
        $root2 = $factory2->create($nav, []);

        self::assertSame(1, $nav->buildCount, 'Tree must be built only once (cached)');
        self::assertSame(1, $root1->getFirstChild()->getBadge());
        self::assertSame(2, $root2->getFirstChild()->getBadge());
    }

    #[Test]
    public function runtimeExtensionAppliesToNestedChildren(): void
    {
        $nav = new class extends AbstractCachedNavigation {
            public function build(MenuBuilder $builder, array $options = []): void
            {
                $builder
                    ->add('compositions', ['label' => 'Compositions'])
                    ->children()
                        ->add('rehearsals', ['label' => 'Rehearsals'])
                    ->end();
            }
        };

        $runtimeExt = new class implements RuntimeExtensionInterface {
            public function processItem(Item $item): void
            {
                if ('rehearsals' === $item->getName()) {
                    $item->setExtra('badge', 5);
                }
            }
        };

        $navFactory = $this->makeFactory();
        $navFactory->addRuntimeExtensions([$runtimeExt]);
        $root = $navFactory->create($nav, []);

        $rehearsals = $root->getFirstChild()->getFirstChild();
        self::assertSame(5, $rehearsals->getBadge());
    }

    #[Test]
    public function multipleRuntimeExtensionsAreApplied(): void
    {
        $nav = new class extends AbstractCachedNavigation {
            public function build(MenuBuilder $builder, array $options = []): void
            {
                $builder
                    ->add('inbox', ['label' => 'Inbox'])
                    ->add('instruments', ['label' => 'Instruments']);
            }
        };

        $ext1 = new class implements RuntimeExtensionInterface {
            public function processItem(Item $item): void
            {
                if ('inbox' === $item->getName()) {
                    $item->setExtra('badge', 10);
                }
            }
        };

        $ext2 = new class implements RuntimeExtensionInterface {
            public function processItem(Item $item): void
            {
                if ('instruments' === $item->getName()) {
                    $item->setExtra('badge', 7);
                }
            }
        };

        $navFactory = $this->makeFactory();
        $navFactory->addRuntimeExtensions([$ext1, $ext2]);
        $root = $navFactory->create($nav, []);

        self::assertSame(10, $root->getFirstChild()->getBadge());
        self::assertSame(7, $root->getLastChild()->getBadge());
    }

    #[Test]
    public function closureOptionsSurviveSerializingCacheAndAreRecomputedPerFactory(): void
    {
        $dir = \sys_get_temp_dir().'/menu_closure_'.\bin2hex(\random_bytes(4));
        $cache = new TagAwareAdapter(new FilesystemAdapter('t', 0, $dir));
        $state = new \stdClass();
        $state->n = 0;

        $nav = new class($state) extends AbstractCachedNavigation {
            public int $buildCount = 0;

            public function __construct(private readonly \stdClass $state)
            {
                parent::__construct();
            }

            public function build(MenuBuilder $builder, array $options = []): void
            {
                ++$this->buildCount;
                $state = $this->state;
                $builder->add('inbox', [
                    'label' => 'v'.$this->buildCount,
                    'badge' => static fn (): int => $state->n,
                    'visible' => static fn (): bool => 0 === $state->n % 2,
                    'counters' => ['new' => static fn (): int => $state->n * 10, 'static' => 3],
                ]);
            }
        };

        try {
            $make = function () use ($cache): NavigationFactory {
                $f = $this->makeFactory($cache);
                $f->addRuntimeExtensions([new BadgeExtension(), new VisibilityExtension(), new CounterExtension()]);

                return $f;
            };

            $state->n = 1;
            $first = $make()->create($nav, [])->getFirstChild();
            self::assertSame(1, $first->getBadge());
            self::assertSame('v1', $first->getLabel());

            $state->n = 2;
            $inbox = $make()->create($nav, [])->getFirstChild();
            self::assertSame(2, $inbox->getBadge());
            self::assertTrue($inbox->getExtra('visible'));
            self::assertSame(['new' => 20, 'static' => 3], $inbox->getExtra('counters'));
            self::assertSame('v1', $inbox->getLabel(), 'Static part is served from the cache');

            $state->n = 3;
            $inbox = $make()->create($nav, [])->getFirstChild();
            self::assertSame(3, $inbox->getBadge());
            self::assertFalse($inbox->getExtra('visible'));
            self::assertSame(['new' => 30, 'static' => 3], $inbox->getExtra('counters'));
        } finally {
            new \Symfony\Component\Filesystem\Filesystem()->remove($dir);
        }
    }

    private function makeFactory(?CacheInterface $cache = null): NavigationFactory
    {
        return new NavigationFactory($this->registry, $this->factory, $cache);
    }
}
