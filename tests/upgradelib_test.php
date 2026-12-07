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

namespace block_panopto;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/panopto/db/upgradelib.php');

/**
 * Tests for the block_panopto upgrade helpers.
 *
 * @package    block_panopto
 * @copyright  Panopto 2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::block_panopto_upgrade_unique_foldermap_moodleid
 */
final class upgradelib_test extends \advanced_testcase {
    /**
     * Allow schema changes outside rollback-based test isolation.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->preventResetByRollback();
    }

    /**
     * Put the moodleid index back as install.xml defines it, whatever a test left behind.
     */
    protected function tearDown(): void {
        global $DB;

        // A unique index cannot be added while duplicate rows remain.
        $DB->delete_records('block_panopto_foldermap');
        $this->set_moodleid_index(true);

        parent::tearDown();
    }

    /**
     * Replace the moodleid index with a unique or non-unique one.
     *
     * Test sites are installed from install.xml, so the index starts unique. Upgraded sites
     * still have the old non-unique one, which is what allowed duplicate links.
     *
     * @param bool $unique
     */
    private function set_moodleid_index(bool $unique): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('block_panopto_foldermap');

        $index = new \xmldb_index('mdl_blocpanofold_moo_ix', XMLDB_INDEX_NOTUNIQUE, ['moodleid']);
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        $type = $unique ? XMLDB_INDEX_UNIQUE : XMLDB_INDEX_NOTUNIQUE;
        $dbman->add_index($table, new \xmldb_index('mdl_blocpanofold_moo_ix', $type, ['moodleid']));
    }

    /**
     * Whether the index on block_panopto_foldermap.moodleid is unique.
     *
     * @return bool
     */
    private function is_moodleid_index_unique(): bool {
        global $DB;

        foreach ($DB->get_indexes('block_panopto_foldermap') as $index) {
            if ($index['columns'] === ['moodleid']) {
                return (bool) $index['unique'];
            }
        }

        $this->fail('No index found on block_panopto_foldermap.moodleid');
    }

    /**
     * Add a link between a course and a Panopto folder.
     *
     * @param int $courseid
     * @param string $folderid
     */
    private function add_link(int $courseid, string $folderid): void {
        global $DB;

        $DB->insert_record('block_panopto_foldermap', [
            'moodleid' => $courseid,
            'panopto_id' => $folderid,
            'panopto_server' => 'demo.panopto.test',
            'panopto_app_key' => '11111111-1111-1111-1111-111111111111',
        ]);
    }

    /**
     * Folder ids linked to a course in the given table, oldest first.
     *
     * @param string $table
     * @param int $courseid
     * @return string[]
     */
    private function get_folder_ids(string $table, int $courseid): array {
        global $DB;

        return $DB->get_fieldset_sql("SELECT panopto_id FROM {{$table}} WHERE moodleid = ? ORDER BY id", [$courseid]);
    }

    /**
     * Duplicate links keep the oldest row and move the others to the old foldermap.
     */
    public function test_duplicate_links_are_resolved(): void {
        $this->resetAfterTest();
        $this->set_moodleid_index(false);

        $this->add_link(10, 'folder-10-a');
        $this->add_link(20, 'folder-20-a');
        $this->add_link(10, 'folder-10-b');
        $this->add_link(30, 'folder-30-a');
        $this->add_link(30, 'folder-30-b');
        $this->add_link(30, 'folder-30-c');

        $duplicates = block_panopto_upgrade_unique_foldermap_moodleid();

        $this->assertSame([10, 30], $duplicates);

        $this->assertSame(['folder-10-a'], $this->get_folder_ids('block_panopto_foldermap', 10));
        $this->assertSame(['folder-20-a'], $this->get_folder_ids('block_panopto_foldermap', 20));
        $this->assertSame(['folder-30-a'], $this->get_folder_ids('block_panopto_foldermap', 30));

        $this->assertSame(['folder-10-b'], $this->get_folder_ids('block_panopto_old_foldermap', 10));
        $this->assertSame([], $this->get_folder_ids('block_panopto_old_foldermap', 20));
        $this->assertSame(['folder-30-b', 'folder-30-c'], $this->get_folder_ids('block_panopto_old_foldermap', 30));

        $this->assertTrue($this->is_moodleid_index_unique());
    }

    /**
     * Without duplicates nothing is moved, and running on an index that is already unique is safe.
     */
    public function test_no_duplicates_leaves_links_unchanged(): void {
        global $DB;

        $this->resetAfterTest();

        $this->add_link(10, 'folder-10-a');
        $this->add_link(20, 'folder-20-a');

        $duplicates = block_panopto_upgrade_unique_foldermap_moodleid();

        $this->assertSame([], $duplicates);
        $this->assertSame(['folder-10-a'], $this->get_folder_ids('block_panopto_foldermap', 10));
        $this->assertSame(['folder-20-a'], $this->get_folder_ids('block_panopto_foldermap', 20));
        $this->assertSame(0, $DB->count_records('block_panopto_old_foldermap'));
        $this->assertTrue($this->is_moodleid_index_unique());
    }
}
