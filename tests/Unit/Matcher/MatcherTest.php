<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Matcher;

use ChamberOrchestra\MenuBundle\Matcher\Matcher;
use ChamberOrchestra\MenuBundle\Matcher\Voter\VoterInterface;
use ChamberOrchestra\MenuBundle\Menu\Item;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MatcherTest extends TestCase
{
    private Matcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new Matcher();
    }

    #[Test]
    public function nestedMatchDoesNotSkipLazyVotersForTheOuterItem(): void
    {
        $outer = new Item('outer');
        $inner = new Item('inner');
        $first = $this->createStub(VoterInterface::class);
        $first->method('matchItem')->willReturnCallback(function (Item $item) use ($outer, $inner): ?bool {
            if ($outer === $item) {
                self::assertFalse($this->matcher->isCurrent($inner));
            }

            return null;
        });
        $second = $this->createStub(VoterInterface::class);
        $second->method('matchItem')->willReturnCallback(static fn (Item $item): bool => $outer === $item);
        $this->matcher->addVoters(new \ArrayObject([$first, $second, $this->makeVoter(false)]));

        self::assertTrue($this->matcher->isCurrent($outer));
        self::assertFalse($this->matcher->isCurrent($inner));
    }

    #[Test]
    public function taggedVotersResolveOncePerResetAndStayLazyUntilNeeded(): void
    {
        $first = $this->createStub(VoterInterface::class);
        $first->method('matchItem')->willReturnCallback(static fn (Item $item): ?bool => 'hit' === $item->getName() ? true : null);
        $second = $this->makeVoter(false);
        $voters = new class($first, $second) implements \IteratorAggregate {
            public array $resolved = [];

            public function __construct(private VoterInterface $first, private VoterInterface $second)
            {
            }

            public function getIterator(): \Traversable
            {
                $this->resolved[] = 'first';
                yield $this->first;
                $this->resolved[] = 'second';
                yield $this->second;
            }
        };
        $this->matcher->addVoters($voters);
        self::assertSame([], $voters->resolved);
        self::assertTrue($this->matcher->isCurrent(new Item('hit')));
        self::assertSame(['first'], $voters->resolved);
        self::assertFalse($this->matcher->isCurrent(new Item('first miss')));
        self::assertFalse($this->matcher->isCurrent(new Item('second miss')));
        self::assertSame(['first', 'second'], $voters->resolved);

        $this->matcher->reset();
        self::assertTrue($this->matcher->isCurrent(new Item('hit')));
        self::assertSame(['first', 'second', 'first'], $voters->resolved);
    }

    #[Test]
    public function aOneShotVoterGeneratorWorksForMultipleItemsAndAfterReset(): void
    {
        $voters = (function (): \Generator {
            yield $this->makeVoter(null);
            yield $this->makeVoter(true);
        })();
        $this->matcher->addVoters($voters);
        self::assertTrue($this->matcher->isCurrent(new Item('a')));
        self::assertTrue($this->matcher->isCurrent(new Item('b')));
        $this->matcher->reset();
        self::assertTrue($this->matcher->isCurrent(new Item('c')));
    }

    #[Test]
    public function replacingVotersInvalidatesPreviousVotes(): void
    {
        $item = new Item('same');
        $this->matcher->addVoters([$this->makeVoter(false)]);
        self::assertFalse($this->matcher->isCurrent($item));
        $this->matcher->addVoters([$this->makeVoter(true)]);
        self::assertTrue($this->matcher->isCurrent($item));
    }

    #[Test]
    public function aLeafCanGainChildrenWhileItsVoteIsBeingEvaluated(): void
    {
        $branch = new Item('branch');
        $root = new Item('root')->add($branch);
        $voter = $this->createStub(VoterInterface::class);
        $voter->method('matchItem')->willReturnCallback(static function (Item $item) use ($branch): bool {
            if ($item === $branch) {
                $branch->add(new Item('new'));
            }

            return 'new' === $item->getName();
        });
        $this->matcher->addVoters([$voter]);
        self::assertTrue($this->matcher->isAncestor($root));
    }

    #[Test]
    public function customMatchersStillObserveRecursionIntoLeaves(): void
    {
        $matcher = new class extends Matcher {
            public function isAncestor(Item $item, ?int $depth = null): bool
            {
                return 'leaf' === $item->getName() || parent::isAncestor($item, $depth);
            }
        };
        self::assertTrue($matcher->isAncestor(new Item('root')->add(new Item('leaf'))));
    }

    #[Test]
    public function depthLimitSkipsGrandchildrenAndChecksFollowingSiblings(): void
    {
        $root = new Item('root');
        $branch = new Item('branch');
        $branch->add(new Item('deep'));
        $root->add($branch);
        $voter = $this->createStub(VoterInterface::class);
        $voter->method('matchItem')->willReturnCallback(static fn (Item $item): bool => 'branch' !== $item->getName());
        $this->matcher->addVoters([$voter]);

        self::assertFalse($this->matcher->isAncestor($root, 1));
        self::assertTrue($this->matcher->isAncestor($root, 2));
        $root->add(new Item('later'));
        self::assertTrue($this->matcher->isAncestor($root, 1));
    }

    #[Test]
    public function cachedFalseRemainsDistinctFromAnUnseenItemUntilReset(): void
    {
        $voter = $this->createMock(VoterInterface::class);
        $voter->expects(self::exactly(2))->method('matchItem')->willReturn(false, true);
        $this->matcher->addVoters([$voter]);
        $item = new Item('root');
        self::assertFalse($this->matcher->isCurrent($item));
        self::assertFalse($this->matcher->isCurrent($item));
        $this->matcher->reset();
        self::assertTrue($this->matcher->isCurrent($item));
    }

    #[Test]
    public function cacheDoesNotRetainDiscardedItems(): void
    {
        $item = new Item('temporary');
        $reference = \WeakReference::create($item);
        self::assertFalse($this->matcher->isCurrent($item));
        self::assertFalse($this->matcher->isCurrent($item));
        unset($item);
        self::assertNull($reference->get());
    }

    #[Test]
    public function isCurrentReturnsFalseWithNoVoters(): void
    {
        self::assertFalse($this->matcher->isCurrent(new Item('home')));
    }

    #[Test]
    public function isCurrentReturnsFalseWhenAllVotersAbstain(): void
    {
        $this->matcher->addVoters([$this->makeVoter(null), $this->makeVoter(null)]);

        self::assertFalse($this->matcher->isCurrent(new Item('home')));
    }

    #[Test]
    public function isCurrentReturnsTrueWhenVoterVotesYes(): void
    {
        $this->matcher->addVoters([$this->makeVoter(true)]);

        self::assertTrue($this->matcher->isCurrent(new Item('home')));
    }

    #[Test]
    public function isCurrentReturnsFalseWhenVoterVotesNo(): void
    {
        $this->matcher->addVoters([$this->makeVoter(false)]);

        self::assertFalse($this->matcher->isCurrent(new Item('home')));
    }

    #[Test]
    public function isCurrentStopsAtFirstDecisiveVoter(): void
    {
        $decisive = $this->makeVoter(true);
        $neverCalled = $this->createMock(VoterInterface::class);
        $neverCalled->expects(self::never())->method('matchItem');

        $this->matcher->addVoters([$decisive, $neverCalled]);
        $this->matcher->isCurrent(new Item('home'));
    }

    #[Test]
    public function isCurrentCachesResultAndCallsVoterOnlyOnce(): void
    {
        $voter = $this->createMock(VoterInterface::class);
        $voter->expects(self::once())->method('matchItem')->willReturn(true);
        $this->matcher->addVoters([$voter]);

        $item = new Item('home');
        self::assertTrue($this->matcher->isCurrent($item));
        self::assertTrue($this->matcher->isCurrent($item));
    }

    #[Test]
    public function clearInvalidatesCacheAndReVotes(): void
    {
        $voter = $this->createMock(VoterInterface::class);
        $voter->expects(self::exactly(2))->method('matchItem')->willReturn(false);
        $this->matcher->addVoters([$voter]);

        $item = new Item('home');
        $this->matcher->isCurrent($item);
        self::assertFalse($this->matcher->isCurrent($item));
        $this->matcher->clear();
        $this->matcher->isCurrent($item); // voter called again
    }

    #[Test]
    public function isAncestorReturnsFalseWhenNoChildIsCurrent(): void
    {
        $this->matcher->addVoters([$this->makeVoter(null)]);

        $parent = new Item('parent');
        $parent->add(new Item('child'));

        self::assertFalse($this->matcher->isAncestor($parent));
    }

    #[Test]
    public function isAncestorReturnsTrueWhenDirectChildIsCurrent(): void
    {
        $child = new Item('child');
        $parent = new Item('parent');
        $parent->add($child);

        $voter = $this->createStub(VoterInterface::class);
        $voter->method('matchItem')
            ->willReturnCallback(static fn (Item $item) => $item === $child ? true : null);
        $this->matcher->addVoters([$voter]);

        self::assertTrue($this->matcher->isAncestor($parent));
    }

    #[Test]
    public function isAncestorReturnsFalseWithDepthZero(): void
    {
        $child = new Item('child');
        $parent = new Item('parent');
        $parent->add($child);
        $this->matcher->addVoters([$this->makeVoter(true)]);

        self::assertFalse($this->matcher->isAncestor($parent, depth: 0));
    }

    #[Test]
    public function isAncestorRespectsDepthLimit(): void
    {
        $grandchild = new Item('grandchild');
        $child = new Item('child');
        $child->add($grandchild);
        $parent = new Item('parent');
        $parent->add($child);

        $voter = $this->createStub(VoterInterface::class);
        $voter->method('matchItem')
            ->willReturnCallback(static fn (Item $item) => $item === $grandchild ? true : null);
        $this->matcher->addVoters([$voter]);

        self::assertFalse($this->matcher->isAncestor($parent, depth: 1));
        $this->matcher->clear();
        self::assertTrue($this->matcher->isAncestor($parent, depth: 2));
    }

    #[Test]
    public function isAncestorIsTrueForGrandchildWithUnlimitedDepth(): void
    {
        $grandchild = new Item('grandchild');
        $child = new Item('child');
        $child->add($grandchild);
        $parent = new Item('parent');
        $parent->add($child);

        $voter = $this->createStub(VoterInterface::class);
        $voter->method('matchItem')
            ->willReturnCallback(static fn (Item $item) => $item === $grandchild ? true : null);
        $this->matcher->addVoters([$voter]);

        self::assertTrue($this->matcher->isAncestor($parent));
    }

    private function makeVoter(?bool $result): VoterInterface
    {
        $voter = $this->createStub(VoterInterface::class);
        $voter->method('matchItem')->willReturn($result);

        return $voter;
    }
}
