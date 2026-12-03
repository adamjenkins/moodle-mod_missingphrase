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
 * The summary of your own session. With finish = true an unfinished session is finished first (unanswered questions
 * are then omissions); without it the session is left as it is.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_summary extends player_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Session id'),
            'finish' => new external_value(PARAM_BOOL, 'Finish the session first', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Get (and optionally finish) the summary.
     *
     * @param int $attemptid session id
     * @param bool $finish finish the session first
     * @return array state and summary
     */
    public static function execute(int $attemptid, bool $finish = false): array {
        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid, 'finish' => $finish]);
        $session = self::load_own_session($params['attemptid']);
        $summary = $params['finish'] ? $session->finish() : $session->get_summary();
        return [
            'state' => $session->get_state(),
            'summary' => self::clean_summary($summary),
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
            'summary' => self::summary_structure(),
        ]);
    }
}
