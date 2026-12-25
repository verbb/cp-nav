<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\cpnav\CpNav;
use verbb\cpnav\nav\builder\NavTreeReparent;
use verbb\cpnav\nav\customization\CustomizationNode;
use verbb\cpnav\nav\resolve\NavResolver;
use verbb\cpnav\nav\sources\NavNode;
use verbb\cpnav\nav\sources\NodeKey;

describe('NavResolver', function() {
    it('inserts new nav source nodes at default positions when customization is empty', function() {
        AdminUser::login();
        CpRequestContext::activate();

        $registry = CpNav::$plugin->getNavSourceBuilder()->build();
        $resolved = (new NavResolver())->resolve($registry, []);

        $keys = array_map(fn($node) => $node->key, $resolved);

        expect($keys)->toContain(NodeKey::craft('dashboard'));
        expect($resolved[0]->key)->toBe(NodeKey::craft('dashboard'));
    });

    it('respects customization reordering among siblings', function() {
        AdminUser::login();
        CpRequestContext::activate();

        $registry = CpNav::$plugin->getNavSourceBuilder()->build();
        $topLevel = array_slice($registry, 0, 2);
        expect(count($topLevel))->toBe(2);

        [$second, $first] = [$topLevel[1], $topLevel[0]];

        $overlay = [
            $first->key => new CustomizationNode($first->key, true, 200),
            $second->key => new CustomizationNode($second->key, true, 50),
        ];

        $resolved = (new NavResolver())->resolve($registry, $overlay);
        $topLevelResolved = array_values(array_filter($resolved, fn($n) => $n->parentKey === null));
        $topKeys = array_map(fn($n) => $n->key, $topLevelResolved);

        $posFirst = array_search($first->key, $topKeys, true);
        $posSecond = array_search($second->key, $topKeys, true);

        expect($posSecond)->toBeLessThan($posFirst);
    });

    it('keeps disabled nodes in the resolved tree for the admin builder', function() {
        AdminUser::login();
        CpRequestContext::activate();

        $registry = CpNav::$plugin->getNavSourceBuilder()->build();
        $utilitiesKey = NodeKey::craft('utilities');

        $overlay = [
            $utilitiesKey => new CustomizationNode($utilitiesKey, false, 500),
        ];

        $resolved = (new NavResolver())->resolve($registry, $overlay);
        $utilities = array_values(array_filter($resolved, fn($node) => $node->key === $utilitiesKey));

        expect($utilities)->toHaveCount(1);
        expect($utilities[0]->enabled)->toBeFalse();
    });

    it('ignores stale customization keys that are no longer in nav sources', function() {
        AdminUser::login();
        CpRequestContext::activate();

        $registry = CpNav::$plugin->getNavSourceBuilder()->build();
        $overlay = [
            'plugin:removed-plugin' => new CustomizationNode('plugin:removed-plugin', true, 10),
        ];

        $resolved = (new NavResolver())->resolve($registry, $overlay);
        $keys = array_map(fn($node) => $node->key, $resolved);

        expect($keys)->not->toContain('plugin:removed-plugin');
    });

    it('inserts a newly appeared registry key between frozen default-sibling sorts', function() {
        // Overlay frozen before Entries existed: Assets still holds sort 20 (old slot 2).
        // Absolute defaultOrder*10 would also give Entries 20 → assets wins the key tie-break.
        $registry = [
            new NavNode('craft:dashboard', 'craft', 'Dashboard', 'dashboard', 'gauge', 1, null),
            new NavNode('craft:entries', 'craft', 'Entries', 'content/entries', 'newspaper', 2, null),
            new NavNode('craft:assets', 'craft', 'Assets', 'assets', 'image', 3, null),
            new NavNode('craft:users', 'craft', 'Users', 'users', 'user-group', 4, null),
        ];

        $overlay = [
            'craft:dashboard' => new CustomizationNode('craft:dashboard', true, 10),
            'craft:assets' => new CustomizationNode('craft:assets', true, 20),
            'craft:users' => new CustomizationNode('craft:users', true, 30),
        ];

        $resolved = (new NavResolver())->resolve($registry, $overlay);
        $topKeys = array_map(
            fn($n) => $n->key,
            array_values(array_filter($resolved, fn($n) => $n->parentKey === null)),
        );

        expect($topKeys)->toBe([
            'craft:dashboard',
            'craft:entries',
            'craft:assets',
            'craft:users',
        ]);
    });

    it('inserts multiple new registry keys in Craft order between frozen siblings', function() {
        $registry = [
            new NavNode('craft:dashboard', 'craft', 'Dashboard', 'dashboard', 'gauge', 1, null),
            new NavNode('craft:entries', 'craft', 'Entries', 'content/entries', 'newspaper', 2, null),
            new NavNode('craft:categories', 'craft', 'Categories', 'categories', 'sitemap', 3, null),
            new NavNode('craft:assets', 'craft', 'Assets', 'assets', 'image', 4, null),
        ];

        $overlay = [
            'craft:dashboard' => new CustomizationNode('craft:dashboard', true, 10),
            'craft:assets' => new CustomizationNode('craft:assets', true, 20),
        ];

        $resolved = (new NavResolver())->resolve($registry, $overlay);
        $topKeys = array_map(
            fn($n) => $n->key,
            array_values(array_filter($resolved, fn($n) => $n->parentKey === null)),
        );

        expect($topKeys)->toBe([
            'craft:dashboard',
            'craft:entries',
            'craft:categories',
            'craft:assets',
        ]);
    });

    it('opens an integer gap when frozen sibling sorts are adjacent', function() {
        $registry = [
            new NavNode('craft:dashboard', 'craft', 'Dashboard', 'dashboard', 'gauge', 1, null),
            new NavNode('craft:entries', 'craft', 'Entries', 'content/entries', 'newspaper', 2, null),
            new NavNode('craft:assets', 'craft', 'Assets', 'assets', 'image', 3, null),
        ];

        $overlay = [
            'craft:dashboard' => new CustomizationNode('craft:dashboard', true, 10),
            'craft:assets' => new CustomizationNode('craft:assets', true, 11),
        ];

        $resolved = (new NavResolver())->resolve($registry, $overlay);
        $top = array_values(array_filter($resolved, fn($n) => $n->parentKey === null));
        $byKey = [];
        foreach ($top as $node) {
            $byKey[$node->key] = $node->sort;
        }

        expect(array_map(fn($n) => $n->key, $top))->toBe([
            'craft:dashboard',
            'craft:entries',
            'craft:assets',
        ]);
        expect($byKey['craft:entries'])->toBeGreaterThan($byKey['craft:dashboard']);
        expect($byKey['craft:entries'])->toBeLessThan($byKey['craft:assets']);
    });
});

it('preserves native sibling spacing and nesting when resolving an empty overlay', function() {
    $registry = [
        new NavNode('craft:b', 'craft', 'B', 'b', null, 7, null),
        new NavNode('craft:c', 'craft', 'C', 'c', null, 7, null),
        new NavNode('craft:a', 'craft', 'A', 'a', null, 3, null, [
            new NavNode('craft:a/two', 'craft', 'Two', 'a/two', null, 8, 'craft:a'),
            new NavNode('craft:a/one', 'craft', 'One', 'a/one', null, 2, 'craft:a'),
        ]),
    ];
    $resolved = (new NavResolver())->resolve($registry);
    expect(array_map(fn($n) => [$n->key, $n->sort, $n->parentKey, $n->label, $n->url], $resolved))->toBe([
        ['craft:a', 30, null, 'A', 'a'], ['craft:b', 40, null, 'B', 'b'], ['craft:c', 40, null, 'C', 'c'],
        ['craft:a/one', 20, 'craft:a', 'One', 'a/one'], ['craft:a/two', 30, 'craft:a', 'Two', 'a/two'],
    ]);
});

it('places dividers and the items saved under them after their former parent', function(bool $enabled) {
    $registry = [
        new NavNode('craft:a', 'craft', 'A', 'a', null, 1, null),
        new NavNode('craft:shop', 'craft', 'Shop', 'shop', null, 2, null, [
            new NavNode('craft:shop/one', 'craft', 'One', 'shop/one', null, 1, 'craft:shop'),
            new NavNode('craft:shop/two', 'craft', 'Two', 'shop/two', null, 2, 'craft:shop'),
        ]),
        new NavNode('craft:b', 'craft', 'B', 'b', null, 3, null),
        new NavNode('craft:c', 'craft', 'C', 'c', null, 4, null),
    ];
    $overlay = [
        'craft:a' => new CustomizationNode('craft:a', true, 10, ''),
        'craft:shop' => new CustomizationNode('craft:shop', $enabled, 20, ''),
        'craft:shop/one' => new CustomizationNode('craft:shop/one', true, 10, 'craft:shop'),
        'divider:stock' => new CustomizationNode('divider:stock', true, 20, 'craft:shop', 'Stock', 'divider'),
        'craft:shop/two' => new CustomizationNode('craft:shop/two', true, 30, 'craft:shop'),
        'divider:library' => new CustomizationNode('divider:library', true, 30, '', 'Library', 'divider'),
        'craft:b' => new CustomizationNode('craft:b', true, 10, 'divider:library'),
        'craft:c' => new CustomizationNode('craft:c', true, 40, ''),
    ];
    $resolved = (new NavResolver())->resolve($registry, $overlay);
    $roots = array_values(array_filter($resolved, fn($node) => $node->parentKey === null));

    expect(array_column($roots, 'key'))->toBe(['craft:a', 'craft:shop', 'divider:stock', 'divider:library', 'craft:b', 'craft:c']);
    expect(array_column($resolved, 'enabled', 'key')['divider:stock'])->toBe($enabled);
    expect(array_column($resolved, 'enabled', 'key')['craft:b'])->toBeTrue();
    expect(array_column($resolved, 'parentKey', 'key')['craft:shop/two'])->toBe('craft:shop');
})->with([true, false]);

it('keeps equal-order peers separate from insertion anchors and follows shifted future sorts', function() {
    $registry = [];
    foreach (['a' => 1, 'b' => 2, 'c' => 2, 'd' => 3, 'e' => 4] as $key => $order) {
        $registry[] = new NavNode('craft:' . $key, 'craft', strtoupper($key), $key, null, $order, null);
    }
    $overlay = [
        'craft:a' => new CustomizationNode('craft:a', true, 10),
        'craft:c' => new CustomizationNode('craft:c', true, 20),
        'craft:e' => new CustomizationNode('craft:e', true, 21),
    ];
    $resolver = new NavResolver();
    expect(array_map(fn($node) => [$node->key, $node->sort], $resolver->resolve($registry, $overlay)))->toBe([
        ['craft:a', 10], ['craft:b', 15], ['craft:c', 20], ['craft:d', 21], ['craft:e', 22],
    ]);
    $overlay['craft:c'] = new CustomizationNode('craft:c', true, 20, 'craft:e');
    $roots = array_values(array_filter($resolver->resolve($registry, $overlay), fn($node) => $node->parentKey === null));
    expect(array_map(fn($node) => [$node->key, $node->sort], $roots))->toBe([
        ['craft:a', 10], ['craft:b', 15], ['craft:d', 18], ['craft:e', 21],
    ]);
});

it('shows a nested item at the top level while its provider gives it submenu items', function() {
    $tree = fn(array $children) => [
        new NavNode('craft:entries', 'craft', 'Entries', 'content/entries', 'newspaper', 1, null),
        new NavNode('craft:assets', 'craft', 'Assets', 'assets', 'image', 2, null),
        new NavNode('craft:reports', 'craft', 'Reports', 'reports', 'gauge', 3, null, $children),
    ];
    $overlay = [
        'craft:entries' => new CustomizationNode('craft:entries', sort: 10, parent: ''),
        'craft:reports' => new CustomizationNode('craft:reports', sort: 20, parent: 'craft:entries'),
        'craft:assets' => new CustomizationNode('craft:assets', sort: 30, parent: ''),
    ];
    $resolver = CpNav::$plugin->getNavResolver();
    $parents = fn(array $nodes) => array_column($resolver->resolve($nodes, $overlay), 'parentKey', 'key');

    expect($parents($tree([]))['craft:reports'])->toBe('craft:entries');

    $sales = new NavNode('craft:reports/sales', 'craft', 'Sales', 'reports/sales', null, 1, 'craft:reports');
    $resolved = $resolver->resolve($tree([$sales]), $overlay);
    $byKey = array_column($resolved, 'parentKey', 'key');
    expect($byKey['craft:reports'])->toBeNull();
    expect($byKey['craft:reports/sales'])->toBe('craft:reports');
    expect(array_values(array_filter(array_keys($byKey), fn($key) => $byKey[$key] === null)))
        ->toBe(['craft:entries', 'craft:reports', 'craft:assets']);

    $index = array_map(fn($node) => ['key' => $node->key, 'parentKey' => $node->parentKey], array_column($resolved, null, 'key'));
    expect(NavTreeReparent::validateReorderItems([['key' => 'craft:assets', 'parentKey' => null]], $index))->toBe([]);
});

it('keeps the order and visibility of nested items that move to the top level', function() {
    $child = fn(string $name) => [new NavNode("craft:{$name}/sub", 'craft', 'Sub', "{$name}/sub", null, 1, "craft:{$name}")];
    $tree = [
        new NavNode('craft:entries', 'craft', 'Entries', 'content/entries', null, 1, null),
        new NavNode('craft:assets', 'craft', 'Assets', 'assets', null, 2, null),
        new NavNode('craft:alpha', 'craft', 'Alpha', 'alpha', null, 3, null, $child('alpha')),
        new NavNode('craft:zeta', 'craft', 'Zeta', 'zeta', null, 4, null, $child('zeta')),
    ];
    $overlay = fn(bool $enabled) => [
        'craft:entries' => new CustomizationNode('craft:entries', $enabled, 10, ''),
        'craft:zeta' => new CustomizationNode('craft:zeta', true, 20, 'craft:entries'),
        'craft:alpha' => new CustomizationNode('craft:alpha', true, 30, 'craft:entries'),
        'craft:assets' => new CustomizationNode('craft:assets', true, 11, ''),
    ];
    $roots = fn(bool $enabled) => array_column(array_filter(
        CpNav::$plugin->getNavResolver()->resolve($tree, $overlay($enabled)),
        fn($node) => $node->parentKey === null,
    ), 'enabled', 'key');

    expect($roots(true))->toBe(['craft:entries' => true, 'craft:zeta' => true, 'craft:alpha' => true, 'craft:assets' => true]);
    expect($roots(false))->toBe(['craft:entries' => false, 'craft:zeta' => false, 'craft:alpha' => false, 'craft:assets' => true]);
});
