<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\Issue;

/**
 * Resolves upload directory ids to UploadDestination models.
 *
 * Always goes through the model — never raw exp_upload_prefs — because
 * sites can override paths/urls via the `upload_preferences` config array
 * and only the model applies those overrides. Lookups are cached for the
 * duration of the run.
 */
class UploadDirectoryResolver
{
    /** @var array<int, \ExpressionEngine\Model\File\UploadDestination|null> */
    private $cache = [];

    /** @var array<int, bool> Memoized exists() results */
    private $existsCache = [];

    /**
     * @return \ExpressionEngine\Model\File\UploadDestination|null
     */
    public function resolve(int $uploadLocationId)
    {
        if (!array_key_exists($uploadLocationId, $this->cache)) {
            $this->cache[$uploadLocationId] = $uploadLocationId > 0
                ? ee('Model')->get('UploadDestination', $uploadLocationId)->first()
                : null;
        }

        return $this->cache[$uploadLocationId];
    }

    /**
     * Filesystem-level usability checks for a resolved destination.
     *
     * @param bool $needsSubfolders Whether any referenced path sits in a subfolder
     * @return Issue[]
     */
    public function checkUsable($destination, bool $needsSubfolders): array
    {
        $issues = [];
        $id = (int) $destination->getId();

        if (!$this->destinationExists($destination)) {
            $issues[] = Issue::error(
                Issue::UPLOAD_DIR_PATH_MISSING,
                "Upload directory {$id} ({$destination->name}): server path is not accessible, so unregistered files there cannot be registered.",
                ['upload_location_id' => $id]
            );
        }

        if ($needsSubfolders && !$this->subfoldersUsable($destination)) {
            // syncFiles() silently skips subfolder content when subfolders
            // are disabled, so this must block rather than degrade.
            $issues[] = Issue::error(
                Issue::SUBFOLDERS_DISABLED,
                "Upload directory {$id} ({$destination->name}): unregistered files live in subfolders but 'Allow subfolders' is off. Enable it on the upload directory first.",
                ['upload_location_id' => $id]
            );
        }

        return $issues;
    }

    public function destinationExists($destination): bool
    {
        $id = (int) $destination->getId();

        if (!array_key_exists($id, $this->existsCache)) {
            try {
                $this->existsCache[$id] = (bool) $destination->exists();
            } catch (\Throwable $e) {
                $this->existsCache[$id] = false;
            }
        }

        return $this->existsCache[$id];
    }

    public function subfoldersUsable($destination): bool
    {
        return (bool) $destination->allow_subfolders && !bool_config_item('file_manager_compatibility_mode');
    }
}
