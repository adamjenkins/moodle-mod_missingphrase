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
 * Start a full attempt or a difficult-sentence revision session, or resume the one in progress.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class start_session extends player_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'sessiontype' => new external_value(PARAM_INT, '0 full attempt, 1 difficult-sentence revision', VALUE_DEFAULT, 0),
            'forcenew' => new external_value(
                PARAM_BOOL,
                'Start a new session even when one of this type is in progress (that one is finished first)',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Start or resume.
     *
     * @param int $cmid course module id
     * @param int $sessiontype session::TYPE_FULL or session::TYPE_REVISION
     * @param bool $forcenew start a new session
     * @return array state, slotdata (the slot to answer now, null when finished), summary (null unless finished)
     */
    public static function execute(int $cmid, int $sessiontype = 0, bool $forcenew = false): array {
        global $USER;
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'sessiontype' => $sessiontype, 'forcenew' => $forcenew]
        );
        [$cm, $instance, $context] = self::setup_cm($params['cmid']);
        self::require_can_attempt($context);
        $type = (int) $params['sessiontype'] === session::TYPE_REVISION ? session::TYPE_REVISION : session::TYPE_FULL;

        $session = session::start($instance, $cm, (int) $USER->id, $type, (bool) $params['forcenew']);
        return [
            'state' => $session->get_state(),
            'slotdata' => self::current_slot_payload($session),
            'summary' => $session->is_finished() ? self::clean_summary($session->get_summary()) : null,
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
            'slotdata' => self::slot_structure(NULL_ALLOWED),
            'summary' => self::summary_structure(NULL_ALLOWED),
        ]);
    }
}
