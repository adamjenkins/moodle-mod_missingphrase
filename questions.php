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
 * Question management: list, publish, unpublish, duplicate, move and delete questions.
 *
 * Every change is a POST with the session key. Delete shows a confirmation page first, with an extra warning when the
 * question has learner data (it is then archived and kept for reports, not removed).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use core\output\notification;
use mod_missingphrase\local\questions;
use mod_missingphrase\output\questions_page;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$questionid = optional_param('questionid', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'missingphrase');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/missingphrase:managequestions', $context);
$instance = $DB->get_record('missingphrase', ['id' => $cm->instance], '*', MUST_EXIST);

$listurl = new moodle_url('/mod/missingphrase/questions.php', ['id' => $cm->id]);
$PAGE->set_url($listurl);
$PAGE->set_context($context);
$PAGE->set_title(format_string($instance->name) . ': ' . get_string('questions', 'mod_missingphrase'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
navigation_node::override_active_url($listurl);

if ($action !== '') {
    if (!in_array($action, ['publish', 'unpublish', 'duplicate', 'up', 'down', 'delete'], true)) {
        throw new moodle_exception('invalidparameter', 'debug');
    }
    // The question must belong to this activity and not be archived.
    $question = questions::get_question($questionid, IGNORE_MISSING);
    if (!$question || (int) $question->missingphraseid !== (int) $instance->id) {
        throw new moodle_exception('errorquestionnotinactivity', 'mod_missingphrase');
    }
    if ((int) $question->status === questions::STATUS_ARCHIVED) {
        throw new moodle_exception('errorquestionarchived', 'mod_missingphrase');
    }
    $qid = s($question->qid);

    if ($action === 'delete' && !optional_param('confirm', 0, PARAM_BOOL)) {
        // Confirmation page: no change yet.
        $PAGE->set_url(new moodle_url($listurl, ['action' => 'delete', 'questionid' => $question->id]));
        $qrev = $question->currentrevid ? questions::get_revision((int) $question->currentrevid, IGNORE_MISSING) : null;
        $message = html_writer::tag('p', s(get_string('deletequestionconfirm', 'mod_missingphrase', (object) [
            'qid' => $question->qid,
            'name' => $qrev ? questions::display_name($qrev) : '',
        ])));
        if (questions::has_learner_data((int) $question->id)) {
            $warning = s(get_string('deletequestionlearnerdata', 'mod_missingphrase'));
            $message .= html_writer::tag('p', $warning, ['class' => 'alert alert-warning']);
        }
        $confirm = new moodle_url($listurl, [
            'action' => 'delete',
            'questionid' => $question->id,
            'confirm' => 1,
            'sesskey' => sesskey(),
        ]);
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('deletequestion', 'mod_missingphrase', $qid));
        $button = new \core\output\single_button($confirm, get_string('delete'), 'post', \core\output\single_button::BUTTON_DANGER);
        echo $OUTPUT->confirm($message, $button, $listurl);
        echo $OUTPUT->footer();
        exit;
    }

    require_sesskey();
    $message = '';
    $type = notification::NOTIFY_SUCCESS;
    switch ($action) {
        case 'publish':
            if (questions::set_published($context, (int) $question->id, true)) {
                $message = get_string('questionpublished', 'mod_missingphrase', $qid);
            } else {
                $problems = questions::problem_messages(questions::get_problems($context, $question));
                $message = get_string('questionnotpublished', 'mod_missingphrase', $qid) . ' '
                    . s(implode(' ', $problems));
                $type = notification::NOTIFY_ERROR;
            }
            break;
        case 'unpublish':
            questions::set_published($context, (int) $question->id, false);
            $message = get_string('questionunpublished', 'mod_missingphrase', $qid);
            break;
        case 'duplicate':
            $newid = questions::duplicate($context, $instance, (int) $question->id);
            $message = get_string('questionduplicated', 'mod_missingphrase', (object) [
                'qid' => $qid,
                'newqid' => s(questions::get_question($newid)->qid),
            ]);
            break;
        case 'up':
        case 'down':
            questions::move((int) $question->id, $action === 'up' ? -1 : 1);
            break;
        case 'delete':
            $archived = questions::has_learner_data((int) $question->id);
            questions::delete($context, (int) $question->id);
            $message = get_string($archived ? 'questionarchived' : 'questiondeleted', 'mod_missingphrase', $qid);
            break;
    }
    $redirect = new moodle_url($listurl);
    if ($action === 'up' || $action === 'down') {
        $redirect->set_anchor('missingphrase-question-' . $question->id);
    }
    redirect($redirect, $message === '' ? null : $message, null, $type);
}

$page = new questions_page($instance, (int) $cm->id, $context);
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('questions', 'mod_missingphrase'));
echo $OUTPUT->render_from_template('mod_missingphrase/questions', $page->export_for_template($OUTPUT));
echo $OUTPUT->footer();
