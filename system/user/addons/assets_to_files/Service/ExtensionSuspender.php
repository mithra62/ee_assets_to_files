<?php

namespace Mithra62\AssetsToFiles\Service;

/**
 * Suspends specific extension hooks for the duration of a batch of
 * ChannelEntry saves, then restores them exactly as they were.
 *
 * Migrating entries writes values through ChannelEntry models (see
 * Migrator::writeEntryValues) so EE's own file_usage/cache bookkeeping
 * stays correct. That means every migrated entry fires a normal
 * after_channel_entry_save event, and any third-party extension hooked to
 * it runs once per entry too — including cache-invalidation add-ons (e.g.
 * BoldMinded Speedy) whose per-save filesystem work is sized for
 * occasional front-end saves, not tens of thousands back-to-back.
 *
 * This mutates only the in-memory hook registry that EE_Extensions loads
 * once at boot (legacy/libraries/Extensions.php: :query on construct,
 * cached in $this->extensions for the rest of the request) — it never
 * touches exp_extensions, so nothing is disabled outside this process and
 * there is nothing to clean up in the database if the run is interrupted.
 */
class ExtensionSuspender
{
    /**
     * Extension classes known to hook entry saves in ways that are safe to
     * skip during a migration batch — their effect (e.g. breaking a page
     * cache) is superseded by clearing that cache once after the run.
     */
    const SUSPENDABLE_CLASSES = [
        'Speedy_ext', // BoldMinded Speedy: breaks page/fragment cache per entry save
    ];

    /**
     * Remove the suspendable classes from every hook they're registered on.
     *
     * @return array Snapshot of what was removed, for restore(). Empty if
     *               none of the target extensions are installed/enabled.
     */
    public function suspend(): array
    {
        if (!isset(ee()->extensions) || empty(ee()->extensions->extensions)) {
            return [];
        }

        $targets = array_flip(self::SUSPENDABLE_CLASSES);
        $snapshot = [];

        foreach (ee()->extensions->extensions as $hook => $priorities) {
            foreach ($priorities as $priority => $classes) {
                foreach ($classes as $class => $definition) {
                    if (!isset($targets[$class])) {
                        continue;
                    }

                    $snapshot[$hook][$priority][$class] = $definition;
                    unset(ee()->extensions->extensions[$hook][$priority][$class]);
                }
            }
        }

        return $snapshot;
    }

    /**
     * Distinct class names present in a suspend() snapshot, for reporting.
     *
     * @return string[]
     */
    public function suspendedClassNames(array $snapshot): array
    {
        $names = [];
        foreach ($snapshot as $priorities) {
            foreach ($priorities as $classes) {
                foreach (array_keys($classes) as $class) {
                    $names[$class] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * Restore exactly what suspend() removed.
     */
    public function restore(array $snapshot): void
    {
        foreach ($snapshot as $hook => $priorities) {
            foreach ($priorities as $priority => $classes) {
                foreach ($classes as $class => $definition) {
                    ee()->extensions->extensions[$hook][$priority][$class] = $definition;
                }
            }
        }
    }
}
