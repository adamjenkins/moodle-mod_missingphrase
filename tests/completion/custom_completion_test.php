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

namespace mod_missingphrase\completion;

use mod_missingphrase\local\session;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the custom completion rule "every question submitted in one full session" (brief section 4d).
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\completion\custom_completion
 */
#[CoversClass(custom_completion::class)]
final class custom_completion_test extends \advanced_testcase {
    /**
     * Load the completion library.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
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
     * A course with completion, an activity with the rule on and two questions, and a student.
     *
     * @param array $settings instance settings
     * @return array [course, instance, cm_info, student]
     */
    private function setup_activity(array $settings = []): array {
        $course = $this->getDataGenerator()->create_course(['summary' => '', 'enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('missingphrase', $settings + ['course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmitall' => 1, 'shufflequestions' => 0]);
        $this->modgen()->create_question(['missingphraseid' => $instance->id]);
        $this->modgen()->create_question(['missingphraseid' => $instance->id, 'tiles' => ['kura', 'toa'],
            'answer' => 'g1:kura']);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
        return [$course, $instance, $cm, $student];
    }

    /**
     * The stored completion state of a user.
     *
     * @param \stdClass $course course
     * @param \cm_info $cm course module
     * @param int $userid user id
     * @return int
     */
    private function state(\stdClass $course, \cm_info $cm, int $userid): int {
        $info = new \completion_info($course);
        return (int) $info->get_data($cm, false, $userid)->completionstate;
    }

    public function test_rule_definition(): void {
        $this->assertSame(['completionsubmitall'], custom_completion::get_defined_custom_rules());
        $this->resetAfterTest();
        [, , $cm, $student] = $this->setup_activity();
        $completion = new custom_completion($cm, (int) $student->id);
        $this->assertArrayHasKey('completionsubmitall', $completion->get_custom_rule_descriptions());
        $this->assertContains('completionsubmitall', $completion->get_sort_order());
        $this->assertTrue($completion->is_defined('completionsubmitall'));
        $this->assertSame(['completionsubmitall'], $completion->get_available_custom_rules());
    }

    public function test_get_state(): void {
        $this->resetAfterTest();
        [, $instance, $cm, $student] = $this->setup_activity();
        $completion = new custom_completion($cm, (int) $student->id);
        $this->assertSame(COMPLETION_INCOMPLETE, $completion->get_state('completionsubmitall'));

        // One question submitted, session still in progress.
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
            'answers' => ['001' => 'correct']]);
        $this->assertSame(COMPLETION_INCOMPLETE, $completion->get_state('completionsubmitall'));

        // Every question submitted, regardless of correctness.
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id,
            'answers' => ['001' => 'g1:hongi', '002' => 'g1:toa']]);
        $this->assertSame(COMPLETION_COMPLETE, $completion->get_state('completionsubmitall'));

        $this->expectException(\moodle_exception::class);
        $completion->get_state('completionunknown');
    }

    public function test_finishing_a_full_session_updates_completion(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $student] = $this->setup_activity();
        $userid = (int) $student->id;
        $this->assertSame(COMPLETION_INCOMPLETE, $this->state($course, $cm, $userid));

        // The session re-checks completion when it finishes: no cron or page view needed.
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'g1:hongi', '002' => 'correct']]);
        $this->assertSame(COMPLETION_COMPLETE, $this->state($course, $cm, $userid));
        $this->assertTrue(session::has_submitted_all((int) $instance->id, $userid));

        // Later practice does not revoke it: a new full attempt with omissions, and a revision session.
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'correct'], 'finish' => true]);
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'sessiontype' => session::TYPE_REVISION, 'answers' => ['001' => 'correct']]);
        $this->assertSame(COMPLETION_COMPLETE, $this->state($course, $cm, $userid));
        $this->assertSame(COMPLETION_COMPLETE, (new custom_completion($cm, $userid))->get_state('completionsubmitall'));
    }

    public function test_skipped_questions_do_not_complete(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, $student] = $this->setup_activity(['allowskip' => 1]);
        $userid = (int) $student->id;
        $record = $DB->get_record('missingphrase', ['id' => $instance->id], '*', MUST_EXIST);
        $session = session::start($record, $cm, $userid);
        $session->skip(0);
        $qrev = $session->get_slot_revision(1);
        $answer = [];
        foreach (\mod_missingphrase\local\questions::get_tiles((int) $qrev->id) as $tile) {
            if ($tile->tileid === 'kura') {
                $answer['g1'] = (int) $tile->id;
            }
        }
        $result = $session->submit(1, $answer);
        $this->assertTrue($result['finished']);
        $this->assertTrue($result['summary']['hasomissions']);
        $this->assertSame(COMPLETION_INCOMPLETE, $this->state($course, $cm, $userid));
        $this->assertFalse(session::has_submitted_all((int) $instance->id, $userid));
    }

    public function test_revision_alone_and_unfinished_sessions_do_not_complete(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $student] = $this->setup_activity();
        $userid = (int) $student->id;
        // Finished after one question: submitted with omissions.
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'g1:hongi'], 'finish' => true]);
        $this->assertSame(COMPLETION_INCOMPLETE, $this->state($course, $cm, $userid));

        // A revision session that submits every question it holds is not a full session.
        $revision = $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'sessiontype' => session::TYPE_REVISION, 'answers' => ['001' => 'correct', '002' => 'correct']]);
        $this->assertTrue($revision->is_finished());
        $this->assertSame(0, $revision->get_summary()['omitted']);
        $this->assertSame(COMPLETION_INCOMPLETE, $this->state($course, $cm, $userid));
        $this->assertSame(COMPLETION_INCOMPLETE, (new custom_completion($cm, $userid))->get_state('completionsubmitall'));
    }

    public function test_rule_off_does_not_complete_on_submission(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $student] = $this->setup_activity(['completionsubmitall' => 0, 'completionview' => 0]);
        $userid = (int) $student->id;
        $this->modgen()->create_session(['missingphraseid' => $instance->id, 'userid' => $userid,
            'answers' => ['001' => 'correct', '002' => 'correct']]);
        $this->assertSame(COMPLETION_INCOMPLETE, $this->state($course, $cm, $userid));
    }
}
