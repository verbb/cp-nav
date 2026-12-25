<?php
namespace verbb\cpnav\nav\resolve;

use verbb\cpnav\events\ModifyResolvedNavEvent;
use verbb\cpnav\nav\customization\CustomizationNode;
use verbb\cpnav\nav\sources\NodeKey;

use craft\base\Component;

/**
 * Merges nav sources with per-layout customizations.
 */
class NavResolver extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_MODIFY_RESOLVED_NAV = 'modifyResolvedNav';


    // Public Methods
    // =========================================================================

    /** Resolve ordered nodes; configuration editors can omit transient display events. */
    public function resolve(array $registryTree, array $overlayByKey = [], ?string $layoutUid = null, bool $applyEvents = true): array
    {
        $registryIndex = $this->_indexRegistry($registryTree);
        // Missing registry keys get a resolve-time sort between Craft’s default neighbours,
        // not absolute defaultOrder*10 (that collides with frozen pre-appearance overlay sorts).
        $workingOverlay = $this->_insertMissingAtDefaultPositions($registryIndex, $overlayByKey);

        $resolved = [];

        foreach ($workingOverlay as $key => $overlay) {
            $isCustomizationOnly = NodeKey::isCustomizationOnly($key);
            $registry = $registryIndex[$key] ?? null;

            // Stale canonical customization keys are ignored at resolve time.
            if (!$isCustomizationOnly && $registry === null) {
                continue;
            }

            // null parent = inherit registry; '' = explicit root; key = nest under that node.
            $parentKey = $overlay->resolvedParent($registry['defaultParent'] ?? null);

            // Manual/divider: overlay only. Registry nodes inherit Craft `external` (e.g. GraphiQL)
            // unless the overlay explicitly sets newWindow true.
            $newWindow = $isCustomizationOnly
                ? $overlay->newWindow
                : ($overlay->newWindow || (bool)($registry['node']->defaultExternal ?? false));

            $resolved[] = new ResolvedNavNode(
                key: $key,
                label: $overlay->label ?? $registry['node']->defaultLabel ?? '',
                url: $overlay->url ?? $registry['node']->defaultUrl ?? '',
                sort: $overlay->sort,
                parentKey: $parentKey,
                source: $registry['node']->source ?? (string)($overlay->type ?? 'manual'),
                enabled: $overlay->enabled,
                icon: $overlay->icon ?? $registry['node']->icon ?? null,
                customIcon: $overlay->customIcon ?? null,
                newWindow: $newWindow,
            );
        }

        // Manual/divider under a removed parent promote to top level.
        $resolved = $this->_reparentOrphans($resolved);
        $resolved = $this->_placeAroundDividers($resolved);
        $resolved = $this->_promoteNestedParents($resolved);
        $resolved = $this->_sortTree($resolved);

        if ($applyEvents && $this->hasEventHandlers(self::EVENT_MODIFY_RESOLVED_NAV)) {
            $event = new ModifyResolvedNavEvent([
                'resolvedNodes' => $resolved,
                'layoutUid' => $layoutUid,
            ]);
            $this->trigger(self::EVENT_MODIFY_RESOLVED_NAV, $event);
            $resolved = $this->_sortTree($event->resolvedNodes);
        }

        return $resolved;
    }


    // Private Methods
    // =========================================================================

    /**
     * Ensure every nav source key has a working customization entry, with new keys sorted
     * between the nearest lower/higher *default* siblings already present.
     */
    private function _insertMissingAtDefaultPositions(array $registryIndex, array $overlayByKey): array
    {
        $workingOverlay = $overlayByKey;
        $byParent = [];

        foreach ($registryIndex as $key => $indexed) {
            $parentGroup = $indexed['defaultParent'] ?? '';
            $byParent[$parentGroup][] = [
                'key' => $key,
                'defaultOrder' => $indexed['defaultOrder'],
                'defaultParent' => $indexed['defaultParent'],
            ];
        }

        foreach ($byParent as &$siblings) {
            usort($siblings, fn(array $a, array $b): int => $a['defaultOrder'] <=> $b['defaultOrder']);
        }

        unset($siblings);

        // With no saved overrides there are no competing anchors to search for.
        // Preserve the usual initial offset and ten-point sibling spacing in one pass.
        if ($overlayByKey === []) {
            foreach ($byParent as $siblings) {
                $sort = null;
                $previousOrder = null;

                foreach ($siblings as $indexed) {
                    if (NodeKey::isCustomizationOnly($indexed['key'])) {
                        continue;
                    }

                    if ($sort === null) {
                        $sort = $indexed['defaultOrder'] * 10;
                    } elseif ($indexed['defaultOrder'] !== $previousOrder) {
                        $sort += 10;
                    }

                    $workingOverlay[$indexed['key']] = new CustomizationNode($indexed['key'], true, $sort);
                    $previousOrder = $indexed['defaultOrder'];
                }
            }

            return $workingOverlay;
        }

        // Insert in Craft defaultOrder so each new key can anchor against ones we just placed.
        foreach ($byParent as $parentGroup => $siblings) {
            $parentKey = $parentGroup === '' ? null : $parentGroup;
            $orderGroups = [];

            foreach ($siblings as $indexed) {
                $orderGroups[$indexed['defaultOrder']][] = $indexed;
            }

            // Future anchors are existing overrides. Keep their keys, not sorts: opening
            // an integer gap may shift an anchor before a later insertion reads it.
            $nextKeys = [];
            $nextKey = null;

            foreach (array_reverse($orderGroups, true) as $order => $group) {
                $nextKeys[$order] = $nextKey;

                foreach ($group as $indexed) {
                    $node = $workingOverlay[$indexed['key']] ?? null;

                    if ($node && $node->resolvedParent($indexed['defaultParent']) === $parentKey) {
                        $nextKey = $indexed['key'];

                        break;
                    }
                }
            }

            $previousKey = null;

            foreach ($orderGroups as $order => $group) {
                foreach ($group as $indexed) {
                    $key = $indexed['key'];

                    if (isset($workingOverlay[$key]) || NodeKey::isCustomizationOnly($key)) {
                        continue;
                    }

                    $sort = $this->_defaultPositionSort(
                        $key,
                        $indexed['defaultOrder'],
                        $parentKey,
                        $previousKey,
                        $nextKeys[$order],
                        $workingOverlay,
                        $registryIndex,
                    );

                    // Inherit registry parent — do not snapshot it into the working overlay.
                    $workingOverlay[$key] = new CustomizationNode(
                        key: $key,
                        enabled: true,
                        sort: $sort,
                        parent: null,
                    );
                }

                // Equal default orders are peers, never anchors for each other.
                foreach ($group as $indexed) {
                    $node = $workingOverlay[$indexed['key']] ?? null;

                    if ($node && $node->resolvedParent($indexed['defaultParent']) === $parentKey) {
                        $previousKey = $indexed['key'];
                    }
                }
            }
        }

        return $workingOverlay;
    }

    /**
     * Pick a sort between the nearest preceding/following registry siblings that still share
     * this parent in the working overlay. Falls back to defaultOrder*10 only when no anchors exist.
     */
    private function _defaultPositionSort(
        string $key,
        int $defaultOrder,
        ?string $parentKey,
        ?string $previousKey,
        ?string $nextKey,
        array &$workingOverlay,
        array $registryIndex = [],
    ): int {
        $prevSort = $previousKey === null ? null : $workingOverlay[$previousKey]->sort;
        $nextSort = $nextKey === null ? null : $workingOverlay[$nextKey]->sort;

        if ($prevSort !== null && $nextSort !== null) {
            $mid = intdiv($prevSort + $nextSort, 2);

            if ($mid > $prevSort && $mid < $nextSort) {
                return $mid;
            }

            // No integer gap (e.g. 20 then 21) — open a slot after prev at resolve time only.
            $sort = $prevSort + 1;
            $this->_shiftSiblingSortsFrom($workingOverlay, $parentKey, $sort, $key, $registryIndex);

            return $sort;
        }

        if ($prevSort !== null) {
            return $prevSort + 10;
        }

        if ($nextSort !== null) {
            $sort = $nextSort - 10;

            if ($sort < 0) {
                $sort = 0;
            }

            // next was already at 0…9 — make room rather than collide / go negative.
            if ($sort >= $nextSort) {
                $sort = $nextSort;
                $this->_shiftSiblingSortsFrom($workingOverlay, $parentKey, $sort, $key, $registryIndex);
            }

            return $sort;
        }

        return $defaultOrder * 10;
    }

    /**
     * Bump same-parent working sorts at/after $fromSort so a newly inserted key can own that slot.
     * Resolve-time only — does not write project config.
     */
    private function _shiftSiblingSortsFrom(
        array &$workingOverlay,
        ?string $parentKey,
        int $fromSort,
        string $exceptKey,
        array $registryIndex = [],
    ): void {
        foreach ($workingOverlay as $key => $node) {
            if ($key === $exceptKey || $node->sort < $fromSort) {
                continue;
            }

            $defaultParent = $registryIndex[$key]['defaultParent'] ?? null;

            if ($node->resolvedParent($defaultParent) !== $parentKey) {
                continue;
            }

            $workingOverlay[$key] = new CustomizationNode(
                key: $node->key,
                enabled: $node->enabled,
                sort: $node->sort + 1,
                parent: $node->parent,
                label: $node->label,
                type: $node->type,
                url: $node->url,
                icon: $node->icon,
                customIcon: $node->customIcon,
                newWindow: $node->newWindow,
            );
        }
    }

    private function _reparentOrphans(array $resolved): array
    {
        $keys = [];

        foreach ($resolved as $node) {
            $keys[$node->key] = true;
        }

        $out = [];

        foreach ($resolved as $node) {
            if ($node->parentKey === null || isset($keys[$node->parentKey])) {
                $out[] = $node;

                continue;
            }

            // Parent missing from resolved tree — only customization-only nodes should float up.
            if (NodeKey::isCustomizationOnly($node->key)) {
                $out[] = $node->withParentKey(null, true);

                continue;
            }

            $out[] = $node->withParentKey(null, false);
        }

        return $out;
    }

    /**
     * Dividers are section breaks, so they're always at the top level and nothing is nested under them.
     * Before v6 both were possible, so place such items after the parent they were saved with.
     */
    private function _placeAroundDividers(array $resolved): array
    {
        $byParent = [];

        foreach ($this->_sortTree($resolved) as $node) {
            $byParent[$node->parentKey ?? ''][] = $node;
        }

        $roots = [];
        $moved = [];

        $walk = function(string $parentKey, bool $visible) use (&$walk, &$roots, &$moved, $byParent): void {
            foreach ($byParent[$parentKey] ?? [] as $node) {
                $isMoved = $parentKey !== '' && (NodeKey::isDivider($node->key) || NodeKey::isDivider($parentKey));

                if ($parentKey === '' || $isMoved) {
                    // Hiding a parent hides the items nested beneath it.
                    $roots[$node->key] = $node->enabled && ($visible || !$isMoved);
                }

                if ($isMoved) {
                    $moved[$node->key] = true;
                }

                $walk($node->key, $visible && $node->enabled);
            }
        };

        $walk('', true);

        if (!$moved) {
            return $resolved;
        }

        $sorts = array_flip(array_keys($roots));

        return array_map(fn(ResolvedNavNode $node): ResolvedNavNode => isset($sorts[$node->key]) ? new ResolvedNavNode(
            key: $node->key,
            label: $node->label,
            url: $node->url,
            sort: ($sorts[$node->key] + 1) * 10,
            parentKey: null,
            source: $node->source,
            enabled: $roots[$node->key],
            icon: $node->icon,
            customIcon: $node->customIcon,
            newWindow: $node->newWindow,
            isOrphan: $node->isOrphan,
        ) : $node, $resolved);
    }

    /**
     * The sidebar has two levels. A nested item can gain submenu items later, such as after a plugin
     * update, so show it at the top level, after its saved parent, for as long as it has them.
     */
    private function _promoteNestedParents(array $resolved): array
    {
        $byKey = array_column($resolved, null, 'key');
        $hasChildren = array_flip(array_filter(array_column($resolved, 'parentKey')));
        $roots = [];
        $others = [];
        $promoted = false;

        foreach ($resolved as $node) {
            if ($node->parentKey !== null && !isset($hasChildren[$node->key])) {
                $others[] = $node;

                continue;
            }

            $parent = $node->parentKey === null ? null : $byKey[$node->parentKey];
            $promoted = $promoted || $parent !== null;
            // The parent's place first, then the item's own place beneath it.
            $roots[] = [$parent->sort ?? $node->sort, $parent->key ?? $node->key, $parent ? 1 : 0, $node->sort, $node->key, $parent];
        }

        if (!$promoted) {
            return $resolved;
        }

        usort($roots, fn(array $a, array $b): int => array_slice($a, 0, 5) <=> array_slice($b, 0, 5));

        foreach ($roots as $index => [, , , , $key, $parent]) {
            $node = $byKey[$key];

            $others[] = new ResolvedNavNode(
                key: $key,
                label: $node->label,
                url: $node->url,
                sort: ($index + 1) * 10,
                parentKey: null,
                source: $node->source,
                // Hiding a parent hides the items nested beneath it.
                enabled: $node->enabled && ($parent->enabled ?? true),
                icon: $node->icon,
                customIcon: $node->customIcon,
                newWindow: $node->newWindow,
                isOrphan: $node->isOrphan,
            );
        }

        return $others;
    }

    private function _indexRegistry(array $registryTree): array
    {
        $index = [];

        $walk = function(array $nodes, ?string $parentKey) use (&$index, &$walk): void {
            foreach ($nodes as $node) {
                $index[$node->key] = [
                    'node' => $node,
                    'defaultOrder' => $node->defaultOrder,
                    'defaultParent' => $parentKey,
                ];

                if ($node->children) {
                    $walk($node->children, $node->key);
                }
            }
        };

        $walk($registryTree, null);

        return $index;
    }

    private function _sortTree(array $nodes): array
    {
        usort($nodes, function(ResolvedNavNode $a, ResolvedNavNode $b): int {
            if (($a->parentKey ?? '') !== ($b->parentKey ?? '')) {
                return strcmp($a->parentKey ?? '', $b->parentKey ?? '');
            }

            if ($a->sort !== $b->sort) {
                return $a->sort <=> $b->sort;
            }

            return strcmp($a->key, $b->key);
        });

        return $nodes;
    }
}
