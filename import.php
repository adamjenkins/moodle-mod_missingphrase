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
 * Import questions from a ZIP or loose files: upload and check, review (with edits for file-name matches), confirm.
 *
 * Step 1 (import_form) checks and stages the upload in the teacher's own draft area and shows the review in the same
 * request. The review form posts back with step=review (update the preview after edits) or step=confirm (sesskey);
 * both rebuild the plan from the stage, which is identified by its draft item id in the current user's draft area and
 * checked against the reviewed plan's hash. Nothing is written to the activity before step=confirm.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

use mod_missingphrase\form\import_form;
use mod_missingphrase\local\exporter;
use mod_missingphrase\local\importer;
use mod_missingphrase\local\questions;
use mod_missingphrase\output\import_review;

$id = required_param('id', PARAM_INT);
$step = optional_param('step', '', PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'missingphrase');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/missingphrase:managequestions', $context);
$instance = $DB->get_record('missingphrase', ['id' => $cm->instance], '*', MUST_EXIST);

$url = new moodle_url('/mod/missingphrase/import.php', ['id' => $cm->id]);
$listurl = new moodle_url('/mod/missingphrase/questions.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(format_string($instance->name) . ': ' . get_string('import', 'mod_missingphrase'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
navigation_node::override_active_url($url);

// The CSV template: a small static ZIP built on the fly (reads nothing from the activity).
if ($action === 'template') {
    \core\session\manager::write_close();
    send_temp_file(exporter::template_to_file(), 'missing_phrase_template.zip');
}

$existing = count(questions::get_questions((int) $instance->id));

/**
 * Read the review screen's edits of file-name matched items from the request.
 *
 * @param array $plan plan from importer::build_plan()
 * @return array choices for importer::apply_choices()
 */
function missingphrase_import_read_choices(array $plan): array {
    $choices = [];
    foreach ($plan['items'] as $i => $item) {
        if (!$item['editable']) {
            continue;
        }
        $choice = [];
        $sentence = optional_param('sentence_' . $i, null, PARAM_TEXT);
        if ($sentence !== null) {
            $choice['sentence'] = $sentence;
        }
        $labels = [];
        foreach (array_keys($item['tiles']) as $t) {
            $label = optional_param('label_' . $i . '_' . $t, null, PARAM_TEXT);
            if ($label !== null) {
                $labels[$t] = $label;
            }
        }
        $choice['labels'] = $labels;
        $gaps = questions::parse_sentence(questions::clean_line($sentence ?? $item['sentence']))['gaps'];
        $map = [];
        foreach ($gaps as $gapid) {
            $value = optional_param('map_' . $i . '_' . $gapid, null, PARAM_INT);
            if ($value !== null) {
                $map[$gapid] = (int) $value;
            }
        }
        $choice['map'] = $map;
        $choices[$i] = $choice;
    }
    return $choices;
}

// Steps 2 and 3: update the review, confirm or cancel.
if ($step === 'review' || $step === 'confirm') {
    require_sesskey();
    $stageid = required_param('stage', PARAM_INT);
    if (optional_param('cancelimport', '', PARAM_RAW) !== '') {
        importer::discard_stage($stageid);
        redirect($url);
    }
    $mode = required_param('importmode', PARAM_ALPHA);
    if (!in_array($mode, [importer::MODE_APPEND, importer::MODE_REPLACE], true)) {
        throw new moodle_exception('invalidparameter', 'debug');
    }
    $publish = optional_param('publish', 0, PARAM_BOOL);
    $plan = importer::build_plan($stageid);
    if (!$plan['items'] || required_param('planhash', PARAM_ALPHANUM) !== importer::plan_hash($plan, $stageid)) {
        importer::discard_stage($stageid);
        redirect($url, get_string('importexpired', 'mod_missingphrase'), null, \core\output\notification::NOTIFY_ERROR);
    }
    $hash = importer::plan_hash($plan, $stageid);
    $plan = importer::apply_choices($plan, missingphrase_import_read_choices($plan));
    $plan = importer::check_plan($plan, $instance, $mode, $stageid);

    if ($step === 'confirm' && optional_param('confirmimport', '', PARAM_RAW) !== '' && !$plan['blocked']) {
        $result = importer::apply($context, $instance, $stageid, $plan, $mode, (bool) $publish);
        redirect(
            $listurl,
            get_string('importdone', 'mod_missingphrase', (object) $result),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    $review = new import_review((int) $cm->id, $stageid, $mode, $plan, $hash, [], (bool) $publish, $existing);
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('importreviewheading', 'mod_missingphrase'));
    echo $OUTPUT->render_from_template('mod_missingphrase/import_review', $review->export_for_template($OUTPUT));
    echo $OUTPUT->footer();
    exit;
}

// Step 1: upload and check.
$maxbytes = get_user_max_upload_file_size($context, $CFG->maxbytes, $course->maxbytes);
$mform = new import_form($url, [
    'cmid' => $cm->id,
    'maxbytes' => $maxbytes,
    'questioncount' => $existing,
    'templateurl' => new moodle_url($url, ['action' => 'template']),
]);
if ($mform->is_cancelled()) {
    redirect($listurl);
}
if ($data = $mform->get_data()) {
    $staged = importer::stage((int) $data->importfiles);
    $mode = (string) $data->importmode;
    if ($staged['stageid']) {
        $plan = importer::build_plan($staged['stageid']);
        $hash = importer::plan_hash($plan, $staged['stageid']);
        $plan = importer::apply_choices($plan, []);
        $plan = importer::check_plan($plan, $instance, $mode, $staged['stageid']);
    } else {
        // The package was refused: show why, with nothing to confirm.
        $plan = ['source' => '', 'errors' => [], 'warnings' => [], 'items' => [], 'unused' => [], 'blocked' => true];
        foreach ($staged['errors'] as $error) {
            $plan['errors'][] = $error + ['file' => null, 'line' => null];
        }
        $hash = '';
    }
    if (!$staged['stageid'] || !$plan['items']) {
        importer::discard_stage((int) $staged['stageid']);
        $staged['stageid'] = 0;
    }
    $review = new import_review(
        (int) $cm->id,
        (int) $staged['stageid'],
        $mode,
        $plan,
        $hash,
        $staged['rejected'],
        true,
        $existing
    );
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('importreviewheading', 'mod_missingphrase'));
    echo $OUTPUT->render_from_template('mod_missingphrase/import_review', $review->export_for_template($OUTPUT));
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('import', 'mod_missingphrase'));
$mform->display();
echo $OUTPUT->footer();
