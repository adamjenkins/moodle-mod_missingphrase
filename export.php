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
 * Export the activity's questions as a ZIP (questions.csv, tiles.csv, accepted_answers.csv, manifest.json, audio/), the
 * format the import page reads. No learner data.
 *
 * Without a valid session key (the settings menu link) the page shows a Download button that posts one.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

use mod_missingphrase\local\exporter;
use mod_missingphrase\local\questions;

$id = required_param('id', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'missingphrase');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/missingphrase:managequestions', $context);
$instance = $DB->get_record('missingphrase', ['id' => $cm->instance], '*', MUST_EXIST);

$url = new moodle_url('/mod/missingphrase/export.php', ['id' => $cm->id]);
$listurl = new moodle_url('/mod/missingphrase/questions.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(format_string($instance->name) . ': ' . get_string('export', 'mod_missingphrase'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
navigation_node::override_active_url($url);

$count = count(questions::get_questions((int) $instance->id));
if (!$count) {
    redirect($listurl, get_string('exportnothing', 'mod_missingphrase'), null, \core\output\notification::NOTIFY_WARNING);
}

$sesskey = optional_param('sesskey', '', PARAM_ALPHANUM);
if ($sesskey !== '' && confirm_sesskey($sesskey)) {
    // Building the ZIP is work: only from this site's own button or link.
    \core\session\manager::write_close();
    send_temp_file(exporter::export_to_file($context, $instance), exporter::get_filename($instance, $context));
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('export', 'mod_missingphrase'));
echo html_writer::tag('p', s(get_string('exportintro', 'mod_missingphrase', $count)));
echo $OUTPUT->single_button(
    new moodle_url($url, ['sesskey' => sesskey()]),
    get_string('exportdownload', 'mod_missingphrase'),
    'post',
    ['type' => \core\output\single_button::BUTTON_PRIMARY]
);
echo $OUTPUT->footer();
