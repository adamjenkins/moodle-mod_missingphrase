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
 * Backup structure step for mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Defines the missingphrase.xml structure: the instance, its questions with revisions, tiles and accepted answers, and
 * (with user data) the sessions with their responses, per-gap rows, drafts and play counts.
 *
 * With user data every question (archived ones included) and every revision is kept, since sessions refer to them.
 * Without user data only the questions a teacher still sees are kept, each with its current revision only: a new
 * cohort starts from the current content and no history.
 *
 * Element names never repeat a field name of their parent element (baseelementchildnameconflict).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_missingphrase_activity_structure_step extends backup_activity_structure_step {
    /**
     * Define the structure.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        $missingphrase = new backup_nested_element('missingphrase', ['id'], [
            'name', 'intro', 'introformat', 'shufflequestions', 'shuffletiles', 'promptautoplay', 'tileaudio',
            'fullautoplay', 'autoadvance', 'feedbackpause', 'showhint', 'allowskip', 'scoring', 'maxattempts',
            'grademethod', 'grade', 'revisionpractice', 'showsummary', 'mascot', 'completionsubmitall', 'timecreated',
            'timemodified',
        ]);

        $questions = new backup_nested_element('questions');
        $question = new backup_nested_element('question', ['id'], [
            'qid', 'sortorder', 'currentrevid', 'status', 'timecreated', 'timemodified',
        ]);

        $revisions = new backup_nested_element('revisions');
        $revision = new backup_nested_element('revision', ['id'], [
            'revnum', 'title', 'sentence', 'instructions', 'lang', 'notes', 'hint', 'feedbackcorrect',
            'feedbackincorrect', 'weight', 'gaps', 'answer', 'inuse', 'timecreated', 'createdby',
        ]);

        $tiles = new backup_nested_element('tiles');
        $tile = new backup_nested_element('tile', ['id'], [
            'tileid', 'label', 'notes', 'sortorder',
        ]);

        $alts = new backup_nested_element('alts');
        $alt = new backup_nested_element('alt', ['id'], [
            'answerid', 'answer', 'sortorder',
        ]);

        $attempts = new backup_nested_element('attempts');
        $attempt = new backup_nested_element('attempt', ['id'], [
            'userid', 'sessiontype', 'attemptnum', 'state', 'sourceattemptid', 'layout', 'tileorder', 'skipped',
            'currentslot', 'scoring', 'graded', 'sumearned', 'sumweight', 'submitted', 'omitted', 'timestart',
            'timefinish', 'timemodified',
        ]);

        $responses = new backup_nested_element('responses');
        $response = new backup_nested_element('response', ['id'], [
            'slot', 'questionid', 'qrevid', 'answer', 'correctgaps', 'totalgaps', 'fullycorrect', 'fraction', 'weight',
            'earned', 'matchedanswer', 'firstexposure', 'requestkey', 'timesubmitted',
        ]);

        $respgaps = new backup_nested_element('respgaps');
        $respgap = new backup_nested_element('respgap', ['id'], [
            'qrevid', 'gapid', 'gapindex', 'tileid', 'expectedtileid', 'correct',
        ]);

        $drafts = new backup_nested_element('drafts');
        $draft = new backup_nested_element('draft', ['id'], [
            'slot', 'answer', 'draftrev', 'timemodified',
        ]);

        $playcounts = new backup_nested_element('playcounts');
        $play = new backup_nested_element('play', ['id'], [
            'qrevid', 'audiorole', 'tileid', 'plays', 'timefirst', 'timelast',
        ]);

        // Build the tree. Questions come before sessions, so restore maps every question, revision and tile before it
        // rewrites the sessions' frozen layouts and tile orders.
        $missingphrase->add_child($questions);
        $questions->add_child($question);
        $question->add_child($revisions);
        $revisions->add_child($revision);
        $revision->add_child($tiles);
        $tiles->add_child($tile);
        $revision->add_child($alts);
        $alts->add_child($alt);

        $missingphrase->add_child($attempts);
        $attempts->add_child($attempt);
        $attempt->add_child($responses);
        $responses->add_child($response);
        $response->add_child($respgaps);
        $respgaps->add_child($respgap);
        $attempt->add_child($drafts);
        $drafts->add_child($draft);
        $attempt->add_child($playcounts);
        $playcounts->add_child($play);

        // Sources.
        $missingphrase->set_source_table('missingphrase', ['id' => backup::VAR_ACTIVITYID]);
        if ($userinfo) {
            $question->set_source_table(
                'missingphrase_question',
                ['missingphraseid' => backup::VAR_PARENTID],
                'sortorder ASC, id ASC'
            );
            $revision->set_source_table('missingphrase_qrev', ['questionid' => backup::VAR_PARENTID], 'revnum ASC, id ASC');
        } else {
            // Archived questions (status 2) only exist for learner data.
            $question->set_source_sql(
                'SELECT *
                   FROM {missingphrase_question}
                  WHERE missingphraseid = ? AND status <> 2
               ORDER BY sortorder ASC, id ASC',
                [backup::VAR_PARENTID]
            );
            $revision->set_source_sql(
                'SELECT r.*
                   FROM {missingphrase_qrev} r
                   JOIN {missingphrase_question} q ON q.currentrevid = r.id
                  WHERE q.id = ?',
                [backup::VAR_PARENTID]
            );
        }
        $tile->set_source_table('missingphrase_tile', ['qrevid' => backup::VAR_PARENTID], 'sortorder ASC, id ASC');
        $alt->set_source_table('missingphrase_alt', ['qrevid' => backup::VAR_PARENTID], 'sortorder ASC, id ASC');

        if ($userinfo) {
            $attempt->set_source_table('missingphrase_attempt', ['missingphraseid' => backup::VAR_PARENTID], 'id ASC');
            $response->set_source_table('missingphrase_response', ['attemptid' => backup::VAR_PARENTID], 'slot ASC, id ASC');
            $respgap->set_source_table('missingphrase_respgap', ['responseid' => backup::VAR_PARENTID], 'gapindex ASC, id ASC');
            $draft->set_source_table('missingphrase_draft', ['attemptid' => backup::VAR_PARENTID], 'slot ASC, id ASC');
            $play->set_source_table('missingphrase_play', ['attemptid' => backup::VAR_PARENTID], 'id ASC');
        }

        // Id annotations.
        $revision->annotate_ids('user', 'createdby');
        $attempt->annotate_ids('user', 'userid');

        // File annotations.
        $missingphrase->annotate_files('mod_missingphrase', 'intro', null);
        $missingphrase->annotate_files('mod_missingphrase', 'mascot', null);
        $revision->annotate_files('mod_missingphrase', 'prompt', 'id');
        $revision->annotate_files('mod_missingphrase', 'full', 'id');
        $tile->annotate_files('mod_missingphrase', 'tile', 'id');
        $alt->annotate_files('mod_missingphrase', 'altfull', 'id');

        return $this->prepare_activity_structure($missingphrase);
    }
}
