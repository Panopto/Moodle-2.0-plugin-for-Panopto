<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Helper functions used by the block_panopto upgrade steps.
 *
 * @package block_panopto
 * @copyright  Panopto 2026
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/ddllib.php');

/**
 * Make block_panopto_foldermap.moodleid unique, resolving any courses linked to more than one folder.
 *
 * For each such course the row with the lowest id is kept. The other rows are moved to
 * block_panopto_old_foldermap, where the plugin keeps every link it discards, so an admin can
 * still restore one of them.
 *
 * @return int[] ids of the courses that had more than one link
 */
function block_panopto_upgrade_unique_foldermap_moodleid(): array {
    global $DB;

    $dbman = $DB->get_manager();

    $duplicates = array_map('intval', $DB->get_fieldset_sql(
        'SELECT moodleid FROM {block_panopto_foldermap} GROUP BY moodleid HAVING COUNT(*) > 1 ORDER BY moodleid'
    ));

    if (!empty($duplicates)) {
        // Row changes only: DDL is not allowed inside a transaction, so the index change is below.
        $transaction = $DB->start_delegated_transaction();

        foreach ($duplicates as $courseid) {
            $rows = $DB->get_records('block_panopto_foldermap', ['moodleid' => $courseid], 'id ASC');
            array_shift($rows);

            foreach ($rows as $row) {
                $oldrow = clone $row;
                unset($oldrow->id);
                $DB->insert_record('block_panopto_old_foldermap', $oldrow);
                $DB->delete_records('block_panopto_foldermap', ['id' => $row->id]);
            }
        }

        $transaction->allow_commit();
    }

    $table = new xmldb_table('block_panopto_foldermap');

    // Indexes are found by their columns, so this matches the existing index whatever its uniqueness.
    $index = new xmldb_index('mdl_blocpanofold_moo_ix', XMLDB_INDEX_NOTUNIQUE, ['moodleid']);
    if ($dbman->index_exists($table, $index)) {
        $dbman->drop_index($table, $index);
    }

    $index = new xmldb_index('mdl_blocpanofold_moo_ix', XMLDB_INDEX_UNIQUE, ['moodleid']);
    $dbman->add_index($table, $index);

    return $duplicates;
}
