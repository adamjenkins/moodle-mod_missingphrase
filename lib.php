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
 * Library of functions for mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_missingphrase\local\instance_settings;
use mod_missingphrase\local\media;
use mod_missingphrase\local\questions;
use mod_missingphrase\local\session;

/**
 * Which Moodle features the module supports.
 *
 * Purpose: interactive content (a formative listening activity); assessment is the other purpose, since grading can be
 * turned on.
 *
 * @param string $feature FEATURE_xx constant
 * @return mixed true/false/null or a purpose constant
 */
function missingphrase_supports($feature) {
    return match ($feature) {
        FEATURE_MOD_INTRO => true,
        FEATURE_SHOW_DESCRIPTION => true,
        FEATURE_BACKUP_MOODLE2 => true,
        FEATURE_COMPLETION_TRACKS_VIEWS => true,
        FEATURE_COMPLETION_HAS_RULES => true,
        FEATURE_GRADE_HAS_GRADE => true,
        FEATURE_GRADE_OUTCOMES => false,
        FEATURE_GROUPS => true,
        FEATURE_GROUPINGS => true,
        FEATURE_MOD_PURPOSE => MOD_PURPOSE_INTERACTIVECONTENT,
        FEATURE_MOD_OTHERPURPOSE => MOD_PURPOSE_ASSESSMENT,
        default => null,
    };
}

/**
 * Bring submitted form data into the shape of the missingphrase table.
 *
 * A field may be missing (set by a web service, generator or restore): keep the stored value, else the site default.
 *
 * @param stdClass $data form data (changed in place)
 * @param stdClass|null $current the existing record when updating
 * @return void
 */
function missingphrase_normalise_instance_data(stdClass $data, ?stdClass $current = null): void {
    $defaults = instance_settings::get_defaults();
    $fields = array_merge(instance_settings::DEFAULTABLE, ['mascot', 'grade', 'completionsubmitall']);
    foreach ($fields as $field) {
        if (!isset($data->$field)) {
            $data->$field = $current->$field ?? $defaults[$field];
        }
        $data->$field = (int) $data->$field;
    }
    foreach (
        ['shufflequestions', 'shuffletiles', 'promptautoplay', 'tileaudio', 'fullautoplay', 'autoadvance', 'allowskip',
            'revisionpractice', 'showsummary', 'completionsubmitall'] as $field
    ) {
        $data->$field = $data->$field ? 1 : 0;
    }
    $data->feedbackpause = instance_settings::clamp_pause($data->feedbackpause);
    if (!array_key_exists($data->showhint, instance_settings::get_hint_choices())) {
        $data->showhint = instance_settings::HINT_NEVER;
    }
    if (!array_key_exists($data->scoring, instance_settings::get_scoring_choices())) {
        $data->scoring = instance_settings::SCORING_WHOLE;
    }
    if (!array_key_exists($data->grademethod, instance_settings::get_grademethod_choices())) {
        $data->grademethod = instance_settings::GRADE_HIGHEST;
    }
    if (!array_key_exists($data->mascot, instance_settings::get_mascot_choices())) {
        $data->mascot = instance_settings::MASCOT_NONE;
    }
    $data->maxattempts = max(0, min(instance_settings::ATTEMPTS_MAX, $data->maxattempts));
    // Scales are not supported (the form refuses them): a negative grade is stored as ungraded.
    $data->grade = max(0, $data->grade);
}

/**
 * Save the activity's mascot image from the form's draft area.
 *
 * @param stdClass $data form data with coursemodule and mascotfile (draft item id)
 * @return void
 */
function missingphrase_save_mascot(stdClass $data): void {
    if (!isset($data->mascotfile) || empty($data->coursemodule)) {
        return;
    }
    $context = context_module::instance($data->coursemodule);
    try {
        media::save_from_draft($context, media::AREA_MASCOT, 0, (int) $data->mascotfile);
    } catch (moodle_exception $e) {
        // Not an accepted image: the form's validation should have stopped it; leave no file.
        get_file_storage()->delete_area_files($context->id, media::COMPONENT, media::AREA_MASCOT, 0);
    }
}

/**
 * Add a new instance.
 *
 * @param stdClass $data form data
 * @param mod_missingphrase_mod_form|null $mform the form
 * @return int new instance id
 */
function missingphrase_add_instance(stdClass $data, $mform = null): int {
    global $DB;
    missingphrase_normalise_instance_data($data);
    $data->timecreated = time();
    $data->timemodified = $data->timecreated;
    $data->id = $DB->insert_record('missingphrase', $data);
    missingphrase_save_mascot($data);
    missingphrase_grade_item_update($data);
    if (!empty($data->completionexpected)) {
        \core_completion\api::update_completion_date_event(
            $data->coursemodule,
            'missingphrase',
            $data->id,
            $data->completionexpected
        );
    }
    return (int) $data->id;
}

/**
 * Update an instance. Turning grading off deletes the grade item; turning it on creates it and pushes grades from
 * finished full attempts.
 *
 * @param stdClass $data form data
 * @param mod_missingphrase_mod_form|null $mform the form
 * @return bool
 */
function missingphrase_update_instance(stdClass $data, $mform = null): bool {
    global $DB;
    $data->id = $data->instance;
    $current = $DB->get_record('missingphrase', ['id' => $data->id], '*', MUST_EXIST);
    missingphrase_normalise_instance_data($data, $current);
    $data->timemodified = time();
    $DB->update_record('missingphrase', $data);
    missingphrase_save_mascot($data);

    $instance = $DB->get_record('missingphrase', ['id' => $data->id], '*', MUST_EXIST);
    $instance->cmidnumber = $data->cmidnumber ?? null;
    if (instance_settings::is_graded($instance)) {
        missingphrase_grade_item_update($instance);
        missingphrase_update_grades($instance, 0, false);
    } else {
        missingphrase_grade_item_delete($instance);
    }
    \core_completion\api::update_completion_date_event(
        $data->coursemodule,
        'missingphrase',
        $data->id,
        !empty($data->completionexpected) ? $data->completionexpected : null
    );
    return true;
}

/**
 * Delete an instance with its questions, sessions, files and grade item.
 *
 * @param int $id instance id
 * @return bool
 */
function missingphrase_delete_instance($id): bool {
    global $DB;
    $instance = $DB->get_record('missingphrase', ['id' => $id]);
    if (!$instance) {
        return false;
    }
    $cm = get_coursemodule_from_instance('missingphrase', $id, 0, false, IGNORE_MISSING);
    $context = $cm ? context_module::instance($cm->id, IGNORE_MISSING) : null;

    session::delete_all((int) $id);
    questions::delete_all($context ?: null, (int) $id);
    if ($context) {
        get_file_storage()->delete_area_files($context->id, media::COMPONENT);
    }
    missingphrase_grade_item_delete($instance);
    if ($cm) {
        \core_completion\api::update_completion_date_event($cm->id, 'missingphrase', $id, null);
    }
    $DB->delete_records('missingphrase', ['id' => $id]);
    return true;
}

/**
 * Create or update the grade item. An ungraded activity has none: it is deleted instead.
 *
 * @param stdClass $instance missingphrase record (cmidnumber optional)
 * @param array|stdClass|string|null $grades grade objects, 'reset' to reset, or null
 * @return int GRADE_UPDATE_OK etc.
 */
function missingphrase_grade_item_update(stdClass $instance, $grades = null): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    if (!instance_settings::is_graded($instance)) {
        return missingphrase_grade_item_delete($instance);
    }
    $params = [
        'itemname' => $instance->name,
        'gradetype' => GRADE_TYPE_VALUE,
        'grademax' => (int) $instance->grade,
        'grademin' => 0,
    ];
    if (isset($instance->cmidnumber)) {
        $params['idnumber'] = $instance->cmidnumber;
    }
    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    }
    return grade_update('mod/missingphrase', $instance->course, 'mod', 'missingphrase', $instance->id, 0, $grades, $params);
}

/**
 * Delete the grade item.
 *
 * @param stdClass $instance missingphrase record
 * @return int GRADE_UPDATE_OK etc.
 */
function missingphrase_grade_item_delete(stdClass $instance): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    return grade_update('mod/missingphrase', $instance->course, 'mod', 'missingphrase', $instance->id, 0, null, ['deleted' => 1]);
}

/**
 * Users' grades from their finished full attempts, aggregated by the activity's method.
 *
 * @param stdClass $instance missingphrase record
 * @param int $userid one user, or 0 for all
 * @return array userid => grade object (userid, rawgrade, dategraded)
 */
function missingphrase_get_user_grades(stdClass $instance, int $userid = 0): array {
    return session::get_user_grades($instance, $userid);
}

/**
 * Push grades to the gradebook (graded activities only). Core grade_update() respects locked and overridden grades.
 *
 * @param stdClass $instance missingphrase record
 * @param int $userid one user, or 0 for all
 * @param bool $nullifnone write a null grade when the user has none
 * @return void
 */
function missingphrase_update_grades(stdClass $instance, int $userid = 0, bool $nullifnone = true): void {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    if (!instance_settings::is_graded($instance)) {
        missingphrase_grade_item_delete($instance);
        return;
    }
    $grades = missingphrase_get_user_grades($instance, $userid);
    if ($grades) {
        missingphrase_grade_item_update($instance, $grades);
    } else if ($userid && $nullifnone) {
        missingphrase_grade_item_update($instance, (object) ['userid' => $userid, 'rawgrade' => null]);
    } else {
        missingphrase_grade_item_update($instance);
    }
}

/**
 * Whether a scale is used by an instance. Scales are not supported.
 *
 * @param int $instanceid instance id
 * @param int $scaleid scale id
 * @return bool
 */
function missingphrase_scale_used($instanceid, $scaleid): bool {
    return false;
}

/**
 * Whether a scale is used by any instance. Scales are not supported.
 *
 * @param int $scaleid scale id
 * @return bool
 */
function missingphrase_scale_used_anywhere($scaleid): bool {
    return false;
}

/**
 * Serve the plugin's files.
 *
 * URL: pluginfile.php/{contextid}/mod_missingphrase/{area}/{itemid}/{revision}/{filename}; the revision segment only
 * defeats the browser cache and is ignored. Areas: prompt, full, tile, altfull, mascot (module context), sitemascot
 * (requested through the module context, read from the system context).
 *
 * The complete recordings (full, altfull) reveal the answer: they are served to learners only once they have
 * submitted a response for a revision that uses them; teachers who manage questions or view reports get them always.
 *
 * @param stdClass $course course
 * @param stdClass|null $cm course module
 * @param context $context context
 * @param string $filearea file area
 * @param array $args remaining path arguments
 * @param bool $forcedownload whether to force download
 * @param array $options additional options
 * @return bool false when the file is not found
 */
function missingphrase_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $DB, $USER;
    if ($context->contextlevel != CONTEXT_MODULE) {
        return false;
    }
    $areas = [media::AREA_PROMPT, media::AREA_FULL, media::AREA_TILE, media::AREA_ALTFULL, media::AREA_MASCOT,
        media::AREA_SITEMASCOT, media::AREA_TILEAUDIO];
    if (!in_array($filearea, $areas, true) || count($args) < 2) {
        return false;
    }
    require_course_login($course, true, $cm);
    require_capability('mod/missingphrase:view', $context);

    $itemid = (int) array_shift($args);
    $filename = array_pop($args);
    $staff = has_any_capability(['mod/missingphrase:managequestions', 'mod/missingphrase:viewreports'], $context);

    if ($filearea === media::AREA_TILEAUDIO) {
        // A tile recording of a session: /attemptid/slot/token/name, for the session's owner only.
        $tilerowid = missingphrase_session_tile_row(
            $cm,
            $itemid,
            (int) ($args[0] ?? -1),
            (int) ($args[1] ?? 0),
            (int) $USER->id
        );
        $file = $tilerowid ? media::get_file($context, media::AREA_TILE, $tilerowid) : null;
        if (!$file) {
            return false;
        }
        if (!in_array(strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)), media::AUDIO_TYPES, true)) {
            $forcedownload = true;
        }
        send_stored_file($file, DAYSECS, 0, $forcedownload, $options);
    }

    if (!$staff && !missingphrase_can_serve_answer_audio($cm, $filearea, $itemid, (int) $USER->id)) {
        return false;
    }
    if (in_array($filearea, [media::AREA_PROMPT, media::AREA_FULL], true)) {
        // The revision must belong to this activity.
        $ok = $DB->record_exists_sql(
            "SELECT 1 FROM {missingphrase_qrev} r JOIN {missingphrase_question} q ON q.id = r.questionid
              WHERE r.id = ? AND q.missingphraseid = ?",
            [$itemid, $cm->instance]
        );
        if (!$ok) {
            return false;
        }
    }

    $sourcecontext = $filearea === media::AREA_SITEMASCOT ? context_system::instance() : $context;
    $file = get_file_storage()->get_file($sourcecontext->id, media::COMPONENT, $filearea, $itemid, '/', $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    // Only media of the accepted types is shown inline; anything else is downloaded.
    $ext = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
    $types = media::area_kind($filearea) === 'image' ? media::IMAGE_TYPES : media::AUDIO_TYPES;
    if (!in_array($ext, $types, true)) {
        $forcedownload = true;
    }
    send_stored_file($file, DAYSECS, 0, $forcedownload, $options);
}

/**
 * The tile row behind a session's tile token, for the session's owner.
 *
 * @param stdClass|cm_info $cm course module
 * @param int $attemptid session
 * @param int $slot slot
 * @param int $token 1-based tile token
 * @param int $userid the user asking
 * @return int tile row id, 0 when not allowed or unknown
 */
function missingphrase_session_tile_row($cm, int $attemptid, int $slot, int $token, int $userid): int {
    global $DB;
    $attempt = $DB->get_record('missingphrase_attempt', ['id' => $attemptid, 'missingphraseid' => $cm->instance]);
    if (!$attempt || (int) $attempt->userid !== $userid || $token < 1) {
        return 0;
    }
    $layout = questions::decode($attempt->layout);
    $orders = questions::decode($attempt->tileorder);
    if (!isset($layout[$slot])) {
        return 0;
    }
    $order = questions::effective_order((int) $layout[$slot]['qrevid'], array_map('intval', (array) ($orders[$slot] ?? [])));
    return $order[$token - 1] ?? 0;
}

/**
 * Whether a learner may hear a recording from this file area. The complete-sentence recordings (full, altfull) reveal
 * the answer, so they are served only after the learner submitted a response for that revision. A prompt is served only
 * for a revision in one of the learner's own sessions, so drafts and unpublished questions stay hidden. Tile recordings
 * are never served by tile row id, because row ids run in authored order: learners hear them through the tileaudio
 * area, addressed by session token. Mascots: true.
 * Staff (managequestions or viewreports) are not checked here; the caller lets them through.
 *
 * @param stdClass|cm_info $cm course module
 * @param string $filearea file area
 * @param int $itemid file item id (revision id for prompt and full, alternative id for altfull)
 * @param int $userid learner
 * @return bool
 */
function missingphrase_can_serve_answer_audio($cm, string $filearea, int $itemid, int $userid): bool {
    global $DB;
    if ($filearea === media::AREA_TILE) {
        return false;
    }
    if ($filearea === media::AREA_PROMPT) {
        if (!$userid) {
            return false;
        }
        $layouts = $DB->get_fieldset_select(
            'missingphrase_attempt',
            'layout',
            'missingphraseid = ? AND userid = ?',
            [$cm->instance, $userid]
        );
        foreach ($layouts as $layout) {
            foreach ((array) questions::decode($layout) as $entry) {
                if ((int) ($entry['qrevid'] ?? 0) === $itemid) {
                    return true;
                }
            }
        }
        return false;
    }
    if (!in_array($filearea, [media::AREA_FULL, media::AREA_ALTFULL], true)) {
        return true;
    }
    $qrevid = $itemid;
    if ($filearea === media::AREA_ALTFULL) {
        $qrevid = (int) $DB->get_field('missingphrase_alt', 'qrevid', ['id' => $itemid]);
    }
    if (!$qrevid || !$userid) {
        return false;
    }
    return $DB->record_exists_sql(
        "SELECT 1
           FROM {missingphrase_response} r
           JOIN {missingphrase_attempt} a ON a.id = r.attemptid
          WHERE r.qrevid = ? AND a.userid = ? AND a.missingphraseid = ?",
        [$qrevid, $userid, $cm->instance]
    );
}

/**
 * File areas for the file browser.
 *
 * @param stdClass $course course
 * @param stdClass $cm course module
 * @param stdClass $context context
 * @return array area => name
 */
function missingphrase_get_file_areas($course, $cm, $context): array {
    return [
        media::AREA_PROMPT => get_string('area_prompt', 'mod_missingphrase'),
        media::AREA_FULL => get_string('area_full', 'mod_missingphrase'),
        media::AREA_TILE => get_string('area_tile', 'mod_missingphrase'),
        media::AREA_ALTFULL => get_string('area_altfull', 'mod_missingphrase'),
        media::AREA_MASCOT => get_string('area_mascot', 'mod_missingphrase'),
    ];
}

/**
 * Cached course-module info: description and the custom completion rule.
 *
 * @param stdClass $coursemodule course module record
 * @return cached_cm_info|false
 */
function missingphrase_get_coursemodule_info($coursemodule) {
    global $DB;
    $instance = $DB->get_record(
        'missingphrase',
        ['id' => $coursemodule->instance],
        'id, name, intro, introformat, completionsubmitall'
    );
    if (!$instance) {
        return false;
    }
    $info = new cached_cm_info();
    $info->name = $instance->name;
    if ($coursemodule->showdescription) {
        $info->content = format_module_intro('missingphrase', $instance, $coursemodule->id, false);
    }
    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $info->customdata['customcompletionrules']['completionsubmitall'] = (int) $instance->completionsubmitall;
    }
    return $info;
}

/**
 * Descriptions of the active custom completion rules.
 *
 * @param cm_info|stdClass $cm course module with customdata['customcompletionrules']
 * @return string[]
 */
function missingphrase_get_completion_active_rule_descriptions($cm): array {
    if (empty($cm->customdata['customcompletionrules']) || $cm->completion != COMPLETION_TRACKING_AUTOMATIC) {
        return [];
    }
    $descriptions = [];
    foreach ($cm->customdata['customcompletionrules'] as $key => $value) {
        if ($key === 'completionsubmitall' && !empty($value)) {
            $descriptions[] = get_string('completionsubmitall_desc', 'mod_missingphrase');
        }
    }
    return $descriptions;
}

/**
 * Mark the activity viewed: event and view completion.
 *
 * @param stdClass $instance missingphrase record
 * @param stdClass $course course
 * @param cm_info|stdClass $cm course module
 * @param context_module $context module context
 * @return void
 */
function missingphrase_view(stdClass $instance, stdClass $course, $cm, context_module $context): void {
    global $CFG;
    require_once($CFG->libdir . '/completionlib.php');
    $event = \mod_missingphrase\event\course_module_viewed::create([
        'objectid' => $instance->id,
        'context' => $context,
    ]);
    $event->add_record_snapshot('course', $course);
    $event->add_record_snapshot('missingphrase', $instance);
    $event->trigger();
    $completion = new completion_info($course);
    $completion->set_module_viewed($cm);
}

/**
 * URL of the mascot image the activity shows, if any.
 *
 * @param stdClass $instance missingphrase record
 * @param context_module $context module context
 * @return moodle_url|null
 */
function missingphrase_get_mascot_url(stdClass $instance, context_module $context): ?moodle_url {
    switch ((int) $instance->mascot) {
        case instance_settings::MASCOT_UPLOADED:
            return media::get_url($context, media::AREA_MASCOT, 0);
        case instance_settings::MASCOT_SITE:
            return media::get_url($context, media::AREA_SITEMASCOT, 0);
    }
    return null;
}

/**
 * Add the "Delete all sessions and responses" option to the course reset form.
 *
 * @param MoodleQuickForm $mform the reset form
 * @return void
 */
function missingphrase_reset_course_form_definition(&$mform): void {
    $mform->addElement('header', 'missingphraseheader', get_string('modulenameplural', 'mod_missingphrase'));
    $mform->addElement('advcheckbox', 'reset_missingphrase_attempts', get_string('resetattempts', 'mod_missingphrase'));
}

/**
 * Course reset form defaults.
 *
 * @param stdClass $course course
 * @return array
 */
function missingphrase_reset_course_form_defaults($course): array {
    return ['reset_missingphrase_attempts' => 1];
}

/**
 * Reset the grades of every graded instance in a course.
 *
 * @param int $courseid course id
 * @param string $type unused
 * @return void
 */
function missingphrase_reset_gradebook($courseid, $type = ''): void {
    global $DB;
    $sql = "SELECT m.*, cm.idnumber AS cmidnumber
              FROM {missingphrase} m
              JOIN {course_modules} cm ON cm.instance = m.id
              JOIN {modules} md ON md.id = cm.module AND md.name = 'missingphrase'
             WHERE m.course = ?";
    foreach ($DB->get_records_sql($sql, [$courseid]) as $instance) {
        if (instance_settings::is_graded($instance)) {
            missingphrase_grade_item_update($instance, 'reset');
        }
    }
}

/**
 * Course reset: delete sessions, responses, drafts and play counts (and their grades). Questions are kept.
 *
 * @param stdClass $data reset form data
 * @return array status rows
 */
function missingphrase_reset_userdata($data): array {
    global $DB;
    $status = [];
    if (!empty($data->reset_missingphrase_attempts)) {
        foreach ($DB->get_fieldset_select('missingphrase', 'id', 'course = ?', [$data->courseid]) as $id) {
            session::delete_all((int) $id);
            $cm = get_coursemodule_from_instance('missingphrase', $id, $data->courseid, false, IGNORE_MISSING);
            if ($cm) {
                // History only learners kept alive goes too: archived questions, old revisions, in-use marks.
                questions::prune_history(context_module::instance($cm->id), (int) $id);
            }
        }
        if (empty($data->reset_gradebook_grades)) {
            missingphrase_reset_gradebook($data->courseid);
        }
        $status[] = [
            'component' => get_string('modulenameplural', 'mod_missingphrase'),
            'item' => get_string('resetattempts', 'mod_missingphrase'),
            'error' => false,
        ];
    }
    return $status;
}

/**
 * Add the Questions, Import, Export and Reports links to the activity's settings navigation.
 *
 * @param settings_navigation $settings settings navigation
 * @param navigation_node $node the module's node
 * @return void
 */
function missingphrase_extend_settings_navigation(settings_navigation $settings, navigation_node $node): void {
    $cm = $settings->get_page()->cm;
    if (!$cm) {
        return;
    }
    $context = $cm->context;
    if (has_capability('mod/missingphrase:managequestions', $context)) {
        $node->add(
            get_string('questions', 'mod_missingphrase'),
            new moodle_url('/mod/missingphrase/questions.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'mod_missingphrase_questions'
        );
        $node->add(
            get_string('import', 'mod_missingphrase'),
            new moodle_url('/mod/missingphrase/import.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'mod_missingphrase_import'
        );
        $node->add(
            get_string('export', 'mod_missingphrase'),
            new moodle_url('/mod/missingphrase/export.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'mod_missingphrase_export'
        );
    }
    if (has_capability('mod/missingphrase:viewreports', $context)) {
        $node->add(
            get_string('reports', 'mod_missingphrase'),
            new moodle_url('/mod/missingphrase/report.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'mod_missingphrase_report'
        );
    }
}
