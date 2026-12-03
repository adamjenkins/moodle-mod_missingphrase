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

namespace mod_missingphrase\form;

use context_module;
use context_user;
use mod_missingphrase\local\media;
use mod_missingphrase\local\questions;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the question form's data handling: slots to spec, tile ids, and saving with draft files.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\form\question_form
 */
#[CoversClass(question_form::class)]
final class question_form_test extends \advanced_testcase {
    /**
     * A draft area of the current user holding one file.
     *
     * @param string $content file content
     * @param string $filename file name
     * @return int draft item id
     */
    private function draft(string $content, string $filename = 'clip.mp3'): int {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);
        return $draftid;
    }

    public function test_make_tileid(): void {
        $this->assertSame('totara', question_form::make_tileid('tōtara', 1, []));
        $this->assertSame('ka-pai', question_form::make_tileid('Ka pai!', 1, []));
        $this->assertSame('toa-2', question_form::make_tileid('toa', 2, ['toa']));
        $this->assertSame('toa-3', question_form::make_tileid('toa', 3, ['toa', 'toa-2']));
        $this->assertSame('t4', question_form::make_tileid('?!', 4, []));
        $this->assertTrue(questions::is_valid_id(question_form::make_tileid(str_repeat('ā', 60), 1, [])));
    }

    public function test_build_spec_from_slots(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = (object) [
            'qid' => ' 001 ',
            'sentence' => 'Ka {g1} au {g2} te toa.',
            'label_0' => 'haere',
            'tileid_0' => '',
            'label_1' => '',
            'tileid_1' => '',
            'label_2' => 'ki',
            'tileid_2' => 'ki',
            'label_3' => 'haere',
            'tileid_3' => '',
            'answer_g1' => '0',
            'answer_g2' => '2',
            'altid_0' => '',
            'altmap_0' => 'g1:haere-2|g2:ki',
            'altid_1' => '',
            'altmap_1' => '',
            'weight' => '',
            'publish' => 1,
        ];
        $result = question_form::build_spec($data, 4, 2);
        $spec = $result['spec'];
        $this->assertSame([], $result['errors']);
        // The empty slot is skipped; ids are made from labels and kept unique.
        $this->assertSame([0 => 'haere', 2 => 'ki', 3 => 'haere-2'], $result['slots']);
        $this->assertSame(['haere', 'ki', 'haere-2'], array_column($spec->tiles, 'tileid'));
        $this->assertSame(['g1' => 'haere', 'g2' => 'ki'], $spec->answer);
        $this->assertSame('001', $spec->qid);
        $this->assertSame(1.0, $spec->weight);
        $this->assertSame(questions::STATUS_PUBLISHED, $spec->status);
        $this->assertCount(1, $spec->alts);
        $this->assertSame('alt1', $spec->alts[0]->answerid);
        $this->assertSame(['g1' => 'haere-2', 'g2' => 'ki'], $spec->alts[0]->answer);
        $this->assertSame([], questions::validate_spec($spec));

        // A gap pointing at an empty slot, and a malformed alternative.
        $data->answer_g2 = '1';
        $data->altmap_1 = 'g1 haere';
        $result = question_form::build_spec($data, 4, 2);
        $this->assertArrayHasKey('answer_g2', $result['errors']);
        $this->assertArrayHasKey('altmap_1', $result['errors']);
        $this->assertSame(['g1' => 'haere'], $result['spec']->answer);
    }

    public function test_saving_with_draft_files(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $instance = $this->getDataGenerator()->create_module('missingphrase', ['course' => $course->id]);
        $context = context_module::instance($instance->cmid);
        $mp3 = $this->getDataGenerator()->get_plugin_generator('mod_missingphrase')->get_mp3();

        $data = (object) [
            'qid' => '001',
            'sentence' => 'Ka haere au ki te {g1} ānaianei.',
            'label_0' => 'hongi',
            'tileaudio_0' => $this->draft($mp3 . 'hongi'),
            'label_1' => 'toa',
            'tileaudio_1' => $this->draft($mp3 . 'toa'),
            'answer_g1' => '1',
            'promptaudio' => $this->draft($mp3 . 'prompt'),
            'fullaudio' => $this->draft($mp3 . 'full'),
            'publish' => 1,
        ];
        $result = question_form::build_spec($data, 2, 0);
        $this->assertSame([], $result['errors']);
        $this->assertTrue(media::check_draft(media::AREA_PROMPT, (int) $data->promptaudio));
        $id = questions::save($context, $instance, $result['spec']);
        $question = questions::get_question($id);
        $this->assertSame(questions::STATUS_PUBLISHED, (int) $question->status);
        $this->assertSame([], questions::get_problems($context, $question));
        $qrev = questions::get_revision((int) $question->currentrevid);
        $this->assertSame(sha1($mp3 . 'prompt'), media::get_file($context, media::AREA_PROMPT, (int) $qrev->id)->get_contenthash());

        // The edit form's data round-trips to the same spec.
        $prepared = question_form::prepare_data($context, $instance, $question);
        $this->assertSame('001', $prepared->qid);
        $this->assertSame('Ka haere au ki te {g1} ānaianei.', $prepared->sentence);
        $this->assertSame('toa', $prepared->label_1);
        $this->assertSame('1', (string) $prepared->{'answer_g1'});
    }

    public function test_a_draft_file_of_the_wrong_type_is_refused(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $png = $this->getDataGenerator()->get_plugin_generator('mod_missingphrase')->get_png();
        $this->assertFalse(media::check_draft(media::AREA_PROMPT, $this->draft($png, 'clip.mp3')));
        $this->assertNull(media::check_draft(media::AREA_PROMPT, file_get_unused_draft_itemid()));
    }
}
