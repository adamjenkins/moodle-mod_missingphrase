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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');
// The FILE_* return types are defined in repository/lib.php.
require_once($CFG->dirroot . '/repository/lib.php');

use mod_missingphrase\local\importer;
use mod_missingphrase\local\instance_settings;
use mod_missingphrase\local\media;

/**
 * Import step 1: upload a ZIP or loose files (CSV manifests and recordings) and choose append or replace.
 *
 * Custom data: `cmid` (int), `maxbytes` (int, largest single upload), `questioncount` (int, existing questions),
 * `templateurl` (moodle_url of the CSV template download).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_form extends \moodleform {
    /**
     * Form definition.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $limits = instance_settings::import_limits();

        $mform->addElement('hidden', 'id', (int) $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);

        $intro = get_string('importintro', 'mod_missingphrase', (object) [
            'questions' => $limits['questions'],
            'files' => $limits['files'],
        ]);
        $template = \html_writer::link(
            $this->_customdata['templateurl'],
            get_string('importtemplate', 'mod_missingphrase')
        );
        $mform->addElement(
            'static',
            'importintro',
            '',
            \html_writer::tag('p', s($intro)) . \html_writer::tag('p', $template . '<br>' .
                \html_writer::span(get_string('importtemplatenote', 'mod_missingphrase'), 'small text-muted'))
        );

        $types = array_merge(['.zip', '.csv', '.json'], media::accepted_types(media::AREA_TILE));
        $maxbytes = (int) ($this->_customdata['maxbytes'] ?? 0);
        if ($maxbytes <= 0 || $maxbytes > $limits['zipbytes']) {
            $maxbytes = $limits['zipbytes'];
        }
        $mform->addElement('filemanager', 'importfiles', get_string('importfiles', 'mod_missingphrase'), null, [
            'subdirs' => 0,
            'maxfiles' => $limits['files'],
            'maxbytes' => $maxbytes,
            'accepted_types' => $types,
            'return_types' => FILE_INTERNAL,
        ]);
        $mform->addRule('importfiles', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('importfiles', 'importfiles', 'mod_missingphrase');

        $count = (int) ($this->_customdata['questioncount'] ?? 0);
        $choices = [
            importer::MODE_APPEND => get_string('importappend', 'mod_missingphrase'),
            importer::MODE_REPLACE => get_string('importreplace', 'mod_missingphrase', $count),
        ];
        $radios = [];
        foreach ($choices as $value => $label) {
            $radios[] = $mform->createElement('radio', 'importmode', '', $label, $value);
        }
        $mform->addGroup($radios, 'importmodegroup', get_string('importmode', 'mod_missingphrase'), ['<br>'], false);
        $mform->setType('importmode', PARAM_ALPHA);
        $mform->setDefault('importmode', importer::MODE_APPEND);
        $mform->addHelpButton('importmodegroup', 'importmode', 'mod_missingphrase');

        $this->add_action_buttons(true, get_string('importcheck', 'mod_missingphrase'));
    }

    /**
     * Validation: at least one file, and a known mode.
     *
     * @param array $data submitted data
     * @param array $files not used
     * @return array errors
     */
    public function validation($data, $files) {
        global $USER;
        $errors = parent::validation($data, $files);
        $draft = get_file_storage()->get_area_files(
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            (int) ($data['importfiles'] ?? 0),
            'id',
            false
        );
        if (!$draft) {
            $errors['importfiles'] = get_string('required');
        }
        if (!in_array($data['importmode'] ?? '', [importer::MODE_APPEND, importer::MODE_REPLACE], true)) {
            $errors['importmodegroup'] = get_string('required');
        }
        return $errors;
    }
}
