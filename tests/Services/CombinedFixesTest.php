<?php

use craft\events\RegisterCpNavItemsEvent;
use verbb\cpnav\CpNav;
use verbb\cpnav\nav\customization\CustomizationNode;

it('keeps Dashboard settings when a link to the front end comes first', function() {
    $layout = $this->fixtureLayout();
    Craft::$app->getRequest()->setQueryParams(['layoutId' => $layout->id]);
    $items = [['label' => 'View site', 'url' => '/'], ['label' => 'Dashboard', 'url' => 'dashboard'], ['label' => 'Users', 'url' => 'users']];
    $this->fixtureProvider(fn($event) => $event->navItems = $items);
    CpNav::$plugin->getNavCustomization()->saveNode($layout->uid, new CustomizationNode('craft:dashboard', true, 20, null, 'Home'));
    $event = new RegisterCpNavItemsEvent(['navItems' => $items]);
    CpNav::$plugin->getNavRenderer()->onRegisterCpNavItems($event);
    expect(array_column($event->navItems, 'url', 'label'))->toBe(['View site' => '/', 'Home' => 'dashboard', 'Users' => 'users']);
});

it('keeps the saved place of a promoted item when a link is added or an item is renamed', function(string $action) {
    $hasSubnav = false;
    $this->fixtureProvider(function($event) use (&$hasSubnav) {
        $event->navItems = array_map(fn(string $name): array => ['label' => $name, 'url' => "fixture-{$name}"], ['assets', 'news', 'reports', 'pages', 'users']);

        if ($hasSubnav) {
            $event->navItems[2]['subnav'] = ['sales' => ['label' => 'Sales', 'url' => 'fixture-reports/sales']];
        }
    });
    $layout = $this->fixtureLayout();
    $service = CpNav::$plugin->getNavCustomization();
    $service->setCustomizationNodes($layout->uid, [
        'craft:fixture-assets' => new CustomizationNode('craft:fixture-assets', true, 90, ''),
        'craft:fixture-news' => new CustomizationNode('craft:fixture-news', true, 100, 'craft:fixture-assets'),
        'craft:fixture-reports' => new CustomizationNode('craft:fixture-reports', true, 110, 'craft:fixture-assets'),
        'craft:fixture-pages' => new CustomizationNode('craft:fixture-pages', true, 120, 'craft:fixture-assets'),
    ]);
    $children = function() use ($layout): array {
        CpNav::$plugin->getNavSources()->invalidate();
        $assets = CpNav::$plugin->getNavBuilder()->getLayoutNavItemByKey($layout->id, 'craft:fixture-assets');

        return array_map(fn($item) => $item->nodeKey, $assets->getChildren());
    };
    $before = $children();
    expect($before)->toHaveCount(3);
    $hasSubnav = true;
    expect($children())->toHaveCount(2);

    if ($action === 'link') {
        CpNav::$plugin->getNavBuilderApi()->createNode($layout->id, ['type' => 'manual', 'currLabel' => 'New', 'url' => 'dashboard']);
    } else {
        $users = CpNav::$plugin->getNavBuilder()->getLayoutNavItemByKey($layout->id, 'craft:fixture-users');
        $users->currLabel = 'People';
        expect(CpNav::$plugin->getNavBuilder()->saveLayoutNavItem($users))->toBeTrue();
    }

    $hasSubnav = false;
    expect($children())->toBe($before);
})->with(['link', 'rename']);
