<?php
namespace verbb\cpnav\nav\sources;

use Craft;
use craft\elements\User;
use craft\events\RegisterCpNavItemsEvent;
use craft\helpers\App;
use craft\web\twig\variables\Cp;

use yii\base\Event;

/**
 * Builds nav sources by delegating to Craft's CP nav pipeline.
 *
 * Captures nav items from {@see Cp::EVENT_REGISTER_CP_NAV_ITEMS} before Craft
 * normalizes URLs, so node keys use stable relative CP paths.
 */
final class NavSourceBuilder
{
    // Static Methods
    // =========================================================================

    public static function isCapturing(): bool
    {
        return self::$_capturing;
    }


    // Constants
    // =========================================================================

    /** Holds each item's unique key while a menu is processed. Never passed on to Craft. */
    public const ITEM_KEY = 'cpNavKey';


    // Properties
    // =========================================================================

    private static bool $_capturing = false;


    // Public Methods
    // =========================================================================

    public function build(?User $identity = null, array $registryTree = []): array
    {
        $previousIdentity = Craft::$app->getUser()->getIdentity();
        $previousRequest = Craft::$app->getRequest();
        $previousResponse = Craft::$app->getResponse();

        self::$_capturing = true;

        try {
            if ($identity) {
                Craft::$app->getUser()->setIdentity($identity);
            } else {
                $this->_ensureAdminIdentity();
            }

            $this->_activateCpWebRequest();
            // Craft remembers the editable sets of whoever was signed in when it first checked.
            Craft::$app->getGlobals()->reset();

            $navItems = $this->_captureNavItems();

            return $this->_transformTopLevel($this->keyNavItems($navItems, $registryTree));
        } finally {
            self::$_capturing = false;
            Craft::$app->getUser()->setIdentity($previousIdentity);
            Craft::$app->set('request', $previousRequest);
            Craft::$app->set('response', $previousResponse);
            Craft::$app->getGlobals()->reset();
        }
    }

    public function buildKeys(?User $identity = null, array $registryTree = []): array
    {
        $keys = [];

        foreach ($this->build($identity, $registryTree) as $node) {
            foreach ($node->flatten() as $flat) {
                $keys[] = $flat->key;
            }
        }

        return $keys;
    }

    /**
     * Set a unique key on each provider item. When items share a key, such as links to the same page with
     * different query strings, a submenu item keeps it, then a link to the plain page, then the first of the
     * others. The rest get a suffix from their URL. Items in the catalog always keep their key from there, so
     * a saved customization applies to the same item for every user.
     */
    public function keyNavItems(array $navItems, array $registryTree = []): array
    {
        $catalog = [];
        $catalogChildren = [];

        foreach ($registryTree as $node) {
            $parentKey = NodeKey::fromNavItem(['relativeUrl' => $node->defaultUrl]);

            foreach ($node->flatten() as $flat) {
                $key = $parentKey;
                // Submenu items only match others beneath the same parent.
                $scope = $flat === $node ? '' : $node->key;

                if ($flat !== $node) {
                    $key = NodeKey::fromNavItem(['relativeUrl' => $flat->defaultUrl], $parentKey, $flat->subHandle);
                    $catalogChildren[$flat->key] = true;
                    $catalog["{$scope}\n{$key}\nchild"][] = $flat->key;
                }

                $catalog["{$scope}\n{$key}\n{$flat->defaultUrl}\n{$flat->defaultLabel}"][] = $flat->key;
                $catalog["{$scope}\n{$key}\nurl\n{$flat->defaultUrl}"][] = $flat->key;
                $catalog["{$scope}\n{$key}\nname\n{$flat->defaultLabel}"][] = $flat->key;
            }
        }

        $items = [];

        foreach ($navItems as $i => $item) {
            if (!is_array($item)) {
                continue;
            }

            // Already keyed for this request.
            if (isset($item[self::ITEM_KEY])) {
                return $navItems;
            }

            $url = $this->_normalizeRelativeUrl((string)($item['url'] ?? ''));
            $parentKey = NodeKey::fromNavItem(['relativeUrl' => $url]);
            $rank = preg_match('/^$|^\/|[?#]/', (string)($item['url'] ?? '')) ? 2 : 1;
            $items[] = [&$navItems[$i], $parentKey, $url, $rank, null];

            foreach (is_array($item['subnav'] ?? null) ? $item['subnav'] : [] as $handle => $subItem) {
                if (is_array($subItem)) {
                    $subUrl = $this->_normalizeRelativeUrl((string)($subItem['url'] ?? ''), trim("{$url}/{$handle}", '/'));
                    $key = NodeKey::fromNavItem(['relativeUrl' => $subUrl], $parentKey, (string)$handle);
                    $items[] = [&$navItems[$i]['subnav'][$handle], $key, $subUrl, 0, $i];
                }
            }
        }

        $claimed = [];

        // Match the most specific details first. Labels and URLs can differ for each user.
        foreach (['root label', 'root url', 'root name', 'sub label', 'sub url', 'sub name', 'sub child'] as $match) {
            [$level, $match] = explode(' ', $match);

            foreach ($items as [&$item, $key, $url, $rank, $parent]) {
                if (isset($item[self::ITEM_KEY]) || ($level === 'root') !== ($parent === null)) {
                    continue;
                }

                $scope = $parent === null ? '' : ($navItems[$parent][self::ITEM_KEY] ?? $key);
                $id = "{$scope}\n{$key}\n" . match ($match) {
                    'label' => "{$url}\n" . ($item['label'] ?? ''),
                    'url' => "url\n{$url}",
                    'name' => "name\n" . ($item['label'] ?? ''),
                    'child' => 'child',
                };

                foreach ($catalog[$id] ?? [] as $catalogKey) {
                    if (!isset($claimed[$catalogKey])) {
                        $claimed[$catalogKey] = true;
                        $item[self::ITEM_KEY] = $catalogKey;

                        break;
                    }
                }
            }

            unset($item);
        }

        usort($items, fn(array $a, array $b): int => $a[3] <=> $b[3]);

        foreach ($items as [&$item, $key, $url, $rank]) {
            if (isset($item[self::ITEM_KEY])) {
                continue;
            }

            $unique = $key;

            for ($i = 1; isset($claimed[$unique]) || ($rank !== 0 && isset($catalogChildren[$unique])); $i++) {
                $unique = $key . '~' . substr(hash('sha256', $url), 0, 8) . ($i > 1 ? "-{$i}" : '');
            }

            $claimed[$unique] = true;
            $item[self::ITEM_KEY] = $unique;
        }

        unset($item);

        return $navItems;
    }

    /** Merge current-request defaults and additional items without changing the shared catalog. */
    public function withLiveMetadata(array $registryTree, array $navItems): array
    {
        $registryKeys = [];

        foreach ($registryTree as $node) {
            foreach ($node->flatten() as $flat) {
                $registryKeys[$flat->key] = true;
            }
        }

        $liveTree = $this->_transformTopLevel($this->keyNavItems($navItems, $registryTree));
        $liveIndex = [];

        foreach ($liveTree as $node) {
            foreach ($node->flatten() as $flat) {
                $liveIndex[$flat->key] = $flat;
            }
        }

        // Provider metadata and native ordering belong to this request. Retain catalog
        // identities and parentage so saved customizations still resolve consistently.
        $refresh = function(NavNode $node) use (&$refresh, $liveIndex, $registryKeys): NavNode {
            $live = $liveIndex[$node->key] ?? $node;
            $children = array_map($refresh, $node->children);

            foreach ($live->children as $child) {
                if (!isset($registryKeys[$child->key])) {
                    $children[] = $child;
                }
            }

            return new NavNode(
                key: $node->key,
                source: $node->source,
                defaultLabel: $live->defaultLabel,
                defaultUrl: $live->defaultUrl,
                icon: $live->icon,
                defaultOrder: $live->defaultOrder,
                parentKey: $node->parentKey,
                children: $children,
                subHandle: $node->subHandle,
                defaultExternal: $live->defaultExternal,
                htmlId: $live->htmlId,
                // These attributes can contain user-specific provider state. Never
                // inherit them from an administrator's catalog when the live item is absent.
                linkAttributes: $liveIndex[$node->key]->linkAttributes ?? [],
                ariaLabel: $liveIndex[$node->key]->ariaLabel ?? null,
            );
        };

        $tree = array_map($refresh, $registryTree);

        // An administrator does not necessarily receive every user-specific provider item.
        foreach ($liveTree as $node) {
            if (!isset($registryKeys[$node->key])) {
                $tree[] = $node;
            }
        }

        return $tree;
    }


    // Private Methods
    // =========================================================================

    private function _captureNavItems(): array
    {
        $captured = [];

        // Append so we run *after* ordinary RegisterCpNavItems handlers. Prepending
        // would snapshot Craft’s base array and discard project/plugin additions.
        // NavRenderer skips while isCapturing(), so it won’t replace this capture.
        $handler = function(RegisterCpNavItemsEvent $event) use (&$captured) {
            $captured = $event->navItems;
        };

        Event::on(
            Cp::class,
            Cp::EVENT_REGISTER_CP_NAV_ITEMS,
            $handler,
            null,
            true,
        );

        try {
            (new Cp())->nav();
        } finally {
            // Avoid stacking duplicate handlers when build() runs more than once per request.
            Event::off(Cp::class, Cp::EVENT_REGISTER_CP_NAV_ITEMS, $handler);
        }

        return $captured;
    }

    private function _activateCpWebRequest(): void
    {
        // Configure this as Craft does, so handlers that read cookies or the CSRF token work.
        $request = Craft::createObject(App::webRequestConfig());
        $request->csrfCookie = Craft::cookieConfig([], $request);
        $request->setIsCpRequest(true);
        $request->setPathInfo('dashboard');
        Craft::$app->set('request', $request);
        // Handlers can set cookies, which must not replace the ones sent with the page.
        Craft::$app->set('response', Craft::createObject(App::webResponseConfig()));
    }

    private function _ensureAdminIdentity(): void
    {
        if (Craft::$app->getUser()->getIsAdmin()) {
            return;
        }

        $admin = User::find()->admin(true)->status(null)->one();

        if (!$admin) {
            throw new \RuntimeException('Cannot build nav sources without an admin user.');
        }

        Craft::$app->getUser()->setIdentity($admin);
    }

    private function _transformTopLevel(array $navItems): array
    {
        $nodes = [];
        $order = 0;

        foreach ($navItems as $item) {
            if (!is_array($item)) {
                continue;
            }

            $order++;
            $relativeUrl = $this->_normalizeRelativeUrl((string)($item['url'] ?? ''));
            $key = $item[self::ITEM_KEY];
            $children = $this->_transformSubnav($item, $key, $relativeUrl);
            $htmlId = isset($item['id']) ? (string)$item['id'] : null;

            // Craft builds missing IDs from the URL, and uses them to open submenus.
            if ($htmlId === null && $key !== NodeKey::fromNavItem(['relativeUrl' => $relativeUrl])) {
                $htmlId = 'nav-' . preg_replace('/[^\w\-]+/', '-', $key);
            }

            $nodes[] = new NavNode(
                key: $key,
                source: $this->_guessSource($key),
                defaultLabel: (string)($item['label'] ?? ''),
                defaultUrl: $relativeUrl,
                icon: $this->_iconFromNavItem($item),
                defaultOrder: $order,
                parentKey: null,
                children: $children,
                defaultExternal: (bool)($item['external'] ?? false),
                htmlId: $htmlId,
                linkAttributes: is_array($item['linkAttributes'] ?? null) ? $item['linkAttributes'] : [],
                ariaLabel: isset($item['ariaLabel']) ? (string)$item['ariaLabel'] : null,
            );
        }

        return $nodes;
    }

    private function _transformSubnav(array $parentItem, string $parentKey, string $parentRelativeUrl): array
    {
        $subnav = $parentItem['subnav'] ?? null;

        if (!is_array($subnav) || $subnav === []) {
            return [];
        }

        $children = [];
        $order = 0;

        foreach ($subnav as $handle => $subItem) {
            if (!is_array($subItem)) {
                continue;
            }

            $order++;
            $relativeUrl = $this->_normalizeRelativeUrl(
                (string)($subItem['url'] ?? ''),
                trim($parentRelativeUrl . '/' . $handle, '/'),
            );
            $key = $subItem[self::ITEM_KEY];

            $children[] = new NavNode(
                key: $key,
                source: $this->_guessSource($key),
                defaultLabel: (string)($subItem['label'] ?? ''),
                defaultUrl: $relativeUrl,
                icon: $this->_iconFromNavItem($subItem),
                defaultOrder: $order,
                parentKey: $parentKey,
                children: [],
                subHandle: (string)$handle,
                // Craft marks GraphiQL (and any plugin subnav) via `external`.
                defaultExternal: (bool)($subItem['external'] ?? false),
                htmlId: isset($subItem['id']) ? (string)$subItem['id'] : null,
                linkAttributes: is_array($subItem['linkAttributes'] ?? null) ? $subItem['linkAttributes'] : [],
                ariaLabel: isset($subItem['ariaLabel']) ? (string)$subItem['ariaLabel'] : null,
            );
        }

        return $children;
    }

    private function _iconFromNavItem(array $item): ?string
    {
        // Craft gives SVG icons precedence over the optional font-icon fallback.
        if (!empty($item['icon'])) {
            return (string)$item['icon'];
        }

        return !empty($item['fontIcon']) ? 'fontIcon:' . $item['fontIcon'] : null;
    }

    private function _normalizeRelativeUrl(string $url, ?string $fallback = null): string
    {
        // Only CP paths may lose surrounding slashes; external and root-relative URLs retain their destination exactly.
        if (str_starts_with($url, '/') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $url)) {
            return $url;
        }

        $url = trim($url, '/');

        return $url !== '' ? $url : ($fallback ?? '');
    }

    private function _guessSource(string $key): string
    {
        return match (true) {
            str_starts_with($key, NodeKey::NS_PLUGIN . ':') => 'plugin',
            str_starts_with($key, NodeKey::NS_EVENT . ':') => 'event',
            default => 'craft',
        };
    }
}
