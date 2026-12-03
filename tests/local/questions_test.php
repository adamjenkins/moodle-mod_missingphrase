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
use mod_missingphrase\output\questions_page;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Tests of the question bank of an activity: sentence parsing, validation, revisions, files, order, publish, delete.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\local\questions
 */
#[CoversClass(questions::class)]
#[CoversClass(questions_page::class)]
final class questions_test extends \advanced_testcase {
    /**
     * An activity in a new course, with the admin as the current user.
     *
     * @return array [instance, context, course]
     */
    private function setup_activity(): array {
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $instance = $this->getDataGenerator()->create_module('missingphrase', ['course' => $course->id]);
        return [$instance, context_module::instance($instance->cmid), $course];
    }

    /**
     * The plugin generator.
     *
     * @return \mod_missingphrase_generator
     */
    private function generator(): \mod_missingphrase_generator {
        return $this->getDataGenerator()->get_plugin_generator('mod_missingphrase');
    }

    /**
     * A complete spec of a one-gap question.
     *
     * @param string $qid question id
     * @return stdClass
     */
    private function spec(string $qid = '001'): stdClass {
        $mp3 = $this->generator()->get_mp3();
        return (object) [
            'qid' => $qid,
            'sentence' => 'Ka haere au ki te {g1} ānaianei.',
            'answer' => ['g1' => 'toa'],
            'tiles' => [
                (object) ['tileid' => 'hongi', 'label' => 'hongi', 'audio' => ['string' => $mp3 . 'hongi']],
                (object) ['tileid' => 'toa', 'label' => 'toa', 'audio' => ['string' => $mp3 . 'toa']],
            ],
            'promptaudio' => ['string' => $mp3 . 'prompt'],
            'fullaudio' => ['string' => $mp3 . 'full'],
            'status' => questions::STATUS_PUBLISHED,
        ];
    }

    /**
     * The codes of a list of problems.
     *
     * @param array $problems problems
     * @return string[]
     */
    private function codes(array $problems): array {
        return array_column($problems, 'code');
    }

    public function test_parse_sentence(): void {
        $parsed = questions::parse_sentence('Ka {g1} au {g2} te {g3} ānaianei.');
        $this->assertSame(['g1', 'g2', 'g3'], $parsed['gaps']);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['type' => 'text', 'text' => 'Ka '], $parsed['segments'][0]);
        $this->assertSame(['type' => 'gap', 'gapid' => 'g1'], $parsed['segments'][1]);
        $this->assertSame(['type' => 'text', 'text' => ' ānaianei.'], end($parsed['segments']));

        // A gap at the start, a lone brace, a bad id and a repeated gap.
        $parsed = questions::parse_sentence('{a} { b } {a} } {');
        $this->assertSame(['a'], $parsed['gaps']);
        $this->assertSame(['problem_badgapid', 'problem_duplicategap'], $this->codes($parsed['errors']));
        $this->assertSame(['type' => 'gap', 'gapid' => 'a'], $parsed['segments'][0]);

        $this->assertSame([], questions::parse_sentence('No gaps here.')['gaps']);
    }

    /**
     * Specs and the problems they have.
     *
     * @return array
     */
    public static function validate_spec_provider(): array {
        return [
            'complete' => [[], []],
            'bad qid' => [['qid' => 'a b'], ['problem_badqid']],
            'no sentence' => [['sentence' => ''], ['problem_nosentence']],
            'no gaps' => [['sentence' => 'Kia ora.', 'answer' => []], ['problem_nogaps']],
            'bad weight' => [['weight' => -1], ['problem_badweight']],
            'too few tiles' => [['tiles' => [['tileid' => 'toa', 'label' => 'toa']]], ['problem_toofewtiles']],
            'duplicate tile' => [
                ['tiles' => [['tileid' => 'toa', 'label' => 'toa'], ['tileid' => 'toa', 'label' => 'hongi']]],
                ['problem_duplicatetile'],
            ],
            'no label' => [
                ['tiles' => [['tileid' => 'toa', 'label' => 'toa'], ['tileid' => 'hongi', 'label' => '']]],
                ['problem_nolabel'],
            ],
            'alternative equals answer' => [
                ['alts' => [['answerid' => 'a2', 'answer' => ['g1' => 'toa']]]],
                ['problem_altiscanonical'],
            ],
        ];
    }

    /**
     * validate_spec() reports each kind of problem.
     *
     * @param array $changes spec fields to change
     * @param array $expected problem codes expected among the result
     */
    #[DataProvider('validate_spec_provider')]
    public function test_validate_spec(array $changes, array $expected): void {
        $spec = (object) [
            'qid' => '001',
            'sentence' => 'Ka haere au ki te {g1} ānaianei.',
            'answer' => ['g1' => 'toa'],
            'tiles' => [['tileid' => 'hongi', 'label' => 'hongi'], ['tileid' => 'toa', 'label' => 'toa']],
        ];
        foreach ($changes as $field => $value) {
            $spec->$field = $value;
        }
        $codes = $this->codes(questions::validate_spec($spec));
        if (!$expected) {
            $this->assertSame([], $codes);
        }
        foreach ($expected as $code) {
            $this->assertContains($code, $codes);
        }
    }

    public function test_save_replaces_the_unused_revision_and_keeps_used_ones(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        $id = questions::save($context, $instance, $this->spec());
        $question = questions::get_question($id);
        $this->assertSame(questions::STATUS_PUBLISHED, (int) $question->status);
        $rev = questions::get_revision((int) $question->currentrevid);
        $this->assertSame(1, (int) $rev->revnum);
        $this->assertSame('Ka haere au ki te toa ānaianei.', questions::model_sentence($rev));

        // Not used yet: the revision is replaced (same revision number, new row; the old row and its files go).
        $spec = $this->spec();
        $spec->sentence = 'Kei te {g1} ahau.';
        questions::save($context, $instance, $spec, $id);
        $this->assertSame(1, $DB->count_records('missingphrase_qrev', ['questionid' => $id]));
        $rev = questions::get_revision((int) questions::get_question($id)->currentrevid);
        $this->assertSame(1, (int) $rev->revnum);
        $this->assertSame('Kei te {g1} ahau.', $rev->sentence);
        $this->assertNotNull(media::get_file($context, media::AREA_PROMPT, (int) $rev->id));
        $this->assertCount(2, questions::get_tiles((int) $rev->id));
        $this->assertSame(0, $DB->count_records_select('files', "component = 'mod_missingphrase' AND filearea = 'prompt'
            AND itemid NOT IN (SELECT id FROM {missingphrase_qrev}) AND filename <> '.'"));

        // Used: a new revision, the old one is kept unchanged.
        questions::mark_in_use([(int) $rev->id]);
        $this->assertTrue(questions::has_learner_data($id));
        $spec->sentence = 'Ka haere au ki te {g1}.';
        questions::save($context, $instance, $spec, $id);
        $revisions = array_values(questions::get_revisions($id));
        $this->assertCount(2, $revisions);
        $this->assertSame('Kei te {g1} ahau.', $revisions[0]->sentence);
        $this->assertSame(2, (int) $revisions[1]->revnum);
        $this->assertSame((int) $revisions[1]->id, (int) questions::get_question($id)->currentrevid);
        // The old revision keeps its files.
        $this->assertNotNull(media::get_file($context, media::AREA_PROMPT, (int) $revisions[0]->id));
    }

    /**
     * Repeated tile texts are found for the manual-authoring warning.
     *
     * @return void
     */
    public function test_duplicate_labels(): void {
        $spec = (object) ['tiles' => [
            (object) ['tileid' => 'a', 'label' => 'ki'],
            (object) ['tileid' => 'b', 'label' => 'toa'],
            (object) ['tileid' => 'c', 'label' => ' ki '],
            (object) ['tileid' => 'd', 'label' => ''],
            (object) ['tileid' => 'e', 'label' => ''],
        ]];
        $this->assertSame(['ki'], questions::duplicate_labels($spec));
    }

    public function test_save_refuses_a_taken_or_bad_qid(): void {
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        questions::save($context, $instance, $this->spec('001'));
        try {
            questions::save($context, $instance, $this->spec('001'));
            $this->fail('A taken qid should be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorqidtaken', $e->errorcode);
        }
        $this->expectExceptionMessage(get_string('errorbadqid', 'mod_missingphrase', 'a/b'));
        questions::save($context, $instance, $this->spec('a/b'));
    }

    public function test_files_carry_over_by_tile_id_into_a_new_revision(): void {
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        $id = questions::save($context, $instance, $this->spec());
        $old = questions::get_revision((int) questions::get_question($id)->currentrevid);
        $oldhashes = [];
        foreach (questions::get_tiles((int) $old->id) as $tile) {
            $oldhashes[$tile->tileid] = media::get_file($context, media::AREA_TILE, (int) $tile->id)->get_contenthash();
        }
        $oldfull = media::get_file($context, media::AREA_FULL, (int) $old->id)->get_contenthash();
        questions::mark_in_use([(int) $old->id]);

        // Keep "toa" and the recordings (null source), drop "hongi", add "kai" with a new recording.
        $mp3 = $this->generator()->get_mp3();
        $spec = $this->spec();
        $spec->tiles = [
            (object) ['tileid' => 'toa', 'label' => 'toa', 'audio' => null],
            (object) ['tileid' => 'kai', 'label' => 'kai', 'audio' => ['string' => $mp3 . 'kai']],
        ];
        $spec->promptaudio = null;
        $spec->fullaudio = null;
        questions::save($context, $instance, $spec, $id);

        $new = questions::get_revision((int) questions::get_question($id)->currentrevid);
        $this->assertNotEquals((int) $old->id, (int) $new->id);
        $tiles = [];
        foreach (questions::get_tiles((int) $new->id) as $tile) {
            $tiles[$tile->tileid] = media::get_file($context, media::AREA_TILE, (int) $tile->id)->get_contenthash();
        }
        $this->assertSame(['toa', 'kai'], array_keys($tiles));
        $this->assertSame($oldhashes['toa'], $tiles['toa']);
        $this->assertSame(sha1($mp3 . 'kai'), $tiles['kai']);
        $this->assertSame($oldfull, media::get_file($context, media::AREA_FULL, (int) $new->id)->get_contenthash());
        // The old revision still has its "hongi" recording.
        $hongi = array_values(array_filter(questions::get_tiles((int) $old->id), fn($t) => $t->tileid === 'hongi'))[0];
        $this->assertNotNull(media::get_file($context, media::AREA_TILE, (int) $hongi->id));
    }

    public function test_duplicate_reorder_and_move(): void {
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        $one = $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => '001'])->id;
        $two = $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => '002'])->id;
        $three = $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => '003'])->id;

        $copy = questions::duplicate($context, $instance, (int) $one);
        $copyq = questions::get_question($copy);
        $this->assertSame('001-copy', $copyq->qid);
        $this->assertSame(questions::STATUS_DRAFT, (int) $copyq->status);
        $this->assertSame([(int) $one, $copy, (int) $two, (int) $three], array_keys(questions::get_questions((int) $instance->id)));
        $copyrev = questions::get_revision((int) $copyq->currentrevid);
        $this->assertSame(1, (int) $copyrev->revnum);
        $this->assertCount(2, questions::get_tiles((int) $copyrev->id));
        $this->assertSame('001-copy-2', questions::get_question(questions::duplicate($context, $instance, (int) $one))->qid);

        questions::delete($context, $copy);
        questions::delete($context, (int) questions::get_question_by_qid((int) $instance->id, '001-copy-2')->id);
        questions::move((int) $three, -1);
        $this->assertSame([(int) $one, (int) $three, (int) $two], array_keys(questions::get_questions((int) $instance->id)));
        // Moving past either end changes nothing.
        questions::move((int) $one, -1);
        questions::move((int) $two, 1);
        $this->assertSame([(int) $one, (int) $three, (int) $two], array_keys(questions::get_questions((int) $instance->id)));

        questions::reorder((int) $instance->id, [(int) $two, (int) $one, (int) $three]);
        $this->assertSame([(int) $two, (int) $one, (int) $three], array_keys(questions::get_questions((int) $instance->id)));
        // Every question must be in the new order.
        $this->expectException(\moodle_exception::class);
        questions::reorder((int) $instance->id, [(int) $two, (int) $one]);
    }

    public function test_delete_archives_with_learner_data_and_removes_files_otherwise(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, $context, $course] = $this->setup_activity();
        $answered = $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => '001']);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->generator()->create_session([
            'missingphraseid' => $instance->id,
            'userid' => $student->id,
            'answers' => ['001' => 'correct'],
            'finish' => true,
        ]);
        $unused = $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => '002']);
        $unusedrev = (int) $unused->currentrevid;
        $this->assertNotNull(media::get_file($context, media::AREA_PROMPT, $unusedrev));

        questions::delete($context, (int) $answered->id);
        $archived = questions::get_question((int) $answered->id);
        $this->assertSame(questions::STATUS_ARCHIVED, (int) $archived->status);
        $this->assertTrue($DB->record_exists('missingphrase_qrev', ['questionid' => $answered->id]));
        $this->assertNotNull(media::get_file($context, media::AREA_PROMPT, (int) $archived->currentrevid));
        $this->assertArrayNotHasKey((int) $answered->id, questions::get_questions((int) $instance->id));
        $this->assertArrayHasKey((int) $answered->id, questions::get_questions((int) $instance->id, true));
        $this->assertFalse(questions::set_published($context, (int) $answered->id, true));

        questions::delete($context, (int) $unused->id);
        $this->assertFalse(questions::get_question((int) $unused->id, IGNORE_MISSING));
        $this->assertFalse($DB->record_exists('missingphrase_qrev', ['questionid' => $unused->id]));
        $this->assertNull(media::get_file($context, media::AREA_PROMPT, $unusedrev));
        $this->assertSame(0, $DB->count_records_select(
            'files',
            'contextid = ? AND component = ? AND itemid = ? AND filename <> ?',
            [$context->id, 'mod_missingphrase', $unusedrev, '.']
        ));
    }

    public function test_publishing_is_refused_while_the_question_has_problems(): void {
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        $spec = $this->spec();
        $spec->fullaudio = null;
        $id = questions::save($context, $instance, $spec);
        // Saved, but as a draft.
        $question = questions::get_question($id);
        $this->assertSame(questions::STATUS_DRAFT, (int) $question->status);
        $this->assertContains('problem_nofullaudio', $this->codes(questions::get_problems($context, $question)));
        $this->assertFalse(questions::set_published($context, $id, true));
        $this->assertFalse(questions::is_playable($context, questions::get_question($id)));

        $spec = $this->spec();
        $spec->fullaudio = ['string' => $this->generator()->get_mp3()];
        questions::save($context, $instance, $spec, $id);
        $this->assertSame([], questions::get_problems($context, questions::get_question($id)));
        // The spec asked for publishing, so the save published it.
        $this->assertSame(questions::STATUS_PUBLISHED, (int) questions::get_question($id)->status);
        $this->assertTrue(questions::set_published($context, $id, false));
        $this->assertSame(questions::STATUS_DRAFT, (int) questions::get_question($id)->status);
        $this->assertTrue(questions::set_published($context, $id, true));
    }

    public function test_next_qid_keeps_leading_zeroes(): void {
        $this->resetAfterTest();
        [$instance] = $this->setup_activity();
        $this->assertSame('001', questions::next_qid((int) $instance->id));
        $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => '009']);
        $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => 'intro']);
        $this->assertSame('010', questions::next_qid((int) $instance->id));
    }

    public function test_questions_page_renders(): void {
        global $PAGE;
        $this->resetAfterTest();
        [$instance, $context, $course] = $this->setup_activity();
        $PAGE->set_context($context);
        $output = $PAGE->get_renderer('core');

        $page = new questions_page($instance, (int) $instance->cmid, $context);
        $html = $output->render_from_template('mod_missingphrase/questions', $page->export_for_template($output));
        $this->assertStringContainsString(get_string('noquestionsyet', 'mod_missingphrase'), $html);

        $this->generator()->create_question([
            'missingphraseid' => $instance->id,
            'qid' => '001',
            'title' => 'Toa & "kai"',
        ]);
        $answered = $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => '002']);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->generator()->create_session([
            'missingphraseid' => $instance->id,
            'userid' => $student->id,
            'answers' => ['002' => 'correct'],
            'finish' => true,
        ]);
        questions::delete($context, (int) $answered->id);
        $this->generator()->create_question(['missingphraseid' => $instance->id, 'qid' => '003', 'status' => 0]);

        $page = new questions_page($instance, (int) $instance->cmid, $context);
        $data = $page->export_for_template($output);
        $this->assertCount(2, $data['questions']);
        $html = $output->render_from_template('mod_missingphrase/questions', $data);
        $this->assertStringContainsString('Toa &amp; ', $html);
        $this->assertStringNotContainsString('Toa & "kai"', $html);
        $this->assertStringContainsString('name="sesskey"', $html);
        $this->assertStringContainsString(get_string('statusdraft', 'mod_missingphrase'), $html);
        $this->assertStringContainsString(get_string('questionsarchived', 'mod_missingphrase', 1), $html);
        $this->assertStringNotContainsString('[[', $html);
    }
}
