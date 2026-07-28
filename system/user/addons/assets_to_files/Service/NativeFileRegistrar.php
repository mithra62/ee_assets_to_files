<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\FieldPlan;
use Mithra62\AssetsToFiles\Service\Plan\Issue;

/**
 * Creates native file records for physical files EE does not know yet.
 *
 * Creation always goes through UploadDestination::syncFiles() — never a
 * direct exp_files insert — so EE computes mime types, dimensions, and
 * thumbnails exactly as its own sync tooling would. Two core behaviors
 * shape this class:
 *
 * - Parent Directory records must exist before a child file syncs, so
 *   subfolders are registered depth-first.
 * - syncFiles() physically renames files whose names fail EE's cleaning
 *   rules, so every registration is re-resolved by the original path
 *   first and the cleaned path second.
 *
 * TODO(MSM): syncFiles() stamps new exp_files.site_id from the current
 * site context. On multi-site installs where an upload directory belongs
 * to another site, verify the resulting site_id — if wrong, the site
 * context must be switched around registration.
 */
class NativeFileRegistrar
{
    /** @var NativeFileResolver */
    private $resolver;

    public function __construct(NativeFileResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /**
     * Make sure a Directory record exists for every subfolder in $paths.
     *
     * @param \ExpressionEngine\Model\File\UploadDestination $destination
     * @param string[] $paths Normalized file paths whose ancestors must exist
     */
    public function ensureDirectories($destination, array $paths, FieldPlan $plan): void
    {
        $directories = [];
        foreach ($paths as $path) {
            $segments = explode('/', Path::normalize($path));
            array_pop($segments); // drop the file name
            $ancestor = '';
            foreach ($segments as $segment) {
                $ancestor = $ancestor === '' ? $segment : $ancestor . '/' . $segment;
                $directories[$ancestor] = substr_count($ancestor, '/');
            }
        }

        if (empty($directories)) {
            return;
        }

        // Depth-ascending so every parent exists before its children.
        asort($directories);

        foreach (array_keys($directories) as $directoryPath) {
            if ($this->directoryExists($destination, $directoryPath)) {
                continue;
            }

            try {
                $destination->syncFiles([$directoryPath]);
            } catch (\Throwable $e) {
                // fall through to the re-check below
            }

            if (!$this->directoryExists($destination, $directoryPath)) {
                $plan->addIssue(Issue::error(
                    Issue::DIRECTORY_REGISTER_FAILED,
                    "Could not register subfolder '{$directoryPath}' in upload directory {$destination->getId()}.",
                    ['upload_location_id' => (int) $destination->getId(), 'path' => $directoryPath]
                ));
            }
        }
    }

    private function directoryExists($destination, string $directoryPath): bool
    {
        try {
            $entity = $destination->getFileByPath($directoryPath);
        } catch (\Throwable $e) {
            return false;
        }

        return $entity !== null
            && strcasecmp((string) $entity->model_type, 'Directory') === 0
            && $entity->file_name === basename($directoryPath);
    }

    /**
     * Register the given paths natively and return the resolved file ids.
     *
     * @param \ExpressionEngine\Model\File\UploadDestination $destination
     * @param string[] $relativePaths Normalized paths with no native record yet
     * @return array<string, int> path => native file_id (successes only)
     */
    public function registerFiles($destination, array $relativePaths, FieldPlan $plan): array
    {
        $resolved = [];
        $locationId = (int) $destination->getId();

        foreach (array_chunk($relativePaths, 5) as $chunk) {
            try {
                $result = $destination->syncFiles($chunk);
            } catch (\Throwable $e) {
                $result = [$e->getMessage()];
            }

            $syncErrors = is_array($result) ? $result : [];

            foreach ($chunk as $path) {
                $entity = $this->resolver->resolveByPath($destination, $path);

                if ($entity === null) {
                    // syncFiles may have renamed the file on disk; retry
                    // under the name EE's cleaning rules would produce.
                    $cleaned = $this->cleanedPath($path, $locationId);
                    if ($cleaned !== null && $cleaned !== Path::normalize($path)) {
                        $entity = $this->resolver->resolveByPath($destination, $cleaned);
                        if ($entity !== null) {
                            $plan->addIssue(Issue::warning(
                                Issue::FILE_RENAMED_ON_SYNC,
                                "File '{$path}' (dir {$locationId}) was renamed to '{$cleaned}' during registration.",
                                ['upload_location_id' => $locationId, 'path' => $path, 'cleaned' => $cleaned]
                            ));
                        }
                    }
                }

                if ($entity === null) {
                    $detail = $syncErrors[basename($path)] ?? ($syncErrors[$path] ?? '');
                    $plan->addIssue(Issue::error(
                        Issue::REGISTER_FAILED,
                        "Could not register '{$path}' (dir {$locationId})" . ($detail !== '' ? ": {$detail}" : '.'),
                        ['upload_location_id' => $locationId, 'path' => $path, 'detail' => $detail]
                    ));
                    continue;
                }

                $resolved[$path] = (int) $entity->file_id;
                $plan->registeredCount++;
            }
        }

        return $resolved;
    }

    private function cleanedPath(string $path, int $locationId): ?string
    {
        if (!isset(ee()->filemanager)) {
            ee()->load->library('filemanager');
        }

        try {
            $cleaned = ee()->filemanager->clean_subdir_and_filename($path, $locationId, [
                'convert_spaces' => false,
                'ignore_dupes' => true,
            ]);
        } catch (\Throwable $e) {
            return null;
        }

        return Path::normalize((string) $cleaned);
    }

    /**
     * Copy Assets per-file metadata onto native File records, filling only
     * columns that are empty — existing native metadata is never clobbered.
     *
     * @param array<int, int> $nativeIdByAssetId asset file_id => native file_id
     * @param array<int, array> $metadataByAssetId from AssetsResolver::fetchMetadata()
     */
    public function copyMetadata(array $nativeIdByAssetId, array $metadataByAssetId, FieldPlan $plan): void
    {
        // First asset wins when several map to the same native file.
        $metadataByNativeId = [];
        foreach ($nativeIdByAssetId as $assetId => $nativeId) {
            if (!isset($metadataByNativeId[$nativeId]) && isset($metadataByAssetId[$assetId])) {
                $metadataByNativeId[$nativeId] = $metadataByAssetId[$assetId];
            }
        }

        if (empty($metadataByNativeId)) {
            return;
        }

        foreach (array_chunk(array_keys($metadataByNativeId), 100) as $chunk) {
            $files = ee('Model')->get('File', $chunk)->all();

            foreach ($files as $file) {
                $metadata = $metadataByNativeId[(int) $file->file_id] ?? null;
                if ($metadata === null) {
                    continue;
                }

                $dirty = false;
                foreach (['title', 'description', 'credit', 'location'] as $column) {
                    if ($metadata[$column] === '') {
                        continue;
                    }

                    $current = trim((string) $file->getProperty($column));

                    // A native title defaulting to the file name is not
                    // meaningful content; Assets titles may replace it.
                    $isDefaultTitle = $column === 'title' && $current === (string) $file->file_name;

                    if ($current === '' || $isDefaultTitle) {
                        $file->setProperty($column, $metadata[$column]);
                        $dirty = true;
                    }
                }

                if ($dirty) {
                    try {
                        $file->save();
                        $plan->metadataCopiedCount++;
                    } catch (\Throwable $e) {
                        $plan->addIssue(Issue::warning(
                            Issue::METADATA_COPY_FAILED,
                            "Could not copy metadata onto native file {$file->file_id}: {$e->getMessage()}.",
                            ['file_id' => (int) $file->file_id]
                        ));
                    }
                }
            }

            unset($files);
        }
    }
}
