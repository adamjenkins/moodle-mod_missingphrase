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

namespace mod_missingphrase\local;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests of learner sessions: frozen order, submission (idempotent, current slot only, validated), drafts, skipping,
 * finishing, attempt limits, grades, first exposure, revision sessions, play counts and question revisions.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\local\session
 */
#[CoversClass(session::class)]
#[CoversClass(questions::class)]
final class session_test extends \advanced_testcase {
    /** @var string the brief's multi-gap sentence */
    const MULTI = 'Ka {g1} au {g2} te {g3} ānaianei.';

    /**
     * Load the grade library.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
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
     * A course, an activity with questions (unshuffled unless the settings say otherwise) and a student.
     *
     * Question kinds: 'single' = brief 2b (hongi, toa; g1 -> toa), 'multi' = brief 2c (toa, haere, ki; g1 -> haere,
     * g2 -> ki, g3 -> toa).
     *
     * @param array $settings instance settings
     * @param string[] $kinds question kinds in order
     * @return array [course, instance record, cm, context, student, question records (with ->qrev and ->tiles)]
     */
    private function setup_activity(array $settings = [], array $kinds = ['single', 'multi']): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $created = $this->getDataGenerator()->create_module(
            'missingphrase',
            ['course' => $course->id] + $settings + ['shufflequestions' => 0, 'shuffletiles' => 0]
        );
        $questions = [];
        foreach ($kinds as $kind) {
            $record = ['missingphraseid' => $created->id];
            if ($kind === 'multi') {
                $record += ['sentence' => self::MULTI, 'tiles' => ['toa', 'haere', 'ki'], 'answer' => 'g1:haere|g2:ki|g3:toa'];
            }
            $questions[] = $this->modgen()->create_question($record);
        }
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $instance = $DB->get_record('missingphrase', ['id' => $created->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('missingphrase', $instance->id, $course->id, false, MUST_EXIST);
        return [$course, $instance, $cm, \context_module::instance($cm->id), $student, $questions];
    }

    /**
     * The browser answer (gapid => tile row id) for a slot, from stable tile ids.
     *
     * @param session $session session
     * @param int $slot slot
     * @param array|string $stable gapid => stable tile id, or "g1:toa|g2:ki"
     * @return array
     */
    private function answer(session $session, int $slot, $stable): array {
        if (is_string($stable)) {
            $stable = \mod_missingphrase_generator::parse_mapping($stable);
        }
        $rows = [];
        foreach (questions::get_tiles((int) $session->get_slot_revision($slot)->id) as $tile) {
            $rows[$tile->tileid] = (int) $tile->id;
        }
        $answer = [];
        foreach ($stable as $gapid => $tileid) {
            $answer[$gapid] = $rows[$tileid];
        }
        return $answer;
    }

    /**
     * The canonical answer of a slot as a browser answer.
     *
     * @param session $session session
     * @param int $slot slot
     * @return array
     */
    private function correct(session $session, int $slot): array {
        return $this->answer($session, $slot, questions::get_answer($session->get_slot_revision($slot)));
    }

    /**
     * The user's grade in the gradebook, or null.
     *
     * @param \stdClass $course course
     * @param \stdClass $instance activity
     * @param int $userid user id
     * @return float|null
     */
    private function gradebook_grade(\stdClass $course, \stdClass $instance, int $userid): ?float {
        $grades = grade_get_grades($course->id, 'mod', 'missingphrase', $instance->id, $userid);
        if (empty($grades->items[0]->grades[$userid])) {
            return null;
        }
        $grade = $grades->items[0]->grades[$userid]->grade;
        return $grade === null ? null : (float) $grade;
    }

    public function test_start_freezes_order_and_resumes(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student, $questions] = $this->setup_activity(
            ['shufflequestions' => 1, 'shuffletiles' => 1],
            ['single', 'multi', 'multi', 'single']
        );
        $session = session::start($instance, $cm, (int) $student->id);
        $layout = $session->get_layout();
        $this->assertCount(4, $layout);
        $ids = array_map(fn($item) => (int) $item['questionid'], $layout);
        sort($ids);
        $expected = array_map(fn($q) => (int) $q->id, $questions);
        sort($expected);
        $this->assertSame($expected, $ids);
        foreach ($layout as $slot => $item) {
            // Each slot holds the revision current at start and every tile of it once.
            $question = questions::get_question((int) $item['questionid']);
            $this->assertSame((int) $question->currentrevid, (int) $item['qrevid']);
            $order = $session->get_tileorder($slot);
            $rows = array_map('intval', array_keys(questions::get_tiles((int) $item['qrevid'])));
            $sorted = $order;
            sort($sorted);
            sort($rows);
            $this->assertSame($rows, $sorted);
        }
        $this->assertSame(0, $session->get_position());
        $this->assertSame(1, (int) $session->get_record()->attemptnum);

        // Starting again resumes the same session, with the same frozen orders.
        $again = session::start($instance, $cm, (int) $student->id);
        $this->assertSame($session->get_id(), $again->get_id());
        $this->assertSame($layout, $again->get_layout());
        foreach (array_keys($layout) as $slot) {
            $this->assertSame($session->get_tileorder($slot), $again->get_tileorder($slot));
            $this->assertSame(
                array_column($session->get_slot_data($slot)['question']['tiles'], 'id'),
                array_column($again->get_slot_data($slot)['question']['tiles'], 'id')
            );
        }
        $this->assertSame(1, session::count_full_attempts((int) $instance->id, (int) $student->id, false));
    }

    public function test_without_shuffle_the_authored_order_is_kept(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student, $questions] = $this->setup_activity([], ['multi', 'single', 'multi']);
        $session = session::start($instance, $cm, (int) $student->id);
        $this->assertSame(
            array_map(fn($q) => (int) $q->id, $questions),
            array_map(fn($item) => (int) $item['questionid'], $session->get_layout())
        );
        foreach ($questions as $slot => $question) {
            $this->assertSame(
                array_map(fn($tile) => (int) $tile->id, array_values($question->tiles)),
                $session->get_tileorder($slot)
            );
        }
    }

    public function test_start_refuses_an_activity_without_playable_questions(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity([], []);
        $this->modgen()->create_question(['missingphraseid' => $instance->id, 'noaudio' => ['full']]);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('noquestions', 'mod_missingphrase'));
        session::start($instance, $cm, (int) $student->id);
    }

    public function test_submit_stores_one_response_with_gap_rows(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student, $questions] = $this->setup_activity([], ['multi', 'single']);
        $session = session::start($instance, $cm, (int) $student->id);

        $result = $session->submit(0, $this->answer($session, 0, 'g1:toa|g2:ki|g3:haere'), 'key-1');
        $this->assertSame(0, $result['slot']);
        $this->assertFalse($result['repeated']);
        $this->assertFalse($result['finished']);
        $this->assertSame(1, $result['nextslot']);
        $this->assertNull($result['summary']);
        $this->assertFalse($result['feedback']['fullycorrect']);
        $this->assertSame(1, $result['feedback']['correctgaps']);
        $this->assertSame('Ka toa au ki te haere ānaianei.', $result['feedback']['submittedsentence']);
        $this->assertSame('Ka haere au ki te toa ānaianei.', $result['feedback']['modelsentence']);
        $this->assertSame(evaluator::CLASS_WRONGORDER, $result['feedback']['classification']);
        $this->assertNotSame('', $result['feedback']['fullurl']);

        $responses = $DB->get_records('missingphrase_response', ['attemptid' => $session->get_id()]);
        $this->assertCount(1, $responses);
        $response = reset($responses);
        $this->assertSame((int) $questions[0]->id, (int) $response->questionid);
        $this->assertSame((int) $questions[0]->qrev->id, (int) $response->qrevid);
        $this->assertSame(['g1' => 'toa', 'g2' => 'ki', 'g3' => 'haere'], json_decode($response->answer, true));
        $this->assertSame(1, (int) $response->correctgaps);
        $this->assertSame(3, (int) $response->totalgaps);
        $this->assertSame(0, (int) $response->fullycorrect);
        $this->assertSame(evaluator::CANONICAL, $response->matchedanswer);
        $this->assertSame('key-1', $response->requestkey);
        $gaps = array_values($DB->get_records('missingphrase_respgap', ['responseid' => $response->id], 'gapindex ASC'));
        $this->assertSame(['g1', 'g2', 'g3'], array_column($gaps, 'gapid'));
        $this->assertSame(['toa', 'ki', 'haere'], array_column($gaps, 'tileid'));
        $this->assertSame(['haere', 'ki', 'toa'], array_column($gaps, 'expectedtileid'));
        $this->assertSame([0, 1, 0], array_map('intval', array_column($gaps, 'correct')));
        $this->assertSame(1, (int) $DB->get_field('missingphrase_attempt', 'submitted', ['id' => $session->get_id()]));
        $this->assertSame(1, $session->get_position());
    }

    public function test_repeated_submit_returns_the_stored_result(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity([], ['single', 'single']);
        $session = session::start($instance, $cm, (int) $student->id);
        $first = $session->submit(0, $this->answer($session, 0, 'g1:hongi'));
        $this->assertFalse($first['feedback']['fullycorrect']);

        // A retry (or a second tab) with another mapping changes nothing: the first committed response is the scored one.
        $again = session::get($session->get_id())->submit(0, $this->correct($session, 0), 'retry');
        $this->assertTrue($again['repeated']);
        $this->assertFalse($again['feedback']['fullycorrect']);
        $this->assertSame($first['feedback'], $again['feedback']);
        $this->assertSame(1, $DB->count_records('missingphrase_response', ['attemptid' => $session->get_id()]));
        $this->assertSame(1, $DB->count_records('missingphrase_respgap'));
        $this->assertSame(1, (int) $DB->get_field('missingphrase_attempt', 'submitted', ['id' => $session->get_id()]));
    }

    public function test_submit_only_for_the_current_slot(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity([], ['single', 'single']);
        $session = session::start($instance, $cm, (int) $student->id);
        try {
            $session->submit(1, $this->correct($session, 1));
            $this->fail('notcurrentslot expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('notcurrentslot', $e->errorcode);
        }
        try {
            $session->submit(7, []);
            $this->fail('notcurrentslot expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('notcurrentslot', $e->errorcode);
        }
        $this->assertSame([], $session->get_responses());
    }

    /**
     * Bad mappings, built from the session: [error code, answer builder].
     *
     * @return array
     */
    public static function bad_answer_provider(): array {
        return [
            'incomplete' => ['errorincomplete', 'incomplete'],
            'same tile twice' => ['errorbadanswer', 'duplicate'],
            'tile of another question' => ['errorbadanswer', 'foreign'],
            'unknown gap' => ['errorbadanswer', 'unknowngap'],
        ];
    }

    /**
     * The server refuses incomplete answers, a tile in two gaps, a tile of another question and unknown gaps.
     *
     * @param string $code expected error code
     * @param string $kind kind of bad answer
     * @return void
     */
    #[DataProvider('bad_answer_provider')]
    public function test_submit_refuses_bad_answers(string $code, string $kind): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student, $questions] = $this->setup_activity([], ['multi', 'single']);
        $session = session::start($instance, $cm, (int) $student->id);
        $answer = $this->correct($session, 0);
        switch ($kind) {
            case 'incomplete':
                unset($answer['g3']);
                break;
            case 'duplicate':
                $answer['g3'] = $answer['g1'];
                break;
            case 'foreign':
                $answer['g3'] = (int) $questions[1]->tiles['toa']->id;
                break;
            case 'unknowngap':
                $answer['g9'] = $answer['g3'];
                unset($answer['g3']);
                break;
        }
        try {
            $session->submit(0, $answer);
            $this->fail("$code expected");
        } catch (\moodle_exception $e) {
            $this->assertSame($code, $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('missingphrase_response'));
        $this->assertSame(0, $session->get_position());
    }

    public function test_drafts(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student, $questions] = $this->setup_activity([], ['multi', 'single']);
        $session = session::start($instance, $cm, (int) $student->id);
        $rows = array_map(fn($tile) => (int) $tile->id, $questions[0]->tiles);

        $saved = $session->save_draft(0, ['g1' => $rows['haere']], 0);
        $this->assertTrue($saved['saved']);
        $this->assertSame(1, $saved['draftrev']);
        $this->assertSame(['g1' => $rows['haere']], $saved['answer']);

        // A stale request (it last saw draftrev 0) does not overwrite the newer draft.
        $stale = $session->save_draft(0, ['g1' => $rows['toa']], 0);
        $this->assertFalse($stale['saved']);
        $this->assertSame(1, $stale['draftrev']);
        $this->assertSame(['g1' => $rows['haere']], $stale['answer']);

        $saved = $session->save_draft(0, ['g1' => $rows['toa'], 'g2' => $rows['ki'], 'g3' => 0], 1);
        $this->assertTrue($saved['saved']);
        $this->assertSame(2, $saved['draftrev']);
        $data = session::get($session->get_id())->get_slot_data(0);
        $this->assertFalse($data['submitted']);
        // The browser gets the draft as tile tokens (positions in the unshuffled order here: toa, haere, ki).
        $this->assertSame(['g1' => 1, 'g2' => 3], $data['draft']);
        $this->assertSame(['g1' => $rows['toa'], 'g2' => $rows['ki']], $session->tokens_to_rows(0, $data['draft']));
        $this->assertSame(2, $data['draftrev']);
        $this->assertSame(0, $DB->count_records('missingphrase_response'));

        // A draft for a later question (not reached yet) is not saved.
        $ahead = $session->save_draft(1, ['g1' => (int) $questions[1]->tiles['hongi']->id], 0);
        $this->assertFalse($ahead['saved']);
        $this->assertFalse($DB->record_exists('missingphrase_draft', ['attemptid' => $session->get_id(), 'slot' => 1]));

        // A bad draft is refused.
        try {
            $session->save_draft(0, ['g1' => (int) $questions[1]->tiles['hongi']->id], 2);
            $this->fail('errorbadanswer expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorbadanswer', $e->errorcode);
        }

        // Submitting removes the draft; a late draft request cannot replace the submitted answer.
        $session->submit(0, $this->correct($session, 0));
        $this->assertFalse($DB->record_exists('missingphrase_draft', ['attemptid' => $session->get_id(), 'slot' => 0]));
        $late = $session->save_draft(0, ['g1' => $rows['toa']], 99);
        $this->assertFalse($late['saved']);
        $this->assertFalse($DB->record_exists('missingphrase_draft', ['attemptid' => $session->get_id(), 'slot' => 0]));
        $data = $session->get_slot_data(0);
        $this->assertTrue($data['submitted']);
        $this->assertTrue($data['feedback']['fullycorrect']);
        $this->assertSame([], $data['draft']);
    }

    public function test_skip_only_when_allowed(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity([], ['single', 'single']);
        $session = session::start($instance, $cm, (int) $student->id);
        try {
            $session->skip(0);
            $this->fail('skipnotallowed expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('skipnotallowed', $e->errorcode);
        }
        $this->assertSame([], $session->get_skipped());
    }

    public function test_skip_and_omissions(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity(['allowskip' => 1], ['single', 'single']);
        $session = session::start($instance, $cm, (int) $student->id);
        try {
            $session->skip(1);
            $this->fail('notcurrentslot expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('notcurrentslot', $e->errorcode);
        }
        $result = $session->skip(0);
        $this->assertFalse($result['finished']);
        $this->assertSame(1, $result['nextslot']);
        $this->assertSame([0], $session->get_skipped());
        $this->assertSame('skipped', $session->get_state()['slots'][0]['status']);
        $this->assertSame('current', $session->get_state()['slots'][1]['status']);

        $result = $session->submit(1, $this->correct($session, 1));
        $this->assertTrue($result['finished']);
        $summary = $result['summary'];
        $this->assertSame(1, $summary['submitted']);
        $this->assertSame(1, $summary['omitted']);
        $this->assertTrue($summary['hasomissions']);
        $this->assertTrue($summary['questions'][0]['skipped']);
        $record = $DB->get_record('missingphrase_attempt', ['id' => $session->get_id()]);
        $this->assertSame(session::STATE_FINISHED, $record->state);
        $this->assertSame(1, (int) $record->omitted);
        $this->assertSame(1, (int) $record->submitted);
        $this->assertFalse(session::has_submitted_all((int) $instance->id, (int) $student->id));
    }

    public function test_finish_is_idempotent_and_counts_omissions(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity([], ['single', 'multi', 'single']);
        $session = session::start($instance, $cm, (int) $student->id);
        $session->submit(0, $this->correct($session, 0));
        $session->save_draft(1, [], 0);

        $sink = $this->redirectEvents();
        $summary = $session->finish();
        $this->assertTrue($summary['finished']);
        $this->assertSame(3, $summary['total']);
        $this->assertSame(1, $summary['submitted']);
        $this->assertSame(2, $summary['omitted']);
        $record = $DB->get_record('missingphrase_attempt', ['id' => $session->get_id()]);
        $this->assertSame(2, (int) $record->omitted);
        $this->assertSame(3, (int) $record->currentslot);
        $this->assertEqualsWithDelta(3.0, (float) $record->sumweight, 1e-9);
        $this->assertSame(0, $DB->count_records('missingphrase_draft', ['attemptid' => $session->get_id()]));

        $again = session::get($session->get_id())->finish();
        $this->assertSame($summary, $again);
        $this->assertEquals($record, $DB->get_record('missingphrase_attempt', ['id' => $session->get_id()]));
        $finished = array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \mod_missingphrase\event\session_finished
        );
        $sink->close();
        $this->assertCount(1, $finished);

        // A finished session takes no more answers.
        try {
            $session->submit(1, $this->correct($session, 1));
            $this->fail('attemptfinished expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('attemptfinished', $e->errorcode);
        }
    }

    public function test_attempt_limit_applies_only_when_graded(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity(['maxattempts' => 1], ['single']);
        $this->assertNull(session::attempts_left($instance, (int) $student->id));
        foreach ([1, 2, 3] as $expected) {
            $session = session::start($instance, $cm, (int) $student->id, session::TYPE_FULL, true);
            $this->assertSame($expected, (int) $session->get_record()->attemptnum);
        }
        $this->assertTrue(session::can_start_full($instance, (int) $student->id));
    }

    public function test_attempt_limit_counts_attempts_in_progress(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity(['grade' => 10, 'maxattempts' => 2], ['single', 'single']);
        $userid = (int) $student->id;
        $first = session::start($instance, $cm, $userid);
        $this->assertSame(1, session::attempts_left($instance, $userid));

        // A new attempt finishes the one in progress first (with omissions), so the limit cannot be dodged.
        $second = session::start($instance, $cm, $userid, session::TYPE_FULL, true);
        $this->assertNotSame($first->get_id(), $second->get_id());
        $old = $DB->get_record('missingphrase_attempt', ['id' => $first->get_id()]);
        $this->assertSame(session::STATE_FINISHED, $old->state);
        $this->assertSame(2, (int) $old->omitted);
        $this->assertSame(0, session::attempts_left($instance, $userid));
        $this->assertFalse(session::can_start_full($instance, $userid));

        // Resuming is still allowed; a third attempt is not, and asking for one leaves the attempt in progress alone.
        $this->assertSame($second->get_id(), session::start($instance, $cm, $userid)->get_id());
        try {
            session::start($instance, $cm, $userid, session::TYPE_FULL, true);
            $this->fail('nomoreattempts expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('nomoreattempts', $e->errorcode);
        }
        $this->assertSame(2, session::count_full_attempts((int) $instance->id, $userid));
        $this->assertSame(
            session::STATE_INPROGRESS,
            $DB->get_field('missingphrase_attempt', 'state', ['id' => $second->get_id()])
        );
    }

    /**
     * Scoring rules: [scoring, expected grade out of 10].
     *
     * @return array
     */
    public static function scoring_provider(): array {
        return [
            'whole sentence' => [instance_settings::SCORING_WHOLE, 5.0],
            'partial credit' => [instance_settings::SCORING_PARTIAL, 10 * (1 + 1 / 3) / 2],
        ];
    }

    /**
     * Grade = maximum x earned / available weight; whole-sentence vs partial credit.
     *
     * @param int $scoring scoring rule
     * @param float $expected expected grade
     * @return void
     */
    #[DataProvider('scoring_provider')]
    public function test_grade_whole_and_partial(int $scoring, float $expected): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , , $student] = $this->setup_activity(['grade' => 10, 'scoring' => $scoring]);
        $session = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
            'answers' => ['001' => 'correct', '002' => 'g1:toa|g2:ki|g3:haere']]);
        $this->assertTrue($session->is_finished());
        $record = $DB->get_record('missingphrase_attempt', ['id' => $session->get_id()]);
        $this->assertSame(1, (int) $record->graded);
        $this->assertSame($scoring, (int) $record->scoring);
        $this->assertEqualsWithDelta($expected, $session->get_summary()['grade'], 0.01);
        $this->assertEqualsWithDelta($expected, $this->gradebook_grade($course, $instance, (int) $student->id), 0.001);
        $grades = session::get_user_grades($instance, (int) $student->id);
        $this->assertEqualsWithDelta($expected, $grades[$student->id]->rawgrade, 1e-6);
    }

    /**
     * Grade methods over attempts scoring 1/3, 1 and 0 (partial credit, one three-gap question).
     *
     * @return array
     */
    public static function grademethod_provider(): array {
        return [
            'highest' => [instance_settings::GRADE_HIGHEST, 10.0],
            'first' => [instance_settings::GRADE_FIRST, 10 / 3],
            'latest' => [instance_settings::GRADE_LATEST, 0.0],
            'mean' => [instance_settings::GRADE_MEAN, 40 / 9],
        ];
    }

    /**
     * The configured aggregation is what reaches the gradebook.
     *
     * @param int $method grade method
     * @param float $expected expected grade
     * @return void
     */
    #[DataProvider('grademethod_provider')]
    public function test_grade_aggregation(int $method, float $expected): void {
        $this->resetAfterTest();
        [$course, $instance, , , $student] = $this->setup_activity(
            ['grade' => 10, 'scoring' => instance_settings::SCORING_PARTIAL, 'grademethod' => $method],
            ['multi']
        );
        foreach (['g1:toa|g2:ki|g3:haere', 'correct', 'g1:toa|g2:haere|g3:ki'] as $answer) {
            $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
                'answers' => ['001' => $answer]]);
        }
        $this->assertEqualsWithDelta($expected, $this->gradebook_grade($course, $instance, (int) $student->id), 0.001);
        $this->assertEqualsWithDelta(
            $expected,
            session::get_user_grades($instance, (int) $student->id)[$student->id]->rawgrade,
            1e-6
        );
    }

    public function test_revision_sessions_and_attempts_in_progress_never_change_the_grade(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , , $student] = $this->setup_activity(['grade' => 10]);
        $userid = (int) $student->id;
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'correct', '002' => 'g1:toa|g2:ki|g3:haere']]);
        $this->assertEqualsWithDelta(5.0, $this->gradebook_grade($course, $instance, $userid), 0.001);

        // Targeted revision, all correct: ungraded.
        $revision = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'sessiontype' => session::TYPE_REVISION, 'answers' => ['002' => 'correct']]);
        $this->assertTrue($revision->is_finished());
        $this->assertSame(0, (int) $revision->get_record()->graded);
        $this->assertFalse($revision->get_summary()['graded']);
        $this->assertEqualsWithDelta(5.0, $this->gradebook_grade($course, $instance, $userid), 0.001);
        $this->assertEqualsWithDelta(5.0, session::get_user_grades($instance, $userid)[$userid]->rawgrade, 1e-6);

        // A new full attempt in progress, so far all correct: the published grade stays.
        $inprogress = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'correct']]);
        $this->assertFalse($inprogress->is_finished());
        $this->assertEqualsWithDelta(5.0, $this->gradebook_grade($course, $instance, $userid), 0.001);
        $this->assertSame(3, $DB->count_records('missingphrase_attempt', ['userid' => $userid]));
    }

    public function test_ungraded_activity_has_no_grade_item(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , , $student] = $this->setup_activity();
        $session = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
            'answers' => ['001' => 'correct', '002' => 'correct']]);
        $this->assertTrue($session->is_finished());
        $this->assertSame(0, (int) $session->get_record()->graded);
        $summary = $session->get_summary();
        $this->assertFalse($summary['graded']);
        $this->assertNull($summary['grade']);
        $this->assertSame(2, $summary['fullycorrect']);
        $this->assertFalse($DB->record_exists('grade_items', ['itemmodule' => 'missingphrase', 'iteminstance' => $instance->id]));
    }

    public function test_first_exposure(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , $context, $student, $questions] = $this->setup_activity([], ['single', 'multi']);
        $userid = (int) $student->id;
        $exposure = function (int $attemptid, int $questionid) use ($DB): int {
            return (int) $DB->get_field(
                'missingphrase_response',
                'firstexposure',
                ['attemptid' => $attemptid, 'questionid' => $questionid]
            );
        };
        $first = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'g1:hongi', '002' => 'correct']]);
        $this->assertSame(1, $exposure($first->get_id(), (int) $questions[0]->id));
        $this->assertSame(1, $exposure($first->get_id(), (int) $questions[1]->id));

        // Targeted revision never counts as first exposure.
        $revision = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'sessiontype' => session::TYPE_REVISION, 'answers' => ['001' => 'correct']]);
        $this->assertSame(0, $exposure($revision->get_id(), (int) $questions[0]->id));

        // A second full attempt on the same revisions: not first exposure.
        $second = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'correct', '002' => 'correct']]);
        $this->assertSame(0, $exposure($second->get_id(), (int) $questions[0]->id));

        // A new revision of question 001 is first exposure again; 002 is unchanged.
        $question = questions::get_question((int) $questions[0]->id);
        $spec = questions::get_spec($context, $question, questions::get_revision((int) $question->currentrevid));
        $spec->sentence = 'Ka haere au ki te {g1} āpōpō.';
        questions::save($context, $instance, $spec, (int) $question->id);
        $third = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'correct', '002' => 'correct']]);
        $this->assertSame(1, $exposure($third->get_id(), (int) $questions[0]->id));
        $this->assertSame(0, $exposure($third->get_id(), (int) $questions[1]->id));

        // Another learner's first exposure is their own.
        $other = $this->getDataGenerator()->create_user();
        $theirs = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $other->id,
            'answers' => ['001' => 'correct', '002' => 'correct']]);
        $this->assertSame(1, $exposure($theirs->get_id(), (int) $questions[1]->id));
    }

    public function test_revision_session_is_built_from_difficult_questions(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student, $questions] = $this->setup_activity([], ['single', 'multi', 'single']);
        $userid = (int) $student->id;
        try {
            session::start($instance, $cm, $userid, session::TYPE_REVISION);
            $this->fail('nodifficult expected without a finished full attempt');
        } catch (\moodle_exception $e) {
            $this->assertSame('nodifficult', $e->errorcode);
        }
        $full = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'correct', '002' => 'g1:toa|g2:ki|g3:haere', '003' => 'g1:hongi']]);
        $this->assertSame(
            [(int) $questions[1]->id, (int) $questions[2]->id],
            session::get_difficult_questionids($full->get_record())
        );
        $this->assertTrue($full->get_summary()['canrevise']);

        $revision = session::start($instance, $cm, $userid, session::TYPE_REVISION);
        $this->assertSame(session::TYPE_REVISION, $revision->get_type());
        $this->assertSame($full->get_id(), (int) $revision->get_record()->sourceattemptid);
        $this->assertSame(0, (int) $revision->get_record()->graded);
        $this->assertSame(
            [(int) $questions[1]->id, (int) $questions[2]->id],
            array_map(fn($item) => (int) $item['questionid'], $revision->get_layout())
        );
        // Revision sessions are numbered on their own.
        $this->assertSame(1, (int) $revision->get_record()->attemptnum);
        $this->assertSame(1, session::count_full_attempts((int) $instance->id, $userid, false));
    }

    public function test_revision_session_refusals(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity([], ['single']);
        $userid = (int) $student->id;
        $full = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'correct']]);
        $this->assertFalse($full->get_summary()['canrevise']);
        try {
            session::start($instance, $cm, $userid, session::TYPE_REVISION);
            $this->fail('nodifficult expected when everything was correct');
        } catch (\moodle_exception $e) {
            $this->assertSame('nodifficult', $e->errorcode);
        }

        $instance->revisionpractice = 0;
        try {
            session::start($instance, $cm, $userid, session::TYPE_REVISION);
            $this->fail('revisionoff expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('revisionoff', $e->errorcode);
        }
    }

    public function test_record_play(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student, $questions] = $this->setup_activity([], ['single', 'multi']);
        $session = session::start($instance, $cm, (int) $student->id);
        $qrevid = (int) $questions[0]->qrev->id;

        $this->assertTrue($session->record_play(0, 'prompt'));
        $this->assertTrue($session->record_play(0, 'prompt'));
        $prompt = $DB->get_records('missingphrase_play', ['attemptid' => $session->get_id(), 'audiorole' => 'prompt']);
        $this->assertCount(1, $prompt);
        $this->assertSame(2, (int) reset($prompt)->plays);
        $this->assertSame($qrevid, (int) reset($prompt)->qrevid);

        $this->assertTrue($session->record_play(0, 'tile', (int) $questions[0]->tiles['toa']->id));
        $this->assertSame('toa', $DB->get_field('missingphrase_play', 'tileid', ['attemptid' => $session->get_id(),
            'audiorole' => 'tile']));
        // A tile of another question, an unknown role and an unknown slot are not counted.
        $this->assertFalse($session->record_play(0, 'tile', (int) $questions[1]->tiles['toa']->id));
        $this->assertFalse($session->record_play(0, 'video'));
        $this->assertFalse($session->record_play(9, 'prompt'));

        // The complete recording counts only after the slot was submitted.
        $this->assertFalse($session->record_play(0, 'full'));
        $session->submit(0, $this->correct($session, 0));
        $this->assertTrue($session->record_play(0, 'full'));
        $this->assertSame(3, $DB->count_records('missingphrase_play', ['attemptid' => $session->get_id()]));
    }

    public function test_editing_a_question_in_use_makes_a_new_revision(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, $context, $student, $questions] = $this->setup_activity([], ['single', 'single']);
        $question = questions::get_question((int) $questions[0]->id);
        $oldrev = questions::get_revision((int) $question->currentrevid);

        // Not in use yet: saving replaces the revision (revision 1 again, a new row).
        $spec = questions::get_spec($context, $question, $oldrev);
        $spec->title = 'Before';
        questions::save($context, $instance, $spec, (int) $question->id);
        $this->assertFalse($DB->record_exists('missingphrase_qrev', ['id' => $oldrev->id]));
        $oldrev = questions::get_revision((int) questions::get_question((int) $question->id)->currentrevid);
        $this->assertSame(1, (int) $oldrev->revnum);

        $session = session::start($instance, $cm, (int) $student->id);
        $this->assertSame(1, (int) questions::get_revision((int) $oldrev->id)->inuse);
        $this->assertTrue(questions::has_learner_data((int) $question->id));

        $question = questions::get_question((int) $question->id);
        $spec = questions::get_spec($context, $question, questions::get_revision((int) $oldrev->id));
        $spec->title = 'After';
        $spec->answer = ['g1' => 'hongi'];
        questions::save($context, $instance, $spec, (int) $question->id);
        $question = questions::get_question((int) $question->id);
        $newrev = questions::get_revision((int) $question->currentrevid);
        $this->assertNotSame((int) $oldrev->id, (int) $newrev->id);
        $this->assertSame(2, (int) $newrev->revnum);
        $this->assertSame(0, (int) $newrev->inuse);
        $this->assertSame('Before', questions::get_revision((int) $oldrev->id)->title);
        $this->assertSame(['g1' => 'toa'], questions::get_answer(questions::get_revision((int) $oldrev->id)));
        // The new revision has its own copies of the recordings, so it stays playable.
        $this->assertTrue(questions::is_playable($context, $question));
        $this->assertSame(2, $DB->count_records('missingphrase_tile', ['qrevid' => $newrev->id]));

        // The running session keeps the revision it started with, and is scored against it.
        $session = session::get($session->get_id());
        $this->assertSame((int) $oldrev->id, (int) $session->get_layout()[0]['qrevid']);
        $this->assertSame('Before', $session->get_slot_data(0)['question']['title']);
        $result = $session->submit(0, $this->answer($session, 0, 'g1:toa'));
        $this->assertTrue($result['feedback']['fullycorrect']);
        $this->assertSame((int) $oldrev->id, (int) $session->get_response(0)->qrevid);

        // A new session uses the new revision.
        $new = session::start($instance, $cm, (int) $student->id, session::TYPE_FULL, true);
        $this->assertSame((int) $newrev->id, (int) $new->get_layout()[0]['qrevid']);
    }

    /**
     * Two tiles with the same label (a word needed twice) are interchangeable in a submission: the learner cannot tell
     * them apart.
     *
     * Depends on the Lifecycle request "identical labels are interchangeable" (questions::evaluate() passing
     * questions::get_equivalent_tiles() to the evaluator).
     *
     * @return void
     */
    public function test_identical_labels_are_interchangeable(): void {
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity([], []);
        $this->modgen()->create_question([
            'missingphraseid' => $instance->id,
            'sentence' => 'I {g1} au {g2} te kura, {g3} te toa.',
            'tiles' => [['ki1', 'ki'], ['ki2', 'ki'], ['haere', 'haere'], ['hongi', 'hongi']],
            'answer' => 'g1:haere|g2:ki1|g3:ki2',
        ]);
        $session = session::start($instance, $cm, (int) $student->id);
        $result = $session->submit(0, $this->answer($session, 0, 'g1:haere|g2:ki2|g3:ki1'));
        $this->assertTrue($result['feedback']['fullycorrect']);
        $this->assertSame(3, $result['feedback']['correctgaps']);
        $this->assertSame('I haere au ki te kura, ki te toa.', $result['feedback']['submittedsentence']);
    }

    /**
     * A distractor that shows the same text as the correct tile but carries another recording is a different tile: it
     * is marked wrong. Tiles are interchangeable only with the same label AND the same recording.
     *
     * @return void
     */
    public function test_same_label_distractor_with_another_recording_is_wrong(): void {
        $this->resetAfterTest();
        [, $instance, $cm, $context, $student] = $this->setup_activity([], []);
        $question = $this->modgen()->create_question([
            'missingphraseid' => $instance->id,
            'sentence' => 'Ka haere au ki te {g1} ānaianei.',
            'tiles' => [['toa', 'toa'], ['toa2', 'toa'], ['hongi', 'hongi']],
            'answer' => 'g1:toa',
        ]);
        // The distractor "toa2" gets a recording of its own (another word that is written the same).
        $fs = get_file_storage();
        $file = media::get_file($context, media::AREA_TILE, (int) $question->tiles['toa2']->id);
        $record = [
            'contextid' => $file->get_contextid(),
            'component' => $file->get_component(),
            'filearea' => $file->get_filearea(),
            'itemid' => $file->get_itemid(),
            'filepath' => $file->get_filepath(),
            'filename' => $file->get_filename(),
        ];
        $file->delete();
        $fs->create_file_from_string($record, $this->modgen()->get_mp3() . 'another recording');

        $equivalent = questions::get_equivalent_tiles((int) $question->qrev->id);
        $this->assertSame('toa', $equivalent['toa']);
        $this->assertSame('toa2', $equivalent['toa2']);

        $session = session::start($instance, $cm, (int) $student->id);
        $result = $session->submit(0, $this->answer($session, 0, 'g1:toa2'));
        $this->assertFalse($result['feedback']['fullycorrect']);
        $this->assertSame(0, $result['feedback']['correctgaps']);
    }

    /**
     * Attempt numbers continue from the highest one, also after an attempt was deleted, and the database refuses a
     * second attempt with the same number.
     *
     * @return void
     */
    public function test_attempt_numbers_come_from_the_highest(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $student] = $this->setup_activity([], ['single']);
        $userid = (int) $student->id;
        $first = session::start($instance, $cm, $userid);
        $second = session::start($instance, $cm, $userid, session::TYPE_FULL, true);
        $this->assertSame(2, (int) $second->get_record()->attemptnum);
        session::delete_attempts([$first->get_id()]);
        $third = session::start($instance, $cm, $userid, session::TYPE_FULL, true);
        $this->assertSame(3, (int) $third->get_record()->attemptnum);

        $copy = $third->get_record();
        unset($copy->id);
        $this->expectException(\dml_write_exception::class);
        $DB->insert_record('missingphrase_attempt', $copy);
    }

    /**
     * Attempts made while the activity was not graded are not assessed: they do not use up the attempt limit set later
     * and never feed the grade.
     *
     * @return void
     */
    public function test_attempts_made_while_ungraded_are_not_assessed(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, , $student] = $this->setup_activity(['grade' => 0, 'maxattempts' => 1], ['single']);
        $userid = (int) $student->id;
        $practice = session::start($instance, $cm, $userid);
        $practice->submit(0, $this->correct($practice, 0));
        $this->assertSame(0, (int) session::get($practice->get_id())->get_record()->graded);

        // Grading is switched on afterwards with one attempt allowed: the practice attempt does not use it up.
        $instance->grade = 10;
        $DB->update_record('missingphrase', (object) ['id' => $instance->id, 'grade' => 10]);
        missingphrase_grade_item_update($instance);
        $this->assertSame(0, session::count_full_attempts((int) $instance->id, $userid));
        $this->assertSame(1, session::count_full_attempts((int) $instance->id, $userid, false));
        $this->assertSame(1, session::attempts_left($instance, $userid));
        $this->assertSame([], session::get_user_grades($instance, $userid));

        $assessed = session::start($instance, $cm, $userid, session::TYPE_FULL, true);
        $this->assertSame(1, (int) $assessed->get_record()->graded);
        $this->assertSame(2, (int) $assessed->get_record()->attemptnum);
        $assessed->submit(0, $this->answer($assessed, 0, 'g1:hongi'));
        $this->assertSame(0, session::attempts_left($instance, $userid));
        // Only the assessed (wrong) attempt counts: the correct practice attempt does not lift the grade.
        $this->assertEqualsWithDelta(0.0, (float) session::get_user_grades($instance, $userid)[$userid]->rawgrade, 1e-9);
        $this->assertEqualsWithDelta(0.0, $this->gradebook_grade($course, $instance, $userid), 1e-9);
    }

    /**
     * A finish that did not happen (the grade push failed and was rolled back) is completed by the next get_state(),
     * with the grade.
     *
     * @return void
     */
    public function test_an_unfinished_last_slot_is_finished_on_the_next_read(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, , $student] = $this->setup_activity(['grade' => 10], ['single']);
        $userid = (int) $student->id;
        $session = session::start($instance, $cm, $userid);
        $session->submit(0, $this->correct($session, 0));
        // What a rolled-back finish leaves: every slot answered, still in progress, no grade.
        $DB->update_record('missingphrase_attempt', (object) ['id' => $session->get_id(), 'state' => session::STATE_INPROGRESS,
            'timefinish' => 0]);
        $grades = \grade_grade::fetch_all(['itemid' => \grade_item::fetch(['iteminstance' => $instance->id,
            'itemmodule' => 'missingphrase'])->id]) ?: [];
        foreach ($grades as $grade) {
            $grade->delete();
        }
        $this->assertNull($this->gradebook_grade($course, $instance, $userid));

        $state = session::get($session->get_id())->get_state();
        $this->assertTrue($state['finished']);
        $this->assertSame(session::STATE_FINISHED, $DB->get_field(
            'missingphrase_attempt',
            'state',
            ['id' => $session->get_id()]
        ));
        $this->assertEqualsWithDelta(10.0, $this->gradebook_grade($course, $instance, $userid), 1e-9);
    }

    /**
     * The cleanup task closes sessions idle for longer than the setting as abandoned: answers kept, drafts dropped,
     * never graded, no completion; recent sessions and the setting 0 leave sessions alone.
     *
     * @return void
     */
    public function test_cleanup_task_abandons_idle_sessions(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, , $student] = $this->setup_activity(['grade' => 10], ['single', 'single']);
        $userid = (int) $student->id;
        $old = session::start($instance, $cm, $userid);
        $old->submit(0, $this->correct($old, 0));
        $old->save_draft(1, $this->correct($old, 1), 0);
        $DB->set_field('missingphrase_attempt', 'timemodified', time() - 40 * DAYSECS, ['id' => $old->get_id()]);
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $recent = session::start($instance, $cm, (int) $other->id);

        $task = new \mod_missingphrase\task\cleanup_sessions();
        set_config('sessionexpirydays', 0, 'mod_missingphrase');
        ob_start();
        $task->execute();
        set_config('sessionexpirydays', 30, 'mod_missingphrase');
        $task->execute();
        ob_end_clean();

        $record = $DB->get_record('missingphrase_attempt', ['id' => $old->get_id()]);
        $this->assertSame(session::STATE_ABANDONED, $record->state);
        $this->assertSame(1, (int) $record->submitted);
        $this->assertSame(1, (int) $record->omitted);
        $this->assertSame(1, $DB->count_records('missingphrase_response', ['attemptid' => $old->get_id()]));
        $this->assertSame(0, $DB->count_records('missingphrase_draft', ['attemptid' => $old->get_id()]));
        $this->assertTrue(session::get($old->get_id())->is_finished());
        $this->assertSame([], session::get_user_grades($instance, $userid));
        $this->assertNull($this->gradebook_grade($course, $instance, $userid));
        $this->assertFalse(session::has_submitted_all((int) $instance->id, $userid));
        $this->assertSame(session::STATE_INPROGRESS, $DB->get_field(
            'missingphrase_attempt',
            'state',
            ['id' => $recent->get_id()]
        ));
        // An abandoned attempt still used up an assessed attempt, and a new start is a new session.
        $this->assertSame(1, session::count_full_attempts((int) $instance->id, $userid));
        $this->assertNotSame($old->get_id(), session::start($instance, $cm, $userid)->get_id());
    }
}
