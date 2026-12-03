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

namespace mod_missingphrase\external;

use core_external\external_api;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The player's external functions: start and resume, ownership, capabilities, idempotent submission, drafts,
 * slot access, skipping, play counts, the summary, tile tokens and the teacher preview.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\external\player_api
 */
#[CoversClass(player_api::class)]
#[CoversClass(start_session::class)]
#[CoversClass(get_slot::class)]
#[CoversClass(save_draft::class)]
#[CoversClass(submit_answer::class)]
#[CoversClass(skip_question::class)]
#[CoversClass(get_summary::class)]
#[CoversClass(record_play::class)]
#[CoversClass(preview_question::class)]
#[CoversClass(preview_submit::class)]
final class player_external_test extends \advanced_testcase {
    /**
     * A course with an activity (fixed order) holding a single-gap and a two-gap question, and a student.
     *
     * @param array $settings instance settings
     * @return array [course, instance, q1, q2, student]
     */
    private function setup_activity(array $settings = []): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['summary' => '']);
        $instance = $generator->create_module(
            'missingphrase',
            ['course' => $course->id, 'shufflequestions' => 0, 'shuffletiles' => 0] + $settings
        );
        /** @var \mod_missingphrase_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_missingphrase');
        $q1 = $modgen->create_question(['missingphraseid' => $instance->id, 'qid' => '001']);
        $q2 = $modgen->create_question([
            'missingphraseid' => $instance->id,
            'qid' => '002',
            'sentence' => 'Kei te {g1} {g2}.',
            'tiles' => ['pai', 'ahau', 'ngenge'],
            'answer' => 'g1:pai|g2:ahau',
        ]);
        $student = $generator->create_and_enrol($course, 'student');
        return [$course, $instance, $q1, $q2, $student];
    }

    /**
     * Start (or resume) through the external function.
     *
     * @param int $cmid course module id
     * @param int $type session type
     * @param bool $forcenew start a new session
     * @return array cleaned result
     */
    private function start(int $cmid, int $type = 0, bool $forcenew = false): array {
        return external_api::clean_returnvalue(
            start_session::execute_returns(),
            start_session::execute($cmid, $type, $forcenew)
        );
    }

    /**
     * Submit through the external function.
     *
     * @param int $attemptid session id
     * @param int $slot slot
     * @param array $answer gapid => tile token
     * @param string $key request key
     * @return array cleaned result
     */
    private function submit(int $attemptid, int $slot, array $answer, string $key = ''): array {
        return external_api::clean_returnvalue(
            submit_answer::execute_returns(),
            submit_answer::execute($attemptid, $slot, json_encode($answer), $key)
        );
    }

    /**
     * The browser token of a tile in an unshuffled session or a preview: its 1-based authored position.
     *
     * @param \stdClass $question generated question (tiles in authored order)
     * @param string $tileid stable tile id
     * @return int
     */
    private function tok(\stdClass $question, string $tileid): int {
        return array_search($tileid, array_map('strval', array_keys($question->tiles)), true) + 1;
    }

    /**
     * Starting returns the first question; starting again resumes; forcenew starts another and finishes the first.
     *
     * @return void
     */
    public function test_start_and_resume(): void {
        $this->resetAfterTest();
        [, $instance, $q1, , $student] = $this->setup_activity();
        $this->setUser($student);

        $first = $this->start((int) $instance->cmid);
        $this->assertFalse($first['state']['finished']);
        $this->assertSame(2, $first['state']['slotcount']);
        $this->assertSame(0, $first['state']['position']);
        $this->assertSame(0, $first['slotdata']['slot']);
        $this->assertFalse($first['slotdata']['submitted']);
        $this->assertNull($first['slotdata']['feedback']);
        $this->assertSame((int) $q1->qrev->id, $first['slotdata']['question']['qrevid']);
        $this->assertNull($first['summary']);

        $again = $this->start((int) $instance->cmid);
        $this->assertSame($first['state']['attemptid'], $again['state']['attemptid']);

        $new = $this->start((int) $instance->cmid, 0, true);
        $this->assertNotSame($first['state']['attemptid'], $new['state']['attemptid']);
        $old = \mod_missingphrase\local\session::get($first['state']['attemptid']);
        $this->assertTrue($old->is_finished());
    }

    /**
     * Another learner's session cannot be read or changed.
     *
     * @return void
     */
    public function test_other_users_session_refused(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $q1, , $student] = $this->setup_activity();
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $attemptid = $this->start((int) $instance->cmid)['state']['attemptid'];
        $answer = json_encode(['g1' => $this->tok($q1, 'toa')]);

        $this->setUser($other);
        $calls = [
            'get_slot' => fn() => get_slot::execute($attemptid, 0),
            'save_draft' => fn() => save_draft::execute($attemptid, 0, $answer, 0),
            'submit_answer' => fn() => submit_answer::execute($attemptid, 0, $answer, 'k1'),
            'skip_question' => fn() => skip_question::execute($attemptid, 0),
            'get_summary' => fn() => get_summary::execute($attemptid, true),
            'record_play' => fn() => record_play::execute($attemptid, 0, 'prompt', 0),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail($name . ' should be refused');
            } catch (\moodle_exception $e) {
                $this->assertSame('errornotyoursession', $e->errorcode, $name);
            }
        }
        $this->assertSame(0, $DB->count_records('missingphrase_response'));
        $this->assertSame(0, $DB->count_records('missingphrase_draft'));
    }

    /**
     * A user without the attempt capability (a non-editing teacher) cannot start a session.
     *
     * @return void
     */
    public function test_capability_refused(): void {
        $this->resetAfterTest();
        [$course, $instance] = $this->setup_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);
        $this->expectException(\required_capability_exception::class);
        start_session::execute((int) $instance->cmid, 0, false);
    }

    /**
     * Someone who manages the questions (an editing teacher) previews instead: no session, so no grade or completion.
     *
     * @return void
     */
    public function test_question_manager_cannot_start_a_session(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance] = $this->setup_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        try {
            start_session::execute((int) $instance->cmid, 0, false);
            $this->fail('A question manager started a session.');
        } catch (\required_capability_exception $e) {
            $this->assertSame(0, $DB->count_records('missingphrase_attempt'));
        }
    }

    /**
     * Tiles reach the browser as tokens 1..n, and their recordings by attempt, slot and token: no tile row id, so the
     * authored order cannot be read from the payload. Another user cannot fetch a session's tile recording.
     *
     * @return void
     */
    public function test_tiles_are_tokens_not_row_ids(): void {
        $this->resetAfterTest();
        [$course, $instance, , $q2, $student] = $this->setup_activity(['shuffletiles' => 1]);
        $this->setUser($student);
        $start = $this->start((int) $instance->cmid);
        $attemptid = $start['state']['attemptid'];
        $this->submit($attemptid, 0, ['g1' => 1]);
        $slot = external_api::clean_returnvalue(get_slot::execute_returns(), get_slot::execute($attemptid, 1));
        $tiles = $slot['slotdata']['question']['tiles'];
        $this->assertSame([1, 2, 3], array_column($tiles, 'id'));
        $rowids = array_map(fn($t) => (int) $t->id, $q2->tiles);
        foreach ($tiles as $index => $tile) {
            $this->assertStringContainsString(
                '/mod_missingphrase/tileaudio/' . $attemptid . '/1/' . ($index + 1) . '/',
                $tile['audiourl']
            );
            foreach ($rowids as $rowid) {
                $this->assertStringNotContainsString('/tile/' . $rowid . '/', $tile['audiourl']);
            }
        }

        // The token maps to the tile row of the session's frozen order, for the owner only.
        $session = \mod_missingphrase\local\session::get($attemptid);
        $order = $session->get_tileorder(1);
        $cm = get_coursemodule_from_instance('missingphrase', $instance->id);
        require_once(__DIR__ . '/../../lib.php');
        foreach ([1, 2, 3] as $token) {
            $this->assertSame($order[$token - 1], missingphrase_session_tile_row(
                $cm,
                $attemptid,
                1,
                $token,
                (int) $student->id
            ));
        }
        $this->assertSame(0, missingphrase_session_tile_row($cm, $attemptid, 1, 4, (int) $student->id));
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->assertSame(0, missingphrase_session_tile_row($cm, $attemptid, 1, 1, (int) $other->id));

        // A token outside the slot's tiles is refused.
        try {
            submit_answer::execute($attemptid, 1, '{"g1": 9, "g2": 1}', '');
            $this->fail('An unknown token was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorbadanswer', $e->errorcode);
        }
    }

    /**
     * A repeated submission returns the stored result (repeated = true) and stores no second response, even with a
     * different answer.
     *
     * @return void
     */
    public function test_submit_is_idempotent(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $q1, , $student] = $this->setup_activity();
        $this->setUser($student);
        $attemptid = $this->start((int) $instance->cmid)['state']['attemptid'];

        $first = $this->submit($attemptid, 0, ['g1' => $this->tok($q1, 'toa')], 'key1');
        $this->assertFalse($first['repeated']);
        $this->assertTrue($first['feedback']['fullycorrect']);
        $this->assertSame('Ka haere au ki te toa ānaianei.', $first['feedback']['modelsentence']);
        $this->assertSame(1, $first['nextslot']);
        $this->assertSame(1, $first['nextslotdata']['slot']);

        $again = $this->submit($attemptid, 0, ['g1' => $this->tok($q1, 'toa')], 'key1');
        $this->assertTrue($again['repeated']);
        $this->assertSame($first['feedback'], $again['feedback']);

        $different = $this->submit($attemptid, 0, ['g1' => $this->tok($q1, 'hongi')], 'key2');
        $this->assertTrue($different['repeated']);
        $this->assertTrue($different['feedback']['fullycorrect']);

        $this->assertSame(1, $DB->count_records('missingphrase_response', ['attemptid' => $attemptid]));
        $this->assertSame('key1', $DB->get_field('missingphrase_response', 'requestkey', ['attemptid' => $attemptid]));
    }

    /**
     * A wrong order is not fully correct; the last submission finishes the session and returns the summary.
     *
     * @return void
     */
    public function test_wrong_order_and_finish(): void {
        $this->resetAfterTest();
        [, $instance, $q1, $q2, $student] = $this->setup_activity();
        $this->setUser($student);
        $attemptid = $this->start((int) $instance->cmid)['state']['attemptid'];
        $this->submit($attemptid, 0, ['g1' => $this->tok($q1, 'toa')]);
        $result = $this->submit($attemptid, 1, [
            'g1' => $this->tok($q2, 'ahau'),
            'g2' => $this->tok($q2, 'pai'),
        ]);
        $this->assertFalse($result['feedback']['fullycorrect']);
        $this->assertSame(0, $result['feedback']['correctgaps']);
        $this->assertTrue($result['finished']);
        $this->assertNull($result['nextslot']);
        $this->assertNull($result['nextslotdata']);
        $this->assertSame(2, $result['summary']['submitted']);
        $this->assertSame(1, $result['summary']['fullycorrect']);
        $this->assertTrue($result['summary']['canrevise']);

        $summary = external_api::clean_returnvalue(
            get_summary::execute_returns(),
            get_summary::execute($attemptid, false)
        );
        $this->assertSame(1, $summary['summary']['fullycorrect']);
    }

    /**
     * An incomplete answer and malformed JSON are refused and store nothing.
     *
     * @return void
     */
    public function test_incomplete_and_malformed_answers_refused(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , , $student] = $this->setup_activity(['shufflequestions' => 0]);
        $this->setUser($student);
        $attemptid = $this->start((int) $instance->cmid)['state']['attemptid'];
        $cases = [
            '{"g1": 0}' => 'errorincomplete',
            'not json' => 'errorbadanswer',
            '{"g1": "x"}' => 'errorbadanswer',
            '{"zz": 5}' => 'errorbadanswer',
        ];
        foreach ($cases as $json => $code) {
            try {
                submit_answer::execute($attemptid, 0, $json, '');
                $this->fail('accepted ' . $json);
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode, $json);
            }
        }
        $this->assertSame(0, $DB->count_records('missingphrase_response'));
    }

    /**
     * A draft with an older revision than the stored one is refused and leaves the stored draft unchanged.
     *
     * @return void
     */
    public function test_stale_draft_refused(): void {
        $this->resetAfterTest();
        [, $instance, $q1, , $student] = $this->setup_activity();
        $this->setUser($student);
        $attemptid = $this->start((int) $instance->cmid)['state']['attemptid'];
        $hongi = $this->tok($q1, 'hongi');
        $toa = $this->tok($q1, 'toa');

        $first = external_api::clean_returnvalue(
            save_draft::execute_returns(),
            save_draft::execute($attemptid, 0, json_encode(['g1' => $hongi]), 0)
        );
        $this->assertTrue($first['saved']);
        $this->assertSame(1, $first['draftrev']);

        $second = external_api::clean_returnvalue(
            save_draft::execute_returns(),
            save_draft::execute($attemptid, 0, json_encode(['g1' => $toa]), 1)
        );
        $this->assertTrue($second['saved']);
        $this->assertSame(2, $second['draftrev']);

        $stale = external_api::clean_returnvalue(
            save_draft::execute_returns(),
            save_draft::execute($attemptid, 0, json_encode(['g1' => $hongi]), 1)
        );
        $this->assertFalse($stale['saved']);
        $this->assertSame(2, $stale['draftrev']);
        $this->assertSame([['gapid' => 'g1', 'tileid' => $toa]], $stale['answer']);

        // The draft is restored on resume.
        $resumed = $this->start((int) $instance->cmid);
        $this->assertSame([['gapid' => 'g1', 'tileid' => $toa]], $resumed['slotdata']['draft']);
        $this->assertSame(2, $resumed['slotdata']['draftrev']);

        // After submission a draft save changes nothing.
        $this->submit($attemptid, 0, ['g1' => $toa]);
        $late = external_api::clean_returnvalue(
            save_draft::execute_returns(),
            save_draft::execute($attemptid, 0, json_encode(['g1' => $hongi]), 5)
        );
        $this->assertFalse($late['saved']);
    }

    /**
     * A slot after the current position cannot be fetched; a submitted one comes back read-only with its feedback.
     *
     * @return void
     */
    public function test_future_slot_refused(): void {
        $this->resetAfterTest();
        [, $instance, $q1, , $student] = $this->setup_activity();
        $this->setUser($student);
        $attemptid = $this->start((int) $instance->cmid)['state']['attemptid'];
        try {
            get_slot::execute($attemptid, 1);
            $this->fail('future slot returned');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorslotnotavailable', $e->errorcode);
        }
        $this->submit($attemptid, 0, ['g1' => $this->tok($q1, 'hongi')]);

        $past = external_api::clean_returnvalue(get_slot::execute_returns(), get_slot::execute($attemptid, 0));
        $this->assertTrue($past['slotdata']['submitted']);
        $this->assertFalse($past['slotdata']['feedback']['fullycorrect']);
        $this->assertSame('Ka haere au ki te hongi ānaianei.', $past['slotdata']['feedback']['submittedsentence']);

        $now = external_api::clean_returnvalue(get_slot::execute_returns(), get_slot::execute($attemptid, 1));
        $this->assertFalse($now['slotdata']['submitted']);

        $this->expectException(\moodle_exception::class);
        get_slot::execute($attemptid, 5);
    }

    /**
     * Skipping is refused unless allowed; when allowed, the skipped question stays unanswered.
     *
     * @return void
     */
    public function test_skip(): void {
        $this->resetAfterTest();
        [, $instance, , , $student] = $this->setup_activity();
        $this->setUser($student);
        $attemptid = $this->start((int) $instance->cmid)['state']['attemptid'];
        try {
            skip_question::execute($attemptid, 0);
            $this->fail('skip allowed');
        } catch (\moodle_exception $e) {
            $this->assertSame('skipnotallowed', $e->errorcode);
        }

        [, $instance2, , , $student2] = $this->setup_activity(['allowskip' => 1]);
        $this->setUser($student2);
        $attemptid2 = $this->start((int) $instance2->cmid)['state']['attemptid'];
        $result = external_api::clean_returnvalue(
            skip_question::execute_returns(),
            skip_question::execute($attemptid2, 0)
        );
        $this->assertFalse($result['finished']);
        $this->assertSame(1, $result['nextslot']);
        $this->assertSame('skipped', $result['state']['slots'][0]['status']);
        $result = external_api::clean_returnvalue(
            skip_question::execute_returns(),
            skip_question::execute($attemptid2, 1)
        );
        $this->assertTrue($result['finished']);
        $this->assertSame(2, $result['summary']['omitted']);
    }

    /**
     * Playback counts: prompt and tile plays are counted; the complete recording only after submission.
     *
     * @return void
     */
    public function test_record_play(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $q1, , $student] = $this->setup_activity();
        $this->setUser($student);
        $attemptid = $this->start((int) $instance->cmid)['state']['attemptid'];
        $this->assertTrue(record_play::execute($attemptid, 0, 'prompt', 0)['recorded']);
        $this->assertTrue(record_play::execute($attemptid, 0, 'prompt', 0)['recorded']);
        $this->assertTrue(record_play::execute($attemptid, 0, 'tile', $this->tok($q1, 'toa'))['recorded']);
        $this->assertFalse(record_play::execute($attemptid, 0, 'full', 0)['recorded']);
        $this->assertFalse(record_play::execute($attemptid, 0, 'bogus', 0)['recorded']);
        $this->assertFalse(record_play::execute($attemptid, 9, 'prompt', 0)['recorded']);
        $this->submit($attemptid, 0, ['g1' => $this->tok($q1, 'toa')]);
        $this->assertTrue(record_play::execute($attemptid, 0, 'full', 0)['recorded']);

        $prompt = $DB->get_record('missingphrase_play', ['attemptid' => $attemptid, 'audiorole' => 'prompt']);
        $this->assertSame(2, (int) $prompt->plays);
        $this->assertSame(3, $DB->count_records('missingphrase_play', ['attemptid' => $attemptid]));
    }

    /**
     * The teacher preview marks an answer and stores nothing; learners cannot use it.
     *
     * @return void
     */
    public function test_preview_stores_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $q1, $q2, $student] = $this->setup_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $preview = external_api::clean_returnvalue(
            preview_question::execute_returns(),
            preview_question::execute((int) $instance->cmid, (int) $q2->id)
        );
        $this->assertSame((int) $q2->qrev->id, $preview['question']['qrevid']);
        $this->assertCount(3, $preview['question']['tiles']);

        $result = external_api::clean_returnvalue(
            preview_submit::execute_returns(),
            preview_submit::execute((int) $instance->cmid, (int) $q2->id, (int) $q2->qrev->id, json_encode([
                'g1' => $this->tok($q2, 'pai'),
                'g2' => $this->tok($q2, 'ahau'),
            ]))
        );
        $this->assertTrue($result['feedback']['fullycorrect']);
        $this->assertSame('Kei te pai ahau.', $result['feedback']['modelsentence']);
        $this->assertNotSame('', $result['feedback']['fullurl']);

        $tables = [
            'missingphrase_attempt',
            'missingphrase_response',
            'missingphrase_respgap',
            'missingphrase_draft',
            'missingphrase_play',
        ];
        foreach ($tables as $table) {
            $this->assertSame(0, $DB->count_records($table), $table);
        }
        $this->assertSame(0, (int) $DB->get_field('missingphrase_qrev', 'inuse', ['id' => $q2->qrev->id]));

        // A revision of another question is refused.
        try {
            preview_submit::execute((int) $instance->cmid, (int) $q2->id, (int) $q1->qrev->id, '{"g1": 1}');
            $this->fail('foreign revision accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorquestionnotinactivity', $e->errorcode);
        }

        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        preview_question::execute((int) $instance->cmid, (int) $q1->id);
    }
}
