<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\FieldPlan;
use Mithra62\AssetsToFiles\Service\Plan\Issue;

/**
 * Filesystem-heavy checks, run only with --audit.
 *
 * Every check is a targeted per-path operation through the destination's
 * Flysystem adapter — this class must never enumerate a directory tree.
 * Results are cached per (directory, path) for the duration of the run,
 * and adapter exceptions become issues instead of fatals.
 */
class FilesystemAuditor
{
    /** @var array<string, string> Path::key() => status */
    private $statusCache = [];

    /**
     * @param \ExpressionEngine\Model\File\UploadDestination $destination
     * @param string[] $relativePaths Normalized paths referenced from this destination
     * @return Issue[]
     */
    public function audit($destination, array $relativePaths): array
    {
        $issues = [];
        $locationId = (int) $destination->getId();

        try {
            $filesystem = $destination->getFilesystem();
        } catch (\Throwable $e) {
            return [Issue::error(
                Issue::DISK_CHECK_FAILED,
                "Upload directory {$locationId}: filesystem is not accessible ({$e->getMessage()}).",
                ['upload_location_id' => $locationId]
            )];
        }

        foreach ($relativePaths as $path) {
            $status = $this->fileStatus($filesystem, $locationId, $path);

            if ($status === 'missing') {
                $issues[] = Issue::error(
                    Issue::FILE_MISSING_ON_DISK,
                    "File '{$path}' (dir {$locationId}) does not exist on disk.",
                    ['upload_location_id' => $locationId, 'path' => $path]
                );
            } elseif ($status === 'unreadable') {
                $issues[] = Issue::error(
                    Issue::FILE_UNREADABLE,
                    "File '{$path}' (dir {$locationId}) exists but cannot be read.",
                    ['upload_location_id' => $locationId, 'path' => $path]
                );
            } elseif ($status === 'check_failed') {
                $issues[] = Issue::warning(
                    Issue::DISK_CHECK_FAILED,
                    "File '{$path}' (dir {$locationId}): filesystem check failed.",
                    ['upload_location_id' => $locationId, 'path' => $path]
                );
            }
        }

        return $issues;
    }

    private function fileStatus($filesystem, int $locationId, string $path): string
    {
        $key = Path::key($locationId, $path);

        if (!isset($this->statusCache[$key])) {
            $this->statusCache[$key] = $this->checkFile($filesystem, $path);
        }

        return $this->statusCache[$key];
    }

    private function checkFile($filesystem, string $path): string
    {
        try {
            if (!$filesystem->exists($path)) {
                return 'missing';
            }

            // Reading metadata is the cheapest "is this actually usable"
            // probe that works across adapters without opening the file.
            $size = $filesystem->getSize($path);
            if ($size === false) {
                return 'unreadable';
            }

            return 'ok';
        } catch (\Throwable $e) {
            return 'check_failed';
        }
    }
}
