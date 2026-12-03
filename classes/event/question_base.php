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
 * Shared parts of the question events (question_created, question_updated, question_deleted).
 *
 * Created as question_created::create(['objectid' => question id, 'context' => module context, 'other' => ['qid' =>
 * string, 'qrevid' => int]]); question_deleted has no qrevid.
 *
 * @property-read array $other {
 *      Extra information about the event.
 *
 *      - string qid: the teacher-facing question id.
 *      - int qrevid: the revision saved (created and updated only).
 * }
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class question_base extends \core\event\base {
    /**
     * Keys that must be present in 'other'.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return ['qid', 'qrevid'];
    }

    /**
     * URL of the question list.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/missingphrase/questions.php', ['id' => $this->contextinstanceid]);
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
        foreach (static::required_other() as $key) {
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
        return ['db' => 'missingphrase_question', 'restore' => 'missingphrase_question'];
    }

    /**
     * Mapping of the ids in 'other' for restore (qid is a teacher-facing string and is kept as it is).
     *
     * @return array
     */
    public static function get_other_mapping() {
        return [
            'qrevid' => ['db' => 'missingphrase_qrev', 'restore' => 'missingphrase_qrev'],
        ];
    }
}
