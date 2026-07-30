<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\FieldPlan;
use Mithra62\AssetsToFiles\Service\Plan\Issue;
use Mithra62\AssetsToFiles\Service\Plan\RunResult;
use Mithra62\AssetsToFiles\Service\Plan\SelectionResolution;

/**
 * Orchestrates the migration of each selected Assets field.
 *
 * Per field: plan (phases 1-3, always) then execute (phases 4-6, live only).
 *
 *   1. Translate field settings.
 *   2. Resolve selections to (upload dir, relative path) and prune:
 *      dead entries, multi-file entries per policy, already-migrated values.
 *   3. Resolve native file records via the bulk path index; collision and
 *      (optional) filesystem audits.
 *   4. Register missing native records via syncFiles, copy file metadata.
 *   5. Flip the field definition to 'file' — raw SQL, BEFORE entry writes.
 *   6. Rewrite entry values as {file:ID:url} through ChannelEntry models
 *      in batches, which keeps exp_file_usage and caches correct.
 *
 * The field flip is deliberately raw SQL: saving through the ChannelField
 * model triggers the *old* fieldtype's settings_modify_column('delete'),
 * and the Assets fieldtype answers that by deleting the field's rows from
 * exp_assets_selections — the very data this migration reads.
 */
class Migrator
{
    /** @var FieldDiscoveryService */
    private $discovery;

    /** @var AssetsResolver */
    private $assets;

    /** @var UploadDirectoryResolver */
    private $directories;

    /** @var NativeFileResolver */
    private $nativeFiles;

    /** @var NativeFileRegistrar */
    private $registrar;

    /** @var FieldSettingsTranslator */
    private $translator;

    /** @var CollisionDetector */
    private $collisions;

    /** @var FilesystemAuditor */
    private $auditor;

    /** @var ExtensionSuspender */
    private $extensionSuspender;

    /** @var EntryVersioningSuppressor */
    private $versioning;

    /** @var MigratorOptions */
    private $options;

    /** @var callable|null fn(string $message, bool $newline) for live progress */
    private $progress;

    /** @var string[] Extension classes actually suspended during this run */
    private $suspendedExtensions = [];

    /** @var bool Whether revision writing was suppressed for any batch */
    private $versioningSuppressed = false;

    /** @var int|null Entry writes still allowed this run; null = unlimited */
    private $writeBudget;

    public function __construct(
        FieldDiscoveryService $discovery,
        AssetsResolver $assets,
        UploadDirectoryResolver $directories,
        NativeFileResolver $nativeFiles,
        NativeFileRegistrar $registrar,
        FieldSettingsTranslator $translator,
        CollisionDetector $collisions,
        FilesystemAuditor $auditor,
        ExtensionSuspender $extensionSuspender,
        EntryVersioningSuppressor $versioning,
        MigratorOptions $options,
        ?callable $progress = null
    ) {
        $this->discovery = $discovery;
        $this->assets = $assets;
        $this->directories = $directories;
        $this->nativeFiles = $nativeFiles;
        $this->registrar = $registrar;
        $this->translator = $translator;
        $this->collisions = $collisions;
        $this->auditor = $auditor;
        $this->extensionSuspender = $extensionSuspender;
        $this->versioning = $versioning;
        $this->options = $options;
        $this->progress = $progress;
    }

    public function run(): RunResult
    {
        $this->writeBudget = $this->options->maxEntries;
        $result = new RunResult($this->options->dryRun);

        $discovered = $this->discovery->discover($this->options->fieldFilter);
        $result->plans = $discovered['plans'];
        $result->errors = $discovered['errors'];

        foreach ($result->plans as $plan) {
            if ($plan->status !== FieldPlan::STATUS_PENDING) {
                continue;
            }

            $this->say("Planning field {$plan->fieldId} ({$plan->fieldName})...");
            $this->planField($plan);

            if ($this->options->dryRun) {
                if ($plan->status === FieldPlan::STATUS_PENDING) {
                    $plan->status = FieldPlan::STATUS_DRY_RUN;
                }
                continue;
            }

            if ($plan->status !== FieldPlan::STATUS_PENDING) {
                continue;
            }

            // Out of budget: leave this field completely untouched rather than
            // flipping a definition we cannot finish writing.
            if ($this->writeBudget !== null && $this->writeBudget <= 0) {
                $plan->deferredCount = count($plan->writeSet);
                $plan->status = FieldPlan::STATUS_PARTIAL;
                $plan->addIssue(Issue::warning(
                    Issue::ENTRIES_DEFERRED,
                    "Field {$plan->fieldId} ({$plan->fieldName}): not started; the --max-entries budget for this run "
                        . "was already spent. {$plan->deferredCount} entries remain. Run the command again to continue.",
                    ['field_id' => $plan->fieldId, 'deferred' => $plan->deferredCount]
                ));
                continue;
            }

            $this->say("Migrating field {$plan->fieldId} ({$plan->fieldName})...");
            $this->executeField($plan);
        }

        // Per-save work this run deliberately skipped, so the caller can
        // tell the operator which one-off actions make up for it.
        $result->suspendedExtensions = $this->suspendedExtensions;
        $result->versioningSuppressed = $this->versioningSuppressed;

        return $result;
    }

    // -------------------------------------------------------------------
    //  Planning (phases 1-3)
    // -------------------------------------------------------------------

    private function planField(FieldPlan $plan): void
    {
        // A resumed field was already flipped, so its stored settings are the
        // translated native ones. Re-translating from (now absent) Assets
        // settings would only produce defaults to overwrite them with.
        if (!$plan->resuming) {
            $plan->translatedSettings = $this->translator->translate($plan, $this->directories);
        }

        $plan->entries = $this->assets->resolveSelectionsForField($plan);

        $this->pruneDeadEntries($plan);
        $this->applyMultiFilePolicy($plan);

        if ($plan->status !== FieldPlan::STATUS_PENDING) {
            return;
        }

        $pathsByLocation = $this->collectPaths($plan);
        $this->pruneCurrentValues($plan);
        $this->resolveNativeRecords($plan, $pathsByLocation);
        $this->gateRegistration($plan);

        $this->collisions->detect($plan, $plan->entries);

        if ($this->options->audit) {
            $this->runAudit($plan, $pathsByLocation);
        }

        $this->buildWriteSet($plan);
    }

    private function pruneDeadEntries(FieldPlan $plan): void
    {
        $entryIds = array_keys($plan->entries);
        if (empty($entryIds)) {
            return;
        }

        $titles = ee()->db->dbprefix('channel_titles');
        $existing = [];

        foreach (array_chunk($entryIds, 500) as $chunk) {
            $ids = implode(',', array_map('intval', $chunk));
            $rows = ee()->db->query("SELECT entry_id FROM {$titles} WHERE entry_id IN ({$ids})")->result_array();
            foreach ($rows as $row) {
                $existing[(int) $row['entry_id']] = true;
            }
        }

        $dead = 0;
        foreach ($entryIds as $entryId) {
            if (!isset($existing[$entryId])) {
                unset($plan->entries[$entryId]);
                $plan->skippedEntries[$entryId] = Issue::ORPHANED_SELECTION;
                $dead++;
            }
        }

        if ($dead > 0) {
            $plan->addIssue(Issue::info(
                Issue::ORPHANED_SELECTION,
                "Field {$plan->fieldId}: {$dead} selection(s) point at deleted entries; skipped.",
                ['field_id' => $plan->fieldId, 'count' => $dead]
            ));
        }
    }

    private function applyMultiFilePolicy(FieldPlan $plan): void
    {
        $multiEntries = [];
        foreach ($plan->entries as $entryId => $resolutions) {
            if (count($resolutions) > 1) {
                $multiEntries[] = $entryId;
            }
        }

        if (empty($multiEntries)) {
            return;
        }

        if ($this->options->multiFilePolicy === MigratorOptions::MULTI_FILE_STRICT) {
            $plan->status = FieldPlan::STATUS_UNSUPPORTED;
            $plan->addIssue(Issue::error(
                Issue::MULTI_FILE_ENTRY,
                "Field {$plan->fieldId} ({$plan->fieldName}): " . count($multiEntries)
                    . ' entries hold multiple assets (entries: ' . implode(', ', $multiEntries) . ').'
                    . " Native File fields are single-file; clean these up or re-run with --multi-file=skip.",
                ['field_id' => $plan->fieldId, 'entries' => $multiEntries]
            ));

            return;
        }

        foreach ($multiEntries as $entryId) {
            unset($plan->entries[$entryId]);
            $plan->skippedEntries[$entryId] = Issue::MULTI_FILE_ENTRY_SKIPPED;
            $plan->addIssue(Issue::warning(
                Issue::MULTI_FILE_ENTRY_SKIPPED,
                "Entry {$entryId} holds multiple assets; left untouched for manual cleanup.",
                ['field_id' => $plan->fieldId, 'entry_id' => $entryId]
            ));
        }
    }

    /**
     * Resolve each entry's upload directory and gather the distinct paths
     * per location. Only orphaned directories block here — filesystem-level
     * checks wait until we know which files actually need registration.
     *
     * @return array<int, string[]> upload_location_id => normalized paths
     */
    private function collectPaths(FieldPlan $plan): array
    {
        $pathsByLocation = [];
        $orphanedDirs = [];

        foreach ($plan->entries as $entryId => $resolutions) {
            $resolution = $resolutions[0];

            if (!$resolution->resolvable) {
                $plan->skippedEntries[$entryId] = $resolution->blockedBy;
                unset($plan->entries[$entryId]);
                continue;
            }

            $destination = $this->directories->resolve($resolution->uploadLocationId);
            if ($destination === null) {
                $resolution->block(Issue::ORPHANED_UPLOAD_DIR);
                $plan->skippedEntries[$entryId] = Issue::ORPHANED_UPLOAD_DIR;
                unset($plan->entries[$entryId]);
                $orphanedDirs[$resolution->uploadLocationId][] = $entryId;
                continue;
            }

            $pathsByLocation[$resolution->uploadLocationId][$resolution->relativePath] = true;
        }

        foreach ($orphanedDirs as $dirId => $entryIds) {
            $plan->addIssue(Issue::error(
                Issue::ORPHANED_UPLOAD_DIR,
                "Upload directory {$dirId} no longer exists; " . count($entryIds) . ' entries reference assets stored there (entries: '
                    . implode(', ', array_slice($entryIds, 0, 20)) . (count($entryIds) > 20 ? ', ...' : '') . ').',
                ['upload_location_id' => $dirId, 'entries' => $entryIds]
            ));
        }

        $result = [];
        foreach ($pathsByLocation as $locationId => $paths) {
            $result[$locationId] = array_keys($paths);
        }

        return $result;
    }

    /**
     * Filesystem-level gates, applied ONLY to files that need registration.
     *
     * Entries whose native record already exists never touch the
     * filesystem: writing {file:ID:url} is a pure database operation, so an
     * unreachable server path or disabled subfolders must not block them.
     */
    private function gateRegistration(FieldPlan $plan): void
    {
        if (empty($plan->unresolvedPathsByLocation)) {
            return;
        }

        foreach ($plan->unresolvedPathsByLocation as $locationId => $paths) {
            $destination = $this->directories->resolve($locationId);
            if ($destination === null) {
                continue;
            }

            $needsSubfolders = false;
            foreach ($paths as $path) {
                if (strpos($path, '/') !== false) {
                    $needsSubfolders = true;
                    break;
                }
            }

            $issues = $this->directories->checkUsable($destination, $needsSubfolders);
            if (empty($issues)) {
                continue;
            }

            $pathMissing = false;
            $subfoldersDisabled = false;
            foreach ($issues as $issue) {
                $plan->addIssue($issue);
                if ($issue->code === Issue::UPLOAD_DIR_PATH_MISSING) {
                    $pathMissing = true;
                } elseif ($issue->code === Issue::SUBFOLDERS_DISABLED) {
                    $subfoldersDisabled = true;
                }
            }

            $blockedPaths = [];
            foreach ($paths as $path) {
                if ($pathMissing || ($subfoldersDisabled && strpos($path, '/') !== false)) {
                    $blockedPaths[$path] = $pathMissing ? Issue::UPLOAD_DIR_PATH_MISSING : Issue::SUBFOLDERS_DISABLED;
                }
            }

            if (empty($blockedPaths)) {
                continue;
            }

            foreach ($plan->entries as $entryId => $resolutions) {
                $resolution = $resolutions[0];
                if (
                    $resolution->uploadLocationId === (int) $locationId
                    && $resolution->nativeFileId === null
                    && isset($blockedPaths[$resolution->relativePath])
                ) {
                    $resolution->block($blockedPaths[$resolution->relativePath]);
                    $plan->skippedEntries[$entryId] = $blockedPaths[$resolution->relativePath];
                    unset($plan->entries[$entryId]);
                }
            }

            $plan->unresolvedPathsByLocation[$locationId] = array_values(array_diff($paths, array_keys($blockedPaths)));
            if (empty($plan->unresolvedPathsByLocation[$locationId])) {
                unset($plan->unresolvedPathsByLocation[$locationId]);
            }
        }
    }

    /**
     * Compare stored column values against the selections: skip entries
     * already holding a native reference, and surface disagreements.
     */
    private function pruneCurrentValues(FieldPlan $plan): void
    {
        $column = 'field_id_' . $plan->fieldId;
        $table = $plan->legacyFieldData
            ? ee()->db->dbprefix('channel_data')
            : ee()->db->dbprefix('channel_data_field_' . $plan->fieldId);

        $entryIds = array_keys($plan->entries);
        $mismatches = 0;

        foreach (array_chunk($entryIds, 500) as $chunk) {
            $ids = implode(',', array_map('intval', $chunk));
            $rows = ee()->db->query(
                "SELECT entry_id, {$column} AS value FROM {$table} WHERE entry_id IN ({$ids})"
            )->result_array();

            foreach ($rows as $row) {
                $entryId = (int) $row['entry_id'];
                $value = trim((string) $row['value']);

                if (preg_match('/^\{file:\d+:url\}$/', $value)) {
                    unset($plan->entries[$entryId]);
                    $plan->skippedEntries[$entryId] = Issue::ALREADY_MIGRATED;
                    continue;
                }

                if ($value !== '' && isset($plan->entries[$entryId])) {
                    $storedNames = array_filter(array_map('trim', preg_split('/[\r\n]+/', $value)));
                    $selectionNames = array_map(function (SelectionResolution $r) {
                        return $r->fileName;
                    }, $plan->entries[$entryId]);

                    if (array_diff($storedNames, $selectionNames) || array_diff($selectionNames, $storedNames)) {
                        $mismatches++;
                    }
                }
            }
        }

        $already = count(array_keys($plan->skippedEntries, Issue::ALREADY_MIGRATED, true));
        if ($already > 0) {
            $plan->addIssue(Issue::info(
                Issue::ALREADY_MIGRATED,
                "Field {$plan->fieldId}: {$already} entries already hold a native {file:N:url} value; skipped.",
                ['field_id' => $plan->fieldId, 'count' => $already]
            ));
        }

        if ($mismatches > 0) {
            $plan->addIssue(Issue::info(
                Issue::DATA_COLUMN_MISMATCH,
                "Field {$plan->fieldId}: {$mismatches} entries' stored file names disagree with the Assets selections; selections win.",
                ['field_id' => $plan->fieldId, 'count' => $mismatches]
            ));
        }

        $this->detectDataWithoutSelection($plan, $table, $column);
    }

    private function detectDataWithoutSelection(FieldPlan $plan, string $table, string $column): void
    {
        $rows = ee()->db->query(
            "SELECT entry_id FROM {$table} WHERE {$column} IS NOT NULL AND {$column} != ''"
        )->result_array();

        $withSelections = $plan->entries;
        $skipped = $plan->skippedEntries;
        $unmatched = [];

        foreach ($rows as $row) {
            $entryId = (int) $row['entry_id'];
            if (!isset($withSelections[$entryId]) && !isset($skipped[$entryId])) {
                $unmatched[] = $entryId;
            }
        }

        if (!empty($unmatched)) {
            $plan->addIssue(Issue::warning(
                Issue::DATA_WITHOUT_SELECTION,
                "Field {$plan->fieldId}: " . count($unmatched) . ' entries have a stored value but no Assets selection; left untouched (entries: '
                    . implode(', ', array_slice($unmatched, 0, 20)) . (count($unmatched) > 20 ? ', ...' : '') . ').',
                ['field_id' => $plan->fieldId, 'entries' => $unmatched]
            ));
        }
    }

    /**
     * @param array<int, string[]> $pathsByLocation
     */
    private function resolveNativeRecords(FieldPlan $plan, array $pathsByLocation): void
    {
        if (empty($pathsByLocation)) {
            return;
        }

        $index = $this->nativeFiles->buildIndex($pathsByLocation);
        $unresolvedByLocation = [];

        foreach ($plan->entries as $entryId => $resolutions) {
            $resolution = $resolutions[0];
            if (!$resolution->resolvable) {
                continue;
            }

            $key = Path::key($resolution->uploadLocationId, $resolution->relativePath);
            $matches = $index[$key] ?? [];

            if (count($matches) === 1) {
                $resolution->nativeFileId = $matches[0];
            } elseif (count($matches) > 1) {
                $resolution->block(Issue::AMBIGUOUS_NATIVE_MATCH);
                $plan->skippedEntries[$entryId] = Issue::AMBIGUOUS_NATIVE_MATCH;
                unset($plan->entries[$entryId]);
                $plan->addIssue(Issue::error(
                    Issue::AMBIGUOUS_NATIVE_MATCH,
                    "Entry {$entryId}: native file records " . implode(', ', $matches)
                        . " all claim '{$resolution->relativePath}' (dir {$resolution->uploadLocationId}); cannot pick one.",
                    ['entry_id' => $entryId, 'file_ids' => $matches, 'path' => $resolution->relativePath]
                ));
            } else {
                $unresolvedByLocation[$resolution->uploadLocationId][$resolution->relativePath] = true;
            }
        }

        $plan->unresolvedPathsByLocation = [];
        foreach ($unresolvedByLocation as $locationId => $paths) {
            $plan->unresolvedPathsByLocation[$locationId] = array_keys($paths);
        }
    }

    /**
     * @param array<int, string[]> $pathsByLocation
     */
    private function runAudit(FieldPlan $plan, array $pathsByLocation): void
    {
        $missingPaths = [];

        foreach ($pathsByLocation as $locationId => $paths) {
            $destination = $this->directories->resolve($locationId);
            if ($destination === null) {
                continue;
            }

            foreach ($this->auditor->audit($destination, $paths) as $issue) {
                $plan->addIssue($issue);
                if ($issue->code === Issue::FILE_MISSING_ON_DISK || $issue->code === Issue::FILE_UNREADABLE) {
                    $missingPaths[Path::key($locationId, $issue->context['path'])] = $issue->code;
                }
            }
        }

        // Entries whose physical file is missing will fail registration
        // later anyway; skip them now so the audit report matches reality.
        foreach ($plan->entries as $entryId => $resolutions) {
            $resolution = $resolutions[0];
            $key = Path::key($resolution->uploadLocationId, $resolution->relativePath);
            if (isset($missingPaths[$key]) && $resolution->nativeFileId === null) {
                $resolution->block($missingPaths[$key]);
                $plan->skippedEntries[$entryId] = $missingPaths[$key];
                unset($plan->entries[$entryId]);
            }
        }

        $this->collisions->detectCleanNameCollisions($plan, $plan->unresolvedPathsByLocation ?? []);
    }

    private function buildWriteSet(FieldPlan $plan): void
    {
        foreach ($plan->entries as $entryId => $resolutions) {
            $resolution = $resolutions[0];
            if ($resolution->resolvable && $resolution->nativeFileId !== null) {
                $plan->writeSet[$entryId] = $resolution->nativeFileId;
            }
        }
    }

    // -------------------------------------------------------------------
    //  Execution (phases 4-6)
    // -------------------------------------------------------------------

    private function executeField(FieldPlan $plan): void
    {
        try {
            $this->registerMissingFiles($plan);
            $this->copyMetadata($plan);

            if (!$plan->resuming) {
                $this->flipFieldDefinition($plan);
            }

            $this->writeEntryValues($plan);
            $plan->status = $plan->deferredCount > 0
                ? FieldPlan::STATUS_PARTIAL
                : FieldPlan::STATUS_CONVERTED;
        } catch (StaleFieldDefinitionException $e) {
            // No entries were written; the definition flip stands, so a
            // re-run of just this field picks up where this left off.
            $plan->status = FieldPlan::STATUS_ERROR;
            $plan->addIssue(Issue::error(
                Issue::FIELDTYPE_STILL_ASSETS,
                "Field {$plan->fieldId} ({$plan->fieldName}): {$e->getMessage()}",
                ['field_id' => $plan->fieldId]
            ));
        } catch (\Throwable $e) {
            $plan->status = FieldPlan::STATUS_ERROR;
            $plan->addIssue(Issue::error(
                Issue::ENTRY_WRITE_FAILED,
                "Field {$plan->fieldId}: migration aborted: {$e->getMessage()}",
                ['field_id' => $plan->fieldId, 'exception' => get_class($e)]
            ));
        }
    }

    private function registerMissingFiles(FieldPlan $plan): void
    {
        $unresolved = $plan->unresolvedPathsByLocation ?? [];
        if (empty($unresolved)) {
            return;
        }

        foreach ($unresolved as $locationId => $paths) {
            $destination = $this->directories->resolve($locationId);
            if ($destination === null) {
                continue;
            }

            $this->say('Registering ' . count($paths) . " file(s) in upload directory {$locationId}...");
            $this->registrar->ensureDirectories($destination, $paths, $plan);
            $registered = $this->registrar->registerFiles($destination, $paths, $plan);

            foreach ($plan->entries as $entryId => $resolutions) {
                $resolution = $resolutions[0];
                if ($resolution->uploadLocationId !== (int) $locationId || $resolution->nativeFileId !== null) {
                    continue;
                }

                if (isset($registered[$resolution->relativePath])) {
                    $resolution->nativeFileId = $registered[$resolution->relativePath];
                    $plan->writeSet[$entryId] = $resolution->nativeFileId;
                } else {
                    $resolution->block(Issue::REGISTER_FAILED);
                    $plan->skippedEntries[$entryId] = Issue::REGISTER_FAILED;
                    unset($plan->entries[$entryId], $plan->writeSet[$entryId]);
                }
            }
        }
    }

    private function copyMetadata(FieldPlan $plan): void
    {
        $nativeIdByAssetId = [];
        foreach ($plan->entries as $resolutions) {
            $resolution = $resolutions[0];
            if ($resolution->nativeFileId !== null) {
                $nativeIdByAssetId[$resolution->assetFileId] = $resolution->nativeFileId;
            }
        }

        if (empty($nativeIdByAssetId)) {
            return;
        }

        $metadata = $this->assets->fetchMetadata(array_keys($nativeIdByAssetId));
        $this->registrar->copyMetadata($nativeIdByAssetId, $metadata, $plan);
    }

    private function flipFieldDefinition(FieldPlan $plan): void
    {
        $fields = ee()->db->dbprefix('channel_fields');
        $settings = base64_encode(serialize($plan->translatedSettings));

        ee()->db->query(
            "UPDATE {$fields} SET field_type = 'file', field_settings = ? WHERE field_id = ?",
            [$settings, $plan->fieldId]
        );

        ee()->functions->clear_caching('all');
        $this->forgetCachedFieldDefinitions();
    }

    /**
     * Drop the in-process memo of channel field definitions.
     *
     * Channel::getAllCustomFields() and getFieldGroups() memoise into
     * ee()->session->cache under the Channel class key. A raw-SQL flip is
     * invisible to that memo, and clear_caching() does not touch it — it
     * clears file and database caches only. Any ChannelEntry loaded
     * afterwards would then still resolve this column to the *Assets*
     * fieldtype, whose save() returns '' for a {file:N:url} value and whose
     * post_save() deletes the entry's exp_assets_selections rows. That is
     * silent, unrecoverable data loss, so the memo must be dropped here.
     *
     * Purging the Channel class key rather than the whole cache keeps this
     * narrow; both memos that matter live under it. writeEntryValues()
     * verifies the result before writing anything, so if a future EE version
     * adds another layer the run stops instead of destroying data.
     */
    private function forgetCachedFieldDefinitions(): void
    {
        if (!isset(ee()->session) || !isset(ee()->session->cache)) {
            return;
        }

        unset(ee()->session->cache['ExpressionEngine\Model\Channel\Channel']);
    }

    private function writeEntryValues(FieldPlan $plan): void
    {
        if (empty($plan->writeSet)) {
            return;
        }

        $column = 'field_id_' . $plan->fieldId;

        // Recounting site stats on every save is pure overhead in a batch
        // run; suppress it in memory and refresh once at the end.
        $previousIgnoreStats = ee()->config->item('ignore_entry_stats');
        ee()->config->set_item('ignore_entry_stats', 'y');

        // Each save below fires after_channel_entry_save and
        // after_channel_entry_update, so any extension hooked to those (page
        // cache breakers, search indexers) runs once per entry. Suspend the
        // ones known to be safe to skip mid-batch; restore them below
        // regardless of outcome.
        $suspended = $this->extensionSuspender->suspend();
        $suspendedNames = $this->extensionSuspender->suspendedClassNames($suspended);
        if (!empty($suspendedNames)) {
            $this->suspendedExtensions = array_values(
                array_unique(array_merge($this->suspendedExtensions, $suspendedNames))
            );
            $this->say('Suspending per-save extensions for this batch (' . implode(', ', $suspendedNames) . ')...');
        }

        $startedAt = microtime(true);
        $written = 0;
        $budgetSpent = false;

        try {
            foreach (array_chunk($plan->writeSet, $this->options->batchSize, true) as $chunk) {
                if ($this->writeBudget !== null && $this->writeBudget <= 0) {
                    $budgetSpent = true;
                    break;
                }

                // Never overshoot the budget: trim the last chunk to fit.
                if ($this->writeBudget !== null && count($chunk) > $this->writeBudget) {
                    $chunk = array_slice($chunk, 0, $this->writeBudget, true);
                }

                $entries = ee('Model')->get('ChannelEntry')
                    ->filter('entry_id', 'IN', array_keys($chunk))
                    ->all();

                // Writing a revision per save is the single most expensive
                // part of the save, and it evicts real editor revisions.
                // Turn it off for this chunk and put it back either way.
                $reVersion = $this->versioning->findEnabled(array_keys($chunk));
                if (!empty($reVersion)) {
                    $this->versioningSuppressed = true;
                }

                $this->assertColumnIsNativeFile($plan, $entries, $column);

                try {
                    foreach ($entries as $entry) {
                        $entryId = (int) $entry->getId();
                        $value = '{file:' . $chunk[$entryId] . ':url}';

                        try {
                            if (!$entry->hasCustomField($column)) {
                                $plan->skippedEntries[$entryId] = Issue::FIELD_NOT_ON_CHANNEL;
                                $plan->addIssue(Issue::warning(
                                    Issue::FIELD_NOT_ON_CHANNEL,
                                    "Entry {$entryId}: field {$plan->fieldId} is not assigned to its channel; skipped.",
                                    ['entry_id' => $entryId, 'field_id' => $plan->fieldId]
                                ));
                                continue;
                            }

                            $this->versioning->suppress($entry);
                            $entry->setProperty($column, $value);
                            $entry->save();
                            $plan->convertedCount++;
                            $written++;

                            if ($this->writeBudget !== null) {
                                $this->writeBudget--;
                            }
                        } catch (\Throwable $e) {
                            $plan->skippedEntries[$entryId] = Issue::ENTRY_WRITE_FAILED;
                            $plan->addIssue(Issue::error(
                                Issue::ENTRY_WRITE_FAILED,
                                "Entry {$entryId}: save failed: {$e->getMessage()}",
                                ['entry_id' => $entryId, 'field_id' => $plan->fieldId]
                            ));
                        }
                    }
                } finally {
                    $this->versioning->restore($reVersion);
                }

                unset($entries);
                gc_collect_cycles();
                $this->say('.', false);
            }

            $this->say('');
        } finally {
            ee()->config->set_item('ignore_entry_stats', $previousIgnoreStats === false ? 'n' : $previousIgnoreStats);
            $this->extensionSuspender->restore($suspended);
        }

        if ($budgetSpent) {
            $plan->deferredCount = max(0, count($plan->writeSet) - $written);
            $plan->addIssue(Issue::warning(
                Issue::ENTRIES_DEFERRED,
                "Field {$plan->fieldId} ({$plan->fieldName}): stopped after {$written} entries to stay within "
                    . "--max-entries. {$plan->deferredCount} entries remain. Run the command again to continue; "
                    . 'the field definition is already converted, so the next run resumes only the unwritten entries.',
                ['field_id' => $plan->fieldId, 'written' => $written, 'deferred' => $plan->deferredCount]
            ));
        }

        $this->reportWriteRate($plan, $written, microtime(true) - $startedAt);
        $this->refreshStats();
    }

    /**
     * Refuse to write unless the loaded entries really resolve this column
     * to the native File fieldtype.
     *
     * This is the safety net for flipFieldDefinition()'s cache purge. If the
     * flip is not visible to the model layer, every save would route through
     * the Assets fieldtype instead, which blanks the column and deletes the
     * entry's selection rows without raising anything — save() succeeds, so
     * nothing downstream can tell. Checking the resolved type first turns
     * that silent destruction into a stopped field.
     *
     * Cheap enough to repeat per chunk: getType() reads an already-loaded
     * field definition off an already-loaded entry.
     *
     * @param \ExpressionEngine\Service\Model\Collection $entries
     * @throws \RuntimeException when the column is not a native File field
     */
    private function assertColumnIsNativeFile(FieldPlan $plan, $entries, string $column): void
    {
        foreach ($entries as $entry) {
            if (!$entry->hasCustomField($column)) {
                continue;
            }

            $type = (string) $entry->getCustomField($column)->getType();
            if ($type === 'file') {
                return;
            }

            throw new StaleFieldDefinitionException(sprintf(
                "field %d still resolves to the '%s' fieldtype after the flip, not 'file'. "
                    . 'Writing would blank the column and delete the Assets selections, so nothing was written. '
                    . 'This means EE cached the old field definition; migrate this field in its own run.',
                $plan->fieldId,
                $type
            ));
        }
    }

    /**
     * Throughput for the field's write phase. This is the number to compare
     * when changing what runs per save, so it is always reported.
     */
    private function reportWriteRate(FieldPlan $plan, int $written, float $elapsed): void
    {
        if ($written === 0) {
            return;
        }

        $this->say(sprintf(
            'Field %d: wrote %d entries in %.1fs (%.1f entries/sec).',
            $plan->fieldId,
            $written,
            $elapsed,
            $elapsed > 0 ? $written / $elapsed : $written
        ));
    }

    private function refreshStats(): void
    {
        try {
            if (!isset(ee()->stats)) {
                ee()->load->library('stats');
            }
            ee()->stats->update_channel_stats();
        } catch (\Throwable $e) {
            // Stats refresh is cosmetic; the next entry save corrects it.
        }
    }

    private function say(string $message, bool $newline = true): void
    {
        if ($this->progress !== null) {
            call_user_func($this->progress, $message, $newline);
        }
    }
}
