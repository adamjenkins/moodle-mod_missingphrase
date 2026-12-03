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

namespace mod_missingphrase\output;

use cm_info;
use context_module;
use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use mod_missingphrase\local\instance_settings;
use moodle_url;
use stdClass;

/**
 * The player shell (template mod_missingphrase/player): header, progress, the screen region (holding the start
 * screen, or the preview while it loads), navigation row and live region. The JavaScript (mod_missingphrase/player)
 * reads its settings from the root element's data attributes.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class player implements renderable, templatable {
    /** @var stdClass missingphrase record */
    protected stdClass $instance;
    /** @var cm_info course module */
    protected cm_info $cm;
    /** @var int question previewed, 0 for the learner player */
    protected int $previewquestionid;

    /**
     * Constructor.
     *
     * @param stdClass $instance missingphrase record
     * @param cm_info $cm course module
     * @param int $previewquestionid question to preview (preview.php), 0 for the learner player (view.php)
     */
    public function __construct(stdClass $instance, cm_info $cm, int $previewquestionid = 0) {
        $this->instance = $instance;
        $this->cm = $cm;
        $this->previewquestionid = $previewquestionid;
    }

    /**
     * Data for the template mod_missingphrase/player.
     *
     * @param renderer_base $output renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/missingphrase/lib.php');
        $instance = $this->instance;
        $cm = $this->cm;
        $context = context_module::instance($cm->id);
        $preview = $this->previewquestionid > 0;
        $mascot = missingphrase_get_mascot_url($instance, $context);
        $graded = instance_settings::is_graded($instance);

        $gradepolicy = '';
        if ($graded) {
            $methods = [
                instance_settings::GRADE_HIGHEST => 'gradehighest',
                instance_settings::GRADE_FIRST => 'gradefirst',
                instance_settings::GRADE_LATEST => 'gradelatest',
                instance_settings::GRADE_MEAN => 'grademean',
            ];
            $method = $methods[(int) $instance->grademethod] ?? 'gradehighest';
            $scoring = (int) $instance->scoring === instance_settings::SCORING_PARTIAL ? 'scoringpartial' : 'scoringwhole';
            $gradepolicy = get_string('gradepolicy', 'mod_missingphrase', (object) [
                'method' => get_string($method, 'mod_missingphrase'),
                'scoring' => get_string($scoring, 'mod_missingphrase'),
            ]);
        }

        $data = [
            'cmid' => (int) $cm->id,
            'idprefix' => 'mod-missingphrase-' . (int) $cm->id,
            // Unescaped here: the template's {{name}} escapes it.
            'name' => format_string($instance->name, true, ['context' => $context, 'escape' => false]),
            'preview' => $preview,
            'mode' => $preview ? 'preview' : 'session',
            'questionid' => $this->previewquestionid,
            'promptautoplay' => empty($instance->promptautoplay) ? 0 : 1,
            'tileaudio' => empty($instance->tileaudio) ? 0 : 1,
            'fullautoplay' => empty($instance->fullautoplay) ? 0 : 1,
            'autoadvance' => empty($instance->autoadvance) ? 0 : 1,
            'feedbackpause' => instance_settings::clamp_pause((int) $instance->feedbackpause),
            'allowskip' => (!$preview && !empty($instance->allowskip)) ? 1 : 0,
            'showsummary' => empty($instance->showsummary) ? 0 : 1,
            'graded' => $graded ? 1 : 0,
            'gradepolicy' => $gradepolicy,
            'mascoturl' => $mascot ? $mascot->out(false) : '',
            'courseurl' => (new moodle_url('/course/view.php', ['id' => $cm->course], 'module-' . $cm->id))->out(false),
            'questionsurl' => (new moodle_url('/mod/missingphrase/questions.php', ['id' => $cm->id]))->out(false),
        ];
        if (!$preview) {
            $data['startscreen'] = (new start_screen($instance, $cm))->export_for_template($output);
        }
        return $data;
    }
}
