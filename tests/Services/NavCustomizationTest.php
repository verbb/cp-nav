<?php

declare(strict_types=1);

use verbb\cpnav\CpNav;
use verbb\cpnav\upgrade\V5KeyMap;
use verbb\cpnav\upgrade\CustomizationUpgrader;
use verbb\cpnav\models\LayoutNavItem;
use verbb\cpnav\nav\customization\NavCustomization;
use verbb\cpnav\nav\sources\NodeKey;
use verbb\cpnav\nav\customization\CustomizationNode;

describe('NavCustomization', function() {
    it('round-trips customization nodes through project config with encoded path keys', function() {
        $layout = CpNav::$plugin->getLayouts()->getDefaultLayout();
        expect($layout)->not->toBeNull();

        $overlay = CpNav::$plugin->getNavCustomization();
        $layoutUid = $layout->uid;
        $key = NodeKey::craft('dashboard');

        $projectConfig = Craft::$app->getProjectConfig();
        $readOnly = $projectConfig->readOnly;
        $projectConfig->readOnly = false;

        try {
            $node = new CustomizationNode(
                key: $key,
                enabled: true,
                sort: 15,
                parent: null,
                label: 'Home',
            );

            $overlay->saveNode($layoutUid, $node);

            $path = $overlay->nodePath($layoutUid, $key);
            expect($path)->toContain('__b64_');
            expect($projectConfig->get($path)['key'])->toBe($key);

            $loaded = $overlay->getCustomizationForLayout($layoutUid);
            expect($loaded[$key]->label)->toBe('Home');
            expect($loaded[$key]->sort)->toBe(15);
        } finally {
            $overlay->removeNode($layoutUid, $key);
            $projectConfig->readOnly = $readOnly;
        }
    });
});

describe('V5KeyMap', function() {
    it('remaps legacy craft entries url to content/entries', function() {
        expect(V5KeyMap::remapCraftUrl('entries'))->toBe('content/entries');
        expect(V5KeyMap::resolveKey(layoutNavItemFixture([
            'type' => LayoutNavItem::TYPE_CRAFT,
            'prevUrl' => 'entries',
            'url' => 'entries',
            'handle' => 'entries',
        ])))->toBe(NodeKey::craft('content/entries'));
    });

    it('gives module items the key their live item has', function(string $url) {
        $item = ['label' => 'Tools', 'url' => $url];
        $parent = layoutNavItemFixture(['type' => '', 'prevUrl' => $url, 'url' => $url, 'handle' => 'tools', 'prevLevel' => 1]);
        $child = layoutNavItemFixture(['type' => '', 'prevUrl' => $url . '/one', 'url' => $url . '/one', 'handle' => 'one', 'prevLevel' => 2]);
        $key = NodeKey::fromNavItem($item);

        expect(V5KeyMap::resolveKey($parent))->toBe($key);
        expect(V5KeyMap::resolveKey($child, $parent))->toBe(NodeKey::fromNavItem([], $key, 'one'));
    })->with([
        'under a plugin URL' => ['cp-nav/tools'],
        'at a plugin URL' => ['cp-nav'],
        'at its own URL' => ['site-tools'],
    ]);

    it('resolves manual and divider keys from uid', function() {
        expect(V5KeyMap::resolveKey(layoutNavItemFixture([
            'type' => LayoutNavItem::TYPE_MANUAL,
            'uid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
        ])))->toBe(NodeKey::manual('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'));

        expect(V5KeyMap::resolveKey(layoutNavItemFixture([
            'type' => LayoutNavItem::TYPE_DIVIDER,
            'uid' => 'bbbbbbbb-cccc-dddd-eeee-ffffffffffff',
        ])))->toBe(NodeKey::divider('bbbbbbbb-cccc-dddd-eeee-ffffffffffff'));
    });
});

describe('CustomizationUpgrader', function() {
    it('reconstructs sibling sort groups and label overrides', function() {
        $dashboard = layoutNavItemFixture([
            'id' => 1,
            'type' => LayoutNavItem::TYPE_CRAFT,
            'prevUrl' => 'dashboard',
            'url' => 'dashboard',
            'handle' => 'dashboard',
            'prevLabel' => 'Dashboard',
            'currLabel' => 'Home',
            'sortOrder' => 2,
            'level' => 1,
        ]);

        $entries = layoutNavItemFixture([
            'id' => 2,
            'type' => LayoutNavItem::TYPE_CRAFT,
            'prevUrl' => 'entries',
            'url' => 'entries',
            'handle' => 'entries',
            'prevLabel' => 'Entries',
            'currLabel' => 'Entries',
            'sortOrder' => 1,
            'level' => 1,
        ]);

        $overlay = (new CustomizationUpgrader())->upgradeNavigations([$dashboard, $entries]);

        expect($overlay[NodeKey::craft('content/entries')]->sort)->toBe(10);
        expect($overlay[NodeKey::craft('dashboard')]->sort)->toBe(20);
        expect($overlay[NodeKey::craft('dashboard')]->label)->toBe('Home');
        expect($overlay[NodeKey::craft('content/entries')]->label)->toBeNull();
    });

    it('only migrates Craft item icons that differ from the saved default', function(string $url, string $icon, ?string $expected) {
        $navigation = layoutNavItemFixture([
            'id' => 1,
            'type' => LayoutNavItem::TYPE_CRAFT,
            'prevUrl' => $url,
            'url' => $url,
            'handle' => $url,
            'prevLabel' => 'Item',
            'currLabel' => 'Item',
            'sortOrder' => 1,
            'level' => 1,
            'icon' => $icon,
        ]);

        $overlay = (new CustomizationUpgrader())->upgradeNavigations([$navigation]);

        expect(array_values($overlay)[0]->icon)->toBe($expected);
    })->with([
        'v5 default' => ['entries', 'newspaper', null],
        'v4 default' => ['entries', 'section', null],
        'v3 default' => ['assets', 'assets', null],
        'chosen' => ['users', 'house', 'house'],
        'default of another item' => ['users', 'newspaper', 'newspaper'],
        'first letter' => ['settings', 'title', 'title'],
    ]);

    it('keeps a plugin item\'s changes when a module item shares its URL', function() {
        $item = fn(string $type, int $sort, bool $enabled) => layoutNavItemFixture([
            'id' => $sort,
            'type' => $type,
            'prevUrl' => 'cp-nav',
            'url' => 'cp-nav',
            'handle' => 'cp-nav',
            'prevLabel' => 'Item',
            'currLabel' => 'Item',
            'enabled' => $enabled,
            'sortOrder' => $sort,
            'prevLevel' => 1,
            'level' => 1,
        ]);

        $overlay = (new CustomizationUpgrader())->upgradeNavigations([$item('', 1, false), $item(LayoutNavItem::TYPE_PLUGIN, 2, true)]);

        expect($overlay)->toHaveCount(1);
        expect($overlay[NodeKey::plugin('cp-nav')]->enabled)->toBeTrue();
    });

    it('does not migrate path-bearing provider icons into project config', function() {
        $absolutePath = layoutNavItemFixture([
            'id' => 1,
            'type' => LayoutNavItem::TYPE_PLUGIN,
            'prevUrl' => 'navigation',
            'url' => 'navigation',
            'handle' => 'navigation',
            'prevLabel' => 'Navigation',
            'currLabel' => 'Navigation',
            'sortOrder' => 1,
            'level' => 1,
            'icon' => '/var/www/html/vendor/verbb/navigation/src/icon-mask.svg',
        ]);
        $aliasPath = layoutNavItemFixture([
            'id' => 2,
            'type' => LayoutNavItem::TYPE_CRAFT,
            'prevUrl' => 'graphql',
            'url' => 'graphql',
            'handle' => 'graphql',
            'prevLabel' => 'GraphQL',
            'currLabel' => 'GraphQL',
            'sortOrder' => 2,
            'level' => 1,
            'icon' => '@appicons/graphql.svg',
        ]);
        $manual = layoutNavItemFixture([
            'id' => 3,
            'uid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'type' => LayoutNavItem::TYPE_MANUAL,
            'prevUrl' => 'manual',
            'url' => 'manual',
            'handle' => 'manual',
            'prevLabel' => 'Manual',
            'currLabel' => 'Manual',
            'sortOrder' => 3,
            'level' => 1,
            'icon' => '@customIcons/manual.svg',
        ]);

        $overlay = (new CustomizationUpgrader())->upgradeNavigations([$absolutePath, $aliasPath, $manual]);

        expect($overlay[NodeKey::plugin('navigation')]->icon)->toBeNull();
        expect($overlay[NodeKey::craft('graphql')]->icon)->toBeNull();
        expect($overlay[NodeKey::manual('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee')]->icon)
            ->toBe('@customIcons/manual.svg');
    });
});

/**
 * @param array<string, mixed> $attributes
 */
function layoutNavItemFixture(array $attributes): LayoutNavItem
{
    $navigation = new LayoutNavItem();
    $navigation->enabled = true;
    $navigation->setAttributes($attributes, false);

    return $navigation;
}

it('saves and replaces customizations for provider links too long for a project config path', function() {
    $service = CpNav::$plugin->getNavCustomization();
    $layout = $this->fixtureLayout();
    $config = Craft::$app->getProjectConfig();
    $keys = array_map(fn(int $length) => 'craft:https://example.test/' . str_repeat('a', $length - 21), [115, 121, 123, 400]);

    foreach ($keys as $key) {
        $service->saveNode($layout->uid, new CustomizationNode($key, false, 10, '', 'Report', customIcon: 'brand/mark.svg'));
        expect(strlen($service->nodePath($layout->uid, $key) . '.customIcon'))->toBeLessThanOrEqual(255);
    }
    $config->saveModifiedConfigData();
    expect(array_keys($service->getCustomizationForLayout($layout->uid)))->toEqualCanonicalizing($keys);

    // A key stored under its full path before the limit existed is replaced, not duplicated.
    $config->remove($service->nodePath($layout->uid, $keys[1]));
    $config->set($service->nodesPath($layout->uid) . '.' . NodeKey::encodePathKeyUnbounded($keys[1]), ['key' => $keys[1], 'enabled' => true, 'sort' => 10]);
    $service->saveNode($layout->uid, new CustomizationNode($keys[1], true, 20, '', 'Renamed'));
    expect($config->get($service->nodesPath($layout->uid)))->toHaveCount(4);
    expect($service->getCustomizationForLayout($layout->uid)[$keys[1]]->label)->toBe('Renamed');
});
