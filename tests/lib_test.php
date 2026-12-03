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

namespace mod_missingphrase;

use mod_missingphrase\local\media;
use mod_missingphrase\local\questions;
use mod_missingphrase\local\session;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * Tests of lib.php: supports, instance add/update/delete, grade item, course reset and file access.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::missingphrase_supports
 * @covers     ::missingphrase_add_instance
 * @covers     ::missingphrase_update_instance
 * @covers     ::missingphrase_delete_instance
 * @covers     ::missingphrase_reset_userdata
 * @covers     ::missingphrase_pluginfile
 * @covers     ::missingphrase_can_serve_answer_audio
 */
#[CoversFunction('missingphrase_supports')]
#[CoversFunction('missingphrase_add_instance')]
#[CoversFunction('missingphrase_update_instance')]
#[CoversFunction('missingphrase_delete_instance')]
#[CoversFunction('missingphrase_reset_userdata')]
#[CoversFunction('missingphrase_pluginfile')]
#[CoversFunction('missingphrase_can_serve_answer_audio')]
final class lib_test extends \advanced_testcase {
    /** @var string[] every table holding activity data */
    const TABLES = ['missingphrase_question', 'missingphrase_qrev', 'missingphrase_tile', 'missingphrase_alt',
        'missingphrase_attempt', 'missingphrase_response', 'missingphrase_respgap', 'missingphrase_draft',
        'missingphrase_play'];

    /**
     * Load the module and grade libraries.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/missingphrase/lib.php');
        require_once($CFG->libdir . '/gradelib.php');
        parent::setUpBeforeClass();
    }

    /**
     * The module generator.
     *
     * @return \mod_missingphrase_generator
     */
    private function modgen(): \mod_missingphrase_generator {
        return $this->getDataGenerator()->get_plugin_generator('mod_missingphrase');
    }

    /**
     * A course, an activity with a single-gap and a multi-gap question (with an alternative answer), and a student.
     *
     * @param array $settings instance settings
     * @return array [course, instance record, cm, context, student]
     */
    private function setup_activity(array $settings = []): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $created = $this->getDataGenerator()->create_module(
            'missingphrase',
            ['course' => $course->id, 'shufflequestions' => 0] + $settings
        );
        $this->modgen()->create_question(['missingphraseid' => $created->id]);
        $this->modgen()->create_question(['missingphraseid' => $created->id, 'sentence' => 'Ka {g1} au {g2} te {g3} ānaianei.',
            'tiles' => ['toa', 'haere', 'ki'], 'answer' => 'g1:haere|g2:ki|g3:toa', 'alts' => ['a2' => 'g1:haere|g2:toa|g3:ki']]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $instance = $DB->get_record('missingphrase', ['id' => $created->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('missingphrase', $instance->id, $course->id, false, MUST_EXIST);
        return [$course, $instance, $cm, \context_module::instance($cm->id), $student];
    }

    /**
     * Rows of an activity in each of its tables.
     *
     * @param int $instanceid missingphrase id
     * @return array table => count
     */
    private function count_rows(int $instanceid): array {
        global $DB;
        $questions = "SELECT id FROM {missingphrase_question} WHERE missingphraseid = :i1";
        $qrevs = "SELECT r.id FROM {missingphrase_qrev} r JOIN {missingphrase_question} q ON q.id = r.questionid
                   WHERE q.missingphraseid = :i2";
        $attempts = "SELECT id FROM {missingphrase_attempt} WHERE missingphraseid = :i3";
        $responses = "SELECT r.id FROM {missingphrase_response} r JOIN {missingphrase_attempt} a ON a.id = r.attemptid
                       WHERE a.missingphraseid = :i4";
        $params = ['i1' => $instanceid, 'i2' => $instanceid, 'i3' => $instanceid, 'i4' => $instanceid];
        $selects = [
            'missingphrase_question' => "id IN ($questions)",
            'missingphrase_qrev' => "questionid IN ($questions)",
            'missingphrase_tile' => "qrevid IN ($qrevs)",
            'missingphrase_alt' => "qrevid IN ($qrevs)",
            'missingphrase_attempt' => "id IN ($attempts)",
            'missingphrase_response' => "attemptid IN ($attempts)",
            'missingphrase_respgap' => "responseid IN ($responses)",
            'missingphrase_draft' => "attemptid IN ($attempts)",
            'missingphrase_play' => "attemptid IN ($attempts)",
        ];
        $counts = [];
        foreach ($selects as $table => $select) {
            $counts[$table] = $DB->count_records_select($table, $select, $params);
        }
        return $counts;
    }

    /**
     * Learner data of every kind: a finished session, one in progress with a draft, and play counts.
     *
     * @param \stdClass $instance activity
     * @param \stdClass $student student
     * @return void
     */
    private function add_learner_data(\stdClass $instance, \stdClass $student): void {
        $finished = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
            'answers' => ['001' => 'correct', '002' => 'g1:toa|g2:ki|g3:haere']]);
        $finished->record_play(0, 'prompt');
        $finished->record_play(0, 'full');
        $open = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
            'answers' => ['001' => 'correct']]);
        $open->save_draft(1, [], 0);
    }

    public function test_supports(): void {
        $this->assertTrue(missingphrase_supports(FEATURE_BACKUP_MOODLE2));
        $this->assertTrue(missingphrase_supports(FEATURE_COMPLETION_HAS_RULES));
        $this->assertTrue(missingphrase_supports(FEATURE_GRADE_HAS_GRADE));
        $this->assertTrue(missingphrase_supports(FEATURE_GROUPS));
        $this->assertTrue(missingphrase_supports(FEATURE_MOD_INTRO));
        $this->assertFalse(missingphrase_supports(FEATURE_GRADE_OUTCOMES));
        $this->assertSame(MOD_PURPOSE_INTERACTIVECONTENT, missingphrase_supports(FEATURE_MOD_PURPOSE));
        $this->assertNull(missingphrase_supports('unknownfeature'));
    }

    public function test_add_instance_and_grade_item(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $ungraded = $this->getDataGenerator()->create_module('missingphrase', ['course' => $course->id]);
        $this->assertSame(0, (int) $DB->get_field('missingphrase', 'grade', ['id' => $ungraded->id]));
        $this->assertFalse($DB->record_exists('grade_items', ['itemmodule' => 'missingphrase', 'iteminstance' => $ungraded->id]));

        $graded = $this->getDataGenerator()->create_module('missingphrase', ['course' => $course->id, 'grade' => 20]);
        $item = $DB->get_record('grade_items', ['itemmodule' => 'missingphrase', 'iteminstance' => $graded->id], '*', MUST_EXIST);
        $this->assertEquals(20, $item->grademax);
        $this->assertEquals(GRADE_TYPE_VALUE, $item->gradetype);
    }

    public function test_update_instance_toggles_the_grade_item(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, , $student] = $this->setup_activity();
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
            'answers' => ['001' => 'correct', '002' => 'g1:toa|g2:ki|g3:haere']]);
        $exists = fn() => $DB->record_exists('grade_items', ['itemmodule' => 'missingphrase', 'iteminstance' => $instance->id]);
        $this->assertFalse($exists());

        // Turning grading on creates the item. The attempt made while ungraded is not assessed, so it gives no grade.
        $data = clone $instance;
        $data->instance = $instance->id;
        $data->coursemodule = $cm->id;
        $data->grade = 10;
        $this->assertTrue(missingphrase_update_instance($data));
        $this->assertTrue($exists());
        $grades = grade_get_grades($course->id, 'mod', 'missingphrase', $instance->id, $student->id);
        $this->assertNull($grades->items[0]->grades[$student->id]->grade);

        // An attempt made now is assessed and graded.
        $instance = $DB->get_record('missingphrase', ['id' => $instance->id]);
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
            'answers' => ['001' => 'correct', '002' => 'g1:toa|g2:ki|g3:haere']]);
        $grades = grade_get_grades($course->id, 'mod', 'missingphrase', $instance->id, $student->id);
        $this->assertEqualsWithDelta(5.0, (float) $grades->items[0]->grades[$student->id]->grade, 0.001);

        // Turning it off deletes the item.
        $data = clone $DB->get_record('missingphrase', ['id' => $instance->id]);
        $data->instance = $instance->id;
        $data->coursemodule = $cm->id;
        $data->grade = 0;
        $this->assertTrue(missingphrase_update_instance($data));
        $this->assertFalse($exists());
    }

    public function test_delete_instance_removes_everything(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , $context, $student] = $this->setup_activity(['grade' => 10]);
        $this->add_learner_data($instance, $student);
        media::save_from_string($context, media::AREA_MASCOT, 0, $this->modgen()->get_png());
        $counts = $this->count_rows((int) $instance->id);
        foreach (self::TABLES as $table) {
            $this->assertGreaterThan(0, $counts[$table], $table);
        }
        // Every file area of the activity (get_area_files() needs one area at a time).
        $files = "contextid = ? AND component = 'mod_missingphrase' AND filename <> '.'";
        $this->assertGreaterThan(0, $DB->count_records_select('files', $files, [$context->id]));

        $this->assertTrue(missingphrase_delete_instance($instance->id));
        $this->assertSame(array_fill_keys(self::TABLES, 0), $this->count_rows((int) $instance->id));
        $this->assertFalse($DB->record_exists('missingphrase', ['id' => $instance->id]));
        $this->assertSame(0, $DB->count_records_select('files', $files, [$context->id]));
        $this->assertFalse($DB->record_exists('grade_items', ['itemmodule' => 'missingphrase', 'iteminstance' => $instance->id]));
        $this->assertFalse(missingphrase_delete_instance($instance->id));
    }

    public function test_reset_deletes_sessions_and_keeps_questions(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , $context, $student] = $this->setup_activity(['grade' => 10]);
        $this->add_learner_data($instance, $student);
        $before = $this->count_rows((int) $instance->id);

        $status = missingphrase_reset_userdata((object) ['courseid' => $course->id, 'reset_missingphrase_attempts' => 1]);
        $this->assertCount(1, $status);
        $this->assertFalse($status[0]['error']);
        $after = $this->count_rows((int) $instance->id);
        $learnertables = ['missingphrase_attempt', 'missingphrase_response', 'missingphrase_respgap', 'missingphrase_draft',
            'missingphrase_play'];
        foreach ($learnertables as $table) {
            $this->assertSame(0, $after[$table], $table);
        }
        foreach (['missingphrase_question', 'missingphrase_qrev', 'missingphrase_tile', 'missingphrase_alt'] as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertCount(2, questions::get_playable($context, (int) $instance->id));
        $grades = grade_get_grades($course->id, 'mod', 'missingphrase', $instance->id, $student->id);
        $this->assertNull($grades->items[0]->grades[$student->id]->grade);

        // Not asked: nothing goes.
        $this->add_learner_data($instance, $student);
        $this->assertSame([], missingphrase_reset_userdata((object) ['courseid' => $course->id]));
        $this->assertSame(2, $DB->count_records('missingphrase_attempt', ['missingphraseid' => $instance->id]));
    }

    /**
     * Reset also drops what only learner history kept: superseded revisions, archived questions, their files, and the
     * in-use mark of the current revisions (so the next save replaces the revision again).
     *
     * @return void
     */
    public function test_reset_prunes_question_history(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , $context, $student] = $this->setup_activity();
        $this->add_learner_data($instance, $student);
        $q1 = questions::get_question_by_qid((int) $instance->id, '001');
        $q2 = questions::get_question_by_qid((int) $instance->id, '002');
        $oldrev = (int) $q1->currentrevid;
        $spec = questions::get_spec($context, $q1, questions::get_revision($oldrev));
        $spec->title = 'Edited after use';
        questions::save($context, $instance, $spec, (int) $q1->id);
        $q1 = questions::get_question((int) $q1->id);
        $this->assertNotSame($oldrev, (int) $q1->currentrevid);
        questions::delete($context, (int) $q2->id);
        $this->assertSame(questions::STATUS_ARCHIVED, (int) questions::get_question((int) $q2->id)->status);

        missingphrase_reset_userdata((object) ['courseid' => $course->id, 'reset_missingphrase_attempts' => 1]);

        $this->assertFalse($DB->record_exists('missingphrase_qrev', ['id' => $oldrev]));
        $this->assertSame(0, $DB->count_records('missingphrase_tile', ['qrevid' => $oldrev]));
        $this->assertFalse($DB->record_exists('missingphrase_question', ['id' => $q2->id]));
        $this->assertSame(1, $DB->count_records('missingphrase_question', ['missingphraseid' => $instance->id]));
        $this->assertSame(0, (int) $DB->get_field('missingphrase_qrev', 'inuse', ['id' => $q1->currentrevid]));
        $this->assertSame('Edited after use', questions::get_revision((int) $q1->currentrevid)->title);
        // Only the files of the remaining revision are left.
        $qrevids = $DB->get_fieldset_select('missingphrase_qrev', 'id', 'questionid = ?', [$q1->id]);
        $tileids = $DB->get_fieldset_select('missingphrase_tile', 'id', 'qrevid = ?', [$q1->currentrevid]);
        foreach (
            $DB->get_records_select('files', "contextid = ? AND component = 'mod_missingphrase' AND filename <> '.'
                AND filearea IN ('prompt', 'full', 'tile', 'altfull')", [$context->id]) as $file
        ) {
            $owners = $file->filearea === 'tile' ? $tileids : ($file->filearea === 'altfull' ? null : $qrevids);
            if ($owners !== null) {
                $this->assertContains((string) $file->itemid, array_map('strval', $owners), $file->filearea);
            }
        }
        $this->assertCount(1, questions::get_playable($context, (int) $instance->id));
    }

    /**
     * Call missingphrase_pluginfile() with a fresh page. Only refusals can be tested: a file that is served goes
     * through readfile_accel(), which closes every output buffer (PHPUnit's too) and ends the script.
     *
     * @param \stdClass $course course
     * @param \stdClass $cm course module
     * @param \context $context context
     * @param string $area file area
     * @param int $itemid item id
     * @param string $filename file name
     * @return mixed false when refused
     */
    private function serve(\stdClass $course, \stdClass $cm, \context $context, string $area, int $itemid, string $filename) {
        global $PAGE;
        $PAGE = new \moodle_page();
        return missingphrase_pluginfile($course, $cm, $context, $area, [$itemid, '1', $filename], false);
    }

    public function test_pluginfile_refuses_the_complete_recording_before_submission(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $context, $student] = $this->setup_activity();
        $question = questions::get_question_by_qid((int) $instance->id, '002');
        $qrevid = (int) $question->currentrevid;
        $full = media::get_file($context, media::AREA_FULL, $qrevid);
        $this->assertNotNull($full);
        $alts = questions::get_alts($qrevid);
        $alt = reset($alts);
        $this->assertNotEmpty($alt);
        $this->setUser($student);

        // The complete recordings reveal the answer: refused before the learner has submitted this revision.
        $this->assertFalse($this->serve($course, $cm, $context, media::AREA_FULL, $qrevid, $full->get_filename()));
        $this->assertFalse($this->serve($course, $cm, $context, media::AREA_ALTFULL, (int) $alt->id, 'full.mp3'));
        $session = session::start($instance, $cm, (int) $student->id);
        $this->assertFalse($this->serve($course, $cm, $context, media::AREA_FULL, $qrevid, $full->get_filename()));

        // Submitting another question does not open this one.
        $first = $session->get_slot_revision(0);
        $this->assertNotSame($qrevid, (int) $first->id);
        $rows = [];
        foreach (questions::get_tiles((int) $first->id) as $tile) {
            $rows[$tile->tileid] = (int) $tile->id;
        }
        $session->submit(0, ['g1' => $rows['hongi']]);
        $this->assertFalse($this->serve($course, $cm, $context, media::AREA_FULL, $qrevid, $full->get_filename()));
    }

    public function test_answer_audio_rule_opens_after_submission(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $context, $student] = $this->setup_activity();
        $session = session::start($instance, $cm, (int) $student->id);
        $first = $session->get_slot_revision(0);
        $qrevid = (int) $first->id;
        $other = (int) $session->get_slot_revision(1)->id;
        $userid = (int) $student->id;

        // A prompt of a revision in the learner's session is served; another learner's request is refused.
        $this->assertTrue(missingphrase_can_serve_answer_audio($cm, media::AREA_PROMPT, $qrevid, $userid));
        $this->assertFalse(missingphrase_can_serve_answer_audio($cm, media::AREA_PROMPT, $qrevid, $userid + 1000));
        // Tile recordings are never served by tile row id: row ids run in authored order (the tileaudio area is used).
        foreach (questions::get_tiles($qrevid) as $tile) {
            $this->assertFalse(missingphrase_can_serve_answer_audio($cm, media::AREA_TILE, (int) $tile->id, $userid));
        }
        $this->assertTrue(missingphrase_can_serve_answer_audio($cm, media::AREA_MASCOT, 0, $userid));
        $this->assertFalse(missingphrase_can_serve_answer_audio($cm, media::AREA_FULL, $qrevid, $userid));

        // Slot 0 is question 001 (no shuffling): a single gap, toa correct. Any submission opens its recording.
        $rows = [];
        foreach (questions::get_tiles($qrevid) as $tile) {
            $rows[$tile->tileid] = (int) $tile->id;
        }
        $session->submit(0, ['g1' => $rows['hongi']]);
        $this->assertTrue(missingphrase_can_serve_answer_audio($cm, media::AREA_FULL, $qrevid, $userid));
        $this->assertFalse(missingphrase_can_serve_answer_audio($cm, media::AREA_FULL, $other, $userid));
        // Another learner is still refused.
        $this->assertFalse(missingphrase_can_serve_answer_audio($cm, media::AREA_FULL, $qrevid, $userid + 1000));
    }

    public function test_pluginfile_refusals(): void {
        $this->resetAfterTest();
        [$course, , $cm, $context, $student] = $this->setup_activity();
        $other = $this->setup_activity();
        $otherqrev = (int) questions::get_question_by_qid((int) $other[1]->id, '001')->currentrevid;
        $this->setUser($student);
        $this->assertFalse($this->serve($course, $cm, $context, 'intro', 0, 'x.png'));
        $this->assertFalse($this->serve($course, $cm, $context, 'secret', 0, 'x.mp3'));
        // A revision of another activity is not served through this one.
        $file = media::get_file($other[3], media::AREA_PROMPT, $otherqrev);
        $this->assertFalse($this->serve($course, $cm, $context, media::AREA_PROMPT, $otherqrev, $file->get_filename()));
        // A missing file is not found.
        $this->assertFalse($this->serve($course, $cm, $context, media::AREA_TILE, 0, 'none.mp3'));
        // A learner cannot fetch a real tile recording by its row id, nor the prompt of a question not in a session.
        $qrevid = (int) questions::get_question_by_qid((int) $cm->instance, '001')->currentrevid;
        foreach (questions::get_tiles($qrevid) as $tile) {
            $file = media::get_file($context, media::AREA_TILE, (int) $tile->id);
            $this->assertFalse($this->serve($course, $cm, $context, media::AREA_TILE, (int) $tile->id, $file->get_filename()));
        }
        $prompt = media::get_file($context, media::AREA_PROMPT, $qrevid);
        $this->assertFalse($this->serve($course, $cm, $context, media::AREA_PROMPT, $qrevid, $prompt->get_filename()));
        // A course context is not served.
        $this->assertFalse($this->serve($course, $cm, \context_course::instance($course->id), 'prompt', 1, 'x.mp3'));
    }

    public function test_coursemodule_info_and_rule_descriptions(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['summary' => '', 'enablecompletion' => 1]);
        $created = $this->getDataGenerator()->create_module('missingphrase', ['course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmitall' => 1]);
        $cm = get_fast_modinfo($course)->get_cm($created->cmid);
        $this->assertSame(1, $cm->customdata['customcompletionrules']['completionsubmitall']);
        $this->assertSame(
            [get_string('completionsubmitall_desc', 'mod_missingphrase')],
            missingphrase_get_completion_active_rule_descriptions($cm)
        );
        $DB->set_field('course_modules', 'completion', COMPLETION_TRACKING_MANUAL, ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);
        $cm = get_fast_modinfo($course)->get_cm($created->cmid);
        $this->assertSame([], missingphrase_get_completion_active_rule_descriptions($cm));
    }
}
