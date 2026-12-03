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

namespace mod_missingphrase\backup;

use mod_missingphrase\local\instance_settings;
use mod_missingphrase\local\media;
use mod_missingphrase\local\questions;
use mod_missingphrase\local\session;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Backup and restore round trip, with and without user data.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class backup_restore_test extends \advanced_testcase {
    /** @var \stdClass source course */
    private $course;
    /** @var \stdClass source activity record */
    private $instance;
    /** @var \context_module source context */
    private $context;
    /** @var \stdClass student */
    private $student;
    /** @var int finished session id */
    private $finishedid;
    /** @var int session in progress id */
    private $inprogressid;

    /**
     * Load the backup and restore libraries (the plan builders first: they load the step classes).
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        require_once($CFG->dirroot . '/backup/moodle2/backup_plan_builder.class.php');
        require_once($CFG->dirroot . '/backup/moodle2/restore_plan_builder.class.php');
        require_once($CFG->libdir . '/gradelib.php');
        parent::setUpBeforeClass();
    }

    /**
     * A graded activity with an uploaded mascot and three questions (the multi-gap one with an alternative answer and
     * its own recording); a finished session with play counts; a session in progress with a draft; then question 001
     * edited (revision 2) and question 003 deleted (archived, it has learner data).
     *
     * @return void
     */
    private function setup_data(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        /** @var \mod_missingphrase_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_missingphrase');
        $this->course = $generator->create_course(['summary' => '']);
        $created = $generator->create_module('missingphrase', ['course' => $this->course->id, 'name' => 'Kupu ngaro',
            'grade' => 10, 'scoring' => instance_settings::SCORING_PARTIAL, 'shufflequestions' => 1, 'shuffletiles' => 1,
            'allowskip' => 1, 'feedbackpause' => 7, 'showhint' => instance_settings::HINT_AFTER,
            'mascot' => instance_settings::MASCOT_UPLOADED, 'grademethod' => instance_settings::GRADE_MEAN]);
        $this->context = \context_module::instance($created->cmid);
        $modgen->create_question(['missingphraseid' => $created->id, 'qid' => '001', 'hint' => 'He toa',
            'feedbackcorrect' => 'Ka pai!']);
        $multi = $modgen->create_question(['missingphraseid' => $created->id, 'qid' => '002', 'title' => 'Ki te toa',
            'sentence' => 'Ka {g1} au {g2} te {g3} ānaianei.', 'tiles' => ['toa', 'haere', 'ki', 'hongi'],
            'answer' => 'g1:haere|g2:ki|g3:toa', 'alts' => ['a2' => 'g1:haere|g2:toa|g3:ki'], 'weight' => 2]);
        $modgen->create_question(['missingphraseid' => $created->id, 'qid' => '003', 'tiles' => ['kura', 'toa'],
            'answer' => 'g1:kura']);
        $alts = questions::get_alts((int) $multi->qrev->id);
        media::save_from_string($this->context, media::AREA_ALTFULL, (int) reset($alts)->id, $modgen->get_mp3());
        media::save_from_string($this->context, media::AREA_MASCOT, 0, $modgen->get_png());
        $this->instance = $DB->get_record('missingphrase', ['id' => $created->id], '*', MUST_EXIST);
        $this->student = $generator->create_and_enrol($this->course, 'student');

        $finished = $modgen->create_session(['missingphraseid' => $this->instance->id, 'userid' => $this->student->id,
            'answers' => ['001' => 'g1:hongi', '002' => 'g1:toa|g2:ki|g3:haere', '003' => 'correct']]);
        $this->assertTrue($finished->is_finished());
        $this->finishedid = $finished->get_id();
        $finished->record_play(0, 'prompt');
        $finished->record_play(0, 'prompt');
        $finished->record_play(0, 'full');
        $finished->record_play(0, 'tile', $finished->get_tileorder(0)[0]);

        $open = $modgen->create_session(['missingphraseid' => $this->instance->id, 'userid' => $this->student->id,
            'answers' => []]);
        $this->inprogressid = $open->get_id();
        $open->submit(0, $this->correct_answer($open, 0));
        $open->save_draft(1, [questions::get_gaps($open->get_slot_revision(1))[0] => $open->get_tileorder(1)[0]], 0);

        // Teacher edits after the sessions: a new revision of 001, and 003 archived.
        $question = questions::get_question_by_qid((int) $this->instance->id, '001');
        $spec = questions::get_spec($this->context, $question, questions::get_revision((int) $question->currentrevid));
        $spec->title = 'Revised';
        questions::save($this->context, $this->instance, $spec, (int) $question->id);
        questions::delete($this->context, (int) questions::get_question_by_qid((int) $this->instance->id, '003')->id);
    }

    /**
     * The canonical answer of a slot as a browser answer (gapid => tile row id).
     *
     * @param session $session session
     * @param int $slot slot
     * @return array
     */
    private function correct_answer(session $session, int $slot): array {
        $qrev = $session->get_slot_revision($slot);
        $rows = [];
        foreach (questions::get_tiles((int) $qrev->id) as $tile) {
            $rows[$tile->tileid] = (int) $tile->id;
        }
        return array_map(fn($tileid) => $rows[$tileid], questions::get_answer($qrev));
    }

    /**
     * Back up the course and restore it as a new course.
     *
     * A MODE_GENERAL backup is zipped and its temporary folder removed, so the file is extracted again for the restore.
     *
     * @param bool $users include user data
     * @return \stdClass the restored activity record
     */
    private function backup_and_restore(bool $users): \stdClass {
        global $DB, $USER;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value($users);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();

        $dirname = 'missingphrase_restore_' . (int) $users . '_' . random_string(6);
        $path = make_backup_temp_directory($dirname);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path);

        $newcourseid = \restore_dbops::create_new_course('Restored', 'restored' . random_string(6), $this->course->category);
        $rc = new \restore_controller(
            $dirname,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_value($users);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return $DB->get_record('missingphrase', ['course' => $newcourseid], '*', MUST_EXIST);
    }

    /**
     * The restored activity's context.
     *
     * @param \stdClass $restored restored activity
     * @return \context_module
     */
    private function restored_context(\stdClass $restored): \context_module {
        $cm = get_coursemodule_from_instance('missingphrase', $restored->id, $restored->course, false, MUST_EXIST);
        return \context_module::instance($cm->id);
    }

    /**
     * Map old ids to new ones by qid, revision number and tile id.
     *
     * @param \stdClass $restored restored activity
     * @return array [question map, revision map, tile map, alt map] old id => new id
     */
    private function id_maps(\stdClass $restored): array {
        $qmap = [];
        $revmap = [];
        $tilemap = [];
        $altmap = [];
        foreach (questions::get_questions((int) $this->instance->id, true) as $old) {
            $new = questions::get_question_by_qid((int) $restored->id, $old->qid);
            if (!$new) {
                continue;
            }
            $qmap[(int) $old->id] = (int) $new->id;
            $newrevs = [];
            foreach (questions::get_revisions((int) $new->id) as $rev) {
                $newrevs[(int) $rev->revnum] = $rev;
            }
            foreach (questions::get_revisions((int) $old->id) as $oldrev) {
                if (!isset($newrevs[(int) $oldrev->revnum])) {
                    continue;
                }
                $newrev = $newrevs[(int) $oldrev->revnum];
                $revmap[(int) $oldrev->id] = (int) $newrev->id;
                $newtiles = [];
                foreach (questions::get_tiles((int) $newrev->id) as $tile) {
                    $newtiles[$tile->tileid] = (int) $tile->id;
                }
                foreach (questions::get_tiles((int) $oldrev->id) as $tile) {
                    $tilemap[(int) $tile->id] = $newtiles[$tile->tileid];
                }
                $newalts = [];
                foreach (questions::get_alts((int) $newrev->id) as $alt) {
                    $newalts[$alt->answerid] = (int) $alt->id;
                }
                foreach (questions::get_alts((int) $oldrev->id) as $alt) {
                    $altmap[(int) $alt->id] = $newalts[$alt->answerid];
                }
            }
        }
        return [$qmap, $revmap, $tilemap, $altmap];
    }

    public function test_restore_without_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setup_data();
        $restored = $this->backup_and_restore(false);
        $context = $this->restored_context($restored);

        $fields = array_merge(instance_settings::DEFAULTABLE, ['name', 'grade', 'mascot', 'completionsubmitall']);
        foreach ($fields as $field) {
            $this->assertEquals($this->instance->$field, $restored->$field, $field);
        }
        $this->assertNotNull(media::get_file($context, media::AREA_MASCOT, 0));

        // The questions a teacher sees, each with its current content as revision 1, not in use.
        $newquestions = questions::get_questions((int) $restored->id, true);
        $this->assertSame(['001', '002'], array_values(array_column($newquestions, 'qid')));
        foreach ($newquestions as $new) {
            $old = questions::get_question_by_qid((int) $this->instance->id, $new->qid);
            $oldrev = questions::get_revision((int) $old->currentrevid);
            $revisions = questions::get_revisions((int) $new->id);
            $this->assertCount(1, $revisions);
            $newrev = reset($revisions);
            $this->assertSame((int) $newrev->id, (int) $new->currentrevid);
            $this->assertSame(1, (int) $newrev->revnum);
            $this->assertSame(0, (int) $newrev->inuse);
            foreach (['title', 'sentence', 'hint', 'feedbackcorrect', 'lang', 'gaps', 'answer'] as $field) {
                $this->assertSame((string) $oldrev->$field, (string) $newrev->$field, $field);
            }
            $this->assertEqualsWithDelta((float) $oldrev->weight, (float) $newrev->weight, 1e-9);
            $this->assertSame(
                array_values(array_map(fn($t) => [$t->tileid, $t->label], questions::get_tiles((int) $oldrev->id))),
                array_values(array_map(fn($t) => [$t->tileid, $t->label], questions::get_tiles((int) $newrev->id)))
            );
            $this->assertSame(
                questions::get_alt_answers((int) $oldrev->id),
                questions::get_alt_answers((int) $newrev->id)
            );
            $this->assertSame((int) $old->status, (int) $new->status);
            $this->assertSame([], questions::get_problems($context, $new), $new->qid);
        }
        $this->assertSame('Revised', questions::get_revision(
            (int) questions::get_question_by_qid((int) $restored->id, '001')->currentrevid
        )->title);
        $multi = questions::get_revision((int) questions::get_question_by_qid((int) $restored->id, '002')->currentrevid);
        $alts = questions::get_alts((int) $multi->id);
        $this->assertNotNull(media::get_file($context, media::AREA_ALTFULL, (int) reset($alts)->id));

        // A new cohort starts with no learner data and no grades, and can play.
        $this->assertSame(0, $DB->count_records('missingphrase_attempt', ['missingphraseid' => $restored->id]));
        $grades = grade_get_grades($restored->course, 'mod', 'missingphrase', $restored->id, $this->student->id);
        $this->assertEmpty($grades->items[0]->grades[$this->student->id]->grade ?? null);
        $cm = get_coursemodule_from_instance('missingphrase', $restored->id, $restored->course, false, MUST_EXIST);
        $learner = $this->getDataGenerator()->create_user();
        $session = session::start($restored, $cm, (int) $learner->id);
        $this->assertSame(2, $session->count_slots());
    }

    public function test_restore_with_user_data_remaps_ids(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setup_data();
        $restored = $this->backup_and_restore(true);
        $context = $this->restored_context($restored);
        [$qmap, $revmap, $tilemap, $altmap] = $this->id_maps($restored);

        // Every question (the archived one too), every revision, tile and alternative, with their files.
        $this->assertCount(3, $qmap);
        $this->assertSame(
            $DB->count_records_select('missingphrase_qrev', 'questionid IN (' . implode(',', array_keys($qmap)) . ')'),
            count($revmap)
        );
        foreach (questions::get_questions((int) $this->instance->id, true) as $old) {
            $new = questions::get_question((int) $qmap[(int) $old->id]);
            $this->assertSame((int) $old->status, (int) $new->status);
            $this->assertSame($revmap[(int) $old->currentrevid], (int) $new->currentrevid);
        }
        $this->assertSame(
            questions::STATUS_ARCHIVED,
            (int) questions::get_question_by_qid((int) $restored->id, '003')->status
        );
        foreach ($revmap as $oldrevid => $newrevid) {
            $oldrev = questions::get_revision($oldrevid);
            $newrev = questions::get_revision($newrevid);
            $this->assertSame((int) $oldrev->inuse, (int) $newrev->inuse);
            $this->assertNotNull(media::get_file($context, media::AREA_PROMPT, $newrevid));
            $this->assertNotNull(media::get_file($context, media::AREA_FULL, $newrevid));
        }
        foreach ($tilemap as $newtileid) {
            $this->assertNotNull(media::get_file($context, media::AREA_TILE, $newtileid));
        }
        $this->assertCount(1, $altmap);
        $this->assertNotNull(media::get_file($context, media::AREA_ALTFULL, (int) reset($altmap)));

        // Sessions: frozen layout and tile order in new ids, responses, gap rows, drafts and plays.
        $old = array_values($DB->get_records('missingphrase_attempt', ['missingphraseid' => $this->instance->id], 'id ASC'));
        $new = array_values($DB->get_records('missingphrase_attempt', ['missingphraseid' => $restored->id], 'id ASC'));
        $this->assertCount(2, $new);
        foreach ($old as $i => $oldattempt) {
            $newattempt = $new[$i];
            $this->assertSame((int) $this->student->id, (int) $newattempt->userid);
            $fields = ['sessiontype', 'attemptnum', 'state', 'currentslot', 'scoring', 'graded', 'submitted', 'omitted',
                'skipped'];
            foreach ($fields as $field) {
                $this->assertEquals($oldattempt->$field, $newattempt->$field, $field);
            }
            $this->assertEqualsWithDelta((float) $oldattempt->sumearned, (float) $newattempt->sumearned, 1e-6);
            $expected = array_map(
                fn($item) => ['questionid' => $qmap[$item['questionid']], 'qrevid' => $revmap[$item['qrevid']]],
                json_decode($oldattempt->layout, true)
            );
            $this->assertSame($expected, json_decode($newattempt->layout, true));
            $expected = array_map(
                fn($ids) => array_map(fn($id) => $tilemap[$id], $ids),
                json_decode($oldattempt->tileorder, true)
            );
            $this->assertSame($expected, json_decode($newattempt->tileorder, true));

            $oldresponses = array_values($DB->get_records('missingphrase_response', ['attemptid' => $oldattempt->id], 'slot'));
            $newresponses = array_values($DB->get_records('missingphrase_response', ['attemptid' => $newattempt->id], 'slot'));
            $this->assertCount(count($oldresponses), $newresponses);
            foreach ($oldresponses as $j => $response) {
                $copy = $newresponses[$j];
                $this->assertSame($qmap[(int) $response->questionid], (int) $copy->questionid);
                $this->assertSame($revmap[(int) $response->qrevid], (int) $copy->qrevid);
                foreach (['slot', 'answer', 'correctgaps', 'totalgaps', 'fullycorrect', 'matchedanswer', 'firstexposure'] as $f) {
                    $this->assertEquals($response->$f, $copy->$f, $f);
                }
                $this->assertSame(
                    $DB->count_records('missingphrase_respgap', ['responseid' => $response->id]),
                    $DB->count_records('missingphrase_respgap', ['responseid' => $copy->id, 'qrevid' => $copy->qrevid])
                );
            }
            $this->assertSame(
                $DB->count_records('missingphrase_play', ['attemptid' => $oldattempt->id]),
                $DB->count_records('missingphrase_play', ['attemptid' => $newattempt->id])
            );
        }
        $oldplays = $DB->get_records('missingphrase_play', ['attemptid' => $this->finishedid], 'id');
        $newplays = $DB->get_records('missingphrase_play', ['attemptid' => $new[0]->id], 'id');
        $this->assertSame(
            array_map(fn($p) => [$revmap[(int) $p->qrevid], $p->audiorole, $p->tileid, (int) $p->plays], array_values($oldplays)),
            array_map(fn($p) => [(int) $p->qrevid, $p->audiorole, $p->tileid, (int) $p->plays], array_values($newplays))
        );
        $olddraft = $DB->get_record('missingphrase_draft', ['attemptid' => $this->inprogressid], '*', MUST_EXIST);
        $newdraft = $DB->get_record('missingphrase_draft', ['attemptid' => $new[1]->id], '*', MUST_EXIST);
        $this->assertSame(
            array_map(fn($id) => $tilemap[$id], json_decode($olddraft->answer, true)),
            json_decode($newdraft->answer, true)
        );
        $this->assertSame((int) $olddraft->draftrev, (int) $newdraft->draftrev);

        // The restored finished session still evaluates to the same feedback.
        $original = session::get($this->finishedid);
        $copy = session::get((int) $new[0]->id);
        foreach (array_keys($original->get_layout()) as $slot) {
            $before = $original->get_feedback($slot);
            $after = $copy->get_feedback($slot);
            $keys = ['fullycorrect', 'correctgaps', 'totalgaps', 'fraction', 'classification', 'submittedsentence',
                'modelsentence', 'ismodelanswer', 'feedback'];
            foreach ($keys as $key) {
                $this->assertSame($before[$key], $after[$key], $key);
            }
            $this->assertSame($before['fullurl'] === '', $after['fullurl'] === '');
        }
        $this->assertSame($original->get_summary()['fullycorrect'], $copy->get_summary()['fullycorrect']);

        // The restored session in progress resumes where it stopped, with its draft, and plays on.
        $cm = get_coursemodule_from_instance('missingphrase', $restored->id, $restored->course, false, MUST_EXIST);
        $resumed = session::get_inprogress($restored, $cm, (int) $this->student->id);
        $this->assertSame((int) $new[1]->id, $resumed->get_id());
        $this->assertSame(1, $resumed->get_position());
        $this->assertSame(json_decode($newdraft->answer, true), $resumed->tokens_to_rows(1, $resumed->get_slot_data(1)['draft']));
        $result = $resumed->submit(1, $this->correct_answer($resumed, 1));
        $this->assertTrue($result['feedback']['fullycorrect']);

        // Grades come back with the gradebook.
        $grades = grade_get_grades($restored->course, 'mod', 'missingphrase', $restored->id, $this->student->id);
        $this->assertNotNull($grades->items[0]->grades[$this->student->id]->grade);
    }

    /**
     * A backup is input: hostile fields are cleaned on restore, bad ids dropped and settings clamped.
     *
     * @return void
     */
    public function test_restore_cleans_hostile_fields(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setup_data();
        // What a crafted backup could carry, written straight into the source rows.
        $question = questions::get_question_by_qid((int) $this->instance->id, '002');
        $qrevid = (int) $question->currentrevid;
        $DB->update_record('missingphrase_qrev', (object) ['id' => $qrevid, 'title' => '<b>Ki te toa</b>',
            'hint' => '<script>alert(1)</script>He hint', 'lang' => '<img src=x>', 'gaps' => '["g1","<x>"]']);
        $tiles = questions::get_tiles($qrevid);
        $first = reset($tiles);
        $DB->set_field('missingphrase_tile', 'label', '<i>toa</i>', ['id' => $first->id]);
        $last = end($tiles);
        $DB->set_field('missingphrase_tile', 'tileid', 'bad id!', ['id' => $last->id]);
        $DB->set_field('missingphrase_alt', 'answerid', 'canonical', ['qrevid' => $qrevid]);
        $DB->set_field('missingphrase', 'feedbackpause', 900, ['id' => $this->instance->id]);
        $DB->set_field('missingphrase', 'grade', -40, ['id' => $this->instance->id]);
        $DB->set_field('missingphrase_attempt', 'layout', '[{"questionid":"x"},' .
            json_encode(json_decode($DB->get_field('missingphrase_attempt', 'layout', ['id' => $this->finishedid]), true)[0]) .
            ']', ['id' => $this->finishedid]);

        $restored = $this->backup_and_restore(true);
        $newquestion = questions::get_question_by_qid((int) $restored->id, '002');
        $newrev = questions::get_revision((int) $newquestion->currentrevid);
        $this->assertSame('Ki te toa', $newrev->title);
        $this->assertStringNotContainsString('<script', $newrev->hint);
        $this->assertSame('imgsrcx', $newrev->lang);
        $this->assertSame(['g1', 'g2', 'g3'], questions::get_gaps($newrev));
        $labels = questions::get_labels((int) $newrev->id);
        $this->assertSame('toa', $labels[$first->tileid]);
        $this->assertArrayNotHasKey('bad id!', $labels);
        $this->assertCount(count($tiles) - 1, $labels);
        $this->assertSame([], questions::get_alts((int) $newrev->id));
        $this->assertSame(instance_settings::FEEDBACKPAUSE_MAX, (int) $restored->feedbackpause);
        $this->assertSame(0, (int) $restored->grade);

        // The tampered layout lost its bad slot; the slot kept is renumbered from 0 with its response.
        $copy = $DB->get_records('missingphrase_attempt', ['missingphraseid' => $restored->id], 'id ASC');
        $copy = reset($copy);
        $this->assertCount(1, json_decode($copy->layout, true));
        $this->assertCount(1, json_decode($copy->tileorder, true));
        $this->assertSame(
            [0],
            array_map('intval', $DB->get_fieldset_select('missingphrase_response', 'slot', 'attemptid = ?', [$copy->id]))
        );
        // Its totals are recounted from what was restored, not copied from the backup.
        $earned = $DB->get_fieldset_select('missingphrase_response', 'earned', 'attemptid = ?', [$copy->id]);
        $this->assertSame(1, (int) $copy->submitted);
        $this->assertSame(0, (int) $copy->omitted);
        $this->assertSame(1, (int) $copy->currentslot);
        $this->assertEqualsWithDelta(array_sum(array_map('floatval', $earned)), (float) $copy->sumearned, 1e-6);
        $qrevid = (int) json_decode($copy->layout, true)[0]['qrevid'];
        $this->assertEqualsWithDelta(
            (float) $DB->get_field('missingphrase_qrev', 'weight', ['id' => $qrevid]),
            (float) $copy->sumweight,
            1e-6
        );
    }
}
