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
 * A teacher deleted learner sessions from the reports.
 *
 * Created as sessions_deleted::create(['context' => module context, 'relateduserid' => user (optional, when the
 * sessions were one learner's), 'other' => ['count' => int]]).
 *
 * @property-read array $other {
 *      Extra information about the event.
 *
 *      - int count: number of sessions deleted.
 * }
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sessions_deleted extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventsessionsdeleted', 'mod_missingphrase');
    }

    /**
     * Non-localised description of the event.
     *
     * @return string
     */
    public function get_description() {
        $whose = isset($this->relateduserid) ? " of the user with id '$this->relateduserid'" : '';
        return "The user with id '$this->userid' deleted " . (int) ($this->other['count'] ?? 0) . " session(s)$whose " .
            "in the Missing Phrase activity with course module id '$this->contextinstanceid'.";
    }

    /**
     * URL of the reports.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/missingphrase/report.php', ['id' => $this->contextinstanceid]);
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
        if (!isset($this->other['count'])) {
            throw new \coding_exception('The \'count\' value must be set in other.');
        }
    }

    /**
     * No object id.
     *
     * @return bool
     */
    public static function get_objectid_mapping() {
        return false;
    }

    /**
     * Nothing in 'other' to map.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
