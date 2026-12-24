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
use mod_missingphrase\output\import_review;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Tests of the importer: staging and archive safety, manifest and file-name plans, review choices, apply.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\local\importer
 */
#[CoversClass(importer::class)]
#[CoversClass(import_review::class)]
final class importer_test extends \advanced_testcase {
    /**
     * A course, an editing teacher (the current user) and an activity.
     *
     * @return array [instance, context, course]
     */
    private function setup_activity(): array {
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $instance = $this->getDataGenerator()->create_module('missingphrase', ['course' => $course->id]);
        return [$instance, context_module::instance($instance->cmid), $course];
    }

    /**
     * Put files into a new draft area of the current user, as the import form's file manager does.
     *
     * @param array $files file name => content
     * @return int draft item id
     */
    private function upload(array $files): int {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        foreach ($files as $filename => $content) {
            get_file_storage()->create_file_from_string([
                'contextid' => context_user::instance($USER->id)->id,
                'component' => 'user',
                'filearea' => 'draft',
                'itemid' => $draftid,
                'filepath' => '/',
                'filename' => $filename,
            ], $content);
        }
        return $draftid;
    }

    /**
     * A fixture's content.
     *
     * @param string $name file name in tests/fixtures
     * @return string
     */
    private function fixture(string $name): string {
        global $CFG;
        return file_get_contents($CFG->dirroot . '/mod/missingphrase/tests/fixtures/' . $name);
    }

    /**
     * Build a ZIP with the given entries (names written as given).
     *
     * @param array $entries entry name => content
     * @param callable|null $tweak called with the open ZipArchive before closing
     * @return string the ZIP's bytes
     */
    private function make_zip(array $entries, ?callable $tweak = null): string {
        $path = make_request_directory() . '/upload.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($entries as $name => $content) {
            // Names flagged as UTF-8, as current zip tools write them (unflagged names are read as CP437 by libzip).
            $zip->addFromString($name, $content, \ZipArchive::FL_OVERWRITE | \ZipArchive::FL_ENC_UTF_8);
        }
        if ($tweak) {
            $tweak($zip);
        }
        $zip->close();
        return file_get_contents($path);
    }

    /**
     * Build a ZIP byte by byte, so each entry name is stored exactly as given on every libzip version.
     *
     * Entries are stored uncompressed. With the UTF-8 flag (general purpose bit 11) libzip reads the names as UTF-8;
     * without it, as CP437.
     *
     * @param array $entries entry name => content
     * @param bool $utf8flag whether to set the UTF-8 flag on every entry
     * @return string the ZIP's bytes
     */
    private function raw_zip(array $entries, bool $utf8flag): string {
        $flags = $utf8flag ? 0x0800 : 0;
        $data = '';
        $central = '';
        foreach ($entries as $name => $content) {
            $name = (string) $name;
            $offset = strlen($data);
            // Version, flags, method (stored), time, date (1980-01-01), CRC-32, sizes, name length, extra length.
            $size = strlen($content);
            $common = pack('vvvvvVVVvv', 20, $flags, 0, 0, 0x21, crc32($content), $size, $size, strlen($name), 0);
            $data .= pack('V', 0x04034b50) . $common . $name . $content;
            // Made by MS-DOS, then comment length, disk, internal and external attributes, local header offset.
            $central .= pack('Vv', 0x02014b50, 20) . $common . pack('vvvVV', 0, 0, 0, 0, $offset) . $name;
        }
        $end = pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), strlen($data), 0);
        return $data . $central . $end;
    }

    /**
     * A recording: the generator's MP3 with a distinct trailer.
     *
     * @param string $tag distinguishing text
     * @return string
     */
    private function mp3(string $tag = ''): string {
        return $this->getDataGenerator()->get_plugin_generator('mod_missingphrase')->get_mp3() . 'TAG' . $tag;
    }

    /**
     * Stage, plan and check an upload.
     *
     * @param stdClass $instance activity
     * @param array $files file name => content for the upload area
     * @param string $mode importer::MODE_*
     * @return array [stage result, checked plan]
     */
    private function check(stdClass $instance, array $files, string $mode = importer::MODE_APPEND): array {
        $staged = importer::stage($this->upload($files));
        $plan = importer::build_plan($staged['stageid']);
        $plan = importer::apply_choices($plan, []);
        $plan = importer::check_plan($plan, $instance, $mode, $staged['stageid']);
        return [$staged, $plan];
    }

    /**
     * A video named like a recording is left out of an import, in a ZIP and as a loose file.
     *
     * @return void
     */
    public function test_a_video_is_not_staged_as_a_recording(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $box = fn(string $type, string $content): string => pack('N', strlen($content) + 8) . $type . $content;
        $file = fn(string $handler): string => $box('ftyp', "isom\0\0\2\0")
            . $box('moov', $box('trak', $box('mdia', $box('hdlr', str_repeat("\0", 8) . $handler . str_repeat("\0", 13)))));
        $staged = importer::stage($this->upload([
            'loose.m4a' => $file('vide'),
            'voice.m4a' => $file('soun'),
            'package.zip' => $this->make_zip(['zipped.m4a' => $file('vide'), 'zippedvoice.m4a' => $file('soun')]),
        ]));
        $this->assertSame([], $staged['errors']);
        $names = array_column($staged['rejected'], 'name');
        sort($names);
        $this->assertSame(['loose.m4a', 'zipped.m4a'], $names);
    }

    /**
     * The review page shows each question's status from the package and what the import will do with it.
     */
    public function test_review_shows_the_package_status_and_the_outcome(): void {
        global $CFG, $PAGE;
        $this->resetAfterTest();
        $source = new \ZipArchive();
        $this->assertTrue($source->open($CFG->dirroot . '/mod/missingphrase/tests/fixtures/import_manifest.zip'));
        $entries = [];
        for ($i = 0; $i < $source->numFiles; $i++) {
            $entries[$source->getNameIndex($i)] = $source->getFromIndex($i);
        }
        $source->close();
        $lines = preg_split('/\r?\n/', rtrim($entries['questions.csv'], "\r\n"));
        $lines[0] .= ',status';
        $lines[1] .= ',published';
        $lines[2] .= ',draft';
        $entries['questions.csv'] = implode("\r\n", $lines) . "\r\n";

        [$instance] = $this->setup_activity();
        $mode = importer::MODE_APPEND;
        $staged = importer::stage($this->upload(['set.zip' => $this->make_zip($entries)]));
        $plan = importer::build_plan($staged['stageid']);
        $hash = importer::plan_hash($plan, $staged['stageid']);
        $plan = importer::check_plan(importer::apply_choices($plan, []), $instance, $mode, $staged['stageid']);
        $this->assertFalse($plan['blocked']);
        $review = new import_review((int) $instance->cmid, $staged['stageid'], $mode, $plan, $hash, [], true, 0);
        $output = $PAGE->get_renderer('core');
        $context = $review->export_for_template($output);

        [$published, $draft] = $context['items'];
        $this->assertTrue($published['statuspublished']);
        $this->assertFalse($published['statusdraft']);
        $this->assertSame(get_string('importoutcome_publish', 'mod_missingphrase'), $published['outcome']);
        $this->assertTrue($draft['statusdraft']);
        $this->assertFalse($draft['statuspublished']);
        $this->assertSame(get_string('importoutcome_draft', 'mod_missingphrase'), $draft['outcome']);

        $html = $output->render_from_template('mod_missingphrase/import_review', $context);
        $this->assertStringContainsString(s(get_string('importoutcome_draft', 'mod_missingphrase')), $html);
        $this->assertStringContainsString(s(get_string('importoutcome_publish', 'mod_missingphrase')), $html);
        $this->assertStringContainsString(get_string('importstatusdraft', 'mod_missingphrase') . '</span>', $html);
        $this->assertStringContainsString(get_string('importstatuspublished', 'mod_missingphrase') . '</span>', $html);
        $this->assertStringNotContainsString('[[', $html);

        // File-name matches are drafts, whatever the box says.
        $staged = importer::stage($this->upload(['names.zip' => $this->fixture('import_filenames.zip')]));
        $plan = importer::build_plan($staged['stageid']);
        $hash = importer::plan_hash($plan, $staged['stageid']);
        $plan = importer::check_plan(importer::apply_choices($plan, []), $instance, $mode, $staged['stageid']);
        $review = new import_review((int) $instance->cmid, $staged['stageid'], $mode, $plan, $hash, [], true, 0);
        foreach ($review->export_for_template($output)['items'] as $item) {
            $this->assertTrue($item['statusdraft']);
            $this->assertSame(get_string('importoutcome_filenames', 'mod_missingphrase'), $item['outcome']);
        }
    }

    /**
     * The codes of a list of messages.
     *
     * @param array $messages messages
     * @return string[]
     */
    private function codes(array $messages): array {
        return array_column($messages, 'code');
    }

    public function test_manifest_import_multigap_shared_media_macrons_and_quoting(): void {
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        [$staged, $plan] = $this->check($instance, ['set.zip' => $this->fixture('import_manifest.zip')]);

        $this->assertSame([], $staged['errors']);
        $this->assertSame(importer::SOURCE_MANIFEST, $plan['source']);
        $this->assertFalse($plan['blocked'], json_encode($plan['errors']));
        $this->assertCount(2, $plan['items']);
        [$one, $two] = $plan['items'];
        // Ids are strings with their leading zeroes.
        $this->assertSame('001', $one['qid']);
        $this->assertSame('002', $two['qid']);
        // Quoted commas and doubled quotes; macrons kept.
        $this->assertSame('Kai, inu', $one['title']);
        $this->assertSame('He "tauira" tēnei', $two['title']);
        $this->assertSame('Ka haere au ki te {g1} ānaianei.', $one['sentence']);
        $this->assertSame(['g1' => 'haere', 'g2' => 'ki', 'g3' => 'toa'], $two['answer']);
        $this->assertSame(2.0, $two['weight']);
        $this->assertSame([], $plan['unused']);

        $result = importer::apply($context, $instance, $staged['stageid'], $plan, importer::MODE_APPEND, true);
        $this->assertSame(['created' => 2, 'updated' => 0, 'removed' => 0], $result);
        $this->assertSame([], importer::get_staged_files($staged['stageid']));

        $questions = array_values(questions::get_questions((int) $instance->id));
        $this->assertSame(['001', '002'], array_map(fn($q) => (string) $q->qid, $questions));
        foreach ($questions as $question) {
            $this->assertTrue(questions::is_playable($context, $question));
        }
        $rev1 = questions::get_revision((int) $questions[0]->currentrevid);
        $rev2 = questions::get_revision((int) $questions[1]->currentrevid);
        $this->assertSame('Ka haere au ki te toa ānaianei.', questions::model_sentence($rev1));
        $this->assertSame('Ka haere au ki te toa ānaianei.', questions::model_sentence($rev2));
        $this->assertSame('I am going to the shop now.', $rev1->hint);
        // The shared complete recording and the shared tile recording have the same content in both questions.
        $full1 = media::get_file($context, media::AREA_FULL, (int) $rev1->id);
        $full2 = media::get_file($context, media::AREA_FULL, (int) $rev2->id);
        $this->assertSame($full1->get_contenthash(), $full2->get_contenthash());
        $toa1 = null;
        $toa2 = null;
        foreach (questions::get_tiles((int) $rev1->id) as $tile) {
            if ($tile->tileid === 'toa') {
                $toa1 = media::get_file($context, media::AREA_TILE, (int) $tile->id);
            }
        }
        foreach (questions::get_tiles((int) $rev2->id) as $tile) {
            if ($tile->tileid === 'toa') {
                $toa2 = media::get_file($context, media::AREA_TILE, (int) $tile->id);
            }
        }
        $this->assertSame($toa1->get_contenthash(), $toa2->get_contenthash());
        // Tile order follows tiles.csv.
        $tileids = array_values(array_map(fn($t) => $t->tileid, questions::get_tiles((int) $rev2->id)));
        $this->assertSame(['toa', 'haere', 'ki'], $tileids);
    }

    public function test_manifest_status_never_overrides_an_unticked_publish(): void {
        global $CFG;
        $this->resetAfterTest();
        $source = new \ZipArchive();
        $this->assertTrue($source->open($CFG->dirroot . '/mod/missingphrase/tests/fixtures/import_manifest.zip'));
        $entries = [];
        for ($i = 0; $i < $source->numFiles; $i++) {
            $entries[$source->getNameIndex($i)] = $source->getFromIndex($i);
        }
        $source->close();
        // A status column: 001 says published, 002 says draft.
        // The fixture uses CRLF line ends: split on them so the column goes before the CR.
        $lines = preg_split('/\r?\n/', rtrim($entries['questions.csv'], "\r\n"));
        $lines[0] .= ',status';
        $lines[1] .= ',published';
        $lines[2] .= ',draft';
        $entries['questions.csv'] = implode("\r\n", $lines) . "\r\n";
        $zip = $this->make_zip($entries);

        $cases = [
            0 => ['001' => questions::STATUS_DRAFT, '002' => questions::STATUS_DRAFT],
            1 => ['001' => questions::STATUS_PUBLISHED, '002' => questions::STATUS_DRAFT],
        ];
        foreach ($cases as $publish => $expected) {
            [$instance, $context] = $this->setup_activity();
            [$staged, $plan] = $this->check($instance, ['set.zip' => $zip]);
            $this->assertFalse($plan['blocked'], json_encode([$plan['errors'], array_column($plan['items'], 'errors')]));
            importer::apply($context, $instance, $staged['stageid'], $plan, importer::MODE_APPEND, (bool) $publish);
            foreach ($expected as $qid => $status) {
                $question = questions::get_question_by_qid((int) $instance->id, (string) $qid);
                $this->assertSame($status, (int) $question->status, "publish={$publish} qid={$qid}");
            }
        }
    }

    public function test_filename_matching_makes_drafts_and_preselects_the_marked_tile(): void {
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        [$staged, $plan] = $this->check($instance, ['names.zip' => $this->fixture('import_filenames.zip')]);

        $this->assertSame(importer::SOURCE_FILENAMES, $plan['source']);
        $this->assertSame([['name' => 'notes.txt', 'code' => 'importrejected_type']], $staged['rejected']);
        $this->assertCount(2, $plan['items']);
        $this->assertSame('toa', $plan['items'][0]['correcttile']);
        $this->assertNull($plan['items'][1]['correcttile']);
        // Nothing is guessed: no sentence, no labels.
        $this->assertSame('', $plan['items'][0]['sentence']);
        $this->assertSame(['', ''], array_column($plan['items'][0]['tiles'], 'label'));
        $this->assertSame(['hongi', 'toa'], array_column($plan['items'][0]['tiles'], 'tileid'));
        $this->assertNotEmpty($plan['items'][0]['problems']);
        $this->assertFalse($plan['blocked']);

        // The teacher writes the sentence and labels of the first item; the marked tile fills its single gap.
        $plan = importer::build_plan($staged['stageid']);
        $plan = importer::apply_choices($plan, [0 => [
            'sentence' => 'Ka haere au ki te {g1} ānaianei.',
            'labels' => [0 => 'hongi', 1 => 'toa'],
            'map' => [],
        ]]);
        $plan = importer::check_plan($plan, $instance, importer::MODE_APPEND, $staged['stageid']);
        $this->assertSame(['g1' => 'toa'], $plan['items'][0]['answer']);
        $this->assertSame([], $plan['items'][0]['problems']);

        $result = importer::apply($context, $instance, $staged['stageid'], $plan, importer::MODE_APPEND, true);
        $this->assertSame(2, $result['created']);
        foreach (questions::get_questions((int) $instance->id) as $question) {
            // File-name matches are always drafts, even when complete.
            $this->assertSame(questions::STATUS_DRAFT, (int) $question->status);
        }
        $first = questions::get_question_by_qid((int) $instance->id, '001');
        $this->assertSame([], questions::get_problems($context, $first));
    }

    public function test_review_choices_map_a_multigap_item(): void {
        $this->resetAfterTest();
        [$instance] = $this->setup_activity();
        $staged = importer::stage($this->upload(['names.zip' => $this->fixture('import_filenames.zip')]));
        $plan = importer::build_plan($staged['stageid']);
        // Tiles of 002 in natural order: haere, ki, toa.
        $plan = importer::apply_choices($plan, [1 => [
            'sentence' => 'Ka {g1} au {g2} te {g3} ānaianei.',
            'labels' => [0 => 'haere', 1 => 'ki', 2 => 'toa'],
            'map' => ['g1' => 0, 'g2' => 1, 'g3' => 2],
        ]]);
        $this->assertSame(['g1' => 'haere', 'g2' => 'ki', 'g3' => 'toa'], $plan['items'][1]['answer']);
        $plan = importer::check_plan($plan, $instance, importer::MODE_APPEND, $staged['stageid']);
        $this->assertSame([], $plan['items'][1]['problems']);
    }

    public function test_invalid_manifest_is_refused_without_falling_back_to_file_names(): void {
        $this->resetAfterTest();
        [$instance] = $this->setup_activity();
        $mp3 = $this->mp3();
        // A questions.csv without correct_tiles, next to files that file-name matching would accept.
        $zip = $this->make_zip([
            'questions.csv' => "question_id,sentence_template,promptaudio,fullaudio\n001,Ka {g1}.,001-prompt.mp3,001-full.mp3\n",
            'tiles.csv' => "question_id,tile_id,text,audio\n001,a,a,001-a.mp3\n",
            '001-prompt.mp3' => $mp3,
            '001-full.mp3' => $mp3,
            '001-a.mp3' => $mp3,
            '001-b_x.mp3' => $mp3,
        ]);
        [, $plan] = $this->check($instance, ['bad.zip' => $zip]);
        $this->assertSame(importer::SOURCE_MANIFEST, $plan['source']);
        $this->assertContains('importerror_csvcolumns', $this->codes($plan['errors']));
        $this->assertSame([], $plan['items']);
        $this->assertTrue($plan['blocked']);

        // A tiles.csv alone is a manifest too: an error, not a file-name import.
        [, $plan] = $this->check($instance, [
            'tiles.csv' => "question_id,tile_id,text,audio\n001,a,a,001-a.mp3\n",
            '001-prompt.mp3' => $mp3,
            '001-a.mp3' => $mp3,
        ]);
        $this->assertSame(importer::SOURCE_MANIFEST, $plan['source']);
        $this->assertSame(['importerror_noquestionscsv'], $this->codes($plan['errors']));
        $this->assertTrue($plan['blocked']);
    }

    public function test_unsupported_manifest_version_is_refused(): void {
        $this->resetAfterTest();
        [$instance] = $this->setup_activity();
        $zip = $this->fixture('import_manifest.zip');
        $path = make_request_directory() . '/v2.zip';
        file_put_contents($path, $zip);
        $archive = new \ZipArchive();
        $this->assertTrue($archive->open($path));
        $archive->addFromString('manifest.json', '{"format": "mod_missingphrase", "version": 2}');
        $archive->close();
        [, $plan] = $this->check($instance, ['v2.zip' => file_get_contents($path)]);
        $this->assertSame(['importerror_version'], $this->codes($plan['errors']));
        $this->assertTrue($plan['blocked']);

        [, $plan] = $this->check($instance, [
            'manifest.json' => '{"format": "something_else", "version": 1}',
            'questions.csv' => "question_id,sentence_template,promptaudio,fullaudio,correct_tiles\n",
            'tiles.csv' => "question_id,tile_id,text,audio\n",
        ]);
        $this->assertSame(['importerror_format'], $this->codes($plan['errors']));
    }

    public function test_path_traversal_refuses_the_whole_package(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_activity();
        $staged = importer::stage($this->upload(['evil.zip' => $this->fixture('import_malicious.zip')]));
        $this->assertSame(0, $staged['stageid']);
        $this->assertContains('importerror_traversal', $this->codes($staged['errors']));
        $this->assertFalse($DB->record_exists('files', ['filename' => 'evil.mp3']));
    }

    /**
     * Hostile entry names.
     *
     * @return array
     */
    public static function hostile_names_provider(): array {
        return [
            'parent' => ['a/../../x.mp3', 'importerror_traversal'],
            'dot' => ['./x.mp3', 'importerror_traversal'],
            'absolute' => ['/etc/x.mp3', 'importerror_absolutepath'],
            'drive' => ['C:/x.mp3', 'importerror_absolutepath'],
            'backslash' => ['audio\\x.mp3', 'importerror_backslash'],
            'empty part' => ['audio//x.mp3', 'importerror_badpath'],
            'control' => ["x\x01.mp3", 'importerror_badpath'],
        ];
    }

    /**
     * Each unsafe entry name is refused by the name check and by staging.
     *
     * @param string $name entry name
     * @param string $code expected error
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostile_names_provider')]
    public function test_hostile_entry_names_are_refused(string $name, string $code): void {
        $this->resetAfterTest();
        $this->setup_activity();
        $this->assertSame($code, importer::check_entry_name($name));
        $this->assertNull(importer::check_entry_name('audio/001-prompt.mp3'));
        // Hand-built, so the name reaches the importer byte for byte, with the UTF-8 flag and without it (CP437).
        foreach ([true, false] as $utf8flag) {
            $zip = $this->raw_zip([$name => $this->mp3(), 'ok.mp3' => $this->mp3()], $utf8flag);
            // Older libzip (1.7.3, as on Ubuntu 24.04) will not open an archive whose UTF-8-flagged name holds a control
            // byte: open() returns ZIP_ER_INCONS, so the importer refuses the whole archive as unreadable before any
            // entry is read. That is still a refusal. Newer libzip opens it, and the name check must catch the entry.
            $path = make_request_directory() . '/probe.zip';
            file_put_contents($path, $zip);
            $probe = new \ZipArchive();
            $opened = $probe->open($path, \ZipArchive::RDONLY);
            if ($opened === true) {
                $probe->close();
            }
            $control = preg_match('/[\x00-\x1F\x7F]/', $name) === 1;
            $expected = $control && $opened === \ZipArchive::ER_INCONS ? 'importerror_badzip' : $code;
            $staged = importer::stage($this->upload(['hostile.zip' => $zip]));
            $codes = $this->codes($staged['errors']);
            $context = ($utf8flag ? 'UTF-8 flag' : 'no UTF-8 flag') . ', libzip ' . \ZipArchive::LIBZIP_VERSION
                . ', open() = ' . var_export($opened, true) . ', codes: ' . implode(', ', $codes);
            $this->assertSame(0, $staged['stageid'], $context);
            $this->assertContains($expected, $codes, $context);
        }
    }

    public function test_symlinks_duplicates_and_encrypted_entries_are_refused(): void {
        $this->resetAfterTest();
        $this->setup_activity();
        $zip = $this->make_zip(['link.mp3' => '/etc/passwd', 'ok.mp3' => $this->mp3()], function (\ZipArchive $zip) {
            $zip->setExternalAttributesName('link.mp3', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        });
        $staged = importer::stage($this->upload(['link.zip' => $zip]));
        $this->assertSame(['importerror_symlink'], $this->codes($staged['errors']));

        // Paths that differ only in case are ambiguous.
        $zip = $this->make_zip(['Audio/A.mp3' => $this->mp3('1'), 'audio/a.mp3' => $this->mp3('2')]);
        $staged = importer::stage($this->upload(['dup.zip' => $zip]));
        $this->assertSame(['importerror_duplicatepath'], $this->codes($staged['errors']));

        if (!defined('\ZipArchive::EM_AES_256') || !method_exists(\ZipArchive::class, 'setEncryptionName')) {
            return;
        }
        $zip = $this->make_zip(['secret.mp3' => $this->mp3()], function (\ZipArchive $zip) {
            $zip->setEncryptionName('secret.mp3', \ZipArchive::EM_AES_256, 'password');
        });
        $staged = importer::stage($this->upload(['secret.zip' => $zip]));
        $this->assertSame(['importerror_encrypted'], $this->codes($staged['errors']));
    }

    public function test_limits_refuse_the_package(): void {
        $this->resetAfterTest();
        [$instance] = $this->setup_activity();
        $zip = $this->fixture('import_manifest.zip');

        set_config('importmaxfiles', 3, 'mod_missingphrase');
        $staged = importer::stage($this->upload(['set.zip' => $zip]));
        $this->assertSame(['importerror_toomanyfiles'], $this->codes($staged['errors']));
        set_config('importmaxfiles', 0, 'mod_missingphrase');

        set_config('importmaxexpandedbytes', 1000, 'mod_missingphrase');
        $staged = importer::stage($this->upload(['set.zip' => $zip]));
        $this->assertSame(['importerror_toolarge'], $this->codes($staged['errors']));
        set_config('importmaxexpandedbytes', 0, 'mod_missingphrase');

        set_config('importmaxzipbytes', 100, 'mod_missingphrase');
        $staged = importer::stage($this->upload(['set.zip' => $zip]));
        $this->assertSame(['importerror_ziptoolarge'], $this->codes($staged['errors']));
        set_config('importmaxzipbytes', 0, 'mod_missingphrase');

        set_config('importmaxquestions', 1, 'mod_missingphrase');
        [, $plan] = $this->check($instance, ['set.zip' => $zip]);
        $this->assertContains('importerror_toomanyquestions', $this->codes($plan['errors']));
        $this->assertTrue($plan['blocked']);
    }

    public function test_missing_media_and_bad_rows_are_row_errors(): void {
        $this->resetAfterTest();
        [$instance] = $this->setup_activity();
        $mp3 = $this->mp3();
        [, $plan] = $this->check($instance, [
            'questions.csv' => "question_id,sentence_template,promptaudio,fullaudio,correct_tiles,weight\n"
                . "001,Ka {g1}.,p.mp3,missing.mp3,g1:a,1\n"
                . "bad id,Ka {g1}.,p.mp3,p.mp3,g1:a,x\n"
                . "003,Ka {g1}.,p.mp3,p.mp3,g1-a,1\n",
            'tiles.csv' => "question_id,tile_id,text,audio\n001,a,a,p.mp3\n001,b,b,p.mp3\n099,c,c,p.mp3\n",
            'p.mp3' => $mp3,
            'extra.mp3' => $this->mp3('extra'),
        ]);
        $this->assertTrue($plan['blocked']);
        $one = $plan['items'][0];
        $this->assertSame(['importerror_missingmedia'], $this->codes($one['errors']));
        $this->assertSame(importer::QUESTIONS_CSV, $one['errors'][0]['file']);
        $this->assertSame(2, $one['errors'][0]['line']);
        $this->assertStringContainsString('line 2', importer::message_text($one['errors'][0]));
        $this->assertContains('importerror_badqid', $this->codes($plan['items'][1]['errors']));
        $this->assertContains('importerror_badweight', $this->codes($plan['items'][1]['errors']));
        $this->assertContains('importerror_badmapping', $this->codes($plan['items'][2]['errors']));
        $this->assertContains('importerror_unknownquestion', $this->codes($plan['errors']));
        $this->assertSame(['extra.mp3'], $plan['unused']);
        $this->assertContains('importwarn_unused', $this->codes($plan['warnings']));
        // Identical recordings on a distractor are a warning, not an error.
        $this->assertContains('importwarn_sameaudio', $this->codes($one['warnings']));
    }

    public function test_append_refuses_an_existing_question_id(): void {
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_missingphrase');
        $generator->create_question(['missingphraseid' => $instance->id, 'qid' => '001']);
        [$staged, $plan] = $this->check($instance, ['set.zip' => $this->fixture('import_manifest.zip')]);
        $this->assertSame('conflict', $plan['items'][0]['state']);
        $this->assertSame('new', $plan['items'][1]['state']);
        $this->assertSame(['importerror_qidexists'], $this->codes($plan['items'][0]['errors']));
        $this->assertTrue($plan['blocked']);
        $this->expectException(\moodle_exception::class);
        importer::apply($context, $instance, $staged['stageid'], $plan, importer::MODE_APPEND, true);
    }

    public function test_replace_revises_questions_with_learner_data_and_archives_the_rest(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, $context, $course] = $this->setup_activity();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_missingphrase');
        $old = $generator->create_question([
            'missingphraseid' => $instance->id,
            'qid' => '001',
            'sentence' => 'He {g1} tēnei.',
            'tiles' => ['kuri', 'ngeru'],
            'answer' => 'g1:kuri',
        ]);
        $answered = $generator->create_question(['missingphraseid' => $instance->id, 'qid' => '009']);
        $answeredtoo = $generator->create_question(['missingphraseid' => $instance->id, 'qid' => '010']);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator->create_session([
            'missingphraseid' => $instance->id,
            'userid' => $student->id,
            'answers' => ['001' => 'correct', '009' => 'correct', '010' => 'correct'],
            'finish' => true,
        ]);
        // Added after the session: no learner data.
        $fresh = $generator->create_question(['missingphraseid' => $instance->id, 'qid' => '011']);

        [$staged, $plan] = $this->check(
            $instance,
            ['set.zip' => $this->fixture('import_manifest.zip')],
            importer::MODE_REPLACE
        );
        $this->assertFalse($plan['blocked'], json_encode($plan['errors']));
        $this->assertSame('update', $plan['items'][0]['state']);
        $this->assertSame('new', $plan['items'][1]['state']);
        $result = importer::apply($context, $instance, $staged['stageid'], $plan, importer::MODE_REPLACE, true);
        $this->assertSame(['created' => 1, 'updated' => 1, 'removed' => 3], $result);

        // 001 got a second revision; the first, used by the session, is unchanged.
        $revisions = array_values(questions::get_revisions((int) $old->id));
        $this->assertCount(2, $revisions);
        $this->assertSame('He {g1} tēnei.', $revisions[0]->sentence);
        $this->assertSame('Ka haere au ki te {g1} ānaianei.', $revisions[1]->sentence);
        $this->assertSame((int) $revisions[1]->id, (int) questions::get_question((int) $old->id)->currentrevid);
        $this->assertTrue($DB->record_exists('missingphrase_response', ['qrevid' => $revisions[0]->id]));
        // Questions with learner data are archived; the one without is removed.
        $this->assertSame(questions::STATUS_ARCHIVED, (int) questions::get_question((int) $answered->id)->status);
        $this->assertSame(questions::STATUS_ARCHIVED, (int) questions::get_question((int) $answeredtoo->id)->status);
        $this->assertFalse(questions::get_question((int) $fresh->id, IGNORE_MISSING));
        // Display order follows the package.
        $this->assertSame(['001', '002'], array_values(array_map(
            fn($q) => (string) $q->qid,
            questions::get_questions((int) $instance->id)
        )));
    }

    public function test_a_failure_part_way_leaves_no_questions(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        [$instance, $context] = $this->setup_activity();
        [$staged, $plan] = $this->check($instance, ['set.zip' => $this->fixture('import_manifest.zip')]);
        $this->assertFalse($plan['blocked']);
        // A recording only the second question uses disappears after the review: the first question is saved, the
        // second fails.
        $files = importer::get_staged_files($staged['stageid']);
        $files['audio/ki.mp3']->delete();
        try {
            importer::apply($context, $instance, $staged['stageid'], $plan, importer::MODE_APPEND, true);
            $this->fail('The import should have failed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importexpired', $e->errorcode);
        }
        $this->assertFalse($DB->is_transaction_started());
        $this->assertSame(0, $DB->count_records('missingphrase_question', ['missingphraseid' => $instance->id]));
        $this->assertSame(0, $DB->count_records('missingphrase_qrev'));
        $this->assertSame([], importer::get_staged_files($staged['stageid']));
    }

    public function test_parse_csv(): void {
        $csv = "\xEF\xBB\xBFa,b,c\r\n1,\"x, y\",\"He said \"\"kia ora\"\"\"\r\n2,\"two\nlines\",ā\n\n3,,\n";
        $parsed = importer::parse_csv($csv);
        $this->assertNull($parsed['error']);
        $this->assertSame([
            ['line' => 1, 'cells' => ['a', 'b', 'c']],
            ['line' => 2, 'cells' => ['1', 'x, y', 'He said "kia ora"']],
            ['line' => 3, 'cells' => ['2', "two\nlines", 'ā']],
            ['line' => 6, 'cells' => ['3', '', '']],
        ], $parsed['rows']);

        $this->assertSame('importerror_csvquote', importer::parse_csv("a,b\n1,x\"y\n")['error']['code']);
        $this->assertSame(2, importer::parse_csv("a,b\n1,x\"y\n")['error']['line']);
        $this->assertSame('importerror_csvquote', importer::parse_csv("a,b\n\"1\"x,y\n")['error']['code']);
        $this->assertSame('importerror_csvunterminated', importer::parse_csv("a,b\n\"1,y\n")['error']['code']);
        $this->assertSame('importerror_csvencoding', importer::parse_csv("a,b\n\xE2\x28\xA1,y\n")['error']['code']);
    }

    public function test_parse_and_format_mapping(): void {
        $this->assertSame(['g1' => 'toa', 'g2' => 'ki'], importer::parse_mapping(' g1:toa | g2:ki '));
        $this->assertSame([], importer::parse_mapping(''));
        $this->assertNull(importer::parse_mapping('g1=toa'));
        $this->assertNull(importer::parse_mapping('g1:toa|g1:ki'));
        $this->assertNull(importer::parse_mapping('g1:to a'));
        $this->assertNull(importer::parse_mapping('g1:toa||g2:ki'));
        $this->assertSame('g1:haere|g2:ki', importer::format_mapping(['g2' => 'ki', 'g1' => 'haere'], ['g1', 'g2']));
    }

    public function test_review_template_renders(): void {
        global $PAGE;
        $this->resetAfterTest();
        [$instance, $context] = $this->setup_activity();
        $PAGE->set_context($context);
        $mode = importer::MODE_APPEND;
        $staged = importer::stage($this->upload(['set.zip' => $this->fixture('import_manifest.zip')]));
        $plan = importer::build_plan($staged['stageid']);
        $hash = importer::plan_hash($plan, $staged['stageid']);
        $plan = importer::check_plan(importer::apply_choices($plan, []), $instance, $mode, $staged['stageid']);
        $review = new import_review((int) $instance->cmid, $staged['stageid'], $mode, $plan, $hash, [], true, 0);
        $output = $PAGE->get_renderer('core');
        $html = $output->render_from_template('mod_missingphrase/import_review', $review->export_for_template($output));
        $this->assertStringContainsString('Ka haere au ki te toa ānaianei.', $html);
        $this->assertStringContainsString('name="confirmimport"', $html);
        $this->assertStringContainsString('draftfile.php', $html);
        $this->assertStringNotContainsString('[[', $html);

        // File-name matches get inputs.
        $staged = importer::stage($this->upload(['names.zip' => $this->fixture('import_filenames.zip')]));
        $plan = importer::build_plan($staged['stageid']);
        $hash = importer::plan_hash($plan, $staged['stageid']);
        $plan = importer::check_plan(importer::apply_choices($plan, []), $instance, $mode, $staged['stageid']);
        $review = new import_review((int) $instance->cmid, $staged['stageid'], $mode, $plan, $hash, [], true, 0);
        $html = $output->render_from_template('mod_missingphrase/import_review', $review->export_for_template($output));
        $this->assertStringContainsString('name="sentence_0"', $html);
        $this->assertStringContainsString('name="label_0_1"', $html);
        $this->assertStringContainsString('name="updatepreview"', $html);
        $this->assertStringNotContainsString('[[', $html);

        // A refused package: errors, no confirm.
        $plan = [
            'source' => '',
            'errors' => [['code' => 'importerror_traversal', 'a' => '../x', 'file' => null, 'line' => null]],
            'warnings' => [],
            'items' => [],
            'unused' => [],
            'blocked' => true,
        ];
        $review = new import_review((int) $instance->cmid, 0, $mode, $plan, '', [], true, 0);
        $html = $output->render_from_template('mod_missingphrase/import_review', $review->export_for_template($output));
        $this->assertStringContainsString('points outside the archive', $html);
        $this->assertStringNotContainsString('name="confirmimport"', $html);
    }
}
