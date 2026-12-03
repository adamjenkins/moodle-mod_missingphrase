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

namespace mod_missingphrase\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_missingphrase\local\session;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the privacy provider: metadata, contexts, users, export and the three delete paths, over every table.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\privacy\provider
 */
#[CoversClass(provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var string[] tables holding learner data */
    const LEARNERTABLES = ['missingphrase_attempt', 'missingphrase_response', 'missingphrase_respgap', 'missingphrase_draft',
        'missingphrase_play'];

    /** @var \stdClass course */
    private $course;
    /** @var \stdClass first activity (graded) */
    private $one;
    /** @var \stdClass second activity */
    private $two;
    /** @var \stdClass teacher who wrote the questions */
    private $teacher;
    /** @var \stdClass student with sessions in both activities */
    private $alice;
    /** @var \stdClass student with a session in the first activity */
    private $bob;
    /** @var \stdClass student with no sessions */
    private $carol;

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
     * Two activities with a single-gap and a multi-gap question each, written by a teacher. Alice: a finished
     * session (with play counts) and a session in progress (with a draft) in the first, a finished session in the
     * second. Bob: a finished session in the first. Carol: nothing.
     *
     * @return void
     */
    private function setup_data(): void {
        $generator = $this->getDataGenerator();
        /** @var \mod_missingphrase_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_missingphrase');
        $this->course = $generator->create_course(['summary' => '']);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->alice = $generator->create_and_enrol($this->course, 'student');
        $this->bob = $generator->create_and_enrol($this->course, 'student');
        $this->carol = $generator->create_and_enrol($this->course, 'student');
        $this->one = $generator->create_module('missingphrase', ['course' => $this->course->id, 'grade' => 10,
            'shufflequestions' => 0]);
        $this->two = $generator->create_module('missingphrase', ['course' => $this->course->id, 'shufflequestions' => 0]);

        $this->setUser($this->teacher);
        foreach ([$this->one, $this->two] as $instance) {
            $modgen->create_question(['missingphraseid' => $instance->id]);
            $modgen->create_question(['missingphraseid' => $instance->id, 'sentence' => 'Ka {g1} au {g2} te {g3} ānaianei.',
                'tiles' => ['toa', 'haere', 'ki'], 'answer' => 'g1:haere|g2:ki|g3:toa']);
        }
        $this->setUser(null);

        $finished = $modgen->create_session(['missingphraseid' => $this->one->id, 'userid' => $this->alice->id,
            'answers' => ['001' => 'g1:hongi', '002' => 'g1:toa|g2:ki|g3:haere']]);
        $finished->record_play(0, 'prompt');
        $finished->record_play(0, 'full');
        $tiles = \mod_missingphrase\local\questions::get_tiles((int) $finished->get_slot_revision(1)->id);
        $finished->record_play(1, 'tile', (int) array_key_first($tiles));
        $open = $modgen->create_session(['missingphraseid' => $this->one->id, 'userid' => $this->alice->id,
            'answers' => ['001' => 'correct']]);
        $open->save_draft(1, [], 0);
        $modgen->create_session(['missingphraseid' => $this->two->id, 'userid' => $this->alice->id,
            'answers' => ['001' => 'correct', '002' => 'correct']]);
        $bobs = $modgen->create_session(['missingphraseid' => $this->one->id, 'userid' => $this->bob->id,
            'answers' => ['001' => 'correct', '002' => 'correct']]);
        $bobs->record_play(0, 'prompt');
    }

    /**
     * Learner rows of a user in an activity, per table.
     *
     * @param \stdClass $instance activity
     * @param \stdClass $user user
     * @return array table => count
     */
    private function count_rows(\stdClass $instance, \stdClass $user): array {
        global $DB;
        $attempts = 'SELECT id FROM {missingphrase_attempt} WHERE missingphraseid = :instanceid AND userid = :userid';
        $params = ['instanceid' => $instance->id, 'userid' => $user->id];
        return [
            'missingphrase_attempt' => $DB->count_records_select('missingphrase_attempt', "id IN ($attempts)", $params),
            'missingphrase_response' => $DB->count_records_select('missingphrase_response', "attemptid IN ($attempts)", $params),
            'missingphrase_respgap' => $DB->count_records_select(
                'missingphrase_respgap',
                "responseid IN (SELECT id FROM {missingphrase_response} WHERE attemptid IN ($attempts))",
                $params
            ),
            'missingphrase_draft' => $DB->count_records_select('missingphrase_draft', "attemptid IN ($attempts)", $params),
            'missingphrase_play' => $DB->count_records_select('missingphrase_play', "attemptid IN ($attempts)", $params),
        ];
    }

    /**
     * Revisions of an activity authored by a user.
     *
     * @param \stdClass $instance activity
     * @param int $userid user id
     * @return int
     */
    private function count_authored(\stdClass $instance, int $userid): int {
        global $DB;
        return $DB->count_records_sql(
            'SELECT COUNT(r.id) FROM {missingphrase_qrev} r JOIN {missingphrase_question} q ON q.id = r.questionid
              WHERE q.missingphraseid = ? AND r.createdby = ?',
            [$instance->id, $userid]
        );
    }

    public function test_get_metadata(): void {
        $collection = provider::get_metadata(new collection('mod_missingphrase'));
        $names = array_map(fn($item) => $item->get_name(), $collection->get_collection());
        foreach (array_merge(self::LEARNERTABLES, ['missingphrase_qrev', 'core_grades']) as $name) {
            $this->assertContains($name, $names);
        }
        foreach ($collection->get_collection() as $item) {
            $this->assertTrue(
                get_string_manager()->string_exists($item->get_summary(), 'mod_missingphrase'),
                $item->get_summary()
            );
            foreach ($item->get_privacy_fields() as $field) {
                $this->assertTrue(get_string_manager()->string_exists($field, 'mod_missingphrase'), $field);
            }
        }
    }

    public function test_setup_covers_every_table(): void {
        $this->resetAfterTest();
        $this->setup_data();
        foreach ($this->count_rows($this->one, $this->alice) as $table => $count) {
            $this->assertGreaterThan(0, $count, $table);
        }
    }

    public function test_get_contexts_and_users(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = \context_module::instance($this->one->cmid);
        $contexttwo = \context_module::instance($this->two->cmid);
        $both = [(int) $contextone->id, (int) $contexttwo->id];
        sort($both);

        $ids = array_map('intval', provider::get_contexts_for_userid((int) $this->alice->id)->get_contextids());
        sort($ids);
        $this->assertSame($both, $ids);
        $this->assertSame(
            [(int) $contextone->id],
            array_map('intval', provider::get_contexts_for_userid((int) $this->bob->id)->get_contextids())
        );
        $this->assertSame([], provider::get_contexts_for_userid((int) $this->carol->id)->get_contextids());
        // The author of the questions.
        $ids = array_map('intval', provider::get_contexts_for_userid((int) $this->teacher->id)->get_contextids());
        sort($ids);
        $this->assertSame($both, $ids);

        $userlist = new userlist($contextone, 'mod_missingphrase');
        provider::get_users_in_context($userlist);
        $users = array_map('intval', $userlist->get_userids());
        sort($users);
        $expected = [(int) $this->teacher->id, (int) $this->alice->id, (int) $this->bob->id];
        sort($expected);
        $this->assertSame($expected, $users);

        // Other context levels give nobody.
        $userlist = new userlist(\context_course::instance($this->course->id), 'mod_missingphrase');
        provider::get_users_in_context($userlist);
        $this->assertSame([], $userlist->get_userids());
    }

    public function test_export_user_data(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = \context_module::instance($this->one->cmid);
        $contexttwo = \context_module::instance($this->two->cmid);
        $this->export_context_data_for_user((int) $this->alice->id, $contextone, 'mod_missingphrase');

        $writer = writer::with_context($contextone);
        $this->assertTrue($writer->has_any_data());
        $data = $writer->get_data([get_string('privacy:sessions', 'mod_missingphrase')]);
        $this->assertCount(2, $data->sessions);
        [$finished, $open] = $data->sessions;
        $this->assertSame(1, $finished->attemptnum);
        $this->assertSame(get_string('privacy:statefinished', 'mod_missingphrase'), $finished->state);
        $this->assertSame(get_string('privacy:typefull', 'mod_missingphrase'), $finished->sessiontype);
        $this->assertSame(['001', '002'], $finished->questionids);
        // Every declared field is exported: the tile order as labels, the current question and the source session.
        $this->assertCount(2, $finished->tileorder);
        $firstorder = $finished->tileorder[0];
        sort($firstorder);
        $this->assertSame(['hongi', 'toa'], $firstorder);
        $this->assertNull($finished->sourceattemptnum);
        $this->assertIsInt($finished->currentquestion);
        $this->assertIsString($finished->responses[0]->requestkey);
        $this->assertCount(2, $finished->responses);
        $this->assertSame('Ka haere au ki te hongi ānaianei.', $finished->responses[0]->submittedsentence);
        $this->assertSame('Ka toa au ki te haere ānaianei.', $finished->responses[1]->submittedsentence);
        $this->assertSame(1, $finished->responses[1]->correctgaps);
        $this->assertCount(3, $finished->responses[1]->gaps);
        $this->assertSame('toa', $finished->responses[1]->gaps[0]->selected);
        $this->assertSame('haere', $finished->responses[1]->gaps[0]->expected);
        $this->assertCount(3, $finished->plays);
        $this->assertSame([], $finished->drafts);

        $this->assertSame(get_string('privacy:stateinprogress', 'mod_missingphrase'), $open->state);
        $this->assertCount(1, $open->responses);
        $this->assertCount(1, $open->drafts);
        $this->assertSame(2, $open->drafts[0]->question);
        $this->assertSame('Ka ___ au ___ te ___ ānaianei.', $open->drafts[0]->draftsentence);

        // Alice wrote no questions; Bob's data is not in Alice's export; nothing was exported for the other activity.
        $this->assertEmpty($writer->get_data([get_string('privacy:authored', 'mod_missingphrase')]));
        $this->assertFalse(writer::with_context($contexttwo)->has_any_data());
    }

    public function test_export_authored_revisions(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = \context_module::instance($this->one->cmid);
        $this->export_context_data_for_user((int) $this->teacher->id, $contextone, 'mod_missingphrase');
        $writer = writer::with_context($contextone);
        $data = $writer->get_data([get_string('privacy:authored', 'mod_missingphrase')]);
        $this->assertSame(['001', '002'], array_column($data->revisions, 'questionid'));
        $this->assertEmpty($writer->get_data([get_string('privacy:sessions', 'mod_missingphrase')]));
    }

    public function test_export_nothing_for_user_without_data(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = \context_module::instance($this->one->cmid);
        $this->export_context_data_for_user((int) $this->carol->id, $contextone, 'mod_missingphrase');
        $this->assertFalse(writer::with_context($contextone)->has_any_data());
    }

    public function test_delete_data_for_all_users_in_context(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $before = $this->count_rows($this->two, $this->alice);
        provider::delete_data_for_all_users_in_context(\context_module::instance($this->one->cmid));
        $empty = array_fill_keys(self::LEARNERTABLES, 0);
        $this->assertSame($empty, $this->count_rows($this->one, $this->alice));
        $this->assertSame($empty, $this->count_rows($this->one, $this->bob));
        $this->assertSame(0, $this->count_authored($this->one, (int) $this->teacher->id));
        // The questions stay; the other activity is untouched.
        $this->assertCount(2, \mod_missingphrase\local\questions::get_questions((int) $this->one->id));
        $this->assertSame($before, $this->count_rows($this->two, $this->alice));
        $this->assertSame(2, $this->count_authored($this->two, (int) $this->teacher->id));
    }

    public function test_delete_data_for_user(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = \context_module::instance($this->one->cmid);
        $bobbefore = $this->count_rows($this->one, $this->bob);
        $twobefore = $this->count_rows($this->two, $this->alice);
        $grades = session::get_user_grades(
            (object) ['id' => $this->one->id, 'grade' => 10, 'grademethod' => 1],
            (int) $this->alice->id
        );
        $this->assertNotNull($grades[$this->alice->id]->rawgrade);

        provider::delete_data_for_user(new approved_contextlist($this->alice, 'mod_missingphrase', [$contextone->id]));
        $this->assertSame(array_fill_keys(self::LEARNERTABLES, 0), $this->count_rows($this->one, $this->alice));
        $this->assertSame($bobbefore, $this->count_rows($this->one, $this->bob));
        $this->assertSame($twobefore, $this->count_rows($this->two, $this->alice));
        // Alice's grade is cleared; Bob's stays.
        $grades = grade_get_grades($this->course->id, 'mod', 'missingphrase', $this->one->id, [$this->alice->id, $this->bob->id]);
        $this->assertNull($grades->items[0]->grades[$this->alice->id]->grade);
        $this->assertEqualsWithDelta(10.0, (float) $grades->items[0]->grades[$this->bob->id]->grade, 0.001);

        // Deleting the author's data keeps the questions but forgets who wrote them.
        provider::delete_data_for_user(new approved_contextlist($this->teacher, 'mod_missingphrase', [$contextone->id]));
        $this->assertSame(0, $this->count_authored($this->one, (int) $this->teacher->id));
        $this->assertSame(2, $this->count_authored($this->two, (int) $this->teacher->id));
        $this->assertCount(2, \mod_missingphrase\local\questions::get_questions((int) $this->one->id));
    }

    public function test_delete_data_for_users(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = \context_module::instance($this->one->cmid);
        $carol = $this->count_rows($this->one, $this->carol);
        $twobefore = $this->count_rows($this->two, $this->alice);
        $userlist = new approved_userlist(
            $contextone,
            'mod_missingphrase',
            [(int) $this->alice->id, (int) $this->bob->id]
        );
        provider::delete_data_for_users($userlist);
        $empty = array_fill_keys(self::LEARNERTABLES, 0);
        $this->assertSame($empty, $this->count_rows($this->one, $this->alice));
        $this->assertSame($empty, $this->count_rows($this->one, $this->bob));
        $this->assertSame($carol, $this->count_rows($this->one, $this->carol));
        $this->assertSame($twobefore, $this->count_rows($this->two, $this->alice));
        $this->assertSame(2, $this->count_authored($this->one, (int) $this->teacher->id));

        // Another context level is ignored.
        provider::delete_data_for_users(new approved_userlist(
            \context_course::instance($this->course->id),
            'mod_missingphrase',
            [(int) $this->alice->id]
        ));
        $this->assertSame($twobefore, $this->count_rows($this->two, $this->alice));
    }
}
