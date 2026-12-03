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
 * Restore structure step for mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_missingphrase\local\evaluator;
use mod_missingphrase\local\questions;
use mod_missingphrase\local\session;

/**
 * Restores missingphrase.xml: the instance, questions, revisions, tiles, accepted answers and (with user data) the
 * sessions with responses, per-gap rows, drafts and play counts.
 *
 * A backup file is input: every text field is cleaned as the question editor cleans it, ids are checked against the
 * safe id pattern, and the JSON columns are decoded and re-encoded holding only ints and safe strings. Every stored
 * row id (question, revision, tile) inside the sessions' JSON is remapped to the new ids; a slot whose question was not
 * restored is dropped and the slots after it are renumbered, consistently in the layout, tile order, skipped list,
 * responses and drafts.
 *
 * Without user data only the questions a teacher still sees are restored, each with its current revision as revision
 * 1 and not in use: a new cohort starts with no learner history.
 *
 * Parents are tracked in properties instead of get_new_parentid(), which returns the previous parent's id when an
 * element is skipped (restore_structure_step keeps the last id set per element name).
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_missingphrase_activity_structure_step extends restore_activity_structure_step {
    /** @var int new instance id */
    protected $instanceid = 0;
    /** @var int new id of the question being restored, 0 when it was skipped */
    protected $questionid = 0;
    /** @var int new id of the revision being restored, 0 when it was skipped */
    protected $qrevid = 0;
    /** @var int new id of the session being restored, 0 when it was skipped */
    protected $attemptid = 0;
    /** @var int new id of the response being restored, 0 when it was skipped */
    protected $responseid = 0;
    /** @var int[] new question id => old current revision id */
    protected $currentrevs = [];
    /** @var array new attempt id => [old slot => new slot] */
    protected $slotmaps = [];

    /**
     * The paths to process.
     *
     * @return restore_path_element[]
     */
    protected function define_structure() {
        $paths = [];
        $userinfo = $this->get_setting_value('userinfo');
        $base = '/activity/missingphrase';

        $paths[] = new restore_path_element('missingphrase', $base);
        $paths[] = new restore_path_element('missingphrase_question', "$base/questions/question");
        $paths[] = new restore_path_element('missingphrase_qrev', "$base/questions/question/revisions/revision");
        $paths[] = new restore_path_element('missingphrase_tile', "$base/questions/question/revisions/revision/tiles/tile");
        $paths[] = new restore_path_element('missingphrase_alt', "$base/questions/question/revisions/revision/alts/alt");
        if ($userinfo) {
            $paths[] = new restore_path_element('missingphrase_attempt', "$base/attempts/attempt");
            $paths[] = new restore_path_element('missingphrase_response', "$base/attempts/attempt/responses/response");
            $paths[] = new restore_path_element(
                'missingphrase_respgap',
                "$base/attempts/attempt/responses/response/respgaps/respgap"
            );
            $paths[] = new restore_path_element('missingphrase_draft', "$base/attempts/attempt/drafts/draft");
            $paths[] = new restore_path_element('missingphrase_play', "$base/attempts/attempt/playcounts/play");
        }

        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restore the instance.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase($data) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/missingphrase/lib.php');
        $data = (object) $data;
        // A backup file is input: clamp the settings as the activity form does. The backed-up row is passed as the
        // current record too, so the values it holds are kept where they are valid.
        missingphrase_normalise_instance_data($data, clone $data);
        $data->course = $this->get_courseid();
        $data->name = clean_param((string) ($data->name ?? ''), PARAM_TEXT);
        $data->timecreated = (int) ($data->timecreated ?? time());
        $data->timemodified = time();
        $newid = $DB->insert_record('missingphrase', $data);
        $this->instanceid = (int) $newid;
        $this->apply_activity_instance($newid);
    }

    /**
     * Restore one question. Its current revision is set in after_execute(), once the revisions have new ids.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_question($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $this->questionid = 0;
        $this->qrevid = 0;
        $status = (int) ($data->status ?? questions::STATUS_DRAFT);
        if (!in_array($status, [questions::STATUS_DRAFT, questions::STATUS_PUBLISHED, questions::STATUS_ARCHIVED], true)) {
            $status = questions::STATUS_DRAFT;
        }
        if ($status === questions::STATUS_ARCHIVED && !$this->get_setting_value('userinfo')) {
            // Archived questions only exist for learner data.
            return;
        }
        $qid = trim((string) ($data->qid ?? ''));
        if (!questions::is_valid_id($qid)) {
            $qid = 'q' . $oldid;
        }
        $record = (object) [
            'missingphraseid' => $this->instanceid,
            'qid' => questions::unique_qid($this->instanceid, $qid),
            'sortorder' => max(0, (int) ($data->sortorder ?? 0)),
            'currentrevid' => 0,
            'status' => $status,
            'timecreated' => (int) ($data->timecreated ?? time()),
            'timemodified' => (int) ($data->timemodified ?? time()),
        ];
        $newid = (int) $DB->insert_record('missingphrase_question', $record);
        $this->questionid = $newid;
        $this->currentrevs[$newid] = (int) ($data->currentrevid ?? 0);
        $this->set_mapping('missingphrase_question', $oldid, $newid);
    }

    /**
     * Restore one revision of the current question.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_qrev($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $this->qrevid = 0;
        if (!$this->questionid) {
            return;
        }
        $userinfo = (bool) $this->get_setting_value('userinfo');
        if (!$userinfo && $oldid !== ($this->currentrevs[$this->questionid] ?? 0)) {
            // Without user data a new cohort gets the current content only.
            return;
        }
        $sentence = questions::clean_line($data->sentence ?? '');
        $weight = isset($data->weight) && is_numeric($data->weight) ? (float) $data->weight : 1.0;
        $revnum = $userinfo ? max(1, (int) ($data->revnum ?? 1)) : 1;
        if ($DB->record_exists('missingphrase_qrev', ['questionid' => $this->questionid, 'revnum' => $revnum])) {
            $revnum = 1 + (int) $DB->get_field_sql(
                'SELECT MAX(revnum) FROM {missingphrase_qrev} WHERE questionid = ?',
                [$this->questionid]
            );
        }
        $record = (object) [
            'questionid' => $this->questionid,
            'revnum' => $revnum,
            'title' => core_text::substr(questions::clean_line($data->title ?? ''), 0, 255),
            'sentence' => $sentence,
            'instructions' => questions::clean_multiline($data->instructions ?? ''),
            'lang' => questions::clean_lang($data->lang ?? ''),
            'notes' => questions::clean_multiline($data->notes ?? ''),
            'hint' => questions::clean_multiline($data->hint ?? ''),
            'feedbackcorrect' => questions::clean_multiline($data->feedbackcorrect ?? ''),
            'feedbackincorrect' => questions::clean_multiline($data->feedbackincorrect ?? ''),
            'weight' => $weight > 0 ? $weight : 1.0,
            // The gap list is derived from the cleaned sentence, as questions::save() does.
            'gaps' => json_encode(questions::parse_sentence($sentence)['gaps']),
            'answer' => json_encode((object) $this->clean_mapping($data->answer ?? '')),
            'inuse' => $userinfo && !empty($data->inuse) ? 1 : 0,
            'timecreated' => (int) ($data->timecreated ?? time()),
            'createdby' => (int) $this->get_mappingid('user', (int) ($data->createdby ?? 0), 0),
        ];
        $newid = (int) $DB->insert_record('missingphrase_qrev', $record);
        $this->qrevid = $newid;
        $this->set_mapping('missingphrase_qrev', $oldid, $newid, true);
    }

    /**
     * Restore one tile of the current revision.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_tile($data) {
        global $DB;
        $data = (object) $data;
        if (!$this->qrevid) {
            return;
        }
        $tileid = trim((string) ($data->tileid ?? ''));
        $taken = $DB->record_exists('missingphrase_tile', ['qrevid' => $this->qrevid, 'tileid' => $tileid]);
        if (!questions::is_valid_id($tileid) || $taken) {
            return;
        }
        $newid = $DB->insert_record('missingphrase_tile', (object) [
            'qrevid' => $this->qrevid,
            'tileid' => $tileid,
            'label' => core_text::substr(questions::clean_line($data->label ?? ''), 0, 255),
            'notes' => questions::clean_multiline($data->notes ?? ''),
            'sortorder' => max(0, (int) ($data->sortorder ?? 0)),
        ]);
        $this->set_mapping('missingphrase_tile', (int) $data->id, $newid, true);
    }

    /**
     * Restore one alternative accepted answer of the current revision.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_alt($data) {
        global $DB;
        $data = (object) $data;
        if (!$this->qrevid) {
            return;
        }
        $answerid = trim((string) ($data->answerid ?? ''));
        $taken = $DB->record_exists('missingphrase_alt', ['qrevid' => $this->qrevid, 'answerid' => $answerid]);
        if (!questions::is_valid_id($answerid) || $answerid === evaluator::CANONICAL || $taken) {
            return;
        }
        $newid = $DB->insert_record('missingphrase_alt', (object) [
            'qrevid' => $this->qrevid,
            'answerid' => $answerid,
            'answer' => json_encode((object) $this->clean_mapping($data->answer ?? '')),
            'sortorder' => max(0, (int) ($data->sortorder ?? 0)),
        ]);
        $this->set_mapping('missingphrase_alt', (int) $data->id, $newid, true);
    }

    /**
     * Restore one session, remapping its frozen layout, tile order and skipped slots.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_attempt($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $this->attemptid = 0;
        $this->responseid = 0;
        $userid = (int) $this->get_mappingid('user', (int) ($data->userid ?? 0));
        if (!$userid) {
            return;
        }
        $slotmap = [];
        $layout = $this->map_layout((string) ($data->layout ?? ''), $slotmap);
        $states = [session::STATE_INPROGRESS, session::STATE_FINISHED, session::STATE_ABANDONED];
        $state = in_array($data->state ?? '', $states, true) ? $data->state : session::STATE_FINISHED;
        $type = (int) ($data->sessiontype ?? 0) === session::TYPE_REVISION ? session::TYPE_REVISION : session::TYPE_FULL;
        $attemptnum = max(1, (int) ($data->attemptnum ?? 1));
        $taken = ['missingphraseid' => $this->instanceid, 'userid' => $userid, 'sessiontype' => $type];
        if ($DB->record_exists('missingphrase_attempt', $taken + ['attemptnum' => $attemptnum])) {
            // Attempt numbers are unique per user and type: a clash (an old backup) takes the next free number.
            $attemptnum = (int) $DB->get_field('missingphrase_attempt', 'MAX(attemptnum)', $taken) + 1;
        }
        $oldcurrent = (int) ($data->currentslot ?? 0);
        $record = (object) [
            'missingphraseid' => $this->instanceid,
            'userid' => $userid,
            'sessiontype' => $type,
            'attemptnum' => $attemptnum,
            'state' => $state,
            'sourceattemptid' => (int) $this->get_mappingid('missingphrase_attempt', (int) ($data->sourceattemptid ?? 0), 0),
            'layout' => json_encode($layout),
            'tileorder' => json_encode($this->map_tileorder((string) ($data->tileorder ?? ''), $slotmap)),
            'skipped' => json_encode($this->map_slots((string) ($data->skipped ?? ''), $slotmap)),
            'currentslot' => $state !== session::STATE_INPROGRESS ? count($layout) : ($slotmap[$oldcurrent] ?? 0),
            'scoring' => empty($data->scoring) ? 0 : 1,
            'graded' => empty($data->graded) ? 0 : 1,
            'sumearned' => max(0.0, (float) ($data->sumearned ?? 0)),
            'sumweight' => max(0.0, (float) ($data->sumweight ?? 0)),
            'submitted' => max(0, (int) ($data->submitted ?? 0)),
            'omitted' => max(0, (int) ($data->omitted ?? 0)),
            'timestart' => $this->apply_date_offset((int) ($data->timestart ?? 0)),
            'timefinish' => $this->apply_date_offset((int) ($data->timefinish ?? 0)),
            'timemodified' => $this->apply_date_offset((int) ($data->timemodified ?? 0)),
        ];
        $newid = (int) $DB->insert_record('missingphrase_attempt', $record);
        $this->attemptid = $newid;
        $this->slotmaps[$newid] = $slotmap;
        $this->set_mapping('missingphrase_attempt', $oldid, $newid);
    }

    /**
     * Restore one committed response of the current session.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_response($data) {
        global $DB;
        $data = (object) $data;
        $this->responseid = 0;
        if (!$this->attemptid) {
            return;
        }
        $slot = $this->slotmaps[$this->attemptid][(int) ($data->slot ?? -1)] ?? null;
        $questionid = (int) $this->get_mappingid('missingphrase_question', (int) ($data->questionid ?? 0));
        $qrevid = (int) $this->get_mappingid('missingphrase_qrev', (int) ($data->qrevid ?? 0));
        if ($slot === null || !$questionid || !$qrevid) {
            return;
        }
        if ($DB->record_exists('missingphrase_response', ['attemptid' => $this->attemptid, 'slot' => $slot])) {
            return;
        }
        $matched = trim((string) ($data->matchedanswer ?? ''));
        $requestkey = clean_param((string) ($data->requestkey ?? ''), PARAM_ALPHANUMEXT);
        $newid = (int) $DB->insert_record('missingphrase_response', (object) [
            'attemptid' => $this->attemptid,
            'slot' => $slot,
            'questionid' => $questionid,
            'qrevid' => $qrevid,
            'answer' => json_encode((object) $this->clean_mapping($data->answer ?? '')),
            'correctgaps' => max(0, (int) ($data->correctgaps ?? 0)),
            'totalgaps' => max(0, (int) ($data->totalgaps ?? 0)),
            'fullycorrect' => empty($data->fullycorrect) ? 0 : 1,
            'fraction' => max(0.0, min(1.0, (float) ($data->fraction ?? 0))),
            'weight' => max(0.0, (float) ($data->weight ?? 1)),
            'earned' => max(0.0, (float) ($data->earned ?? 0)),
            'matchedanswer' => questions::is_valid_id($matched) ? $matched : evaluator::CANONICAL,
            'firstexposure' => empty($data->firstexposure) ? 0 : 1,
            'requestkey' => $requestkey !== '' ? core_text::substr($requestkey, 0, 64) : null,
            'timesubmitted' => $this->apply_date_offset((int) ($data->timesubmitted ?? 0)),
        ]);
        $this->responseid = $newid;
        $this->set_mapping('missingphrase_response', (int) $data->id, $newid);
    }

    /**
     * Restore one per-gap row of the current response.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_respgap($data) {
        global $DB;
        $data = (object) $data;
        if (!$this->responseid) {
            return;
        }
        $qrevid = (int) $this->get_mappingid('missingphrase_qrev', (int) ($data->qrevid ?? 0));
        $gapid = trim((string) ($data->gapid ?? ''));
        if (!$qrevid || !questions::is_valid_id($gapid)) {
            return;
        }
        $DB->insert_record('missingphrase_respgap', (object) [
            'responseid' => $this->responseid,
            'qrevid' => $qrevid,
            'gapid' => $gapid,
            'gapindex' => max(0, (int) ($data->gapindex ?? 0)),
            'tileid' => $this->clean_optional_id($data->tileid ?? null),
            'expectedtileid' => $this->clean_optional_id($data->expectedtileid ?? null),
            'correct' => empty($data->correct) ? 0 : 1,
        ]);
    }

    /**
     * Restore one draft of the current session; its tile row ids are remapped.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_draft($data) {
        global $DB;
        $data = (object) $data;
        if (!$this->attemptid) {
            return;
        }
        $slot = $this->slotmaps[$this->attemptid][(int) ($data->slot ?? -1)] ?? null;
        if ($slot === null || $DB->record_exists('missingphrase_draft', ['attemptid' => $this->attemptid, 'slot' => $slot])) {
            return;
        }
        $answer = [];
        foreach (questions::decode((string) ($data->answer ?? '')) as $gapid => $tilerowid) {
            $gapid = (string) $gapid;
            if (!questions::is_valid_id($gapid) || !is_scalar($tilerowid)) {
                continue;
            }
            $newtile = (int) $this->get_mappingid('missingphrase_tile', (int) $tilerowid);
            if ($newtile) {
                $answer[$gapid] = $newtile;
            }
        }
        $DB->insert_record('missingphrase_draft', (object) [
            'attemptid' => $this->attemptid,
            'slot' => $slot,
            'answer' => json_encode((object) $answer),
            'draftrev' => max(0, (int) ($data->draftrev ?? 0)),
            'timemodified' => $this->apply_date_offset((int) ($data->timemodified ?? 0)),
        ]);
    }

    /**
     * Restore one play count of the current session.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_missingphrase_play($data) {
        global $DB;
        $data = (object) $data;
        if (!$this->attemptid) {
            return;
        }
        $qrevid = (int) $this->get_mappingid('missingphrase_qrev', (int) ($data->qrevid ?? 0));
        $role = (string) ($data->audiorole ?? '');
        $tileid = $this->clean_optional_id($data->tileid ?? null);
        if (!$qrevid || !in_array($role, session::AUDIO_ROLES, true) || ($role === 'tile' && $tileid === null)) {
            return;
        }
        $DB->insert_record('missingphrase_play', (object) [
            'attemptid' => $this->attemptid,
            'qrevid' => $qrevid,
            'audiorole' => $role,
            'tileid' => $role === 'tile' ? $tileid : null,
            'plays' => max(0, (int) ($data->plays ?? 0)),
            'timefirst' => $this->apply_date_offset((int) ($data->timefirst ?? 0)),
            'timelast' => $this->apply_date_offset((int) ($data->timelast ?? 0)),
        ]);
    }

    /**
     * A stored gapid => tileid mapping, decoded and kept only where both ids are safe.
     *
     * @param mixed $json JSON text
     * @return array gapid => tileid (strings)
     */
    protected function clean_mapping($json): array {
        $mapping = [];
        foreach (questions::decode(is_string($json) ? $json : '') as $gapid => $tileid) {
            $gapid = (string) $gapid;
            $tileid = is_scalar($tileid) ? trim((string) $tileid) : '';
            if (questions::is_valid_id($gapid) && questions::is_valid_id($tileid)) {
                $mapping[$gapid] = $tileid;
            }
        }
        return $mapping;
    }

    /**
     * A safe id or null.
     *
     * @param mixed $value value
     * @return string|null
     */
    protected function clean_optional_id($value): ?string {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);
        return questions::is_valid_id($value) ? $value : null;
    }

    /**
     * Map the JSON layout (list of {questionid, qrevid}) to new ids, dropping slots that cannot be mapped.
     *
     * @param string $json old layout
     * @param array $slotmap filled with old slot => new slot
     * @return array new layout
     */
    protected function map_layout(string $json, array &$slotmap): array {
        $layout = [];
        foreach (questions::decode($json) as $oldslot => $item) {
            if (!is_array($item) || !is_int($oldslot)) {
                continue;
            }
            $questionid = (int) $this->get_mappingid('missingphrase_question', (int) ($item['questionid'] ?? 0));
            $qrevid = (int) $this->get_mappingid('missingphrase_qrev', (int) ($item['qrevid'] ?? 0));
            if (!$questionid || !$qrevid) {
                continue;
            }
            $slotmap[$oldslot] = count($layout);
            $layout[] = ['questionid' => $questionid, 'qrevid' => $qrevid];
        }
        return $layout;
    }

    /**
     * Map the JSON tile order (slot => list of tile row ids) to the new slots and tile ids.
     *
     * @param string $json old tile order
     * @param array $slotmap old slot => new slot
     * @return array new tile order, one list per new slot
     */
    protected function map_tileorder(string $json, array $slotmap): array {
        $old = questions::decode($json);
        $new = [];
        foreach ($slotmap as $oldslot => $newslot) {
            $ids = [];
            foreach (is_array($old[$oldslot] ?? null) ? $old[$oldslot] : [] as $tilerowid) {
                $newtile = is_scalar($tilerowid) ? (int) $this->get_mappingid('missingphrase_tile', (int) $tilerowid) : 0;
                if ($newtile) {
                    $ids[] = $newtile;
                }
            }
            $new[$newslot] = $ids;
        }
        ksort($new);
        return array_values($new);
    }

    /**
     * Map a JSON list of slots to the new slots.
     *
     * @param string $json old list
     * @param array $slotmap old slot => new slot
     * @return int[] new slots
     */
    protected function map_slots(string $json, array $slotmap): array {
        $new = [];
        foreach (questions::decode($json) as $oldslot) {
            if (is_scalar($oldslot) && isset($slotmap[(int) $oldslot])) {
                $new[] = $slotmap[(int) $oldslot];
            }
        }
        return array_values(array_unique($new));
    }

    /**
     * Restore the files, point each question at its restored current revision, and recount the totals of closed
     * sessions from what was actually restored (slots of questions not in the backup are dropped).
     *
     * @return void
     */
    protected function after_execute() {
        global $DB;
        $this->add_related_files('mod_missingphrase', 'intro', null);
        $this->add_related_files('mod_missingphrase', 'mascot', null);
        $this->add_related_files('mod_missingphrase', 'prompt', 'missingphrase_qrev');
        $this->add_related_files('mod_missingphrase', 'full', 'missingphrase_qrev');
        $this->add_related_files('mod_missingphrase', 'tile', 'missingphrase_tile');
        $this->add_related_files('mod_missingphrase', 'altfull', 'missingphrase_alt');

        foreach ($this->currentrevs as $questionid => $oldrevid) {
            $newrevid = (int) $this->get_mappingid('missingphrase_qrev', $oldrevid, 0);
            if (!$newrevid) {
                // The current revision was not in the backup: use the latest one restored.
                $latest = $DB->get_records('missingphrase_qrev', ['questionid' => $questionid], 'revnum DESC', 'id', 0, 1);
                $newrevid = $latest ? (int) reset($latest)->id : 0;
            }
            $update = (object) ['id' => $questionid, 'currentrevid' => $newrevid];
            if (!$newrevid) {
                $update->status = questions::STATUS_DRAFT;
            }
            $DB->update_record('missingphrase_question', $update);
        }

        foreach (array_keys($this->slotmaps) as $attemptid) {
            $attempt = $DB->get_record('missingphrase_attempt', ['id' => $attemptid]);
            if (!$attempt || $attempt->state === session::STATE_INPROGRESS) {
                continue;
            }
            $layout = questions::decode($attempt->layout);
            $sumweight = 0.0;
            foreach ($layout as $item) {
                $sumweight += (float) $DB->get_field('missingphrase_qrev', 'weight', ['id' => (int) $item['qrevid']]);
            }
            $earned = $DB->get_fieldset_select('missingphrase_response', 'earned', 'attemptid = ?', [$attemptid]);
            $DB->update_record('missingphrase_attempt', (object) [
                'id' => $attemptid,
                'sumearned' => array_sum(array_map('floatval', $earned)),
                'sumweight' => $sumweight,
                'submitted' => count($earned),
                'omitted' => max(0, count($layout) - count($earned)),
                'currentslot' => count($layout),
            ]);
        }
    }
}
