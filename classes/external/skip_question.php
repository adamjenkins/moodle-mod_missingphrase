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
use mod_missingphrase\local\session;

/**
 * Skip the current question (only when the activity allows it). A skipped question stays unanswered.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class skip_question extends player_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Session id'),
            'slot' => new external_value(PARAM_INT, 'Slot, 0-based (the current one)'),
        ]);
    }

    /**
     * Skip.
     *
     * @param int $attemptid session id
     * @param int $slot slot
     * @return array finished, nextslot, summary, state, nextslotdata
     */
    public static function execute(int $attemptid, int $slot): array {
        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid, 'slot' => $slot]);
        $session = self::load_own_session($params['attemptid']);
        $result = $session->skip((int) $params['slot']);
        $session = session::get($session->get_id());
        return [
            'finished' => (bool) $result['finished'],
            'nextslot' => $result['nextslot'] === null ? null : (int) $result['nextslot'],
            'summary' => self::clean_summary($result['summary']),
            'state' => $session->get_state(),
            'nextslotdata' => self::current_slot_payload($session),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'finished' => new external_value(PARAM_BOOL, 'Whether the session is now finished'),
            'nextslot' => new external_value(
                PARAM_INT,
                'Next slot to answer, null when finished',
                VALUE_REQUIRED,
                null,
                NULL_ALLOWED
            ),
            'summary' => self::summary_structure(NULL_ALLOWED),
            'state' => self::state_structure(),
            'nextslotdata' => self::slot_structure(NULL_ALLOWED),
        ]);
    }
}
