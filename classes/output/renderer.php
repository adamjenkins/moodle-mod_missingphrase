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
use core\output\plugin_renderer_base;
use stdClass;

/**
 * Renderer of mod_missingphrase (learner player and teacher preview).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class renderer extends plugin_renderer_base {
    /** @var string[] Strings used by amd/src/player.js and the templates it renders, sent with the page. */
    const JS_STRINGS = [
        'advancestopped', 'afternote', 'allgapsfilled', 'attemptsleft', 'audioblocked', 'audioerror', 'backtocourse',
        'backtosummary', 'cleargap', 'confirmnewattempt', 'confirmnewattempttitle', 'correctsentence', 'countdown',
        'defaultinstruction', 'draftchanged', 'errorsubmit', 'feedbacknotquite', 'feedbackwelldone', 'fullblocked',
        'gapcleared', 'gapcorrect', 'gapempty', 'gapfilled', 'gapincorrect', 'gapleft', 'feedbackgapn', 'gapresultcorrect',
        'gapresultincorrect', 'gapselected', 'gapsleft', 'hintlabel', 'listento', 'modelanswer', 'next', 'notanswered',
        'placed', 'playsentence', 'practisedifficult', 'previewagain', 'progresspill', 'progresstext', 'questionn',
        'questionnumber', 'replayfull', 'resetanswer', 'resetdone', 'resultcorrect', 'resultpartial', 'review',
        'reviewquestion', 'seesummary', 'skipped', 'skipquestion', 'startnewattempt', 'stopadvance', 'submit',
        'submitting', 'summaryaccuracy', 'summarycompleted', 'summarygrade', 'summaryheading', 'summarynote',
        'summaryomitted', 'summarypractice', 'swapped', 'tapnote', 'tilebank', 'tileingap', 'undo', 'undone',
        'youranswer',
    ];

    /**
     * The learner player with its start screen (view.php), and its JavaScript queued.
     *
     * @param stdClass $instance missingphrase record
     * @param cm_info $cm course module
     * @return string HTML
     */
    public function render_player(stdClass $instance, cm_info $cm): string {
        return $this->render_shell(new player($instance, $cm, 0));
    }

    /**
     * The teacher preview of one question (preview.php), and its JavaScript queued.
     *
     * @param stdClass $instance missingphrase record
     * @param cm_info $cm course module
     * @param int $questionid question id (checked by the caller)
     * @return string HTML
     */
    public function render_preview(stdClass $instance, cm_info $cm, int $questionid): string {
        return $this->render_shell(new player($instance, $cm, $questionid));
    }

    /**
     * Render the shell and queue the JavaScript.
     *
     * @param player $player the player
     * @return string HTML
     */
    protected function render_shell(player $player): string {
        $data = $player->export_for_template($this);
        $html = $this->render_from_template('mod_missingphrase/player', $data);
        $this->page->requires->strings_for_js(self::JS_STRINGS, 'mod_missingphrase');
        $this->page->requires->js_call_amd('mod_missingphrase/player', 'init', [$data['idprefix']]);
        return $html;
    }
}
