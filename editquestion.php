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
 * Add or edit one question.
 *
 * Saving a question whose current revision learners have used creates a new revision (questions::save()); the form
 * warns about it first.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use mod_missingphrase\form\question_form;
use mod_missingphrase\local\questions;

$id = required_param('id', PARAM_INT);
$questionid = optional_param('questionid', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'missingphrase');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/missingphrase:managequestions', $context);
$instance = $DB->get_record('missingphrase', ['id' => $cm->instance], '*', MUST_EXIST);

$listurl = new moodle_url('/mod/missingphrase/questions.php', ['id' => $cm->id]);
$url = new moodle_url('/mod/missingphrase/editquestion.php', ['id' => $cm->id]);
if ($questionid) {
    $url->param('questionid', $questionid);
}

// A question named in the URL must belong to this activity and not be archived.
$question = null;
if ($questionid) {
    $question = questions::get_question($questionid, IGNORE_MISSING);
    if (!$question || (int) $question->missingphraseid !== (int) $instance->id) {
        throw new moodle_exception('errorquestionnotinactivity', 'mod_missingphrase');
    }
    if ((int) $question->status === questions::STATUS_ARCHIVED) {
        throw new moodle_exception('errorquestionarchived', 'mod_missingphrase');
    }
}

$PAGE->set_url($url);
$PAGE->set_context($context);
$heading = $question ? get_string('editquestion', 'mod_missingphrase', s($question->qid))
    : get_string('addquestion', 'mod_missingphrase');
$PAGE->set_title(format_string($instance->name) . ': ' . $heading);
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
navigation_node::override_active_url($listurl);

$custom = question_form::initial_custom($question);
$custom['cmid'] = (int) $cm->id;
$custom['instance'] = $instance;
$custom['questionid'] = $question ? (int) $question->id : 0;
$custom['hasdata'] = $question && questions::has_learner_data((int) $question->id);
$custom['current'] = null;
if ($question && $question->currentrevid) {
    $qrev = questions::get_revision((int) $question->currentrevid);
    $custom['current'] = [
        'modelsentence' => questions::model_sentence($qrev),
        'problems' => questions::problem_messages(questions::get_problems($context, $question)),
        'previewurl' => new moodle_url('/mod/missingphrase/preview.php', ['id' => $cm->id, 'questionid' => $question->id]),
    ];
}

$mform = new question_form($url, $custom);
if ($mform->is_cancelled()) {
    redirect($listurl);
}
if ($data = $mform->get_data()) {
    $built = question_form::build_spec($data, (int) $data->tileslots, (int) $data->altslots);
    $spec = $built['spec'];
    $error = null;
    try {
        $savedid = questions::save($context, $instance, $spec, $question ? (int) $question->id : null);
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
    if ($error === null) {
        $saved = questions::get_question($savedid);
        $qrev = questions::get_revision((int) $saved->currentrevid);
        $message = s(get_string('questionsaved', 'mod_missingphrase', (object) [
            'qid' => $saved->qid,
            'model' => questions::model_sentence($qrev),
        ]));
        $type = \core\output\notification::NOTIFY_SUCCESS;
        if ($spec->status === questions::STATUS_PUBLISHED && (int) $saved->status !== questions::STATUS_PUBLISHED) {
            $message .= ' ' . s(get_string('questionsaveddraft', 'mod_missingphrase'));
            $type = \core\output\notification::NOTIFY_WARNING;
        }
        $repeated = questions::duplicate_labels($spec);
        if ($repeated) {
            // Like the importer: tiles that look the same are only interchangeable with identical recordings.
            $message .= ' ' . s(get_string('duplicatelabelswarning', 'mod_missingphrase', implode(', ', $repeated)));
            $type = \core\output\notification::NOTIFY_WARNING;
        }
        $next = $listurl;
        if (optional_param('savecontinue', '', PARAM_RAW) !== '') {
            $next = new moodle_url('/mod/missingphrase/editquestion.php', ['id' => $cm->id, 'questionid' => $savedid]);
        }
        redirect($next, $message, null, $type);
    }
    \core\notification::error(s($error));
}
if (!$mform->is_submitted()) {
    $mform->set_data(question_form::prepare_data($context, $instance, $question));
}

$PAGE->requires->js_call_amd('mod_missingphrase/question_editor', 'init', []);
echo $OUTPUT->header();
echo $OUTPUT->heading($heading);
$mform->display();
echo $OUTPUT->footer();
