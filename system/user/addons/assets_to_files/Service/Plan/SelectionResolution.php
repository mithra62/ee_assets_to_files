<?php

namespace Mithra62\AssetsToFiles\Service\Plan;

/**
 * One Assets selection (entry <-> asset link) resolved as far as we can
 * take it: from the Assets tables to an upload directory + relative path,
 * and eventually to a native file_id.
 */
class SelectionResolution
{
    /** @var int */
    public $entryId;

    /** @var int Assets file_id (NOT a native exp_files id) */
    public $assetFileId;

    /** @var int */
    public $sortOrder;

    /** @var int Upload directory id (exp_upload_prefs.id / upload_location_id) */
    public $uploadLocationId;

    /** @var string Normalized path relative to the upload directory root, e.g. "10344/foo.jpg" */
    public $relativePath;

    /** @var string Bare file name, e.g. "foo.jpg" */
    public $fileName;

    /** @var int|null Resolved native exp_files.file_id */
    public $nativeFileId = null;

    /** @var bool Whether this selection can proceed to a value write */
    public $resolvable = true;

    /** @var string|null Issue code explaining why the selection is blocked */
    public $blockedBy = null;

    public function __construct(
        int $entryId,
        int $assetFileId,
        int $sortOrder,
        int $uploadLocationId,
        string $relativePath,
        string $fileName
    ) {
        $this->entryId = $entryId;
        $this->assetFileId = $assetFileId;
        $this->sortOrder = $sortOrder;
        $this->uploadLocationId = $uploadLocationId;
        $this->relativePath = $relativePath;
        $this->fileName = $fileName;
    }

    public function block(string $issueCode): void
    {
        $this->resolvable = false;
        if ($this->blockedBy === null) {
            $this->blockedBy = $issueCode;
        }
    }
}
