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
 * Walks whole sessions through the web service layer and checks that nothing returned before a question is
 * submitted carries its answer, its model sentence or its complete recording.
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
#[CoversClass(preview_question::class)]
final class answer_secrecy_test extends \advanced_testcase {
    /** @var array qid => model sentence */
    private array $models = [];

    /**
     * A course with three questions (fixed order) and a student.
     *
     * @param array $settings instance settings
     * @return array [course, instance, questions keyed by qid, student]
     */
    private function setup_activity(array $settings = []): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['summary' => '']);
        $instance = $generator->create_module(
            'missingphrase',
            ['course' => $course->id, 'shufflequestions' => 0, 'grade' => 10] + $settings
        );
        /** @var \mod_missingphrase_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_missingphrase');
        $questions = [];
        $questions['001'] = $modgen->create_question(['missingphraseid' => $instance->id, 'qid' => '001']);
        $questions['002'] = $modgen->create_question([
            'missingphraseid' => $instance->id,
            'qid' => '002',
            'sentence' => 'Kei te {g1} {g2}.',
            'tiles' => ['pai', 'ahau', 'ngenge'],
            'answer' => 'g1:pai|g2:ahau',
        ]);
        $questions['003'] = $modgen->create_question([
            'missingphraseid' => $instance->id,
            'qid' => '003',
            'sentence' => 'Ka {g1} au {g2} te {g3} ānaianei.',
            'tiles' => ['toa', 'haere', 'ki'],
            'answer' => 'g1:haere|g2:ki|g3:toa',
            'hint' => 'Secret hint text',
            'feedbackcorrect' => 'Secret correct feedback',
            'feedbackincorrect' => 'Secret incorrect feedback',
        ]);
        $this->models = [
            '001' => 'Ka haere au ki te toa ānaianei.',
            '002' => 'Kei te pai ahau.',
            '003' => 'Ka haere au ki te toa ānaianei.',
        ];
        $student = $generator->create_and_enrol($course, 'student');
        return [$course, $instance, $questions, $student];
    }

    /**
     * Assert that a payload reveals nothing about the answers of the given (unsubmitted) questions.
     *
     * @param mixed $payload cleaned return value (or part of one)
     * @param string[] $qids questions not yet submitted
     * @param string $where description for failures
     * @param bool $session a learner session payload (tile recordings by token, never by tile row)
     * @return void
     */
    private function assert_secret($payload, array $qids, string $where, bool $session = true): void {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($qids as $qid) {
            $this->assertStringNotContainsString($this->models[$qid], $json, "$where: model sentence of $qid");
        }
        $needles = [
            '"modelsentence"',
            '"fullurl"',
            '"expectedlabel"',
            '/mod_missingphrase/full/',
            '/mod_missingphrase/altfull/',
            'Secret correct feedback',
            'Secret incorrect feedback',
            'Secret hint text',
        ];
        if ($session) {
            $needles[] = '/mod_missingphrase/tile/';
        }
        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $json, "$where: $needle");
        }
    }

    /**
     * A whole session, with drafts, a resume and a review fetch; the hint is shown only after submission here.
     *
     * @return void
     */
    public function test_nothing_leaks_before_submission(): void {
        $this->resetAfterTest();
        [, $instance, $questions, $student] = $this->setup_activity(['showhint' => 2]);
        $this->setUser($student);
        $cmid = (int) $instance->cmid;
        $order = ['001', '002', '003'];

        $start = external_api::clean_returnvalue(start_session::execute_returns(), start_session::execute($cmid, 0, false));
        $this->assert_secret($start, $order, 'start');
        $attemptid = $start['state']['attemptid'];

        foreach ($order as $slot => $qid) {
            $remaining = array_slice($order, $slot);
            $question = $questions[$qid];
            $current = external_api::clean_returnvalue(get_slot::execute_returns(), get_slot::execute($attemptid, $slot));
            $this->assert_secret($current, $remaining, "get_slot $slot");

            // The tiles of the question are all there, in an order that does not depend on the answer.
            $this->assertCount(count($question->tiles), $current['slotdata']['question']['tiles']);

            // A draft with one tile placed (the browser speaks in tile tokens).
            $session = \mod_missingphrase\local\session::get($attemptid);
            $first = reset($question->tiles);
            $gapid = array_keys(\mod_missingphrase\local\questions::get_answer($question->qrev))[0];
            $draft = external_api::clean_returnvalue(
                save_draft::execute_returns(),
                save_draft::execute(
                    $attemptid,
                    $slot,
                    json_encode($session->rows_to_tokens($slot, [$gapid => (int) $first->id])),
                    0
                )
            );
            $this->assert_secret($draft, $remaining, "save_draft $slot");

            $resume = external_api::clean_returnvalue(start_session::execute_returns(), start_session::execute($cmid, 0, false));
            $this->assert_secret($resume, $remaining, "resume $slot");

            // Submit the canonical answer.
            $answer = [];
            foreach (\mod_missingphrase\local\questions::get_answer($question->qrev) as $gap => $tileid) {
                $answer[$gap] = (int) $question->tiles[$tileid]->id;
            }
            $result = external_api::clean_returnvalue(
                submit_answer::execute_returns(),
                submit_answer::execute($attemptid, $slot, json_encode($session->rows_to_tokens($slot, $answer)), 'k' . $slot)
            );
            $this->assertSame($this->models[$qid], $result['feedback']['modelsentence']);
            $this->assertNotSame('', $result['feedback']['fullurl']);
            $this->assert_secret($result['nextslotdata'], array_slice($order, $slot + 1), "submit $slot next slot");
            if ($qid === '003') {
                $this->assertSame('Secret hint text', $result['feedback']['hint']);
                $this->assertSame('Secret correct feedback', $result['feedback']['feedback']);
            }
        }
    }

    /**
     * Skipping returns the next question without its answer; the preview's question data is just as secret.
     *
     * @return void
     */
    public function test_skip_and_preview_do_not_leak(): void {
        $this->resetAfterTest();
        [$course, $instance, $questions, $student] = $this->setup_activity(['allowskip' => 1]);
        $this->setUser($student);
        $cmid = (int) $instance->cmid;
        $start = external_api::clean_returnvalue(start_session::execute_returns(), start_session::execute($cmid, 0, false));
        $skip = external_api::clean_returnvalue(
            skip_question::execute_returns(),
            skip_question::execute($start['state']['attemptid'], 0)
        );
        $this->assert_secret($skip, ['001', '002', '003'], 'skip');

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        foreach ($questions as $qid => $question) {
            $preview = external_api::clean_returnvalue(
                preview_question::execute_returns(),
                preview_question::execute($cmid, (int) $question->id)
            );
            $this->assert_secret($preview, [$qid], "preview $qid", false);
        }
    }
}
