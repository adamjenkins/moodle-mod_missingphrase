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

namespace mod_missingphrase\event;

use mod_missingphrase\local\questions;
use mod_missingphrase\local\session;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the module's events: what the domain code triggers, their data, names, URLs and validation.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\event\course_module_viewed
 * @covers     \mod_missingphrase\event\course_module_instance_list_viewed
 * @covers     \mod_missingphrase\event\session_started
 * @covers     \mod_missingphrase\event\session_finished
 * @covers     \mod_missingphrase\event\response_submitted
 * @covers     \mod_missingphrase\event\question_created
 * @covers     \mod_missingphrase\event\question_updated
 * @covers     \mod_missingphrase\event\question_deleted
 * @covers     \mod_missingphrase\event\questions_imported
 * @covers     \mod_missingphrase\event\sessions_deleted
 */
#[CoversClass(course_module_viewed::class)]
#[CoversClass(course_module_instance_list_viewed::class)]
#[CoversClass(session_started::class)]
#[CoversClass(session_finished::class)]
#[CoversClass(response_submitted::class)]
#[CoversClass(question_created::class)]
#[CoversClass(question_updated::class)]
#[CoversClass(question_deleted::class)]
#[CoversClass(questions_imported::class)]
#[CoversClass(sessions_deleted::class)]
final class events_test extends \advanced_testcase {
    /**
     * The module generator.
     *
     * @return \mod_missingphrase_generator
     */
    private function modgen(): \mod_missingphrase_generator {
        return $this->getDataGenerator()->get_plugin_generator('mod_missingphrase');
    }

    /**
     * A course, an activity with one question and a student.
     *
     * @return array [course, instance record, cm, context, student]
     */
    private function setup_activity(): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $created = $this->getDataGenerator()->create_module('missingphrase', ['course' => $course->id]);
        $this->modgen()->create_question(['missingphraseid' => $created->id]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $instance = $DB->get_record('missingphrase', ['id' => $created->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('missingphrase', $instance->id, $course->id, false, MUST_EXIST);
        return [$course, $instance, $cm, \context_module::instance($cm->id), $student];
    }

    /**
     * The events of a class caught by a sink.
     *
     * @param \core\test\phpunit\event_sink $sink sink
     * @param string $class event class
     * @return \core\event\base[]
     */
    private function events_of(\core\test\phpunit\event_sink $sink, string $class): array {
        return array_values(array_filter($sink->get_events(), fn($event) => $event instanceof $class));
    }

    /**
     * Common checks: name, description, URL, context, crud and edulevel.
     *
     * @param \core\event\base $event event
     * @param \context $context expected context
     * @param string $crud expected crud
     * @param int $edulevel expected edulevel
     * @param string $page expected page of the URL
     * @return void
     */
    private function assert_event(\core\event\base $event, \context $context, string $crud, int $edulevel, string $page): void {
        $this->assertSame((int) $context->id, (int) $event->get_context()->id);
        $this->assertSame($crud, $event->crud);
        $this->assertSame($edulevel, $event->edulevel);
        $this->assertNotEmpty($event::get_name());
        $this->assertStringNotContainsString('[[', $event::get_name());
        $this->assertNotEmpty($event->get_description());
        $this->assertEquals(new \moodle_url("/mod/missingphrase/$page", ['id' => $context->instanceid]), $event->get_url());
        $this->assertEventContextNotUsed($event);
    }

    public function test_course_module_viewed(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/missingphrase/lib.php');
        $this->resetAfterTest();
        [$course, $instance, $cm, $context, $student] = $this->setup_activity();
        $this->setUser($student);
        $sink = $this->redirectEvents();
        missingphrase_view($instance, $course, $cm, $context);
        $events = $this->events_of($sink, course_module_viewed::class);
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertSame((int) $instance->id, (int) $events[0]->objectid);
        $this->assert_event($events[0], $context, 'r', \core\event\base::LEVEL_PARTICIPATING, 'view.php');
        $this->assertSame(['db' => 'missingphrase', 'restore' => 'missingphrase'], course_module_viewed::get_objectid_mapping());
    }

    public function test_course_module_instance_list_viewed(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $context = \context_course::instance($course->id);
        $event = course_module_instance_list_viewed::create(['context' => $context]);
        $sink = $this->redirectEvents();
        $event->trigger();
        $events = $this->events_of($sink, course_module_instance_list_viewed::class);
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertSame((int) $context->id, (int) $events[0]->get_context()->id);
        $this->assertEquals(new \moodle_url('/mod/missingphrase/index.php', ['id' => $course->id]), $events[0]->get_url());
    }

    public function test_session_and_response_events(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, $context, $student] = $this->setup_activity();
        $this->setUser($student);
        $sink = $this->redirectEvents();

        $session = session::start($instance, $cm, (int) $student->id);
        $started = $this->events_of($sink, session_started::class);
        $this->assertCount(1, $started);
        $this->assertSame($session->get_id(), (int) $started[0]->objectid);
        $this->assertSame((int) $student->id, (int) $started[0]->relateduserid);
        $this->assertSame((int) $instance->id, (int) $started[0]->other['missingphraseid']);
        $this->assertSame(session::TYPE_FULL, (int) $started[0]->other['sessiontype']);
        $this->assert_event($started[0], $context, 'c', \core\event\base::LEVEL_PARTICIPATING, 'view.php');
        $sink->clear();

        // Resuming triggers nothing.
        session::start($instance, $cm, (int) $student->id);
        $this->assertSame([], $this->events_of($sink, session_started::class));

        // Submitting the only question commits a response and finishes the session.
        $qrev = $session->get_slot_revision(0);
        $rows = [];
        foreach (questions::get_tiles((int) $qrev->id) as $tile) {
            $rows[$tile->tileid] = (int) $tile->id;
        }
        $session->submit(0, ['g1' => $rows['toa']]);
        $submitted = $this->events_of($sink, response_submitted::class);
        $this->assertCount(1, $submitted);
        $response = $DB->get_record('missingphrase_response', ['attemptid' => $session->get_id()], '*', MUST_EXIST);
        $this->assertSame((int) $response->id, (int) $submitted[0]->objectid);
        $this->assertSame((int) $student->id, (int) $submitted[0]->relateduserid);
        $this->assertSame($session->get_id(), (int) $submitted[0]->other['attemptid']);
        $this->assertSame((int) $qrev->id, (int) $submitted[0]->other['qrevid']);
        $this->assertSame(1, (int) $submitted[0]->other['fullycorrect']);
        $this->assert_event($submitted[0], $context, 'c', \core\event\base::LEVEL_PARTICIPATING, 'view.php');

        $finished = $this->events_of($sink, session_finished::class);
        $this->assertCount(1, $finished);
        $this->assertSame($session->get_id(), (int) $finished[0]->objectid);
        $this->assert_event($finished[0], $context, 'u', \core\event\base::LEVEL_PARTICIPATING, 'view.php');

        // A repeated submission and a repeated finish log nothing more.
        $sink->clear();
        session::get($session->get_id())->submit(0, ['g1' => $rows['toa']]);
        session::get($session->get_id())->finish();
        $this->assertSame([], $this->events_of($sink, response_submitted::class));
        $this->assertSame([], $this->events_of($sink, session_finished::class));
        $sink->close();
    }

    public function test_question_events(): void {
        $this->resetAfterTest();
        [, $instance, , $context] = $this->setup_activity();
        $this->setAdminUser();
        $sink = $this->redirectEvents();

        $question = $this->modgen()->create_question(['missingphraseid' => $instance->id, 'qid' => 'kura']);
        $created = $this->events_of($sink, question_created::class);
        $this->assertCount(1, $created);
        $this->assertSame((int) $question->id, (int) $created[0]->objectid);
        $this->assertSame('kura', $created[0]->other['qid']);
        $this->assertSame((int) $question->qrev->id, (int) $created[0]->other['qrevid']);
        $this->assert_event($created[0], $context, 'c', \core\event\base::LEVEL_TEACHING, 'questions.php');

        $spec = questions::get_spec($context, $question, $question->qrev);
        $spec->title = 'Changed';
        questions::save($context, $instance, $spec, (int) $question->id);
        $updated = $this->events_of($sink, question_updated::class);
        $this->assertCount(1, $updated);
        $this->assertSame((int) $question->id, (int) $updated[0]->objectid);
        $this->assert_event($updated[0], $context, 'u', \core\event\base::LEVEL_TEACHING, 'questions.php');

        questions::delete($context, (int) $question->id);
        $deleted = $this->events_of($sink, question_deleted::class);
        $this->assertCount(1, $deleted);
        $this->assertSame('kura', $deleted[0]->other['qid']);
        $this->assert_event($deleted[0], $context, 'd', \core\event\base::LEVEL_TEACHING, 'questions.php');
        $sink->close();

        $this->assertSame(
            ['db' => 'missingphrase_question', 'restore' => 'missingphrase_question'],
            question_deleted::get_objectid_mapping()
        );
        $this->assertArrayHasKey('qrevid', question_created::get_other_mapping());
    }

    public function test_questions_imported_and_sessions_deleted(): void {
        $this->resetAfterTest();
        [, , , $context, $student] = $this->setup_activity();
        $this->setAdminUser();
        $sink = $this->redirectEvents();
        questions_imported::create(['context' => $context, 'other' => ['created' => 3, 'updated' => 1, 'mode' => 'replace']])
            ->trigger();
        sessions_deleted::create(['context' => $context, 'relateduserid' => $student->id, 'other' => ['count' => 2]])->trigger();
        sessions_deleted::create(['context' => $context, 'other' => ['count' => 5]])->trigger();
        $imported = $this->events_of($sink, questions_imported::class);
        $deleted = $this->events_of($sink, sessions_deleted::class);
        $sink->close();
        $this->assertCount(1, $imported);
        $this->assert_event($imported[0], $context, 'c', \core\event\base::LEVEL_TEACHING, 'questions.php');
        $this->assertSame('replace', $imported[0]->other['mode']);
        $this->assertCount(2, $deleted);
        $this->assert_event($deleted[0], $context, 'd', \core\event\base::LEVEL_TEACHING, 'report.php');
        $this->assertSame((int) $student->id, (int) $deleted[0]->relateduserid);
        $this->assertStringContainsString("'{$student->id}'", $deleted[0]->get_description());
        $this->assertNull($deleted[1]->relateduserid);
    }

    /**
     * Each event refuses data missing a required value.
     *
     * @return array [class, data without the context]
     */
    public static function missing_data_provider(): array {
        return [
            'session_started without relateduserid' => [session_started::class,
                ['objectid' => 1, 'other' => ['missingphraseid' => 1, 'sessiontype' => 0]]],
            'session_started without sessiontype' => [session_started::class,
                ['objectid' => 1, 'relateduserid' => 2, 'other' => ['missingphraseid' => 1]]],
            'session_finished without missingphraseid' => [session_finished::class,
                ['objectid' => 1, 'relateduserid' => 2, 'other' => ['sessiontype' => 0]]],
            'response_submitted without qrevid' => [response_submitted::class, ['objectid' => 1, 'relateduserid' => 2,
                'other' => ['missingphraseid' => 1, 'attemptid' => 1, 'fullycorrect' => 0]]],
            'response_submitted without relateduserid' => [response_submitted::class,
                ['objectid' => 1, 'other' => ['missingphraseid' => 1, 'attemptid' => 1, 'qrevid' => 1, 'fullycorrect' => 0]]],
            'question_created without qrevid' => [question_created::class, ['objectid' => 1, 'other' => ['qid' => '001']]],
            'question_updated without qid' => [question_updated::class, ['objectid' => 1, 'other' => ['qrevid' => 1]]],
            'question_deleted without qid' => [question_deleted::class, ['objectid' => 1, 'other' => []]],
            'questions_imported without mode' => [questions_imported::class, ['other' => ['created' => 1, 'updated' => 0]]],
            'questions_imported with a bad mode' => [questions_imported::class,
                ['other' => ['created' => 1, 'updated' => 0, 'mode' => 'merge']]],
            'sessions_deleted without count' => [sessions_deleted::class, ['other' => []]],
        ];
    }

    /**
     * Missing required data is a coding error.
     *
     * @param string $class event class
     * @param array $data event data without the context
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('missing_data_provider')]
    public function test_events_need_their_data(string $class, array $data): void {
        $this->resetAfterTest();
        [, , , $context] = $this->setup_activity();
        $this->expectException(\coding_exception::class);
        $class::create(['context' => $context] + $data);
    }

    public function test_module_context_is_required(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $this->expectException(\coding_exception::class);
        session_started::create(['objectid' => 1, 'context' => \context_course::instance($course->id), 'relateduserid' => 2,
            'other' => ['missingphraseid' => 1, 'sessiontype' => 0]]);
    }
}
