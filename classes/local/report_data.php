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
use stdClass;

/**
 * Report figures (brief section 6): plain data, no output, so it can be tested without rendering.
 *
 * Who is counted: eligible learners are enrolled users with mod/missingphrase:attempt in the module context, limited
 * to the selected group (and, in separate groups mode without accessallgroups, to the viewer's group), and to the
 * completion filter. Only their sessions are read. Drafts are never read: a draft is not an answer.
 *
 * Metric definitions (brief section 6e):
 * - A submitted response is one server-accepted final mapping for a question in a session (missingphrase_response).
 * - First-exposure sentence accuracy: fully correct / all responses with firstexposure = 1 (full sessions only; one
 *   per learner, question and revision).
 * - Sentence accuracy: fully correct / committed responses in the selected scope (session type, attempt scope, dates,
 *   question).
 * - Gap accuracy: correctly placed gaps / evaluated gaps of the same responses.
 * - Question participation: distinct eligible learners who submitted the question / eligible learners.
 * - Completion rate: eligible learners whose activity completion is complete (or complete-pass) / eligible learners.
 * - Improvement: for learners with two or more finished full attempts whose first and latest finished full attempts
 *   cover the same revision set with the same scoring, the change in recognition (fully correct / submitted).
 * - Audio plays: successful playback starts as recorded by the player, not listening time.
 * Unsubmitted (omitted or not reached) questions are never counted as incorrect.
 *
 * Callers check mod/missingphrase:viewreports.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_data {
    /** @var string Response phase: first full-session exposure. */
    const PHASE_FIRST = 'first';
    /** @var string Response phase: a later full attempt. */
    const PHASE_LATER = 'later';
    /** @var string Response phase: targeted revision. */
    const PHASE_REVISION = 'revision';

    /** @var int Most common incorrect reconstructions listed per question. */
    const TOP_INCORRECT = 10;

    /** @var stdClass activity record */
    protected $instance;
    /** @var \cm_info|stdClass course module */
    protected $cm;
    /** @var context_module module context */
    protected $context;
    /** @var report_filter filters */
    protected $filter;
    /** @var int group the report is limited to, 0 = everyone the viewer may see */
    protected $groupid = 0;
    /** @var bool false when the viewer may see nobody (separate groups, no group of their own) */
    protected $canseeany = true;

    /** @var array|null eligible learners after filters, userid => user */
    protected $learners = null;
    /** @var array|null completion data, userid => object */
    protected $completion = null;
    /** @var array|null attempts of the learners, id => record, oldest first */
    protected $attempts = null;
    /** @var array|null responses of those attempts, id => record with userid, sessiontype, phase */
    protected $responses = null;
    /** @var array responses by attempt id and slot */
    protected $byattempt = [];
    /** @var int[] each learner's latest full attempt id, userid => attempt id */
    protected $latestfull = [];
    /** @var array|null gap rows by response id */
    protected $respgaps = null;
    /** @var array|null revisions of the activity, id => record with qid, status, sortorder, currentrevid */
    protected $revisions = null;
    /** @var array|null tile labels by revision id, then stable tile id */
    protected $labels = null;

    /**
     * Constructor.
     *
     * @param stdClass $instance missingphrase record
     * @param \cm_info|stdClass $cm course module
     * @param context_module $context module context
     * @param report_filter $filter filters
     * @param int|false $activitygroup groups_get_activity_group() result: false = no group mode, 0 = all, else a group
     */
    public function __construct(stdClass $instance, $cm, context_module $context, report_filter $filter, $activitygroup) {
        $this->instance = $instance;
        $this->cm = $cm;
        $this->context = $context;
        $this->filter = $filter;
        // Question filters only for this activity's questions and revisions.
        $revisions = $this->get_revisions();
        if ($filter->qrevid) {
            if (!isset($revisions[$filter->qrevid])) {
                $filter->qrevid = 0;
            } else if (!$filter->questionid) {
                $filter->questionid = (int) $revisions[$filter->qrevid]->questionid;
            }
        }
        $questionids = array_map('intval', array_column($revisions, 'questionid'));
        if ($filter->questionid && !in_array($filter->questionid, $questionids, true)) {
            $filter->questionid = 0;
            $filter->qrevid = 0;
        }
        if ($filter->qrevid && (int) $revisions[$filter->qrevid]->questionid !== $filter->questionid) {
            $filter->qrevid = 0;
        }
        if ($activitygroup === false) {
            // No group mode: the filter may still pick one of the course's groups.
            if ($filter->groupid && isset(self::get_course_groups($instance, $cm)[$filter->groupid])) {
                $this->groupid = $filter->groupid;
            }
        } else {
            $this->groupid = (int) $activitygroup;
            if (
                !$this->groupid && groups_get_activity_groupmode($cm) == SEPARATEGROUPS
                && !has_capability('moodle/site:accessallgroups', $context)
            ) {
                $this->canseeany = false;
            }
        }
    }

    /**
     * The activity record.
     *
     * @return stdClass
     */
    public function get_instance(): stdClass {
        return $this->instance;
    }

    /**
     * The filters.
     *
     * @return report_filter
     */
    public function get_filter(): report_filter {
        return $this->filter;
    }

    /**
     * The group the report is limited to (0 = no limit).
     *
     * @return int
     */
    public function get_groupid(): int {
        return $this->groupid;
    }

    /**
     * Whether the viewer may see any learner.
     *
     * @return bool
     */
    public function can_see_any(): bool {
        return $this->canseeany;
    }

    /**
     * Groups of the course (of the activity's grouping, when it has one).
     *
     * @param stdClass $instance missingphrase record
     * @param \cm_info|stdClass $cm course module
     * @return string[] id => plain-text name
     */
    public static function get_course_groups(stdClass $instance, $cm): array {
        $groups = [];
        $options = ['context' => \context_course::instance((int) $instance->course), 'escape' => false];
        foreach (groups_get_all_groups((int) $instance->course, 0, (int) ($cm->groupingid ?? 0)) as $group) {
            $groups[(int) $group->id] = format_string($group->name, true, $options);
        }
        return $groups;
    }

    // Learners and completion.

    /**
     * Whether activity completion is tracked for this activity.
     *
     * @return bool
     */
    public function completion_enabled(): bool {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $completion = new \completion_info(get_course((int) $this->instance->course));
        return (bool) $completion->is_enabled($this->cm);
    }

    /**
     * Stored activity completion of every user of this activity.
     *
     * @return array userid => (object) [state, complete (bool), overridden (bool), timemodified]
     */
    public function get_completion(): array {
        global $DB, $CFG;
        if ($this->completion !== null) {
            return $this->completion;
        }
        require_once($CFG->libdir . '/completionlib.php');
        $this->completion = [];
        $rows = $DB->get_records(
            'course_modules_completion',
            ['coursemoduleid' => $this->cm->id],
            '',
            'id, userid, completionstate, overrideby, timemodified'
        );
        foreach ($rows as $row) {
            $state = (int) $row->completionstate;
            $this->completion[(int) $row->userid] = (object) [
                'state' => $state,
                'complete' => in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true),
                'overridden' => !empty($row->overrideby),
                'timemodified' => (int) $row->timemodified,
            ];
        }
        return $this->completion;
    }

    /**
     * Eligible learners in scope (group and completion filter), ordered by name.
     *
     * @return stdClass[] userid => user (id, username, email, idnumber and the name fields)
     */
    public function get_learners(): array {
        if ($this->learners !== null) {
            return $this->learners;
        }
        $this->learners = [];
        if (!$this->canseeany) {
            return $this->learners;
        }
        $fields = 'u.id, u.username, u.email, u.idnumber, u.' . implode(', u.', \core_user\fields::get_name_fields());
        $users = get_enrolled_users(
            $this->context,
            'mod/missingphrase:attempt',
            $this->groupid,
            $fields,
            'u.lastname ASC, u.firstname ASC, u.id ASC'
        );
        $filtercompletion = $this->filter->completion !== report_filter::COMPLETION_ANY && $this->completion_enabled();
        $completion = $filtercompletion ? $this->get_completion() : [];
        foreach ($users as $user) {
            if ($filtercompletion) {
                $complete = !empty($completion[(int) $user->id]->complete);
                if ($complete !== ($this->filter->completion === report_filter::COMPLETION_COMPLETE)) {
                    continue;
                }
            }
            $this->learners[(int) $user->id] = $user;
        }
        return $this->learners;
    }

    /**
     * Group names of the learners in scope.
     *
     * @return array userid => string[] plain-text group names
     */
    public function get_user_groups(): array {
        global $DB;
        $groups = self::get_course_groups($this->instance, $this->cm);
        $learners = $this->get_learners();
        if (!$groups || !$learners) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($groups), SQL_PARAMS_NAMED);
        $rs = $DB->get_recordset_select('groups_members', "groupid $in", $params, 'id ASC', 'id, groupid, userid');
        $result = [];
        foreach ($rs as $member) {
            if (isset($learners[(int) $member->userid])) {
                $result[(int) $member->userid][] = $groups[(int) $member->groupid];
            }
        }
        $rs->close();
        foreach ($result as $userid => $names) {
            \core_collator::asort($names);
            $result[$userid] = array_values($names);
        }
        return $result;
    }

    /**
     * Gradebook grades of the learners in scope (grade overrides and locks included), when the activity is graded.
     *
     * @return array userid => float|null
     */
    public function get_grades(): array {
        global $CFG;
        $learners = $this->get_learners();
        if (!instance_settings::is_graded($this->instance) || !$learners) {
            return [];
        }
        require_once($CFG->libdir . '/gradelib.php');
        $info = grade_get_grades(
            (int) $this->instance->course,
            'mod',
            'missingphrase',
            (int) $this->instance->id,
            array_keys($learners)
        );
        $grades = [];
        if (!empty($info->items)) {
            $item = reset($info->items);
            foreach ($item->grades ?? [] as $userid => $grade) {
                $grades[(int) $userid] = ($grade->grade === null || $grade->grade === '') ? null : (float) $grade->grade;
            }
        }
        return $grades;
    }

    // Loading.

    /**
     * Load the learners' attempts and responses (once).
     *
     * @return void
     */
    protected function load(): void {
        global $DB;
        if ($this->attempts !== null) {
            return;
        }
        $this->attempts = [];
        $this->responses = [];
        $learners = $this->get_learners();
        if (!$learners) {
            return;
        }
        $records = $DB->get_records('missingphrase_attempt', ['missingphraseid' => $this->instance->id], 'timestart ASC, id ASC');
        $latestnum = [];
        foreach ($records as $id => $attempt) {
            $userid = (int) $attempt->userid;
            if (!isset($learners[$userid])) {
                continue;
            }
            $this->attempts[(int) $id] = $attempt;
            if ((int) $attempt->sessiontype === session::TYPE_FULL && (int) $attempt->attemptnum >= ($latestnum[$userid] ?? 0)) {
                $latestnum[$userid] = (int) $attempt->attemptnum;
                $this->latestfull[$userid] = (int) $id;
            }
        }
        if (!$this->attempts) {
            return;
        }
        $sql = "SELECT r.*
                  FROM {missingphrase_response} r
                  JOIN {missingphrase_attempt} a ON a.id = r.attemptid
                 WHERE a.missingphraseid = :instanceid
              ORDER BY r.timesubmitted ASC, r.id ASC";
        $rs = $DB->get_recordset_sql($sql, ['instanceid' => $this->instance->id]);
        foreach ($rs as $response) {
            $attempt = $this->attempts[(int) $response->attemptid] ?? null;
            if (!$attempt) {
                continue;
            }
            $response->userid = (int) $attempt->userid;
            $response->sessiontype = (int) $attempt->sessiontype;
            $response->phase = self::phase_of($response->sessiontype, (int) $response->firstexposure);
            $this->responses[(int) $response->id] = $response;
            $this->byattempt[(int) $response->attemptid][(int) $response->slot] = $response;
        }
        $rs->close();
    }

    /**
     * The phase of a response.
     *
     * @param int $sessiontype session::TYPE_*
     * @param int $firstexposure 1 for a first full-session exposure
     * @return string PHASE_*
     */
    public static function phase_of(int $sessiontype, int $firstexposure): string {
        if ($sessiontype === session::TYPE_REVISION) {
            return self::PHASE_REVISION;
        }
        return $firstexposure ? self::PHASE_FIRST : self::PHASE_LATER;
    }

    /**
     * Revisions of every question of the activity (archived ones too), in display order.
     *
     * @return stdClass[] id => revision with qid, status, sortorder, currentrevid
     */
    public function get_revisions(): array {
        global $DB;
        if ($this->revisions === null) {
            $sql = "SELECT r.*, q.qid, q.status, q.sortorder, q.currentrevid
                      FROM {missingphrase_qrev} r
                      JOIN {missingphrase_question} q ON q.id = r.questionid
                     WHERE q.missingphraseid = :instanceid
                  ORDER BY q.sortorder ASC, q.id ASC, r.revnum ASC";
            $this->revisions = $DB->get_records_sql($sql, ['instanceid' => $this->instance->id]);
        }
        return $this->revisions;
    }

    /**
     * Tile labels of a revision.
     *
     * @param int $qrevid revision id
     * @return array stable tileid => label (authored order)
     */
    public function get_labels(int $qrevid): array {
        global $DB;
        if ($this->labels === null) {
            $this->labels = [];
            $sql = "SELECT t.id, t.qrevid, t.tileid, t.label
                      FROM {missingphrase_tile} t
                      JOIN {missingphrase_qrev} r ON r.id = t.qrevid
                      JOIN {missingphrase_question} q ON q.id = r.questionid
                     WHERE q.missingphraseid = :instanceid
                  ORDER BY t.qrevid ASC, t.sortorder ASC, t.id ASC";
            $rs = $DB->get_recordset_sql($sql, ['instanceid' => $this->instance->id]);
            foreach ($rs as $tile) {
                $this->labels[(int) $tile->qrevid][(string) $tile->tileid] = (string) $tile->label;
            }
            $rs->close();
        }
        return $this->labels[$qrevid] ?? [];
    }

    /**
     * Gap rows of the loaded responses.
     *
     * @return array response id => list of gap rows in gap order
     */
    protected function get_respgaps(): array {
        global $DB;
        if ($this->respgaps !== null) {
            return $this->respgaps;
        }
        $this->load();
        $this->respgaps = [];
        if (!$this->responses) {
            return $this->respgaps;
        }
        $sql = "SELECT g.*
                  FROM {missingphrase_respgap} g
                  JOIN {missingphrase_response} r ON r.id = g.responseid
                  JOIN {missingphrase_attempt} a ON a.id = r.attemptid
                 WHERE a.missingphraseid = :instanceid
              ORDER BY g.responseid ASC, g.gapindex ASC";
        $rs = $DB->get_recordset_sql($sql, ['instanceid' => $this->instance->id]);
        foreach ($rs as $gap) {
            if (isset($this->responses[(int) $gap->responseid])) {
                $this->respgaps[(int) $gap->responseid][] = $gap;
            }
        }
        $rs->close();
        return $this->respgaps;
    }

    /**
     * Attempts of the learners in scope that started inside the date range.
     *
     * @param int[]|null $types session::TYPE_* to include, null = all
     * @return stdClass[] id => attempt, oldest first
     */
    public function get_attempts(?array $types = null): array {
        $this->load();
        $result = [];
        foreach ($this->attempts as $id => $attempt) {
            if ($types !== null && !in_array((int) $attempt->sessiontype, $types, true)) {
                continue;
            }
            if (!$this->filter->in_range((int) $attempt->timestart)) {
                continue;
            }
            $result[$id] = $attempt;
        }
        return $result;
    }

    /**
     * Responses in scope.
     *
     * @param bool $applyscope apply the attempt scope to full-attempt responses
     * @param int[]|null $types session::TYPE_* (default: the filter's)
     * @param string|null $scope report_filter::SCOPE_* (default: the filter's)
     * @return stdClass[] id => response with userid, sessiontype and phase
     */
    public function get_responses(bool $applyscope = true, ?array $types = null, ?string $scope = null): array {
        $this->load();
        $types = $types ?? $this->filter->get_types();
        $scope = $scope ?? $this->filter->scope;
        $result = [];
        foreach ($this->responses as $id => $response) {
            if (!in_array($response->sessiontype, $types, true)) {
                continue;
            }
            if (!$this->filter->in_range((int) $response->timesubmitted)) {
                continue;
            }
            if ($this->filter->questionid && (int) $response->questionid !== $this->filter->questionid) {
                continue;
            }
            if ($this->filter->qrevid && (int) $response->qrevid !== $this->filter->qrevid) {
                continue;
            }
            if ($applyscope && $response->sessiontype === session::TYPE_FULL) {
                if ($scope === report_filter::SCOPE_FIRST && empty($response->firstexposure)) {
                    continue;
                }
                if (
                    $scope === report_filter::SCOPE_LATEST
                    && ($this->latestfull[$response->userid] ?? 0) !== (int) $response->attemptid
                ) {
                    continue;
                }
            }
            $result[$id] = $response;
        }
        return $result;
    }

    /**
     * Totals over responses.
     *
     * @param stdClass[] $responses responses
     * @return array count, correct, incorrect, gaps, correctgaps, earned, weight, learners (distinct)
     */
    public static function summarise(array $responses): array {
        $sum = ['count' => 0, 'correct' => 0, 'incorrect' => 0, 'gaps' => 0, 'correctgaps' => 0, 'earned' => 0.0,
            'weight' => 0.0, 'learners' => 0];
        $learners = [];
        foreach ($responses as $response) {
            $sum['count']++;
            $sum['correct'] += empty($response->fullycorrect) ? 0 : 1;
            $sum['gaps'] += (int) $response->totalgaps;
            $sum['correctgaps'] += (int) $response->correctgaps;
            $sum['earned'] += (float) $response->earned;
            $sum['weight'] += (float) $response->weight;
            $learners[(int) $response->userid] = true;
        }
        $sum['incorrect'] = $sum['count'] - $sum['correct'];
        $sum['learners'] = count($learners);
        return $sum;
    }

    /**
     * A percentage, or null when the denominator is 0 (nothing to measure, which is not 0%).
     *
     * @param float $numerator numerator
     * @param float $denominator denominator
     * @return float|null
     */
    public static function percent(float $numerator, float $denominator): ?float {
        return $denominator > 0 ? 100 * $numerator / $denominator : null;
    }

    /**
     * Median of numbers.
     *
     * @param float[] $values values
     * @return float|null
     */
    public static function median(array $values): ?float {
        if (!$values) {
            return null;
        }
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);
        return $count % 2 ? (float) $values[$middle] : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
    }

    /**
     * Score of a finished attempt in percent (earned / available weights), null when unfinished.
     *
     * @param stdClass $attempt attempt record
     * @return float|null
     */
    public static function attempt_percent(stdClass $attempt): ?float {
        if ($attempt->state !== session::STATE_FINISHED) {
            return null;
        }
        return self::percent((float) $attempt->sumearned, (float) $attempt->sumweight);
    }

    // Overview (6a).

    /**
     * Activity overview.
     *
     * @return array learners, started, notattempted, completionenabled, complete, fullstarted, fullfinished,
     *     revisionsessions, unfinishedorpartial, initial, latest, scope (summaries), graded, grades (count, mean,
     *     median, max), improvement, distribution (complete, startednotcomplete, notstarted)
     */
    public function overview(): array {
        $learners = $this->get_learners();
        $attempts = $this->get_attempts();
        $started = [];
        $fullstarted = 0;
        $fullfinished = 0;
        $revision = 0;
        $partial = 0;
        $types = $this->filter->get_types();
        foreach ($attempts as $attempt) {
            $started[(int) $attempt->userid] = true;
            if ((int) $attempt->sessiontype === session::TYPE_FULL) {
                $fullstarted++;
                $fullfinished += $attempt->state === session::STATE_FINISHED ? 1 : 0;
            } else {
                $revision++;
            }
            if (
                in_array((int) $attempt->sessiontype, $types, true)
                && ($attempt->state !== session::STATE_FINISHED || (int) $attempt->omitted > 0)
            ) {
                $partial++;
            }
        }
        $completionenabled = $this->completion_enabled();
        $complete = 0;
        $completedata = $completionenabled ? $this->get_completion() : [];
        foreach ($learners as $userid => $unused) {
            $complete += !empty($completedata[$userid]->complete) ? 1 : 0;
        }
        $graded = instance_settings::is_graded($this->instance);
        $gradevalues = array_values(array_filter($this->get_grades(), fn($grade) => $grade !== null));
        $startedcomplete = 0;
        foreach (array_keys($started) as $userid) {
            $startedcomplete += !empty($completedata[$userid]->complete) ? 1 : 0;
        }
        return [
            'learners' => count($learners),
            'started' => count($started),
            'notattempted' => count($learners) - count($started),
            'completionenabled' => $completionenabled,
            'complete' => $complete,
            'fullstarted' => $fullstarted,
            'fullfinished' => $fullfinished,
            'revisionsessions' => $revision,
            'unfinishedorpartial' => $partial,
            'initial' => self::summarise($this->get_responses(true, [session::TYPE_FULL], report_filter::SCOPE_FIRST)),
            'latest' => self::summarise($this->get_responses(true, [session::TYPE_FULL], report_filter::SCOPE_LATEST)),
            'scope' => self::summarise($this->get_responses()),
            'graded' => $graded,
            'grades' => [
                'count' => count($gradevalues),
                'mean' => $gradevalues ? array_sum($gradevalues) / count($gradevalues) : null,
                'median' => self::median($gradevalues),
                'max' => (float) $this->instance->grade,
            ],
            'improvement' => $this->improvement(),
            'distribution' => [
                'complete' => $complete,
                'startednotcomplete' => count($started) - $startedcomplete,
                'notstarted' => count($learners) - count($started) - ($complete - $startedcomplete),
            ],
        ];
    }

    /**
     * Improvement between each learner's first and latest finished full attempts, for comparable pairs only.
     *
     * @return array learners (compared), excluded (two or more attempts but not comparable), first, latest and change
     *     (mean recognition percentages, null when nobody was compared)
     */
    public function improvement(): array {
        $byuser = [];
        foreach ($this->get_attempts([session::TYPE_FULL]) as $attempt) {
            if ($attempt->state === session::STATE_FINISHED) {
                $byuser[(int) $attempt->userid][] = $attempt;
            }
        }
        $compared = 0;
        $excluded = 0;
        $firstsum = 0.0;
        $latestsum = 0.0;
        foreach ($byuser as $attempts) {
            if (count($attempts) < 2) {
                continue;
            }
            $first = $attempts[0];
            $latest = $attempts[count($attempts) - 1];
            $firstpct = $this->recognition((int) $first->id);
            $latestpct = $this->recognition((int) $latest->id);
            if (!self::comparable($first, $latest) || $firstpct === null || $latestpct === null) {
                $excluded++;
                continue;
            }
            $compared++;
            $firstsum += $firstpct;
            $latestsum += $latestpct;
        }
        return [
            'learners' => $compared,
            'excluded' => $excluded,
            'first' => $compared ? $firstsum / $compared : null,
            'latest' => $compared ? $latestsum / $compared : null,
            'change' => $compared ? ($latestsum - $firstsum) / $compared : null,
        ];
    }

    /**
     * Whether two attempts cover the same revision set with the same scoring.
     *
     * @param stdClass $a attempt
     * @param stdClass $b attempt
     * @return bool
     */
    public static function comparable(stdClass $a, stdClass $b): bool {
        $revs = function (stdClass $attempt): array {
            $ids = array_map(fn($item) => (int) ($item['qrevid'] ?? 0), questions::decode($attempt->layout));
            sort($ids);
            return $ids;
        };
        return (int) $a->scoring === (int) $b->scoring && $revs($a) === $revs($b);
    }

    /**
     * Recognition in one attempt: fully correct / submitted, in percent.
     *
     * @param int $attemptid attempt id
     * @return float|null null when nothing was submitted
     */
    protected function recognition(int $attemptid): ?float {
        $responses = $this->byattempt[$attemptid] ?? [];
        $sum = self::summarise($responses);
        return self::percent($sum['correct'], $sum['count']);
    }

    // Questions (6b).

    /**
     * Revision ids to report on: those with responses in the selected types and dates, and the current revision of each
     * question that is not archived, limited by the question filters, in display order.
     *
     * @return int[]
     */
    public function get_report_qrevids(): array {
        $withdata = [];
        foreach ($this->get_responses(false) as $response) {
            $withdata[(int) $response->qrevid] = true;
        }
        $ids = [];
        foreach ($this->get_revisions() as $id => $rev) {
            $id = (int) $id;
            if ($this->filter->questionid && (int) $rev->questionid !== $this->filter->questionid) {
                continue;
            }
            if ($this->filter->qrevid && $id !== $this->filter->qrevid) {
                continue;
            }
            $current = $id === (int) $rev->currentrevid && (int) $rev->status !== questions::STATUS_ARCHIVED;
            if ($current || isset($withdata[$id])) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Audio play totals of the attempts in scope.
     *
     * @param int|null $attemptid one attempt only
     * @return array qrevid => [prompt, full, tile] (attempt-level when $attemptid is given)
     */
    public function get_plays(?int $attemptid = null): array {
        global $DB;
        if ($attemptid) {
            $this->load();
            $attempts = isset($this->attempts[$attemptid]) ? [$attemptid => $this->attempts[$attemptid]] : [];
        } else {
            $attempts = $this->get_attempts($this->filter->get_types());
        }
        $plays = [];
        if (!$attempts) {
            return $plays;
        }
        $sql = "SELECT p.id, p.attemptid, p.qrevid, p.audiorole, p.plays
                  FROM {missingphrase_play} p
                  JOIN {missingphrase_attempt} a ON a.id = p.attemptid
                 WHERE a.missingphraseid = :instanceid";
        $params = ['instanceid' => $this->instance->id];
        if ($attemptid) {
            $sql .= ' AND p.attemptid = :attemptid';
            $params['attemptid'] = $attemptid;
        }
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $play) {
            if (!isset($attempts[(int) $play->attemptid]) || !in_array($play->audiorole, session::AUDIO_ROLES, true)) {
                continue;
            }
            $qrevid = (int) $play->qrevid;
            $plays[$qrevid] = $plays[$qrevid] ?? ['prompt' => 0, 'full' => 0, 'tile' => 0];
            $plays[$qrevid][$play->audiorole] += (int) $play->plays;
        }
        $rs->close();
        return $plays;
    }

    /**
     * One row per question revision.
     *
     * @return array[] questionid, qid, qrevid, revnum, current, archived, title, sentence, model, gapcount, weight,
     *     learners, participation, submissions, correct, incorrect, correctpct, incorrectpct, firstcount, firstcorrect,
     *     firstpct, gappct, avgearned, avgweight, plays (prompt, full, tile)
     */
    public function questions(): array {
        $scope = [];
        foreach ($this->get_responses() as $response) {
            $scope[(int) $response->qrevid][] = $response;
        }
        $first = [];
        foreach ($this->get_responses(true, [session::TYPE_FULL], report_filter::SCOPE_FIRST) as $response) {
            $first[(int) $response->qrevid][] = $response;
        }
        $plays = $this->get_plays();
        $learners = count($this->get_learners());
        $revisions = $this->get_revisions();
        $rows = [];
        foreach ($this->get_report_qrevids() as $qrevid) {
            $rev = $revisions[$qrevid];
            $sum = self::summarise($scope[$qrevid] ?? []);
            $firstsum = self::summarise($first[$qrevid] ?? []);
            $model = questions::fill_sentence((string) $rev->sentence, questions::get_answer($rev), $this->get_labels($qrevid));
            $rows[] = [
                'questionid' => (int) $rev->questionid,
                'qid' => (string) $rev->qid,
                'qrevid' => $qrevid,
                'revnum' => (int) $rev->revnum,
                'current' => $qrevid === (int) $rev->currentrevid,
                'archived' => (int) $rev->status === questions::STATUS_ARCHIVED,
                'title' => (string) $rev->title,
                'sentence' => (string) $rev->sentence,
                'model' => $model,
                'gapcount' => count(questions::get_gaps($rev)),
                'weight' => (float) $rev->weight,
                'learners' => $sum['learners'],
                'participation' => self::percent($sum['learners'], $learners),
                'submissions' => $sum['count'],
                'correct' => $sum['correct'],
                'incorrect' => $sum['incorrect'],
                'correctpct' => self::percent($sum['correct'], $sum['count']),
                'incorrectpct' => self::percent($sum['incorrect'], $sum['count']),
                'firstcount' => $firstsum['count'],
                'firstcorrect' => $firstsum['correct'],
                'firstpct' => self::percent($firstsum['correct'], $firstsum['count']),
                'gappct' => self::percent($sum['correctgaps'], $sum['gaps']),
                'avgearned' => $sum['count'] ? $sum['earned'] / $sum['count'] : null,
                'avgweight' => $sum['count'] ? $sum['weight'] / $sum['count'] : null,
                'plays' => $plays[$qrevid] ?? ['prompt' => 0, 'full' => 0, 'tile' => 0],
            ];
        }
        return $rows;
    }

    // Gaps and options (6c).

    /**
     * The sentence of a revision with one gap marked as [gapid] and the other gaps filled with the canonical tiles.
     *
     * @param stdClass $rev revision
     * @param string $gapid gap to mark
     * @param array $labels tileid => label
     * @return string plain text
     */
    public static function gap_context(stdClass $rev, string $gapid, array $labels): string {
        $answer = questions::get_answer($rev);
        $out = '';
        foreach (questions::parse_sentence((string) $rev->sentence)['segments'] as $segment) {
            if ($segment['type'] === 'text') {
                $out .= $segment['text'];
            } else if ($segment['gapid'] === $gapid) {
                $out .= '[' . $gapid . ']';
            } else {
                $tileid = $answer[$segment['gapid']] ?? null;
                $out .= ($tileid !== null && isset($labels[$tileid])) ? $labels[$tileid] : '___';
            }
        }
        return $out;
    }

    /**
     * One row per question revision, gap and selected tile (the correct tile is always listed).
     *
     * Selections, percentages and correct/incorrect counts use the responses in scope; the phase columns (first
     * exposure, later full attempts, revision) count every response of the selected session types and dates.
     *
     * @param int|null $onlyqrevid one revision, or null for every revision in the report
     * @return array[] questionid, qid, qrevid, revnum, gapid, gapnumber, context, tileid, label, canonical (bool),
     *     alternatives (answer ids accepting this tile here), selections, selectionpct, correct, incorrect, first,
     *     later, revision, outcome (correct, incorrect or mixed)
     */
    public function gap_options(?int $onlyqrevid = null): array {
        $inscope = $this->get_responses();
        $byrev = [];
        foreach ($this->get_responses(false) as $id => $response) {
            $byrev[(int) $response->qrevid][$id] = $response;
        }
        $respgaps = $this->get_respgaps();
        $revisions = $this->get_revisions();
        $qrevids = $onlyqrevid ? [$onlyqrevid] : $this->get_report_qrevids();
        $rows = [];
        foreach ($qrevids as $qrevid) {
            if (!isset($revisions[$qrevid])) {
                continue;
            }
            $rev = $revisions[$qrevid];
            $gaps = questions::get_gaps($rev);
            $canonical = questions::get_answer($rev);
            $alts = questions::get_alt_answers($qrevid);
            $labels = $this->get_labels($qrevid);
            $empty = ['selections' => 0, 'correct' => 0, 'incorrect' => 0, self::PHASE_FIRST => 0, self::PHASE_LATER => 0,
                self::PHASE_REVISION => 0];
            $counts = [];
            foreach ($gaps as $gapid) {
                $counts[$gapid] = [];
                if (isset($canonical[$gapid])) {
                    $counts[$gapid][$canonical[$gapid]] = $empty;
                }
            }
            foreach ($byrev[$qrevid] ?? [] as $id => $response) {
                foreach ($respgaps[$id] ?? [] as $gap) {
                    $gapid = (string) $gap->gapid;
                    $tileid = (string) $gap->tileid;
                    if (!isset($counts[$gapid])) {
                        continue;
                    }
                    $counts[$gapid][$tileid] = $counts[$gapid][$tileid] ?? $empty;
                    $counts[$gapid][$tileid][$response->phase]++;
                    if (isset($inscope[$id])) {
                        $counts[$gapid][$tileid]['selections']++;
                        $counts[$gapid][$tileid][empty($gap->correct) ? 'incorrect' : 'correct']++;
                    }
                }
            }
            foreach ($gaps as $index => $gapid) {
                $total = array_sum(array_column($counts[$gapid], 'selections'));
                $tiles = $counts[$gapid];
                uksort($tiles, function ($a, $b) use ($tiles, $labels) {
                    return [$tiles[$b]['selections'], $labels[$a] ?? $a] <=> [$tiles[$a]['selections'], $labels[$b] ?? $b];
                });
                $context = self::gap_context($rev, $gapid, $labels);
                foreach ($tiles as $tileid => $count) {
                    $tileid = (string) $tileid;
                    $iscanonical = ($canonical[$gapid] ?? null) === $tileid;
                    $altids = [];
                    foreach ($alts as $answerid => $mapping) {
                        if (($mapping[$gapid] ?? null) === $tileid) {
                            $altids[] = (string) $answerid;
                        }
                    }
                    if ($count['selections']) {
                        $outcome = $count['incorrect'] === 0 ? 'correct' : ($count['correct'] === 0 ? 'incorrect' : 'mixed');
                    } else {
                        $outcome = ($iscanonical || $altids) ? 'correct' : 'incorrect';
                    }
                    $rows[] = [
                        'questionid' => (int) $rev->questionid,
                        'qid' => (string) $rev->qid,
                        'qrevid' => $qrevid,
                        'revnum' => (int) $rev->revnum,
                        'gapid' => $gapid,
                        'gapnumber' => $index + 1,
                        'context' => $context,
                        'tileid' => $tileid,
                        'label' => $labels[$tileid] ?? $tileid,
                        'canonical' => $iscanonical,
                        'alternatives' => $altids,
                        'selections' => $count['selections'],
                        'selectionpct' => self::percent($count['selections'], $total),
                        'correct' => $count['correct'],
                        'incorrect' => $count['incorrect'],
                        'first' => $count[self::PHASE_FIRST],
                        'later' => $count[self::PHASE_LATER],
                        'revision' => $count[self::PHASE_REVISION],
                        'outcome' => $outcome,
                    ];
                }
            }
        }
        return $rows;
    }

    /**
     * Drill-down for one question revision.
     *
     * @param int $qrevid revision id
     * @return array|null null when the revision is not part of this activity; else questionid, qid, qrevid, revnum,
     *     title, sentence, model, weight, gaps (gapid, number, canonicaltileid, canonicallabel, alternatives (answerid,
     *     tileid, label)), alts (answerid, sentence), revisions (qrevid, revnum, current), summary (summarise() of the
     *     responses in scope), gaprows (gap_options()), tiles (tileid => label), confusion (gapid => tileid => count, in
     *     scope), classes (phase => class => count), incorrect (sentence, count, percent)
     */
    public function question_detail(int $qrevid): ?array {
        $revisions = $this->get_revisions();
        if (!isset($revisions[$qrevid])) {
            return null;
        }
        $rev = $revisions[$qrevid];
        $gaps = questions::get_gaps($rev);
        $canonical = questions::get_answer($rev);
        $alts = questions::get_alt_answers($qrevid);
        $labels = $this->get_labels($qrevid);

        $gapinfo = [];
        foreach ($gaps as $index => $gapid) {
            $alternatives = [];
            foreach ($alts as $answerid => $mapping) {
                if (isset($mapping[$gapid]) && $mapping[$gapid] !== ($canonical[$gapid] ?? null)) {
                    $alternatives[] = ['answerid' => (string) $answerid, 'tileid' => $mapping[$gapid],
                        'label' => $labels[$mapping[$gapid]] ?? $mapping[$gapid]];
                }
            }
            $tileid = $canonical[$gapid] ?? '';
            $gapinfo[] = ['gapid' => $gapid, 'number' => $index + 1, 'canonicaltileid' => $tileid,
                'canonicallabel' => $labels[$tileid] ?? $tileid, 'alternatives' => $alternatives];
        }
        $altinfo = [];
        foreach ($alts as $answerid => $mapping) {
            $altinfo[] = ['answerid' => (string) $answerid,
                'sentence' => questions::fill_sentence((string) $rev->sentence, $mapping, $labels)];
        }
        $revlist = [];
        foreach ($revisions as $id => $other) {
            if ((int) $other->questionid === (int) $rev->questionid) {
                $revlist[] = ['qrevid' => (int) $id, 'revnum' => (int) $other->revnum,
                    'current' => (int) $id === (int) $other->currentrevid];
            }
        }

        $inscope = array_filter($this->get_responses(), fn($r) => (int) $r->qrevid === $qrevid);
        $all = array_filter($this->get_responses(false), fn($r) => (int) $r->qrevid === $qrevid);
        $respgaps = $this->get_respgaps();

        $confusion = [];
        foreach ($gaps as $gapid) {
            $confusion[$gapid] = array_fill_keys(array_map('strval', array_keys($labels)), 0);
        }
        foreach ($inscope as $id => $response) {
            foreach ($respgaps[$id] ?? [] as $gap) {
                if (isset($confusion[(string) $gap->gapid])) {
                    $tileid = (string) $gap->tileid;
                    $confusion[(string) $gap->gapid][$tileid] = ($confusion[(string) $gap->gapid][$tileid] ?? 0) + 1;
                }
            }
        }

        $classnames = [evaluator::CLASS_CORRECT, evaluator::CLASS_WRONGORDER, evaluator::CLASS_DISTRACTOR];
        $classes = [];
        foreach ([self::PHASE_FIRST, self::PHASE_LATER, self::PHASE_REVISION] as $phase) {
            $classes[$phase] = array_fill_keys($classnames, 0);
        }
        foreach ($all as $response) {
            $classes[$response->phase][self::classify_response($response, $gaps, $canonical, $alts)]++;
        }

        $incorrect = [];
        $incorrecttotal = 0;
        foreach ($inscope as $response) {
            if (!empty($response->fullycorrect)) {
                continue;
            }
            $incorrecttotal++;
            $mapping = array_map('strval', questions::decode($response->answer));
            $key = json_encode(array_map(fn($gapid) => $mapping[$gapid] ?? '', $gaps));
            if (!isset($incorrect[$key])) {
                $incorrect[$key] = ['sentence' => questions::fill_sentence((string) $rev->sentence, $mapping, $labels),
                    'mapping' => $mapping, 'count' => 0];
            }
            $incorrect[$key]['count']++;
        }
        usort($incorrect, fn($a, $b) => [$b['count'], $a['sentence']] <=> [$a['count'], $b['sentence']]);
        $incorrect = array_slice($incorrect, 0, self::TOP_INCORRECT);
        foreach ($incorrect as $i => $item) {
            $incorrect[$i]['percent'] = self::percent($item['count'], $incorrecttotal);
        }

        return [
            'questionid' => (int) $rev->questionid,
            'qid' => (string) $rev->qid,
            'qrevid' => $qrevid,
            'revnum' => (int) $rev->revnum,
            'title' => (string) $rev->title,
            'sentence' => (string) $rev->sentence,
            'model' => questions::fill_sentence((string) $rev->sentence, $canonical, $labels),
            'weight' => (float) $rev->weight,
            'gaps' => $gapinfo,
            'alts' => $altinfo,
            'revisions' => $revlist,
            'summary' => self::summarise($inscope),
            'firstsummary' => self::summarise(array_filter($all, fn($r) => $r->phase === self::PHASE_FIRST)),
            'gaprows' => $this->gap_options($qrevid),
            'tiles' => $labels,
            'confusion' => $confusion,
            'classes' => $classes,
            'incorrect' => array_values($incorrect),
            'incorrecttotal' => $incorrecttotal,
        ];
    }

    /**
     * Descriptive classification of a stored response against the accepted answer it was scored with (the canonical
     * answer unless an authored alternative matched more gaps).
     *
     * @param stdClass $response response record
     * @param string[] $gaps gap ids
     * @param array $canonical gapid => tileid
     * @param array $alts answerid => (gapid => tileid)
     * @return string evaluator::CLASS_*
     */
    public static function classify_response(stdClass $response, array $gaps, array $canonical, array $alts): string {
        $mapping = array_map('strval', questions::decode($response->answer));
        $matched = (string) ($response->matchedanswer ?? evaluator::CANONICAL);
        $reference = ($matched !== evaluator::CANONICAL && isset($alts[$matched])) ? $alts[$matched] : $canonical;
        return evaluator::classify($gaps, $mapping, $reference, questions::get_equivalent_tiles((int) $response->qrevid));
    }

    // Learners (6d).

    /**
     * One row per eligible learner in scope, including learners with no sessions.
     *
     * @return array[] userid, user, groups, attempted, completionstate (null when not tracked), complete, overridden,
     *     completiondate, fullsessions, revisionsessions, questionssubmitted, submissions, sentencepct, gappct,
     *     firstpct, firstomitted, latestpct, latestomitted, grade, lastactivity
     */
    public function learners(): array {
        $learners = $this->get_learners();
        if (!$learners) {
            return [];
        }
        $completionenabled = $this->completion_enabled();
        $completion = $completionenabled ? $this->get_completion() : [];
        $groups = $this->get_user_groups();
        $grades = $this->get_grades();
        $attempts = [];
        foreach ($this->get_attempts() as $attempt) {
            $attempts[(int) $attempt->userid][] = $attempt;
        }
        $scope = [];
        foreach ($this->get_responses() as $response) {
            $scope[$response->userid][] = $response;
        }
        $fullquestions = [];
        foreach ($this->get_responses(false, [session::TYPE_FULL]) as $response) {
            $fullquestions[$response->userid][(int) $response->questionid] = true;
        }
        $rows = [];
        foreach ($learners as $userid => $user) {
            $full = [];
            $revision = 0;
            $last = 0;
            foreach ($attempts[$userid] ?? [] as $attempt) {
                if ((int) $attempt->sessiontype === session::TYPE_FULL) {
                    if ($attempt->state === session::STATE_FINISHED) {
                        $full[] = $attempt;
                    }
                } else {
                    $revision++;
                }
                $last = max($last, (int) $attempt->timemodified);
            }
            $fullcount = count(array_filter(
                $attempts[$userid] ?? [],
                fn($a) => (int) $a->sessiontype === session::TYPE_FULL
            ));
            $first = $full ? $full[0] : null;
            $latest = $full ? $full[count($full) - 1] : null;
            $sum = self::summarise($scope[$userid] ?? []);
            $state = $completion[$userid] ?? null;
            $rows[] = [
                'userid' => (int) $userid,
                'user' => $user,
                'groups' => $groups[$userid] ?? [],
                'attempted' => !empty($attempts[$userid]),
                'completionstate' => $completionenabled ? ($state ? $state->state : COMPLETION_INCOMPLETE) : null,
                'complete' => $state ? $state->complete : false,
                'overridden' => $state ? $state->overridden : false,
                'completiondate' => ($state && $state->complete) ? $state->timemodified : 0,
                'fullsessions' => $fullcount,
                'revisionsessions' => $revision,
                'questionssubmitted' => count($fullquestions[$userid] ?? []),
                'submissions' => $sum['count'],
                'sentencepct' => self::percent($sum['correct'], $sum['count']),
                'gappct' => self::percent($sum['correctgaps'], $sum['gaps']),
                'firstpct' => $first ? self::attempt_percent($first) : null,
                'firstomitted' => $first ? (int) $first->omitted : 0,
                'latestpct' => $latest ? self::attempt_percent($latest) : null,
                'latestomitted' => $latest ? (int) $latest->omitted : 0,
                'grade' => $grades[$userid] ?? null,
                'lastactivity' => $last,
            ];
        }
        return $rows;
    }

    /**
     * One learner's sessions (of the selected types, started in the date range) with each slot.
     *
     * @param int $userid user id
     * @return array|null null when the learner is not in scope; else user, sessions (id, sessiontype, attemptnum, state,
     *     finished, timestart, timefinish, submitted, omitted, percent, plays (prompt, full, tile), slots (slot, number,
     *     questionid, qid, qrevid, revnum, status (submitted, skipped, notattempted), submittedsentence, modelsentence,
     *     matchedanswer, fullycorrect, correctgaps, totalgaps, earned, weight, timesubmitted, gaps (gapid, number,
     *     selectedtileid, selectedlabel, expectedtileid, expectedlabel, correct), plays))
     */
    public function learner_detail(int $userid): ?array {
        $learners = $this->get_learners();
        if (!isset($learners[$userid])) {
            return null;
        }
        $respgaps = $this->get_respgaps();
        $revisions = $this->get_revisions();
        $sessions = [];
        foreach ($this->get_attempts($this->filter->get_types()) as $attemptid => $attempt) {
            if ((int) $attempt->userid !== $userid) {
                continue;
            }
            $plays = $this->get_plays((int) $attemptid);
            $skipped = array_map('intval', questions::decode($attempt->skipped));
            $slots = [];
            foreach (questions::decode($attempt->layout) as $slot => $item) {
                $qrevid = (int) ($item['qrevid'] ?? 0);
                $rev = $revisions[$qrevid] ?? null;
                if (!$rev) {
                    continue;
                }
                $labels = $this->get_labels($qrevid);
                $response = $this->byattempt[(int) $attemptid][(int) $slot] ?? null;
                $row = [
                    'slot' => (int) $slot,
                    'number' => (int) $slot + 1,
                    'questionid' => (int) $rev->questionid,
                    'qid' => (string) $rev->qid,
                    'qrevid' => $qrevid,
                    'revnum' => (int) $rev->revnum,
                    'status' => $response ? 'submitted' : (in_array((int) $slot, $skipped, true) ? 'skipped' : 'notattempted'),
                    'submittedsentence' => '',
                    'modelsentence' => questions::fill_sentence((string) $rev->sentence, questions::get_answer($rev), $labels),
                    'matchedanswer' => '',
                    'fullycorrect' => false,
                    'correctgaps' => 0,
                    'totalgaps' => count(questions::get_gaps($rev)),
                    'earned' => null,
                    'weight' => (float) $rev->weight,
                    'timesubmitted' => 0,
                    'gaps' => [],
                    'plays' => $plays[$qrevid] ?? ['prompt' => 0, 'full' => 0, 'tile' => 0],
                ];
                if ($response) {
                    $mapping = array_map('strval', questions::decode($response->answer));
                    $row['submittedsentence'] = questions::fill_sentence((string) $rev->sentence, $mapping, $labels);
                    $row['matchedanswer'] = (string) $response->matchedanswer;
                    $row['fullycorrect'] = !empty($response->fullycorrect);
                    $row['correctgaps'] = (int) $response->correctgaps;
                    $row['totalgaps'] = (int) $response->totalgaps;
                    $row['earned'] = (float) $response->earned;
                    $row['weight'] = (float) $response->weight;
                    $row['timesubmitted'] = (int) $response->timesubmitted;
                    foreach ($respgaps[(int) $response->id] ?? [] as $gap) {
                        $row['gaps'][] = [
                            'gapid' => (string) $gap->gapid,
                            'number' => (int) $gap->gapindex + 1,
                            'selectedtileid' => (string) $gap->tileid,
                            'selectedlabel' => $labels[(string) $gap->tileid] ?? (string) $gap->tileid,
                            'expectedtileid' => (string) $gap->expectedtileid,
                            'expectedlabel' => $labels[(string) $gap->expectedtileid] ?? (string) $gap->expectedtileid,
                            'correct' => !empty($gap->correct),
                        ];
                    }
                }
                $slots[] = $row;
            }
            $totals = ['prompt' => 0, 'full' => 0, 'tile' => 0];
            foreach ($plays as $counts) {
                foreach ($counts as $role => $count) {
                    $totals[$role] += $count;
                }
            }
            $submitted = count($this->byattempt[(int) $attemptid] ?? []);
            $finished = $attempt->state === session::STATE_FINISHED;
            $sessions[] = [
                'id' => (int) $attemptid,
                'sessiontype' => (int) $attempt->sessiontype,
                'attemptnum' => (int) $attempt->attemptnum,
                'state' => (string) $attempt->state,
                'finished' => $finished,
                'timestart' => (int) $attempt->timestart,
                'timefinish' => (int) $attempt->timefinish,
                'submitted' => $submitted,
                'omitted' => $finished ? (int) $attempt->omitted : max(0, count($slots) - $submitted),
                'percent' => (int) $attempt->sessiontype === session::TYPE_FULL ? self::attempt_percent($attempt) : null,
                'plays' => $totals,
                'slots' => $slots,
            ];
        }
        return ['user' => $learners[$userid], 'sessions' => $sessions];
    }

    // Deleting.

    /**
     * Delete one, several or all of a learner's sessions in this activity, then update the grade and completion.
     * Callers check mod/missingphrase:resetattempts, the sesskey and that the learner is in their group scope.
     *
     * @param stdClass $instance missingphrase record
     * @param \cm_info|stdClass $cm course module
     * @param context_module $context module context
     * @param int $userid learner
     * @param int[] $attemptids sessions to delete; empty = all of the learner's sessions
     * @return int number of sessions deleted
     */
    public static function delete_sessions(
        stdClass $instance,
        $cm,
        context_module $context,
        int $userid,
        array $attemptids = []
    ): int {
        global $DB, $CFG;
        $records = $DB->get_records('missingphrase_attempt', ['missingphraseid' => $instance->id, 'userid' => $userid], '', 'id');
        $ids = array_map('intval', array_keys($records));
        if ($attemptids) {
            $ids = array_values(array_intersect($ids, array_map('intval', $attemptids)));
        }
        if (!$ids) {
            return 0;
        }
        session::delete_attempts($ids);

        require_once($CFG->dirroot . '/mod/missingphrase/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        if (instance_settings::is_graded($instance)) {
            missingphrase_update_grades($instance, $userid);
        }
        session::update_completion($instance, $cm, $userid);
        // Automatic completion may have to be withdrawn: let core recalculate it (never for manual completion).
        $completion = new \completion_info(get_course((int) $instance->course));
        if ($completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC) {
            $completion->update_state($cm, COMPLETION_INCOMPLETE, $userid);
        }

        \mod_missingphrase\event\sessions_deleted::create([
            'context' => $context,
            'relateduserid' => $userid,
            'other' => ['count' => count($ids)],
        ])->trigger();
        return count($ids);
    }
}
