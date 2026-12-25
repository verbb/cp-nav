<?php
namespace verbb\cpnav\nav\render;

use verbb\cpnav\CpNav;
use verbb\cpnav\helpers\CustomIcon;
use verbb\cpnav\helpers\ManualUrl;
use verbb\cpnav\nav\resolve\ResolvedNavNode;
use verbb\cpnav\nav\sources\NavSourceBuilder;
use verbb\cpnav\nav\sources\NodeKey;

use Craft;
use craft\events\RegisterCpNavItemsEvent;
use craft\helpers\App;
use craft\helpers\Cp as CpHelper;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\web\Application as WebApplication;
use craft\web\twig\variables\Cp;
use craft\web\View;

use yii\base\Application;
use yii\base\Component;
use yii\base\Event;

/**
 * Injects resolved nav into Craft's CP nav pipeline.
 */
final class NavRenderer extends Component
{
    // Public Methods
    // =========================================================================

    /**
     * Register once Craft has initialized, so our handler runs after other nav modifiers.
     * Handlers for the base class run after `Craft::$app->onInit()` callbacks and handlers for
     * Craft's own application classes, where plugins and modules commonly attach theirs.
     */
    public function register(): void
    {
        Event::on(
            Application::class,
            WebApplication::EVENT_INIT,
            fn() => Event::on(
                Cp::class,
                Cp::EVENT_REGISTER_CP_NAV_ITEMS,
                [$this, 'onRegisterCpNavItems'],
            ),
        );
    }

    public function onRegisterCpNavItems(RegisterCpNavItemsEvent $event): void
    {
        // NavSourceBuilder captures raw Craft nav during getTree(); skip our merge pass then.
        if (NavSourceBuilder::isCapturing()) {
            return;
        }

        if (!Craft::$app->getUser()->getIdentity()) {
            return;
        }

        // Missing layout falls back to default; never fatal.
        $layout = CpNav::$plugin->getLayouts()->getLayoutForCurrentUser()
            ?? CpNav::$plugin->getLayouts()->getDefaultLayout();

        if (!$layout) {
            return;
        }

        // Badge counts are request-dynamic — harvest from Craft's own nav before we replace it.
        $sources = CpNav::$plugin->getNavSources()->getTree();
        $navItems = CpNav::$plugin->getNavSourceBuilder()->keyNavItems($event->navItems, $sources);
        $badgeCounts = $this->_badgeCountsFromCraftNav($navItems);

        $registryTree = CpNav::$plugin->getNavSourceBuilder()->withLiveMetadata($sources, $navItems);
        $customizations = CpNav::$plugin->getNavCustomization()->getCustomizationForLayout($layout->uid);
        $resolved = CpNav::$plugin->getNavResolver()->resolve($registryTree, $customizations, $layout->uid);
        $resolved = CpNav::$plugin->getNavPermissions()->filter($resolved, $registryTree, $navItems);

        $event->navItems = $this->toCraftNavItems($registryTree, $resolved, $badgeCounts);
    }

    /** Convert resolved nodes to Craft nav items, applying badge counts by node key. */
    public function toCraftNavItems(array $registryTree, array $resolvedNodes, array $badgeCounts = []): array
    {
        $registryIndex = $this->_indexRegistry($registryTree);
        $byParent = [];

        foreach ($resolvedNodes as $node) {
            if (!$node->enabled) {
                continue;
            }

            $parent = $node->parentKey ?? '';
            $byParent[$parent][] = $node;
        }

        foreach ($byParent as &$siblings) {
            usort($siblings, fn(ResolvedNavNode $a, ResolvedNavNode $b) => $a->sort <=> $b->sort ?: strcmp($a->key, $b->key));
        }

        unset($siblings);

        return $this->_buildLevel($byParent, '', $registryIndex, $badgeCounts);
    }

    /**
     * Expand env/aliases, then site tokens, for a resolved nav URL.
     * Stored overlay values stay raw; expansion is render-time only.
     */
    public function resolveUrl(string $url): string
    {
        // Links upgraded from v5 can have spaces around their URL, which v5 ignored.
        $url = trim($url);
        $parsed = App::parseEnv($url);

        if (is_string($parsed)) {
            $url = $parsed;
        }

        return $this->substituteSiteTokens($url);
    }

    /** Substitute `{site}` / `{siteHandle}` tokens in manual URLs. */
    public function substituteSiteTokens(string $url): string
    {
        if (!str_contains($url, '{site')) {
            return $url;
        }

        // Craft's current site is always the primary site in the control panel.
        $site = (Craft::$app->getRequest()->getIsCpRequest() ? CpHelper::requestedSite() : null)
            ?? Craft::$app->getSites()->getCurrentSite();

        return str_replace(
            ['{site}', '{siteHandle}'],
            [(string)$site->id, $site->handle],
            $url,
        );
    }


    // Private Methods
    // =========================================================================

    private function _buildLevel(array $byParent, string $parentKey, array $registryIndex, array $badgeCounts): array
    {
        $items = [];

        foreach ($byParent[$parentKey] ?? [] as $resolved) {
            $items[] = $this->_buildItem($resolved, $byParent, $registryIndex, $badgeCounts);
        }

        return $items;
    }

    private function _buildItem(
        ResolvedNavNode $resolved,
        array $byParent,
        array $registryIndex,
        array $badgeCounts,
    ): array {
        if (NodeKey::isDivider($resolved->key)) {
            // Section break — inert Craft nav item; CSS keys off `id="nav-divider-*"`
            // so styles apply before sidebar.js runs (avoids FOUT).
            return $this->_dividerNavItem($resolved);
        }

        $registry = $registryIndex[$resolved->key] ?? null;
        // User-uploaded SVG overrides any Craft/plugin icon (font or path).
        $customIcon = $this->_customIconSvg($resolved->customIcon);
        $icon = $customIcon ?: $this->_resolvedIcon($resolved->icon, $registry?->icon, $registry !== null);
        // Providers can link outside the control panel with a root-relative URL, which Craft outputs as is.
        $isRootRelative = $registry && $resolved->url === $registry->defaultUrl && str_starts_with($resolved->url, '/');
        // Manual items from before v6 can have no URL, and act as headings.
        $isHeading = NodeKey::isManual($resolved->key) && trim($resolved->url) === '';
        $url = match (true) {
            $isRootRelative => $resolved->url,
            $isHeading => '',
            default => $this->_relativeUrl($this->resolveUrl($resolved->url)),
        };
        // Check the final href, including expanded aliases and stripped CP path prefixes.
        $allowedUrl = ManualUrl::isAllowed($url);

        $item = [
            // Craft and plugins translate their own labels. Saved ones are translated for each user.
            'label' => $registry && $resolved->label === $registry->defaultLabel ? $resolved->label : Craft::t('app', $resolved->label),
            'url' => $allowedUrl ? $url : '#',
        ];

        $linkAttributes = $registry?->linkAttributes ?? [];

        if ($registry && $resolved->url !== $registry->defaultUrl) {
            unset($linkAttributes['href']);
        }

        if ($registry && $resolved->newWindow !== $registry->defaultExternal) {
            unset($linkAttributes['target']);
        }

        // Provider href overrides must pass the same final-URL checks as saved URLs.
        if (isset($linkAttributes['href']) && $linkAttributes['href'] !== false) {
            $href = $linkAttributes['href'];
            $linkAttributes['href'] = is_string($href) && ManualUrl::isAllowed($href) ? $href : false;
        }

        // A renamed item uses its new name for screen readers too.
        if ($registry?->ariaLabel !== null && $resolved->label === $registry->defaultLabel) {
            $item['ariaLabel'] = $registry->ariaLabel;
        }

        // Craft chooses root selection after this event and cannot see a moved
        // descendant. Mark relocated items for the sidebar's native selection update.
        if (($registry && $resolved->parentKey !== $registry->parentKey) || (NodeKey::isManual($resolved->key) && $resolved->parentKey !== null)) {
            $linkAttributes['data-cpnav-relocated'] = true;
        }

        if ($registry?->htmlId !== null) {
            $item['id'] = $registry->htmlId;
        } elseif (NodeKey::isManual($resolved->key)) {
            // Craft builds missing IDs from the URL, and uses them to open submenus. Links can share a URL.
            $item['id'] = 'nav-manual-' . NodeKey::split($resolved->key)[1];
        }

        if (!$allowedUrl) {
            // Retain a parent label and its valid children without emitting an unsafe link.
            $linkAttributes['href'] = false;
        }

        if ($linkAttributes !== []) {
            $item['linkAttributes'] = $linkAttributes;
        }

        if ($icon) {
            $this->_applyIcon($item, $icon, (bool)$customIcon);
        }

        // Craft `external` → target=_blank + sidebar icon. Driven only by resolved newWindow
        // (overlay, or registry defaultExternal e.g. GraphiQL) — not by URL scheme. Otherwise
        // placeholders like `https://` on new manuals would look/act as new-window links.
        $item['external'] = $resolved->newWindow;

        if (isset($badgeCounts[$resolved->key]) && $badgeCounts[$resolved->key] > 0) {
            $item['badgeCount'] = $badgeCounts[$resolved->key];
        }

        $childNodes = $byParent[$resolved->key] ?? [];

        if ($childNodes !== []) {
            $item['subnav'] = [];
            $ownHandles = [];

            // Craft highlights submenu items by handle, so the parent's own items keep theirs.
            foreach ($childNodes as $childResolved) {
                if (($registryIndex[$childResolved->key] ?? null)?->parentKey === $resolved->key) {
                    $ownHandles[$this->_subnavHandleFromResolved($childResolved, $registryIndex)] = $childResolved->key;
                }
            }

            foreach ($childNodes as $childResolved) {
                $childItem = $this->_buildItem($childResolved, $byParent, $registryIndex, $badgeCounts);
                $handle = $this->_subnavHandleFromResolved($childResolved, $registryIndex);

                if (isset($item['subnav'][$handle]) || ($ownHandles[$handle] ?? $childResolved->key) !== $childResolved->key) {
                    $handle = $this->_uniqueSubnavHandle($handle, $item['subnav'] + $ownHandles);
                }

                $item['subnav'][$handle] = $childItem;
            }
        }

        return $item;
    }

    /**
     * Divider payload for Craft's RegisterCpNavItemsEvent.
     * Stable `id` is what sidebar CSS (and JS) uses to find the row — CSS must not
     * wait on JS-added classes or we flash unstyled divider labels on load.
     */
    private function _dividerNavItem(ResolvedNavNode $resolved): array
    {
        $uuid = NodeKey::dividerUuid($resolved->key) ?? StringHelper::toKebabCase($resolved->key);

        return [
            'id' => 'nav-divider-' . $uuid,
            'label' => Craft::t('app', $resolved->label),
            // Sentinel path — never matches a real CP route; href is stripped via linkAttributes.
            'url' => '__cpnav-divider',
            // No `tabindex`: Craft makes any sidebar link that has one a keyboard stop.
            'linkAttributes' => [
                'href' => false,
                'role' => 'presentation',
            ],
        ];
    }

    /** Index Craft badge counts by canonical node key. */
    private function _badgeCountsFromCraftNav(array $navItems): array
    {
        $counts = [];

        foreach ($navItems as $handle => $item) {
            if (!is_array($item)) {
                continue;
            }

            $key = $item[NavSourceBuilder::ITEM_KEY];
            $badge = $item['badgeCount'] ?? null;

            if (is_numeric($badge) && (int)$badge > 0) {
                $counts[$key] = (int)$badge;
            }

            if (!empty($item['subnav']) && is_array($item['subnav'])) {
                $counts += $this->_badgeCountsFromCraftNav($item['subnav']);
            }
        }

        return $counts;
    }

    private function _indexRegistry(array $registryTree): array
    {
        $index = [];

        $walk = function(array $nodes) use (&$index, &$walk): void {
            foreach ($nodes as $node) {
                $index[$node->key] = $node;

                if ($node->children) {
                    $walk($node->children);
                }
            }
        };

        $walk($registryTree);

        return $index;
    }

    private function _relativeUrl(string $url): string
    {
        // External / absolute URLs pass through after site-token substitution.
        if (str_starts_with($url, '//') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $url)) {
            return $url;
        }

        // The site's home page, or a path copied from the address bar, is already complete.
        if ($url === '/' || $this->_hasCpPath($url)) {
            return $url;
        }

        $url = trim($url, '/');

        return $url === '' ? 'dashboard' : $url;
    }

    private function _hasCpPath(string $url): bool
    {
        $cpTrigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;

        if (!$cpTrigger || !str_starts_with($url, '/')) {
            return false;
        }

        $basePath = rtrim((string)parse_url(UrlHelper::baseCpUrl(), PHP_URL_PATH), '/');

        // Without `omitScriptNameInUrls`, the address bar shows `/index.php?p=admin/entries`.
        return (bool)preg_match('/^' . preg_quote($basePath, '/') . '\/(?:index\.php|' . preg_quote($cpTrigger, '/') . ')(?:[\/?#]|$)/', $url);
    }

    /**
     * Prefer the original provider subHandle from nav sources; fall back to a stable
     * key-derived handle for manuals so same-basename siblings do not overwrite.
     */
    private function _subnavHandleFromResolved(ResolvedNavNode $resolved, array $registryIndex): string
    {
        $registry = $registryIndex[$resolved->key] ?? null;

        if ($registry?->subHandle !== null && $registry->subHandle !== '') {
            return (string)$registry->subHandle;
        }

        if (NodeKey::isManual($resolved->key) || NodeKey::isDivider($resolved->key)) {
            [, $uuid] = NodeKey::split($resolved->key);

            return 'manual-' . StringHelper::toKebabCase(substr($uuid, 0, 8));
        }

        // A top-level item isn't a submenu item of its new parent. A short handle such as `settings`
        // would match the selected submenu item of other plugins' pages.
        return preg_replace('/[^\w\-]+/', '-', $resolved->key);
    }

    private function _uniqueSubnavHandle(string $handle, array $existing): string
    {
        $suffix = 2;
        $candidate = $handle . '-' . $suffix;

        while (isset($existing[$candidate])) {
            $suffix++;
            $candidate = $handle . '-' . $suffix;
        }

        return $candidate;
    }

    /**
     * The contents of a stored SVG under the plugin icons folder. Craft makes the IDs in SVG contents
     * unique, but not in a file it's given the path to, and icons often share IDs such as `a`.
     */
    private function _customIconSvg(?string $customIcon): ?string
    {
        $path = CustomIcon::resolveSvgSource($customIcon);
        $svg = $path ? file_get_contents($path) : null;

        // Without a tag, Craft would treat the contents as a path.
        return $svg && stripos($svg, '<svg') !== false ? $svg : null;
    }

    /**
     * Keep legacy path-bearing provider icons live instead of treating them as saved overrides.
     *
     * V5's icon picker only produced bare Craft icon names. Values containing a path separator
     * came from Craft/plugin nav providers and V5 refreshed them from the original nav item.
     */
    private function _resolvedIcon(?string $resolvedIcon, ?string $registryIcon, bool $hasRegistryNode): ?string
    {
        $icon = $resolvedIcon ?? $registryIcon;

        if (!$hasRegistryNode || $icon === null || (!str_contains($icon, '/') && !str_contains($icon, '\\'))) {
            return $icon;
        }

        return $registryIcon;
    }

    /**
     * Map stored icon values onto Craft's nav item keys.
     *
     * Modern Craft nav uses bare system SVG names (`gauge`, `graphql`) on `icon`.
     * Only an explicit `fontIcon:` prefix (migrated / stored override) maps to `fontIcon`.
     */
    private function _applyIcon(array &$item, string $icon, bool $isCustomSvg): void
    {
        if ($isCustomSvg) {
            $item['icon'] = $icon;

            return;
        }

        if ($icon === 'title') {
            // The "First Letter" choice from v5. Craft's `fallbackIconSvg()` fails when a site template shows the menu.
            $item['icon'] = Craft::$app->getView()->renderTemplate('_includes/fallback-icon.svg.twig', ['label' => $item['label']], View::TEMPLATE_MODE_CP);

            return;
        }

        if (str_starts_with($icon, 'fontIcon:')) {
            $item['fontIcon'] = substr($icon, strlen('fontIcon:'));

            return;
        }

        // Bare names, paths, and @aliases are Craft SVG `icon` values — not font ligatures.
        $item['icon'] = $icon;
    }
}
