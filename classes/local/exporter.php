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
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Export of an activity's questions (current revisions of the non-archived questions) as a ZIP in the format
 * {@see importer} reads: questions.csv (display order), tiles.csv (authored tile order), accepted_answers.csv (when any
 * question has alternatives), manifest.json and an audio/ folder. A recording used by several tiles or questions is
 * stored once. No learner data is exported.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class exporter {
    /** @var string Folder of the recordings inside the ZIP. */
    const AUDIO_DIR = 'audio/';
    /** @var string[] questions.csv columns, in order. */
    const QUESTION_HEADER = ['question_id', 'sentence_template', 'promptaudio', 'fullaudio', 'correct_tiles', 'weight', 'lang',
        'title', 'instructions', 'hint', 'feedback_correct', 'feedback_incorrect', 'notes', 'status'];
    /** @var string[] tiles.csv columns, in order. */
    const TILE_HEADER = ['question_id', 'tile_id', 'text', 'audio', 'notes'];
    /** @var string[] accepted_answers.csv columns, in order. */
    const ALT_HEADER = ['question_id', 'answer_id', 'correct_tiles', 'fullaudio'];

    /**
     * The ZIP contents: archive path => stored_file, or => [string content] for the manifests.
     *
     * @param context_module $context module context
     * @param stdClass $instance missingphrase record
     * @return array archive path => stored_file|string[]
     */
    public static function get_archive_files(context_module $context, stdClass $instance): array {
        $files = [];
        $byhash = [];
        $names = [];
        $add = function (?stored_file $file, string $base) use (&$files, &$byhash, &$names): string {
            if (!$file) {
                return '';
            }
            $hash = $file->get_contenthash();
            if (isset($byhash[$hash])) {
                return $byhash[$hash];
            }
            $ext = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) ?: 'bin';
            $path = self::AUDIO_DIR . $base . '.' . $ext;
            $n = 2;
            while (isset($names[strtolower($path)])) {
                $path = self::AUDIO_DIR . $base . '-' . $n++ . '.' . $ext;
            }
            $names[strtolower($path)] = true;
            $byhash[$hash] = $path;
            $files[$path] = $file;
            return $path;
        };

        $qrows = [self::QUESTION_HEADER];
        $trows = [self::TILE_HEADER];
        $arows = [self::ALT_HEADER];
        foreach (questions::get_questions((int) $instance->id) as $question) {
            if (empty($question->currentrevid)) {
                continue;
            }
            $qrev = questions::get_revision((int) $question->currentrevid);
            $qid = (string) $question->qid;
            $gaps = questions::parse_sentence((string) $qrev->sentence)['gaps'];
            $qrows[] = [
                $qid,
                (string) $qrev->sentence,
                $add(media::get_file($context, media::AREA_PROMPT, (int) $qrev->id), $qid . '-prompt'),
                $add(media::get_file($context, media::AREA_FULL, (int) $qrev->id), $qid . '-full'),
                importer::format_mapping(questions::get_answer($qrev), $gaps),
                self::format_number((float) $qrev->weight),
                (string) $qrev->lang,
                (string) $qrev->title,
                (string) $qrev->instructions,
                (string) $qrev->hint,
                (string) $qrev->feedbackcorrect,
                (string) $qrev->feedbackincorrect,
                (string) $qrev->notes,
                (int) $question->status === questions::STATUS_PUBLISHED ? 'published' : 'draft',
            ];
            foreach (questions::get_tiles((int) $qrev->id) as $tile) {
                $trows[] = [
                    $qid,
                    (string) $tile->tileid,
                    (string) $tile->label,
                    $add(media::get_file($context, media::AREA_TILE, (int) $tile->id), $qid . '-' . $tile->tileid),
                    (string) $tile->notes,
                ];
            }
            foreach (questions::get_alts((int) $qrev->id) as $alt) {
                $arows[] = [
                    $qid,
                    (string) $alt->answerid,
                    importer::format_mapping(array_map('strval', questions::decode($alt->answer)), $gaps),
                    $add(media::get_file($context, media::AREA_ALTFULL, (int) $alt->id), $qid . '-' . $alt->answerid . '-full'),
                ];
            }
        }
        $files[importer::QUESTIONS_CSV] = [self::to_csv($qrows)];
        $files[importer::TILES_CSV] = [self::to_csv($trows)];
        if (count($arows) > 1) {
            $files[importer::ALTS_CSV] = [self::to_csv($arows)];
        }
        $files[importer::MANIFEST_JSON] = [self::manifest_json()];
        return $files;
    }

    /**
     * Content of manifest.json.
     *
     * @return string
     */
    public static function manifest_json(): string {
        return json_encode(['format' => importer::FORMAT, 'version' => importer::VERSION], JSON_PRETTY_PRINT) . "\n";
    }

    /**
     * Write the export ZIP to a file in this request's temporary directory.
     *
     * The caller has checked mod/missingphrase:managequestions.
     *
     * @param context_module $context module context
     * @param stdClass $instance missingphrase record
     * @return string full path of the ZIP
     * @throws moodle_exception exportfailed
     */
    public static function export_to_file(context_module $context, stdClass $instance): string {
        return self::write_zip(self::get_archive_files($context, $instance));
    }

    /**
     * The files of the downloadable template: the three CSV files with their columns and the brief's two example
     * questions (one single-gap, one multi-gap sharing a recording), and manifest.json. No recordings.
     *
     * @return array archive path => string[]
     */
    public static function template_files(): array {
        $q = [
            self::QUESTION_HEADER,
            ['001', 'Ka haere au ki te {g1} ānaianei.', 'audio/001-prompt.mp3', 'audio/full-toa.mp3', 'g1:toa', '1', 'mi',
                '', '', 'I am going to the shop now.', '', '', '', 'published'],
            ['002', 'Ka {g1} au {g2} te {g3} ānaianei.', 'audio/002-prompt.mp3', 'audio/full-toa.mp3',
                'g1:haere|g2:ki|g3:toa', '1', 'mi', '', '', '', '', '', '', 'published'],
        ];
        $t = [
            self::TILE_HEADER,
            ['001', 'hongi', 'hongi', 'audio/hongi.mp3', ''],
            ['001', 'toa', 'toa', 'audio/toa.mp3', ''],
            ['002', 'toa', 'toa', 'audio/toa.mp3', ''],
            ['002', 'haere', 'haere', 'audio/haere.mp3', ''],
            ['002', 'ki', 'ki', 'audio/ki.mp3', ''],
        ];
        return [
            importer::QUESTIONS_CSV => [self::to_csv($q)],
            importer::TILES_CSV => [self::to_csv($t)],
            importer::ALTS_CSV => [self::to_csv([self::ALT_HEADER])],
            importer::MANIFEST_JSON => [self::manifest_json()],
        ];
    }

    /**
     * Write the template ZIP to a temporary file.
     *
     * @return string full path of the ZIP
     * @throws moodle_exception exportfailed
     */
    public static function template_to_file(): string {
        return self::write_zip(self::template_files());
    }

    /**
     * Write files to a ZIP in this request's temporary directory.
     *
     * @param array $files archive path => stored_file|string[]
     * @return string full path
     * @throws moodle_exception exportfailed
     */
    private static function write_zip(array $files): string {
        $path = make_request_directory() . '/missingphrase.zip';
        $packer = get_file_packer('application/zip');
        if (!$packer->archive_to_pathname($files, $path)) {
            throw new moodle_exception('exportfailed', 'mod_missingphrase');
        }
        return $path;
    }

    /**
     * The download file name: missing_phrase_<activity name>.zip, with only safe characters.
     *
     * @param stdClass $instance missingphrase record
     * @param context_module $context module context
     * @return string
     */
    public static function get_filename(stdClass $instance, context_module $context): string {
        $name = format_string($instance->name, true, ['context' => $context, 'escape' => false]);
        $name = \core_text::strtolower(clean_filename($name));
        $name = trim(preg_replace('/[^\p{L}\p{N}]+/u', '_', $name), '_');
        $name = \core_text::substr($name, 0, 40);
        return 'missing_phrase' . ($name === '' ? '' : '_' . $name) . '.zip';
    }

    /**
     * CSV text of rows (RFC 4180, UTF-8 without a byte order mark, CRLF line ends).
     *
     * A cell starting with = + - or @ gets a leading ' (\core\dataformat::escape_spreadsheet_formula()), so a
     * spreadsheet shows text instead of running a formula; the importer removes it again.
     *
     * @param array[] $rows rows of cells
     * @return string
     */
    public static function to_csv(array $rows): string {
        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            $row = array_map(fn($cell) => \core\dataformat::escape_spreadsheet_formula((string) $cell), $row);
            fputcsv($handle, $row, ',', '"', '', "\r\n");
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }

    /**
     * A number without trailing zeroes ("1", "0.5").
     *
     * @param float $value number
     * @return string
     */
    private static function format_number(float $value): string {
        $text = rtrim(rtrim(sprintf('%.5F', $value), '0'), '.');
        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
