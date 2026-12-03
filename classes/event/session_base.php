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

namespace mod_missingphrase\event;

/**
 * Shared parts of the session events (session_started, session_finished).
 *
 * Created as session_started::create(['objectid' => attempt id, 'context' => module context, 'relateduserid' => session
 * owner, 'other' => ['missingphraseid' => int, 'sessiontype' => int]]).
 *
 * @property-read array $other {
 *      Extra information about the event.
 *
 *      - int missingphraseid: the activity instance id.
 *      - int sessiontype: 0 full attempt, 1 targeted revision session.
 * }
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class session_base extends \core\event\base {
    /**
     * URL of the activity.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/missingphrase/view.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Check the event data.
     *
     * @return void
     * @throws \coding_exception when required data is missing
     */
    protected function validate_data() {
        parent::validate_data();
        if ($this->contextlevel != CONTEXT_MODULE) {
            throw new \coding_exception('Context level must be CONTEXT_MODULE.');
        }
        if (!isset($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        foreach (['missingphraseid', 'sessiontype'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
    }

    /**
     * Mapping of the object id for restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'missingphrase_attempt', 'restore' => 'missingphrase_attempt'];
    }

    /**
     * Mapping of the ids in 'other' for restore (sessiontype is not an id and is kept as it is).
     *
     * @return array
     */
    public static function get_other_mapping() {
        return [
            'missingphraseid' => ['db' => 'missingphrase', 'restore' => 'missingphrase'],
        ];
    }

    /**
     * Name of the session type for descriptions.
     *
     * @return string
     */
    protected function get_type_description(): string {
        return (int) ($this->other['sessiontype'] ?? 0) === 1 ? 'targeted revision session' : 'full attempt';
    }
}
