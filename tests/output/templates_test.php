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

namespace mod_missingphrase\output;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Renders every template of the player (the player shell with its start screen, the question, the feedback and the
 * summary) and checks the start screen's buttons for each learner state.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\output\renderer
 */
#[CoversClass(renderer::class)]
#[CoversClass(player::class)]
#[CoversClass(start_screen::class)]
final class templates_test extends \advanced_testcase {
    /**
     * A course with an activity holding one question, a student and its cm_info.
     *
     * @param array $settings instance settings
     * @param bool $withquestion add a question
     * @return array [course, instance, cm_info, student]
     */
    private function setup_activity(array $settings = [], bool $withquestion = true): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['summary' => '']);
        $instance = $generator->create_module(
            'missingphrase',
            ['course' => $course->id, 'name' => 'Week 3 & sentences', 'intro' => '<p>Listen carefully.</p>'] + $settings
        );
        if ($withquestion) {
            $generator->get_plugin_generator('mod_missingphrase')->create_question(['missingphraseid' => $instance->id]);
        }
        $student = $generator->create_and_enrol($course, 'student');
        $cm = get_fast_modinfo($course)->get_cm((int) $instance->cmid);
        return [$course, $instance, $cm, $student];
    }

    /**
     * The renderer of this plugin.
     *
     * @return renderer
     */
    private function get_renderer(): renderer {
        global $PAGE;
        $PAGE->set_url('/mod/missingphrase/view.php');
        return $PAGE->get_renderer('mod_missingphrase');
    }

    /**
     * Assert a rendered page has no missing strings.
     *
     * @param string $html HTML
     * @return void
     */
    private function assert_no_missing_strings(string $html): void {
        $this->assertStringNotContainsString('[[', $html);
    }

    /**
     * The learner player: the shell, its settings and a Start button; the name escaped once.
     *
     * @return void
     */
    public function test_player_for_a_new_learner(): void {
        $this->resetAfterTest();
        [, $instance, $cm, $student] = $this->setup_activity(['allowskip' => 1, 'feedbackpause' => 4]);
        $this->setUser($student);
        $html = $this->get_renderer()->render_player($instance, $cm);
        $this->assert_no_missing_strings($html);
        $this->assertStringContainsString('data-region="mod-missingphrase-player"', $html);
        $this->assertStringContainsString('data-mode="session"', $html);
        $this->assertStringContainsString('data-allowskip="1"', $html);
        $this->assertStringContainsString('data-feedbackpause="4"', $html);
        $this->assertStringContainsString('Week 3 &amp; sentences', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringContainsString(get_string('subtitle', 'mod_missingphrase'), $html);
        $this->assertStringContainsString('Listen carefully.', $html);
        $this->assertStringContainsString('data-name="start"', $html);
        $this->assertStringNotContainsString('data-name="resume"', $html);
        $this->assertStringNotContainsString(get_string('managequestionslink', 'mod_missingphrase'), $html);
    }

    /**
     * A learner with a session in progress sees Resume and Start a new attempt; after a finished attempt with a wrong
     * answer, Practise difficult sentences.
     *
     * @return void
     */
    public function test_start_screen_states(): void {
        $this->resetAfterTest();
        [, $instance, $cm, $student] = $this->setup_activity();
        /** @var \mod_missingphrase_generator $modgen */
        $modgen = $this->getDataGenerator()->get_plugin_generator('mod_missingphrase');
        $modgen->create_session(['missingphraseid' => $instance->id, 'userid' => $student->id, 'answers' => []]);
        $this->setUser($student);
        $data = (new start_screen($instance, $cm))->export_for_template($this->get_renderer());
        $this->assertSame(['resume', 'startnewattempt'], array_column($data['buttons'], 'action'));
        $html = $this->get_renderer()->render_from_template('mod_missingphrase/start_screen', $data);
        $this->assert_no_missing_strings($html);
        $this->assertStringContainsString(get_string('resume', 'mod_missingphrase'), $html);

        $modgen->create_session([
            'missingphraseid' => $instance->id,
            'userid' => $student->id,
            'answers' => ['001' => 'g1:hongi'],
            'finish' => true,
        ]);
        $data = (new start_screen($instance, $cm))->export_for_template($this->get_renderer());
        $this->assertSame(['startnewattempt', 'practisedifficult'], array_column($data['buttons'], 'action'));
    }

    /**
     * No Start button for a non-editing teacher; editing teachers get the questions link; an empty activity says so.
     *
     * @return void
     */
    public function test_start_screen_for_staff_and_empty_activity(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm] = $this->setup_activity([], false);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $editor = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $this->setUser($editor);
        $data = (new start_screen($instance, $cm))->export_for_template($this->get_renderer());
        $this->assertSame([], $data['buttons']);
        $this->assertNotSame('', $data['questionsurl']);
        $this->assertSame([get_string('noquestions', 'mod_missingphrase')], array_column($data['notices'], 'text'));

        $this->getDataGenerator()->get_plugin_generator('mod_missingphrase')->create_question([
            'missingphraseid' => $instance->id,
        ]);
        $this->setUser($teacher);
        $data = (new start_screen($instance, $cm))->export_for_template($this->get_renderer());
        $this->assertSame([], $data['buttons']);
        $this->assertSame('', $data['questionsurl']);
        $this->assertSame([get_string('cannotattempt', 'mod_missingphrase')], array_column($data['notices'], 'text'));
    }

    /**
     * The preview shell has no start screen and carries the question id.
     *
     * @return void
     */
    public function test_preview_shell(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm] = $this->setup_activity();
        $editor = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($editor);
        $html = $this->get_renderer()->render_preview($instance, $cm, 42);
        $this->assert_no_missing_strings($html);
        $this->assertStringContainsString('data-mode="preview"', $html);
        $this->assertStringContainsString('data-questionid="42"', $html);
        $this->assertStringNotContainsString('data-region="startscreen"', $html);
    }

    /**
     * The question template: gaps are empty buttons with labels that do not reveal the word, tiles carry the language.
     *
     * @return void
     */
    public function test_player_question_template(): void {
        $this->resetAfterTest();
        $html = $this->get_renderer()->render_from_template('mod_missingphrase/player_question', [
            'idprefix' => 'mod-missingphrase-1',
            'slot' => 0,
            'number' => 1,
            'readonly' => false,
            'lang' => 'mi',
            'hasmascot' => true,
            'mascoturl' => 'https://example.com/mascot.png',
            'bubbletext' => 'Listen <b>closely</b>',
            'showinstructions' => false,
            'instructions' => '',
            'title' => '',
            'hint' => 'A shop',
            'hasprompt' => true,
            'segments' => [
                ['isgap' => false, 'istext' => true, 'gapid' => '', 'number' => 0, 'text' => 'Ka haere au ki te '],
                ['isgap' => true, 'istext' => false, 'gapid' => 'g1', 'number' => 1, 'text' => ''],
                ['isgap' => false, 'istext' => true, 'gapid' => '', 'number' => 0, 'text' => ' ānaianei.'],
            ],
            'tiles' => [
                ['id' => 31, 'label' => 'hongi', 'hasaudio' => true],
                ['id' => 32, 'label' => 'toa', 'hasaudio' => true],
            ],
            'allowskip' => true,
        ]);
        $this->assert_no_missing_strings($html);
        $this->assertStringContainsString('aria-label="' . get_string('gapempty', 'mod_missingphrase', 1) . '"', $html);
        $this->assertStringContainsString('lang="mi"', $html);
        $this->assertStringContainsString('data-action="choosetile" data-tileid="32"', $html);
        $this->assertStringContainsString('Listen &lt;b&gt;closely&lt;/b&gt;', $html);
        $this->assertStringContainsString('alt=""', $html);
        $this->assertStringContainsString(get_string('skipquestion', 'mod_missingphrase'), $html);
        $this->assertStringContainsString(get_string('afternote', 'mod_missingphrase'), $html);
    }

    /**
     * The feedback template: words and icons for each outcome, "Model answer" when asked.
     *
     * @return void
     */
    public function test_player_feedback_template(): void {
        $this->resetAfterTest();
        $context = [
            'fullycorrect' => false,
            'submittedsentence' => 'Ka toa au haere te ki ānaianei.',
            'modelsentence' => 'Ka haere au ki te toa ānaianei.',
            'ismodelanswer' => true,
            'gaps' => [
                ['number' => 1, 'selectedlabel' => 'toa', 'correct' => false],
                ['number' => 2, 'selectedlabel' => 'ki', 'correct' => true],
            ],
            'multigap' => true,
            'feedback' => 'Listen <again>',
            'hint' => '',
            'hasfull' => true,
            'lang' => 'mi',
            'preview' => false,
            'readonly' => false,
        ];
        $html = $this->get_renderer()->render_from_template('mod_missingphrase/player_feedback', $context);
        $this->assert_no_missing_strings($html);
        $this->assertStringContainsString(get_string('feedbacknotquite', 'mod_missingphrase'), $html);
        $this->assertStringContainsString(get_string('modelanswer', 'mod_missingphrase'), $html);
        $this->assertStringContainsString(get_string('gapincorrect', 'mod_missingphrase'), $html);
        $this->assertStringContainsString(get_string('gapcorrect', 'mod_missingphrase'), $html);
        $this->assertStringContainsString('Listen &lt;again&gt;', $html);
        $this->assertStringContainsString('data-action="replayfull"', $html);
        $this->assertStringContainsString('data-region="countdown"', $html);

        $context['fullycorrect'] = true;
        $context['ismodelanswer'] = false;
        $context['preview'] = true;
        $html = $this->get_renderer()->render_from_template('mod_missingphrase/player_feedback', $context);
        $this->assertStringContainsString(get_string('feedbackwelldone', 'mod_missingphrase'), $html);
        $this->assertStringContainsString(get_string('correctsentence', 'mod_missingphrase'), $html);
        $this->assertStringContainsString('data-action="previewagain"', $html);
        $this->assertStringNotContainsString('data-region="countdown"', $html);
    }

    /**
     * The summary template: completed count, accuracy, grade, "not answered" and the buttons.
     *
     * @return void
     */
    public function test_summary_template(): void {
        $this->resetAfterTest();
        $item = fn(int $number, string $sentence, bool $submitted, bool $fully, int $correct, int $total) => [
            'number' => $number,
            'sentence' => $sentence,
            'submitted' => $submitted,
            'skipped' => !$submitted,
            'fullycorrect' => $fully,
            'partial' => $submitted && !$fully,
            'correctgaps' => $correct,
            'totalgaps' => $total,
        ];
        $html = $this->get_renderer()->render_from_template('mod_missingphrase/summary', [
            'isrevision' => false,
            'showdetails' => true,
            'total' => 3,
            'submitted' => 2,
            'omitted' => 1,
            'fullycorrect' => 1,
            'percent' => '50',
            'graded' => true,
            'grade' => '3.33',
            'maxgrade' => '10',
            'gradepolicy' => 'Policy text',
            'questions' => [
                $item(1, 'Ka haere au ki te toa ānaianei.', true, true, 1, 1),
                $item(2, 'Kei te pai ahau.', true, false, 1, 2),
                $item(3, '', false, false, 0, 0),
            ],
            'hasomissions' => true,
            'canrevise' => true,
            'canretry' => false,
            'canreview' => true,
            'hasattemptsleft' => false,
            'attemptsleft' => 0,
            'lang' => 'mi',
            'courseurl' => 'https://example.com/course/view.php?id=2',
        ]);
        $this->assert_no_missing_strings($html);
        $this->assertStringContainsString(
            get_string('summarycompleted', 'mod_missingphrase', (object) ['submitted' => 2, 'total' => 3]),
            $html
        );
        $this->assertStringContainsString(
            get_string('summarygrade', 'mod_missingphrase', (object) ['grade' => '3.33', 'max' => '10']),
            $html
        );
        $this->assertStringContainsString(get_string('notanswered', 'mod_missingphrase'), $html);
        $this->assertStringContainsString(
            get_string('resultpartial', 'mod_missingphrase', (object) ['correct' => 1, 'total' => 2]),
            $html
        );
        $this->assertStringContainsString('data-action="practisedifficult"', $html);
        $this->assertStringNotContainsString('data-action="startnewattempt"', $html);
        $this->assertStringNotContainsString(get_string('summarypractice', 'mod_missingphrase'), $html);
    }
}
