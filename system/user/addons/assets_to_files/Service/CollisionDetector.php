<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\FieldPlan;
use Mithra62\AssetsToFiles\Service\Plan\Issue;
use Mithra62\AssetsToFiles\Service\Plan\SelectionResolution;

/**
 * Detects destination-identity collisions across a field's resolutions.
 *
 * Identity is (upload_location_id, lowercased relative path) — never the
 * file name alone. Distinct Assets records sharing an identity are only a
 * warning (both entries end up on the same native file, which is coherent);
 * paths differing only by case are flagged because they are the same file
 * on case-insensitive filesystems but different native records on others.
 */
class CollisionDetector
{
    /**
     * @param array<int, SelectionResolution[]> $entries
     */
    public function detect(FieldPlan $plan, array $entries): void
    {
        $byIdentity = [];

        foreach ($entries as $resolutions) {
            foreach ($resolutions as $resolution) {
                if (!$resolution->resolvable) {
                    continue;
                }

                $identity = Path::identity($resolution->uploadLocationId, $resolution->relativePath);
                $byIdentity[$identity]['assets'][$resolution->assetFileId] = true;
                $byIdentity[$identity]['paths'][$resolution->relativePath] = true;
                $byIdentity[$identity]['entries'][$resolution->entryId] = true;
            }
        }

        foreach ($byIdentity as $identity => $group) {
            if (count($group['assets']) > 1) {
                $assetIds = array_keys($group['assets']);
                $plan->addIssue(Issue::warning(
                    Issue::DUPLICATE_ASSET_IDENTITY,
                    'Assets records ' . implode(', ', $assetIds) . " map to the same destination ({$identity}); affected entries will share one native file.",
                    ['identity' => $identity, 'asset_file_ids' => $assetIds]
                ));
            }

            if (count($group['paths']) > 1) {
                // Same identity but multiple original spellings = case-only
                // difference. On case-insensitive filesystems these are one
                // physical file; entries stay migratable but admins should
                // reconcile the records.
                $plan->addIssue(Issue::warning(
                    Issue::CASE_ONLY_COLLISION,
                    'Paths ' . implode(' / ', array_keys($group['paths'])) . ' differ only by letter case; verify they are the same file.',
                    ['identity' => $identity, 'paths' => array_keys($group['paths']), 'entries' => array_keys($group['entries'])]
                ));
            }
        }
    }

    /**
     * Predict clean-name collisions among paths that still need native
     * registration: syncFiles() renames files whose names fail EE's
     * cleaning rules, and two dirty names can clean to the same target.
     *
     * @param array<int, string[]> $unresolvedPathsByLocation upload_location_id => paths
     */
    public function detectCleanNameCollisions(FieldPlan $plan, array $unresolvedPathsByLocation): void
    {
        if (!isset(ee()->filemanager)) {
            ee()->load->library('filemanager');
        }

        foreach ($unresolvedPathsByLocation as $locationId => $paths) {
            $byCleaned = [];

            foreach ($paths as $path) {
                try {
                    $cleaned = ee()->filemanager->clean_subdir_and_filename($path, $locationId, [
                        'convert_spaces' => false,
                        'ignore_dupes' => true,
                    ]);
                } catch (\Throwable $e) {
                    continue;
                }

                $cleaned = Path::normalize((string) $cleaned);

                if ($cleaned !== Path::normalize($path)) {
                    $plan->addIssue(Issue::warning(
                        Issue::NEEDS_CLEANING,
                        "Path '{$path}' (dir {$locationId}) will be renamed to '{$cleaned}' on disk during registration.",
                        ['upload_location_id' => $locationId, 'path' => $path, 'cleaned' => $cleaned]
                    ));
                }

                $byCleaned[mb_strtolower($cleaned)][] = $path;
            }

            foreach ($byCleaned as $cleaned => $sources) {
                if (count($sources) > 1) {
                    $plan->addIssue(Issue::error(
                        Issue::CLEAN_NAME_COLLISION,
                        'Paths ' . implode(' / ', $sources) . " (dir {$locationId}) would all be cleaned to '{$cleaned}'; registration would overwrite. Resolve manually first.",
                        ['upload_location_id' => $locationId, 'cleaned' => $cleaned, 'paths' => $sources]
                    ));
                }
            }
        }
    }
}
