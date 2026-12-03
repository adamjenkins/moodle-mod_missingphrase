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

namespace mod_missingphrase\local;

use context_module;
use moodle_exception;
use stdClass;

/**
 * A learner session (table missingphrase_attempt): a full attempt or a targeted revision session.
 *
 * The server is the only authority: it freezes the question order and tile order at start, validates every mapping,
 * evaluates it, commits exactly one response per slot (idempotently, under a lock), keeps drafts with a concurrency
 * counter, and updates grades and completion. Callers check capabilities and that the session belongs to $USER.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class session {
    /** @var int A full attempt. */
    const TYPE_FULL = 0;
    /** @var int A targeted (ungraded) revision session. */
    const TYPE_REVISION = 1;
    /** @var string In progress. */
    const STATE_INPROGRESS = 'inprogress';
    /** @var string Finished. */
    const STATE_FINISHED = 'finished';
    /** @var string Abandoned: left in progress too long and closed by the cleanup task; never graded. */
    const STATE_ABANDONED = 'abandoned';
    /** @var string Lock type for submissions. */
    const LOCK_TYPE = 'mod_missingphrase_submit';
    /** @var string[] Recording roles counted by record_play(). */
    const AUDIO_ROLES = ['prompt', 'full', 'tile'];

    /** @var stdClass attempt record */
    protected stdClass $record;
    /** @var stdClass instance record */
    protected stdClass $instance;
    /** @var \cm_info|stdClass course module */
    protected $cm;
    /** @var context_module context */
    protected context_module $context;

    /**
     * Constructor.
     *
     * @param stdClass $record attempt record
     * @param stdClass $instance missingphrase record
     * @param \cm_info|stdClass $cm course module
     * @param context_module $context module context
     */
    public function __construct(stdClass $record, stdClass $instance, $cm, context_module $context) {
        $this->record = $record;
        $this->instance = $instance;
        $this->cm = $cm;
        $this->context = $context;
    }

    /**
     * Load a session by id with its activity.
     *
     * @param int $attemptid attempt id
     * @return self
     */
    public static function get(int $attemptid): self {
        global $DB;
        $record = $DB->get_record('missingphrase_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        $instance = $DB->get_record('missingphrase', ['id' => $record->missingphraseid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('missingphrase', $instance->id, $instance->course, false, MUST_EXIST);
        return new self($record, $instance, $cm, context_module::instance($cm->id));
    }

    /**
     * The user's session in progress of a type, if any.
     *
     * @param stdClass $instance missingphrase record
     * @param \cm_info|stdClass $cm course module
     * @param int $userid user id
     * @param int $type TYPE_*
     * @return self|null
     */
    public static function get_inprogress(stdClass $instance, $cm, int $userid, int $type = self::TYPE_FULL): ?self {
        global $DB;
        $records = $DB->get_records(
            'missingphrase_attempt',
            ['missingphraseid' => $instance->id, 'userid' => $userid, 'sessiontype' => $type, 'state' => self::STATE_INPROGRESS],
            'id DESC',
            '*',
            0,
            1
        );
        if (!$records) {
            return null;
        }
        return new self(reset($records), $instance, $cm, context_module::instance($cm->id));
    }

    /**
     * The user's sessions of an activity.
     *
     * @param int $instanceid missingphrase id
     * @param int $userid user id
     * @param int|null $type TYPE_* or null for all
     * @param bool $finishedonly only finished sessions
     * @return stdClass[] attempt records keyed by id, oldest first
     */
    public static function get_attempts(int $instanceid, int $userid, ?int $type = null, bool $finishedonly = false): array {
        global $DB;
        $conditions = ['missingphraseid' => $instanceid, 'userid' => $userid];
        if ($type !== null) {
            $conditions['sessiontype'] = $type;
        }
        if ($finishedonly) {
            $conditions['state'] = self::STATE_FINISHED;
        }
        return $DB->get_records('missingphrase_attempt', $conditions, 'timestart ASC, id ASC');
    }

    /**
     * Full attempts the user has started (in progress and abandoned ones included). By default only assessed attempts:
     * those started while the activity was graded (attempt.graded = 1). Attempts made while grading was off never count
     * towards the attempt limit and never feed the grade.
     *
     * @param int $instanceid missingphrase id
     * @param int $userid user id
     * @param bool $assessedonly count only assessed attempts
     * @return int
     */
    public static function count_full_attempts(int $instanceid, int $userid, bool $assessedonly = true): int {
        global $DB;
        $conditions = ['missingphraseid' => $instanceid, 'userid' => $userid, 'sessiontype' => self::TYPE_FULL];
        if ($assessedonly) {
            $conditions['graded'] = 1;
        }
        return $DB->count_records('missingphrase_attempt', $conditions);
    }

    /**
     * Full attempts left, or null when unlimited (ungraded, or no limit set).
     *
     * @param stdClass $instance missingphrase record
     * @param int $userid user id
     * @return int|null
     */
    public static function attempts_left(stdClass $instance, int $userid): ?int {
        $limit = instance_settings::effective_attempt_limit($instance);
        if ($limit <= 0) {
            return null;
        }
        return max(0, $limit - self::count_full_attempts((int) $instance->id, $userid));
    }

    /**
     * Whether the user may start a NEW full attempt (resuming one in progress is always allowed).
     *
     * @param stdClass $instance missingphrase record
     * @param int $userid user id
     * @return bool
     */
    public static function can_start_full(stdClass $instance, int $userid): bool {
        $left = self::attempts_left($instance, $userid);
        return $left === null || $left > 0;
    }

    /**
     * The latest finished full attempt of a user.
     *
     * @param int $instanceid missingphrase id
     * @param int $userid user id
     * @return stdClass|null
     */
    public static function get_latest_finished_full(int $instanceid, int $userid): ?stdClass {
        $attempts = self::get_attempts($instanceid, $userid, self::TYPE_FULL, true);
        return $attempts ? end($attempts) : null;
    }

    /**
     * Slots of a finished full attempt that were not fully correct (submitted, or skipped), as questions to revise.
     *
     * @param stdClass $attempt finished full attempt record
     * @return int[] question ids in the attempt's order
     */
    public static function get_difficult_questionids(stdClass $attempt): array {
        global $DB;
        $layout = questions::decode($attempt->layout);
        $responses = $DB->get_records('missingphrase_response', ['attemptid' => $attempt->id], '', 'slot, fullycorrect');
        $ids = [];
        foreach ($layout as $slot => $item) {
            if (empty($responses[$slot]) || empty($responses[$slot]->fullycorrect)) {
                $ids[] = (int) $item['questionid'];
            }
        }
        return $ids;
    }

    /**
     * Start a session, or resume the one in progress of the same type.
     *
     * Full: refuses when the attempt limit is used up (nomoreattempts). With $forcenew an unfinished full attempt is
     * finished first (with omissions) so a limit cannot be dodged. Revision: built from the questions that were not fully
     * correct in the latest finished full attempt, using each question's current playable revision (nodifficult when
     * there are none); always ungraded.
     *
     * @param stdClass $instance missingphrase record
     * @param \cm_info|stdClass $cm course module
     * @param int $userid user id
     * @param int $type TYPE_*
     * @param bool $forcenew start a new session even when one is in progress
     * @return self
     * @throws moodle_exception nomoreattempts, noquestions, nodifficult, revisionoff
     */
    public static function start(stdClass $instance, $cm, int $userid, int $type = self::TYPE_FULL, bool $forcenew = false): self {
        // One start at a time per user and activity: a double click or two tabs cannot make two sessions in progress,
        // exceed the attempt limit or reuse an attempt number.
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        $lock = $factory->get_lock('start_' . (int) $instance->id . '_' . $userid, 10);
        if (!$lock) {
            throw new moodle_exception('errorbusy', 'mod_missingphrase');
        }
        try {
            return self::start_locked($instance, $cm, $userid, $type, $forcenew);
        } finally {
            $lock->release();
        }
    }

    /**
     * start() while holding the start lock.
     *
     * @param stdClass $instance missingphrase record
     * @param \cm_info|stdClass $cm course module
     * @param int $userid user id
     * @param int $type TYPE_*
     * @param bool $forcenew start a new session even when one is in progress
     * @return self
     */
    protected static function start_locked(stdClass $instance, $cm, int $userid, int $type, bool $forcenew): self {
        global $DB;
        $context = context_module::instance($cm->id);
        $current = self::get_inprogress($instance, $cm, $userid, $type);
        if ($current && !$forcenew) {
            return $current;
        }
        $graded = $type === self::TYPE_FULL && instance_settings::is_graded($instance);
        if ($graded && !self::can_start_full($instance, $userid)) {
            throw new moodle_exception('nomoreattempts', 'mod_missingphrase');
        }

        // Build the layout and freeze the revisions BEFORE reading their tiles: a revision marked in use is never
        // replaced again, so the frozen tile order can never point at deleted tile rows. A question saved at the same
        // moment may have replaced a revision just before it was marked; such a slot is rebuilt (rarely more than once).
        $layout = [];
        $sourceid = 0;
        for ($try = 0; $try < 5; $try++) {
            [$questionlist, $sourceid] = self::session_questions($instance, $context, $userid, $type);
            $layout = [];
            foreach ($questionlist as $question) {
                $layout[] = ['questionid' => (int) $question->id, 'qrevid' => (int) $question->currentrevid];
            }
            questions::mark_in_use(array_column($layout, 'qrevid'));
            [$in, $params] = $DB->get_in_or_equal(array_column($layout, 'qrevid'));
            $frozen = $DB->count_records_select('missingphrase_qrev', "id $in AND inuse = 1", $params);
            if ($frozen === count(array_unique(array_column($layout, 'qrevid')))) {
                break;
            }
            $layout = [];
        }
        if (!$layout) {
            throw new moodle_exception('errorbusy', 'mod_missingphrase');
        }
        if (!empty($instance->shufflequestions)) {
            shuffle($layout);
        }
        $tileorder = [];
        foreach ($layout as $slot => $item) {
            $tileids = array_map('intval', array_keys(questions::get_tiles((int) $item['qrevid'])));
            if (!empty($instance->shuffletiles)) {
                shuffle($tileids);
            }
            $tileorder[$slot] = $tileids;
        }

        if ($current) {
            // A new session replaces the one in progress: finish that one first (with omissions).
            (new self($current->record, $instance, $cm, $context))->finish();
        }

        $now = time();
        $record = (object) [
            'missingphraseid' => $instance->id,
            'userid' => $userid,
            'sessiontype' => $type,
            'attemptnum' => (int) $DB->get_field_sql(
                'SELECT MAX(attemptnum) FROM {missingphrase_attempt}
                  WHERE missingphraseid = ? AND userid = ? AND sessiontype = ?',
                [$instance->id, $userid, $type]
            ) + 1,
            'state' => self::STATE_INPROGRESS,
            'sourceattemptid' => $sourceid,
            'layout' => json_encode(array_values($layout)),
            'tileorder' => json_encode(array_values($tileorder)),
            'skipped' => json_encode([]),
            'currentslot' => 0,
            'scoring' => (int) $instance->scoring,
            'graded' => $graded ? 1 : 0,
            'sumearned' => 0,
            'sumweight' => 0,
            'submitted' => 0,
            'omitted' => 0,
            'timestart' => $now,
            'timefinish' => 0,
            'timemodified' => $now,
        ];
        $record->id = $DB->insert_record('missingphrase_attempt', $record);

        \mod_missingphrase\event\session_started::create([
            'objectid' => $record->id,
            'context' => $context,
            'relateduserid' => $userid,
            'other' => ['missingphraseid' => (int) $instance->id, 'sessiontype' => $type],
        ])->trigger();

        return new self($record, $instance, $cm, $context);
    }

    /**
     * The questions of a new session, in authored order.
     *
     * Full: every playable question. Revision: the questions not fully correct in the latest finished full attempt,
     * in their current playable revision.
     *
     * @param stdClass $instance missingphrase record
     * @param context_module $context module context
     * @param int $userid user id
     * @param int $type TYPE_*
     * @return array [question records (with currentrevid), source attempt id (revision) or 0]
     * @throws moodle_exception noquestions, nodifficult, revisionoff
     */
    protected static function session_questions(stdClass $instance, context_module $context, int $userid, int $type): array {
        if ($type === self::TYPE_REVISION) {
            if (empty($instance->revisionpractice)) {
                throw new moodle_exception('revisionoff', 'mod_missingphrase');
            }
            $source = self::get_latest_finished_full((int) $instance->id, $userid);
            $wanted = $source ? self::get_difficult_questionids($source) : [];
            $playable = questions::get_playable($context, (int) $instance->id);
            $list = [];
            foreach ($wanted as $questionid) {
                if (isset($playable[$questionid])) {
                    $list[] = $playable[$questionid];
                }
            }
            if (!$list) {
                throw new moodle_exception('nodifficult', 'mod_missingphrase');
            }
            return [$list, (int) $source->id];
        }
        $list = array_values(questions::get_playable($context, (int) $instance->id));
        if (!$list) {
            throw new moodle_exception('noquestions', 'mod_missingphrase');
        }
        return [$list, 0];
    }

    // Accessors.

    /**
     * The attempt record.
     *
     * @return stdClass
     */
    public function get_record(): stdClass {
        return $this->record;
    }

    /**
     * Attempt id.
     *
     * @return int
     */
    public function get_id(): int {
        return (int) $this->record->id;
    }

    /**
     * Owner.
     *
     * @return int
     */
    public function get_userid(): int {
        return (int) $this->record->userid;
    }

    /**
     * Activity record.
     *
     * @return stdClass
     */
    public function get_instance(): stdClass {
        return $this->instance;
    }

    /**
     * Course module.
     *
     * @return \cm_info|stdClass
     */
    public function get_cm() {
        return $this->cm;
    }

    /**
     * Module context.
     *
     * @return context_module
     */
    public function get_context(): context_module {
        return $this->context;
    }

    /**
     * Session type.
     *
     * @return int TYPE_*
     */
    public function get_type(): int {
        return (int) $this->record->sessiontype;
    }

    /**
     * Whether finished.
     *
     * @return bool
     */
    public function is_finished(): bool {
        // Closed: finished, or abandoned by the cleanup task. Either way nothing more can be answered.
        return $this->record->state !== self::STATE_INPROGRESS;
    }

    /**
     * The slots: 0-based list of [questionid, qrevid].
     *
     * @return array
     */
    public function get_layout(): array {
        return questions::decode($this->record->layout);
    }

    /**
     * Number of slots.
     *
     * @return int
     */
    public function count_slots(): int {
        return count($this->get_layout());
    }

    /**
     * Tile row ids of a slot in display order.
     *
     * @param int $slot 0-based slot
     * @return int[]
     */
    public function get_tileorder(int $slot): array {
        $orders = questions::decode($this->record->tileorder);
        return array_map('intval', $orders[$slot] ?? []);
    }

    /**
     * Skipped slots.
     *
     * @return int[]
     */
    public function get_skipped(): array {
        return array_map('intval', questions::decode($this->record->skipped));
    }

    /**
     * Committed responses keyed by slot.
     *
     * @return stdClass[]
     */
    public function get_responses(): array {
        global $DB;
        $responses = [];
        foreach ($DB->get_records('missingphrase_response', ['attemptid' => $this->record->id]) as $response) {
            $responses[(int) $response->slot] = $response;
        }
        ksort($responses);
        return $responses;
    }

    /**
     * The committed response of a slot.
     *
     * @param int $slot 0-based slot
     * @return stdClass|null
     */
    public function get_response(int $slot): ?stdClass {
        global $DB;
        return $DB->get_record('missingphrase_response', ['attemptid' => $this->record->id, 'slot' => $slot]) ?: null;
    }

    /**
     * Revision of a slot.
     *
     * @param int $slot 0-based slot
     * @return stdClass
     * @throws moodle_exception errorbadslot
     */
    public function get_slot_revision(int $slot): stdClass {
        $layout = $this->get_layout();
        if (!isset($layout[$slot])) {
            throw new moodle_exception('errorbadslot', 'mod_missingphrase');
        }
        return questions::get_revision((int) $layout[$slot]['qrevid']);
    }

    /**
     * The slot to answer now: the first that is neither submitted nor skipped; count_slots() when none is left.
     *
     * @return int
     */
    public function get_position(): int {
        $responses = $this->get_responses();
        $skipped = $this->get_skipped();
        $count = $this->count_slots();
        for ($slot = 0; $slot < $count; $slot++) {
            if (!isset($responses[$slot]) && !in_array($slot, $skipped, true)) {
                return $slot;
            }
        }
        return $count;
    }

    // Drafts.

    /**
     * The saved draft of a slot.
     *
     * @param int $slot 0-based slot
     * @return array|null [answer => gapid => tile row id, draftrev => int]
     */
    public function get_draft(int $slot): ?array {
        global $DB;
        $draft = $DB->get_record('missingphrase_draft', ['attemptid' => $this->record->id, 'slot' => $slot]);
        if (!$draft) {
            return null;
        }
        return ['answer' => array_map('intval', questions::decode($draft->answer)), 'draftrev' => (int) $draft->draftrev];
    }

    /**
     * Save a draft mapping for resume. Never scored. A stale request (its draftrev is older than the stored one) and a
     * request for a submitted slot, a slot other than the current one or a finished session change nothing.
     *
     * @param int $slot 0-based slot
     * @param array $answer gapid => tile row id (gaps may be empty)
     * @param int $draftrev the draftrev the client last saw (0 for none)
     * @return array [saved => bool, draftrev => int, answer => array the stored draft]
     */
    public function save_draft(int $slot, array $answer, int $draftrev): array {
        global $DB;
        $qrev = $this->get_slot_revision($slot);
        $stored = $this->get_draft($slot);
        $current = ['saved' => false, 'draftrev' => $stored['draftrev'] ?? 0, 'answer' => $stored['answer'] ?? []];
        if ($this->is_finished() || $this->get_response($slot) || $slot !== $this->get_position()) {
            return $current;
        }
        if ($stored && $draftrev < $stored['draftrev']) {
            return $current;
        }
        // Validates gap ids, tile ids and duplicates; throws on a bad mapping.
        questions::to_stable_mapping($qrev, $answer, false);
        $clean = [];
        foreach ($answer as $gapid => $tilerowid) {
            if ((int) $tilerowid > 0) {
                $clean[(string) $gapid] = (int) $tilerowid;
            }
        }
        $now = time();
        if ($stored) {
            $DB->execute(
                'UPDATE {missingphrase_draft} SET answer = ?, draftrev = draftrev + 1, timemodified = ?
                  WHERE attemptid = ? AND slot = ? AND draftrev = ?',
                [json_encode((object) $clean), $now, $this->record->id, $slot, $stored['draftrev']]
            );
        } else {
            try {
                $DB->insert_record('missingphrase_draft', (object) [
                    'attemptid' => $this->record->id,
                    'slot' => $slot,
                    'answer' => json_encode((object) $clean),
                    'draftrev' => 1,
                    'timemodified' => $now,
                ]);
            } catch (\dml_write_exception $e) {
                // Another tab inserted it first: report the stored one.
                $stored = $this->get_draft($slot);
                return ['saved' => false, 'draftrev' => $stored['draftrev'] ?? 0, 'answer' => $stored['answer'] ?? []];
            }
        }
        $after = $this->get_draft($slot);
        $saved = $after && $after['answer'] == $clean && $after['draftrev'] === ($stored ? $stored['draftrev'] + 1 : 1);
        $DB->set_field('missingphrase_attempt', 'timemodified', $now, ['id' => $this->record->id]);
        return ['saved' => $saved, 'draftrev' => $after['draftrev'] ?? 0, 'answer' => $after['answer'] ?? []];
    }

    // Submission.

    /**
     * Commit the response of a slot: validate, evaluate, store once, update totals, finish when nothing is left.
     *
     * Idempotent: a repeated request for a slot that already has a response returns that response's result with
     * repeated = true, whatever mapping it carries (the first committed response is the scored one).
     *
     * @param int $slot 0-based slot
     * @param array $answer gapid => tile row id, every gap filled
     * @param string $requestkey client request id, stored for diagnosis only: idempotency comes from the unique
     *     (attemptid, slot) key and the session lock, so any repeat for a submitted slot returns the stored result
     * @return array [slot, repeated, feedback (questions::feedback_data), finished, nextslot (int|null), summary
     *     (array|null)]
     * @throws moodle_exception attemptfinished, notcurrentslot, errorincomplete, errorbadanswer, errorbusy
     */
    public function submit(int $slot, array $answer, string $requestkey = ''): array {
        global $DB;
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        $lock = $factory->get_lock('attempt_' . $this->record->id, 10);
        if (!$lock) {
            throw new moodle_exception('errorbusy', 'mod_missingphrase');
        }
        try {
            $this->reload();
            $existing = $this->get_response($slot);
            if ($existing) {
                return $this->result_for($slot, $existing, true);
            }
            if ($this->is_finished()) {
                throw new moodle_exception('attemptfinished', 'mod_missingphrase');
            }
            if ($slot !== $this->get_position()) {
                throw new moodle_exception('notcurrentslot', 'mod_missingphrase');
            }
            $qrev = $this->get_slot_revision($slot);
            $mapping = questions::to_stable_mapping($qrev, $answer, true);
            $evaluation = questions::evaluate($qrev, $mapping, (int) $this->record->scoring);
            $layout = $this->get_layout();
            $now = time();

            $transaction = $DB->start_delegated_transaction();
            $firstexposure = 0;
            if ($this->get_type() === self::TYPE_FULL) {
                $firstexposure = $DB->record_exists_sql(
                    "SELECT 1
                       FROM {missingphrase_response} r
                       JOIN {missingphrase_attempt} a ON a.id = r.attemptid
                      WHERE a.userid = ? AND a.missingphraseid = ? AND a.sessiontype = ? AND r.qrevid = ?",
                    [$this->record->userid, $this->record->missingphraseid, self::TYPE_FULL, $qrev->id]
                ) ? 0 : 1;
            }
            $response = (object) [
                'attemptid' => $this->record->id,
                'slot' => $slot,
                'questionid' => (int) $layout[$slot]['questionid'],
                'qrevid' => (int) $qrev->id,
                'answer' => json_encode((object) $mapping),
                'correctgaps' => $evaluation['correctgaps'],
                'totalgaps' => $evaluation['totalgaps'],
                'fullycorrect' => $evaluation['fullycorrect'] ? 1 : 0,
                'fraction' => $evaluation['fraction'],
                'weight' => (float) $qrev->weight,
                'earned' => $evaluation['earned'],
                'matchedanswer' => $evaluation['matchedanswer'],
                'firstexposure' => $firstexposure,
                'requestkey' => $requestkey !== '' ? \core_text::substr(clean_param($requestkey, PARAM_ALPHANUMEXT), 0, 64) : null,
                'timesubmitted' => $now,
            ];
            $response->id = $DB->insert_record('missingphrase_response', $response);
            $index = 0;
            foreach ($evaluation['gapresults'] as $gapid => $result) {
                $DB->insert_record('missingphrase_respgap', (object) [
                    'responseid' => $response->id,
                    'qrevid' => $qrev->id,
                    'gapid' => (string) $gapid,
                    'gapindex' => $index++,
                    'tileid' => $result['tileid'],
                    'expectedtileid' => $result['expectedtileid'],
                    'correct' => $result['correct'] ? 1 : 0,
                ]);
            }
            $DB->delete_records('missingphrase_draft', ['attemptid' => $this->record->id, 'slot' => $slot]);
            $this->record->sumearned = (float) $this->record->sumearned + (float) $evaluation['earned'];
            $this->record->submitted = (int) $this->record->submitted + 1;
            $this->record->currentslot = $this->get_position();
            $this->record->timemodified = $now;
            $DB->update_record('missingphrase_attempt', (object) [
                'id' => $this->record->id,
                'sumearned' => $this->record->sumearned,
                'submitted' => $this->record->submitted,
                'currentslot' => $this->record->currentslot,
                'timemodified' => $now,
            ]);
            $transaction->allow_commit();

            \mod_missingphrase\event\response_submitted::create([
                'objectid' => $response->id,
                'context' => $this->context,
                'relateduserid' => $this->record->userid,
                'other' => [
                    'missingphraseid' => (int) $this->instance->id,
                    'attemptid' => (int) $this->record->id,
                    'qrevid' => (int) $qrev->id,
                    'fullycorrect' => (int) $response->fullycorrect,
                ],
            ])->trigger();

            if ($this->get_position() >= $this->count_slots()) {
                $this->finish_safely();
            }
            return $this->result_for($slot, $response, false);
        } finally {
            $lock->release();
        }
    }

    /**
     * Skip the current slot (only when the activity allows skipping). Skipped questions stay unanswered.
     *
     * @param int $slot 0-based slot
     * @return array [finished, nextslot, summary]
     * @throws moodle_exception skipnotallowed, notcurrentslot, attemptfinished
     */
    public function skip(int $slot): array {
        global $DB;
        if (empty($this->instance->allowskip)) {
            throw new moodle_exception('skipnotallowed', 'mod_missingphrase');
        }
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        $lock = $factory->get_lock('attempt_' . $this->record->id, 10);
        if (!$lock) {
            throw new moodle_exception('errorbusy', 'mod_missingphrase');
        }
        try {
            $this->reload();
            if ($this->is_finished()) {
                throw new moodle_exception('attemptfinished', 'mod_missingphrase');
            }
            if ($slot !== $this->get_position()) {
                throw new moodle_exception('notcurrentslot', 'mod_missingphrase');
            }
            $skipped = $this->get_skipped();
            $skipped[] = $slot;
            $this->record->skipped = json_encode(array_values(array_unique($skipped)));
            $this->record->currentslot = $this->get_position();
            $DB->update_record('missingphrase_attempt', (object) [
                'id' => $this->record->id,
                'skipped' => $this->record->skipped,
                'currentslot' => $this->record->currentslot,
                'timemodified' => time(),
            ]);
            if ($this->get_position() >= $this->count_slots()) {
                $this->finish_safely();
            }
            $finished = $this->is_finished();
            return [
                'finished' => $finished,
                'nextslot' => $finished ? null : $this->get_position(),
                'summary' => $finished ? $this->get_summary() : null,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * The result array of a committed response.
     *
     * @param int $slot slot
     * @param stdClass $response response record
     * @param bool $repeated whether this is a repeat of an earlier request
     * @return array
     */
    protected function result_for(int $slot, stdClass $response, bool $repeated): array {
        $finished = $this->is_finished();
        return [
            'slot' => $slot,
            'repeated' => $repeated,
            'feedback' => $this->get_feedback($slot, $response),
            'finished' => $finished,
            'nextslot' => $finished ? null : $this->get_position(),
            'summary' => $finished ? $this->get_summary() : null,
        ];
    }

    /**
     * Feedback for a committed response (re-evaluated from the stored mapping against the stored revision, with the
     * frozen scoring rule, so it is the same every time).
     *
     * @param int $slot slot
     * @param stdClass|null $response response record (looked up when null)
     * @return array|null questions::feedback_data(), null when the slot has no response
     */
    public function get_feedback(int $slot, ?stdClass $response = null): ?array {
        $response = $response ?? $this->get_response($slot);
        if (!$response) {
            return null;
        }
        $qrev = questions::get_revision((int) $response->qrevid);
        $mapping = array_map('strval', questions::decode($response->answer));
        $evaluation = questions::evaluate($qrev, $mapping, (int) $this->record->scoring);
        return questions::feedback_data(
            $this->context,
            $this->instance,
            $qrev,
            $mapping,
            $evaluation,
            $this->get_tileorder($slot)
        );
    }

    /**
     * Finish the session (idempotent): freeze totals, push the grade (assessed full attempts), update completion.
     *
     * Runs under the session's lock (the one submit() and skip() hold), so it never counts while a submission is
     * being stored, and in one transaction with the grade and completion push: if any of it fails, the session stays
     * in progress and the next get_state(), get_summary() or finish() finishes it.
     *
     * @return array get_summary()
     */
    public function finish(): array {
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        $lock = $factory->get_lock('attempt_' . $this->record->id, 10);
        if (!$lock) {
            throw new moodle_exception('errorbusy', 'mod_missingphrase');
        }
        try {
            $this->finish_locked();
        } finally {
            $lock->release();
        }
        return $this->get_summary();
    }

    /**
     * finish_locked() for callers that already answered the learner (submit, skip): a failure is reported to the
     * developer and left for the next get_state() to retry, instead of failing a submission that is already stored.
     *
     * @return void
     */
    protected function finish_safely(): void {
        try {
            $this->finish_locked();
        } catch (\Throwable $e) {
            debugging('mod_missingphrase: finishing session ' . $this->record->id . ' failed and will be retried: '
                . $e->getMessage(), DEBUG_DEVELOPER);
            $this->reload();
        }
    }

    /**
     * Finish while holding the session's lock.
     *
     * @return void
     */
    protected function finish_locked(): void {
        global $DB, $CFG;
        $this->reload();
        if ($this->is_finished()) {
            return;
        }
        $layout = $this->get_layout();
        $sumweight = 0.0;
        $sumearned = 0.0;
        foreach ($layout as $item) {
            $qrev = questions::get_revision((int) $item['qrevid'], IGNORE_MISSING);
            $sumweight += $qrev ? (float) $qrev->weight : 0.0;
        }
        $responses = $DB->get_records('missingphrase_response', ['attemptid' => $this->record->id], '', 'id, earned');
        foreach ($responses as $response) {
            $sumearned += (float) $response->earned;
        }
        $submitted = count($responses);
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->update_record('missingphrase_attempt', (object) [
                'id' => $this->record->id,
                'state' => self::STATE_FINISHED,
                'sumearned' => $sumearned,
                'sumweight' => $sumweight,
                'submitted' => $submitted,
                'omitted' => max(0, count($layout) - $submitted),
                'currentslot' => count($layout),
                'timefinish' => $now,
                'timemodified' => $now,
            ]);
            $DB->delete_records('missingphrase_draft', ['attemptid' => $this->record->id]);
            $this->reload();
            if ($this->get_type() === self::TYPE_FULL) {
                require_once($CFG->dirroot . '/mod/missingphrase/lib.php');
                if (!empty($this->record->graded) && instance_settings::is_graded($this->instance)) {
                    missingphrase_update_grades($this->instance, $this->get_userid());
                }
                self::update_completion($this->instance, $this->cm, $this->get_userid());
            }
            \mod_missingphrase\event\session_finished::create([
                'objectid' => $this->record->id,
                'context' => $this->context,
                'relateduserid' => $this->record->userid,
                'other' => ['missingphraseid' => (int) $this->instance->id, 'sessiontype' => $this->get_type()],
            ])->trigger();
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            // Nothing of the finish is kept: the session stays in progress for the next attempt to finish it.
            $this->record->state = self::STATE_INPROGRESS;
            $transaction->rollback($e);
        }
    }

    /**
     * Close the sessions left in progress since before a time: they become abandoned (answers kept for reports,
     * totals frozen, drafts dropped, never graded, no completion).
     *
     * @param int $before timemodified cut-off
     * @return int sessions abandoned
     */
    public static function abandon_stale(int $before): int {
        global $DB;
        $stale = $DB->get_records_select(
            'missingphrase_attempt',
            'state = ? AND timemodified < ?',
            [self::STATE_INPROGRESS, $before],
            'id ASC',
            'id'
        );
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        $count = 0;
        foreach (array_keys($stale) as $attemptid) {
            $lock = $factory->get_lock('attempt_' . $attemptid, 1);
            if (!$lock) {
                continue;
            }
            try {
                $record = $DB->get_record('missingphrase_attempt', ['id' => $attemptid]);
                if (!$record || $record->state !== self::STATE_INPROGRESS || (int) $record->timemodified >= $before) {
                    continue;
                }
                $layout = questions::decode($record->layout);
                $responses = $DB->get_records('missingphrase_response', ['attemptid' => $attemptid], '', 'id, earned');
                $sumweight = 0.0;
                foreach ($layout as $item) {
                    $qrev = questions::get_revision((int) $item['qrevid'], IGNORE_MISSING);
                    $sumweight += $qrev ? (float) $qrev->weight : 0.0;
                }
                $now = time();
                $transaction = $DB->start_delegated_transaction();
                $DB->update_record('missingphrase_attempt', (object) [
                    'id' => $attemptid,
                    'state' => self::STATE_ABANDONED,
                    'sumearned' => array_sum(array_map(fn($r) => (float) $r->earned, $responses)),
                    'sumweight' => $sumweight,
                    'submitted' => count($responses),
                    'omitted' => max(0, count($layout) - count($responses)),
                    'timefinish' => $now,
                    'timemodified' => $now,
                ]);
                $DB->delete_records('missingphrase_draft', ['attemptid' => $attemptid]);
                $transaction->allow_commit();
                $count++;
            } finally {
                $lock->release();
            }
        }
        return $count;
    }

    /**
     * Ask core completion to re-check the custom rule for a user.
     *
     * @param stdClass $instance missingphrase record
     * @param \cm_info|stdClass $cm course module
     * @param int $userid user id
     * @return void
     */
    public static function update_completion(stdClass $instance, $cm, int $userid): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $course = get_course((int) $instance->course);
        $completion = new \completion_info($course);
        if ($completion->is_enabled($cm) && !empty($instance->completionsubmitall)) {
            $completion->update_state($cm, COMPLETION_COMPLETE, $userid);
        }
    }

    /**
     * Grade fraction of this session (sum of earned points / sum of available weights).
     *
     * @return float 0..1
     */
    public function get_fraction(): float {
        $weight = (float) $this->record->sumweight;
        if ($weight <= 0) {
            // Unfinished: compute over the layout.
            foreach ($this->get_layout() as $item) {
                $qrev = questions::get_revision((int) $item['qrevid'], IGNORE_MISSING);
                $weight += $qrev ? (float) $qrev->weight : 0.0;
            }
        }
        return $weight > 0 ? (float) $this->record->sumearned / $weight : 0.0;
    }

    /**
     * Learner-facing state: where the session is and the status of each slot.
     *
     * @return array [attemptid, sessiontype, attemptnum, finished, slotcount, position, slots: [slot, number, status
     *     (submitted|skipped|current|pending), fullycorrect (bool, submitted only)]]
     */
    public function get_state(): array {
        if (!$this->is_finished() && $this->get_position() >= $this->count_slots()) {
            // Every slot is answered but finishing failed earlier: finish now.
            $this->finish();
        }
        $responses = $this->get_responses();
        $skipped = $this->get_skipped();
        $position = $this->get_position();
        $slots = [];
        foreach (array_keys($this->get_layout()) as $slot) {
            if (isset($responses[$slot])) {
                $status = 'submitted';
            } else if (in_array($slot, $skipped, true)) {
                $status = 'skipped';
            } else if ($slot === $position && !$this->is_finished()) {
                $status = 'current';
            } else {
                $status = 'pending';
            }
            $slots[] = [
                'slot' => $slot,
                'number' => $slot + 1,
                'status' => $status,
                'fullycorrect' => isset($responses[$slot]) && !empty($responses[$slot]->fullycorrect),
            ];
        }
        return [
            'attemptid' => $this->get_id(),
            'sessiontype' => $this->get_type(),
            'attemptnum' => (int) $this->record->attemptnum,
            'finished' => $this->is_finished(),
            'slotcount' => count($slots),
            'position' => $position,
            'slots' => $slots,
        ];
    }

    /**
     * Data to show a slot: the question (never its answer) plus, for a submitted slot, its feedback (read-only review),
     * plus the saved draft for an open slot.
     *
     * @param int $slot 0-based slot
     * @return array [slot, number, question (questions::learner_data), submitted, feedback (array|null), draft
     *     (gapid => tile row id), draftrev]
     */
    public function get_slot_data(int $slot): array {
        $qrev = $this->get_slot_revision($slot);
        $response = $this->get_response($slot);
        $draft = $response ? null : $this->get_draft($slot);
        $order = $this->get_tileorder($slot);
        return [
            'slot' => $slot,
            'number' => $slot + 1,
            'question' => questions::learner_data($this->context, $this->instance, $qrev, $order, $this->get_id(), $slot),
            'submitted' => (bool) $response,
            'feedback' => $response ? $this->get_feedback($slot, $response) : null,
            'draft' => questions::rows_to_tokens((int) $qrev->id, $order, $draft['answer'] ?? []),
            'draftrev' => $draft['draftrev'] ?? 0,
        ];
    }

    /**
     * Browser tile tokens of a slot to tile row ids (see questions::tokens_to_rows()).
     *
     * @param int $slot slot
     * @param array $answer gapid => token
     * @return array gapid => tile row id
     */
    public function tokens_to_rows(int $slot, array $answer): array {
        return questions::tokens_to_rows((int) $this->get_slot_revision($slot)->id, $this->get_tileorder($slot), $answer);
    }

    /**
     * Tile row ids of a slot to browser tile tokens (see questions::rows_to_tokens()).
     *
     * @param int $slot slot
     * @param array $answer gapid => tile row id
     * @return array gapid => token
     */
    public function rows_to_tokens(int $slot, array $answer): array {
        return questions::rows_to_tokens((int) $this->get_slot_revision($slot)->id, $this->get_tileorder($slot), $answer);
    }

    /**
     * End-of-session summary for the learner.
     *
     * @return array [attemptid, sessiontype, attemptnum, finished, total, submitted, omitted, fullycorrect, correctgaps,
     *     totalgaps, percent (sentence accuracy, 0-100), graded, grade (float|null, this attempt), maxgrade, questions:
     *     [slot, number, sentence (model, plain), submitted, skipped, fullycorrect, correctgaps, totalgaps],
     *     canrevise, canretry, attemptsleft (int|null), hasomissions]
     */
    public function get_summary(): array {
        $responses = $this->get_responses();
        $skipped = $this->get_skipped();
        $items = [];
        $fully = 0;
        $correctgaps = 0;
        $totalgaps = 0;
        foreach ($this->get_layout() as $slot => $item) {
            $qrev = questions::get_revision((int) $item['qrevid'], IGNORE_MISSING);
            $response = $responses[$slot] ?? null;
            if ($response) {
                $fully += (int) $response->fullycorrect;
                $correctgaps += (int) $response->correctgaps;
                $totalgaps += (int) $response->totalgaps;
            }
            $items[] = [
                'slot' => $slot,
                'number' => $slot + 1,
                'sentence' => $qrev && $response ? questions::model_sentence($qrev) : '',
                'submitted' => (bool) $response,
                'skipped' => in_array($slot, $skipped, true),
                'fullycorrect' => $response ? (bool) $response->fullycorrect : false,
                'correctgaps' => $response ? (int) $response->correctgaps : 0,
                'totalgaps' => $response ? (int) $response->totalgaps : 0,
            ];
        }
        $total = count($items);
        $submitted = count($responses);
        $graded = $this->get_type() === self::TYPE_FULL && !empty($this->record->graded)
            && instance_settings::is_graded($this->instance);
        $finished = $this->record->state === self::STATE_FINISHED;
        $userid = $this->get_userid();
        $hasdifficult = $finished && $this->get_type() === self::TYPE_FULL
            && $fully < $total && !empty($this->instance->revisionpractice);
        return [
            'attemptid' => $this->get_id(),
            'sessiontype' => $this->get_type(),
            'attemptnum' => (int) $this->record->attemptnum,
            'finished' => $finished,
            'total' => $total,
            'submitted' => $submitted,
            'omitted' => max(0, $total - $submitted),
            'fullycorrect' => $fully,
            'correctgaps' => $correctgaps,
            'totalgaps' => $totalgaps,
            'percent' => $submitted > 0 ? round(100 * $fully / $submitted, 1) : 0.0,
            'graded' => $graded,
            'grade' => $graded && $finished ? round($this->get_fraction() * (float) $this->instance->grade, 2) : null,
            'maxgrade' => (float) $this->instance->grade,
            'questions' => $items,
            'canrevise' => $hasdifficult,
            'canretry' => self::can_start_full($this->instance, $userid),
            'attemptsleft' => self::attempts_left($this->instance, $userid),
            'hasomissions' => $finished && $submitted < $total,
        ];
    }

    /**
     * Count a successful playback start (telemetry; never scores, never throws on a bad role).
     *
     * @param int $slot 0-based slot
     * @param string $role prompt, full or tile
     * @param int $tilerowid tile row id for role tile
     * @return bool whether it was counted
     */
    public function record_play(int $slot, string $role, int $tilerowid = 0): bool {
        global $DB;
        if (!in_array($role, self::AUDIO_ROLES, true)) {
            return false;
        }
        $layout = $this->get_layout();
        if (!isset($layout[$slot])) {
            return false;
        }
        $qrevid = (int) $layout[$slot]['qrevid'];
        $tileid = null;
        if ($role === 'tile') {
            $tile = $DB->get_record('missingphrase_tile', ['id' => $tilerowid, 'qrevid' => $qrevid]);
            if (!$tile) {
                return false;
            }
            $tileid = $tile->tileid;
        } else if ($role === 'full' && !$this->get_response($slot)) {
            // The complete recording is only delivered after submission.
            return false;
        }
        $conditions = ['attemptid' => $this->record->id, 'qrevid' => $qrevid, 'audiorole' => $role];
        $select = 'attemptid = :attemptid AND qrevid = :qrevid AND audiorole = :audiorole AND '
            . ($tileid === null ? 'tileid IS NULL' : 'tileid = :tileid');
        if ($tileid !== null) {
            $conditions['tileid'] = $tileid;
        }
        // One counter row per recording: a short lock keeps two simultaneous first plays from inserting two rows.
        // Telemetry is best effort, so a busy lock drops the count instead of waiting.
        $lock = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)->get_lock('play_' . $this->record->id, 2);
        if (!$lock) {
            return false;
        }
        try {
            $now = time();
            $existing = $DB->get_record_select('missingphrase_play', $select, $conditions);
            if ($existing) {
                $DB->execute(
                    'UPDATE {missingphrase_play} SET plays = plays + 1, timelast = ? WHERE id = ?',
                    [$now, $existing->id]
                );
            } else {
                $DB->insert_record('missingphrase_play', (object) array_merge($conditions, [
                    'tileid' => $tileid,
                    'plays' => 1,
                    'timefirst' => $now,
                    'timelast' => $now,
                ]));
            }
        } finally {
            $lock->release();
        }
        return true;
    }

    /**
     * Re-read the record.
     *
     * @return void
     */
    protected function reload(): void {
        global $DB;
        $this->record = $DB->get_record('missingphrase_attempt', ['id' => $this->record->id], '*', MUST_EXIST);
    }

    // Grades and completion.

    /**
     * Grades from finished assessed full attempts (started while the activity was graded), aggregated by the
     * activity's method. Revision sessions, ungraded and abandoned attempts never count.
     *
     * @param stdClass $instance missingphrase record
     * @param int $userid one user, or 0 for all
     * @return array userid => (object) [userid, rawgrade, dategraded]
     */
    public static function get_user_grades(stdClass $instance, int $userid = 0): array {
        global $DB;
        $conditions = [
            'missingphraseid' => $instance->id,
            'sessiontype' => self::TYPE_FULL,
            'state' => self::STATE_FINISHED,
            'graded' => 1,
        ];
        if ($userid) {
            $conditions['userid'] = $userid;
        }
        $byuser = [];
        foreach ($DB->get_records('missingphrase_attempt', $conditions, 'timefinish ASC, id ASC') as $attempt) {
            $fraction = (float) $attempt->sumweight > 0 ? (float) $attempt->sumearned / (float) $attempt->sumweight : 0.0;
            $byuser[$attempt->userid]['fractions'][] = $fraction;
            $byuser[$attempt->userid]['dategraded'] = (int) $attempt->timefinish;
        }
        $grades = [];
        foreach ($byuser as $uid => $data) {
            $fraction = evaluator::aggregate($data['fractions'], (int) $instance->grademethod);
            $grades[$uid] = (object) [
                'userid' => (int) $uid,
                'rawgrade' => $fraction === null ? null : $fraction * (float) $instance->grade,
                'dategraded' => $data['dategraded'],
            ];
        }
        return $grades;
    }

    /**
     * Whether the user has finished a full session in which every question was submitted (custom completion rule).
     *
     * @param int $instanceid missingphrase id
     * @param int $userid user id
     * @return bool
     */
    public static function has_submitted_all(int $instanceid, int $userid): bool {
        global $DB;
        return $DB->record_exists_select(
            'missingphrase_attempt',
            'missingphraseid = ? AND userid = ? AND sessiontype = ? AND state = ? AND omitted = 0 AND submitted > 0',
            [$instanceid, $userid, self::TYPE_FULL, self::STATE_FINISHED]
        );
    }

    // Deletion.

    /**
     * Delete sessions with their responses, gap rows, drafts and play counts. Large lists are deleted in chunks, so a
     * heavily used activity stays below the database's limit on bound parameters.
     *
     * @param int[] $attemptids attempt ids
     * @return void
     */
    public static function delete_attempts(array $attemptids): void {
        global $DB;
        foreach (array_chunk(array_values($attemptids), 1000) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            self::delete_attempt_chunk($in, $params);
        }
    }

    /**
     * Delete one chunk of sessions and the rows that hang off them.
     *
     * @param string $in the IN or = fragment from get_in_or_equal()
     * @param array $params its parameters
     * @return void
     */
    private static function delete_attempt_chunk(string $in, array $params): void {
        global $DB;
        $DB->delete_records_select(
            'missingphrase_respgap',
            "responseid IN (SELECT id FROM {missingphrase_response} WHERE attemptid $in)",
            $params
        );
        $DB->delete_records_select('missingphrase_response', "attemptid $in", $params);
        $DB->delete_records_select('missingphrase_draft', "attemptid $in", $params);
        $DB->delete_records_select('missingphrase_play', "attemptid $in", $params);
        $DB->delete_records_select('missingphrase_attempt', "id $in", $params);
    }

    /**
     * Delete all sessions of an activity, or of one user in it.
     *
     * @param int $instanceid missingphrase id
     * @param int $userid user id, 0 for all
     * @return void
     */
    public static function delete_all(int $instanceid, int $userid = 0): void {
        global $DB;
        $conditions = ['missingphraseid' => $instanceid];
        if ($userid) {
            $conditions['userid'] = $userid;
        }
        self::delete_attempts(array_keys($DB->get_records('missingphrase_attempt', $conditions, '', 'id')));
    }
}
