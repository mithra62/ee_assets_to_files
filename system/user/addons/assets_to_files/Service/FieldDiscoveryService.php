<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\FieldPlan;
use Mithra62\AssetsToFiles\Service\Plan\Issue;

/**
 * Finds the Assets fields eligible for migration and profiles their data.
 *
 * Discovery is read-only raw SQL: the Assets add-on has no models, and we
 * deliberately include already-converted ('file') fields so a --field that
 * names one reports "already migrated" instead of "not found".
 */
class FieldDiscoveryService
{
    /**
     * Scope limiting exp_assets_selections to standalone channel-field rows.
     *
     * Grid/Matrix rows carry col_id/row_id, Pro Variables rows carry
     * var_id/element_id, EE Pro drafts carry is_draft. content_type is
     * deliberately NOT filtered: real installs store NULL there for
     * channel rows, so matching on it would silently select nothing.
     */
    const STANDALONE_SCOPE = "COALESCE(s.col_id, 0) = 0
        AND COALESCE(s.row_id, 0) = 0
        AND COALESCE(s.var_id, 0) = 0
        AND COALESCE(s.element_id, '') = ''
        AND COALESCE(s.is_draft, 0) = 0";

    /**
     * @param array|null $fieldFilter Raw --field tokens (numeric ids or field short names)
     * @return array{plans: FieldPlan[], errors: Issue[]}
     */
    public function discover(?array $fieldFilter): array
    {
        $rows = $this->fetchCandidateFields();

        $byId = [];
        $byName = [];
        foreach ($rows as $row) {
            $byId[(int) $row['field_id']] = $row;
            $byName[$row['field_name']] = $row;
        }

        $errors = [];
        $selected = [];

        if ($fieldFilter === null) {
            // Every candidate is considered, not just 'assets' ones: a field an
            // earlier run flipped but did not finish writing is now 'file' and
            // would otherwise be invisible to a no-filter run. buildPlan()
            // decides which of those are resumable; the rest are dropped below
            // so the site's pre-existing File fields stay out of the report.
            foreach ($rows as $row) {
                $selected[(int) $row['field_id']] = $row;
            }
        } else {
            foreach ($fieldFilter as $token) {
                $row = null;
                if (ctype_digit($token)) {
                    $row = $byId[(int) $token] ?? null;
                } elseif (isset($byName[$token])) {
                    $row = $byName[$token];
                }

                if ($row === null) {
                    $errors[] = Issue::error(
                        Issue::FIELD_UNKNOWN,
                        "Field '{$token}' does not exist or is not an Assets/File field.",
                        ['token' => $token]
                    );
                    continue;
                }

                $selected[(int) $row['field_id']] = $row;
            }
        }

        $plans = [];
        foreach ($selected as $row) {
            $plan = $this->buildPlan($row);

            // Only when the caller named no fields: a File field with nothing
            // left to migrate is simply not in scope, so don't report it.
            // An explicit --field=X still says "already migrated".
            if ($fieldFilter === null && $plan->status === FieldPlan::STATUS_SKIPPED_ALREADY_FILE) {
                continue;
            }

            $plans[] = $plan;
        }

        return ['plans' => $plans, 'errors' => $errors];
    }

    private function fetchCandidateFields(): array
    {
        $fields = ee()->db->dbprefix('channel_fields');

        $query = ee()->db->query(
            "SELECT field_id, site_id, field_name, field_label, field_type, field_settings, legacy_field_data
             FROM {$fields}
             WHERE field_type IN ('assets', 'file')
             ORDER BY field_id"
        );

        return $query->result_array();
    }

    private function buildPlan(array $row): FieldPlan
    {
        $plan = new FieldPlan(
            (int) $row['field_id'],
            (int) $row['site_id'],
            $row['field_name'],
            $row['field_label'],
            $row['field_type'],
            $row['legacy_field_data'] === 'y'
        );

        if ($plan->fieldType === 'file') {
            // A 'file' field is normally just done. But an earlier run may have
            // flipped the definition and then stopped before finishing its
            // writes — a crash, or a --max-entries budget. Those entries still
            // hold Assets values and nothing else will ever pick them up, so
            // treat the field as resumable rather than reporting it complete.
            $unmigrated = $this->countUnmigratedEntries($plan);

            if ($unmigrated === 0) {
                $plan->status = FieldPlan::STATUS_SKIPPED_ALREADY_FILE;
                $plan->addIssue(Issue::info(
                    Issue::FIELD_ALREADY_FILE,
                    "Field {$plan->fieldId} ({$plan->fieldName}) is already a native File field.",
                    ['field_id' => $plan->fieldId]
                ));

                return $plan;
            }

            $plan->resuming = true;
            $plan->addIssue(Issue::warning(
                Issue::FIELD_RESUMED,
                "Field {$plan->fieldId} ({$plan->fieldName}) is already a native File field but {$unmigrated} "
                    . 'entries still hold unmigrated Assets values; resuming those entries. '
                    . 'The field definition and its settings are left untouched.',
                ['field_id' => $plan->fieldId, 'entries' => $unmigrated]
            ));

            // Settings were replaced by the flip, so there is nothing left to
            // translate — and nothing should be written back.
            $this->profileSelections($plan);

            return $plan;
        }

        $plan->assetsSettings = $this->decodeSettings($plan, (string) $row['field_settings']);
        $this->profileSelections($plan);

        return $plan;
    }

    /**
     * Entries with a standalone Assets selection whose stored column value is
     * not yet a native {file:ID:url} reference.
     *
     * Counted directly rather than inferred from the field type, so a field
     * that genuinely finished still reports as finished.
     */
    private function countUnmigratedEntries(FieldPlan $plan): int
    {
        $selections = ee()->db->dbprefix('assets_selections');
        $column = 'field_id_' . $plan->fieldId;
        $table = $plan->legacyFieldData
            ? ee()->db->dbprefix('channel_data')
            : ee()->db->dbprefix('channel_data_field_' . $plan->fieldId);

        if (!ee()->db->table_exists($plan->legacyFieldData ? 'channel_data' : 'channel_data_field_' . $plan->fieldId)) {
            return 0;
        }

        $scope = self::STANDALONE_SCOPE;

        $count = ee()->db->query(
            "SELECT COUNT(DISTINCT s.entry_id) AS n
             FROM {$selections} s
             INNER JOIN {$table} d ON d.entry_id = s.entry_id
             WHERE s.field_id = ? AND {$scope}
               AND (d.{$column} IS NULL OR d.{$column} = '' OR d.{$column} NOT LIKE '{file:%:url}')",
            [$plan->fieldId]
        )->row('n');

        return (int) $count;
    }

    private function decodeSettings(FieldPlan $plan, string $raw): array
    {
        if ($raw === '') {
            return [];
        }

        $decoded = base64_decode($raw, true);
        if ($decoded !== false) {
            $settings = @unserialize($decoded, ['allowed_classes' => false]);
            if (is_array($settings)) {
                return $settings;
            }
        }

        // Some installs store settings as plain serialized or JSON.
        $settings = @unserialize($raw, ['allowed_classes' => false]);
        if (is_array($settings)) {
            return $settings;
        }

        $settings = json_decode($raw, true);
        if (is_array($settings)) {
            return $settings;
        }

        $plan->addIssue(Issue::warning(
            Issue::SETTINGS_UNREADABLE,
            "Field {$plan->fieldId} ({$plan->fieldName}): could not decode field_settings; native defaults will be used.",
            ['field_id' => $plan->fieldId]
        ));

        return [];
    }

    private function profileSelections(FieldPlan $plan): void
    {
        $selections = ee()->db->dbprefix('assets_selections');
        $scope = self::STANDALONE_SCOPE;

        $totals = ee()->db->query(
            "SELECT
                SUM(CASE WHEN {$scope} THEN 1 ELSE 0 END) AS standalone_selections,
                COUNT(DISTINCT CASE WHEN {$scope} THEN s.entry_id END) AS standalone_entries,
                SUM(CASE WHEN COALESCE(s.col_id, 0) > 0 OR COALESCE(s.row_id, 0) > 0 THEN 1 ELSE 0 END) AS nested_rows,
                SUM(CASE WHEN COALESCE(s.var_id, 0) > 0 OR COALESCE(s.element_id, '') <> '' THEN 1 ELSE 0 END) AS variable_rows,
                SUM(CASE WHEN COALESCE(s.is_draft, 0) = 1 THEN 1 ELSE 0 END) AS draft_rows
             FROM {$selections} s
             WHERE s.field_id = ?",
            [$plan->fieldId]
        )->row_array();

        $plan->selectionCount = (int) ($totals['standalone_selections'] ?? 0);
        $plan->entryCount = (int) ($totals['standalone_entries'] ?? 0);

        $multi = ee()->db->query(
            "SELECT COUNT(*) AS multi_entries FROM (
                SELECT s.entry_id
                FROM {$selections} s
                WHERE s.field_id = ? AND {$scope}
                GROUP BY s.entry_id
                HAVING COUNT(DISTINCT s.file_id) > 1
             ) grouped",
            [$plan->fieldId]
        )->row_array();

        $plan->multiFileEntryCount = (int) ($multi['multi_entries'] ?? 0);

        $nestedRows = (int) ($totals['nested_rows'] ?? 0);
        if ($nestedRows > 0) {
            // Grid/Matrix content is out of scope for v1 and makes the whole
            // field ambiguous to convert in place.
            $plan->status = FieldPlan::STATUS_UNSUPPORTED;
            $plan->addIssue(Issue::error(
                Issue::GRID_SELECTIONS_PRESENT,
                "Field {$plan->fieldId} ({$plan->fieldName}) has {$nestedRows} Grid/Matrix selection rows; Grid migration is not supported.",
                ['field_id' => $plan->fieldId, 'rows' => $nestedRows]
            ));
        }

        $variableRows = (int) ($totals['variable_rows'] ?? 0);
        if ($variableRows > 0) {
            $plan->addIssue(Issue::warning(
                Issue::PRO_VARIABLE_SELECTIONS,
                "Field {$plan->fieldId} ({$plan->fieldName}) has {$variableRows} Pro Variables selection rows; those are left untouched.",
                ['field_id' => $plan->fieldId, 'rows' => $variableRows]
            ));
        }

        $draftRows = (int) ($totals['draft_rows'] ?? 0);
        if ($draftRows > 0) {
            $plan->addIssue(Issue::warning(
                Issue::DRAFT_SELECTIONS,
                "Field {$plan->fieldId} ({$plan->fieldName}) has {$draftRows} draft selection rows (EE Pro); drafts are not migrated.",
                ['field_id' => $plan->fieldId, 'rows' => $draftRows]
            ));
        }
    }
}
