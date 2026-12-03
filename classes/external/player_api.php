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

use context_module;
use core_external\external_api;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_missingphrase\local\questions;
use mod_missingphrase\local\session;
use moodle_exception;
use stdClass;

/**
 * Shared checks and return structures of the player's external functions.
 *
 * Every learner function: validate_context() on the module context, mod/missingphrase:view, and
 * mod/missingphrase:attempt without mod/missingphrase:managequestions (teachers preview instead). A session is only ever read or
 * changed by its owner. The answer, the model sentence and the complete recording are only returned for a submitted
 * slot (session::submit() and session::get_slot_data() enforce that); question data before submission comes from
 * questions::learner_data(), which never carries them.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class player_api extends external_api {
    /**
     * Course module, instance and context of a cmid, after validate_context() and the view capability.
     *
     * @param int $cmid course module id
     * @return array [\cm_info $cm, stdClass $instance, context_module $context]
     */
    protected static function setup_cm(int $cmid): array {
        global $DB;
        [, $cm] = get_course_and_cm_from_cmid($cmid, 'missingphrase');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/missingphrase:view', $context);
        $instance = $DB->get_record('missingphrase', ['id' => $cm->instance], '*', MUST_EXIST);
        return [$cm, $instance, $context];
    }

    /**
     * Require the right to run sessions: mod/missingphrase:attempt, and not mod/missingphrase:managequestions (people who
     * manage the questions preview them instead, which stores no learner data, grade or completion).
     *
     * @param context_module $context module context
     * @return void
     * @throws \required_capability_exception
     */
    protected static function require_can_attempt(context_module $context): void {
        if (!\mod_missingphrase\output\start_screen::can_attempt($context)) {
            throw new \required_capability_exception($context, 'mod/missingphrase:attempt', 'nopermissions', '');
        }
    }

    /**
     * Load a session that belongs to the current user, after the context and capability checks.
     *
     * @param int $attemptid session (attempt) id
     * @return session
     * @throws moodle_exception errornotyoursession
     */
    protected static function load_own_session(int $attemptid): session {
        global $USER;
        $session = session::get($attemptid);
        $context = $session->get_context();
        self::validate_context($context);
        require_capability('mod/missingphrase:view', $context);
        self::require_can_attempt($context);
        if ($session->get_userid() !== (int) $USER->id) {
            throw new moodle_exception('errornotyoursession', 'mod_missingphrase');
        }
        return $session;
    }

    /**
     * Decode a browser answer: a JSON object of gap id => tile token (null or 0 for an empty gap).
     *
     * Only the shape is checked here; the session turns tokens into tile rows (session::tokens_to_rows()) and
     * questions::to_stable_mapping() checks the gap and tile ids against the revision.
     *
     * @param string $json JSON text
     * @return array gapid (string) => tile token (int, 0 = empty)
     * @throws moodle_exception errorbadanswer
     */
    protected static function decode_answer(string $json): array {
        $json = trim($json);
        if ($json === '' || $json === '[]' || $json === '{}') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || count($decoded) > 100) {
            throw new moodle_exception('errorbadanswer', 'mod_missingphrase');
        }
        $answer = [];
        foreach ($decoded as $gapid => $tilerowid) {
            $gapid = (string) $gapid;
            if (!questions::is_valid_id($gapid)) {
                throw new moodle_exception('errorbadanswer', 'mod_missingphrase');
            }
            if ($tilerowid === null || $tilerowid === '' || $tilerowid === 0 || $tilerowid === '0') {
                $answer[$gapid] = 0;
                continue;
            }
            if (is_int($tilerowid) && $tilerowid > 0) {
                $answer[$gapid] = $tilerowid;
            } else if (is_string($tilerowid) && preg_match('/^[1-9][0-9]{0,17}$/', $tilerowid)) {
                $answer[$gapid] = (int) $tilerowid;
            } else {
                throw new moodle_exception('errorbadanswer', 'mod_missingphrase');
            }
        }
        return $answer;
    }

    /**
     * A gapid => tile token map as a list for the return structures.
     *
     * @param array $map gapid => tile token
     * @return array list of [gapid, tileid]
     */
    protected static function map_to_list(array $map): array {
        $list = [];
        foreach ($map as $gapid => $tilerowid) {
            if ((int) $tilerowid > 0) {
                $list[] = ['gapid' => (string) $gapid, 'tileid' => (int) $tilerowid];
            }
        }
        return $list;
    }

    /**
     * Slot data for the return structure (draft as a list, feedback cleaned).
     *
     * @param array $data session::get_slot_data()
     * @return array
     */
    protected static function clean_slot(array $data): array {
        $data['draft'] = self::map_to_list($data['draft'] ?? []);
        $data['feedback'] = $data['feedback'] === null ? null : self::clean_feedback($data['feedback']);
        return $data;
    }

    /**
     * Feedback for the return structure (floats as floats).
     *
     * @param array $feedback questions::feedback_data()
     * @return array
     */
    protected static function clean_feedback(array $feedback): array {
        foreach (['fraction', 'earned', 'weight'] as $key) {
            $feedback[$key] = (float) $feedback[$key];
        }
        return $feedback;
    }

    /**
     * Summary for the return structure (floats as floats).
     *
     * @param array|null $summary session::get_summary()
     * @return array|null
     */
    protected static function clean_summary(?array $summary): ?array {
        if ($summary === null) {
            return null;
        }
        $summary['percent'] = (float) $summary['percent'];
        $summary['maxgrade'] = (float) $summary['maxgrade'];
        $summary['grade'] = $summary['grade'] === null ? null : (float) $summary['grade'];
        return $summary;
    }

    /**
     * Data of the slot the learner should see next, or null when the session is finished.
     *
     * @param session $session the session
     * @return array|null cleaned slot data
     */
    protected static function current_slot_payload(session $session): ?array {
        if ($session->is_finished()) {
            return null;
        }
        $position = $session->get_position();
        if ($position >= $session->count_slots()) {
            return null;
        }
        return self::clean_slot($session->get_slot_data($position));
    }

    /**
     * Structure of session::get_state().
     *
     * @return external_single_structure
     */
    protected static function state_structure(): external_single_structure {
        return new external_single_structure([
            'attemptid' => new external_value(PARAM_INT, 'Session id'),
            'sessiontype' => new external_value(PARAM_INT, '0 full attempt, 1 revision'),
            'attemptnum' => new external_value(PARAM_INT, 'Number of this session of its type, from 1'),
            'finished' => new external_value(PARAM_BOOL, 'Whether the session is finished'),
            'slotcount' => new external_value(PARAM_INT, 'Questions in the session'),
            'position' => new external_value(PARAM_INT, 'Slot to answer now, 0-based; slotcount when none is left'),
            'slots' => new external_multiple_structure(new external_single_structure([
                'slot' => new external_value(PARAM_INT, 'Slot, 0-based'),
                'number' => new external_value(PARAM_INT, 'Number, 1-based'),
                'status' => new external_value(PARAM_ALPHA, 'submitted, skipped, current or pending'),
                'fullycorrect' => new external_value(PARAM_BOOL, 'Submitted and fully correct'),
            ])),
        ]);
    }

    /**
     * Structure of questions::learner_data() (never the answer, the model sentence or the complete recording).
     *
     * @return external_single_structure
     */
    protected static function question_structure(): external_single_structure {
        return new external_single_structure([
            'qrevid' => new external_value(PARAM_INT, 'Revision id'),
            'questionid' => new external_value(PARAM_INT, 'Question id'),
            'title' => new external_value(PARAM_RAW, 'Title (plain text)'),
            'instructions' => new external_value(PARAM_RAW, 'Instructions (plain text)'),
            'lang' => new external_value(PARAM_RAW, 'Language of the sentence and tiles, may be empty'),
            'hint' => new external_value(PARAM_RAW, 'Hint shown before submission (plain text), empty when none'),
            'segments' => new external_multiple_structure(new external_single_structure([
                'isgap' => new external_value(PARAM_BOOL, 'Whether this is a gap'),
                'istext' => new external_value(PARAM_BOOL, 'Whether this is text'),
                'gapid' => new external_value(PARAM_RAW, 'Gap id, empty for text'),
                'number' => new external_value(PARAM_INT, 'Gap number, from 1; 0 for text'),
                'text' => new external_value(PARAM_RAW, 'Text (plain), empty for a gap'),
            ])),
            'gapcount' => new external_value(PARAM_INT, 'Number of gaps'),
            'tiles' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Tile row id'),
                'label' => new external_value(PARAM_RAW, 'Word or phrase (plain text)'),
                'audiourl' => new external_value(PARAM_RAW, 'Recording URL, empty when none'),
            ])),
            'prompturl' => new external_value(PARAM_RAW, 'Incomplete-sentence recording URL, empty when none'),
        ]);
    }

    /**
     * Structure of questions::feedback_data(), only ever returned for a submitted answer.
     *
     * @param int $allownull NULL_ALLOWED when it may be null
     * @return external_single_structure
     */
    protected static function feedback_structure(int $allownull = NULL_NOT_ALLOWED): external_single_structure {
        return new external_single_structure([
            'fullycorrect' => new external_value(PARAM_BOOL, 'Every gap right'),
            'correctgaps' => new external_value(PARAM_INT, 'Gaps right'),
            'totalgaps' => new external_value(PARAM_INT, 'Gaps'),
            'fraction' => new external_value(PARAM_FLOAT, 'Score fraction 0..1'),
            'earned' => new external_value(PARAM_FLOAT, 'Points earned'),
            'weight' => new external_value(PARAM_FLOAT, 'Question weight'),
            'classification' => new external_value(PARAM_ALPHANUMEXT, 'correct, wrongorder or distractor'),
            'gaps' => new external_multiple_structure(new external_single_structure([
                'gapid' => new external_value(PARAM_RAW, 'Gap id'),
                'number' => new external_value(PARAM_INT, 'Gap number, from 1'),
                'selectedtile' => new external_value(PARAM_INT, 'Tile row id chosen, 0 for none'),
                'selectedlabel' => new external_value(PARAM_RAW, 'Label chosen (plain text)'),
                'expectedlabel' => new external_value(PARAM_RAW, 'Label expected by the answer used (plain text)'),
                'correct' => new external_value(PARAM_BOOL, 'Whether the gap is right'),
            ])),
            'submittedsentence' => new external_value(PARAM_RAW, 'The submitted reconstruction (plain text)'),
            'modelsentence' => new external_value(PARAM_RAW, 'The model sentence (plain text)'),
            'ismodelanswer' => new external_value(PARAM_BOOL, 'Label the sentence as a model answer'),
            'fullurl' => new external_value(PARAM_RAW, 'Complete recording URL, empty when none'),
            'feedback' => new external_value(PARAM_RAW, 'Teacher feedback (plain text), may be empty'),
            'hint' => new external_value(PARAM_RAW, 'Hint (plain text), may be empty'),
        ], 'Feedback', VALUE_REQUIRED, null, $allownull);
    }

    /**
     * Structure of a list of gapid => tile row id pairs.
     *
     * @param string $desc description
     * @return external_multiple_structure
     */
    protected static function mapping_structure(string $desc): external_multiple_structure {
        return new external_multiple_structure(new external_single_structure([
            'gapid' => new external_value(PARAM_RAW, 'Gap id'),
            'tileid' => new external_value(PARAM_INT, 'Tile row id'),
        ]), $desc);
    }

    /**
     * Structure of session::get_slot_data().
     *
     * @param int $allownull NULL_ALLOWED when it may be null
     * @return external_single_structure
     */
    protected static function slot_structure(int $allownull = NULL_NOT_ALLOWED): external_single_structure {
        return new external_single_structure([
            'slot' => new external_value(PARAM_INT, 'Slot, 0-based'),
            'number' => new external_value(PARAM_INT, 'Number, 1-based'),
            'question' => self::question_structure(),
            'submitted' => new external_value(PARAM_BOOL, 'Whether the slot has a committed response'),
            'feedback' => self::feedback_structure(NULL_ALLOWED),
            'draft' => self::mapping_structure('Saved draft (open slot only)'),
            'draftrev' => new external_value(PARAM_INT, 'Draft revision to send with the next draft save'),
        ], 'Slot', VALUE_REQUIRED, null, $allownull);
    }

    /**
     * Structure of session::get_summary().
     *
     * @param int $allownull NULL_ALLOWED when it may be null
     * @return external_single_structure
     */
    protected static function summary_structure(int $allownull = NULL_NOT_ALLOWED): external_single_structure {
        return new external_single_structure([
            'attemptid' => new external_value(PARAM_INT, 'Session id'),
            'sessiontype' => new external_value(PARAM_INT, '0 full attempt, 1 revision'),
            'attemptnum' => new external_value(PARAM_INT, 'Number of this session of its type'),
            'finished' => new external_value(PARAM_BOOL, 'Whether the session is finished'),
            'total' => new external_value(PARAM_INT, 'Questions'),
            'submitted' => new external_value(PARAM_INT, 'Questions submitted'),
            'omitted' => new external_value(PARAM_INT, 'Questions not answered'),
            'fullycorrect' => new external_value(PARAM_INT, 'Sentences fully correct'),
            'correctgaps' => new external_value(PARAM_INT, 'Gaps right'),
            'totalgaps' => new external_value(PARAM_INT, 'Gaps in submitted questions'),
            'percent' => new external_value(PARAM_FLOAT, 'Sentence accuracy of submitted questions, 0-100'),
            'graded' => new external_value(PARAM_BOOL, 'Whether this session is graded'),
            'grade' => new external_value(PARAM_FLOAT, 'Grade of this session', VALUE_REQUIRED, null, NULL_ALLOWED),
            'maxgrade' => new external_value(PARAM_FLOAT, 'Maximum grade'),
            'questions' => new external_multiple_structure(new external_single_structure([
                'slot' => new external_value(PARAM_INT, 'Slot, 0-based'),
                'number' => new external_value(PARAM_INT, 'Number, 1-based'),
                'sentence' => new external_value(PARAM_RAW, 'Model sentence of a submitted question (plain text)'),
                'submitted' => new external_value(PARAM_BOOL, 'Submitted'),
                'skipped' => new external_value(PARAM_BOOL, 'Skipped'),
                'fullycorrect' => new external_value(PARAM_BOOL, 'Fully correct'),
                'correctgaps' => new external_value(PARAM_INT, 'Gaps right'),
                'totalgaps' => new external_value(PARAM_INT, 'Gaps'),
            ])),
            'canrevise' => new external_value(PARAM_BOOL, 'Whether "Practise difficult sentences" is offered'),
            'canretry' => new external_value(PARAM_BOOL, 'Whether a new full attempt may be started'),
            'attemptsleft' => new external_value(
                PARAM_INT,
                'Full attempts left, null = unlimited',
                VALUE_REQUIRED,
                null,
                NULL_ALLOWED
            ),
            'hasomissions' => new external_value(PARAM_BOOL, 'Whether some questions were not answered'),
        ], 'Summary', VALUE_REQUIRED, null, $allownull);
    }

    /**
     * The question a teacher previews: one of this activity's questions (archived ones excluded).
     *
     * @param stdClass $instance missingphrase record
     * @param int $questionid question id
     * @return stdClass question record
     * @throws moodle_exception errorquestionnotinactivity
     */
    protected static function preview_question_record(stdClass $instance, int $questionid): stdClass {
        $question = questions::get_question($questionid, IGNORE_MISSING);
        if (
            !$question || (int) $question->missingphraseid !== (int) $instance->id
            || (int) $question->status === questions::STATUS_ARCHIVED || empty($question->currentrevid)
        ) {
            throw new moodle_exception('errorquestionnotinactivity', 'mod_missingphrase');
        }
        return $question;
    }
}
