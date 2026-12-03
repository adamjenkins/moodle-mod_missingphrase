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

use stdClass;

/**
 * Activity settings: constants, built-in and site defaults, choices and limits.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class instance_settings {
    /** @var int Hint never shown. */
    const HINT_NEVER = 0;
    /** @var int Hint shown before submission. */
    const HINT_BEFORE = 1;
    /** @var int Hint shown after submission. */
    const HINT_AFTER = 2;

    /** @var int Whole-sentence scoring. */
    const SCORING_WHOLE = 0;
    /** @var int Partial credit per gap. */
    const SCORING_PARTIAL = 1;

    /** @var int Grade: highest completed full attempt. */
    const GRADE_HIGHEST = 1;
    /** @var int Grade: first completed full attempt. */
    const GRADE_FIRST = 2;
    /** @var int Grade: latest completed full attempt. */
    const GRADE_LATEST = 3;
    /** @var int Grade: mean of completed full attempts. */
    const GRADE_MEAN = 4;

    /** @var int No mascot. */
    const MASCOT_NONE = 0;
    /** @var int The site default mascot. */
    const MASCOT_SITE = 1;
    /** @var int The mascot uploaded to the activity. */
    const MASCOT_UPLOADED = 2;

    /** @var int Maximum feedback pause in seconds. */
    const FEEDBACKPAUSE_MAX = 30;
    /** @var int Maximum selectable attempt limit. */
    const ATTEMPTS_MAX = 20;

    /** @var int Built-in maximum gaps per question (site setting maxgaps can lower or raise it up to GAPS_HARDMAX). */
    const GAPS_DEFAULT = 10;
    /** @var int Hard ceiling for gaps. */
    const GAPS_HARDMAX = 20;
    /** @var int Built-in maximum tiles per question. */
    const TILES_DEFAULT = 20;
    /** @var int Hard ceiling for tiles. */
    const TILES_HARDMAX = 40;
    /** @var int Default import ceiling: questions per package. */
    const IMPORT_QUESTIONS_DEFAULT = 200;
    /** @var int Default import ceiling: files per package. */
    const IMPORT_FILES_DEFAULT = 700;
    /** @var int Default import ceiling: compressed bytes (100 MB). */
    const IMPORT_ZIPBYTES_DEFAULT = 104857600;
    /** @var int Default import ceiling: expanded bytes (300 MB). */
    const IMPORT_EXPANDEDBYTES_DEFAULT = 314572800;

    /** @var string[] Instance settings that have a site default (admin settings mod_missingphrase/<name>). */
    const DEFAULTABLE = [
        'shufflequestions', 'shuffletiles', 'promptautoplay', 'tileaudio', 'fullautoplay', 'autoadvance',
        'feedbackpause', 'showhint', 'allowskip', 'scoring', 'maxattempts', 'grademethod', 'revisionpractice',
        'showsummary',
    ];

    /**
     * Built-in defaults (the brief's section 4a).
     *
     * @return array name => value
     */
    public static function get_builtin_defaults(): array {
        return [
            'shufflequestions' => 1,
            'shuffletiles' => 1,
            'promptautoplay' => 1,
            'tileaudio' => 1,
            'fullautoplay' => 1,
            'autoadvance' => 1,
            'feedbackpause' => 2,
            'showhint' => self::HINT_NEVER,
            'allowskip' => 0,
            'scoring' => self::SCORING_WHOLE,
            'maxattempts' => 0,
            'grademethod' => self::GRADE_HIGHEST,
            'revisionpractice' => 1,
            'showsummary' => 1,
            'mascot' => self::MASCOT_NONE,
            'grade' => 0,
            'completionsubmitall' => 1,
        ];
    }

    /**
     * Defaults for a new activity: site settings over the built-ins.
     *
     * @return array name => int value
     */
    public static function get_defaults(): array {
        $defaults = self::get_builtin_defaults();
        $config = (array) get_config('mod_missingphrase');
        foreach (self::DEFAULTABLE as $name) {
            if (isset($config[$name]) && $config[$name] !== '' && is_numeric($config[$name])) {
                $defaults[$name] = (int) $config[$name];
            }
        }
        $defaults['feedbackpause'] = self::clamp_pause($defaults['feedbackpause']);
        return $defaults;
    }

    /**
     * Clamp a feedback pause to 0..FEEDBACKPAUSE_MAX seconds.
     *
     * @param mixed $value raw value
     * @return int
     */
    public static function clamp_pause($value): int {
        return max(0, min(self::FEEDBACKPAUSE_MAX, (int) $value));
    }

    /**
     * Whether an instance is graded (a positive point maximum grade).
     *
     * @param stdClass $instance missingphrase record
     * @return bool
     */
    public static function is_graded(stdClass $instance): bool {
        return (int) ($instance->grade ?? 0) > 0;
    }

    /**
     * Effective full-attempt limit: only applies when graded.
     *
     * @param stdClass $instance missingphrase record
     * @return int 0 = unlimited
     */
    public static function effective_attempt_limit(stdClass $instance): int {
        return self::is_graded($instance) ? max(0, (int) $instance->maxattempts) : 0;
    }

    /**
     * Maximum gaps per question (site setting, bounded).
     *
     * @return int
     */
    public static function max_gaps(): int {
        $value = (int) (get_config('mod_missingphrase', 'maxgaps') ?: self::GAPS_DEFAULT);
        return max(1, min(self::GAPS_HARDMAX, $value));
    }

    /**
     * Maximum tiles per question (site setting, bounded).
     *
     * @return int
     */
    public static function max_tiles(): int {
        $value = (int) (get_config('mod_missingphrase', 'maxtiles') ?: self::TILES_DEFAULT);
        return max(2, min(self::TILES_HARDMAX, $value));
    }

    /**
     * Import limits (site settings, defaults above).
     *
     * @return array keys questions, files, zipbytes and expandedbytes (all int)
     */
    public static function import_limits(): array {
        $get = function (string $name, int $default): int {
            $value = (int) get_config('mod_missingphrase', $name);
            return $value > 0 ? $value : $default;
        };
        return [
            'questions' => $get('importmaxquestions', self::IMPORT_QUESTIONS_DEFAULT),
            'files' => $get('importmaxfiles', self::IMPORT_FILES_DEFAULT),
            'zipbytes' => $get('importmaxzipbytes', self::IMPORT_ZIPBYTES_DEFAULT),
            'expandedbytes' => $get('importmaxexpandedbytes', self::IMPORT_EXPANDEDBYTES_DEFAULT),
        ];
    }

    /**
     * Yes / No choices.
     *
     * @return array
     */
    public static function get_yesno_choices(): array {
        return [0 => get_string('no'), 1 => get_string('yes')];
    }

    /**
     * Hint choices.
     *
     * @return array
     */
    public static function get_hint_choices(): array {
        return [
            self::HINT_NEVER => get_string('hintnever', 'mod_missingphrase'),
            self::HINT_BEFORE => get_string('hintbefore', 'mod_missingphrase'),
            self::HINT_AFTER => get_string('hintafter', 'mod_missingphrase'),
        ];
    }

    /**
     * Scoring rule choices.
     *
     * @return array
     */
    public static function get_scoring_choices(): array {
        return [
            self::SCORING_WHOLE => get_string('scoringwhole', 'mod_missingphrase'),
            self::SCORING_PARTIAL => get_string('scoringpartial', 'mod_missingphrase'),
        ];
    }

    /**
     * Grade aggregation choices.
     *
     * @return array
     */
    public static function get_grademethod_choices(): array {
        return [
            self::GRADE_HIGHEST => get_string('gradehighest', 'mod_missingphrase'),
            self::GRADE_FIRST => get_string('gradefirst', 'mod_missingphrase'),
            self::GRADE_LATEST => get_string('gradelatest', 'mod_missingphrase'),
            self::GRADE_MEAN => get_string('grademean', 'mod_missingphrase'),
        ];
    }

    /**
     * Attempt limit choices (0 = unlimited).
     *
     * @return array
     */
    public static function get_attempts_choices(): array {
        $choices = [0 => get_string('unlimited')];
        for ($i = 1; $i <= self::ATTEMPTS_MAX; $i++) {
            $choices[$i] = (string) $i;
        }
        return $choices;
    }

    /**
     * Mascot choices.
     *
     * @return array
     */
    public static function get_mascot_choices(): array {
        return [
            self::MASCOT_NONE => get_string('mascotnone', 'mod_missingphrase'),
            self::MASCOT_SITE => get_string('mascotsite', 'mod_missingphrase'),
            self::MASCOT_UPLOADED => get_string('mascotuploaded', 'mod_missingphrase'),
        ];
    }
}
