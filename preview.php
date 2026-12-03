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
 * Teacher preview of one question in the learner player. Nothing is stored (no session, response, draft or play count).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_missingphrase\local\questions;

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/missingphrase/lib.php');

$id = required_param('id', PARAM_INT);
$questionid = required_param('questionid', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'missingphrase');
$instance = $DB->get_record('missingphrase', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/missingphrase:managequestions', $context);

$question = questions::get_question($questionid, IGNORE_MISSING);
if (
    !$question || (int) $question->missingphraseid !== (int) $instance->id
    || (int) $question->status === questions::STATUS_ARCHIVED || empty($question->currentrevid)
) {
    throw new moodle_exception('errorquestionnotinactivity', 'mod_missingphrase');
}
$qrev = questions::get_revision((int) $question->currentrevid);

$url = new moodle_url('/mod/missingphrase/preview.php', ['id' => $cm->id, 'questionid' => $question->id]);
$questionsurl = new moodle_url('/mod/missingphrase/questions.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($instance->name) . ': ' . get_string('previewtitle', 'mod_missingphrase'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_activity_record($instance);
$PAGE->activityheader->set_description('');
$PAGE->navbar->add(get_string('questions', 'mod_missingphrase'), $questionsurl);
$PAGE->navbar->add(get_string('previewtitle', 'mod_missingphrase'));

/** @var \mod_missingphrase\output\renderer $renderer */
$renderer = $PAGE->get_renderer('mod_missingphrase');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('previewof', 'mod_missingphrase', s(questions::display_name($qrev))), 3);
echo $OUTPUT->notification(get_string('previewnote', 'mod_missingphrase'), \core\output\notification::NOTIFY_INFO, false);
foreach (questions::problem_messages(questions::get_problems($context, $question)) as $message) {
    echo $OUTPUT->notification(s($message), \core\output\notification::NOTIFY_WARNING, false);
}
echo $renderer->render_preview($instance, $cm, (int) $question->id);
echo html_writer::div(
    html_writer::link($questionsurl, get_string('backtoquestions', 'mod_missingphrase'), ['class' => 'btn btn-secondary']),
    'missingphrase-previewback'
);
echo $OUTPUT->footer();
