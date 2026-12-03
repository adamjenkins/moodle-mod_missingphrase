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
use context_user;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Tests of the exporter: the archive contents and a round trip through the importer into a new activity.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\local\exporter
 */
#[CoversClass(exporter::class)]
#[CoversClass(importer::class)]
final class exporter_test extends \advanced_testcase {
    /**
     * A recording with a distinct trailer.
     *
     * @param string $tag distinguishing text
     * @return string
     */
    private function mp3(string $tag): string {
        return $this->getDataGenerator()->get_plugin_generator('mod_missingphrase')->get_mp3() . 'TAG' . $tag;
    }

    /**
     * Create an activity in a course.
     *
     * @param stdClass $course course
     * @return array [instance, context]
     */
    private function create_activity(stdClass $course): array {
        $instance = $this->getDataGenerator()->create_module('missingphrase', ['course' => $course->id]);
        return [$instance, context_module::instance($instance->cmid)];
    }

    /**
     * Fill an activity with a multi-gap question with an alternative, a single-gap question sharing a recording, an
     * id with a leading hyphen and a draft without a complete recording.
     *
     * @param stdClass $instance activity
     * @param context_module $context its context
     * @return void
     */
    private function fill(stdClass $instance, context_module $context): void {
        $shared = $this->mp3('shared');
        questions::save($context, $instance, (object) [
            'qid' => '002',
            'title' => 'Te toa, "tuatahi"',
            'sentence' => 'Ka {g1} au {g2} te {g3} ānaianei.',
            'instructions' => "Whiriwhiria ngā kupu.\nE toru ngā āputa.",
            'lang' => 'mi',
            'notes' => 'Teacher only',
            'hint' => 'I am going to the shop now.',
            'feedbackcorrect' => 'Ka pai!',
            'feedbackincorrect' => 'Whakamātau anō.',
            'weight' => 2.5,
            'answer' => ['g1' => 'haere', 'g2' => 'ki', 'g3' => 'toa'],
            'tiles' => [
                (object) ['tileid' => 'toa', 'label' => 'toa', 'notes' => 'shop', 'audio' => ['string' => $shared]],
                (object) ['tileid' => 'haere', 'label' => 'haere', 'notes' => '', 'audio' => ['string' => $this->mp3('haere')]],
                (object) ['tileid' => 'ki', 'label' => 'ki', 'notes' => '', 'audio' => ['string' => $this->mp3('ki')]],
                (object) ['tileid' => 'hoki', 'label' => 'hoki', 'notes' => '', 'audio' => ['string' => $this->mp3('hoki')]],
            ],
            'alts' => [
                (object) [
                    'answerid' => 'a2',
                    'answer' => ['g1' => 'hoki', 'g2' => 'ki', 'g3' => 'toa'],
                    'fullaudio' => ['string' => $this->mp3('altfull')],
                ],
            ],
            'promptaudio' => ['string' => $this->mp3('p2')],
            'fullaudio' => ['string' => $this->mp3('full2')],
            'status' => questions::STATUS_PUBLISHED,
        ]);
        questions::save($context, $instance, (object) [
            'qid' => '-01',
            'sentence' => '=Ka haere au ki te {g1}.',
            'lang' => 'mi',
            'weight' => 1,
            'answer' => ['g1' => 'toa'],
            'tiles' => [
                (object) ['tileid' => 'hongi', 'label' => 'hongi', 'audio' => ['string' => $this->mp3('hongi')]],
                (object) ['tileid' => 'toa', 'label' => 'toa', 'audio' => ['string' => $shared]],
            ],
            'promptaudio' => ['string' => $this->mp3('p1')],
            'fullaudio' => ['string' => $shared],
            'status' => questions::STATUS_PUBLISHED,
        ]);
        questions::save($context, $instance, (object) [
            'qid' => '003',
            'sentence' => 'He {g1} tēnei.',
            'answer' => ['g1' => 'kuri'],
            'tiles' => [
                (object) ['tileid' => 'kuri', 'label' => 'kurī', 'audio' => ['string' => $this->mp3('kuri')]],
                (object) ['tileid' => 'ngeru', 'label' => 'ngeru', 'audio' => ['string' => $this->mp3('ngeru')]],
            ],
            'promptaudio' => ['string' => $this->mp3('p3')],
            'fullaudio' => null,
            'status' => questions::STATUS_DRAFT,
        ]);
    }

    /**
     * Everything the round trip must keep, per question in display order.
     *
     * @param stdClass $instance activity
     * @param context_module $context its context
     * @return array
     */
    private function snapshot(stdClass $instance, context_module $context): array {
        $hash = function (string $area, int $itemid) use ($context): ?string {
            $file = media::get_file($context, $area, $itemid);
            return $file ? $file->get_contenthash() : null;
        };
        $out = [];
        foreach (questions::get_questions((int) $instance->id) as $question) {
            $qrev = questions::get_revision((int) $question->currentrevid);
            $tiles = [];
            foreach (questions::get_tiles((int) $qrev->id) as $tile) {
                $tiles[] = [$tile->tileid, $tile->label, $tile->notes, $hash(media::AREA_TILE, (int) $tile->id)];
            }
            $alts = [];
            foreach (questions::get_alts((int) $qrev->id) as $alt) {
                $alts[] = [$alt->answerid, questions::decode($alt->answer), $hash(media::AREA_ALTFULL, (int) $alt->id)];
            }
            $out[] = [
                'qid' => $question->qid,
                'status' => (int) $question->status,
                'title' => $qrev->title,
                'sentence' => $qrev->sentence,
                'instructions' => $qrev->instructions,
                'lang' => $qrev->lang,
                'notes' => $qrev->notes,
                'hint' => $qrev->hint,
                'feedbackcorrect' => $qrev->feedbackcorrect,
                'feedbackincorrect' => $qrev->feedbackincorrect,
                'weight' => (float) $qrev->weight,
                'answer' => questions::get_answer($qrev),
                'tiles' => $tiles,
                'alts' => $alts,
                'prompt' => $hash(media::AREA_PROMPT, (int) $qrev->id),
                'full' => $hash(media::AREA_FULL, (int) $qrev->id),
            ];
        }
        return $out;
    }

    public function test_archive_contents(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        [$instance, $context] = $this->create_activity($course);
        $this->fill($instance, $context);

        $files = exporter::get_archive_files($context, $instance);
        $this->assertArrayHasKey(importer::QUESTIONS_CSV, $files);
        $this->assertArrayHasKey(importer::TILES_CSV, $files);
        $this->assertArrayHasKey(importer::ALTS_CSV, $files);
        $manifest = json_decode($files[importer::MANIFEST_JSON][0], true);
        $this->assertSame(['format' => 'mod_missingphrase', 'version' => 1], $manifest);
        // A recording used by several tiles and questions is stored once.
        $audio = array_filter($files, fn($f) => $f instanceof \stored_file);
        $hashes = array_map(fn(\stored_file $f) => $f->get_contenthash(), $audio);
        $this->assertSame(count($hashes), count(array_unique($hashes)));
        // Seven files for 002, two new for -01 (the rest shared), three for 003.
        $this->assertCount(12, $audio);
        foreach (array_keys($audio) as $path) {
            $this->assertStringStartsWith(exporter::AUDIO_DIR, $path);
        }
        // No learner data, and the formula guard on a cell starting with "-" or "=".
        $csv = $files[importer::QUESTIONS_CSV][0];
        $this->assertStringContainsString("'-01", $csv);
        $this->assertStringContainsString("'=Ka haere", $csv);
        $this->assertStringContainsString('g1:haere|g2:ki|g3:toa', $csv);
        $this->assertStringStartsWith('question_id,sentence_template,promptaudio,fullaudio,correct_tiles,weight,lang', $csv);
        $filename = exporter::get_filename((object) ['name' => 'Test activity!'], $context);
        $this->assertSame('missing_phrase_test_activity.zip', $filename);
    }

    public function test_export_then_import_into_a_new_activity_gives_equivalent_content(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        [$source, $sourcecontext] = $this->create_activity($course);
        $this->fill($source, $sourcecontext);
        [$target, $targetcontext] = $this->create_activity($course);

        $zippath = exporter::export_to_file($sourcecontext, $source);
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_pathname([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => 'export.zip',
        ], $zippath);

        $staged = importer::stage($draftid);
        $this->assertSame([], $staged['errors']);
        $this->assertSame([], $staged['rejected']);
        $plan = importer::build_plan($staged['stageid']);
        $plan = importer::check_plan(importer::apply_choices($plan, []), $target, importer::MODE_APPEND, $staged['stageid']);
        $this->assertFalse($plan['blocked'], json_encode([$plan['errors'], array_column($plan['items'], 'errors')]));
        $this->assertSame([], $plan['unused']);
        $result = importer::apply($targetcontext, $target, $staged['stageid'], $plan, importer::MODE_APPEND, true);
        $this->assertSame(3, $result['created']);

        $expected = $this->snapshot($source, $sourcecontext);
        $actual = $this->snapshot($target, $targetcontext);
        $this->assertSame(['002', '-01', '003'], array_column($expected, 'qid'));
        $this->assertEquals($expected, $actual);
        // The draft stays a draft.
        $this->assertSame(questions::STATUS_DRAFT, $actual[2]['status']);
    }

    public function test_template_is_a_valid_package(): void {
        $this->resetAfterTest();
        $files = exporter::template_files();
        $parsed = importer::parse_csv($files[importer::QUESTIONS_CSV][0]);
        $this->assertNull($parsed['error']);
        $this->assertSame(importer::QUESTION_COLUMNS, array_slice($parsed['rows'][0]['cells'], 0, 5));
        $this->assertSame('Ka haere au ki te {g1} ānaianei.', $parsed['rows'][1]['cells'][1]);
        $this->assertFileExists(exporter::template_to_file());
    }
}
