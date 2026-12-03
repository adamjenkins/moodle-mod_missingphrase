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
use mod_missingphrase\local\questions;

/**
 * Teacher preview of one question: the learner's view of its current revision (tiles shuffled when the activity
 * shuffles them). Stores nothing.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class preview_question extends player_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'questionid' => new external_value(PARAM_INT, 'Question id'),
        ]);
    }

    /**
     * Get the preview.
     *
     * @param int $cmid course module id
     * @param int $questionid question id
     * @return array question (questions::learner_data())
     */
    public static function execute(int $cmid, int $questionid): array {
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'questionid' => $questionid]);
        [, $instance, $context] = self::setup_cm($params['cmid']);
        require_capability('mod/missingphrase:managequestions', $context);
        $question = self::preview_question_record($instance, (int) $params['questionid']);
        $qrev = questions::get_revision((int) $question->currentrevid);
        // Tokens follow the authored order (the teacher knows it); only the display is shuffled.
        $data = questions::learner_data($context, $instance, $qrev);
        if (!empty($instance->shuffletiles)) {
            shuffle($data['tiles']);
        }
        return ['question' => $data];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'question' => self::question_structure(),
        ]);
    }
}
