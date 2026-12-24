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

use context;
use context_module;
use moodle_exception;
use moodle_url;
use stored_file;

/**
 * Media files of the activity: storage, content sniffing and URLs.
 *
 * Every file is stored under a neutral name (prompt.mp3, audio.mp3...), never the uploaded name, so a name such as
 * "001-b-correct.mp3" can never reveal an answer to the browser. Content is checked by magic bytes.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class media {
    /** @var string Component. */
    const COMPONENT = 'mod_missingphrase';
    /** @var string Incomplete-sentence (gapped) recording of a revision; itemid = qrev id. */
    const AREA_PROMPT = 'prompt';
    /** @var string Complete-sentence (model) recording of a revision; itemid = qrev id. */
    const AREA_FULL = 'full';
    /** @var string Tile recording; itemid = tile row id. */
    const AREA_TILE = 'tile';
    /** @var string Complete recording of an alternative accepted answer; itemid = alt row id. */
    const AREA_ALTFULL = 'altfull';
    /** @var string Mascot uploaded for one activity; itemid 0, module context. */
    const AREA_MASCOT = 'mascot';
    /** @var string Site default mascot (admin setting); itemid 0, system context. */
    const AREA_SITEMASCOT = 'sitemascot';
    /** @var string Virtual area (no files stored): a tile recording of a session, URL /attemptid/slot/token/name. */
    const AREA_TILEAUDIO = 'tileaudio';
    /** @var string[] Accepted audio types (canonical extensions). */
    const AUDIO_TYPES = ['mp3', 'm4a', 'ogg', 'wav'];
    /** @var string[] Accepted image types (canonical extensions), never SVG. */
    const IMAGE_TYPES = ['png', 'jpg', 'gif', 'webp'];

    /**
     * The kind of file an area holds.
     *
     * @param string $filearea one of the AREA_* constants
     * @return string 'image' or 'audio'
     */
    public static function area_kind(string $filearea): string {
        switch ($filearea) {
            case self::AREA_MASCOT:
            case self::AREA_SITEMASCOT:
                return 'image';
            case self::AREA_PROMPT:
            case self::AREA_FULL:
            case self::AREA_TILE:
            case self::AREA_ALTFULL:
                return 'audio';
        }
        throw new \coding_exception('Unknown file area ' . $filearea);
    }

    /**
     * Accepted file extensions (with dot) for a filemanager/filepicker in an area.
     *
     * @param string $filearea one of the AREA_* constants
     * @return string[]
     */
    public static function accepted_types(string $filearea): array {
        $types = self::area_kind($filearea) === 'image'
            ? array_merge(self::IMAGE_TYPES, ['jpeg'])
            : array_merge(self::AUDIO_TYPES, ['oga']);
        return array_map(fn($ext) => '.' . $ext, $types);
    }

    /**
     * File manager options for an area (one file, accepted types only).
     *
     * @param string $filearea one of the AREA_* constants
     * @return array options for the filemanager element and file_prepare_draft_area()
     */
    public static function filemanager_options(string $filearea): array {
        global $CFG;
        // The FILE_* return types are defined in repository/lib.php.
        require_once($CFG->dirroot . '/repository/lib.php');
        return [
            'subdirs' => 0,
            'maxfiles' => 1,
            'maxbytes' => 0,
            'accepted_types' => self::accepted_types($filearea),
            'return_types' => FILE_INTERNAL,
        ];
    }

    /**
     * Identify an image or audio file by its first bytes (never trust the extension).
     *
     * @param string $head at least the first 16 bytes of the file
     * @return string|null canonical extension from IMAGE_TYPES/AUDIO_TYPES, or null when not recognised
     */
    public static function sniff_type(string $head): ?string {
        if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
            return 'jpg';
        }
        if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return 'png';
        }
        if (strncmp($head, 'GIF87a', 6) === 0 || strncmp($head, 'GIF89a', 6) === 0) {
            return 'gif';
        }
        if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') {
            return 'webp';
        }
        if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WAVE') {
            return 'wav';
        }
        if (strncmp($head, 'OggS', 4) === 0) {
            return 'ogg';
        }
        if (strncmp($head, 'ID3', 3) === 0) {
            return 'mp3';
        }
        if (strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0) {
            return 'mp3';
        }
        // MP4 family: only the audio brands are m4a here; videos and photos (heic, avif) are refused. The general brands
        // (isom, iso2, mp41, mp42) need the tracks: sniff_handle().
        if (mp4::has_brand($head, mp4::AUDIO_BRANDS)) {
            return 'm4a';
        }
        return null;
    }

    /**
     * Canonical extension of an open file's content. The first bytes decide, except for an MP4 file of a general brand,
     * which is m4a when it holds sound and no picture.
     *
     * @param resource $handle seekable stream at its start; the caller closes it
     * @param int $size length of the file in bytes
     * @return string|null as sniff_type()
     */
    public static function sniff_handle($handle, int $size): ?string {
        $head = (string) fread($handle, 16);
        return self::sniff_type($head) ?? (mp4::is_audio_only($handle, $size) ? 'm4a' : null);
    }

    /**
     * Canonical extension of a stored file's content.
     *
     * @param stored_file $file file
     * @return string|null as sniff_type()
     */
    public static function sniff_stored_file(stored_file $file): ?string {
        $handle = $file->get_content_file_handle();
        if (!$handle) {
            return null;
        }
        $type = self::sniff_handle($handle, (int) $file->get_filesize());
        fclose($handle);
        return $type;
    }

    /**
     * Canonical extension of content held in memory.
     *
     * @param string $content file bytes
     * @return string|null as sniff_type()
     */
    public static function sniff_string(string $content): ?string {
        $handle = fopen('php://temp', 'w+b');
        fwrite($handle, $content);
        rewind($handle);
        $type = self::sniff_handle($handle, strlen($content));
        fclose($handle);
        return $type;
    }

    /**
     * Whether a sniffed extension is acceptable for an area.
     *
     * @param string $filearea one of the AREA_* constants
     * @param string|null $ext result of sniff_type()
     * @return bool
     */
    public static function type_allowed(string $filearea, ?string $ext): bool {
        if ($ext === null) {
            return false;
        }
        $types = self::area_kind($filearea) === 'image' ? self::IMAGE_TYPES : self::AUDIO_TYPES;
        return in_array($ext, $types, true);
    }

    /**
     * The neutral stored file name for an area.
     *
     * @param string $filearea one of the AREA_* constants
     * @param string $ext canonical extension
     * @return string
     */
    public static function stored_filename(string $filearea, string $ext): string {
        $base = [
            self::AREA_PROMPT => 'prompt',
            self::AREA_FULL => 'full',
            self::AREA_TILE => 'audio',
            self::AREA_ALTFULL => 'full',
            self::AREA_MASCOT => 'mascot',
            self::AREA_SITEMASCOT => 'mascot',
        ][$filearea];
        return $base . '.' . $ext;
    }

    /**
     * Store raw content as the single file of an area item, replacing what was there.
     *
     * @param context $context module context
     * @param string $filearea one of the AREA_* constants
     * @param int $itemid item id
     * @param string $content file bytes
     * @return stored_file
     * @throws moodle_exception invalidmediafile when the content is not an accepted type
     */
    public static function save_from_string(context $context, string $filearea, int $itemid, string $content): stored_file {
        $ext = self::sniff_string($content);
        if (!self::type_allowed($filearea, $ext)) {
            throw new moodle_exception('invalidmediafile', 'mod_missingphrase');
        }
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, self::COMPONENT, $filearea, $itemid);
        $filename = self::stored_filename($filearea, $ext);
        return $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
            'mimetype' => mimeinfo('type', $filename),
        ], $content);
    }

    /**
     * Copy a stored file (draft area, unpacked ZIP, or another revision's file) as the single file of an area item.
     *
     * @param context $context module context
     * @param string $filearea one of the AREA_* constants
     * @param int $itemid item id
     * @param stored_file $source file to copy (left in place)
     * @return stored_file
     * @throws moodle_exception invalidmediafile when the content is not an accepted type
     */
    public static function save_from_stored_file(
        context $context,
        string $filearea,
        int $itemid,
        stored_file $source
    ): stored_file {
        $ext = self::sniff_stored_file($source);
        if (!self::type_allowed($filearea, $ext)) {
            throw new moodle_exception('invalidmediafile', 'mod_missingphrase');
        }
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, self::COMPONENT, $filearea, $itemid);
        $filename = self::stored_filename($filearea, $ext);
        return $fs->create_file_from_storedfile([
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
            'mimetype' => mimeinfo('type', $filename),
        ], $source);
    }

    /**
     * Save the file of a filemanager/filepicker draft area as the single file of an area item.
     *
     * Only a single file at "/" is accepted, checked by content. An empty draft deletes the stored file only when
     * $deleteifempty is true.
     *
     * @param context $context module context
     * @param string $filearea one of the AREA_* constants
     * @param int $itemid item id
     * @param int $draftitemid the current user's draft item id
     * @param bool $deleteifempty delete the stored file when the draft is empty
     * @return stored_file|null the stored file, or null when the draft was empty
     * @throws moodle_exception invalidmediafile when the draft file is not an accepted type
     */
    public static function save_from_draft(
        context $context,
        string $filearea,
        int $itemid,
        int $draftitemid,
        bool $deleteifempty = true
    ): ?stored_file {
        $file = self::get_draft_file($draftitemid);
        if (!$file) {
            if ($deleteifempty) {
                get_file_storage()->delete_area_files($context->id, self::COMPONENT, $filearea, $itemid);
            }
            return null;
        }
        $existing = self::get_file($context, $filearea, $itemid);
        if ($existing && $existing->get_contenthash() === $file->get_contenthash()) {
            return $existing;
        }
        return self::save_from_stored_file($context, $filearea, $itemid, $file);
    }

    /**
     * The single file at "/" of one of the current user's draft areas.
     *
     * @param int $draftitemid draft item id
     * @return stored_file|null null when empty
     * @throws moodle_exception invalidmediafile when there is more than one file
     */
    public static function get_draft_file(int $draftitemid): ?stored_file {
        global $USER;
        if ($draftitemid <= 0) {
            return null;
        }
        $usercontext = \context_user::instance($USER->id);
        $files = get_file_storage()->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false);
        $files = array_values(array_filter($files, fn(stored_file $f) => $f->get_filepath() === '/'));
        if (!$files) {
            return null;
        }
        if (count($files) > 1) {
            throw new moodle_exception('invalidmediafile', 'mod_missingphrase');
        }
        return $files[0];
    }

    /**
     * Whether a draft area holds an acceptable file for an area (for form validation).
     *
     * @param string $filearea one of the AREA_* constants
     * @param int $draftitemid draft item id
     * @return bool|null null when empty, true when acceptable, false otherwise
     */
    public static function check_draft(string $filearea, int $draftitemid): ?bool {
        try {
            $file = self::get_draft_file($draftitemid);
        } catch (moodle_exception $e) {
            return false;
        }
        if (!$file) {
            return null;
        }
        return self::type_allowed($filearea, self::sniff_stored_file($file));
    }

    /**
     * Prepare a draft area holding the current file of an area item, for a filemanager element.
     *
     * @param context|null $context module context (null for a new item)
     * @param string $filearea one of the AREA_* constants
     * @param int $itemid item id
     * @return int draft item id
     */
    public static function prepare_draft(?context $context, string $filearea, int $itemid): int {
        $draftitemid = 0;
        file_prepare_draft_area(
            $draftitemid,
            $context ? $context->id : null,
            self::COMPONENT,
            $filearea,
            $itemid,
            self::filemanager_options($filearea)
        );
        return (int) $draftitemid;
    }

    /**
     * The single file of an area item.
     *
     * @param context $context context
     * @param string $filearea one of the AREA_* constants
     * @param int $itemid item id
     * @return stored_file|null
     */
    public static function get_file(context $context, string $filearea, int $itemid): ?stored_file {
        $files = get_file_storage()->get_area_files($context->id, self::COMPONENT, $filearea, $itemid, 'id DESC', false);
        return $files ? reset($files) : null;
    }

    /**
     * Pluginfile URL of the single file of an area item. The path carries a revision so a replaced file is never
     * served from the browser cache: pluginfile.php/{ctx}/mod_missingphrase/{area}/{itemid}/{rev}/{name}.
     *
     * The site mascot is stored in the system context but served through the module context (so the module's
     * access rules apply): pass the module context and AREA_SITEMASCOT.
     *
     * @param context $context module context
     * @param string $filearea one of the AREA_* constants
     * @param int $itemid item id
     * @return moodle_url|null
     */
    public static function get_url(context $context, string $filearea, int $itemid): ?moodle_url {
        $source = $filearea === self::AREA_SITEMASCOT ? \context_system::instance() : $context;
        $file = self::get_file($source, $filearea, $itemid);
        if (!$file) {
            return null;
        }
        return moodle_url::make_pluginfile_url(
            $context->id,
            self::COMPONENT,
            $filearea,
            $itemid,
            '/' . $file->get_timemodified() . '/',
            $file->get_filename()
        );
    }

    /**
     * Copy the file of one area item to another item (revision copies), if there is one.
     *
     * @param context_module $context module context
     * @param string $fromarea source area
     * @param int $fromitem source item id
     * @param string $toarea target area
     * @param int $toitem target item id
     * @return void
     */
    public static function copy(context_module $context, string $fromarea, int $fromitem, string $toarea, int $toitem): void {
        $file = self::get_file($context, $fromarea, $fromitem);
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, self::COMPONENT, $toarea, $toitem);
        if ($file) {
            $fs->create_file_from_storedfile(['filearea' => $toarea, 'itemid' => $toitem], $file);
        }
    }

    /**
     * First bytes of a stored file.
     *
     * @param stored_file $file file
     * @return string up to 16 bytes
     */
    public static function read_head(stored_file $file): string {
        $handle = $file->get_content_file_handle();
        if (!$handle) {
            return '';
        }
        $head = (string) fread($handle, 16);
        fclose($handle);
        return $head;
    }
}
