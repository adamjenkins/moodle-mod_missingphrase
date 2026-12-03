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
 * Activity settings form for mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

use mod_missingphrase\local\instance_settings;
use mod_missingphrase\local\media;

/**
 * Activity settings form.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_missingphrase_mod_form extends moodleform_mod {
    /**
     * Form definition.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $defaults = instance_settings::get_defaults();
        $yesno = instance_settings::get_yesno_choices();

        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $this->standard_intro_elements();

        // Presentation and audio.
        $mform->addElement('header', 'presentationhdr', get_string('presentationhdr', 'mod_missingphrase'));
        $selects = [
            'shufflequestions' => $yesno,
            'shuffletiles' => $yesno,
            'promptautoplay' => $yesno,
            'tileaudio' => $yesno,
            'fullautoplay' => $yesno,
            'autoadvance' => $yesno,
        ];
        foreach ($selects as $name => $choices) {
            $mform->addElement('select', $name, get_string($name, 'mod_missingphrase'), $choices);
            $mform->addHelpButton($name, $name, 'mod_missingphrase');
            $mform->setDefault($name, $defaults[$name]);
        }
        $mform->addElement('text', 'feedbackpause', get_string('feedbackpause', 'mod_missingphrase'), ['size' => 4]);
        $mform->setType('feedbackpause', PARAM_INT);
        $mform->addHelpButton('feedbackpause', 'feedbackpause', 'mod_missingphrase');
        $mform->setDefault('feedbackpause', $defaults['feedbackpause']);
        $mform->hideIf('feedbackpause', 'autoadvance', 'eq', 0);

        $mform->addElement(
            'select',
            'showhint',
            get_string('showhint', 'mod_missingphrase'),
            instance_settings::get_hint_choices()
        );
        $mform->addHelpButton('showhint', 'showhint', 'mod_missingphrase');
        $mform->setDefault('showhint', $defaults['showhint']);

        foreach (['allowskip', 'revisionpractice', 'showsummary'] as $name) {
            $mform->addElement('select', $name, get_string($name, 'mod_missingphrase'), $yesno);
            $mform->addHelpButton($name, $name, 'mod_missingphrase');
            $mform->setDefault($name, $defaults[$name]);
        }

        // Mascot.
        $mform->addElement('select', 'mascot', get_string('mascot', 'mod_missingphrase'), instance_settings::get_mascot_choices());
        $mform->addHelpButton('mascot', 'mascot', 'mod_missingphrase');
        $mform->setDefault('mascot', instance_settings::MASCOT_NONE);
        $mform->addElement(
            'filemanager',
            'mascotfile',
            get_string('mascotfile', 'mod_missingphrase'),
            null,
            media::filemanager_options(media::AREA_MASCOT)
        );
        $mform->hideIf('mascotfile', 'mascot', 'neq', instance_settings::MASCOT_UPLOADED);

        // Grading: the standard grade element ("None" = ungraded), then the scoring and attempt rules.
        $this->standard_grading_coursemodule_elements();
        $mform->setDefault('grade', 0);
        $mform->addElement(
            'select',
            'scoring',
            get_string('scoring', 'mod_missingphrase'),
            instance_settings::get_scoring_choices()
        );
        $mform->addHelpButton('scoring', 'scoring', 'mod_missingphrase');
        $mform->setDefault('scoring', $defaults['scoring']);
        $mform->addElement(
            'select',
            'maxattempts',
            get_string('maxattempts', 'mod_missingphrase'),
            instance_settings::get_attempts_choices()
        );
        $mform->addHelpButton('maxattempts', 'maxattempts', 'mod_missingphrase');
        $mform->setDefault('maxattempts', $defaults['maxattempts']);
        $mform->addElement(
            'select',
            'grademethod',
            get_string('grademethod', 'mod_missingphrase'),
            instance_settings::get_grademethod_choices()
        );
        $mform->addHelpButton('grademethod', 'grademethod', 'mod_missingphrase');
        $mform->setDefault('grademethod', $defaults['grademethod']);
        foreach (['scoring', 'maxattempts', 'grademethod'] as $name) {
            $mform->hideIf($name, 'grade[modgrade_type]', 'eq', 'none');
        }

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Prepare the mascot draft area.
     *
     * @param array $defaultvalues form defaults (changed in place)
     * @return void
     */
    public function data_preprocessing(&$defaultvalues) {
        parent::data_preprocessing($defaultvalues);
        $context = $this->context instanceof context_module ? $this->context : null;
        $defaultvalues['mascotfile'] = media::prepare_draft($context, media::AREA_MASCOT, 0);
        if (empty($this->_instance)) {
            $defaultvalues['completionsubmitall' . $this->get_suffix()] = 1;
        }
    }

    /**
     * Keep the custom completion rule off when completion is unlocked and the box is cleared.
     *
     * @param stdClass $data submitted data
     * @return void
     */
    public function data_postprocessing($data) {
        parent::data_postprocessing($data);
        if (!empty($data->completionunlocked)) {
            $suffix = $this->get_suffix();
            if (empty($data->{'completionsubmitall' . $suffix})) {
                $data->{'completionsubmitall' . $suffix} = 0;
            }
        }
    }

    /**
     * Validation.
     *
     * @param array $data submitted data
     * @param array $files files
     * @return array errors
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (isset($data['grade']) && (int) $data['grade'] < 0) {
            $errors['grade'] = get_string('errornoscales', 'mod_missingphrase');
        }
        $pause = $data['feedbackpause'] ?? 0;
        if (!is_numeric($pause) || (int) $pause < 0 || (int) $pause > instance_settings::FEEDBACKPAUSE_MAX) {
            $errors['feedbackpause'] = get_string('errorfeedbackpause', 'mod_missingphrase', instance_settings::FEEDBACKPAUSE_MAX);
        }
        if ((int) ($data['mascot'] ?? 0) === instance_settings::MASCOT_UPLOADED) {
            $check = media::check_draft(media::AREA_MASCOT, (int) ($data['mascotfile'] ?? 0));
            if ($check === null) {
                $errors['mascotfile'] = get_string('errormascotmissing', 'mod_missingphrase');
            } else if ($check === false) {
                $errors['mascotfile'] = get_string('invalidmediafile', 'mod_missingphrase');
            }
        }
        // An ungraded activity has no grade item, so a grade completion condition could never be met.
        $suffix = $this->get_suffix();
        if ((int) ($data['grade'] ?? 0) <= 0 && !empty($data['completionusegrade' . $suffix])) {
            $errors['completionusegrade' . $suffix] = get_string('errorungradedgradecompletion', 'mod_missingphrase');
        }
        return $errors;
    }

    /**
     * Custom completion rule: every question submitted in one full session.
     *
     * @return array element names
     */
    public function add_completion_rules() {
        $mform = $this->_form;
        $element = 'completionsubmitall' . $this->get_suffix();
        $mform->addElement('checkbox', $element, '', get_string('completionsubmitall', 'mod_missingphrase'));
        $mform->addHelpButton($element, 'completionsubmitall', 'mod_missingphrase');
        return [$element];
    }

    /**
     * Whether the custom completion rule is enabled.
     *
     * @param array $data submitted data
     * @return bool
     */
    public function completion_rule_enabled($data) {
        return !empty($data['completionsubmitall' . $this->get_suffix()]);
    }
}
