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

namespace mod_missingphrase\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_missingphrase\local\instance_settings;
use mod_missingphrase\local\questions;
use mod_missingphrase\local\session;

/**
 * Privacy provider.
 *
 * Personal data: learner sessions (missingphrase_attempt) with their committed responses, per-gap outcomes, unsubmitted
 * drafts and audio play counts; the author of each question revision (missingphrase_qrev.createdby); grades through
 * core_grades. The plugin stores no user preferences.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describe the personal data stored.
     *
     * @param collection $collection the collection to add to
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('missingphrase_attempt', [
            'userid' => 'privacy:metadata:attempt:userid',
            'sessiontype' => 'privacy:metadata:attempt:sessiontype',
            'attemptnum' => 'privacy:metadata:attempt:attemptnum',
            'state' => 'privacy:metadata:attempt:state',
            'sourceattemptid' => 'privacy:metadata:attempt:sourceattemptid',
            'layout' => 'privacy:metadata:attempt:layout',
            'tileorder' => 'privacy:metadata:attempt:tileorder',
            'skipped' => 'privacy:metadata:attempt:skipped',
            'currentslot' => 'privacy:metadata:attempt:currentslot',
            'scoring' => 'privacy:metadata:attempt:scoring',
            'graded' => 'privacy:metadata:attempt:graded',
            'sumearned' => 'privacy:metadata:attempt:sumearned',
            'sumweight' => 'privacy:metadata:attempt:sumweight',
            'submitted' => 'privacy:metadata:attempt:submitted',
            'omitted' => 'privacy:metadata:attempt:omitted',
            'timestart' => 'privacy:metadata:attempt:timestart',
            'timefinish' => 'privacy:metadata:attempt:timefinish',
            'timemodified' => 'privacy:metadata:attempt:timemodified',
        ], 'privacy:metadata:attempt');

        $collection->add_database_table('missingphrase_response', [
            'attemptid' => 'privacy:metadata:response:attemptid',
            'slot' => 'privacy:metadata:response:slot',
            'questionid' => 'privacy:metadata:response:questionid',
            'qrevid' => 'privacy:metadata:response:qrevid',
            'answer' => 'privacy:metadata:response:answer',
            'correctgaps' => 'privacy:metadata:response:correctgaps',
            'totalgaps' => 'privacy:metadata:response:totalgaps',
            'fullycorrect' => 'privacy:metadata:response:fullycorrect',
            'fraction' => 'privacy:metadata:response:fraction',
            'weight' => 'privacy:metadata:response:weight',
            'earned' => 'privacy:metadata:response:earned',
            'matchedanswer' => 'privacy:metadata:response:matchedanswer',
            'firstexposure' => 'privacy:metadata:response:firstexposure',
            'requestkey' => 'privacy:metadata:response:requestkey',
            'timesubmitted' => 'privacy:metadata:response:timesubmitted',
        ], 'privacy:metadata:response');

        $collection->add_database_table('missingphrase_respgap', [
            'responseid' => 'privacy:metadata:respgap:responseid',
            'gapid' => 'privacy:metadata:respgap:gapid',
            'tileid' => 'privacy:metadata:respgap:tileid',
            'expectedtileid' => 'privacy:metadata:respgap:expectedtileid',
            'correct' => 'privacy:metadata:respgap:correct',
        ], 'privacy:metadata:respgap');

        $collection->add_database_table('missingphrase_draft', [
            'attemptid' => 'privacy:metadata:draft:attemptid',
            'slot' => 'privacy:metadata:draft:slot',
            'answer' => 'privacy:metadata:draft:answer',
            'draftrev' => 'privacy:metadata:draft:draftrev',
            'timemodified' => 'privacy:metadata:draft:timemodified',
        ], 'privacy:metadata:draft');

        $collection->add_database_table('missingphrase_play', [
            'attemptid' => 'privacy:metadata:play:attemptid',
            'qrevid' => 'privacy:metadata:play:qrevid',
            'audiorole' => 'privacy:metadata:play:audiorole',
            'tileid' => 'privacy:metadata:play:tileid',
            'plays' => 'privacy:metadata:play:plays',
            'timefirst' => 'privacy:metadata:play:timefirst',
            'timelast' => 'privacy:metadata:play:timelast',
        ], 'privacy:metadata:play');

        $collection->add_database_table('missingphrase_qrev', [
            'createdby' => 'privacy:metadata:qrev:createdby',
            'timecreated' => 'privacy:metadata:qrev:timecreated',
        ], 'privacy:metadata:qrev');

        $collection->link_subsystem('core_grades', 'privacy:metadata:core_grades');

        return $collection;
    }

    /**
     * Contexts in which the user has sessions or authored question revisions.
     *
     * @param int $userid user id
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $params = ['contextlevel' => CONTEXT_MODULE, 'modname' => 'missingphrase', 'userid' => $userid];
        $contextlist->add_from_sql(
            "SELECT ctx.id
               FROM {context} ctx
               JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
               JOIN {missingphrase_attempt} a ON a.missingphraseid = cm.instance
              WHERE a.userid = :userid",
            $params
        );
        $contextlist->add_from_sql(
            "SELECT ctx.id
               FROM {context} ctx
               JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
               JOIN {missingphrase_question} q ON q.missingphraseid = cm.instance
               JOIN {missingphrase_qrev} r ON r.questionid = q.id
              WHERE r.createdby = :userid",
            $params
        );
        return $contextlist;
    }

    /**
     * Users who have sessions or authored question revisions in a context.
     *
     * @param userlist $userlist the userlist to fill
     * @return void
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }
        $params = ['modname' => 'missingphrase', 'cmid' => $context->instanceid];
        $userlist->add_from_sql(
            'userid',
            "SELECT a.userid
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
               JOIN {missingphrase_attempt} a ON a.missingphraseid = cm.instance
              WHERE cm.id = :cmid",
            $params
        );
        $userlist->add_from_sql(
            'createdby',
            "SELECT r.createdby
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
               JOIN {missingphrase_question} q ON q.missingphraseid = cm.instance
               JOIN {missingphrase_qrev} r ON r.questionid = q.id
              WHERE cm.id = :cmid AND r.createdby > 0",
            $params
        );
    }

    /**
     * Export the user's sessions (responses with the submitted sentence and gap outcomes, drafts, play counts) and the
     * question revisions they authored.
     *
     * @param approved_contextlist $contextlist approved contexts
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $user = $contextlist->get_user();
        $userid = (int) $user->id;
        foreach ($contextlist->get_contexts() as $context) {
            $instanceid = self::get_instanceid($context);
            if (!$instanceid) {
                continue;
            }
            $sessions = [];
            $attempts = $DB->get_records(
                'missingphrase_attempt',
                ['missingphraseid' => $instanceid, 'userid' => $userid],
                'sessiontype ASC, attemptnum ASC, id ASC'
            );
            foreach ($attempts as $attempt) {
                $sessions[] = self::export_attempt($attempt);
            }
            $authored = self::export_authored($instanceid, $userid);
            if (!$sessions && !$authored) {
                continue;
            }
            $data = helper::get_context_data($context, $user);
            helper::export_context_files($context, $user);
            writer::with_context($context)->export_data([], $data);
            if ($sessions) {
                writer::with_context($context)->export_data(
                    [get_string('privacy:sessions', 'mod_missingphrase')],
                    (object) ['sessions' => $sessions]
                );
            }
            if ($authored) {
                writer::with_context($context)->export_data(
                    [get_string('privacy:authored', 'mod_missingphrase')],
                    (object) ['revisions' => $authored]
                );
            }
        }
    }

    /**
     * One session for the export.
     *
     * @param \stdClass $attempt attempt record
     * @return \stdClass
     */
    protected static function export_attempt(\stdClass $attempt): \stdClass {
        global $DB;
        $layout = questions::decode($attempt->layout);
        $qids = self::get_qids(array_map(fn($item) => (int) ($item['questionid'] ?? 0), $layout));

        $responses = [];
        foreach ($DB->get_records('missingphrase_response', ['attemptid' => $attempt->id], 'slot ASC') as $response) {
            $labels = questions::get_labels((int) $response->qrevid);
            $qrev = questions::get_revision((int) $response->qrevid, IGNORE_MISSING);
            $mapping = array_map('strval', questions::decode($response->answer));
            $gaps = [];
            foreach ($DB->get_records('missingphrase_respgap', ['responseid' => $response->id], 'gapindex ASC, id ASC') as $gap) {
                $gaps[] = (object) [
                    'gap' => $gap->gapid,
                    'selected' => $gap->tileid === null ? null : ($labels[$gap->tileid] ?? $gap->tileid),
                    'expected' => $gap->expectedtileid === null ? null : ($labels[$gap->expectedtileid] ?? $gap->expectedtileid),
                    'correct' => transform::yesno($gap->correct),
                ];
            }
            $responses[] = (object) [
                'question' => (int) $response->slot + 1,
                'questionid' => $qids[(int) $response->questionid] ?? null,
                'submittedsentence' => $qrev ? questions::fill_sentence((string) $qrev->sentence, $mapping, $labels) : null,
                'correctgaps' => (int) $response->correctgaps,
                'totalgaps' => (int) $response->totalgaps,
                'fullycorrect' => transform::yesno($response->fullycorrect),
                'fraction' => (float) $response->fraction,
                'weight' => (float) $response->weight,
                'earned' => (float) $response->earned,
                'matchedanswer' => (string) $response->matchedanswer,
                'requestkey' => (string) $response->requestkey,
                'firstexposure' => transform::yesno($response->firstexposure),
                'timesubmitted' => transform::datetime($response->timesubmitted),
                'gaps' => $gaps,
            ];
        }

        $drafts = [];
        foreach ($DB->get_records('missingphrase_draft', ['attemptid' => $attempt->id], 'slot ASC') as $draft) {
            $item = $layout[(int) $draft->slot] ?? null;
            $qrev = $item ? questions::get_revision((int) ($item['qrevid'] ?? 0), IGNORE_MISSING) : null;
            $sentence = null;
            if ($qrev) {
                $tiles = questions::get_tiles((int) $qrev->id);
                $mapping = [];
                $labels = [];
                foreach (questions::decode($draft->answer) as $gapid => $tilerowid) {
                    if (isset($tiles[(int) $tilerowid])) {
                        $mapping[(string) $gapid] = $tiles[(int) $tilerowid]->tileid;
                    }
                }
                foreach ($tiles as $tile) {
                    $labels[$tile->tileid] = $tile->label;
                }
                $sentence = questions::fill_sentence((string) $qrev->sentence, $mapping, $labels);
            }
            $drafts[] = (object) [
                'question' => (int) $draft->slot + 1,
                'draftsentence' => $sentence,
                'draftrev' => (int) $draft->draftrev,
                'timemodified' => transform::datetime($draft->timemodified),
            ];
        }

        $plays = [];
        foreach ($DB->get_records('missingphrase_play', ['attemptid' => $attempt->id], 'qrevid ASC, id ASC') as $play) {
            $slot = null;
            foreach ($layout as $index => $item) {
                if ((int) ($item['qrevid'] ?? 0) === (int) $play->qrevid) {
                    $slot = $index + 1;
                    break;
                }
            }
            $label = null;
            if ($play->tileid !== null && $play->tileid !== '') {
                $labels = questions::get_labels((int) $play->qrevid);
                $label = $labels[$play->tileid] ?? $play->tileid;
            }
            $plays[] = (object) [
                'question' => $slot,
                'recording' => $play->audiorole,
                'tile' => $label,
                'plays' => (int) $play->plays,
                'timefirst' => transform::datetime($play->timefirst),
                'timelast' => transform::datetime($play->timelast),
            ];
        }

        // The tile order the learner saw, as labels per question, and the session a revision session came from.
        $orders = questions::decode($attempt->tileorder);
        $tileorder = [];
        foreach ($layout as $slot => $item) {
            $qrevid = (int) ($item['qrevid'] ?? 0);
            $tiles = questions::get_tiles($qrevid);
            $order = questions::effective_order($qrevid, array_map('intval', (array) ($orders[$slot] ?? [])));
            $tileorder[] = array_values(array_map(fn($rowid) => $tiles[$rowid]->label, $order));
        }
        $sourceattemptnum = $attempt->sourceattemptid
            ? $DB->get_field('missingphrase_attempt', 'attemptnum', ['id' => $attempt->sourceattemptid])
            : false;
        $sourceattemptnum = $sourceattemptnum === false ? null : (int) $sourceattemptnum;

        return (object) [
            'sessiontype' => (int) $attempt->sessiontype === session::TYPE_REVISION
                ? get_string('privacy:typerevision', 'mod_missingphrase')
                : get_string('privacy:typefull', 'mod_missingphrase'),
            'attemptnum' => (int) $attempt->attemptnum,
            'state' => get_string('privacy:state' . clean_param($attempt->state, PARAM_ALPHA), 'mod_missingphrase'),
            'questions' => count($layout),
            'questionids' => array_values(array_map(
                fn($item) => $qids[(int) ($item['questionid'] ?? 0)] ?? null,
                $layout
            )),
            'skipped' => array_map(fn($slot) => (int) $slot + 1, questions::decode($attempt->skipped)),
            'currentquestion' => (int) $attempt->currentslot + 1,
            'tileorder' => $tileorder,
            'sourceattemptnum' => $sourceattemptnum,
            'scoring' => (int) $attempt->scoring === instance_settings::SCORING_PARTIAL
                ? get_string('scoringpartial', 'mod_missingphrase')
                : get_string('scoringwhole', 'mod_missingphrase'),
            'graded' => transform::yesno($attempt->graded),
            'submitted' => (int) $attempt->submitted,
            'omitted' => (int) $attempt->omitted,
            'sumearned' => (float) $attempt->sumearned,
            'sumweight' => (float) $attempt->sumweight,
            'timestart' => transform::datetime($attempt->timestart),
            'timefinish' => $attempt->timefinish ? transform::datetime($attempt->timefinish) : null,
            'timemodified' => transform::datetime($attempt->timemodified),
            'responses' => $responses,
            'drafts' => $drafts,
            'plays' => $plays,
        ];
    }

    /**
     * The question revisions a user authored in an activity.
     *
     * @param int $instanceid missingphrase id
     * @param int $userid user id
     * @return \stdClass[]
     */
    protected static function export_authored(int $instanceid, int $userid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT r.id, q.qid, r.revnum, r.timecreated
               FROM {missingphrase_qrev} r
               JOIN {missingphrase_question} q ON q.id = r.questionid
              WHERE q.missingphraseid = ? AND r.createdby = ?
           ORDER BY q.sortorder, q.id, r.revnum",
            [$instanceid, $userid]
        );
        $authored = [];
        foreach ($rows as $row) {
            $authored[] = (object) [
                'questionid' => $row->qid,
                'revision' => (int) $row->revnum,
                'timecreated' => transform::datetime($row->timecreated),
            ];
        }
        return $authored;
    }

    /**
     * Teacher-facing question ids by question row id.
     *
     * @param int[] $questionids question row ids
     * @return array id => qid
     */
    protected static function get_qids(array $questionids): array {
        global $DB;
        $questionids = array_values(array_unique(array_filter($questionids)));
        if (!$questionids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($questionids);
        return $DB->get_records_select_menu('missingphrase_question', "id $in", $params, '', 'id, qid');
    }

    /**
     * Delete every user's data in a context: all sessions, the grades, and the authorship of revisions.
     *
     * @param \context $context the context
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $CFG, $DB;
        $instance = self::get_instance($context);
        if (!$instance) {
            return;
        }
        session::delete_all((int) $instance->id);
        self::anonymise_authorship((int) $instance->id);
        if (instance_settings::is_graded($instance)) {
            require_once($CFG->dirroot . '/mod/missingphrase/lib.php');
            missingphrase_grade_item_update($instance, 'reset');
        }
    }

    /**
     * Delete one user's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist approved contexts
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            $instance = self::get_instance($context);
            if ($instance) {
                self::delete_user_in_instance($instance, $userid);
            }
        }
    }

    /**
     * Delete the data of several users in one context.
     *
     * @param approved_userlist $userlist approved users
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        $instance = self::get_instance($userlist->get_context());
        if (!$instance) {
            return;
        }
        foreach ($userlist->get_userids() as $userid) {
            self::delete_user_in_instance($instance, (int) $userid);
        }
    }

    /**
     * Delete a user's sessions in an activity (session::delete_attempts() through delete_all()), clear their grade and
     * remove their authorship of revisions (the question content stays: it belongs to the course).
     *
     * @param \stdClass $instance missingphrase record
     * @param int $userid user id
     * @return void
     */
    protected static function delete_user_in_instance(\stdClass $instance, int $userid): void {
        global $CFG;
        session::delete_all((int) $instance->id, $userid);
        self::anonymise_authorship((int) $instance->id, $userid);
        if (instance_settings::is_graded($instance)) {
            require_once($CFG->dirroot . '/mod/missingphrase/lib.php');
            missingphrase_update_grades($instance, $userid);
        }
    }

    /**
     * Set createdby to 0 on revisions of an activity (one author's, or all).
     *
     * @param int $instanceid missingphrase id
     * @param int $userid author, 0 for all
     * @return void
     */
    protected static function anonymise_authorship(int $instanceid, int $userid = 0): void {
        global $DB;
        $select = 'questionid IN (SELECT id FROM {missingphrase_question} WHERE missingphraseid = ?)';
        $params = [$instanceid];
        if ($userid) {
            $select .= ' AND createdby = ?';
            $params[] = $userid;
        }
        $DB->set_field_select('missingphrase_qrev', 'createdby', 0, $select, $params);
    }

    /**
     * The activity instance id of a module context of this module, or 0.
     *
     * @param \context $context the context
     * @return int
     */
    protected static function get_instanceid(\context $context): int {
        $instance = self::get_instance($context);
        return $instance ? (int) $instance->id : 0;
    }

    /**
     * The activity record of a module context of this module (with cmidnumber), or null.
     *
     * @param \context $context the context
     * @return \stdClass|null
     */
    protected static function get_instance(\context $context): ?\stdClass {
        global $DB;
        if (!$context instanceof \context_module) {
            return null;
        }
        $cm = get_coursemodule_from_id('missingphrase', $context->instanceid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return null;
        }
        $instance = $DB->get_record('missingphrase', ['id' => $cm->instance]);
        if (!$instance) {
            return null;
        }
        $instance->cmidnumber = $cm->idnumber;
        return $instance;
    }
}
