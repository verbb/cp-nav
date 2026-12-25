<?php

use craft\events\RegisterCpNavItemsEvent;
use verbb\cpnav\CpNav;
use verbb\cpnav\nav\customization\CustomizationNode;
use verbb\cpnav\nav\resolve\ResolvedNavNode;

it('translates saved labels for each user', function() {
    $layout = $this->fixtureLayout();
    $this->fixtureProvider(function(RegisterCpNavItemsEvent $event) {
        $event->navItems[] = ['label' => 'Dashboard', 'url' => 'quality-home'];
    });
    CpNav::$plugin->getNavCustomization()->setCustomizationNodes($layout->uid, [
        'craft:dashboard' => new CustomizationNode('craft:dashboard', true, 10, '', 'Content'),
        'manual:docs' => new CustomizationNode('manual:docs', true, 20, '', 'Settings', 'manual', 'docs'),
        'divider:tools' => new CustomizationNode('divider:tools', true, 30, '', 'Utilities', 'divider'),
    ]);
    $language = Craft::$app->language;
    $this->onCleanup(fn() => Craft::$app->language = $language);
    Craft::$app->language = 'de';
    $sources = CpNav::$plugin->getNavSources()->getTree();
    $resolved = CpNav::$plugin->getNavResolver()->resolve($sources, CpNav::$plugin->getNavCustomization()->getCustomizationForLayout($layout->uid), $layout->uid);
    $labels = array_column(CpNav::$plugin->getNavRenderer()->toCraftNavItems($sources, $resolved), 'label');

    expect($labels)->toContain('Inhalt', 'Einstellungen', 'Werkzeuge', 'Dashboard');
    expect($labels)->not->toContain('Content', 'Utilities');
});

it('renders exact customization order visibility children and live badges from a warm catalog', function() {
    $layout = $this->fixtureLayout();
    $this->fixtureProvider(function(RegisterCpNavItemsEvent $event) {
        $event->navItems[] = ['label' => 'Reports', 'url' => 'quality-reports', 'icon' => 'gauge', 'subnav' => ['child' => ['label' => 'Child', 'url' => 'quality-reports/child']]];
    });
    $sources = CpNav::$plugin->getNavSources()->getTree();
    $nodes = [
        'craft:quality-reports' => new CustomizationNode('craft:quality-reports', true, 10, '', 'Renamed reports'),
        'craft:quality-reports/child' => new CustomizationNode('craft:quality-reports/child', true, 10, 'craft:quality-reports', 'Renamed child'),
        'craft:dashboard' => new CustomizationNode('craft:dashboard', false, 30),
        'manual:docs' => new CustomizationNode('manual:docs', true, 20, '', 'Documentation', 'manual', 'https://example.test/docs', newWindow: true),
        'divider:resources' => new CustomizationNode('divider:resources', true, 15, '', 'Resources', 'divider'),
    ];
    CpNav::$plugin->getNavCustomization()->setCustomizationNodes($layout->uid, $nodes);
    Craft::$app->getRequest()->setQueryParams(['layoutId' => $layout->id]);
    foreach ([2, 8] as $badge) {
        $event = new RegisterCpNavItemsEvent(['navItems' => [
            ['label' => 'Dashboard', 'url' => 'dashboard'],
            ['label' => 'Reports', 'url' => 'quality-reports', 'badgeCount' => $badge, 'subnav' => ['child' => ['label' => 'Child', 'url' => 'quality-reports/child', 'badgeCount' => $badge + 1]]],
        ]]);
        CpNav::$plugin->getNavRenderer()->onRegisterCpNavItems($event);
        expect(array_column($event->navItems, 'label'))->toBe(['Renamed reports', 'Resources', 'Documentation']);
        expect(array_column($event->navItems, 'url'))->toBe(['quality-reports', '__cpnav-divider', 'https://example.test/docs']);
        expect($event->navItems[0]['badgeCount'])->toBe($badge);
        expect($event->navItems[0]['subnav'])->toBe(['child' => ['label' => 'Renamed child', 'url' => 'quality-reports/child', 'external' => false, 'badgeCount' => $badge + 1]]);
        expect($event->navItems[1]['linkAttributes']['href'])->toBeFalse();
        expect($event->navItems[2]['external'])->toBeTrue();
    }
    expect(CpNav::$plugin->getNavSources()->getTree())->toBe($sources);
});

it('keeps every provider item when several share a page', function() {
    $layout = $this->fixtureLayout();
    Craft::$app->getRequest()->setQueryParams(['layoutId' => $layout->id]);
    $items = fn(): array => [
        ['label' => 'Dashboard', 'url' => 'dashboard'],
        ['label' => 'CP Nav', 'url' => 'cp-nav', 'subnav' => ['layouts' => ['label' => 'Layouts', 'url' => 'cp-nav/layouts']]],
        ['label' => 'Paid', 'url' => 'cp-nav?status=paid', 'badgeCount' => 3],
        ['label' => 'Unpaid', 'url' => 'cp-nav?status=unpaid'],
        ['label' => 'Reports', 'url' => 'reports', 'subnav' => ['sales' => ['label' => 'Sales', 'url' => 'reports/sales']]],
        ['label' => 'Sales shortcut', 'url' => 'reports/sales'],
        ['label' => 'Help', 'url' => 'https://example.test/help'],
        ['label' => 'Support', 'url' => 'https://example.test/help'],
        ['label' => 'Contact', 'url' => 'https://example.test/help'],
    ];
    $this->fixtureProvider(fn($event) => $event->navItems = $items());
    $render = function() use ($items): array {
        $event = new RegisterCpNavItemsEvent(['navItems' => $items()]);
        CpNav::$plugin->getNavRenderer()->onRegisterCpNavItems($event);

        return $event->navItems;
    };
    $rendered = $render();
    expect(array_column($rendered, 'label'))->toBe(array_column($items(), 'label'));
    expect(array_column($rendered, 'url'))->toBe(array_column($items(), 'url'));
    expect(array_column($rendered[1]['subnav'], 'label'))->toBe(['Layouts']);
    expect(array_column($rendered[4]['subnav'], 'label'))->toBe(['Sales']);
    expect($rendered[2]['badgeCount'])->toBe(3);

    // Existing keys don't change, and each item can be customized by itself.
    $keys = array_map(fn($node) => $node->key, CpNav::$plugin->getNavSources()->getTree());
    expect(array_slice($keys, 0, 2))->toBe(['craft:dashboard', 'plugin:cp-nav']);
    expect($keys)->toBe(array_unique($keys));
    CpNav::$plugin->getNavCustomization()->saveNode($layout->uid, new CustomizationNode($keys[3], true, 40, null, 'Overdue'));
    expect(array_column($render(), 'label'))->toContain('CP Nav', 'Paid', 'Overdue')->not->toContain('Unpaid');
});

it('gives links that share a URL their own IDs', function() {
    $nodes = [
        new ResolvedNavNode('manual:one', 'One', '#', 10, null, 'manual', true),
        new ResolvedNavNode('manual:two', 'Two', '#', 20, null, 'manual', true),
    ];
    $ids = array_column(CpNav::$plugin->getNavRenderer()->toCraftNavItems([], $nodes), 'id');
    expect($ids)->toBe(['nav-manual-one', 'nav-manual-two']);
});

it('keeps root-relative provider URLs', function() {
    $layout = $this->fixtureLayout();
    Craft::$app->getRequest()->setQueryParams(['layoutId' => $layout->id]);
    $items = fn(): array => [
        ['label' => 'Dashboard', 'url' => 'dashboard'],
        ['label' => 'Shop', 'url' => '/shop?x=1#top', 'subnav' => [
            'child' => ['label' => 'Child', 'url' => '/shop/child'],
            'fallback' => ['label' => 'Fallback', 'url' => ''],
        ]],
        ['label' => 'Entries', 'url' => 'entries/'],
    ];
    $this->fixtureProvider(fn($event) => $event->navItems = $items());
    $event = new RegisterCpNavItemsEvent(['navItems' => $items()]);
    CpNav::$plugin->getNavRenderer()->onRegisterCpNavItems($event);
    expect(array_column($event->navItems, 'url'))->toBe(['dashboard', '/shop?x=1#top', 'entries']);
    expect($event->navItems[1]['subnav']['child']['url'])->toBe('/shop/child');
});

it('renders manual items without a URL as headings', function() {
    $nodes = [
        new ResolvedNavNode('manual:heading', 'Content', '', 10, null, 'manual', true),
        new ResolvedNavNode('manual:child', 'Entries', 'entries', 10, 'manual:heading', 'manual', true),
    ];
    $item = CpNav::$plugin->getNavRenderer()->toCraftNavItems([], $nodes)[0];
    expect($item['label'])->toBe('Content');
    expect($item['linkAttributes']['href'])->toBeFalse();
    expect($item['url'])->not->toBe('dashboard');
    expect(array_column($item['subnav'], 'url'))->toBe(['entries']);
});

it('applies saved settings to the same item for every user when items share a page', function(array $catalog, array $live, array $saved, array $expected) {
    $layout = $this->fixtureLayout();
    Craft::$app->getRequest()->setQueryParams(['layoutId' => $layout->id]);
    $this->fixtureProvider(fn($event) => $event->navItems = $catalog);
    CpNav::$plugin->getNavCustomization()->saveNode($layout->uid, new CustomizationNode(...$saved));
    $labels = function(array $navItems): array {
        $event = new RegisterCpNavItemsEvent(['navItems' => $navItems]);
        CpNav::$plugin->getNavRenderer()->onRegisterCpNavItems($event);

        return array_column($event->navItems, 'label');
    };
    expect($labels($catalog))->toBe($expected[0]);
    expect($labels($live))->toBe($expected[1]);
})->with(function() {
    $dashboard = ['label' => 'Dashboard', 'url' => 'dashboard'];
    $users = ['label' => 'Users', 'url' => 'users'];
    $team = ['label' => 'Our Team', 'url' => 'users'];
    $reports = ['label' => 'Reports', 'url' => 'reports', 'subnav' => ['sales' => ['label' => 'Sales', 'url' => 'reports/sales']]];
    $shortcut = ['label' => 'Sales shortcut', 'url' => 'reports/sales'];
    $overview = ['label' => 'Overview', 'url' => 'reports?view=overview'];

    yield 'a hidden page the user cannot open' => [
        [$dashboard, $users, $team], [$dashboard, $team],
        ['craft:users', false, 20], [['Dashboard', 'Our Team'], ['Dashboard', 'Our Team']],
    ];
    yield 'a renamed page the user cannot open' => [
        [$dashboard, $users, $team], [$dashboard, $team],
        ['craft:users', true, 20, null, 'People'], [['Dashboard', 'People', 'Our Team'], ['Dashboard', 'Our Team']],
    ];
    yield 'a shortcut into a submenu the user cannot open' => [
        [$dashboard, $reports, $shortcut], [$dashboard, $shortcut],
        ['craft:reports/sales', false, 10], [['Dashboard', 'Reports', 'Sales shortcut'], ['Dashboard', 'Sales shortcut']],
    ];
    yield 'a filtered link that comes before the page' => [
        [$overview, $dashboard, $reports], [$overview, $dashboard],
        ['craft:reports', true, 30, null, 'Figures'], [['Overview', 'Dashboard', 'Figures'], ['Overview', 'Dashboard']],
    ];
    $sales = ['label' => 'Sales', 'url' => 'reports/sales'];
    $myOrders = fn(int $id): array => ['label' => 'My orders', 'url' => "cp-nav?user={$id}"];
    $myCarts = fn(int $id): array => ['label' => 'My carts', 'url' => "cp-nav?user={$id}&status=cart"];

    yield 'a shortcut with the same label as the submenu item' => [
        [$dashboard, $reports, $sales], [$dashboard, $sales],
        ['craft:reports/sales', false, 10], [['Dashboard', 'Reports', 'Sales'], ['Dashboard', 'Sales']],
    ];
    yield 'an item without a URL that comes before Dashboard' => [
        [['label' => 'Tools', 'url' => ''], $dashboard, $users], [['label' => 'Tools', 'url' => ''], $dashboard],
        ['craft:dashboard', true, 20, null, 'Home'], [['Tools', 'Home', 'Users'], ['Tools', 'Home']],
    ];
    yield 'two links that differ for each user' => [
        [$dashboard, $myOrders(1), $myCarts(1)], [$dashboard, $myCarts(5)],
        ['plugin:cp-nav', true, 20, null, 'Orders'], [['Dashboard', 'Orders', 'My carts'], ['Dashboard', 'My carts']],
    ];
    yield 'a link that differs for each user' => [
        [$dashboard, ['label' => 'Mine', 'url' => 'cp-nav?user=1']], [$dashboard, ['label' => 'Mine', 'url' => 'cp-nav?user=5']],
        ['plugin:cp-nav', true, 20, null, 'My items'], [['Dashboard', 'My items'], ['Dashboard', 'My items']],
    ];
});

it('keeps submenu handles for the items a parent registers itself', function() {
    $shop = ['label' => 'Shop', 'url' => 'fixture-shop', 'subnav' => [
        'orders' => ['label' => 'Orders', 'url' => 'fixture-shop/orders'],
        'settings' => ['label' => 'Shop settings', 'url' => 'fixture-shop/settings'],
    ]];
    $tools = ['label' => 'Tools', 'url' => 'fixture-tools', 'subnav' => ['settings' => ['label' => 'Tool settings', 'url' => 'fixture-tools/settings']]];
    $settings = ['label' => 'Settings', 'url' => 'settings'];
    $this->fixtureProvider(fn(RegisterCpNavItemsEvent $event) => $event->navItems = [$shop, $tools, $settings]);
    $layout = $this->fixtureLayout();
    // Both moved items come before the shop's own settings.
    expect(CpNav::$plugin->getNavBuilder()->reorder($layout->id, [
        ['key' => 'craft:fixture-shop', 'parentKey' => null],
        ['key' => 'craft:settings', 'parentKey' => 'craft:fixture-shop'],
        ['key' => 'craft:fixture-tools/settings', 'parentKey' => 'craft:fixture-shop'],
        ['key' => 'craft:fixture-shop/orders', 'parentKey' => 'craft:fixture-shop'],
        ['key' => 'craft:fixture-shop/settings', 'parentKey' => 'craft:fixture-shop'],
        ['key' => 'craft:fixture-tools', 'parentKey' => null],
    ]))->toBeTrue();

    $sources = CpNav::$plugin->getNavSources()->getTree();
    $customizations = CpNav::$plugin->getNavCustomization()->getCustomizationForLayout($layout->uid);
    $items = CpNav::$plugin->getNavRenderer()->toCraftNavItems($sources, CpNav::$plugin->getNavResolver()->resolve($sources, $customizations, $layout->uid));

    expect(array_column($items[0]['subnav'], 'label'))->toBe(['Settings', 'Tool settings', 'Orders', 'Shop settings']);
    expect($items[0]['subnav']['settings']['label'])->toBe('Shop settings');
    expect(array_keys($items[0]['subnav']))->toBe(['craft-settings', 'settings-2', 'orders', 'settings']);
});
