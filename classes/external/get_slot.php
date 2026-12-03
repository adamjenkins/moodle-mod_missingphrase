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

namespace mod_missingphrase\external;

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use moodle_exception;

/**
 * Data of one slot of your own session: the current question (with its saved draft), or an earlier question
 * read-only with its feedback. A slot after the current position is refused while the session is in progress.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_slot extends player_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Session id'),
            'slot' => new external_value(PARAM_INT, 'Slot, 0-based'),
        ]);
    }

    /**
     * Get the slot.
     *
     * @param int $attemptid session id
     * @param int $slot slot
     * @return array state and slotdata
     * @throws moodle_exception errorbadslot, errorslotnotavailable
     */
    public static function execute(int $attemptid, int $slot): array {
        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid, 'slot' => $slot]);
        $session = self::load_own_session($params['attemptid']);
        $slot = (int) $params['slot'];
        if ($slot < 0 || $slot >= $session->count_slots()) {
            throw new moodle_exception('errorbadslot', 'mod_missingphrase');
        }
        if (!$session->is_finished() && $slot > $session->get_position()) {
            throw new moodle_exception('errorslotnotavailable', 'mod_missingphrase');
        }
        return [
            'state' => $session->get_state(),
            'slotdata' => self::clean_slot($session->get_slot_data($slot)),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'state' => self::state_structure(),
            'slotdata' => self::slot_structure(),
        ]);
    }
}
