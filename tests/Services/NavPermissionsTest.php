<?php

use verbb\cpnav\CpNav;
use verbb\cpnav\nav\resolve\ResolvedNavNode;

it('filters an installed plugin using the current editor permissions despite an admin catalog', function() {
    expect(Craft::$app->getPlugins()->isPluginInstalled('cp-nav'))->toBeTrue();
    // CP Nav normally exposes settings only; enable a section on the installed
    // plugin fixture so Craft exercises its real accessPlugin permission gate.
    $plugin = CpNav::$plugin;
    $previous = $plugin->hasCpSection;
    $plugin->hasCpSection = true;
    $this->onCleanup(function() use ($plugin, $previous) { $plugin->hasCpSection = $previous; });
    $permissions = Craft::$app->getUserPermissions();
    Craft::$app->set('userPermissions', new \craft\services\UserPermissions());
    $this->onCleanup(fn() => Craft::$app->set('userPermissions', $permissions));
    $registry = CpNav::$plugin->getNavSources()->getTree();
    expect(array_column($registry, 'key'))->toContain('plugin:cp-nav');
    $resolved = [
        new ResolvedNavNode('craft:dashboard', 'Home', 'dashboard', 10, null, 'craft', true),
        new ResolvedNavNode('plugin:cp-nav', 'Navigation', 'cp-nav', 20, null, 'plugin', true),
    ];
    $denied = $this->fixtureEditor();
    $allowed = $this->fixtureEditor(['accessCp', 'accessPlugin-cp-nav']);
    foreach ([[$denied, ['craft:dashboard']], [$allowed, ['craft:dashboard', 'plugin:cp-nav']], [$denied, ['craft:dashboard']]] as [$user, $expected]) {
        Craft::$app->getUser()->setIdentity($user);
        $filtered = CpNav::$plugin->getNavPermissions()->filter($resolved, $registry);
        expect(array_column($filtered, 'key'))->toBe($expected);
    }
});


it('keeps items the user can open when their parent is not available to them', function() {
    $resolved = [
        new ResolvedNavNode('craft:dashboard', 'Dashboard', 'dashboard', 10, null, 'craft', true),
        new ResolvedNavNode('craft:users', 'Users', 'users', 20, null, 'craft', true),
        new ResolvedNavNode('craft:entries', 'Entries', 'entries', 30, null, 'craft', true),
        new ResolvedNavNode('manual:one', 'Handbook', 'https://example.test', 10, 'craft:users', 'manual', true),
        new ResolvedNavNode('craft:assets', 'Assets', 'assets', 20, 'craft:users', 'craft', true),
    ];
    $live = fn(array $urls) => array_map(fn(string $url) => ['label' => $url, 'url' => $url], $urls);
    $tree = function(array $nodes): array {
        $rows = [];
        foreach (CpNav::$plugin->getNavRenderer()->toCraftNavItems([], $nodes) as $item) {
            $rows[] = $item['label'] . (isset($item['subnav']) ? '[' . implode(',', array_column($item['subnav'], 'label')) . ']' : '');
        }
        return $rows;
    };
    $permissions = CpNav::$plugin->getNavPermissions();

    expect($tree($permissions->filter($resolved, [], $live(['dashboard', 'entries', 'assets']))))
        ->toBe(['Dashboard', 'Handbook', 'Assets', 'Entries']);
    // Assets itself is still subject to the user's access.
    expect($tree($permissions->filter($resolved, [], $live(['dashboard', 'entries']))))
        ->toBe(['Dashboard', 'Handbook', 'Entries']);
    expect($permissions->filter($resolved, [], $live(['dashboard', 'users', 'entries', 'assets'])))->toBe($resolved);

    // An administrator's Show setting on the parent keeps hiding its children.
    $resolved[1] = new ResolvedNavNode('craft:users', 'Users', 'users', 20, null, 'craft', false);
    expect($tree($permissions->filter($resolved, [], $live(['dashboard', 'entries', 'assets']))))->toBe(['Dashboard', 'Entries']);
});
