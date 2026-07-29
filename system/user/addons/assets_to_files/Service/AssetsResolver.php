<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\FieldPlan;
use Mithra62\AssetsToFiles\Service\Plan\Issue;
use Mithra62\AssetsToFiles\Service\Plan\SelectionResolution;

/**
 * Resolves a field's Assets selections to upload-directory-relative paths.
 *
 * exp_assets_selections is the authoritative entry<->file link (the channel
 * data column only stores newline-separated bare file names). Each selection
 * is joined to its exp_assets_files row and exp_assets_folders subfolder to
 * produce (upload_location_id, relative_path).
 */
class AssetsResolver
{
    /**
     * @return array<int, SelectionResolution[]> entry_id => resolutions
     */
    public function resolveSelectionsForField(FieldPlan $plan): array
    {
        $selections = ee()->db->dbprefix('assets_selections');
        $files = ee()->db->dbprefix('assets_files');
        $folders = ee()->db->dbprefix('assets_folders');
        $scope = FieldDiscoveryService::STANDALONE_SCOPE;

        $rows = ee()->db->query(
            "SELECT s.entry_id, COALESCE(s.sort_order, 0) AS sort_order,
                    f.file_id AS asset_file_id, f.file_name, f.source_type,
                    COALESCE(NULLIF(f.filedir_id, 0), fo.filedir_id, 0) AS filedir_id,
                    fo.full_path, f.folder_id,
                    (fo.folder_id IS NULL AND COALESCE(f.folder_id, 0) > 0) AS folder_missing
             FROM {$selections} s
             INNER JOIN {$files} f ON f.file_id = s.file_id
             LEFT JOIN {$folders} fo ON fo.folder_id = f.folder_id
             WHERE s.field_id = ? AND {$scope}
             ORDER BY s.entry_id, sort_order",
            [$plan->fieldId]
        )->result_array();

        $this->detectOrphanedSelections($plan, count($rows));

        $entries = [];
        foreach ($rows as $row) {
            $entryId = (int) $row['entry_id'];
            $assetFileId = (int) $row['asset_file_id'];
            $fileName = (string) $row['file_name'];
            $fullPath = $row['full_path'] !== null ? (string) $row['full_path'] : '';
            $relativePath = Path::normalize($fullPath . '/' . $fileName);

            $resolution = new SelectionResolution(
                $entryId,
                $assetFileId,
                (int) $row['sort_order'],
                (int) $row['filedir_id'],
                $relativePath,
                $fileName
            );

            if ($row['source_type'] !== 'ee') {
                $resolution->block(Issue::REMOTE_SOURCE);
                $plan->addIssue(Issue::error(
                    Issue::REMOTE_SOURCE,
                    "Entry {$entryId}: asset {$assetFileId} lives on a remote source ('{$row['source_type']}'); only local sources are supported.",
                    ['entry_id' => $entryId, 'asset_file_id' => $assetFileId, 'source_type' => $row['source_type']]
                ));
            }

            if ((int) $row['folder_missing'] === 1) {
                $resolution->block(Issue::MISSING_FOLDER_ROW);
                $plan->addIssue(Issue::error(
                    Issue::MISSING_FOLDER_ROW,
                    "Entry {$entryId}: asset {$assetFileId} references Assets folder {$row['folder_id']} which no longer exists.",
                    ['entry_id' => $entryId, 'asset_file_id' => $assetFileId, 'folder_id' => (int) $row['folder_id']]
                ));
            }

            if ($resolution->uploadLocationId <= 0 || $fileName === '') {
                $resolution->block(Issue::MISSING_FOLDER_ROW);
                $plan->addIssue(Issue::error(
                    Issue::MISSING_FOLDER_ROW,
                    "Entry {$entryId}: asset {$assetFileId} has no usable upload directory or file name.",
                    ['entry_id' => $entryId, 'asset_file_id' => $assetFileId]
                ));
            }

            $entries[$entryId][] = $resolution;
        }

        return $this->dedupe($plan, $entries);
    }

    /**
     * Selections whose Assets file record is gone are dropped by the INNER
     * JOIN; surface them by comparing counts.
     */
    private function detectOrphanedSelections(FieldPlan $plan, int $joinedCount): void
    {
        $orphaned = $plan->selectionCount - $joinedCount;
        if ($orphaned > 0) {
            $plan->addIssue(Issue::info(
                Issue::ORPHANED_SELECTION,
                "Field {$plan->fieldId}: {$orphaned} selection(s) reference Assets file records that no longer exist; skipped.",
                ['field_id' => $plan->fieldId, 'count' => $orphaned]
            ));
        }
    }

    /**
     * Collapse duplicate (entry, asset) pairs, keeping the lowest sort_order.
     *
     * @param array<int, SelectionResolution[]> $entries
     * @return array<int, SelectionResolution[]>
     */
    private function dedupe(FieldPlan $plan, array $entries): array
    {
        $duplicateEntries = [];

        foreach ($entries as $entryId => $resolutions) {
            $seen = [];
            $kept = [];
            foreach ($resolutions as $resolution) {
                if (isset($seen[$resolution->assetFileId])) {
                    $duplicateEntries[$entryId] = true;
                    continue;
                }
                $seen[$resolution->assetFileId] = true;
                $kept[] = $resolution;
            }
            $entries[$entryId] = $kept;
        }

        if (!empty($duplicateEntries)) {
            $sample = array_slice(array_keys($duplicateEntries), 0, 100);
            $plan->addIssue(Issue::info(
                Issue::DUPLICATE_SELECTION,
                "Field {$plan->fieldId}: " . count($duplicateEntries)
                    . ' entries select the same asset more than once; duplicates collapsed (entries: '
                    . implode(', ', $sample) . (count($duplicateEntries) > 100 ? ', ...' : '') . ').',
                ['field_id' => $plan->fieldId, 'entries' => array_keys($duplicateEntries)]
            ));
        }

        return $entries;
    }

    /**
     * Fetch Assets per-file metadata for the given asset ids, keyed by id.
     * Used by the registrar's fill-empty metadata copy.
     *
     * @param int[] $assetFileIds
     * @return array<int, array{title: string, description: string, credit: string, location: string}>
     */
    public function fetchMetadata(array $assetFileIds): array
    {
        $files = ee()->db->dbprefix('assets_files');
        $metadata = [];

        foreach (array_chunk(array_values(array_unique($assetFileIds)), 500) as $chunk) {
            $ids = implode(',', array_map('intval', $chunk));
            $rows = ee()->db->query(
                "SELECT file_id, title, alt_text, `desc`, author, location FROM {$files} WHERE file_id IN ({$ids})"
            )->result_array();

            foreach ($rows as $row) {
                $description = trim((string) ($row['desc'] ?? ''));
                if ($description === '') {
                    $description = trim((string) ($row['alt_text'] ?? ''));
                }

                $metadata[(int) $row['file_id']] = [
                    'title' => trim((string) ($row['title'] ?? '')),
                    'description' => $description,
                    'credit' => trim((string) ($row['author'] ?? '')),
                    'location' => trim((string) ($row['location'] ?? '')),
                ];
            }
        }

        return $metadata;
    }
}
