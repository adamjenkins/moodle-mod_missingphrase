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
// The FILE_* return types used by media::filemanager_options() are defined in repository/lib.php.
require_once($CFG->dirroot . '/repository/lib.php');

use context_module;
use mod_missingphrase\local\importer;
use mod_missingphrase\local\instance_settings;
use mod_missingphrase\local\media;
use mod_missingphrase\local\questions;
use stdClass;

/**
 * Add or edit one question: id, sentence template with gaps, texts, both sentence recordings, tiles, the correct tile
 * per gap, optional alternative accepted answers, feedback and Publish.
 *
 * Tiles and alternatives are numbered slots (`tileid_N`, `label_N`, `tilenotes_N`, `tileaudio_N`; `altid_N`,
 * `altmap_N`, `altaudio_N`); an empty slot is ignored. "Add more tiles" and "Add an alternative" are no-submit
 * buttons that re-display the form with more slots (explicit slots, not repeat_elements()).
 *
 * The answer is one select per gap (`answer_<gapid>`, value = tile slot index, -1 = none). The gaps come from the
 * sentence as posted (or as stored, on first display): after changing the sentence, "Update gaps" (a no-submit button)
 * re-displays the form with one select per gap of the new sentence. Saving without it also works: a new gap then has no
 * tile, which validation reports next to that gap's select. This is reliable without JavaScript;
 * amd/src/question_editor.js only adds an "Add gap" button and a live preview.
 *
 * Validation: consistency problems (bad ids, duplicate tiles, unknown or reused tiles, bad gap names) always block
 * saving; completeness problems (no sentence or gaps, unmapped gaps, too few tiles, missing recordings) block only when
 * Publish is ticked, so an incomplete question can be kept as a draft.
 *
 * Custom data: `cmid` (int), `instance` (stdClass), `questionid` (int, 0 = new), `hasdata` (bool, learner data exists),
 * `current` (array|null: [modelsentence, problems (string[]), previewurl] of the stored question), `sentence` (stored
 * sentence), `tiles` (stored tiles: list of [tileid, label]), `tileslots`, `altslots` (initial slot counts).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_form extends \moodleform {
    /** @var int Tile slots added by "Add more tiles". */
    const TILES_STEP = 2;
    /** @var int Most alternative answer slots. */
    const ALTS_MAX = 10;

    /** @var int Tile slots shown. */
    protected $tileslots = 0;
    /** @var int Alternative answer slots shown. */
    protected $altslots = 0;
    /** @var string[] Gap ids shown as answer selects. */
    protected $gaps = [];

    /**
     * Form definition.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $custom = $this->_customdata;

        // Slot counts: the initial value, or the posted one plus what an "add" button asked for. Buttons are read as
        // PARAM_BOOL: any non-empty button label cleans to true (PARAM_INT would clean it to 0).
        $tileslots = optional_param('tileslots', (int) ($custom['tileslots'] ?? 4), PARAM_INT);
        if (optional_param('addtiles', false, PARAM_BOOL)) {
            $tileslots += self::TILES_STEP;
        }
        $this->tileslots = max(2, min(instance_settings::max_tiles(), $tileslots));
        $altslots = optional_param('altslots', (int) ($custom['altslots'] ?? 1), PARAM_INT);
        if (optional_param('addalt', false, PARAM_BOOL)) {
            $altslots++;
        }
        $this->altslots = max(1, min(self::ALTS_MAX, $altslots));

        // Gaps of the sentence as posted, else as stored.
        $sentence = questions::clean_line(optional_param('sentence', (string) ($custom['sentence'] ?? ''), PARAM_TEXT));
        $this->gaps = array_slice(questions::parse_sentence($sentence)['gaps'], 0, instance_settings::max_gaps());

        $mform->addElement('hidden', 'id', (int) $custom['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'questionid', (int) ($custom['questionid'] ?? 0));
        $mform->setType('questionid', PARAM_INT);
        $mform->addElement('hidden', 'tileslots');
        $mform->setType('tileslots', PARAM_INT);
        $mform->setConstant('tileslots', $this->tileslots);
        $mform->addElement('hidden', 'altslots');
        $mform->setType('altslots', PARAM_INT);
        $mform->setConstant('altslots', $this->altslots);

        if (!empty($custom['hasdata'])) {
            $warning = \html_writer::div(
                s(get_string('editwarninglearnerdata', 'mod_missingphrase')),
                'alert alert-warning',
                ['role' => 'alert']
            );
            $mform->addElement('html', $warning);
        }
        if (!empty($custom['current'])) {
            $this->add_current_summary($custom['current']);
        }

        // The question.
        $mform->addElement('header', 'questionhdr', get_string('questionhdr', 'mod_missingphrase'));
        $mform->setExpanded('questionhdr', true);
        $mform->addElement('text', 'qid', get_string('qid', 'mod_missingphrase'), ['size' => 20, 'maxlength' => 30]);
        $mform->setType('qid', PARAM_TEXT);
        $mform->addRule('qid', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('qid', 'qid', 'mod_missingphrase');
        $mform->addElement('text', 'title', get_string('questiontitle', 'mod_missingphrase'), ['size' => 60]);
        $mform->setType('title', PARAM_TEXT);
        $mform->addHelpButton('title', 'questiontitle', 'mod_missingphrase');
        $attributes = ['size' => 80, 'data-missingphrase-sentence' => 1];
        $mform->addElement('text', 'sentence', get_string('sentencetemplate', 'mod_missingphrase'), $attributes);
        $mform->setType('sentence', PARAM_TEXT);
        $mform->addHelpButton('sentence', 'sentencetemplate', 'mod_missingphrase');
        $textarea = ['rows' => 2, 'cols' => 60];
        $mform->addElement('textarea', 'instructions', get_string('instructions', 'mod_missingphrase'), $textarea);
        $mform->setType('instructions', PARAM_TEXT);
        $mform->addHelpButton('instructions', 'instructions', 'mod_missingphrase');
        $mform->addElement('text', 'lang', get_string('questionlang', 'mod_missingphrase'), ['size' => 8, 'maxlength' => 30]);
        $mform->setType('lang', PARAM_ALPHANUMEXT);
        $mform->addHelpButton('lang', 'questionlang', 'mod_missingphrase');
        $mform->addElement('textarea', 'hint', get_string('hint', 'mod_missingphrase'), $textarea);
        $mform->setType('hint', PARAM_TEXT);
        $mform->addHelpButton('hint', 'hint', 'mod_missingphrase');
        $mform->addElement('textarea', 'notes', get_string('teachernotes', 'mod_missingphrase'), $textarea);
        $mform->setType('notes', PARAM_TEXT);
        $mform->addHelpButton('notes', 'teachernotes', 'mod_missingphrase');
        $mform->addElement('text', 'weight', get_string('weight', 'mod_missingphrase'), ['size' => 6]);
        // Kept as text so validation() can name a bad value; PARAM_FLOAT would silently turn it into 0.
        $mform->setType('weight', PARAM_RAW_TRIMMED);
        $mform->setDefault('weight', '1');
        $mform->addHelpButton('weight', 'weight', 'mod_missingphrase');

        // Sentence recordings.
        $mform->addElement('header', 'recordingshdr', get_string('recordingshdr', 'mod_missingphrase'));
        $mform->setExpanded('recordingshdr', true);
        $options = media::filemanager_options(media::AREA_PROMPT);
        $mform->addElement('filemanager', 'promptaudio', get_string('promptaudio', 'mod_missingphrase'), null, $options);
        $mform->addHelpButton('promptaudio', 'promptaudio', 'mod_missingphrase');
        $options = media::filemanager_options(media::AREA_FULL);
        $mform->addElement('filemanager', 'fullaudio', get_string('fullaudio', 'mod_missingphrase'), null, $options);
        $mform->addHelpButton('fullaudio', 'fullaudio', 'mod_missingphrase');

        // Tiles.
        $mform->addElement('header', 'tileshdr', get_string('tileshdr', 'mod_missingphrase'));
        $mform->setExpanded('tileshdr', true);
        $mform->addElement('static', 'tilesintro', '', s(get_string('tilesintro', 'mod_missingphrase')));
        $tileaudio = media::filemanager_options(media::AREA_TILE);
        for ($i = 0; $i < $this->tileslots; $i++) {
            $n = $i + 1;
            $attributes = ['size' => 30, 'data-missingphrase-tilelabel' => $i];
            $mform->addElement('text', 'label_' . $i, get_string('tilelabeln', 'mod_missingphrase', $n), $attributes);
            $mform->setType('label_' . $i, PARAM_TEXT);
            $attributes = ['size' => 20, 'maxlength' => 30, 'data-missingphrase-tileid' => $i];
            $mform->addElement('text', 'tileid_' . $i, get_string('tileidn', 'mod_missingphrase', $n), $attributes);
            $mform->setType('tileid_' . $i, PARAM_TEXT);
            $label = get_string('tileaudion', 'mod_missingphrase', $n);
            $mform->addElement('filemanager', 'tileaudio_' . $i, $label, null, $tileaudio);
            $mform->addElement('text', 'tilenotes_' . $i, get_string('tilenotesn', 'mod_missingphrase', $n), ['size' => 60]);
            $mform->setType('tilenotes_' . $i, PARAM_TEXT);
            if ($i === 0) {
                $mform->addHelpButton('label_0', 'tilelabel', 'mod_missingphrase');
                $mform->addHelpButton('tileid_0', 'tileid', 'mod_missingphrase');
            }
        }
        if ($this->tileslots < instance_settings::max_tiles()) {
            $mform->addElement('submit', 'addtiles', get_string('addtiles', 'mod_missingphrase', self::TILES_STEP));
            $mform->registerNoSubmitButton('addtiles');
        }

        // The correct answer: one select per gap.
        $mform->addElement('header', 'answerhdr', get_string('answerhdr', 'mod_missingphrase'));
        $mform->setExpanded('answerhdr', true);
        $mform->addElement('static', 'answerintro', '', s(get_string('answerintro', 'mod_missingphrase')));
        $choices = $this->get_tile_choices();
        if ($this->gaps) {
            foreach ($this->gaps as $k => $gapid) {
                $name = 'answer_' . $gapid;
                $label = get_string('gapanswer', 'mod_missingphrase', (object) ['number' => $k + 1, 'gapid' => $gapid]);
                $mform->addElement('select', $name, $label, $choices, ['data-missingphrase-gap' => $gapid]);
                $mform->setType($name, PARAM_INT);
                $mform->setDefault($name, -1);
            }
        } else {
            $mform->addElement('static', 'nogaps', '', s(get_string('answernogaps', 'mod_missingphrase')));
        }
        $mform->addElement('submit', 'updategaps', get_string('updategaps', 'mod_missingphrase'));
        $mform->registerNoSubmitButton('updategaps');

        // Alternative accepted answers.
        $mform->addElement('header', 'althdr', get_string('althdr', 'mod_missingphrase'));
        $mform->setExpanded('althdr', (int) ($custom['altslots'] ?? 0) > 1 || $this->altslots > 1);
        $mform->addElement('static', 'altintro', '', s(get_string('altintro', 'mod_missingphrase')));
        $altaudio = media::filemanager_options(media::AREA_ALTFULL);
        for ($j = 0; $j < $this->altslots; $j++) {
            $n = $j + 1;
            $attributes = ['size' => 20, 'maxlength' => 30];
            $mform->addElement('text', 'altid_' . $j, get_string('altidn', 'mod_missingphrase', $n), $attributes);
            $mform->setType('altid_' . $j, PARAM_TEXT);
            $mform->addElement('text', 'altmap_' . $j, get_string('altmapn', 'mod_missingphrase', $n), ['size' => 60]);
            $mform->setType('altmap_' . $j, PARAM_TEXT);
            $label = get_string('altaudion', 'mod_missingphrase', $n);
            $mform->addElement('filemanager', 'altaudio_' . $j, $label, null, $altaudio);
            if ($j === 0) {
                $mform->addHelpButton('altmap_0', 'altmap', 'mod_missingphrase');
            }
        }
        if ($this->altslots < self::ALTS_MAX) {
            $mform->addElement('submit', 'addalt', get_string('addalt', 'mod_missingphrase'));
            $mform->registerNoSubmitButton('addalt');
        }

        // Feedback and publishing.
        $mform->addElement('header', 'feedbackhdr', get_string('feedbackhdr', 'mod_missingphrase'));
        $mform->addElement('textarea', 'feedbackcorrect', get_string('feedbackcorrect', 'mod_missingphrase'), $textarea);
        $mform->setType('feedbackcorrect', PARAM_TEXT);
        $label = get_string('feedbackincorrect', 'mod_missingphrase');
        $mform->addElement('textarea', 'feedbackincorrect', $label, $textarea);
        $mform->setType('feedbackincorrect', PARAM_TEXT);

        $mform->addElement('header', 'publishhdr', get_string('publishhdr', 'mod_missingphrase'));
        $mform->setExpanded('publishhdr', true);
        $label = get_string('publish', 'mod_missingphrase');
        $mform->addElement('advcheckbox', 'publish', $label, get_string('publish_label', 'mod_missingphrase'));
        $mform->addHelpButton('publish', 'publish', 'mod_missingphrase');

        $buttons = [
            $mform->createElement('submit', 'submitbutton', get_string('savechanges')),
            $mform->createElement('submit', 'savecontinue', get_string('saveandcontinue', 'mod_missingphrase')),
            $mform->createElement('cancel'),
        ];
        $mform->addGroup($buttons, 'buttonar', '', [' '], false);
        $mform->closeHeaderBefore('buttonar');
    }

    /**
     * Show the stored question's model sentence, its problems and a preview link above the form.
     *
     * @param array $current [modelsentence => string, problems => string[], previewurl => moodle_url|null]
     * @return void
     */
    protected function add_current_summary(array $current): void {
        $mform = $this->_form;
        $heading = \html_writer::tag('strong', s(get_string('modelsentence', 'mod_missingphrase')) . ': ');
        $html = \html_writer::tag('p', $heading . s($current['modelsentence'] ?? ''));
        if (!empty($current['problems'])) {
            $items = array_map(fn($p) => \html_writer::tag('li', s($p)), $current['problems']);
            $html .= \html_writer::tag('p', s(get_string('questionproblems', 'mod_missingphrase')), ['class' => 'mb-1'])
                . \html_writer::tag('ul', implode('', $items));
        }
        if (!empty($current['previewurl'])) {
            $link = \html_writer::link($current['previewurl'], s(get_string('previewquestion', 'mod_missingphrase')));
            $html .= \html_writer::tag('p', $link);
        }
        $mform->addElement('html', \html_writer::div($html, 'missingphrase-currentquestion border rounded p-2 mb-3'));
    }

    /**
     * Choices for a gap's select: none, then each tile slot ("1. toa (toa)"), from the posted or stored tiles.
     * Formslib prints option labels as HTML, so every label is escaped.
     *
     * @return array slot index => label
     */
    protected function get_tile_choices(): array {
        $stored = array_values($this->_customdata['tiles'] ?? []);
        $choices = [-1 => s(get_string('choosetile', 'mod_missingphrase'))];
        for ($i = 0; $i < $this->tileslots; $i++) {
            $label = questions::clean_line(optional_param('label_' . $i, (string) ($stored[$i]['label'] ?? ''), PARAM_TEXT));
            $tileid = trim(optional_param('tileid_' . $i, (string) ($stored[$i]['tileid'] ?? ''), PARAM_TEXT));
            $text = get_string('tilen', 'mod_missingphrase', $i + 1);
            if ($label !== '') {
                $text .= ': ' . $label;
            }
            if ($tileid !== '') {
                $text .= ' (' . $tileid . ')';
            }
            $choices[$i] = s($text);
        }
        return $choices;
    }

    /**
     * Gap ids shown as answer selects.
     *
     * @return string[]
     */
    public function get_gaps(): array {
        return $this->gaps;
    }

    /**
     * Validation: ids, weight, files (by content), consistency always; completeness when publishing.
     *
     * Files are checked through the draft areas (media::check_draft()); get_new_filename() must not be called here.
     *
     * @param array $data submitted data
     * @param array $files not used
     * @return array errors (HTML: every message is escaped)
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $add = function (string $element, string $message) use (&$errors): void {
            $message = s($message);
            $errors[$element] = isset($errors[$element]) ? $errors[$element] . '<br>' . $message : $message;
        };
        $instance = $this->_customdata['instance'];
        $questionid = (int) ($this->_customdata['questionid'] ?? 0);
        $publish = !empty($data['publish']);

        $qid = trim((string) ($data['qid'] ?? ''));
        if (!questions::is_valid_id($qid)) {
            $add('qid', get_string('errorbadqid', 'mod_missingphrase', $qid));
        } else {
            $existing = questions::get_question_by_qid((int) $instance->id, $qid);
            if ($existing && (int) $existing->id !== $questionid) {
                $add('qid', get_string('errorqidtaken', 'mod_missingphrase', $qid));
            }
        }
        $weight = trim((string) ($data['weight'] ?? ''));
        if ($weight !== '' && (!is_numeric($weight) || (float) $weight <= 0)) {
            $add('weight', get_string('problem_badweight', 'mod_missingphrase'));
        }

        // Files, by content.
        $fileelements = ['promptaudio' => media::AREA_PROMPT, 'fullaudio' => media::AREA_FULL];
        for ($i = 0; $i < $this->tileslots; $i++) {
            $fileelements['tileaudio_' . $i] = media::AREA_TILE;
        }
        for ($j = 0; $j < $this->altslots; $j++) {
            $fileelements['altaudio_' . $j] = media::AREA_ALTFULL;
        }
        $present = [];
        foreach ($fileelements as $element => $area) {
            $check = media::check_draft($area, (int) ($data[$element] ?? 0));
            if ($check === false) {
                $add($element, get_string('invalidmediafile', 'mod_missingphrase'));
            }
            $present[$element] = $check === true;
        }

        $built = self::build_spec((object) $data, $this->tileslots, $this->altslots);
        foreach ($built['errors'] as $element => $message) {
            $add($element, $message);
        }
        $spec = $built['spec'];
        $whenpublishing = ['problem_nosentence', 'problem_nogaps', 'problem_toofewtiles', 'problem_gapunmapped'];
        foreach (questions::validate_spec($spec) as $problem) {
            if ($problem['code'] === 'problem_badqid' || ($weight !== '' && $problem['code'] === 'problem_badweight')) {
                // Reported above.
                continue;
            }
            if (!$publish && in_array($problem['code'], $whenpublishing, true)) {
                continue;
            }
            $add(
                $this->element_for_problem($problem, $built['slots'], $built['altslots'], $spec),
                questions::problem_messages([$problem])[0]
            );
        }
        if ($publish) {
            if (!$present['promptaudio']) {
                $add('promptaudio', get_string('problem_nopromptaudio', 'mod_missingphrase'));
            }
            if (!$present['fullaudio']) {
                $add('fullaudio', get_string('problem_nofullaudio', 'mod_missingphrase'));
            }
            foreach ($built['slots'] as $slot => $tileid) {
                if (!$present['tileaudio_' . $slot]) {
                    $add('tileaudio_' . $slot, get_string('problem_notileaudio', 'mod_missingphrase', $tileid));
                }
            }
        }
        return $errors;
    }

    /**
     * The form element a validate_spec() problem belongs to.
     *
     * @param array $problem [code, a]
     * @param array $slots tile slot index => tile id
     * @param array $altslots alternative slot index => answer id
     * @param stdClass $spec built spec
     * @return string element name
     */
    protected function element_for_problem(array $problem, array $slots, array $altslots, stdClass $spec): string {
        $code = $problem['code'];
        $a = $problem['a'];
        $tileslot = function ($tileid) use ($slots): ?int {
            $slot = array_search((string) $tileid, array_map('strval', $slots), true);
            return $slot === false ? null : (int) $slot;
        };
        $firsttile = $slots ? (int) array_key_first($slots) : 0;
        switch ($code) {
            case 'problem_nosentence':
            case 'problem_nogaps':
            case 'problem_badgapid':
            case 'problem_duplicategap':
            case 'problem_toomanygaps':
                return 'sentence';
            case 'problem_badweight':
                return 'weight';
            case 'problem_badtileid':
            case 'problem_duplicatetile':
                return 'tileid_' . ($tileslot($a) ?? $firsttile);
            case 'problem_nolabel':
                return 'label_' . ($tileslot($a) ?? $firsttile);
            case 'problem_toomanytiles':
            case 'problem_toofewtiles':
                return 'label_' . $firsttile;
            case 'problem_badanswerid':
            case 'problem_duplicateanswerid':
            case 'problem_altiscanonical':
                $slot = array_search((string) $a, array_map('strval', $altslots), true);
                return ($code === 'problem_altiscanonical' ? 'altmap_' : 'altid_') . ($slot === false ? 0 : (int) $slot);
        }
        // Mapping problems: a->answer names the canonical answer or an alternative, a->id a gap or a tile.
        $answerid = is_object($a) ? (string) $a->answer : '';
        $id = is_object($a) ? (string) $a->id : '';
        $altslot = array_search($answerid, array_map('strval', $altslots), true);
        if ($altslot !== false) {
            return 'altmap_' . (int) $altslot;
        }
        if (in_array($id, $this->gaps, true)) {
            return 'answer_' . $id;
        }
        foreach ($spec->answer as $gapid => $tileid) {
            if ((string) $tileid === $id && in_array((string) $gapid, $this->gaps, true)) {
                return 'answer_' . $gapid;
            }
        }
        return $this->gaps ? 'answer_' . $this->gaps[0] : 'sentence';
    }

    /**
     * Build a spec for questions::save() from submitted form data, with draft file sources.
     *
     * A tile slot is used when it has a label, an id, notes or a recording; a used slot without an id gets one made
     * from its label ("tōtara" gives "totara"), else "tN". An alternative slot is used when it has an id or a mapping.
     *
     * @param stdClass $data form data
     * @param int $tileslots tile slots in the form
     * @param int $altslots alternative slots in the form
     * @return array ['spec' => stdClass, 'slots' => tile slot => tile id, 'altslots' => alt slot => answer id,
     *     'errors' => element => message (plain text)]
     */
    public static function build_spec(stdClass $data, int $tileslots, int $altslots): array {
        $errors = [];
        $tiles = [];
        $slots = [];
        $taken = [];
        for ($i = 0; $i < $tileslots; $i++) {
            $tileid = trim((string) ($data->{'tileid_' . $i} ?? ''));
            if ($tileid !== '') {
                $taken[] = $tileid;
            }
        }
        for ($i = 0; $i < $tileslots; $i++) {
            $label = questions::clean_line($data->{'label_' . $i} ?? '');
            $tileid = trim((string) ($data->{'tileid_' . $i} ?? ''));
            $notes = questions::clean_multiline($data->{'tilenotes_' . $i} ?? '');
            $draftid = (int) ($data->{'tileaudio_' . $i} ?? 0);
            $hasfile = media::check_draft(media::AREA_TILE, $draftid) !== null;
            if ($label === '' && $tileid === '' && $notes === '' && !$hasfile) {
                continue;
            }
            if ($tileid === '') {
                $tileid = self::make_tileid($label, $i + 1, $taken);
                $taken[] = $tileid;
            }
            $slots[$i] = $tileid;
            $tiles[] = (object) [
                'tileid' => $tileid,
                'label' => $label,
                'notes' => $notes,
                'audio' => ['draft' => $draftid],
            ];
        }

        $sentence = questions::clean_line($data->sentence ?? '');
        $answer = [];
        foreach (questions::parse_sentence($sentence)['gaps'] as $gapid) {
            $value = $data->{'answer_' . $gapid} ?? null;
            if ($value !== null && (int) $value >= 0) {
                $answer[$gapid] = isset($slots[(int) $value]) ? $slots[(int) $value] : '';
                if (!isset($slots[(int) $value])) {
                    $errors['answer_' . $gapid] = get_string('errortileslotempty', 'mod_missingphrase');
                    unset($answer[$gapid]);
                }
            }
        }

        $alts = [];
        $altids = [];
        for ($j = 0; $j < $altslots; $j++) {
            $answerid = trim((string) ($data->{'altid_' . $j} ?? ''));
            $maptext = trim((string) ($data->{'altmap_' . $j} ?? ''));
            $draftid = (int) ($data->{'altaudio_' . $j} ?? 0);
            if ($answerid === '' && $maptext === '') {
                if (media::check_draft(media::AREA_ALTFULL, $draftid) !== null) {
                    $errors['altmap_' . $j] = get_string('erroraltmapping', 'mod_missingphrase');
                }
                continue;
            }
            if ($answerid === '') {
                $answerid = 'alt' . ($j + 1);
            }
            $mapping = importer::parse_mapping($maptext);
            if ($mapping === null || !$mapping) {
                $errors['altmap_' . $j] = get_string('erroraltmapping', 'mod_missingphrase');
                $mapping = [];
            }
            $altids[$j] = $answerid;
            $alts[] = (object) ['answerid' => $answerid, 'answer' => $mapping, 'fullaudio' => ['draft' => $draftid]];
        }

        $weight = trim((string) ($data->weight ?? ''));
        $spec = (object) [
            'qid' => trim((string) ($data->qid ?? '')),
            'title' => $data->title ?? '',
            'sentence' => $sentence,
            'instructions' => $data->instructions ?? '',
            'lang' => $data->lang ?? '',
            'notes' => $data->notes ?? '',
            'hint' => $data->hint ?? '',
            'feedbackcorrect' => $data->feedbackcorrect ?? '',
            'feedbackincorrect' => $data->feedbackincorrect ?? '',
            'weight' => $weight === '' ? 1.0 : (is_numeric($weight) ? (float) $weight : 0.0),
            'answer' => $answer,
            'tiles' => $tiles,
            'alts' => $alts,
            'promptaudio' => ['draft' => (int) ($data->promptaudio ?? 0)],
            'fullaudio' => ['draft' => (int) ($data->fullaudio ?? 0)],
            'status' => !empty($data->publish) ? questions::STATUS_PUBLISHED : questions::STATUS_DRAFT,
        ];
        return ['spec' => $spec, 'slots' => $slots, 'altslots' => $altids, 'errors' => $errors];
    }

    /**
     * A tile id made from a label: ASCII letters, digits, hyphens and underscores; "tN" when nothing is left.
     *
     * @param string $label tile label
     * @param int $n slot number (1-based)
     * @param string[] $taken ids already used
     * @return string
     */
    public static function make_tileid(string $label, int $n, array $taken): string {
        $base = \core_text::specialtoascii($label);
        $base = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $base), '-');
        $base = \core_text::strtolower(\core_text::substr($base, 0, 26));
        if ($base === '') {
            $base = 't' . $n;
        }
        $candidate = $base;
        $k = 2;
        while (in_array($candidate, $taken, true)) {
            $candidate = $base . '-' . $k++;
        }
        return $candidate;
    }

    /**
     * Form data for a new question or the current revision of an existing one.
     *
     * @param context_module $context module context
     * @param stdClass $instance missingphrase record
     * @param stdClass|null $question question record, null for a new question
     * @return stdClass data for set_data()
     */
    public static function prepare_data(context_module $context, stdClass $instance, ?stdClass $question): stdClass {
        $data = (object) [
            'qid' => questions::next_qid((int) $instance->id),
            'weight' => '1',
            'publish' => 1,
            'promptaudio' => media::prepare_draft(null, media::AREA_PROMPT, 0),
            'fullaudio' => media::prepare_draft(null, media::AREA_FULL, 0),
        ];
        if (!$question || empty($question->currentrevid)) {
            return $data;
        }
        $qrev = questions::get_revision((int) $question->currentrevid);
        $data->qid = (string) $question->qid;
        $fields = ['title', 'sentence', 'instructions', 'lang', 'notes', 'hint', 'feedbackcorrect', 'feedbackincorrect'];
        foreach ($fields as $field) {
            $data->$field = (string) $qrev->$field;
        }
        $data->weight = rtrim(rtrim(sprintf('%.5F', (float) $qrev->weight), '0'), '.');
        $data->publish = (int) $question->status === questions::STATUS_PUBLISHED ? 1 : 0;
        $data->promptaudio = media::prepare_draft($context, media::AREA_PROMPT, (int) $qrev->id);
        $data->fullaudio = media::prepare_draft($context, media::AREA_FULL, (int) $qrev->id);
        $slotbytile = [];
        $i = 0;
        foreach (questions::get_tiles((int) $qrev->id) as $tile) {
            $data->{'tileid_' . $i} = (string) $tile->tileid;
            $data->{'label_' . $i} = (string) $tile->label;
            $data->{'tilenotes_' . $i} = (string) $tile->notes;
            $data->{'tileaudio_' . $i} = media::prepare_draft($context, media::AREA_TILE, (int) $tile->id);
            $slotbytile[(string) $tile->tileid] = $i;
            $i++;
        }
        foreach (questions::get_answer($qrev) as $gapid => $tileid) {
            $data->{'answer_' . $gapid} = $slotbytile[(string) $tileid] ?? -1;
        }
        $gaps = questions::get_gaps($qrev);
        $j = 0;
        foreach (questions::get_alts((int) $qrev->id) as $alt) {
            $data->{'altid_' . $j} = (string) $alt->answerid;
            $data->{'altmap_' . $j} = importer::format_mapping(array_map('strval', questions::decode($alt->answer)), $gaps);
            $data->{'altaudio_' . $j} = media::prepare_draft($context, media::AREA_ALTFULL, (int) $alt->id);
            $j++;
        }
        return $data;
    }

    /**
     * Initial slot counts and stored values the form needs before set_data() (for the answer selects).
     *
     * @param stdClass|null $question question record, null for a new question
     * @return array ['sentence' => string, 'tiles' => list of [tileid, label], 'tileslots' => int, 'altslots' => int]
     */
    public static function initial_custom(?stdClass $question): array {
        if (!$question || empty($question->currentrevid)) {
            return ['sentence' => '', 'tiles' => [], 'tileslots' => 4, 'altslots' => 1];
        }
        $qrev = questions::get_revision((int) $question->currentrevid);
        $tiles = [];
        foreach (questions::get_tiles((int) $qrev->id) as $tile) {
            $tiles[] = ['tileid' => (string) $tile->tileid, 'label' => (string) $tile->label];
        }
        $alts = count(questions::get_alts((int) $qrev->id));
        return [
            'sentence' => (string) $qrev->sentence,
            'tiles' => $tiles,
            'tileslots' => max(4, count($tiles) + 1),
            'altslots' => max(1, $alts),
        ];
    }
}
