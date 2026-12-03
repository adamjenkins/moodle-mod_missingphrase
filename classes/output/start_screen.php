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
use mod_missingphrase\local\questions;
use mod_missingphrase\local\session;
use moodle_url;
use stdClass;

/**
 * The start screen of view.php: description, the learner's state and the buttons to start, resume, start a new
 * attempt or practise difficult sentences (template mod_missingphrase/start_screen).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class start_screen implements renderable, templatable {
    /** @var stdClass missingphrase record */
    protected stdClass $instance;
    /** @var cm_info course module */
    protected cm_info $cm;

    /**
     * Constructor.
     *
     * @param stdClass $instance missingphrase record
     * @param cm_info $cm course module
     */
    public function __construct(stdClass $instance, cm_info $cm) {
        $this->instance = $instance;
        $this->cm = $cm;
    }

    /**
     * Whether the current user may run sessions here: mod/missingphrase:attempt, and not
     * mod/missingphrase:managequestions. People who manage the questions preview them instead (preview.php), which
     * stores no session, grade or completion for them.
     *
     * @param context_module $context module context
     * @return bool
     */
    public static function can_attempt(context_module $context): bool {
        return isloggedin() && !isguestuser()
            && has_capability('mod/missingphrase:attempt', $context)
            && !has_capability('mod/missingphrase:managequestions', $context);
    }

    /**
     * Data for the template mod_missingphrase/start_screen.
     *
     * @param renderer_base $output renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        global $USER, $DB;
        $instance = $this->instance;
        $cm = $this->cm;
        $context = context_module::instance($cm->id);
        $userid = (int) $USER->id;
        $canmanage = has_capability('mod/missingphrase:managequestions', $context);
        $canattempt = self::can_attempt($context);
        $playable = (bool) questions::get_playable($context, (int) $instance->id);

        $buttons = [];
        $texts = [];
        $notices = [];
        if (!$playable) {
            $notices[] = get_string('noquestions', 'mod_missingphrase');
        }
        if ($canattempt && $playable) {
            $full = session::get_inprogress($instance, $cm, $userid, session::TYPE_FULL);
            $revision = session::get_inprogress($instance, $cm, $userid, session::TYPE_REVISION);
            $canstart = session::can_start_full($instance, $userid);
            $left = session::attempts_left($instance, $userid);
            $previous = session::count_full_attempts((int) $instance->id, $userid, false);
            $latest = session::get_latest_finished_full((int) $instance->id, $userid);

            if ($full) {
                $state = $full->get_state();
                $texts[] = get_string('inprogresstext', 'mod_missingphrase', (object) [
                    'done' => min($state['position'], $state['slotcount']),
                    'total' => $state['slotcount'],
                ]);
                $buttons[] = $this->button('resume', session::TYPE_FULL, false, true);
                if ($canstart) {
                    $buttons[] = $this->button('startnewattempt', session::TYPE_FULL, true, false);
                    $texts[] = get_string('newattemptwarning', 'mod_missingphrase');
                }
            } else if ($canstart) {
                $buttons[] = $this->button($previous ? 'startnewattempt' : 'start', session::TYPE_FULL, false, true);
            } else {
                $notices[] = get_string('nomoreattempts', 'mod_missingphrase');
            }
            if ($left !== null) {
                $texts[] = get_string('attemptsleft', 'mod_missingphrase', $left);
            }

            if ($latest) {
                $fully = $DB->count_records('missingphrase_response', ['attemptid' => $latest->id, 'fullycorrect' => 1]);
                $total = count(questions::decode($latest->layout));
                $texts[] = get_string('latestresult', 'mod_missingphrase', (object) ['correct' => $fully, 'total' => $total]);
            }
            if (!empty($instance->revisionpractice)) {
                if ($revision) {
                    $buttons[] = $this->button('resumepractice', session::TYPE_REVISION, false, false);
                } else if ($latest && session::get_difficult_questionids($latest)) {
                    $buttons[] = $this->button('practisedifficult', session::TYPE_REVISION, false, false);
                }
            }
        } else if ($playable && $canmanage) {
            $notices[] = get_string('previewinstead', 'mod_missingphrase');
        } else if ($playable) {
            $outsider = !isloggedin() || isguestuser() || !is_enrolled($context->get_course_context(), $USER, '', true);
            $notices[] = get_string($outsider ? 'cannotattemptguest' : 'cannotattempt', 'mod_missingphrase');
        }

        $intro = '';
        if (trim((string) $instance->intro) !== '') {
            $intro = format_module_intro('missingphrase', $instance, $cm->id);
        }
        return [
            'introhtml' => $intro,
            'texts' => array_map(fn($t) => ['text' => $t], $texts),
            'notices' => array_map(fn($t) => ['text' => $t], $notices),
            'buttons' => $buttons,
            'hasbuttons' => !empty($buttons),
            'questionsurl' => $canmanage ? (new moodle_url('/mod/missingphrase/questions.php', ['id' => $cm->id]))->out(false) : '',
            'previewurl' => $canmanage && $playable ? (new moodle_url('/mod/missingphrase/preview.php', [
                'id' => $cm->id,
                'questionid' => array_key_first(questions::get_playable($context, (int) $instance->id)),
            ]))->out(false) : '',
        ];
    }

    /**
     * A start-screen button.
     *
     * @param string $key lang key of the label (also the button's data-action)
     * @param int $type session type
     * @param bool $forcenew start a new session
     * @param bool $primary the main button
     * @return array
     */
    protected function button(string $key, int $type, bool $forcenew, bool $primary): array {
        return [
            'action' => $key,
            'label' => get_string($key, 'mod_missingphrase'),
            'sessiontype' => $type,
            'forcenew' => $forcenew ? 1 : 0,
            'primary' => $primary,
        ];
    }
}
