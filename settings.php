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

/**
 * Site settings for mod_missingphrase: defaults for new activities, the site mascot and safety limits.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_missingphrase\local\instance_settings;
use mod_missingphrase\local\media;

if ($ADMIN->fulltree) {
    $builtin = instance_settings::get_builtin_defaults();
    $yesno = [0 => new lang_string('no'), 1 => new lang_string('yes')];

    $settings->add(new admin_setting_heading(
        'mod_missingphrase/defaultsheading',
        new lang_string('defaultsheading', 'mod_missingphrase'),
        new lang_string('defaultsheading_desc', 'mod_missingphrase')
    ));
    foreach (
        ['shufflequestions', 'shuffletiles', 'promptautoplay', 'tileaudio', 'fullautoplay', 'autoadvance',
            'allowskip', 'revisionpractice', 'showsummary'] as $name
    ) {
        $settings->add(new admin_setting_configselect(
            'mod_missingphrase/' . $name,
            new lang_string($name, 'mod_missingphrase'),
            new lang_string($name . '_help', 'mod_missingphrase'),
            $builtin[$name],
            $yesno
        ));
    }
    $settings->add(new admin_setting_configtext(
        'mod_missingphrase/feedbackpause',
        new lang_string('feedbackpause', 'mod_missingphrase'),
        new lang_string('feedbackpause_help', 'mod_missingphrase'),
        $builtin['feedbackpause'],
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configselect(
        'mod_missingphrase/showhint',
        new lang_string('showhint', 'mod_missingphrase'),
        new lang_string('showhint_help', 'mod_missingphrase'),
        $builtin['showhint'],
        [
            instance_settings::HINT_NEVER => new lang_string('hintnever', 'mod_missingphrase'),
            instance_settings::HINT_BEFORE => new lang_string('hintbefore', 'mod_missingphrase'),
            instance_settings::HINT_AFTER => new lang_string('hintafter', 'mod_missingphrase'),
        ]
    ));
    $settings->add(new admin_setting_configselect(
        'mod_missingphrase/scoring',
        new lang_string('scoring', 'mod_missingphrase'),
        new lang_string('scoring_help', 'mod_missingphrase'),
        $builtin['scoring'],
        [
            instance_settings::SCORING_WHOLE => new lang_string('scoringwhole', 'mod_missingphrase'),
            instance_settings::SCORING_PARTIAL => new lang_string('scoringpartial', 'mod_missingphrase'),
        ]
    ));
    $attempts = [0 => new lang_string('unlimited')];
    for ($i = 1; $i <= instance_settings::ATTEMPTS_MAX; $i++) {
        $attempts[$i] = (string) $i;
    }
    $settings->add(new admin_setting_configselect(
        'mod_missingphrase/maxattempts',
        new lang_string('maxattempts', 'mod_missingphrase'),
        new lang_string('maxattempts_help', 'mod_missingphrase'),
        $builtin['maxattempts'],
        $attempts
    ));
    $settings->add(new admin_setting_configselect(
        'mod_missingphrase/grademethod',
        new lang_string('grademethod', 'mod_missingphrase'),
        new lang_string('grademethod_help', 'mod_missingphrase'),
        $builtin['grademethod'],
        [
            instance_settings::GRADE_HIGHEST => new lang_string('gradehighest', 'mod_missingphrase'),
            instance_settings::GRADE_FIRST => new lang_string('gradefirst', 'mod_missingphrase'),
            instance_settings::GRADE_LATEST => new lang_string('gradelatest', 'mod_missingphrase'),
            instance_settings::GRADE_MEAN => new lang_string('grademean', 'mod_missingphrase'),
        ]
    ));

    $settings->add(new admin_setting_heading(
        'mod_missingphrase/mascotheading',
        new lang_string('mascotheading', 'mod_missingphrase'),
        new lang_string('mascotheading_desc', 'mod_missingphrase')
    ));
    $settings->add(new admin_setting_configstoredfile(
        'mod_missingphrase/sitemascot',
        new lang_string('sitemascot', 'mod_missingphrase'),
        new lang_string('sitemascot_desc', 'mod_missingphrase'),
        media::AREA_SITEMASCOT,
        0,
        ['maxfiles' => 1, 'accepted_types' => media::accepted_types(media::AREA_SITEMASCOT)]
    ));

    $settings->add(new admin_setting_heading(
        'mod_missingphrase/limitsheading',
        new lang_string('limitsheading', 'mod_missingphrase'),
        new lang_string('limitsheading_desc', 'mod_missingphrase')
    ));
    $settings->add(new admin_setting_configtext(
        'mod_missingphrase/maxgaps',
        new lang_string('maxgaps', 'mod_missingphrase'),
        new lang_string('maxgaps_desc', 'mod_missingphrase', instance_settings::GAPS_HARDMAX),
        instance_settings::GAPS_DEFAULT,
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configtext(
        'mod_missingphrase/maxtiles',
        new lang_string('maxtiles', 'mod_missingphrase'),
        new lang_string('maxtiles_desc', 'mod_missingphrase', instance_settings::TILES_HARDMAX),
        instance_settings::TILES_DEFAULT,
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configtext(
        'mod_missingphrase/importmaxquestions',
        new lang_string('importmaxquestions', 'mod_missingphrase'),
        new lang_string('importmaxquestions_desc', 'mod_missingphrase'),
        instance_settings::IMPORT_QUESTIONS_DEFAULT,
        PARAM_INT,
        6
    ));
    $settings->add(new admin_setting_configtext(
        'mod_missingphrase/importmaxfiles',
        new lang_string('importmaxfiles', 'mod_missingphrase'),
        new lang_string('importmaxfiles_desc', 'mod_missingphrase'),
        instance_settings::IMPORT_FILES_DEFAULT,
        PARAM_INT,
        6
    ));
    $settings->add(new admin_setting_configtext(
        'mod_missingphrase/importmaxzipbytes',
        new lang_string('importmaxzipbytes', 'mod_missingphrase'),
        new lang_string('importmaxzipbytes_desc', 'mod_missingphrase'),
        instance_settings::IMPORT_ZIPBYTES_DEFAULT,
        PARAM_INT,
        12
    ));
    $settings->add(new admin_setting_configtext(
        'mod_missingphrase/importmaxexpandedbytes',
        new lang_string('importmaxexpandedbytes', 'mod_missingphrase'),
        new lang_string('importmaxexpandedbytes_desc', 'mod_missingphrase'),
        instance_settings::IMPORT_EXPANDEDBYTES_DEFAULT,
        PARAM_INT,
        12
    ));
    $settings->add(new admin_setting_configtext(
        'mod_missingphrase/sessionexpirydays',
        new lang_string('sessionexpirydays', 'mod_missingphrase'),
        new lang_string('sessionexpirydays_desc', 'mod_missingphrase'),
        30,
        PARAM_INT,
        4
    ));
}
