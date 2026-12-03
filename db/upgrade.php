<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Upgrade steps of mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion the version installed
 * @return bool
 */
function xmldb_missingphrase_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026120301) {
        // Attempt numbers become unique per user, activity and session type: renumber any duplicates (two starts at
        // the same moment before the start lock existed) in start order, then swap the plain index for a unique one.
        $table = new xmldb_table('missingphrase_attempt');
        $groups = $DB->get_records_sql(
            'SELECT ' . $DB->sql_concat_join("'_'", ['missingphraseid', 'userid', 'sessiontype']) . ' AS k,
                    missingphraseid, userid, sessiontype
               FROM {missingphrase_attempt}
           GROUP BY missingphraseid, userid, sessiontype
             HAVING COUNT(id) > COUNT(DISTINCT attemptnum)'
        );
        foreach ($groups as $group) {
            $attempts = $DB->get_records(
                'missingphrase_attempt',
                ['missingphraseid' => $group->missingphraseid, 'userid' => $group->userid, 'sessiontype' => $group->sessiontype],
                'timestart ASC, id ASC',
                'id'
            );
            $num = 1;
            foreach ($attempts as $attempt) {
                $DB->set_field('missingphrase_attempt', 'attemptnum', $num++, ['id' => $attempt->id]);
            }
        }
        $old = new xmldb_index('instance_user_type', XMLDB_INDEX_NOTUNIQUE, ['missingphraseid', 'userid', 'sessiontype']);
        if ($dbman->index_exists($table, $old)) {
            $dbman->drop_index($table, $old);
        }
        $new = new xmldb_index(
            'instance_user_type_num',
            XMLDB_INDEX_UNIQUE,
            ['missingphraseid', 'userid', 'sessiontype', 'attemptnum']
        );
        if (!$dbman->index_exists($table, $new)) {
            $dbman->add_index($table, $new);
        }
        upgrade_mod_savepoint(true, 2026120301, 'missingphrase');
    }

    return true;
}
