<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Menu;

use ChamberOrchestra\MenuBundle\Menu\Item;
use Doctrine\Common\Collections\Collection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ItemTest extends TestCase
{
    #[Test]
    public function callbackPathsDoNotLeakParentSegmentsAcrossBranches(): void
    {
        $fn = static fn (): int => 7;
        $options = [
            'attributes' => ['plain' => [1, 2], 'icon' => [4 => ['label' => $fn]]],
            'extras' => [2 => $fn, 'tree' => ['leaf' => $fn]],
            'badge' => $fn,
        ];
        $item = new Item('multi', $options);
        $payload = $item->__serialize();
        self::assertSame([
            ['attributes', 'icon', 4, 'label'],
            ['extras', 2],
            ['extras', 'tree', 'leaf'],
            ['badge'],
        ], $payload['closures']);
        self::assertSame($options['attributes'], $item->getOption('attributes'));
        $copy = \unserialize(\serialize($item));
        self::assertSame($payload, $copy->__serialize());
        $copy->restoreClosures($item);
        self::assertSame($options['extras'], $copy->getOption('extras'));
    }

    #[Test]
    public function prependReindexesSparseKeysAndLeavesTheOldCollectionAlone(): void
    {
        $item = new Item('root');
        $original = $item->getChildren();
        $original->set(15, $last = new Item('last'));
        $item->add($first = new Item('first'), prepend: true);
        self::assertSame([$first, $last], $item->getChildren()->toArray());
        self::assertSame([15 => $last], $original->toArray());
    }

    #[Test]
    public function cachedCallbacksRestoreSingleAndNestedPathsIncludingExplicitNull(): void
    {
        $item = new Item('entry', [
            'badge' => static fn (): int => 2,
            'extras' => ['tree' => [3 => static fn (): int => 8]],
            'tail' => static fn (): int => 4,
        ]);
        $cached = \unserialize(\serialize($item));
        self::assertSame([['badge'], ['extras', 'tree', 3], ['tail']], $cached->__serialize()['closures']);
        $cached->restoreClosures(new Item('entry', ['badge' => null, 'extras' => ['tree' => [3 => 7]], 'tail' => 4]));
        self::assertNull($cached->getOption('badge', 'absent'));
        self::assertSame([3 => 7], $cached->getExtra('tree'));
        self::assertSame(4, $cached->getOption('tail'));
        self::assertFalse($cached->hasPendingClosures());
    }

    #[Test]
    public function constructorSnapshotsReferencedAttributeArrays(): void
    {
        $attributes = ['class' => 'initial'];
        $item = new Item('link', ['attributes' => &$attributes]);
        $attributes['class'] = 'changed';
        self::assertSame(['class' => 'initial'], $item->getOption('attributes'));
    }

    #[Test]
    public function sparseAttributesAndExplicitNullOverrideDefaults(): void
    {
        $attributes = [5 => 'active', 'data' => ['id' => 42]];
        $item = new Item('entry', ['attributes' => $attributes, 'uri' => null]);
        self::assertSame($attributes, $item->getOption('attributes'));
        self::assertNull($item->getOption('uri', 'missing'));
        self::assertSame([], new Item('root')->getOption('attributes'));
    }

    #[Test]
    public function repeatedExtraWritesPreserveCallerOptionsAndSnapshots(): void
    {
        $options = ['extras' => ['badge' => 2, 'visible' => false]];
        $item = new Item('home', $options);
        $snapshot = $item->getOption('extras');
        $item->setExtra('badge', 3)->setExtra('counters', ['unread' => 5]);
        self::assertSame(['badge' => 2, 'visible' => false], $options['extras']);
        self::assertSame($options['extras'], $snapshot);
        self::assertSame(['badge' => 3, 'visible' => false, 'counters' => ['unread' => 5]], $item->getOption('extras'));
    }

    #[Test]
    public function serializationOnlyStripsCallbacksAndPreservesPendingPathsAcrossCacheWrites(): void
    {
        $options = [
            'routes' => [['route' => 'home', 'route_params' => ['id' => 1]]],
            'extras' => ['badges' => [2 => static fn (): int => 7, 6 => 'static']],
        ];
        $item = new Item('home', $options);
        $data = $item->__serialize();

        self::assertSame($options['routes'], $data['options']['routes']);
        self::assertSame([2 => null, 6 => 'static'], $data['options']['extras']['badges']);
        self::assertSame([['extras', 'badges', 2]], $data['closures']);
        self::assertSame($options['extras'], $item->getOption('extras'));

        /** @var Item $restored */
        $restored = \unserialize(\serialize($item));
        self::assertSame($data, $restored->__serialize());
        $restored->restoreClosures($item);
        self::assertSame($options['extras'], $restored->getOption('extras'));
    }

    #[Test]
    public function getName(): void
    {
        self::assertSame('home', new Item('home')->getName());
    }

    #[Test]
    public function getLabelDefaultsToEmpty(): void
    {
        self::assertSame('', new Item('home')->getLabel());
    }

    #[Test]
    public function getLabel(): void
    {
        self::assertSame('Home', new Item('home', ['label' => 'Home'])->getLabel());
    }

    #[Test]
    public function setLabelUpdatesLabel(): void
    {
        $item = new Item('home', ['label' => 'Home']);
        $result = $item->setLabel('Dashboard');

        self::assertSame($item, $result);
        self::assertSame('Dashboard', $item->getLabel());
    }

    #[Test]
    public function setLabelSetsLabelWhenNoneExists(): void
    {
        $item = new Item('home');
        $item->setLabel('Homepage');

        self::assertSame('Homepage', $item->getLabel());
    }

    #[Test]
    public function getUriDefaultsToNull(): void
    {
        self::assertNull(new Item('home')->getUri());
    }

    #[Test]
    public function getUri(): void
    {
        self::assertSame('/home', new Item('home', ['uri' => '/home'])->getUri());
    }

    #[Test]
    public function getRolesDefaultsToEmpty(): void
    {
        self::assertSame([], new Item('home')->getRoles());
    }

    #[Test]
    public function getRoles(): void
    {
        self::assertSame(['ROLE_ADMIN'], new Item('home', ['roles' => ['ROLE_ADMIN']])->getRoles());
    }

    #[Test]
    public function getOptionReturnsFallbackForMissingKey(): void
    {
        self::assertSame('default', new Item('home')->getOption('missing', 'default'));
    }

    #[Test]
    public function getOptionReturnsFallbackWhenKeyMissingAndDefaultIsNull(): void
    {
        self::assertNull(new Item('home')->getOption('missing'));
    }

    #[Test]
    public function getOptionReturnsFalseWhenStoredAsFalse(): void
    {
        // array_key_exists check must distinguish false from missing
        $item = new Item('home', ['flag' => false]);
        self::assertFalse($item->getOption('flag', 'should-not-use-this'));
    }

    #[Test]
    public function isSectionFalseByDefault(): void
    {
        self::assertFalse(new Item('home')->isSection());
    }

    #[Test]
    public function isSection(): void
    {
        self::assertTrue(new Item('section', [], true)->isSection());
    }

    #[Test]
    public function addAppendsAndReturnsSelf(): void
    {
        $item = new Item('root');
        $child = new Item('child');

        $result = $item->add($child);

        self::assertSame($item, $result);
        self::assertCount(1, $item);
        self::assertSame($child, $item->getFirstChild());
    }

    #[Test]
    public function addAppendsByDefault(): void
    {
        $item = new Item('root');
        $first = new Item('first');
        $second = new Item('second');
        $item->add($first);
        $item->add($second);

        self::assertSame($first, $item->getFirstChild());
        self::assertSame($second, $item->getLastChild());
    }

    #[Test]
    public function addWithPrependInsertsAtFront(): void
    {
        $item = new Item('root');
        $item->add(new Item('a'));
        $item->add(new Item('b'), prepend: true);

        self::assertSame('b', $item->getFirstChild()->getName());
        self::assertSame('a', $item->getLastChild()->getName());
    }

    #[Test]
    public function getFirstChildReturnsNullForEmpty(): void
    {
        self::assertNull(new Item('root')->getFirstChild());
    }

    #[Test]
    public function getLastChildReturnsNullForEmpty(): void
    {
        self::assertNull(new Item('root')->getLastChild());
    }

    #[Test]
    public function countReflectsChildren(): void
    {
        $item = new Item('root');
        self::assertSame(0, $item->count());
        $item->add(new Item('a'));
        $item->add(new Item('b'));
        self::assertSame(2, $item->count());
    }

    #[Test]
    public function getChildrenReturnsDoctrineCollection(): void
    {
        self::assertInstanceOf(Collection::class, new Item('root')->getChildren());
    }

    #[Test]
    public function isIterableViaForeach(): void
    {
        $item = new Item('root');
        $child = new Item('child');
        $item->add($child);

        $collected = [];
        foreach ($item as $c) {
            $collected[] = $c;
        }

        self::assertSame([$child], $collected);
    }

    #[Test]
    public function setExtraAddsToExtras(): void
    {
        $item = new Item('scores');
        $result = $item->setExtra('badge', 7);

        self::assertSame($item, $result);
        self::assertSame(7, $item->getBadge());
    }

    #[Test]
    public function setExtraPreservesExistingExtras(): void
    {
        $item = new Item('scores', ['extras' => ['icon' => 'rehearsal']]);
        $item->setExtra('badge', 3);

        self::assertSame('rehearsal', $item->getOption('extras')['icon']);
        self::assertSame(3, $item->getBadge());
    }

    #[Test]
    public function setExtraOverwritesExistingKey(): void
    {
        $item = new Item('scores', ['extras' => ['badge' => 1]]);
        $item->setExtra('badge', 99);

        self::assertSame(99, $item->getBadge());
    }

    #[Test]
    public function serializationRoundTripPreservesAllFields(): void
    {
        $original = new Item('root', ['label' => 'Root', 'roles' => ['ROLE_ADMIN']], true);
        $child = new Item('child', ['label' => 'Child']);
        $original->add($child);

        /** @var Item $restored */
        $restored = \unserialize(\serialize($original));

        self::assertSame('root', $restored->getName());
        self::assertSame('Root', $restored->getLabel());
        self::assertTrue($restored->isSection());
        self::assertSame(['ROLE_ADMIN'], $restored->getRoles());
        self::assertCount(1, $restored);
        self::assertSame('child', $restored->getFirstChild()->getName());
        self::assertSame('Child', $restored->getFirstChild()->getLabel());
    }

    #[Test]
    public function serializationPreservesSectionFalse(): void
    {
        $item = new Item('item', [], false);
        $restored = \unserialize(\serialize($item));

        self::assertFalse($restored->isSection());
    }

    #[Test]
    public function serializationPreservesNestedChildren(): void
    {
        $root = new Item('root');
        $child = new Item('child');
        $grandchild = new Item('grandchild');
        $child->add($grandchild);
        $root->add($child);

        /** @var Item $restored */
        $restored = \unserialize(\serialize($root));

        self::assertCount(1, $restored);
        self::assertCount(1, $restored->getFirstChild());
        self::assertSame('grandchild', $restored->getFirstChild()->getFirstChild()->getName());
    }
}
