<?php

namespace Mithra62\AssetsToFiles\Service;

/**
 * Keeps entry revisions from being written during a migration batch.
 *
 * ChannelEntry::onAfterSave() calls saveVersion() on every save, and on a
 * versioned channel that means, per entry: serialise the whole entry, load
 * every existing version row (version_data blobs included) to compare
 * against, count them twice, delete the oldest when at max_revisions, then
 * insert a fresh blob. It is the most expensive single thing in the write
 * phase.
 *
 * It is also lossy. max_revisions is typically small, so a migration save
 * evicts a real revision — and an entry that appears in several migrated
 * fields is saved once per field, so its whole history can be replaced by
 * migration noise. The revision is written from onAfterSave(), meaning it
 * records the post-change state, so it is no use as a rollback path either.
 * Nothing is gained by letting it run.
 *
 * saveVersion() returns early when the entry's own versioning_enabled is
 * falsy, so suppression only has to set that property before the save.
 *
 * Unlike ExtensionSuspender, versioning_enabled is a real column on
 * exp_channel_titles, so this DOES persist: restore() must run, which is why
 * the caller wraps each batch in try/finally. A hard kill (SIGKILL, power
 * loss) mid-batch can leave up to one batch worth of entries with versioning
 * off; re-running the migration will not fix that, since those entries are
 * already migrated and get skipped. Repair is one statement:
 *
 *   UPDATE exp_channel_titles SET versioning_enabled = 'y' WHERE entry_id IN (...)
 */
class EntryVersioningSuppressor
{
    /**
     * The entry ids that currently have versioning switched on — i.e. the
     * ones restore() has to put back.
     *
     * Read raw from the table rather than through the model, because
     * ChannelEntry::get__versioning_enabled() falls back to the channel
     * default when the column is unset and so would not tell us what was
     * actually stored.
     *
     * @param int[] $entryIds
     * @return int[]
     */
    public function findEnabled(array $entryIds): array
    {
        if (empty($entryIds)) {
            return [];
        }

        $titles = ee()->db->dbprefix('channel_titles');
        $ids = implode(',', array_map('intval', $entryIds));

        $rows = ee()->db->query(
            "SELECT entry_id FROM {$titles} WHERE entry_id IN ({$ids}) AND versioning_enabled = 'y'"
        )->result_array();

        $enabled = [];
        foreach ($rows as $row) {
            $enabled[] = (int) $row['entry_id'];
        }

        return $enabled;
    }

    /**
     * Switch versioning off on the in-memory model so saveVersion() no-ops.
     *
     * 'n' rather than false: versioning_enabled validates as enum[y,n], and
     * the YesNo typed column stores either of them as 'n' anyway.
     *
     * @param \ExpressionEngine\Model\Channel\ChannelEntry $entry
     */
    public function suppress($entry): void
    {
        $entry->setProperty('versioning_enabled', 'n');
    }

    /**
     * Put versioning back on the given entries in a single statement.
     *
     * @param int[] $entryIds Ids previously returned by findEnabled()
     */
    public function restore(array $entryIds): void
    {
        if (empty($entryIds)) {
            return;
        }

        $titles = ee()->db->dbprefix('channel_titles');
        $ids = implode(',', array_map('intval', $entryIds));

        ee()->db->query("UPDATE {$titles} SET versioning_enabled = 'y' WHERE entry_id IN ({$ids})");
    }
}
