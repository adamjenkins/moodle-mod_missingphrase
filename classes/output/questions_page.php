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

use context_module;
use mod_missingphrase\local\questions;
use moodle_url;
use renderer_base;
use stdClass;

/**
 * The question management list (template mod_missingphrase/questions).
 *
 * One row per non-archived question in display order: position, id, title or sentence, gap and tile counts, status
 * (published, draft, problems), a learner-data marker and the actions. Every action that changes something is a POST
 * form with the session key; Delete goes to a confirmation page. Archived questions are only counted.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class questions_page implements \renderable, \templatable {
    /** @var stdClass missingphrase record */
    protected $instance;
    /** @var int course module id */
    protected $cmid;
    /** @var context_module module context */
    protected $context;

    /**
     * Constructor.
     *
     * @param stdClass $instance missingphrase record
     * @param int $cmid course module id
     * @param context_module $context module context
     */
    public function __construct(stdClass $instance, int $cmid, context_module $context) {
        $this->instance = $instance;
        $this->cmid = $cmid;
        $this->context = $context;
    }

    /**
     * Template context. Text is plain; the template escapes it.
     *
     * @param renderer_base $output renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $all = questions::get_questions((int) $this->instance->id, true);
        $active = array_values(array_filter($all, fn($q) => (int) $q->status !== questions::STATUS_ARCHIVED));
        $archived = count($all) - count($active);
        $actionurl = (new moodle_url('/mod/missingphrase/questions.php'))->out(false);
        $rows = [];
        $published = 0;
        $last = count($active) - 1;
        foreach ($active as $position => $question) {
            $qrev = $question->currentrevid ? questions::get_revision((int) $question->currentrevid, IGNORE_MISSING) : null;
            $problems = questions::problem_messages(questions::get_problems($this->context, $question));
            $ispublished = (int) $question->status === questions::STATUS_PUBLISHED;
            $playable = $ispublished && !$problems;
            if ($playable) {
                $published++;
            }
            $name = $qrev ? questions::display_name($qrev) : '';
            $rows[] = [
                'id' => (int) $question->id,
                'number' => $position + 1,
                'qid' => (string) $question->qid,
                'name' => $name,
                'title' => $qrev ? (string) $qrev->title : '',
                'sentence' => $qrev ? (string) $qrev->sentence : '',
                'lang' => $qrev ? (string) $qrev->lang : '',
                'gapcount' => $qrev ? count(questions::get_gaps($qrev)) : 0,
                'tilecount' => $qrev ? count(questions::get_tiles((int) $qrev->id)) : 0,
                'ispublished' => $ispublished,
                'isplayable' => $playable,
                'problems' => array_map(fn($p) => ['text' => $p], $problems),
                'hasproblems' => !empty($problems),
                'haslearnerdata' => questions::has_learner_data((int) $question->id),
                'revnum' => $qrev ? (int) $qrev->revnum : 0,
                'editurl' => (new moodle_url('/mod/missingphrase/editquestion.php', [
                    'id' => $this->cmid,
                    'questionid' => $question->id,
                ]))->out(false),
                'previewurl' => (new moodle_url('/mod/missingphrase/preview.php', [
                    'id' => $this->cmid,
                    'questionid' => $question->id,
                ]))->out(false),
                'deleteurl' => (new moodle_url('/mod/missingphrase/questions.php', [
                    'id' => $this->cmid,
                    'action' => 'delete',
                    'questionid' => $question->id,
                ]))->out(false),
                'canmoveup' => $position > 0,
                'canmovedown' => $position < $last,
                'canpublish' => !$ispublished && !$problems,
            ];
        }
        return [
            'cmid' => $this->cmid,
            'sesskey' => sesskey(),
            'actionurl' => $actionurl,
            'addurl' => (new moodle_url('/mod/missingphrase/editquestion.php', ['id' => $this->cmid]))->out(false),
            'importurl' => (new moodle_url('/mod/missingphrase/import.php', ['id' => $this->cmid]))->out(false),
            'exporturl' => (new moodle_url('/mod/missingphrase/export.php'))->out(false),
            'hasquestions' => !empty($rows),
            'questions' => $rows,
            'summary' => get_string('questionssummary', 'mod_missingphrase', (object) [
                'total' => count($rows),
                'published' => $published,
            ]),
            'hasarchived' => $archived > 0,
            'archivedtext' => get_string('questionsarchived', 'mod_missingphrase', $archived),
        ];
    }
}
