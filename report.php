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
 * Teacher reports (brief section 6): overview, questions, one question, gaps and options, learners, one learner.
 * Every mode applies the same filters and group scope; the tables can be downloaded (exportreports) and a learner's
 * sessions deleted (resetattempts).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_missingphrase\local\report_data;
use mod_missingphrase\local\report_filter;
use mod_missingphrase\local\report_tables;
use mod_missingphrase\output\report_page;

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/missingphrase/lib.php');

$id = required_param('id', PARAM_INT);
$mode = optional_param('mode', report_page::MODE_OVERVIEW, PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);
$anonymised = optional_param('anon', 0, PARAM_BOOL);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'missingphrase');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/missingphrase:viewreports', $context);
$instance = $DB->get_record('missingphrase', ['id' => $cm->instance], '*', MUST_EXIST);

if (!in_array($mode, report_page::all_modes(), true)) {
    $mode = report_page::MODE_OVERVIEW;
}
$qrevid = $mode === report_page::MODE_QUESTION ? optional_param('qrev', 0, PARAM_INT) : 0;
$userid = $mode === report_page::MODE_LEARNER ? optional_param('userid', 0, PARAM_INT) : 0;

$filter = report_filter::from_request();
// The data object drops question filters that are not this activity's.
$groupid = groups_get_activity_group($cm, true);
$data = new report_data($instance, $cm, $context, $filter, $groupid);
$modeparams = ['id' => $cm->id, 'mode' => $mode] + ($qrevid ? ['qrev' => $qrevid] : []) + ($userid ? ['userid' => $userid] : []);
$baseurl = new moodle_url('/mod/missingphrase/report.php', $modeparams);
$url = new moodle_url($baseurl, $filter->get_params());
$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(format_string($instance->name) . ': ' . get_string('reports', 'mod_missingphrase'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->set_attrs(['description' => '', 'hidecompletion' => true]);

$tables = new report_tables($data);
$reporturl = new moodle_url('/mod/missingphrase/report.php', ['id' => $cm->id] + $filter->get_params());
$questionurl = new moodle_url($reporturl, ['mode' => report_page::MODE_QUESTION]);
$learnerurl = new moodle_url($reporturl, ['mode' => report_page::MODE_LEARNER]);

// Deleting sessions: a learner page button, a confirmation page, then the delete.
if ($action === 'delete') {
    require_capability('mod/missingphrase:resetattempts', $context);
    require_sesskey();
    $deleteuser = required_param('userid', PARAM_INT);
    $attemptid = optional_param('attemptid', 0, PARAM_INT);
    $returnurl = new moodle_url($learnerurl, ['userid' => $deleteuser]);
    // Only learners inside the viewer's group scope.
    if (!isset($data->get_learners()[$deleteuser])) {
        throw new moodle_exception('report_learnernotinscope', 'mod_missingphrase', $returnurl);
    }
    if (optional_param('confirm', 0, PARAM_BOOL)) {
        $count = report_data::delete_sessions($instance, $cm, $context, $deleteuser, $attemptid ? [$attemptid] : []);
        redirect(
            $returnurl,
            get_string('report_sessionsdeleted', 'mod_missingphrase', $count),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    $confirmparams = ['action' => 'delete', 'userid' => $deleteuser, 'confirm' => 1, 'sesskey' => sesskey()];
    if ($attemptid) {
        $confirmparams['attemptid'] = $attemptid;
    }
    $confirmurl = new moodle_url($url, $confirmparams);
    $a = s(fullname($data->get_learners()[$deleteuser]));
    $message = get_string($attemptid ? 'report_confirmdeleteone' : 'report_confirmdeleteall', 'mod_missingphrase', $a);
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        $message,
        new single_button($confirmurl, get_string('delete'), 'post', single_button::BUTTON_DANGER),
        $returnurl
    );
    echo $OUTPUT->footer();
    exit;
}

// Which table each mode downloads.
$table = null;
$detail = null;
switch ($mode) {
    case report_page::MODE_QUESTIONS:
        $table = $tables->questions($questionurl);
        break;
    case report_page::MODE_GAPS:
        $table = $tables->gaps(null, $questionurl);
        break;
    case report_page::MODE_LEARNERS:
        $table = $tables->learners($learnerurl, $anonymised && $download !== '');
        break;
    case report_page::MODE_QUESTION:
        $detail = $qrevid ? $data->question_detail($qrevid) : null;
        if (!$detail) {
            redirect(new moodle_url($reporturl, ['mode' => report_page::MODE_QUESTIONS]));
        }
        $table = $tables->gaps($qrevid);
        break;
    case report_page::MODE_LEARNER:
        $detail = $userid ? $data->learner_detail($userid) : null;
        if (!$detail) {
            redirect(new moodle_url($reporturl, ['mode' => report_page::MODE_LEARNERS]));
        }
        break;
    default:
        $overview = $data->overview();
        $table = $tables->overview($overview);
}
$sort = $table ? report_page::sort($table) : [];

if ($download !== '' && $table) {
    require_capability('mod/missingphrase:exportreports', $context);
    if (!report_page::format_enabled($download)) {
        throw new moodle_exception('invalidparameter', 'debug');
    }
    $filename = format_string($instance->name, true, ['context' => $context, 'escape' => false]) . '-' . $mode
        . ($detail ? '-' . $detail['qid'] . '-r' . $detail['revnum'] : '')
        . ($anonymised && $mode === report_page::MODE_LEARNERS ? '-anonymised' : '');
    report_page::download($table, $filename, $download);
    exit;
}

$output = $OUTPUT;
$canexport = has_capability('mod/missingphrase:exportreports', $context);
$emptytext = get_string($data->can_see_any() ? 'report_nodatayet' : 'report_notingroup', 'mod_missingphrase');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reports', 'mod_missingphrase'), 2);
groups_print_activity_menu($cm, $url);
echo $output->render_from_template('mod_missingphrase/report_nav', report_page::nav($reporturl, $mode));
$groupselect = groups_get_activity_groupmode($cm) == NOGROUPS;
echo $output->render_from_template('mod_missingphrase/report_filters', report_page::filters($data, $baseurl, $groupselect));

switch ($mode) {
    case report_page::MODE_QUESTIONS:
        echo html_writer::tag('p', s(get_string('report_questionsnote', 'mod_missingphrase')), ['class' => 'text-muted']);
        echo report_page::render_table($output, $table, $url, $sort, $emptytext);
        break;
    case report_page::MODE_GAPS:
        echo html_writer::tag('p', s(get_string('report_gapsnote', 'mod_missingphrase')), ['class' => 'text-muted']);
        echo report_page::render_table($output, $table, $url, $sort, $emptytext);
        break;
    case report_page::MODE_LEARNERS:
        echo report_page::render_table($output, $table, $url, $sort, $emptytext);
        break;
    case report_page::MODE_QUESTION:
        echo $output->render_from_template('mod_missingphrase/report_question', report_page::question($detail, $url));
        echo $OUTPUT->heading(get_string('report_gaps', 'mod_missingphrase'), 3);
        echo report_page::render_table($output, $table, $url, $sort, $emptytext, false);
        echo $OUTPUT->heading(get_string('report_confusion', 'mod_missingphrase'), 3);
        $confusion = $tables->confusion($detail);
        echo report_page::render_table($output, $confusion, $url, [], $emptytext, false);
        echo $OUTPUT->heading(get_string('report_classification', 'mod_missingphrase'), 3);
        echo html_writer::tag('p', s(get_string('report_classificationnote', 'mod_missingphrase')), ['class' => 'text-muted']);
        echo report_page::render_table($output, $tables->classes($detail), $url, [], $emptytext, false);
        echo $OUTPUT->heading(get_string('report_commonincorrect', 'mod_missingphrase'), 3);
        echo report_page::render_table($output, $tables->incorrect($detail), $url, [], $emptytext, false);
        break;
    case report_page::MODE_LEARNER:
        $candelete = has_capability('mod/missingphrase:resetattempts', $context);
        echo $output->render_from_template('mod_missingphrase/report_learner', report_page::learner($detail, $url, $candelete));
        break;
    default:
        echo $output->render_from_template('mod_missingphrase/report_overview', report_page::overview($overview));
        foreach (report_page::overview_charts($overview, $data->questions()) as $chart) {
            echo html_writer::div($OUTPUT->render($chart), 'missingphrase-report-chart mb-4');
        }
        echo report_page::render_table($output, $table, $url, $sort, $emptytext, false);
}

if ($table && $canexport && $table->count_rows()) {
    echo report_page::download_menus($output, $url, $sort, $mode === report_page::MODE_LEARNERS);
}
echo $output->render_from_template('mod_missingphrase/report_definitions', report_page::definitions());
echo $OUTPUT->footer();
