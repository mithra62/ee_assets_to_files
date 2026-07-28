<?php

namespace Mithra62\AssetsToFiles\Service;

/**
 * Resolves (upload directory, relative path) pairs to native exp_files ids.
 *
 * Resolution uses a bulk index built from a handful of chunked queries:
 * fetch candidate exp_files rows by file name, then walk directory_id
 * parent chains in memory to reconstruct each candidate's full relative
 * path. This costs a few queries per field instead of several per file,
 * and it surfaces paths claimed by MORE than one native record — an
 * ambiguity core's UploadDestination::getFileByPath() silently hides.
 *
 * getFileByPath() itself is only used to re-resolve files just created by
 * syncFiles(), wrapped defensively because it can return a stale entity
 * when an intermediate path component is missing.
 */
class NativeFileResolver
{
    /**
     * Build a path index for the wanted paths.
     *
     * @param array<int, string[]> $pathsByLocation upload_location_id => normalized relative paths
     * @return array<string, int[]> Path::key() => native file ids claiming that path
     */
    public function buildIndex(array $pathsByLocation): array
    {
        $files = ee()->db->dbprefix('files');

        $nodes = [];            // file_id => ['name', 'parent', 'location', 'is_dir']
        $candidates = [];       // file_id => true (non-directory rows matching a wanted name)
        $pendingParents = [];   // directory file_ids still to load

        foreach ($pathsByLocation as $locationId => $paths) {
            $names = [];
            foreach ($paths as $path) {
                $names[basename($path)] = true;
            }

            foreach (array_chunk(array_keys($names), 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $rows = ee()->db->query(
                    "SELECT file_id, upload_location_id, directory_id, file_name, model_type
                     FROM {$files}
                     WHERE upload_location_id = ? AND file_name IN ({$placeholders})",
                    array_merge([(int) $locationId], $chunk)
                )->result_array();

                foreach ($rows as $row) {
                    $fileId = (int) $row['file_id'];
                    $isDir = strcasecmp((string) $row['model_type'], 'Directory') === 0;

                    $nodes[$fileId] = [
                        'name' => (string) $row['file_name'],
                        'parent' => (int) $row['directory_id'],
                        'location' => (int) $row['upload_location_id'],
                        'is_dir' => $isDir,
                    ];

                    if (!$isDir) {
                        $candidates[$fileId] = true;
                    }

                    $parent = (int) $row['directory_id'];
                    if ($parent > 0 && !isset($nodes[$parent])) {
                        $pendingParents[$parent] = true;
                    }
                }
            }
        }

        // Iteratively bulk-load ancestor Directory rows until every parent
        // chain is complete.
        while (!empty($pendingParents)) {
            $wanted = array_keys($pendingParents);
            $pendingParents = [];

            foreach (array_chunk($wanted, 500) as $chunk) {
                $ids = implode(',', array_map('intval', $chunk));
                $rows = ee()->db->query(
                    "SELECT file_id, upload_location_id, directory_id, file_name, model_type
                     FROM {$files} WHERE file_id IN ({$ids})"
                )->result_array();

                foreach ($rows as $row) {
                    $fileId = (int) $row['file_id'];
                    if (isset($nodes[$fileId])) {
                        continue;
                    }

                    $nodes[$fileId] = [
                        'name' => (string) $row['file_name'],
                        'parent' => (int) $row['directory_id'],
                        'location' => (int) $row['upload_location_id'],
                        'is_dir' => true,
                    ];

                    $parent = (int) $row['directory_id'];
                    if ($parent > 0 && !isset($nodes[$parent])) {
                        $pendingParents[$parent] = true;
                    }
                }
            }
        }

        $index = [];
        $resolvedPaths = [];

        foreach (array_keys($candidates) as $fileId) {
            $path = $this->resolveNodePath($fileId, $nodes, $resolvedPaths, []);
            if ($path === '') {
                continue;
            }

            $key = Path::key($nodes[$fileId]['location'], $path);
            $index[$key][] = $fileId;
        }

        return $index;
    }

    /**
     * Walk a node's parent chain to build its full relative path.
     * Returns '' when the chain is broken or cyclic.
     *
     * @param array<int, array> $nodes
     * @param array<int, string> $resolvedPaths memoization cache
     * @param array<int, bool> $resolving cycle guard
     */
    private function resolveNodePath(int $fileId, array $nodes, array &$resolvedPaths, array $resolving): string
    {
        if (isset($resolvedPaths[$fileId])) {
            return $resolvedPaths[$fileId];
        }

        if (!isset($nodes[$fileId]) || isset($resolving[$fileId])) {
            return '';
        }

        $resolving[$fileId] = true;
        $node = $nodes[$fileId];

        if ($node['parent'] > 0) {
            $parentPath = $this->resolveNodePath($node['parent'], $nodes, $resolvedPaths, $resolving);
            if ($parentPath === '') {
                return '';
            }
            $resolvedPaths[$fileId] = Path::normalize($parentPath . '/' . $node['name']);
        } else {
            $resolvedPaths[$fileId] = Path::normalize($node['name']);
        }

        return $resolvedPaths[$fileId];
    }

    /**
     * Defensive wrapper around UploadDestination::getFileByPath() for
     * re-resolving freshly registered files. Core's implementation can
     * return the wrong entity when an intermediate component is missing,
     * so the result is verified before being trusted.
     *
     * @param \ExpressionEngine\Model\File\UploadDestination $destination
     * @return \ExpressionEngine\Model\File\FileSystemEntity|null
     */
    public function resolveByPath($destination, string $relativePath)
    {
        try {
            $entity = $destination->getFileByPath(Path::normalize($relativePath));
        } catch (\Throwable $e) {
            return null;
        }

        if (
            $entity === null
            || strcasecmp((string) $entity->model_type, 'File') !== 0
            || $entity->file_name !== basename($relativePath)
            || (int) $entity->upload_location_id !== (int) $destination->getId()
        ) {
            return null;
        }

        return $entity;
    }
}
