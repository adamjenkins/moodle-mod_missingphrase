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

/**
 * Tells an audio-only MP4 recording from an MP4 video when the file's brand does not say.
 *
 * Audio brands (M4A and the like) are recognised from the first bytes. Some phone recorders write sound-only files
 * with a general brand such as "isom" or "mp42", which videos use too, so for those the tracks are read: the file is
 * a recording when it has a sound track and no picture track. The content is not trusted: every box must lie inside
 * its parent, and the number of boxes read is limited.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mp4 {
    /** @var string[] Major brands that only sound files use. */
    const AUDIO_BRANDS = ['M4A ', 'M4B ', 'M4P ', 'F4A ', 'F4B '];
    /** @var string[] Major brands that both sound files and videos use. */
    const GENERAL_BRANDS = ['isom', 'iso2', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42', 'dash', '3gp4', '3gp5', '3gp6'];
    /** @var int Most boxes read in one file: a hostile file of empty boxes must not keep the server busy. */
    const MAX_BOXES = 5000;
    /** @var string[] The boxes that lead to a track's handler. */
    const HANDLER_PATH = ['moov', 'trak', 'mdia', 'hdlr'];

    /**
     * Whether the first bytes are those of an MP4 file with one of the given major brands.
     *
     * @param string $head at least the first 12 bytes of the file
     * @param string[] $brands four-character brands
     * @return bool
     */
    public static function has_brand(string $head, array $brands): bool {
        return substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), $brands, true);
    }

    /**
     * Whether an open MP4 file of a general brand has at least one sound track and no picture track.
     *
     * @param resource $handle seekable stream; its position is changed
     * @param int $size length of the file in bytes
     * @return bool false as well when the file is damaged or cut short
     */
    public static function is_audio_only($handle, int $size): bool {
        if (fseek($handle, 0) !== 0 || !self::has_brand((string) fread($handle, 12), self::GENERAL_BRANDS)) {
            return false;
        }
        $handlers = [];
        $budget = self::MAX_BOXES;
        if (!self::read_handlers($handle, 0, $size, self::HANDLER_PATH, $budget, $handlers)) {
            return false;
        }
        return in_array('soun', $handlers, true) && !array_intersect($handlers, ['vide', 'auxv', 'pict']);
    }

    /**
     * Collect the handler types ("soun", "vide"...) of the tracks between two positions.
     *
     * @param resource $handle seekable stream
     * @param int $position where the first box starts
     * @param int $end where the enclosing box, or the file, ends
     * @param string[] $path box types still to go through, the last one being the handler
     * @param int $budget boxes that may still be read
     * @param string[] $handlers handler types found so far
     * @return bool false when the boxes are damaged, reach past the end or are too many
     */
    private static function read_handlers($handle, int $position, int $end, array $path, int &$budget, array &$handlers): bool {
        while ($end - $position >= 8) {
            $budget--;
            if ($budget < 0 || fseek($handle, $position) !== 0) {
                return false;
            }
            $header = (string) fread($handle, 16);
            if (strlen($header) < 8) {
                return false;
            }
            $length = unpack('N', $header)[1];
            $headerlength = 8;
            if ($length === 1) {
                // The length is in the 64 bits after the type.
                if (strlen($header) < 16) {
                    return false;
                }
                $length = unpack('J', $header, 8)[1];
                $headerlength = 16;
            } else if ($length === 0) {
                // The box runs to the end.
                $length = $end - $position;
            }
            if ($length < $headerlength || $length > $end - $position) {
                return false;
            }
            if (substr($header, 4, 4) === $path[0]) {
                $start = $position + $headerlength;
                if (count($path) > 1) {
                    if (!self::read_handlers($handle, $start, $position + $length, array_slice($path, 1), $budget, $handlers)) {
                        return false;
                    }
                } else {
                    // Version and flags, a reserved field, then the handler type, four bytes each.
                    if ($length < $headerlength + 12 || fseek($handle, $start + 8) !== 0) {
                        return false;
                    }
                    $handlers[] = (string) fread($handle, 4);
                }
            }
            $position += $length;
        }
        return true;
    }
}
