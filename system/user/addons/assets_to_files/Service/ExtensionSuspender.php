<?php

namespace Mithra62\AssetsToFiles\Service;

/**
 * Suspends specific extension hooks for the duration of a batch of
 * ChannelEntry saves, then restores them exactly as they were.
 *
 * Migrating entries writes values through ChannelEntry models (see
 * Migrator::writeEntryValues) so EE's own file_usage bookkeeping stays
 * correct. That means every migrated entry fires the normal
 * after_channel_entry_save / after_channel_entry_update events, and any
 * third-party extension hooked to them runs once per entry too — cache
 * breakers and search indexers sized for occasional front-end saves, not
 * tens of thousands back-to-back.
 *
 * This mutates only the in-memory hook registry that EE_Extensions loads
 * once at boot (legacy/libraries/Extensions.php: queried in the
 * constructor, then cached in $this->extensions for the rest of the
 * request) — it never touches exp_extensions, so nothing is disabled
 * outside this process and there is nothing to clean up in the database if
 * the run is interrupted.
 *
 * Suspending means the work those extensions would have done per entry does
 * NOT happen. Each one therefore needs a single equivalent action after the
 * run; Reporter::followUps() prints what.
 */
class ExtensionSuspender
{
    /**
     * Extension classes whose per-save work is safe to skip during a
     * migration batch because one equivalent action afterwards covers the
     * whole run.
     *
     * Names are matched case-insensitively — EE normalises the class column
     * to ucfirst(strtolower()) when it builds the registry, so entries here
     * do not have to guess that casing.
     */
    const SUSPENDABLE_CLASSES = [
        // Breaks page/fragment cache per entry save. Compensate with
        // `eecli.php speedy:clear`.
        'Speedy_ext',
        // Deletes the entry from the search index and fully re-tokenises it
        // per save. Compensate by rebuilding the affected collections.
        'Pro_search_ext',
    ];

    /**
     * Remove the suspendable classes from every hook they're registered on.
     *
     * Empty priority buckets and hook keys are pruned as well, so a
     * suspended hook is indistinguishable from one nothing is registered on
     * — otherwise active_hook() keeps reporting true for an empty array.
     *
     * @return array Snapshot of what was removed, for restore(). Empty if
     *               none of the target extensions are installed/enabled.
     */
    public function suspend(): array
    {
        if (!isset(ee()->extensions) || empty(ee()->extensions->extensions)) {
            return [];
        }

        $targets = $this->targetKeys();
        $snapshot = [];

        foreach (ee()->extensions->extensions as $hook => $priorities) {
            foreach ($priorities as $priority => $classes) {
                foreach ($classes as $class => $definition) {
                    if (!isset($targets[$this->normalize($class)])) {
                        continue;
                    }

                    $snapshot[$hook][$priority][$class] = $definition;
                    unset(ee()->extensions->extensions[$hook][$priority][$class]);
                }

                if (empty(ee()->extensions->extensions[$hook][$priority])) {
                    unset(ee()->extensions->extensions[$hook][$priority]);
                }
            }

            if (empty(ee()->extensions->extensions[$hook])) {
                unset(ee()->extensions->extensions[$hook]);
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
     * Restore exactly what suspend() removed, recreating any hook and
     * priority keys that were pruned.
     */
    public function restore(array $snapshot): void
    {
        if (empty($snapshot) || !isset(ee()->extensions)) {
            return;
        }

        foreach ($snapshot as $hook => $priorities) {
            foreach ($priorities as $priority => $classes) {
                foreach ($classes as $class => $definition) {
                    ee()->extensions->extensions[$hook][$priority][$class] = $definition;
                }
            }
        }
    }

    /**
     * @return array<string, bool> Normalised class name => true
     */
    private function targetKeys(): array
    {
        $keys = [];
        foreach (self::SUSPENDABLE_CLASSES as $class) {
            $keys[$this->normalize($class)] = true;
        }

        return $keys;
    }

    /**
     * The casing EE_Extensions stores class names under.
     */
    private function normalize(string $class): string
    {
        return ucfirst(strtolower($class));
    }
}
