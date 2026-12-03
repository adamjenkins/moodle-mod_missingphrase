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

/**
 * Submit the answer of the current question. The server validates and marks it and commits it exactly once: a
 * repeated request for a slot that already has a response returns that response's result with repeated = true.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submit_answer extends player_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Session id'),
            'slot' => new external_value(PARAM_INT, 'Slot, 0-based'),
            'answer' => new external_value(PARAM_RAW, 'JSON object: gap id => tile row id, every gap filled'),
            'requestkey' => new external_value(
                PARAM_ALPHANUMEXT,
                'Idempotency key of this submission (the same on a retry)',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Submit.
     *
     * @param int $attemptid session id
     * @param int $slot slot
     * @param string $answer JSON answer
     * @param string $requestkey client request id, stored for diagnosis only (a repeat is recognised by the slot: one
     *     response per attempt and slot, under the session lock)
     * @return array session::submit() result plus state and nextslotdata (the next question, for preloading)
     */
    public static function execute(int $attemptid, int $slot, string $answer, string $requestkey = ''): array {
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['attemptid' => $attemptid, 'slot' => $slot, 'answer' => $answer, 'requestkey' => $requestkey]
        );
        $session = self::load_own_session($params['attemptid']);
        $mapping = $session->tokens_to_rows((int) $params['slot'], self::decode_answer($params['answer']));
        $result = $session->submit((int) $params['slot'], $mapping, (string) $params['requestkey']);
        $session = \mod_missingphrase\local\session::get($session->get_id());
        return [
            'slot' => (int) $result['slot'],
            'repeated' => (bool) $result['repeated'],
            'feedback' => self::clean_feedback($result['feedback']),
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
            'slot' => new external_value(PARAM_INT, 'Slot answered'),
            'repeated' => new external_value(PARAM_BOOL, 'Whether the slot was already answered (the stored result)'),
            'feedback' => self::feedback_structure(),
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
