<?php

use craft\events\RegisterCpNavItemsEvent;
use craft\services\Plugins;
use Tests\Support\CpRequestContext;
use verbb\cpnav\CpNav;
use verbb\cpnav\nav\sources\NavSourceBuilder;
use verbb\cpnav\nav\sources\NavSources;
use yii\base\Event;

// Only menus built for control panel requests are stored.
beforeEach(fn() => CpRequestContext::activate());

it('reuses both request and shared caches without losing provider metadata', function() {
    $calls = 0;
    $label = 'First label';
    $this->fixtureProvider(function(RegisterCpNavItemsEvent $event) use (&$calls, &$label) {
        $calls++;
        $event->navItems[] = ['label' => $label, 'url' => 'quality-provider', 'icon' => 'gauge', 'external' => true,
            'subnav' => ['childHandle' => ['label' => 'Child label', 'url' => 'https://example.test/child/', 'external' => true]],
        ];
    });
    $sources = CpNav::$plugin->getNavSources();
    $cold = $sources->getTree();
    expect($calls)->toBe(1);
    $memo = $sources->getTree();
    expect($calls)->toBe(1);
    expect($memo)->toBe($cold);
    $warm = (new NavSources())->getTree();
    expect($calls)->toBe(1);
    expect($warm)->toEqual($cold);
    $provider = array_values(array_filter($warm, fn($node) => $node->key === 'craft:quality-provider'))[0];
    expect([$provider->defaultLabel, $provider->defaultUrl, $provider->icon, $provider->defaultExternal])->toBe(['First label', 'quality-provider', 'gauge', true]);
    $child = $provider->children[0];
    expect([$child->key, $child->parentKey, $child->subHandle, $child->defaultLabel, $child->defaultUrl, $child->defaultExternal])
        ->toBe(['craft:quality-provider/childHandle', 'craft:quality-provider', 'childHandle', 'Child label', 'https://example.test/child/', true]);

    $label = 'Updated provider';
    // Exercise the actual registered lifecycle callback, not a test-only convenience method.
    Event::trigger(Plugins::class, Plugins::EVENT_AFTER_ENABLE_PLUGIN);
    $fresh = (new NavSources())->getTree();
    expect($calls)->toBe(2);
    expect(array_column($fresh, 'defaultLabel'))->toContain('Updated provider')->not->toContain('First label');
});

it('hydrates separate language payloads without rebuilding the first language', function() {
    $calls = 0;
    $this->fixtureProvider(function(RegisterCpNavItemsEvent $event) use (&$calls) {
        $calls++;
        $event->navItems[] = ['label' => Craft::$app->language, 'url' => 'language-provider'];
    });
    Craft::$app->language = 'en-US';
    $english = (new NavSources())->getTree();
    Craft::$app->language = 'fr';
    $french = (new NavSources())->getTree();
    Craft::$app->language = 'en-US';
    $again = (new NavSources())->getTree();
    expect($calls)->toBe(2);
    expect($again)->toEqual($english);
    expect(array_column($english, 'defaultLabel'))->toContain('en-US');
    expect(array_column($french, 'defaultLabel'))->toContain('fr')->not->toContain('en-US');
});

it('restores identity request and capture state when a provider throws', function() {
    $editor = $this->fixtureEditor();
    Craft::$app->getUser()->setIdentity($editor);
    $request = Craft::$app->getRequest();
    $this->fixtureProvider(function() { throw new RuntimeException('Provider failed'); });
    expect(fn() => (new NavSourceBuilder())->build())->toThrow(RuntimeException::class, 'Provider failed');
    expect(Craft::$app->getUser()->getIdentity())->toBe($editor);
    expect(Craft::$app->getRequest())->toBe($request);
    expect(NavSourceBuilder::isCapturing())->toBeFalse();
});

it('builds the full catalog when an editor without global set access loads the first page', function() {
    $set = new craft\elements\GlobalSet(['name' => 'Fixture company', 'handle' => 'fixtureCompany' . random_int(1000, 9999)]);
    $set->setFieldLayout(new craft\models\FieldLayout(['type' => craft\elements\GlobalSet::class]));
    expect(Craft::$app->getGlobals()->saveSet($set))->toBeTrue();
    $this->onCleanup(fn() => Craft::$app->getGlobals()->deleteSet($set));

    $sources = CpNav::$plugin->getNavSources();
    $editor = $this->fixtureEditor();
    Craft::$app->getUser()->setIdentity($editor);
    Craft::$app->getGlobals()->reset();
    // Craft checks access while it builds the editor's own menu.
    expect(Craft::$app->getGlobals()->getEditableSets())->toBe([]);
    $sources->invalidate();

    expect(array_column($sources->getTree(), 'key'))->toContain('craft:globals');
    expect(Craft::$app->getGlobals()->getEditableSets())->toBe([]);
});

it('does not store a menu built from the console', function() {
    $inConsole = false;
    $this->fixtureProvider(function(RegisterCpNavItemsEvent $event) use (&$inConsole) {
        // A module that registers its item for control panel requests only.
        if (!$inConsole) {
            $event->navItems[] = ['label' => 'Reports', 'url' => 'quality-reports'];
        }
    });
    $keys = fn(): array => array_map(fn($node) => $node->key, (new NavSources())->getTree());
    $request = Craft::$app->getRequest();
    $this->onCleanup(fn() => Craft::$app->set('request', $request));

    Craft::$app->set('request', new \craft\console\Request());
    $inConsole = true;
    expect($keys())->not->toContain('craft:quality-reports');

    Craft::$app->set('request', $request);
    $inConsole = false;
    expect($keys())->toContain('craft:quality-reports');

    // The console still uses a menu stored by the control panel.
    Craft::$app->set('request', new \craft\console\Request());
    $inConsole = true;
    expect($keys())->toContain('craft:quality-reports');
});

it('builds the catalog when a provider reads a cookie or the CSRF token', function() {
    $this->fixtureProvider(function(RegisterCpNavItemsEvent $event) {
        $request = Craft::$app->getRequest();
        $team = $request->getCookies()->getValue('team', 'all');
        $event->navItems[] = ['label' => "Reports {$team}", 'url' => 'quality-reports'];

        if ($request->getCsrfToken() !== '') {
            $event->navItems[] = ['label' => 'Sign off', 'url' => 'quality-sign-off'];
        }
    });

    // Tests run in the console, which has its own kind of response.
    expect(array_column((new NavSourceBuilder())->build(), 'key'))->toContain('craft:quality-reports', 'craft:quality-sign-off');

    $previous = Craft::$app->getResponse();
    $this->onCleanup(fn() => Craft::$app->set('response', $previous));
    $response = new craft\web\Response();
    Craft::$app->set('response', $response);
    (new NavSourceBuilder())->build();

    expect(Craft::$app->getResponse())->toBe($response);
    expect($response->getCookies()->getCount())->toBe(0);
});
