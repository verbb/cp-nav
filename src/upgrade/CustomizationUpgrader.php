<?php
namespace verbb\cpnav\upgrade;

use verbb\cpnav\models\LayoutNavItem;
use verbb\cpnav\nav\customization\CustomizationNode;

/**
 * Transforms v5 Navigation rows into customization nodes.
 */
final class CustomizationUpgrader
{
    // Public Methods
    // =========================================================================

    public function upgradeNavigations(array $navigations): array
    {
        if ($navigations === []) {
            return [];
        }

        $byId = [];

        foreach ($navigations as $navigation) {
            if ($navigation->id) {
                $byId[$navigation->id] = $navigation;
            }
        }

        // Identity follows the provider's original tree, even after an item was moved or outdented.
        $keysById = [];
        $keys = [];

        foreach ($navigations as $index => $navigation) {
            $originalParent = $byId[$navigation->prevParentId] ?? null;

            if ($navigation->prevLevel === null && $navigation->prevParentId === null) {
                $originalParent = $byId[$navigation->parentId] ?? null;
            }

            $keys[$index] = V5KeyMap::resolveKey($navigation, $originalParent);

            if ($navigation->id) {
                $keysById[$navigation->id] = $keys[$index];
            }
        }

        $resolved = [];

        foreach ($navigations as $index => $navigation) {
            // Current parentId is authoritative. Only fall back to prevParentId when the
            // referenced parent row is missing (orphan recovery) — never when parentId is
            // explicitly null/0 (intentional v5 outdent to root).
            $parent = null;

            if ($navigation->parentId) {
                $parent = $byId[$navigation->parentId] ?? null;

                if (!$parent && $navigation->prevParentId) {
                    $parent = $byId[$navigation->prevParentId] ?? null;
                }
            }

            $parentKey = $parent ? $keysById[$parent->id] : null;
            $key = $keys[$index];

            // Sync bugs can duplicate rows — keep the lowest sortOrder per key. A module's item can share a
            // plugin's URL, and the live menu gives the key to the plugin's own item.
            $rank = [!$navigation->type, $navigation->sortOrder ?? PHP_INT_MAX];

            if (isset($resolved[$key]) && $resolved[$key]['rank'] <= $rank) {
                continue;
            }

            $resolved[$key] = [
                'navigation' => $navigation,
                'parentKey' => $parentKey,
                'sortOrder' => $navigation->sortOrder ?? 0,
                'rank' => $rank,
            ];
        }

        $groups = [];

        foreach ($resolved as $key => $row) {
            $parentKey = $row['parentKey'] ?? '';
            $groups[$parentKey][$key] = $row;
        }

        $customizations = [];

        foreach ($groups as $parentKey => $siblings) {
            uasort($siblings, fn(array $a, array $b) => ($a['sortOrder'] ?? 0) <=> ($b['sortOrder'] ?? 0));

            $sort = 0;

            foreach ($siblings as $key => $row) {
                $sort += 10;
                $customizations[$key] = $this->_buildCustomizationNode(
                    $row['navigation'],
                    $key,
                    $parentKey === '' ? null : $parentKey,
                    $sort,
                );
            }
        }

        return $customizations;
    }


    // Private Methods
    // =========================================================================

    private function _buildCustomizationNode(
        LayoutNavItem $navigation,
        string $key,
        ?string $parentKey,
        int $sort,
    ): CustomizationNode {
        $isCustomizationOnly = $navigation->isManual() || $navigation->isDivider();

        // Manuals/dividers always keep their label (v5 often sets currLabel === prevLabel on create).
        // Canonical nodes only store a delta when the label was renamed.
        $label = null;

        if ($isCustomizationOnly) {
            $label = $navigation->currLabel;
        } elseif ($navigation->currLabel !== $navigation->prevLabel) {
            $label = $navigation->currLabel;
        }

        $url = null;

        if ($isCustomizationOnly) {
            $url = $navigation->url;
        } elseif (($navigation->url ?? null) !== ($navigation->prevUrl ?? null)) {
            $url = $navigation->url;
        }

        $type = $isCustomizationOnly ? $navigation->type : null;
        $icon = $isCustomizationOnly
            ? ($navigation->icon ?: null)
            : $this->_migratedCanonicalIcon($navigation);

        // Explicit root vs nested — never leave null (inherit) for migrated placement.
        $storedParent = $parentKey === null
            ? CustomizationNode::PARENT_ROOT
            : $parentKey;

        return new CustomizationNode(
            key: $key,
            enabled: (bool)$navigation->enabled,
            sort: $sort,
            parent: $storedParent,
            label: $label,
            type: $type,
            url: $url,
            icon: $icon,
            customIcon: $navigation->customIcon ?: null,
            newWindow: (bool)$navigation->newWindow,
        );
    }

    /**
     * Do not turn a V5 provider icon into a V6 customization override.
     *
     * V5's icon picker only produced bare Craft icon names. Values containing a path separator
     * came from Craft/plugin nav providers and were refreshed from the original nav item at render time.
     * It also saved Craft's default icon name on every Craft item, whether or not anyone edited it.
     */
    private function _migratedCanonicalIcon(LayoutNavItem $navigation): ?string
    {
        $icon = $navigation->icon;

        if (!$icon || str_contains($icon, '/') || str_contains($icon, '\\')) {
            return null;
        }

        $defaultUrl = trim((string)($navigation->prevUrl ?? $navigation->url), '/');

        return in_array($icon, self::DEFAULT_CRAFT_ICONS[$defaultUrl] ?? [], true) ? null : $icon;
    }


    // Constants
    // =========================================================================

    // The icons v3, v4 and v5 saved by default for each Craft item.
    private const DEFAULT_CRAFT_ICONS = [
        'dashboard' => ['gauge'],
        'entries' => ['newspaper', 'section'],
        'globals' => ['globe'],
        'categories' => ['sitemap', 'tree'],
        'assets' => ['image', 'asset', 'assets'],
        'users' => ['user-group', 'users'],
        'graphql' => ['graphql'],
        'utilities' => ['wrench', 'tool'],
        'settings' => ['gear', 'settings'],
        'plugin-store' => ['plug', 'plugin'],
    ];
}
