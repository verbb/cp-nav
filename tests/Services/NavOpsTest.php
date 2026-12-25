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
