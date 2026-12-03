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
 * A question was deleted (removed, or archived when learner data refers to it).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_deleted extends question_base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'missingphrase_question';
    }

    /**
     * Keys that must be present in 'other'.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return ['qid'];
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventquestiondeleted', 'mod_missingphrase');
    }

    /**
     * Non-localised description of the event.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' deleted the question with id '$this->objectid' in the Missing Phrase " .
            "activity with course module id '$this->contextinstanceid'.";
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
