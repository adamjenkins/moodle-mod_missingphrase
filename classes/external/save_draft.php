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
 * Save the unsubmitted draft of the current question, for resume. Never scored. A stale request (older draft
 * revision), and any request for a submitted slot or a finished session, changes nothing and returns the stored draft.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class save_draft extends player_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Session id'),
            'slot' => new external_value(PARAM_INT, 'Slot, 0-based'),
            'answer' => new external_value(PARAM_RAW, 'JSON object: gap id => tile row id (0 or null for an empty gap)'),
            'draftrev' => new external_value(PARAM_INT, 'The draft revision the browser last saw (0 for none)'),
        ]);
    }

    /**
     * Save the draft.
     *
     * @param int $attemptid session id
     * @param int $slot slot
     * @param string $answer JSON answer
     * @param int $draftrev draft revision last seen
     * @return array saved, draftrev, answer (the stored draft)
     */
    public static function execute(int $attemptid, int $slot, string $answer, int $draftrev): array {
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['attemptid' => $attemptid, 'slot' => $slot, 'answer' => $answer, 'draftrev' => $draftrev]
        );
        $session = self::load_own_session($params['attemptid']);
        $slot = (int) $params['slot'];
        $mapping = $session->tokens_to_rows($slot, self::decode_answer($params['answer']));
        $result = $session->save_draft($slot, $mapping, (int) $params['draftrev']);
        return [
            'saved' => (bool) $result['saved'],
            'draftrev' => (int) $result['draftrev'],
            'answer' => self::map_to_list($session->rows_to_tokens($slot, $result['answer'])),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'saved' => new external_value(PARAM_BOOL, 'Whether this draft was stored'),
            'draftrev' => new external_value(PARAM_INT, 'The stored draft revision'),
            'answer' => self::mapping_structure('The stored draft'),
        ]);
    }
}
