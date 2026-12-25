<?php
namespace verbb\cpnav\nav\render;

use verbb\cpnav\nav\resolve\ResolvedNavNode;
use verbb\cpnav\nav\sources\NavSourceBuilder;
use verbb\cpnav\nav\sources\NodeKey;

use Craft;
use craft\base\Component;

/** Applies the current user's native menu visibility to the customized navigation. */
final class NavPermissions extends Component
{
    // Public Methods
    // =========================================================================

    public function filter(array $resolved, array $registryTree, ?array $navItems = null): array
    {
        // The registry is an admin catalog, never evidence of another user's access.
        // During sidebar rendering, reuse the live event so providers run only once for this user.
        if ($navItems !== null) {
            $keys = $this->_keysFromNavItems($navItems);
        } else {
            $identity = Craft::$app->getUser()->getIdentity();
            $keys = $identity ? (new NavSourceBuilder())->buildKeys($identity) : [];
        }

        $visible = array_fill_keys($keys, true);

        $filtered = array_values(array_filter(
            $resolved,
            fn(ResolvedNavNode $node) => NodeKey::isCustomizationOnly($node->key) || isset($visible[$node->key]),
        ));

        return $this->_promoteChildrenOfDeniedParents($resolved, $filtered);
    }


    // Private Methods
    // =========================================================================

    /**
     * Show items at the top level, in their parent's place, when this user can't access that parent.
     * A parent hidden in the layout still hides its children.
     */
    private function _promoteChildrenOfDeniedParents(array $resolved, array $filtered): array
    {
        $kept = array_fill_keys(array_column($filtered, 'key'), true);
        $denied = [];

        foreach ($resolved as $node) {
            if ($node->enabled && !isset($kept[$node->key])) {
                $denied[$node->key] = $node;
            }
        }

        $roots = [];
        $others = [];
        $promoted = false;

        foreach ($filtered as $node) {
            $parent = $node->parentKey !== null ? ($denied[$node->parentKey] ?? null) : null;

            if ($node->parentKey !== null && !$parent) {
                $others[] = $node;

                continue;
            }

            $promoted = $promoted || $parent !== null;
            // The parent's place first, then the item's own place beneath it.
            $roots[] = [$parent?->sort ?? $node->sort, $parent?->key ?? $node->key, $parent ? $node->sort : 0, $node];
        }

        if (!$promoted) {
            return $filtered;
        }

        usort($roots, fn(array $a, array $b): int => array_slice($a, 0, 3) <=> array_slice($b, 0, 3) ?: strcmp($a[3]->key, $b[3]->key));

        foreach ($roots as $index => [, , , $node]) {
            $others[] = $node->withRootSort(($index + 1) * 10);
        }

        return $others;
    }

    private function _keysFromNavItems(array $navItems, ?string $parentKey = null): array
    {
        $keys = [];

        foreach ($navItems as $handle => $item) {
            if (!is_array($item)) {
                continue;
            }

            $key = NodeKey::fromNavItem($item, $parentKey, (string)$handle);
            $keys[] = $key;

            if (isset($item['subnav']) && is_array($item['subnav'])) {
                array_push($keys, ...$this->_keysFromNavItems($item['subnav'], $key));
            }
        }

        return $keys;
    }
}
