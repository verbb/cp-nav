<?php

use verbb\cpnav\CpNav;
use verbb\cpnav\nav\customization\CustomizationNode;

it('duplicates all customization values metadata and acknowledgements independently', function() {
    $source = $this->fixtureLayout(['name' => 'Editors', 'permissions' => ['group-b', 'group-a']]);
    $service = CpNav::$plugin->getNavCustomization();
    $nodes = [
        'craft:dashboard' => new CustomizationNode('craft:dashboard', false, 30, '', 'Home', null, null, 'fontIcon:gauge'),
        'manual:docs' => new CustomizationNode('manual:docs', true, 10, '', 'Documentation', 'manual', 'https://example.test/docs', null, 'brand/mark.svg', true),
        'manual:child' => new CustomizationNode('manual:child', false, 20, 'manual:docs', 'Child', 'manual', 'users'),
        'divider:section' => new CustomizationNode('divider:section', true, 40, '', 'Resources', 'divider'),
    ];
    $service->setCustomizationNodes($source->uid, $nodes);
    $service->setAcknowledgedRegistryKeys($source->uid, ['craft:dashboard', 'plugin:cp-nav']);
    $copy = CpNav::$plugin->getLayouts()->duplicateLayout($source, 'Editors copy');
    expect($copy)->not->toBeNull();
    $this->onCleanup(fn() => CpNav::$plugin->getLayouts()->deleteLayout($copy));
    expect($copy->uid)->not->toBe($source->uid);
    expect($copy->name)->toBe('Editors copy');
    expect($copy->permissions)->toBe(['group-b', 'group-a']);
    expect($copy->isDefault)->toBeFalse();
    expect($service->getCustomizationForLayout($copy->uid))->toEqual($nodes);
    expect($service->getAcknowledgedRegistryKeys($copy->uid))->toBe(['craft:dashboard', 'plugin:cp-nav']);
    $service->saveNode($copy->uid, new CustomizationNode('manual:docs', label: 'Changed copy', type: 'manual', url: 'dashboard'));
    $service->removeNode($copy->uid, 'manual:child');
    expect($service->getCustomizationForLayout($source->uid))->toEqual($nodes);
});

it('keeps a new link and divider last when more menu items appear later', function(string $type) {
    $count = 2;
    $this->fixtureProvider(function($event) use (&$count) {
        // Ahead of Craft's last items, where Globals, Categories and most plugins are added.
        foreach (range(1, $count) as $i) {
            array_splice($event->navItems, 1, 0, [['label' => "Provider {$i}", 'url' => "fixture-provider-{$i}"]]);
        }
    });
    $layout = $this->fixtureLayout();
    $created = CpNav::$plugin->getNavBuilderApi()->createNode($layout->id, ['type' => $type, 'currLabel' => 'Last', 'url' => 'dashboard']);
    expect($created)->not->toBeNull();
    $order = fn(): array => array_values(array_map(
        fn($item) => $item->nodeKey,
        array_filter(CpNav::$plugin->getNavBuilder()->getLayoutNavItemsForLayout($layout->id), fn($item) => !$item->getParent()),
    ));
    $before = $order();
    expect(end($before))->toBe($created['key']);

    $count = 7;
    CpNav::$plugin->getNavSources()->invalidate();
    $after = $order();
    expect($after)->toHaveCount(count($before) + 5);
    expect(end($after))->toBe($created['key']);
    expect(array_values(array_intersect($after, $before)))->toBe($before);
})->with(['manual', 'divider']);

it('keeps the menu order when untouched items are renamed or hidden one after another', function() {
    $this->fixtureProvider(function($event) {
        foreach (range(1, 8) as $i) {
            $event->navItems[] = ['label' => "Provider {$i}", 'url' => "fixture-provider-{$i}"];
        }
    });
    CpNav::$plugin->getNavSources()->invalidate();
    $builder = CpNav::$plugin->getNavBuilder();
    $layout = $this->fixtureLayout();
    $order = function() use ($builder, $layout): array {
        $roots = array_filter($builder->getLayoutNavItemsForLayout($layout->id), fn($item) => !$item->getParent());

        return array_values(array_map(fn($item) => $item->nodeKey, $roots));
    };
    $before = $order();
    expect(count($before))->toBeGreaterThan(9);

    // Bottom to top: each save happens above items that already have a stored sort.
    foreach (array_reverse($before) as $index => $key) {
        $item = $builder->getLayoutNavItemByKey($layout->id, $key);

        if ($index % 2) {
            expect($builder->toggleEnabled($layout->id, $item->id, false))->toBeTrue();
        } else {
            $item->currLabel = "Renamed {$index}";
            expect($builder->saveLayoutNavItem($item))->toBeTrue();
        }
        expect($order())->toBe($before);
    }
});

it('keeps the menu order when a newly added item is renamed after a drag', function(int $position) {
    $names = $base = ['dashboard', 'entries', 'assets', 'users', 'utilities', 'settings'];
    $this->fixtureProvider(function($event) use (&$names) {
        $event->navItems = array_map(fn(string $name): array => ['label' => $name, 'url' => "fixture-{$name}"], $names);
    });
    CpNav::$plugin->getNavSources()->invalidate();
    $builder = CpNav::$plugin->getNavBuilder();
    $layout = $this->fixtureLayout();
    $order = fn(): array => array_values(array_map(fn($item) => $item->nodeKey, $builder->getLayoutNavItemsForLayout($layout->id)));
    expect($builder->reorder($layout->id, array_map(
        fn(string $name): array => ['key' => "craft:fixture-{$name}", 'parentKey' => null],
        ['dashboard', 'assets', 'entries', 'users', 'utilities', 'settings'],
    )))->toBeTrue();

    $names = $base;
    array_splice($names, $position, 0, ['blog', 'forms']);
    CpNav::$plugin->getNavSources()->invalidate();
    $before = $order();
    $forms = $builder->getLayoutNavItemByKey($layout->id, 'craft:fixture-forms');
    $forms->currLabel = 'Contact forms';
    expect($builder->saveLayoutNavItem($forms))->toBeTrue();
    expect($order())->toBe($before);
})->with([1, 2, 3]);

it('keeps the place of saved items that a reorder request leaves out', function(string $case) {
    $installed = true;
    $this->fixtureProvider(function($event) use (&$installed) {
        $items = [];

        foreach (['one', 'two', 'three', 'four', 'five'] as $name) {
            if ($name !== 'two' || $installed) {
                $subnav = array_map(fn(int $i): array => ['label' => "{$name} {$i}", 'url' => "fixture-{$name}/{$i}"], range(1, 3));
                $items[] = ['label' => $name, 'url' => "fixture-{$name}", 'subnav' => $subnav];
            }
        }

        $event->navItems = $items;
    });
    CpNav::$plugin->getNavSources()->invalidate();
    $builder = CpNav::$plugin->getNavBuilder();
    $layout = $this->fixtureLayout();
    $order = fn(): array => array_values(array_map(
        fn($item) => $item->nodeKey,
        array_filter($builder->getLayoutNavItemsForLayout($layout->id), fn($item) => !$item->getParent()),
    ));
    // The browser sends every row, with nested items after their parent.
    $payload = function(array $keys) use ($builder, $layout): array {
        $items = [];

        foreach ($keys as $key) {
            $items[] = ['key' => $key, 'parentKey' => null];

            foreach ($builder->getLayoutNavItemByKey($layout->id, $key)->getChildren() as $child) {
                $items[] = ['key' => $child->nodeKey, 'parentKey' => $key];
            }
        }

        return $items;
    };

    if ($case === 'link added in another tab') {
        $created = CpNav::$plugin->getNavBuilderApi()->createNode($layout->id, ['type' => 'manual', 'currLabel' => 'New', 'url' => 'dashboard']);
        $expected = ['craft:fixture-one', 'craft:fixture-two', 'craft:fixture-three', 'craft:fixture-five', 'craft:fixture-four', $created['key']];
        expect($builder->reorder($layout->id, $payload(array_slice($expected, 0, 5))))->toBeTrue();
    } else {
        expect($builder->reorder($layout->id, $payload($order())))->toBeTrue();
        $installed = false;
        CpNav::$plugin->getNavSources()->invalidate();
        $expected = ['craft:fixture-one', 'craft:fixture-two', 'craft:fixture-three', 'craft:fixture-five', 'craft:fixture-four'];
        expect($builder->reorder($layout->id, $payload(array_values(array_diff($expected, ['craft:fixture-two'])))))->toBeTrue();
        $installed = true;
        CpNav::$plugin->getNavSources()->invalidate();
    }

    expect($order())->toBe($expected);
})->with(['link added in another tab', 'plugin disabled for a while']);

it('keeps the place of an omitted item when another item is nested or brought back out', function(string $case) {
    $installed = true;
    $this->fixtureProvider(function($event) use (&$installed) {
        $names = array_filter(['one', 'two', 'three', 'four', 'five', 'six'], fn(string $name): bool => $name !== 'five' || $installed);
        $event->navItems = array_values(array_map(fn(string $name): array => ['label' => $name, 'url' => "fixture-{$name}"], $names));
    });
    CpNav::$plugin->getNavSources()->invalidate();
    $builder = CpNav::$plugin->getNavBuilder();
    $layout = $this->fixtureLayout();
    $order = fn(): array => array_values(array_map(
        fn($item) => $item->currLabel,
        array_filter($builder->getLayoutNavItemsForLayout($layout->id), fn($item) => !$item->getParent()),
    ));
    $payload = fn(array $parents): array => array_map(
        fn(string $name, ?string $parent): array => ['key' => "craft:fixture-{$name}", 'parentKey' => $parent ? "craft:fixture-{$parent}" : null],
        array_keys($parents),
        $parents,
    );
    $flat = ['one' => null, 'two' => null, 'three' => null, 'four' => null, 'five' => null, 'six' => null];
    $nested = ['one' => null, 'two' => 'one', 'three' => 'one', 'four' => null, 'five' => null, 'six' => null];
    [$before, $after] = $case === 'nested' ? [$flat, $nested] : [$nested, $flat];
    expect($builder->reorder($layout->id, $payload($before)))->toBeTrue();

    $installed = false;
    CpNav::$plugin->getNavSources()->invalidate();
    unset($after['five']);
    expect($builder->reorder($layout->id, $payload($after)))->toBeTrue();
    $installed = true;
    CpNav::$plugin->getNavSources()->invalidate();
    expect($order())->toBe($case === 'nested' ? ['one', 'four', 'five', 'six'] : ['one', 'two', 'three', 'four', 'five', 'six']);
})->with(['nested', 'brought back out']);

it('keeps a hidden item hidden when a drag saves it at the top level', function() {
    $subnav = [];
    $this->fixtureProvider(function($event) use (&$subnav) {
        $event->navItems = [
            ['label' => 'Entries', 'url' => 'fixture-entries'],
            ['label' => 'Reports', 'url' => 'fixture-reports', 'subnav' => $subnav],
            ['label' => 'Users', 'url' => 'fixture-users'],
        ];
    });
    CpNav::$plugin->getNavSources()->invalidate();
    $builder = CpNav::$plugin->getNavBuilder();
    $layout = $this->fixtureLayout();
    $payload = fn(array $parents): array => array_map(
        fn(string $key, ?string $parent): array => ['key' => $key, 'parentKey' => $parent],
        array_keys($parents),
        $parents,
    );
    expect($builder->reorder($layout->id, $payload([
        'craft:fixture-entries' => null, 'craft:fixture-reports' => 'craft:fixture-entries', 'craft:fixture-users' => null,
    ])))->toBeTrue();
    expect($builder->toggleEnabled($layout->id, $builder->getLayoutNavItemByKey($layout->id, 'craft:fixture-entries')->id, false))->toBeTrue();

    $subnav = ['sales' => ['label' => 'Sales', 'url' => 'fixture-reports/sales']];
    CpNav::$plugin->getNavSources()->invalidate();
    $reports = fn() => $builder->getLayoutNavItemByKey($layout->id, 'craft:fixture-reports');
    expect($reports()->getParent())->toBeNull()->and((bool)$reports()->enabled)->toBeFalse();
    expect($builder->reorder($layout->id, $payload([
        'craft:fixture-users' => null, 'craft:fixture-entries' => null, 'craft:fixture-reports' => null, 'craft:fixture-reports/sales' => 'craft:fixture-reports',
    ])))->toBeTrue();
    expect((bool)$reports()->enabled)->toBeFalse();
});
