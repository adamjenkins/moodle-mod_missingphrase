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
use moodle_exception;

/**
 * Teacher preview: mark an answer to one question and return the feedback a learner would see, with the complete
 * recording. Stores nothing (no session, response, draft or play count).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class preview_submit extends player_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'questionid' => new external_value(PARAM_INT, 'Question id'),
            'qrevid' => new external_value(PARAM_INT, 'Revision previewed (from preview_question)'),
            'answer' => new external_value(PARAM_RAW, 'JSON object: gap id => tile row id, every gap filled'),
        ]);
    }

    /**
     * Mark the preview answer.
     *
     * @param int $cmid course module id
     * @param int $questionid question id
     * @param int $qrevid revision id
     * @param string $answer JSON answer
     * @return array feedback (questions::feedback_data())
     * @throws moodle_exception errorquestionnotinactivity, errorincomplete, errorbadanswer
     */
    public static function execute(int $cmid, int $questionid, int $qrevid, string $answer): array {
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'questionid' => $questionid, 'qrevid' => $qrevid, 'answer' => $answer]
        );
        [, $instance, $context] = self::setup_cm($params['cmid']);
        require_capability('mod/missingphrase:managequestions', $context);
        $question = self::preview_question_record($instance, (int) $params['questionid']);
        $qrev = questions::get_revision((int) $params['qrevid'], IGNORE_MISSING);
        if (!$qrev || (int) $qrev->questionid !== (int) $question->id) {
            throw new moodle_exception('errorquestionnotinactivity', 'mod_missingphrase');
        }
        $rows = questions::tokens_to_rows((int) $qrev->id, [], self::decode_answer($params['answer']));
        $mapping = questions::to_stable_mapping($qrev, $rows, true);
        $evaluation = questions::evaluate($qrev, $mapping, (int) $instance->scoring);
        return ['feedback' => self::clean_feedback(
            questions::feedback_data($context, $instance, $qrev, $mapping, $evaluation)
        )];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'feedback' => self::feedback_structure(),
        ]);
    }
}
