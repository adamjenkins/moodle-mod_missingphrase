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
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Bulk import of questions from a ZIP or loose files: stage, plan, review, apply.
 *
 * 1. {@see self::stage()} checks the upload (archive entry count, compressed and expanded sizes, path traversal,
 *    absolute paths, backslashes, symlinks, encrypted entries, case-insensitive duplicate paths, file signatures) and
 *    copies the accepted files into a new draft area of the current user, the "stage". A package with any of these
 *    problems is refused as a whole and the stage is deleted.
 * 2. {@see self::build_plan()} reads the stage: from the manifest (questions.csv, tiles.csv, accepted_answers.csv,
 *    manifest.json) when any manifest file is present, otherwise by file names ({@see self::group_by_filenames()}).
 *    An invalid manifest is an error; it never falls back to file names. The plan is a pure function of the stage,
 *    so the review page and the confirm request build the same plan. {@see self::apply_choices()} applies the
 *    teacher's edits of file-name matched items and {@see self::check_plan()} adds per-question status, problems and
 *    warnings.
 * 3. {@see self::apply()} saves everything in one delegated transaction through {@see questions::save()} and deletes
 *    the stage. Nothing is written to the activity before this step.
 *
 * Manifest format (version 1): questions.csv `question_id,sentence_template,promptaudio,fullaudio,correct_tiles,
 * weight,lang` + optional `title,instructions,hint,feedback_correct,feedback_incorrect,notes,status`; tiles.csv
 * `question_id,tile_id,text,audio` + optional `notes`; optional accepted_answers.csv
 * `question_id,answer_id,correct_tiles,fullaudio`; optional manifest.json `{"format": "mod_missingphrase",
 * "version": 1}`. Mappings are written `g1:toa|g2:ki`. CSV is RFC 4180 (comma separated, double-quoted cells may hold
 * commas, quotes and line breaks), UTF-8 with or without a byte order mark. Ids are strings (leading zeroes kept).
 *
 * File names (no manifest): `NNN-prompt.ext`, `NNN-full.ext`, `NNN-<tileid>.ext`; a `-correct`, `_correct` or `_x`
 * suffix marks the answer of a single-gap item. These make draft questions: the teacher supplies the sentence, the
 * tile labels and the mapping on the review screen (or later in the question form).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class importer {
    /** @var string Import mode: add questions; an existing question id is a conflict. */
    const MODE_APPEND = 'append';
    /** @var string Import mode: update questions with the same id, delete (or archive) the others. */
    const MODE_REPLACE = 'replace';
    /** @var string Plan source: the manifest. */
    const SOURCE_MANIFEST = 'manifest';
    /** @var string Plan source: file names. */
    const SOURCE_FILENAMES = 'filenames';
    /** @var string Question manifest. */
    const QUESTIONS_CSV = 'questions.csv';
    /** @var string Tile manifest. */
    const TILES_CSV = 'tiles.csv';
    /** @var string Alternative answers manifest. */
    const ALTS_CSV = 'accepted_answers.csv';
    /** @var string Format and version file. */
    const MANIFEST_JSON = 'manifest.json';
    /** @var string Format name in manifest.json. */
    const FORMAT = 'mod_missingphrase';
    /** @var int The only supported format version. */
    const VERSION = 1;
    /** @var int Largest accepted manifest file. */
    const MAX_MANIFEST_BYTES = 2097152;
    /** @var string Kind of a staged file: manifest. */
    const KIND_MANIFEST = 'manifest';
    /** @var string Kind of a staged file: audio. */
    const KIND_AUDIO = 'audio';
    /** @var string[] Suffixes (before the extension, lower case) that mark the answer tile of a single-gap item. */
    const CORRECT_MARKERS = ['-correct', '_correct', '_x'];
    /** @var string[] Problem codes that make a question unimportable (save() would drop data). */
    const BLOCKING_PROBLEMS = [
        'problem_badqid',
        'problem_badtileid',
        'problem_duplicatetile',
        'problem_badanswerid',
        'problem_duplicateanswerid',
    ];
    /** @var string[] Columns questions.csv must have. */
    const QUESTION_COLUMNS = ['question_id', 'sentence_template', 'promptaudio', 'fullaudio', 'correct_tiles'];
    /** @var string[] Columns tiles.csv must have. */
    const TILE_COLUMNS = ['question_id', 'tile_id', 'text', 'audio'];
    /** @var string[] Columns accepted_answers.csv must have. */
    const ALT_COLUMNS = ['question_id', 'answer_id', 'correct_tiles'];

    // Step 1: staging.

    /**
     * Check the uploaded files and copy the accepted ones into a new stage draft area of the current user.
     *
     * The upload draft area is deleted afterwards. When the package is refused (any error), the stage is deleted too
     * and 'stageid' is 0.
     *
     * @param int $uploaddraftid draft item id of the import form's file manager
     * @return array ['stageid' => int, 'errors' => list of [code, a], 'rejected' => list of [name, code]]
     */
    public static function stage(int $uploaddraftid): array {
        global $CFG, $USER;
        require_once($CFG->libdir . '/filelib.php');
        $fs = get_file_storage();
        $usercontext = context_user::instance($USER->id);
        $state = (object) [
            'stageid' => file_get_unused_draft_itemid(),
            'usercontextid' => $usercontext->id,
            'limits' => instance_settings::import_limits(),
            'count' => 0,
            'bytes' => 0,
            'seen' => [],
            'errors' => [],
            'rejected' => [],
        ];
        $uploads = $fs->get_area_files($usercontext->id, 'user', 'draft', $uploaddraftid, 'filepath, filename', false);
        if (!$uploads) {
            $state->errors[] = ['code' => 'importerror_nofiles', 'a' => null];
        }
        foreach ($uploads as $upload) {
            if (self::is_zip($upload)) {
                self::stage_zip($upload, $state);
            } else {
                $name = $upload->get_filename();
                $size = (int) $upload->get_filesize();
                if (self::check_counts($state, 1, $size)) {
                    self::stage_entry($state, $name, $upload, $size);
                }
            }
            if ($state->errors) {
                break;
            }
        }
        $fs->delete_area_files($usercontext->id, 'user', 'draft', $uploaddraftid);
        if ($state->errors) {
            self::discard_stage($state->stageid);
            $state->stageid = 0;
        }
        return [
            'stageid' => $state->stageid,
            'errors' => self::unique_messages($state->errors),
            'rejected' => $state->rejected,
        ];
    }

    /**
     * Add files and bytes to the staging totals, recording an error when a limit is passed.
     *
     * @param stdClass $state staging state
     * @param int $files files to add
     * @param int $bytes bytes to add
     * @return bool true when within the limits
     */
    private static function check_counts(stdClass $state, int $files, int $bytes): bool {
        if ($state->count + $files > $state->limits['files']) {
            $state->errors[] = ['code' => 'importerror_toomanyfiles', 'a' => $state->limits['files']];
            return false;
        }
        if ($state->bytes + $bytes > $state->limits['expandedbytes']) {
            $state->errors[] = ['code' => 'importerror_toolarge', 'a' => display_size($state->limits['expandedbytes'])];
            return false;
        }
        return true;
    }

    /**
     * Check and unpack one uploaded ZIP into the stage.
     *
     * Every entry is inspected before anything is extracted; a single unsafe entry refuses the whole package.
     *
     * @param stored_file $zipfile the uploaded ZIP
     * @param stdClass $state staging state
     * @return void
     */
    private static function stage_zip(stored_file $zipfile, stdClass $state): void {
        if ((int) $zipfile->get_filesize() > $state->limits['zipbytes']) {
            $state->errors[] = ['code' => 'importerror_ziptoolarge', 'a' => display_size($state->limits['zipbytes'])];
            return;
        }
        $path = $zipfile->copy_content_to_temp('mod_missingphrase', 'import_');
        if ($path === false) {
            $state->errors[] = ['code' => 'importerror_badzip', 'a' => $zipfile->get_filename()];
            return;
        }
        $zip = new \ZipArchive();
        $opened = false;
        try {
            if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
                $state->errors[] = ['code' => 'importerror_badzip', 'a' => $zipfile->get_filename()];
                return;
            }
            $opened = true;
            $entries = self::inspect_zip($zip, $state);
            if ($state->errors) {
                return;
            }
            $declared = array_sum(array_column($entries, 'size'));
            if (!self::check_counts($state, count($entries), $declared)) {
                return;
            }
            $tempdir = make_request_directory();
            foreach ($entries as $n => $entry) {
                $tmp = $tempdir . '/entry' . $n;
                $actual = self::extract_entry($zip, $entry, $tmp);
                if ($actual === null) {
                    $state->errors[] = ['code' => 'importerror_badentry', 'a' => $entry['name']];
                    return;
                }
                self::stage_entry($state, $entry['name'], $tmp, $actual);
                @unlink($tmp);
                if ($state->errors) {
                    return;
                }
            }
        } finally {
            if ($opened) {
                $zip->close();
            }
            @unlink($path);
        }
    }

    /**
     * Inspect every entry of an open ZIP: names, links, encryption and claimed sizes.
     *
     * @param \ZipArchive $zip open archive
     * @param stdClass $state staging state (errors are added to it)
     * @return array list of ['index' => int, 'name' => clean relative path, 'size' => int] of the files to extract
     */
    private static function inspect_zip(\ZipArchive $zip, stdClass $state): array {
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i, \ZipArchive::FL_UNCHANGED);
            if ($stat === false) {
                $state->errors[] = ['code' => 'importerror_badzip', 'a' => ''];
                return [];
            }
            $name = (string) $stat['name'];
            // The name as stored, before libzip decodes it: an entry without the UTF-8 flag is read as CP437, which
            // turns control bytes into printable characters (0x01 becomes U+263A), and libzip versions differ on
            // when they write that flag. Control bytes are refused in either form.
            $rawname = (string) $zip->getNameIndex($i, \ZipArchive::FL_UNCHANGED | \ZipArchive::FL_ENC_RAW);
            $check = preg_match('/[\x00-\x1F\x7F]/', $rawname) ? 'importerror_badpath' : self::check_entry_name($name);
            if ($check !== null) {
                $state->errors[] = ['code' => $check, 'a' => clean_param($name, PARAM_NOTAGS)];
                continue;
            }
            if (!empty($stat['encryption_method'])) {
                $state->errors[] = ['code' => 'importerror_encrypted', 'a' => $name];
                continue;
            }
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX) {
                $type = ($attr >> 16) & 0170000;
                if ($type === 0120000) {
                    $state->errors[] = ['code' => 'importerror_symlink', 'a' => $name];
                    continue;
                }
            }
            if (substr($name, -1) === '/') {
                // A folder entry.
                continue;
            }
            if (self::is_ignored($name)) {
                continue;
            }
            $entries[] = ['index' => $i, 'name' => $name, 'size' => (int) $stat['size']];
        }
        return $entries;
    }

    /**
     * Problems with a ZIP entry name.
     *
     * @param string $name raw entry name
     * @return string|null error code, or null when the name is safe
     */
    public static function check_entry_name(string $name): ?string {
        if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            return 'importerror_badpath';
        }
        if (strpos($name, '\\') !== false) {
            return 'importerror_backslash';
        }
        if ($name[0] === '/' || preg_match('/^[A-Za-z]:/', $name)) {
            return 'importerror_absolutepath';
        }
        if (!mb_check_encoding($name, 'UTF-8')) {
            return 'importerror_badpath';
        }
        $parts = explode('/', substr($name, -1) === '/' ? substr($name, 0, -1) : $name);
        foreach ($parts as $part) {
            if ($part === '..' || $part === '.') {
                return 'importerror_traversal';
            }
            if ($part === '') {
                return 'importerror_badpath';
            }
        }
        return null;
    }

    /**
     * Whether a relative path is system clutter that is skipped silently (hidden files, __MACOSX, Thumbs.db).
     *
     * @param string $name relative path
     * @return bool
     */
    private static function is_ignored(string $name): bool {
        foreach (explode('/', $name) as $part) {
            if ($part !== '' && ($part[0] === '.' || strcasecmp($part, '__MACOSX') === 0)) {
                return true;
            }
        }
        return in_array(\core_text::strtolower(basename($name)), ['thumbs.db', 'desktop.ini'], true);
    }

    /**
     * Extract one entry to a temporary file, refusing an entry larger than it claimed.
     *
     * @param \ZipArchive $zip open archive
     * @param array $entry inspect_zip() entry
     * @param string $target temporary file path
     * @return int|null bytes written, or null when the entry could not be read or was larger than claimed
     */
    private static function extract_entry(\ZipArchive $zip, array $entry, string $target): ?int {
        $in = $zip->getStreamIndex($entry['index']);
        if (!$in) {
            return null;
        }
        $out = fopen($target, 'wb');
        if (!$out) {
            fclose($in);
            return null;
        }
        $written = 0;
        $ok = true;
        while (!feof($in)) {
            $chunk = fread($in, 65536);
            if ($chunk === false) {
                $ok = false;
                break;
            }
            $written += strlen($chunk);
            if ($written > $entry['size']) {
                $ok = false;
                break;
            }
            fwrite($out, $chunk);
        }
        fclose($in);
        fclose($out);
        return $ok && $written === $entry['size'] ? $written : null;
    }

    /**
     * Copy one accepted file into the stage, or record it as rejected.
     *
     * @param stdClass $state staging state
     * @param string $relpath safe relative path ("audio/001-prompt.mp3")
     * @param stored_file|string $source stored file or temporary file path
     * @param int $size bytes
     * @return void
     */
    private static function stage_entry(stdClass $state, string $relpath, $source, int $size): void {
        if (self::is_ignored($relpath)) {
            return;
        }
        $key = \core_text::strtolower($relpath);
        if (isset($state->seen[$key])) {
            $state->errors[] = ['code' => 'importerror_duplicatepath', 'a' => $relpath];
            return;
        }
        $state->seen[$key] = true;
        if (self::is_manifest_name($relpath)) {
            if ($size > self::MAX_MANIFEST_BYTES) {
                $state->errors[] = ['code' => 'importerror_manifesttoolarge', 'a' => $relpath];
                return;
            }
        } else {
            if ($source instanceof stored_file) {
                $type = media::sniff_stored_file($source);
            } else {
                $handle = fopen($source, 'rb');
                $type = $handle ? media::sniff_handle($handle, $size) : null;
                if ($handle) {
                    fclose($handle);
                }
            }
            if (!media::type_allowed(media::AREA_TILE, $type)) {
                $state->rejected[] = ['name' => $relpath, 'code' => 'importrejected_type'];
                return;
            }
        }
        $slash = strrpos($relpath, '/');
        $record = [
            'contextid' => $state->usercontextid,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $state->stageid,
            'filepath' => $slash === false ? '/' : '/' . substr($relpath, 0, $slash) . '/',
            'filename' => $slash === false ? $relpath : substr($relpath, $slash + 1),
        ];
        $fs = get_file_storage();
        if ($source instanceof stored_file) {
            $fs->create_file_from_storedfile($record, $source);
        } else {
            $fs->create_file_from_pathname($record, $source);
        }
        $state->count++;
        $state->bytes += $size;
    }

    /**
     * Whether a relative path names one of the manifest files.
     *
     * @param string $relpath relative path
     * @return bool
     */
    private static function is_manifest_name(string $relpath): bool {
        $names = [self::QUESTIONS_CSV, self::TILES_CSV, self::ALTS_CSV, self::MANIFEST_JSON];
        return in_array(\core_text::strtolower(basename($relpath)), $names, true);
    }

    /**
     * Whether a stored file is a ZIP archive (by content).
     *
     * @param stored_file $file file
     * @return bool
     */
    private static function is_zip(stored_file $file): bool {
        $head = media::read_head($file);
        return strncmp($head, "PK\x03\x04", 4) === 0 || strncmp($head, "PK\x05\x06", 4) === 0;
    }

    /**
     * The staged files of the current user by relative path, in natural order.
     *
     * @param int $stageid stage draft item id
     * @return stored_file[] relpath => file
     */
    public static function get_staged_files(int $stageid): array {
        global $USER;
        if ($stageid <= 0) {
            return [];
        }
        $usercontext = context_user::instance($USER->id);
        $files = [];
        $area = get_file_storage()->get_area_files($usercontext->id, 'user', 'draft', $stageid, 'filepath, filename', false);
        foreach ($area as $file) {
            $files[ltrim($file->get_filepath(), '/') . $file->get_filename()] = $file;
        }
        uksort($files, 'strnatcasecmp');
        return $files;
    }

    /**
     * Delete a stage draft area of the current user.
     *
     * @param int $stageid stage draft item id
     * @return void
     */
    public static function discard_stage(int $stageid): void {
        global $USER;
        if ($stageid <= 0) {
            return;
        }
        get_file_storage()->delete_area_files(context_user::instance($USER->id)->id, 'user', 'draft', $stageid);
    }

    // Step 2: the plan.

    /**
     * Build the plan from the stage.
     *
     * A plan is ['source' => SOURCE_*, 'errors' => list of messages (the package cannot be imported),
     * 'warnings' => list of messages, 'items' => list of items, 'unused' => relpaths of audio no item uses].
     * A message is ['code' => lang key, 'a' => mixed, 'file' => ?string, 'line' => ?int].
     * An item is ['line', 'qid', 'title', 'sentence', 'instructions', 'lang', 'notes', 'hint', 'feedbackcorrect',
     * 'feedbackincorrect', 'weight' (float), 'status' (?int), 'answer' (gapid => tileid), 'tiles' (list of
     * [tileid, label, notes, audio (?relpath), line]), 'alts' (list of [answerid, answer, fullaudio, line]),
     * 'promptaudio', 'fullaudio' (?relpath), 'editable' (bool), 'correcttile' (?string), 'errors', 'warnings'].
     *
     * @param int $stageid stage draft item id
     * @return array plan
     */
    public static function build_plan(int $stageid): array {
        $files = self::get_staged_files($stageid);
        $audio = [];
        $manifests = [];
        foreach ($files as $relpath => $file) {
            if (self::is_manifest_name($relpath)) {
                $manifests[$relpath] = $file;
            } else {
                $audio[$relpath] = $file;
            }
        }
        if ($manifests) {
            return self::plan_from_manifest($manifests, $audio);
        }
        return self::group_by_filenames(array_keys($audio));
    }

    /**
     * An empty plan.
     *
     * @param string $source SOURCE_*
     * @return array
     */
    private static function empty_plan(string $source): array {
        return ['source' => $source, 'errors' => [], 'warnings' => [], 'items' => [], 'unused' => []];
    }

    /**
     * A message for a plan or an item.
     *
     * @param string $code lang key
     * @param mixed $a lang argument
     * @param string|null $file manifest file
     * @param int|null $line line in it
     * @return array
     */
    private static function msg(string $code, $a = null, ?string $file = null, ?int $line = null): array {
        return ['code' => $code, 'a' => $a, 'file' => $file, 'line' => $line];
    }

    /**
     * Build a plan from the manifest files.
     *
     * @param stored_file[] $manifests relpath => manifest file
     * @param stored_file[] $audio relpath => staged audio file
     * @return array plan
     */
    private static function plan_from_manifest(array $manifests, array $audio): array {
        $plan = self::empty_plan(self::SOURCE_MANIFEST);
        // All manifest files sit in one folder, the folder of questions.csv; paths in them are relative to it.
        $byname = [];
        foreach ($manifests as $relpath => $file) {
            $byname[\core_text::strtolower(basename($relpath))][] = $relpath;
        }
        if (empty($byname[self::QUESTIONS_CSV])) {
            $plan['errors'][] = self::msg('importerror_noquestionscsv');
            return $plan;
        }
        foreach ($byname as $name => $paths) {
            if (count($paths) > 1) {
                $plan['errors'][] = self::msg('importerror_twomanifests', $name);
            }
        }
        if ($plan['errors']) {
            return $plan;
        }
        $qpath = $byname[self::QUESTIONS_CSV][0];
        $basedir = strpos($qpath, '/') === false ? '' : substr($qpath, 0, strrpos($qpath, '/') + 1);
        foreach ($byname as $name => $paths) {
            $dir = strpos($paths[0], '/') === false ? '' : substr($paths[0], 0, strrpos($paths[0], '/') + 1);
            if ($dir !== $basedir) {
                $plan['errors'][] = self::msg('importerror_manifestfolder', $paths[0]);
            }
        }
        if (empty($byname[self::TILES_CSV])) {
            $plan['errors'][] = self::msg('importerror_notilescsv');
        }
        if ($plan['errors']) {
            return $plan;
        }

        // Version.
        if (!empty($byname[self::MANIFEST_JSON])) {
            $json = json_decode($manifests[$byname[self::MANIFEST_JSON][0]]->get_content(), true);
            if (!is_array($json)) {
                $plan['errors'][] = self::msg('importerror_badjson');
                return $plan;
            }
            if (isset($json['format']) && $json['format'] !== self::FORMAT) {
                $format = is_scalar($json['format']) ? (string) $json['format'] : '';
                $plan['errors'][] = self::msg('importerror_format', $format);
                return $plan;
            }
            $version = $json['version'] ?? self::VERSION;
            if (!is_int($version) && !(is_string($version) && ctype_digit($version))) {
                $plan['errors'][] = self::msg('importerror_version', is_scalar($version) ? (string) $version : '?');
                return $plan;
            }
            if ((int) $version !== self::VERSION) {
                $plan['errors'][] = self::msg('importerror_version', (int) $version);
                return $plan;
            }
        }

        $read = function (string $name, array $required) use ($byname, $manifests, &$plan): ?array {
            $parsed = self::parse_csv($manifests[$byname[$name][0]]->get_content());
            if ($parsed['error']) {
                $error = $parsed['error'];
                $plan['errors'][] = self::msg($error['code'], $error['a'] ?? $name, $name, $error['line']);
                return null;
            }
            $table = self::rows_to_records($parsed['rows'], $required, $name);
            foreach ($table['errors'] as $error) {
                $plan['errors'][] = $error;
            }
            return $table['fatal'] ? null : $table['records'];
        };
        $qrows = $read(self::QUESTIONS_CSV, self::QUESTION_COLUMNS);
        $trows = $read(self::TILES_CSV, self::TILE_COLUMNS);
        $arows = !empty($byname[self::ALTS_CSV]) ? $read(self::ALTS_CSV, self::ALT_COLUMNS) : [];
        if ($qrows === null || $trows === null || $arows === null) {
            return $plan;
        }

        $used = [];
        $resolve = function (string $ref, array &$item, string $file, int $line) use ($audio, $basedir, &$used): ?string {
            if ($ref === '') {
                return null;
            }
            $found = self::resolve($ref, $basedir, $audio);
            if ($found === null) {
                $code = self::check_entry_name($ref) === null ? 'importerror_missingmedia' : 'importerror_badref';
                $item['errors'][] = self::msg($code, $ref, $file, $line);
                return null;
            }
            $used[$found] = true;
            return $found;
        };

        // Questions.
        $items = [];
        $index = [];
        foreach ($qrows as $row) {
            $line = $row['_line'];
            $item = self::empty_item();
            $item['line'] = $line;
            $item['qid'] = trim($row['question_id']);
            if (!questions::is_valid_id($item['qid'])) {
                $item['errors'][] = self::msg('importerror_badqid', $item['qid'], self::QUESTIONS_CSV, $line);
            } else if (isset($index[$item['qid']])) {
                $item['errors'][] = self::msg('importerror_duplicateqid', $item['qid'], self::QUESTIONS_CSV, $line);
            }
            $item['sentence'] = questions::clean_line($row['sentence_template']);
            $item['title'] = questions::clean_line($row['title'] ?? '');
            $item['instructions'] = questions::clean_multiline($row['instructions'] ?? '');
            $item['hint'] = questions::clean_multiline($row['hint'] ?? '');
            $item['feedbackcorrect'] = questions::clean_multiline($row['feedback_correct'] ?? '');
            $item['feedbackincorrect'] = questions::clean_multiline($row['feedback_incorrect'] ?? '');
            $item['notes'] = questions::clean_multiline($row['notes'] ?? '');
            $item['lang'] = questions::clean_lang(trim($row['lang'] ?? ''));
            $weight = trim($row['weight'] ?? '');
            if ($weight === '') {
                $item['weight'] = 1.0;
            } else if (is_numeric($weight) && (float) $weight > 0) {
                $item['weight'] = (float) $weight;
            } else {
                $item['errors'][] = self::msg('importerror_badweight', $weight, self::QUESTIONS_CSV, $line);
            }
            $status = \core_text::strtolower(trim($row['status'] ?? ''));
            if ($status === 'draft') {
                $item['status'] = questions::STATUS_DRAFT;
            } else if ($status === 'published') {
                $item['status'] = questions::STATUS_PUBLISHED;
            } else if ($status !== '') {
                $item['errors'][] = self::msg('importerror_badstatus', $status, self::QUESTIONS_CSV, $line);
            }
            $mapping = self::parse_mapping($row['correct_tiles']);
            if ($mapping === null) {
                $item['errors'][] = self::msg('importerror_badmapping', $row['correct_tiles'], self::QUESTIONS_CSV, $line);
            } else {
                $item['answer'] = $mapping;
            }
            $item['promptaudio'] = $resolve(trim($row['promptaudio']), $item, self::QUESTIONS_CSV, $line);
            $item['fullaudio'] = $resolve(trim($row['fullaudio']), $item, self::QUESTIONS_CSV, $line);
            if (!isset($index[$item['qid']])) {
                $index[$item['qid']] = count($items);
            }
            $items[] = $item;
        }

        // Tiles, in row order.
        foreach ($trows as $row) {
            $line = $row['_line'];
            $qid = trim($row['question_id']);
            if (!isset($index[$qid])) {
                $plan['errors'][] = self::msg('importerror_unknownquestion', $qid, self::TILES_CSV, $line);
                continue;
            }
            $item = &$items[$index[$qid]];
            $tile = [
                'tileid' => trim($row['tile_id']),
                'label' => \core_text::substr(questions::clean_line($row['text']), 0, 255),
                'notes' => questions::clean_multiline($row['notes'] ?? ''),
                'audio' => null,
                'line' => $line,
            ];
            if (!questions::is_valid_id($tile['tileid'])) {
                $item['errors'][] = self::msg('importerror_badtileid', $tile['tileid'], self::TILES_CSV, $line);
            }
            $tile['audio'] = $resolve(trim($row['audio']), $item, self::TILES_CSV, $line);
            $item['tiles'][] = $tile;
            unset($item);
        }

        // Alternative answers.
        foreach ($arows as $row) {
            $line = $row['_line'];
            $qid = trim($row['question_id']);
            if (!isset($index[$qid])) {
                $plan['errors'][] = self::msg('importerror_unknownquestion', $qid, self::ALTS_CSV, $line);
                continue;
            }
            $item = &$items[$index[$qid]];
            $alt = ['answerid' => trim($row['answer_id']), 'answer' => [], 'fullaudio' => null, 'line' => $line];
            $mapping = self::parse_mapping($row['correct_tiles']);
            if ($mapping === null) {
                $item['errors'][] = self::msg('importerror_badmapping', $row['correct_tiles'], self::ALTS_CSV, $line);
            } else {
                $alt['answer'] = $mapping;
            }
            $alt['fullaudio'] = $resolve(trim($row['fullaudio'] ?? ''), $item, self::ALTS_CSV, $line);
            $item['alts'][] = $alt;
            unset($item);
        }

        $plan['items'] = $items;
        $plan['unused'] = array_values(array_diff(array_keys($audio), array_keys($used)));
        return $plan;
    }

    /**
     * Group audio files by name into draft questions (see the class comment for the convention).
     *
     * @param string[] $paths relative paths of the staged audio files
     * @return array plan
     */
    public static function group_by_filenames(array $paths): array {
        $plan = self::empty_plan(self::SOURCE_FILENAMES);
        $groups = [];
        $unused = [];
        foreach ($paths as $relpath) {
            $stem = pathinfo(basename($relpath), PATHINFO_FILENAME);
            if (!preg_match('/^(\d{1,30})-(.+)$/', $stem, $m)) {
                $unused[] = $relpath;
                continue;
            }
            [, $qid, $rest] = $m;
            $lower = \core_text::strtolower($rest);
            $group = $groups[$qid] ?? ['prompt' => null, 'full' => null, 'tiles' => [], 'correct' => []];
            if ($lower === 'prompt' || $lower === 'full') {
                if ($group[$lower] !== null) {
                    $plan['warnings'][] = self::msg('importwarn_duplicatefile', $relpath);
                    $unused[] = $relpath;
                } else {
                    $group[$lower] = $relpath;
                }
                $groups[$qid] = $group;
                continue;
            }
            $correct = false;
            foreach (self::CORRECT_MARKERS as $marker) {
                if (strlen($lower) > strlen($marker) && substr($lower, -strlen($marker)) === $marker) {
                    $correct = true;
                    $rest = substr($rest, 0, -strlen($marker));
                    break;
                }
            }
            if (!questions::is_valid_id($rest)) {
                $plan['warnings'][] = self::msg('importwarn_badtilefile', $relpath);
                $unused[] = $relpath;
                continue;
            }
            if (isset($group['tiles'][$rest])) {
                $plan['warnings'][] = self::msg('importwarn_duplicatefile', $relpath);
                $unused[] = $relpath;
                continue;
            }
            $group['tiles'][$rest] = $relpath;
            if ($correct) {
                $group['correct'][] = $rest;
            }
            $groups[$qid] = $group;
        }
        uksort($groups, 'strnatcmp');
        foreach ($groups as $qid => $group) {
            $item = self::empty_item();
            $item['qid'] = (string) $qid;
            $item['editable'] = true;
            $item['promptaudio'] = $group['prompt'];
            $item['fullaudio'] = $group['full'];
            $tileids = array_map('strval', array_keys($group['tiles']));
            usort($tileids, 'strnatcasecmp');
            foreach ($tileids as $tileid) {
                $item['tiles'][] = [
                    'tileid' => $tileid,
                    'label' => '',
                    'notes' => '',
                    'audio' => $group['tiles'][$tileid],
                    'line' => 0,
                ];
            }
            if (count($group['correct']) === 1) {
                $item['correcttile'] = (string) $group['correct'][0];
            } else if (count($group['correct']) > 1) {
                $item['warnings'][] = self::msg('importwarn_manycorrect');
            }
            $plan['items'][] = $item;
        }
        sort($unused, SORT_NATURAL | SORT_FLAG_CASE);
        $plan['unused'] = $unused;
        return $plan;
    }

    /**
     * A plan item with no content.
     *
     * @return array
     */
    private static function empty_item(): array {
        return [
            'line' => 0,
            'qid' => '',
            'title' => '',
            'sentence' => '',
            'instructions' => '',
            'lang' => '',
            'notes' => '',
            'hint' => '',
            'feedbackcorrect' => '',
            'feedbackincorrect' => '',
            'weight' => 1.0,
            'status' => null,
            'answer' => [],
            'tiles' => [],
            'alts' => [],
            'promptaudio' => null,
            'fullaudio' => null,
            'editable' => false,
            'correcttile' => null,
            'errors' => [],
            'warnings' => [],
        ];
    }

    /**
     * Apply the teacher's review edits to the file-name matched items of a plan.
     *
     * @param array $plan plan
     * @param array $choices item index => ['sentence' => string, 'labels' => tile index => string,
     *     'map' => gapid => tile index (-1 = none)]; items without an entry are unchanged
     * @return array plan
     */
    public static function apply_choices(array $plan, array $choices): array {
        foreach ($plan['items'] as $i => $item) {
            if (!$item['editable']) {
                continue;
            }
            $choice = $choices[$i] ?? [];
            if (array_key_exists('sentence', $choice)) {
                $item['sentence'] = questions::clean_line($choice['sentence']);
            }
            foreach ((array) ($choice['labels'] ?? []) as $t => $label) {
                if (isset($item['tiles'][$t])) {
                    $item['tiles'][$t]['label'] = \core_text::substr(questions::clean_line($label), 0, 255);
                }
            }
            $gaps = questions::parse_sentence($item['sentence'])['gaps'];
            $answer = [];
            foreach ($gaps as $gapid) {
                $t = $choice['map'][$gapid] ?? null;
                if ($t !== null && (int) $t >= 0 && isset($item['tiles'][(int) $t])) {
                    $answer[$gapid] = $item['tiles'][(int) $t]['tileid'];
                }
            }
            if (count($gaps) === 1 && !$answer && $item['correcttile'] !== null && !isset($choice['map'][$gaps[0]])) {
                $answer[$gaps[0]] = $item['correcttile'];
            }
            $item['answer'] = $answer;
            $plan['items'][$i] = $item;
        }
        return $plan;
    }

    /**
     * Check a plan against the activity: status per question (new, update, conflict), structural problems, warnings
     * (duplicate labels, identical distractor recordings) and the question limit.
     *
     * Adds to each item 'state' ('new' | 'update' | 'conflict'), 'existingid' (?int), 'problems' (list of [code, a]:
     * the question is stored as a draft) and more 'errors'/'warnings'; adds 'blocked' (bool) to the plan.
     *
     * @param array $plan plan (after apply_choices())
     * @param stdClass $instance missingphrase record
     * @param string $mode MODE_APPEND or MODE_REPLACE
     * @param int $stageid stage draft item id (for recording comparisons)
     * @return array plan
     */
    public static function check_plan(array $plan, stdClass $instance, string $mode, int $stageid): array {
        $files = self::get_staged_files($stageid);
        $limits = instance_settings::import_limits();
        if (count($plan['items']) > $limits['questions']) {
            $plan['errors'][] = self::msg('importerror_toomanyquestions', $limits['questions']);
        }
        if (!$plan['items'] && !$plan['errors']) {
            $plan['errors'][] = self::msg('importerror_noquestions');
        }
        foreach ($plan['items'] as $i => $item) {
            $existing = questions::is_valid_id($item['qid'])
                ? questions::get_question_by_qid((int) $instance->id, $item['qid']) : null;
            $item['existingid'] = $existing ? (int) $existing->id : null;
            if (!$existing) {
                $item['state'] = 'new';
            } else if ($mode === self::MODE_REPLACE) {
                $item['state'] = 'update';
            } else {
                $item['state'] = 'conflict';
                $item['errors'][] = self::msg('importerror_qidexists', $item['qid']);
            }
            $problems = [];
            foreach (questions::validate_spec(self::item_to_spec($item, [])) as $problem) {
                if (in_array($problem['code'], self::BLOCKING_PROBLEMS, true)) {
                    $item['errors'][] = self::msg($problem['code'], $problem['a']);
                } else {
                    $problems[] = $problem;
                }
            }
            if ($item['promptaudio'] === null) {
                $problems[] = ['code' => 'problem_nopromptaudio', 'a' => null];
            }
            if ($item['fullaudio'] === null) {
                $problems[] = ['code' => 'problem_nofullaudio', 'a' => null];
            }
            $answered = array_values($item['answer']);
            foreach ($item['alts'] as $alt) {
                $answered = array_merge($answered, array_values($alt['answer']));
            }
            $labels = [];
            $hashes = [];
            foreach ($item['tiles'] as $tile) {
                if ($tile['audio'] === null) {
                    $problems[] = ['code' => 'problem_notileaudio', 'a' => $tile['tileid']];
                } else if (isset($files[$tile['audio']])) {
                    $hashes[$tile['tileid']] = $files[$tile['audio']]->get_contenthash();
                }
                $key = \core_text::strtolower($tile['label']);
                if ($key !== '') {
                    $labels[$key][] = $tile['tileid'];
                }
            }
            foreach ($labels as $tileids) {
                if (count($tileids) > 1) {
                    $item['warnings'][] = self::msg('importwarn_duplicatelabel', implode(', ', $tileids));
                }
            }
            foreach ($hashes as $tileid => $hash) {
                if (in_array((string) $tileid, $answered, true)) {
                    continue;
                }
                $same = array_keys(array_filter($hashes, fn($h) => $h === $hash));
                $same = array_values(array_diff(array_map('strval', $same), [(string) $tileid]));
                if ($same) {
                    $item['warnings'][] = self::msg('importwarn_sameaudio', (object) [
                        'tile' => (string) $tileid,
                        'others' => implode(', ', $same),
                    ]);
                }
            }
            $item['problems'] = $problems;
            $plan['items'][$i] = $item;
        }
        if ($plan['unused']) {
            $plan['warnings'][] = self::msg('importwarn_unused', count($plan['unused']));
        }
        $plan['blocked'] = self::is_blocked($plan);
        return $plan;
    }

    /**
     * Whether a checked plan cannot be imported.
     *
     * @param array $plan plan after check_plan()
     * @return bool
     */
    public static function is_blocked(array $plan): bool {
        if ($plan['errors'] || !$plan['items']) {
            return true;
        }
        foreach ($plan['items'] as $item) {
            if ($item['errors']) {
                return true;
            }
        }
        return false;
    }

    /**
     * A spec for questions::save() from a plan item.
     *
     * @param array $item plan item
     * @param stored_file[] $files staged files by relpath (empty: no file sources, for validation)
     * @param int $status questions::STATUS_*
     * @return stdClass spec
     */
    public static function item_to_spec(array $item, array $files, int $status = questions::STATUS_DRAFT): stdClass {
        $source = function (?string $relpath) use ($files): ?array {
            if ($relpath !== null && isset($files[$relpath])) {
                return ['file' => $files[$relpath]];
            }
            return $files ? ['delete' => true] : null;
        };
        $tiles = [];
        foreach ($item['tiles'] as $tile) {
            $tiles[] = (object) [
                'tileid' => $tile['tileid'],
                'label' => $tile['label'],
                'notes' => $tile['notes'],
                'audio' => $source($tile['audio']),
            ];
        }
        $alts = [];
        foreach ($item['alts'] as $alt) {
            $alts[] = (object) [
                'answerid' => $alt['answerid'],
                'answer' => $alt['answer'],
                'fullaudio' => $source($alt['fullaudio']),
            ];
        }
        return (object) [
            'qid' => $item['qid'],
            'title' => $item['title'],
            'sentence' => $item['sentence'],
            'instructions' => $item['instructions'],
            'lang' => $item['lang'],
            'notes' => $item['notes'],
            'hint' => $item['hint'],
            'feedbackcorrect' => $item['feedbackcorrect'],
            'feedbackincorrect' => $item['feedbackincorrect'],
            'weight' => $item['weight'],
            'answer' => $item['answer'],
            'tiles' => $tiles,
            'alts' => $alts,
            'promptaudio' => $source($item['promptaudio']),
            'fullaudio' => $source($item['fullaudio']),
            'status' => $status,
        ];
    }

    /**
     * A fingerprint of the plan and the staged files, so the confirm request can tell that the stage is what was
     * reviewed.
     *
     * @param array $plan plan (from build_plan(), before choices)
     * @param int $stageid stage draft item id
     * @return string sha1
     */
    public static function plan_hash(array $plan, int $stageid): string {
        $hashes = [];
        foreach (self::get_staged_files($stageid) as $relpath => $file) {
            $hashes[$relpath] = $file->get_contenthash();
        }
        return sha1(json_encode([$plan['source'], array_column($plan['items'], 'qid'), $hashes]));
    }

    // Step 3: writing.

    /**
     * Save the planned questions in the activity, atomically, and delete the stage.
     *
     * Append creates every question. Replace updates the questions with the same id through questions::save() (a new
     * revision when the current one is in use, so learner evidence is never overwritten) and deletes the questions
     * not in the package through questions::delete() (archived when they have learner data). Everything runs in one
     * delegated transaction: on any failure nothing is saved, the stage is deleted and the exception is rethrown.
     *
     * The caller has checked mod/missingphrase:managequestions and the session key.
     *
     * @param context_module $context module context
     * @param stdClass $instance missingphrase record
     * @param int $stageid stage draft item id of the current user
     * @param array $plan plan after apply_choices() and check_plan()
     * @param string $mode MODE_APPEND or MODE_REPLACE
     * @param bool $publish publish manifest questions without problems (file-name matches are always drafts)
     * @return array ['created' => int, 'updated' => int, 'removed' => int]
     * @throws moodle_exception importerror_notready when the plan has errors
     */
    public static function apply(
        context_module $context,
        stdClass $instance,
        int $stageid,
        array $plan,
        string $mode,
        bool $publish
    ): array {
        global $DB;
        if (!empty($plan['blocked']) || self::is_blocked($plan)) {
            throw new moodle_exception('importerror_notready', 'mod_missingphrase');
        }
        $files = self::get_staged_files($stageid);
        $result = ['created' => 0, 'updated' => 0, 'removed' => 0];
        $outermost = !$DB->is_transaction_started();
        $transaction = $DB->start_delegated_transaction();
        try {
            $ids = [];
            $qids = [];
            foreach ($plan['items'] as $item) {
                foreach (array_filter([$item['promptaudio'], $item['fullaudio']]) as $relpath) {
                    self::require_staged($files, $relpath);
                }
                foreach ($item['tiles'] as $tile) {
                    self::require_staged($files, $tile['audio']);
                }
                foreach ($item['alts'] as $alt) {
                    self::require_staged($files, $alt['fullaudio']);
                }
                // The reviewer's choice wins: a manifest status can only keep a question back as a draft, never
                // publish one the reviewer chose not to publish.
                if ($item['editable'] || !$publish) {
                    $status = questions::STATUS_DRAFT;
                } else if ($item['status'] !== null) {
                    $status = (int) $item['status'];
                } else {
                    $status = questions::STATUS_PUBLISHED;
                }
                $spec = self::item_to_spec($item, $files, $status);
                $existing = questions::get_question_by_qid((int) $instance->id, $item['qid']);
                if ($existing && $mode !== self::MODE_REPLACE) {
                    throw new moodle_exception('errorqidtaken', 'mod_missingphrase', '', s($item['qid']));
                }
                if ($existing) {
                    // An archived question with the same id comes back: save() sets its status again.
                    $ids[] = questions::save($context, $instance, $spec, (int) $existing->id);
                    $result['updated']++;
                } else {
                    $ids[] = questions::save($context, $instance, $spec);
                    $result['created']++;
                }
                $qids[] = $item['qid'];
            }
            if ($mode === self::MODE_REPLACE) {
                foreach (questions::get_questions((int) $instance->id) as $question) {
                    if (!in_array((string) $question->qid, $qids, true)) {
                        questions::delete($context, (int) $question->id);
                        $result['removed']++;
                    }
                }
                questions::reorder((int) $instance->id, $ids);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if ($outermost && $DB->is_transaction_started()) {
                $DB->force_transaction_rollback();
            } else if (!$transaction->is_disposed()) {
                try {
                    $transaction->rollback($e);
                } catch (\Throwable $ignored) {
                    // The rollback rethrows; the original exception is rethrown below.
                    unset($ignored);
                }
            }
            self::discard_stage($stageid);
            throw $e;
        }
        self::discard_stage($stageid);
        \mod_missingphrase\event\questions_imported::create([
            'context' => $context,
            'other' => ['created' => $result['created'], 'updated' => $result['updated'], 'mode' => $mode],
        ])->trigger();
        return $result;
    }

    /**
     * Throw when a planned file is no longer in the stage.
     *
     * @param stored_file[] $files staged files
     * @param string|null $relpath planned path
     * @return void
     * @throws moodle_exception importexpired
     */
    private static function require_staged(array $files, ?string $relpath): void {
        if ($relpath !== null && !isset($files[$relpath])) {
            throw new moodle_exception('importexpired', 'mod_missingphrase');
        }
    }

    // Helpers.

    /**
     * Find the staged audio file a manifest cell names: exact path relative to the manifest folder, else the same
     * path ignoring case (staging refuses paths that differ only in case, so this is unambiguous).
     *
     * @param string $ref cell value
     * @param string $basedir manifest folder ("" or "dir/")
     * @param array $audio relpath => file
     * @return string|null relpath
     */
    private static function resolve(string $ref, string $basedir, array $audio): ?string {
        if (self::check_entry_name($ref) !== null) {
            return null;
        }
        $wanted = $basedir . $ref;
        if (isset($audio[$wanted])) {
            return $wanted;
        }
        $lower = \core_text::strtolower($wanted);
        foreach (array_keys($audio) as $relpath) {
            if (\core_text::strtolower((string) $relpath) === $lower) {
                return (string) $relpath;
            }
        }
        return null;
    }

    /**
     * Parse a mapping "g1:toa|g2:ki" into [g1 => toa, g2 => ki].
     *
     * @param string $text cell value
     * @return array|null null when the syntax is wrong (empty part, no ":", bad id, a gap twice)
     */
    public static function parse_mapping(string $text): ?array {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $mapping = [];
        foreach (explode('|', $text) as $pair) {
            $parts = explode(':', $pair);
            if (count($parts) !== 2) {
                return null;
            }
            [$gapid, $tileid] = array_map('trim', $parts);
            if (!questions::is_valid_id($gapid) || !questions::is_valid_id($tileid) || isset($mapping[$gapid])) {
                return null;
            }
            $mapping[$gapid] = $tileid;
        }
        return $mapping;
    }

    /**
     * Write a mapping as "g1:toa|g2:ki", in the given gap order.
     *
     * @param array $mapping gapid => tileid
     * @param string[] $gaps gap ids in sentence order (gaps not in it follow)
     * @return string
     */
    public static function format_mapping(array $mapping, array $gaps = []): string {
        $parts = [];
        foreach ($gaps as $gapid) {
            if (isset($mapping[$gapid])) {
                $parts[] = $gapid . ':' . $mapping[$gapid];
            }
        }
        foreach ($mapping as $gapid => $tileid) {
            if (!in_array((string) $gapid, $gaps, true)) {
                $parts[] = $gapid . ':' . $tileid;
            }
        }
        return implode('|', $parts);
    }

    /**
     * Parse CSV text (RFC 4180): comma separated; a double-quoted cell may hold commas, doubled quotes and line
     * breaks. UTF-8 with or without a byte order mark; anything else is refused.
     *
     * @param string $text file content
     * @return array ['rows' => list of ['line' => first line number, 'cells' => string[]], 'error' => ?[code, a, line]]
     */
    public static function parse_csv(string $text): array {
        if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
            $text = substr($text, 3);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            return ['rows' => [], 'error' => ['code' => 'importerror_csvencoding', 'a' => null, 'line' => null]];
        }
        $rows = [];
        $row = [];
        $cell = '';
        $line = 1;
        $rowline = 1;
        $len = strlen($text);
        $i = 0;
        $quoted = false;
        $cellstarted = false;
        $wasquoted = false;
        while ($i < $len) {
            $c = $text[$i];
            if ($quoted) {
                if ($c === '"') {
                    if ($i + 1 < $len && $text[$i + 1] === '"') {
                        $cell .= '"';
                        $i += 2;
                        continue;
                    }
                    $quoted = false;
                    $wasquoted = true;
                    $i++;
                    if ($i < $len && !in_array($text[$i], [',', "\r", "\n"], true)) {
                        return ['rows' => [], 'error' => ['code' => 'importerror_csvquote', 'a' => $line, 'line' => $line]];
                    }
                    continue;
                }
                if ($c === "\r" || $c === "\n") {
                    $line++;
                    if ($c === "\r" && $i + 1 < $len && $text[$i + 1] === "\n") {
                        $cell .= "\r";
                        $i++;
                        $c = "\n";
                    }
                }
                $cell .= $c;
                $i++;
                continue;
            }
            if ($c === '"') {
                if ($cellstarted) {
                    return ['rows' => [], 'error' => ['code' => 'importerror_csvquote', 'a' => $line, 'line' => $line]];
                }
                $quoted = true;
                $cellstarted = true;
                $i++;
                continue;
            }
            if ($c === ',') {
                $row[] = $cell;
                $cell = '';
                $cellstarted = false;
                $wasquoted = false;
                $i++;
                continue;
            }
            if ($c === "\r" || $c === "\n") {
                $row[] = $cell;
                if (!($row === [''] && !$wasquoted)) {
                    $rows[] = ['line' => $rowline, 'cells' => $row];
                }
                $row = [];
                $cell = '';
                $cellstarted = false;
                $wasquoted = false;
                if ($c === "\r" && $i + 1 < $len && $text[$i + 1] === "\n") {
                    $i++;
                }
                $i++;
                $line++;
                $rowline = $line;
                continue;
            }
            $cell .= $c;
            $cellstarted = true;
            $i++;
        }
        if ($quoted) {
            return ['rows' => [], 'error' => ['code' => 'importerror_csvunterminated', 'a' => $rowline, 'line' => $rowline]];
        }
        if ($cellstarted || $row || $wasquoted) {
            $row[] = $cell;
            $rows[] = ['line' => $rowline, 'cells' => $row];
        }
        return ['rows' => $rows, 'error' => null];
    }

    /**
     * Turn parsed CSV rows into records keyed by (lower-case) column name, undoing the export's formula guard.
     *
     * @param array $rows parse_csv() rows
     * @param string[] $required required column names
     * @param string $file manifest file name (for messages)
     * @return array ['records' => list of column => value plus '_line', 'errors' => messages, 'fatal' => bool]
     */
    private static function rows_to_records(array $rows, array $required, string $file): array {
        if (!$rows) {
            return ['records' => [], 'errors' => [self::msg('importerror_csvempty', $file, $file)], 'fatal' => true];
        }
        $headerrow = array_shift($rows);
        $header = array_map(fn($h) => \core_text::strtolower(trim((string) $h)), $headerrow['cells']);
        $missing = array_values(array_diff($required, $header));
        if ($missing) {
            return [
                'records' => [],
                'errors' => [self::msg('importerror_csvcolumns', implode(', ', $missing), $file, $headerrow['line'])],
                'fatal' => true,
            ];
        }
        $records = [];
        $errors = [];
        foreach ($rows as $row) {
            $cells = $row['cells'];
            if (count($cells) > count($header)) {
                // Extra cells are allowed only when empty (spreadsheets add trailing commas).
                $extra = array_slice($cells, count($header));
                if (implode('', array_map('trim', $extra)) !== '') {
                    $errors[] = self::msg('importerror_csvrow', count($cells), $file, $row['line']);
                    continue;
                }
            }
            if (implode('', array_map('trim', $cells)) === '') {
                continue;
            }
            $record = ['_line' => $row['line']];
            foreach ($header as $index => $name) {
                if ($name === '' || isset($record[$name])) {
                    continue;
                }
                $value = (string) ($cells[$index] ?? '');
                // Undo the export's spreadsheet formula guard: '=x is read as =x.
                $record[$name] = preg_replace("/^(\\s*)'(?=\\s*[=+\\-@])/", '$1', $value);
            }
            $records[] = $record;
        }
        return ['records' => $records, 'errors' => $errors, 'fatal' => false];
    }

    /**
     * Messages with duplicates removed.
     *
     * @param array $messages list of [code, a]
     * @return array
     */
    private static function unique_messages(array $messages): array {
        $out = [];
        foreach ($messages as $message) {
            $out[json_encode([$message['code'], $message['a']])] = $message;
        }
        return array_values($out);
    }

    /**
     * Render a message as plain text, with its file and line when known.
     *
     * @param array $message ['code', 'a', 'file', 'line']
     * @return string
     */
    public static function message_text(array $message): string {
        $text = get_string($message['code'], 'mod_missingphrase', $message['a'] ?? null);
        if (!empty($message['file']) && !empty($message['line'])) {
            return get_string('importat', 'mod_missingphrase', (object) [
                'file' => $message['file'],
                'line' => (int) $message['line'],
                'message' => $text,
            ]);
        }
        return $text;
    }
}
