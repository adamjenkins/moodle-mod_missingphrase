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

use context_module;
use mod_missingphrase\output\report_page;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Tests of the report figures, tables, downloads and templates against known fixture data (brief sections 6 and 9).
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\local\report_data
 */
#[CoversClass(report_data::class)]
#[CoversClass(report_filter::class)]
#[CoversClass(report_table::class)]
#[CoversClass(report_tables::class)]
#[CoversClass(report_page::class)]
final class report_data_test extends \advanced_testcase {
    /** @var stdClass course */
    private $course;
    /** @var stdClass activity record */
    private $instance;
    /** @var \cm_info course module */
    private $cm;
    /** @var context_module module context */
    private $context;

    /**
     * The plugin's data generator.
     *
     * @return \mod_missingphrase_generator
     */
    private function gen(): \mod_missingphrase_generator {
        return $this->getDataGenerator()->get_plugin_generator('mod_missingphrase');
    }

    /**
     * A course with completion and one activity (questions in authored order), as admin.
     *
     * @param array $settings activity settings
     * @return void
     */
    private function setup_activity(array $settings = []): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course(['summary' => '', 'enablecompletion' => 1]);
        $created = $this->gen()->create_instance($settings + [
            'course' => $this->course->id,
            'shufflequestions' => 0,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionsubmitall' => 1,
        ]);
        $this->instance = $DB->get_record('missingphrase', ['id' => $created->id], '*', MUST_EXIST);
        $this->cm = get_fast_modinfo($this->course)->get_cm($created->cmid);
        $this->context = context_module::instance($created->cmid);
    }

    /**
     * The single-gap question of the brief: "Ka haere au ki te {g1} ānaianei.", tiles hongi and toa, g1 -> toa.
     *
     * @return stdClass question with qrev and tiles
     */
    private function single_gap(): stdClass {
        return $this->gen()->create_question(['missingphraseid' => $this->instance->id, 'qid' => '001']);
    }

    /**
     * The three-gap question of the brief with a distractor: g1 -> haere, g2 -> ki, g3 -> toa.
     *
     * @return stdClass question with qrev and tiles
     */
    private function three_gap(): stdClass {
        return $this->gen()->create_question([
            'missingphraseid' => $this->instance->id,
            'qid' => '002',
            'sentence' => 'Ka {g1} au {g2} te {g3} ānaianei.',
            'tiles' => ['toa', 'haere', 'ki', 'hongi'],
            'answer' => 'g1:haere|g2:ki|g3:toa',
        ]);
    }

    /**
     * A learner enrolled as a student.
     *
     * @param array $fields user fields
     * @return stdClass user
     */
    private function learner(array $fields = []): stdClass {
        return $this->getDataGenerator()->create_and_enrol($this->course, 'student', $fields);
    }

    /**
     * A finished full or revision session.
     *
     * @param stdClass $user learner
     * @param array $answers qid => mapping
     * @param int $type session::TYPE_*
     * @return session
     */
    private function answer(stdClass $user, array $answers, int $type = session::TYPE_FULL): session {
        return $this->gen()->create_session([
            'missingphraseid' => $this->instance->id,
            'userid' => $user->id,
            'answers' => $answers,
            'sessiontype' => $type,
            'finish' => true,
        ]);
    }

    /**
     * Report data with a filter.
     *
     * @param string $type report_filter::TYPE_*
     * @param string $scope report_filter::SCOPE_*
     * @param int|false $group activity group (false = no group mode)
     * @return report_data
     */
    private function report(
        string $type = report_filter::TYPE_FULL,
        string $scope = report_filter::SCOPE_FIRST,
        $group = false
    ): report_data {
        $filter = (new report_filter())->set_choices($type, $scope, report_filter::COMPLETION_ANY);
        return new report_data($this->instance, $this->cm, $this->context, $filter, $group);
    }

    /**
     * The brief's single-gap example: 18 of 28 learners pick toa on first submission, 10 pick hongi, 2 never start.
     */
    public function test_single_gap_example_table(): void {
        $this->setup_activity();
        $question = $this->single_gap();
        for ($i = 0; $i < 30; $i++) {
            $user = $this->learner();
            if ($i < 18) {
                $this->answer($user, ['001' => 'g1:toa']);
            } else if ($i < 28) {
                $this->answer($user, ['001' => 'g1:hongi']);
            }
        }
        $data = $this->report();

        $rows = $data->gap_options();
        $this->assertCount(2, $rows);
        $keys = ['gapid', 'tileid', 'selections', 'first', 'correct', 'incorrect', 'outcome', 'canonical'];
        $pick = fn(array $row): array => array_values(array_intersect_key($row, array_flip($keys)));
        $this->assertSame(['g1', 'toa', true, 18, 18, 0, 18, 'correct'], $pick($rows[0]));
        $this->assertSame(['g1', 'hongi', false, 10, 0, 10, 10, 'incorrect'], $pick($rows[1]));
        $this->assertEqualsWithDelta(100 * 18 / 28, $rows[0]['selectionpct'], 0.0001);
        $this->assertSame('Ka haere au ki te [g1] ānaianei.', $rows[0]['context']);

        $overview = $data->overview();
        $this->assertSame(30, $overview['learners']);
        $this->assertSame(28, $overview['started']);
        $this->assertSame(2, $overview['notattempted']);
        $this->assertSame(28, $overview['initial']['count']);
        $this->assertSame(18, $overview['initial']['correct']);
        $this->assertSame(28, $overview['scope']['gaps']);
        $this->assertSame(18, $overview['scope']['correctgaps']);
        $this->assertSame(28, $overview['fullfinished']);
        $this->assertSame(28, $overview['complete']);

        $questions = $data->questions();
        $this->assertCount(1, $questions);
        $this->assertSame((int) $question->id, $questions[0]['questionid']);
        $this->assertSame(28, $questions[0]['learners']);
        $this->assertSame(28, $questions[0]['submissions']);
        $this->assertSame(18, $questions[0]['correct']);
        $this->assertSame(10, $questions[0]['incorrect']);
        $this->assertEqualsWithDelta(100 * 18 / 28, $questions[0]['firstpct'], 0.0001);
        $this->assertEqualsWithDelta(100 * 28 / 30, $questions[0]['participation'], 0.0001);
        $this->assertSame('Ka haere au ki te toa ānaianei.', $questions[0]['model']);

        // The gap table download carries the same counts and the stable ids.
        $table = (new report_tables($data))->gaps();
        $download = $table->get_download_rows();
        $this->assertSame('toa', $download[0]['tileid']);
        $this->assertEquals(18, $download[0]['selections']);
        $this->assertEquals((int) $question->qrev->id, $download[0]['qrevid']);
        $this->assertSame('hongi', $download[1]['tileid']);
        $this->assertEquals(10, $download[1]['first']);
    }

    /**
     * Multi-gap answers are classified by stable tile id: right tiles in the wrong order, a distractor, correct.
     */
    public function test_multi_gap_classification_and_common_errors(): void {
        $this->setup_activity();
        $question = $this->three_gap();
        $this->answer($this->learner(), ['002' => 'g1:haere|g2:ki|g3:toa']);
        $this->answer($this->learner(), ['002' => 'g1:toa|g2:ki|g3:haere']);
        $this->answer($this->learner(), ['002' => 'g1:toa|g2:ki|g3:haere']);
        $this->answer($this->learner(), ['002' => 'g1:haere|g2:ki|g3:hongi']);

        $detail = $this->report()->question_detail((int) $question->qrev->id);
        $this->assertSame(1, $detail['classes'][report_data::PHASE_FIRST][evaluator::CLASS_CORRECT]);
        $this->assertSame(2, $detail['classes'][report_data::PHASE_FIRST][evaluator::CLASS_WRONGORDER]);
        $this->assertSame(1, $detail['classes'][report_data::PHASE_FIRST][evaluator::CLASS_DISTRACTOR]);
        $this->assertSame(0, $detail['classes'][report_data::PHASE_LATER][evaluator::CLASS_WRONGORDER]);

        $this->assertSame(3, $detail['incorrecttotal']);
        $this->assertSame('Ka toa au ki te haere ānaianei.', $detail['incorrect'][0]['sentence']);
        $this->assertSame(2, $detail['incorrect'][0]['count']);
        $this->assertSame('Ka haere au ki te hongi ānaianei.', $detail['incorrect'][1]['sentence']);
        $this->assertSame(1, $detail['incorrect'][1]['count']);

        $this->assertSame(2, $detail['confusion']['g1']['toa']);
        $this->assertSame(2, $detail['confusion']['g1']['haere']);
        $this->assertSame(4, $detail['confusion']['g2']['ki']);
        $this->assertSame(1, $detail['confusion']['g3']['hongi']);
        $this->assertSame('Ka haere au ki te toa ānaianei.', $detail['model']);
        $this->assertSame(['g1', 'g2', 'g3'], array_column($detail['gaps'], 'gapid'));

        // Gap accuracy: 3 + 1 + 1 + 2 = 7 correct gaps of 12.
        $this->assertSame(7, $detail['summary']['correctgaps']);
        $this->assertSame(12, $detail['summary']['gaps']);
        $this->assertSame('g1', $detail['gaprows'][0]['gapid']);
        $this->assertSame('Ka [g1] au ki te toa ānaianei.', $detail['gaprows'][0]['context']);
    }

    /**
     * First exposure, all full attempts and the latest attempt are separate scopes; improvement compares them.
     */
    public function test_first_exposure_versus_later_attempts(): void {
        $this->setup_activity();
        $this->single_gap();
        $user = $this->learner();
        $this->answer($user, ['001' => 'g1:hongi']);
        $this->answer($user, ['001' => 'g1:toa']);

        $first = report_data::summarise($this->report()->get_responses());
        $this->assertSame([1, 0], [$first['count'], $first['correct']]);
        $all = report_data::summarise($this->report(report_filter::TYPE_FULL, report_filter::SCOPE_ALL)->get_responses());
        $this->assertSame([2, 1], [$all['count'], $all['correct']]);
        $latest = report_data::summarise(
            $this->report(report_filter::TYPE_FULL, report_filter::SCOPE_LATEST)->get_responses()
        );
        $this->assertSame([1, 1], [$latest['count'], $latest['correct']]);

        $rows = $this->report()->gap_options();
        $bytile = array_column($rows, null, 'tileid');
        $this->assertSame([1, 0, 1], [$bytile['hongi']['first'], $bytile['hongi']['later'], $bytile['hongi']['selections']]);
        $this->assertSame([0, 1, 0], [$bytile['toa']['first'], $bytile['toa']['later'], $bytile['toa']['selections']]);

        $improvement = $this->report()->improvement();
        $this->assertSame(1, $improvement['learners']);
        $this->assertSame(0, $improvement['excluded']);
        $this->assertEqualsWithDelta(0.0, $improvement['first'], 0.0001);
        $this->assertEqualsWithDelta(100.0, $improvement['latest'], 0.0001);
        $this->assertEqualsWithDelta(100.0, $improvement['change'], 0.0001);
    }

    /**
     * Targeted revision sessions stay out of the full-attempt figures unless the filter asks for them.
     */
    public function test_revision_sessions_are_separate(): void {
        $this->setup_activity(['revisionpractice' => 1]);
        $this->single_gap();
        $user = $this->learner();
        $this->answer($user, ['001' => 'g1:hongi']);
        $this->answer($user, ['001' => 'g1:toa'], session::TYPE_REVISION);

        $full = $this->report();
        $sum = report_data::summarise($full->get_responses());
        $this->assertSame([1, 0], [$sum['count'], $sum['correct']]);
        $overview = $full->overview();
        $this->assertSame(1, $overview['fullstarted']);
        $this->assertSame(1, $overview['revisionsessions']);
        $this->assertSame(1, $overview['initial']['count']);
        $this->assertSame(0, $overview['initial']['correct']);
        $this->assertSame(1, $full->questions()[0]['submissions']);
        $bytile = array_column($full->gap_options(), null, 'tileid');
        $this->assertSame(0, $bytile['toa']['revision']);

        $revision = $this->report(report_filter::TYPE_REVISION);
        $sum = report_data::summarise($revision->get_responses());
        $this->assertSame([1, 1], [$sum['count'], $sum['correct']]);

        $both = $this->report(report_filter::TYPE_BOTH, report_filter::SCOPE_ALL);
        $bytile = array_column($both->gap_options(), null, 'tileid');
        $this->assertSame(1, $bytile['toa']['revision']);
        $this->assertSame(1, $bytile['hongi']['first']);
    }

    /**
     * The group filter limits the learners; a teacher without accessallgroups in separate groups sees only their group.
     */
    public function test_group_scope(): void {
        global $DB;
        $this->setup_activity(['groupmode' => SEPARATEGROUPS]);
        $this->single_gap();
        $groupa = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => 'Rōpū A']);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => 'Rōpū B']);
        $a = $this->learner();
        $b = $this->learner();
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $a->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb->id, 'userid' => $b->id]);
        $this->answer($a, ['001' => 'g1:toa']);
        $this->answer($b, ['001' => 'g1:hongi']);

        $ingroup = $this->report(report_filter::TYPE_FULL, report_filter::SCOPE_FIRST, (int) $groupa->id);
        $this->assertSame([(int) $a->id], array_keys($ingroup->get_learners()));
        $this->assertCount(2, $this->report(report_filter::TYPE_FULL, report_filter::SCOPE_FIRST, 0)->get_learners());

        // A non-editing teacher without accessallgroups.
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $this->context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $teacher->id]);
        $this->setUser($teacher);
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $this->context));
        $cm = get_fast_modinfo($this->course)->get_cm($this->cm->id);
        $activegroup = groups_get_activity_group($cm, true);
        $this->assertSame((int) $groupa->id, (int) $activegroup);
        $data = $this->report(report_filter::TYPE_FULL, report_filter::SCOPE_FIRST, $activegroup);
        $this->assertSame([(int) $a->id], array_keys($data->get_learners()));
        $sum = report_data::summarise($data->get_responses());
        $this->assertSame([1, 1], [$sum['count'], $sum['correct']]);

        // With no group of their own, they see nobody.
        $none = $this->report(report_filter::TYPE_FULL, report_filter::SCOPE_FIRST, 0);
        $this->assertFalse($none->can_see_any());
        $this->assertSame([], $none->get_learners());
    }

    /**
     * A learner with no sessions is listed as not attempted, with no scores made up.
     */
    public function test_learner_without_data_is_not_attempted(): void {
        $this->setup_activity();
        $this->single_gap();
        $done = $this->learner(['firstname' => 'Aroha', 'lastname' => 'Ngata']);
        $idle = $this->learner(['firstname' => 'Mere', 'lastname' => 'Tipene']);
        $this->answer($done, ['001' => 'g1:toa']);

        $rows = array_column($this->report()->learners(), null, 'userid');
        $this->assertTrue($rows[(int) $done->id]['attempted']);
        $this->assertTrue($rows[(int) $done->id]['complete']);
        $this->assertEqualsWithDelta(100.0, $rows[(int) $done->id]['sentencepct'], 0.0001);
        $this->assertEqualsWithDelta(100.0, $rows[(int) $done->id]['firstpct'], 0.0001);
        $this->assertFalse($rows[(int) $idle->id]['attempted']);
        $this->assertFalse($rows[(int) $idle->id]['complete']);
        $this->assertNull($rows[(int) $idle->id]['sentencepct']);
        $this->assertNull($rows[(int) $idle->id]['gappct']);
        $this->assertNull($rows[(int) $idle->id]['firstpct']);
        $this->assertSame(0, $rows[(int) $idle->id]['submissions']);

        $table = (new report_tables($this->report()))->learners();
        $download = array_column($table->get_download_rows(), null, 'userid');
        $this->assertSame(get_string('report_notattempted', 'mod_missingphrase'), $download[(int) $idle->id]['status']);
        $this->assertSame('', $download[(int) $idle->id]['sentencepct']);

        // The learner drill-down lists the session and never a draft.
        $detail = $this->report()->learner_detail((int) $done->id);
        $this->assertCount(1, $detail['sessions']);
        $this->assertSame('submitted', $detail['sessions'][0]['slots'][0]['status']);
        $this->assertSame('Ka haere au ki te toa ānaianei.', $detail['sessions'][0]['slots'][0]['submittedsentence']);
        $this->assertSame([], $this->report()->learner_detail((int) $idle->id)['sessions']);
    }

    /**
     * Formula injection is neutralised in downloads, and the anonymised download has no identifying fields.
     */
    public function test_downloads_anonymised_and_formula_safe(): void {
        $this->setup_activity();
        $this->single_gap();
        $evil = $this->learner([
            'firstname' => '=HYPERLINK("https://example.com","x")',
            'lastname' => 'Smith',
            'email' => 'evil.learner@example.com',
            'username' => 'evillearner',
        ]);
        $other = $this->learner(['firstname' => 'Aroha', 'lastname' => 'Ngata']);
        $this->answer($evil, ['001' => 'g1:hongi']);
        $this->answer($other, ['001' => 'g1:toa']);
        $tables = new report_tables($this->report());

        $rows = array_column($tables->learners()->get_download_rows(), null, 'userid');
        $this->assertStringStartsWith('\'=HYPERLINK(', $rows[(int) $evil->id]['fullname']);

        $anonymised = $tables->learners(null, true);
        $this->assertArrayNotHasKey('fullname', $anonymised->get_download_columns());
        $this->assertArrayNotHasKey('userid', $anonymised->get_download_columns());
        $this->assertArrayNotHasKey('groups', $anonymised->get_download_columns());
        $rows = $anonymised->get_download_rows();
        $this->assertCount(2, $rows);
        $flat = json_encode($rows, JSON_UNESCAPED_UNICODE);
        foreach (['HYPERLINK', 'Smith', 'evil.learner@example.com', 'evillearner', 'Aroha', 'Ngata'] as $identifying) {
            $this->assertStringNotContainsString($identifying, $flat);
        }
        $this->assertEqualsCanonicalizing(['L001', 'L002'], array_column($rows, 'pseudonym'));
        foreach ($rows as $row) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $row['lastactivity']);
        }

        // Pseudonyms are stable for one salt and in hash order, not id order.
        $one = report_tables::pseudonyms([5, 6, 7], 'salt');
        $this->assertSame($one, report_tables::pseudonyms([7, 6, 5], 'salt'));
        $this->assertEqualsCanonicalizing(['L001', 'L002', 'L003'], array_values($one));

        foreach (['=1+1', '+1+1x', '-x', '@SUM(A1)', "\tx", "\rx"] as $value) {
            $this->assertSame("'" . $value, report_table::csv_safe($value));
        }
        $this->assertSame('-5', report_table::csv_safe('-5'));
        $this->assertSame('toa', report_table::csv_safe('toa'));
        $this->assertSame(3, report_table::csv_safe(3));
    }

    /**
     * Only report roles can read the reports; learners cannot.
     */
    public function test_capabilities(): void {
        $this->setup_activity();
        $student = $this->learner();
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $editor = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        foreach (['viewreports', 'exportreports', 'resetattempts'] as $cap) {
            $this->assertFalse(has_capability('mod/missingphrase:' . $cap, $this->context, $student), $cap);
            $this->assertTrue(has_capability('mod/missingphrase:' . $cap, $this->context, $editor), $cap);
        }
        $this->assertTrue(has_capability('mod/missingphrase:viewreports', $this->context, $teacher));
        $this->assertTrue(has_capability('mod/missingphrase:exportreports', $this->context, $teacher));
        $this->assertFalse(has_capability('mod/missingphrase:resetattempts', $this->context, $teacher));
        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        require_capability('mod/missingphrase:viewreports', $this->context);
    }

    /**
     * Deleting one session, then all of a learner's sessions, with the event.
     */
    public function test_delete_sessions(): void {
        global $DB;
        $this->setup_activity();
        $this->single_gap();
        $user = $this->learner();
        $first = $this->answer($user, ['001' => 'g1:hongi']);
        $this->answer($user, ['001' => 'g1:toa']);
        $other = $this->learner();
        $this->answer($other, ['001' => 'g1:toa']);

        $sink = $this->redirectEvents();
        $count = report_data::delete_sessions($this->instance, $this->cm, $this->context, (int) $user->id, [$first->get_id()]);
        $this->assertSame(1, $count);
        $this->assertFalse($DB->record_exists('missingphrase_attempt', ['id' => $first->get_id()]));
        $this->assertFalse($DB->record_exists('missingphrase_response', ['attemptid' => $first->get_id()]));
        $this->assertSame(1, $DB->count_records('missingphrase_attempt', ['userid' => $user->id]));

        // Another learner's session id is ignored.
        $otherid = (int) $DB->get_field('missingphrase_attempt', 'id', ['userid' => $other->id]);
        $count = report_data::delete_sessions($this->instance, $this->cm, $this->context, (int) $user->id, [$otherid]);
        $this->assertSame(0, $count);

        $this->assertSame(1, report_data::delete_sessions($this->instance, $this->cm, $this->context, (int) $user->id));
        $this->assertSame(0, $DB->count_records('missingphrase_attempt', ['userid' => $user->id]));
        $this->assertSame(1, $DB->count_records('missingphrase_attempt', ['userid' => $other->id]));

        $events = array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \mod_missingphrase\event\sessions_deleted
        ));
        $sink->close();
        $this->assertCount(2, $events);
        $this->assertSame((int) $user->id, (int) $events[0]->relateduserid);
        $this->assertSame(1, (int) $events[0]->other['count']);

        // The learner now counts as not attempted.
        $rows = array_column($this->report()->learners(), null, 'userid');
        $this->assertFalse($rows[(int) $user->id]['attempted']);
    }

    /**
     * Dates filter the responses and the filter keeps only valid parameters.
     */
    public function test_date_filter_and_params(): void {
        $this->setup_activity();
        $this->single_gap();
        $this->answer($this->learner(), ['001' => 'g1:toa']);

        $filter = new report_filter();
        $filter->fromdate = userdate(time() + 3 * DAYSECS, '%Y-%m-%d');
        $data = new report_data($this->instance, $this->cm, $this->context, $filter, false);
        $this->assertSame([], $data->get_responses());
        $filter->fromdate = userdate(time() - 3 * DAYSECS, '%Y-%m-%d');
        $filter->todate = userdate(time(), '%Y-%m-%d');
        $data = new report_data($this->instance, $this->cm, $this->context, $filter, false);
        $this->assertCount(1, $data->get_responses());

        $this->assertSame('', report_filter::clean_date('2026-02-30'));
        $this->assertSame('', report_filter::clean_date('<script>'));
        $this->assertSame('2026-12-03', report_filter::clean_date('2026-12-03'));
        $clean = (new report_filter())->set_choices('bogus', 'bogus', 'bogus');
        $this->assertSame(report_filter::TYPE_FULL, $clean->sessiontype);
        $this->assertSame(report_filter::SCOPE_FIRST, $clean->scope);
        $this->assertSame(report_filter::COMPLETION_ANY, $clean->completion);
        $this->assertSame([], $clean->get_params());
        $this->assertFalse($clean->is_active());
    }

    /**
     * Every report template renders with the data the page gives it, with no missing strings.
     */
    public function test_templates_render(): void {
        global $PAGE;
        // Graded, so the learners table has its grade column too.
        $this->setup_activity(['grade' => 10]);
        $question = $this->three_gap();
        $user = $this->learner(['firstname' => 'Aroha', 'lastname' => 'Ngata']);
        $this->answer($user, ['002' => 'g1:toa|g2:ki|g3:haere']);
        $this->answer($user, ['002' => 'g1:haere|g2:ki|g3:toa']);
        $this->learner();
        $data = $this->report();
        $tables = new report_tables($data);
        $url = new moodle_url('/mod/missingphrase/report.php', ['id' => $this->cm->id]);
        $PAGE->set_url($url);
        $output = $PAGE->get_renderer('core');

        $overview = $data->overview();
        $detail = $data->question_detail((int) $question->qrev->id);
        $learner = $data->learner_detail((int) $user->id);
        $html = [
            $output->render_from_template('mod_missingphrase/report_nav', report_page::nav($url, report_page::MODE_OVERVIEW)),
            $output->render_from_template('mod_missingphrase/report_filters', report_page::filters($data, $url, true)),
            $output->render_from_template('mod_missingphrase/report_overview', report_page::overview($overview)),
            $output->render_from_template('mod_missingphrase/report_question', report_page::question($detail, $url)),
            $output->render_from_template('mod_missingphrase/report_learner', report_page::learner($learner, $url, true)),
            $output->render_from_template('mod_missingphrase/report_definitions', report_page::definitions()),
            report_page::render_table($output, $tables->overview($overview), $url, [], 'none', false),
            report_page::render_table($output, $tables->questions($url), $url, [], 'none'),
            report_page::render_table($output, $tables->gaps(null, $url), $url, [], 'none'),
            report_page::render_table($output, $tables->learners($url), $url, [], 'none'),
            report_page::render_table($output, $tables->confusion($detail), $url, [], 'none', false),
            report_page::render_table($output, $tables->classes($detail), $url, [], 'none', false),
            report_page::render_table($output, $tables->incorrect($detail), $url, [], 'none', false),
        ];
        foreach (report_page::overview_charts($overview, $data->questions()) as $chart) {
            $html[] = $output->render($chart);
        }
        $all = implode("\n", $html);
        $this->assertStringNotContainsString('[[', $all);
        $this->assertStringContainsString('>' . get_string('gradenoun') . '<', $all);
        $this->assertStringContainsString('Ka toa au ki te haere ānaianei.', $all);
        $this->assertStringContainsString('Aroha Ngata', $all);
        $this->assertStringContainsString(get_string('report_classwrongorder', 'mod_missingphrase'), $all);
        $this->assertStringContainsString(get_string('report_deletesession', 'mod_missingphrase'), $all);
        $this->assertStringContainsString(get_string('report_notattempted', 'mod_missingphrase'), $all);
    }
}
