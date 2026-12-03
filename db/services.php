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

/**
 * External functions of mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_missingphrase_start_session' => [
        'classname' => \mod_missingphrase\external\start_session::class,
        'description' => 'Start a full attempt or a difficult-sentence practice session, or resume the one in progress.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:attempt',
    ],
    'mod_missingphrase_get_slot' => [
        'classname' => \mod_missingphrase\external\get_slot::class,
        'description' => 'Get a question of your own session: the current one with its draft, or an earlier one read-only.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:attempt',
    ],
    'mod_missingphrase_save_draft' => [
        'classname' => \mod_missingphrase\external\save_draft::class,
        'description' => 'Save the unsubmitted answer of the current question for resume (never scored).',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:attempt',
    ],
    'mod_missingphrase_submit_answer' => [
        'classname' => \mod_missingphrase\external\submit_answer::class,
        'description' => 'Submit the answer of the current question; the server marks it once.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:attempt',
    ],
    'mod_missingphrase_skip_question' => [
        'classname' => \mod_missingphrase\external\skip_question::class,
        'description' => 'Skip the current question when the activity allows it.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:attempt',
    ],
    'mod_missingphrase_get_summary' => [
        'classname' => \mod_missingphrase\external\get_summary::class,
        'description' => 'Get the summary of your own session, optionally finishing it first.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:attempt',
    ],
    'mod_missingphrase_record_play' => [
        'classname' => \mod_missingphrase\external\record_play::class,
        'description' => 'Count a playback of a recording in your own session (telemetry only).',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:attempt',
    ],
    'mod_missingphrase_preview_question' => [
        'classname' => \mod_missingphrase\external\preview_question::class,
        'description' => 'Teacher preview of one question as a learner sees it. Stores nothing.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:managequestions',
    ],
    'mod_missingphrase_preview_submit' => [
        'classname' => \mod_missingphrase\external\preview_submit::class,
        'description' => 'Teacher preview: mark an answer to one question and return its feedback. Stores nothing.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/missingphrase:view, mod/missingphrase:managequestions',
    ],
];
