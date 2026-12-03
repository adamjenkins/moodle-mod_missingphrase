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
 * A learner committed the response to one question of a session.
 *
 * Created as response_submitted::create(['objectid' => response id, 'context' => module context, 'relateduserid' =>
 * session owner, 'other' => ['missingphraseid' => int, 'attemptid' => int, 'qrevid' => int, 'fullycorrect' => 0|1]]).
 *
 * @property-read array $other {
 *      Extra information about the event.
 *
 *      - int missingphraseid: the activity instance id.
 *      - int attemptid: the session id.
 *      - int qrevid: the question revision answered.
 *      - int fullycorrect: 1 when every gap was correct.
 * }
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class response_submitted extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
        $this->data['objecttable'] = 'missingphrase_response';
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventresponsesubmitted', 'mod_missingphrase');
    }

    /**
     * Non-localised description of the event.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' submitted the response with id '$this->objectid' to the question " .
            "revision with id '" . ($this->other['qrevid'] ?? 0) . "' in the session with id '" .
            ($this->other['attemptid'] ?? 0) . "' of the user with id '$this->relateduserid' in the Missing Phrase " .
            "activity with course module id '$this->contextinstanceid'.";
    }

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
        foreach (['missingphraseid', 'attemptid', 'qrevid', 'fullycorrect'] as $key) {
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
        return ['db' => 'missingphrase_response', 'restore' => 'missingphrase_response'];
    }

    /**
     * Mapping of the ids in 'other' for restore (fullycorrect is not an id and is kept as it is).
     *
     * @return array
     */
    public static function get_other_mapping() {
        return [
            'missingphraseid' => ['db' => 'missingphrase', 'restore' => 'missingphrase'],
            'attemptid' => ['db' => 'missingphrase_attempt', 'restore' => 'missingphrase_attempt'],
            'qrevid' => ['db' => 'missingphrase_qrev', 'restore' => 'missingphrase_qrev'],
        ];
    }
}
