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
 * A question package was imported.
 *
 * Created as questions_imported::create(['context' => module context, 'other' => ['created' => int, 'updated' => int,
 * 'mode' => 'append'|'replace']]).
 *
 * @property-read array $other {
 *      Extra information about the event.
 *
 *      - int created: questions created.
 *      - int updated: questions revised (replace mode).
 *      - string mode: append or replace.
 * }
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class questions_imported extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventquestionsimported', 'mod_missingphrase');
    }

    /**
     * Non-localised description of the event.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' imported questions (" . ($this->other['mode'] ?? '') . "; created " .
            ($this->other['created'] ?? 0) . ", updated " . ($this->other['updated'] ?? 0) . ") into the Missing " .
            "Phrase activity with course module id '$this->contextinstanceid'.";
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
        foreach (['created', 'updated', 'mode'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
        if (!in_array($this->other['mode'], ['append', 'replace'], true)) {
            throw new \coding_exception('The \'mode\' value must be append or replace.');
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
     * Nothing in 'other' to map: counts and the mode are kept as they are.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
