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

use mod_missingphrase\local\evaluator;
use mod_missingphrase\local\questions;
use mod_missingphrase\local\report_data;
use mod_missingphrase\local\report_filter;
use mod_missingphrase\local\report_table;
use mod_missingphrase\local\session;
use moodle_url;
use renderer_base;

/**
 * What the report modes have in common: template data for the navigation, the filters, the overview, the question
 * drill-down, the learner drill-down and the definitions; sorting, paging, charts and downloads.
 *
 * Every value put in template data is plain text; the templates escape it.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_page {
    /** @var string Mode: activity overview. */
    const MODE_OVERVIEW = 'overview';
    /** @var string Mode: one row per question revision. */
    const MODE_QUESTIONS = 'questions';
    /** @var string Mode: one question revision in detail. */
    const MODE_QUESTION = 'question';
    /** @var string Mode: gaps and selected tiles across questions. */
    const MODE_GAPS = 'gaps';
    /** @var string Mode: one row per learner. */
    const MODE_LEARNERS = 'learners';
    /** @var string Mode: one learner in detail. */
    const MODE_LEARNER = 'learner';

    /**
     * A lang string of this plugin.
     *
     * @param string $key key
     * @param mixed $a parameter
     * @return string
     */
    protected static function str(string $key, $a = null): string {
        return get_string($key, 'mod_missingphrase', $a);
    }

    /**
     * Modes shown as tabs (the drill-down modes are reached from the tables).
     *
     * @return string[] mode => label
     */
    public static function tab_modes(): array {
        return [
            self::MODE_OVERVIEW => self::str('report_overview'),
            self::MODE_QUESTIONS => self::str('report_questions'),
            self::MODE_GAPS => self::str('report_gaps'),
            self::MODE_LEARNERS => self::str('report_learners'),
        ];
    }

    /**
     * Every mode.
     *
     * @return string[]
     */
    public static function all_modes(): array {
        return array_merge(array_keys(self::tab_modes()), [self::MODE_QUESTION, self::MODE_LEARNER]);
    }

    /**
     * Data for mod_missingphrase/report_nav.
     *
     * @param moodle_url $url report URL with the filters
     * @param string $mode current mode
     * @return array
     */
    public static function nav(moodle_url $url, string $mode): array {
        $parents = [self::MODE_QUESTION => self::MODE_QUESTIONS, self::MODE_LEARNER => self::MODE_LEARNERS];
        $active = $parents[$mode] ?? $mode;
        $links = [];
        foreach (self::tab_modes() as $value => $label) {
            $links[] = ['url' => (new moodle_url($url, ['mode' => $value]))->out(false), 'label' => $label,
                'active' => $value === $active];
        }
        return ['modes' => $links];
    }

    /**
     * Read the sort order from the URL and apply it.
     *
     * @param report_table $table table
     * @return array sort parameters for links
     */
    public static function sort(report_table $table): array {
        $sort = optional_param('tsort', '', PARAM_ALPHANUMEXT);
        $desc = optional_param('tdir', 'asc', PARAM_ALPHA) === 'desc';
        if ($sort !== '') {
            $table->sort_by($sort, $desc);
        }
        return $sort === '' ? [] : ['tsort' => $sort, 'tdir' => $desc ? 'desc' : 'asc'];
    }

    /**
     * Whether a data format plugin is installed and enabled.
     *
     * @param string $format data format name
     * @return bool
     */
    public static function format_enabled(string $format): bool {
        $plugins = \core_plugin_manager::instance()->get_plugins_of_type('dataformat');
        return isset($plugins[$format]) && $plugins[$format]->is_enabled();
    }

    /**
     * Send a table as a file (UTF-8; text cells already protected from formula injection). The caller stops after.
     *
     * @param report_table $table table, sorted
     * @param string $filename file name without extension
     * @param string $format data format (csv, excel, ods...)
     * @return void
     */
    public static function download(report_table $table, string $filename, string $format): void {
        \core\dataformat::download_data(
            clean_filename($filename),
            $format,
            $table->get_download_columns(),
            new \ArrayIterator($table->get_download_rows())
        );
    }

    /**
     * A table, with a paging bar when paged.
     *
     * @param renderer_base $output renderer
     * @param report_table $table table, sorted
     * @param moodle_url $url page URL with every filter, without sort and page
     * @param array $sort sort() result
     * @param string $emptytext shown when there are no rows
     * @param bool $paged whether to page
     * @return string HTML
     */
    public static function render_table(
        renderer_base $output,
        report_table $table,
        moodle_url $url,
        array $sort,
        string $emptytext,
        bool $paged = true
    ): string {
        $total = $table->count_rows();
        $page = $paged ? max(0, optional_param('page', 0, PARAM_INT)) : 0;
        if ($page * report_table::PERPAGE >= $total) {
            $page = 0;
        }
        $data = $table->export($url, $page, $paged) + ['emptytext' => $emptytext];
        $html = $output->render_from_template('mod_missingphrase/report_table', $data);
        if ($paged && $total > report_table::PERPAGE) {
            $html .= $output->paging_bar($total, $page, report_table::PERPAGE, new moodle_url($url, $sort));
        }
        return $html;
    }

    /**
     * Download menus for a mode: the normal one and, where it applies, the anonymised one.
     *
     * @param renderer_base $output renderer
     * @param moodle_url $url page URL with every filter
     * @param array $sort sort() result
     * @param bool $anonymisedoption whether to offer the anonymised download too
     * @return string HTML
     */
    public static function download_menus(renderer_base $output, moodle_url $url, array $sort, bool $anonymisedoption): string {
        $base = new moodle_url($url->out_omit_querystring());
        $params = $url->params() + $sort;
        unset($params['anon']);
        $html = $output->download_dataformat_selector(self::str('report_download'), $base, 'download', $params);
        if ($anonymisedoption) {
            $html .= $output->download_dataformat_selector(
                self::str('report_downloadanonymised'),
                $base,
                'download',
                $params + ['anon' => 1]
            );
            $html .= \html_writer::tag('p', s(self::str('report_anonymisednote')), ['class' => 'text-muted small']);
        }
        return $html;
    }

    /**
     * Data for mod_missingphrase/report_filters: a GET form, so a filtered report can be bookmarked.
     *
     * @param report_data $data report data
     * @param moodle_url $url report URL with the mode (and userid in learner mode), without filters
     * @param bool $groupselect offer a course group choice (only when the activity has no group mode)
     * @return array
     */
    public static function filters(report_data $data, moodle_url $url, bool $groupselect): array {
        $filter = $data->get_filter();
        $instance = $data->get_instance();
        $hidden = [];
        foreach ($url->params() as $name => $value) {
            if (!in_array($name, ['from', 'to', 'questionid', 'qrevid', 'stype', 'scope', 'completion', 'fgroup'], true)) {
                $hidden[] = ['name' => $name, 'value' => $value];
            }
        }
        $choices = function (array $options, $selected): array {
            $list = [];
            foreach ($options as $value => $label) {
                $list[] = ['value' => $value, 'label' => $label, 'selected' => (string) $value === (string) $selected];
            }
            return $list;
        };
        $questionoptions = [0 => self::str('report_allquestions')];
        foreach (questions::get_questions((int) $instance->id, true) as $question) {
            $rev = questions::get_revision((int) $question->currentrevid, IGNORE_MISSING);
            $questionoptions[(int) $question->id] = $question->qid . ($rev ? ': ' . questions::display_name($rev) : '');
        }
        $revisionoptions = [];
        if ($filter->questionid) {
            $revisionoptions[0] = self::str('report_allrevisions');
            foreach (questions::get_revisions($filter->questionid) as $rev) {
                $revisionoptions[(int) $rev->id] = self::str('report_revisionn', (int) $rev->revnum);
            }
        }
        $groups = [];
        if ($groupselect) {
            $groups = [0 => self::str('report_allgroups')] + report_data::get_course_groups($instance, self::cm_of($data));
        }
        $completion = [];
        if ($data->completion_enabled()) {
            $options = [
                report_filter::COMPLETION_ANY => self::str('report_completionany'),
                report_filter::COMPLETION_COMPLETE => self::str('report_complete'),
                report_filter::COMPLETION_INCOMPLETE => self::str('report_notcomplete'),
            ];
            $completion = $choices($options, $filter->completion);
        }
        $typeoptions = [
            report_filter::TYPE_FULL => self::str('report_typefull'),
            report_filter::TYPE_REVISION => self::str('report_typerevision'),
            report_filter::TYPE_BOTH => self::str('report_typeboth'),
        ];
        $scopeoptions = [
            report_filter::SCOPE_FIRST => self::str('report_scopefirst'),
            report_filter::SCOPE_ALL => self::str('report_scopeall'),
            report_filter::SCOPE_LATEST => self::str('report_scopelatest'),
        ];
        return [
            'action' => $url->out_omit_querystring(),
            'hidden' => $hidden,
            'from' => $filter->fromdate,
            'to' => $filter->todate,
            'questions' => $choices($questionoptions, $filter->questionid),
            'hasrevisions' => !empty($revisionoptions),
            'revisions' => $choices($revisionoptions, $filter->qrevid),
            'sessiontypes' => $choices($typeoptions, $filter->sessiontype),
            'scopes' => $choices($scopeoptions, $filter->scope),
            'hascompletion' => !empty($completion),
            'completions' => $completion,
            'hasgroups' => count($groups) > 1,
            'groups' => $choices($groups, $filter->groupid),
            'clearurl' => $url->out(false),
            'active' => self::active_filters($data),
            'isactive' => $filter->is_active(),
        ];
    }

    /**
     * The course module behind report data.
     *
     * @param report_data $data report data
     * @return \cm_info|\stdClass
     */
    protected static function cm_of(report_data $data) {
        $instance = $data->get_instance();
        return get_coursemodule_from_instance('missingphrase', $instance->id, $instance->course, false, MUST_EXIST);
    }

    /**
     * Plain-text descriptions of the population and filters every percentage is based on.
     *
     * @param report_data $data report data
     * @return string[]
     */
    public static function active_filters(report_data $data): array {
        $filter = $data->get_filter();
        $list = [];
        $list[] = self::str('report_activetype', self::str('report_type' . $filter->sessiontype));
        if ($filter->sessiontype !== report_filter::TYPE_REVISION) {
            $list[] = self::str('report_activescope', self::str('report_scope' . $filter->scope));
        }
        if ($filter->fromdate !== '') {
            $list[] = self::str('report_activefrom', $filter->fromdate);
        }
        if ($filter->todate !== '') {
            $list[] = self::str('report_activeto', $filter->todate);
        }
        if ($filter->questionid) {
            $question = questions::get_question($filter->questionid, IGNORE_MISSING);
            $list[] = self::str('report_activequestion', $question ? $question->qid : (string) $filter->questionid);
        }
        if ($filter->qrevid) {
            $rev = questions::get_revision($filter->qrevid, IGNORE_MISSING);
            $list[] = self::str('report_activerevision', $rev ? (int) $rev->revnum : $filter->qrevid);
        }
        if ($data->get_groupid()) {
            $group = groups_get_group($data->get_groupid());
            $list[] = self::str('report_activegroup', $group ? format_string($group->name, true, ['escape' => false]) : '');
        }
        if ($filter->completion !== report_filter::COMPLETION_ANY && $data->completion_enabled()) {
            $state = $filter->completion === report_filter::COMPLETION_COMPLETE ? 'report_complete' : 'report_notcomplete';
            $list[] = self::str('report_activecompletion', self::str($state));
        }
        return $list;
    }

    /**
     * "n / d" text for a figure, or "no data".
     *
     * @param float|int $numerator numerator
     * @param float|int $denominator denominator
     * @return string
     */
    public static function fraction_text($numerator, $denominator): string {
        if (!$denominator) {
            return self::str('report_nodata');
        }
        return self::str('report_fraction', (object) ['n' => format_float($numerator, 0), 'd' => format_float($denominator, 0)]);
    }

    /**
     * A percentage as text ("no data" for null).
     *
     * @param float|null $percent percent
     * @param bool $signed show a plus sign for a positive change
     * @return string
     */
    public static function percent_text(?float $percent, bool $signed = false): string {
        if ($percent === null) {
            return self::str('report_nodata');
        }
        return ($signed && $percent > 0 ? '+' : '') . format_float($percent, 1) . '%';
    }

    /**
     * Data for mod_missingphrase/report_overview.
     *
     * @param array $overview report_data::overview()
     * @return array
     */
    public static function overview(array $overview): array {
        $n = $overview['learners'];
        $cards = [];
        $add = function (string $key, string $value, string $detail) use (&$cards): void {
            $cards[] = ['label' => self::str($key), 'value' => $value, 'detail' => $detail];
        };
        $add('report_eligible', (string) $n, self::str('report_eligibledesc'));
        $value = self::percent_text(report_data::percent($overview['started'], $n));
        $add('report_started', $value, self::fraction_text($overview['started'], $n));
        $add('report_notattempted', (string) $overview['notattempted'], self::fraction_text($overview['notattempted'], $n));
        if ($overview['completionenabled']) {
            $value = self::percent_text(report_data::percent($overview['complete'], $n));
            $add('report_completionrate', $value, self::fraction_text($overview['complete'], $n));
        } else {
            $add('report_completionrate', self::str('report_nodata'), self::str('report_completionnottracked'));
        }
        $detail = self::str('report_finishedn', $overview['fullfinished']);
        $add('report_fullsessions', (string) $overview['fullstarted'], $detail);
        $add('report_revisionsessions', (string) $overview['revisionsessions'], self::str('report_revisiondesc'));
        $parts = ['initial' => 'report_initialrecognition', 'latest' => 'report_latestrecognition',
            'scope' => 'report_sentenceaccuracy'];
        foreach ($parts as $part => $key) {
            $sum = $overview[$part];
            $value = self::percent_text(report_data::percent($sum['correct'], $sum['count']));
            $add($key, $value, self::fraction_text($sum['correct'], $sum['count']));
        }
        $sum = $overview['scope'];
        $value = self::percent_text(report_data::percent($sum['correctgaps'], $sum['gaps']));
        $add('report_gapaccuracy', $value, self::fraction_text($sum['correctgaps'], $sum['gaps']));
        if ($overview['graded']) {
            $grades = $overview['grades'];
            $value = $grades['mean'] === null ? self::str('report_nodata') : format_float($grades['mean'], 2);
            $a = (object) [
                'median' => $grades['median'] === null ? self::str('report_nodata') : format_float($grades['median'], 2),
                'max' => format_float($grades['max'], 2),
                'count' => $grades['count'],
            ];
            $detail = self::str('report_gradedetail', $a);
            $add('report_grademean', $value, $detail);
        }
        $improvement = $overview['improvement'];
        $a = (object) ['n' => $improvement['learners'], 'excluded' => $improvement['excluded']];
        $add('report_improvement', self::percent_text($improvement['change'], true), self::str('report_improvementdetail', $a));
        $notes = [];
        if ($overview['unfinishedorpartial']) {
            $notes[] = self::str('report_coveragenote', $overview['unfinishedorpartial']);
        }
        if ($overview['notattempted']) {
            $notes[] = self::str('report_notattemptednote', $overview['notattempted']);
        }
        return ['cards' => $cards, 'notes' => $notes, 'hasnotes' => !empty($notes)];
    }

    /**
     * Charts for the overview, built with core's chart API. Each comes with a table fallback from core.
     *
     * @param array $overview report_data::overview()
     * @param array $questions report_data::questions()
     * @return \core\chart_base[]
     */
    public static function overview_charts(array $overview, array $questions): array {
        $charts = [];
        if ($questions) {
            $chart = new \core\chart_bar();
            $chart->set_title(self::str('report_chartrecognition'));
            $labels = [];
            $first = [];
            $scope = [];
            foreach ($questions as $row) {
                $labels[] = $row['qid'] . ' r' . $row['revnum'];
                $first[] = $row['firstpct'] === null ? 0 : round($row['firstpct'], 1);
                $scope[] = $row['correctpct'] === null ? 0 : round($row['correctpct'], 1);
            }
            $chart->add_series(new \core\chart_series(self::str('report_initialrecognition'), $first));
            $chart->add_series(new \core\chart_series(self::str('report_sentenceaccuracy'), $scope));
            $chart->set_labels($labels);
            $chart->get_yaxis(0, true)->set_min(0);
            $chart->get_yaxis(0, true)->set_max(100);
            $charts[] = $chart;
        }
        $distribution = $overview['distribution'];
        $chart = new \core\chart_bar();
        $chart->set_title(self::str('report_chartcompletion'));
        $values = [$distribution['complete'], $distribution['startednotcomplete'], $distribution['notstarted']];
        $chart->add_series(new \core\chart_series(self::str('report_learners'), $values));
        $labels = [self::str('report_complete'), self::str('report_startednotcomplete'), self::str('report_notattempted')];
        $chart->set_labels($labels);
        $charts[] = $chart;
        $improvement = $overview['improvement'];
        if ($improvement['learners']) {
            $chart = new \core\chart_bar();
            $chart->set_title(self::str('report_chartimprovement', $improvement['learners']));
            $values = [round($improvement['first'], 1), round($improvement['latest'], 1)];
            $chart->add_series(new \core\chart_series(self::str('report_recognition'), $values));
            $chart->set_labels([self::str('report_firstattempt'), self::str('report_latestattempt')]);
            $chart->get_yaxis(0, true)->set_min(0);
            $chart->get_yaxis(0, true)->set_max(100);
            $charts[] = $chart;
        }
        return $charts;
    }

    /**
     * Data for mod_missingphrase/report_question.
     *
     * @param array $detail report_data::question_detail()
     * @param moodle_url $url report URL in question mode with the filters
     * @return array
     */
    public static function question(array $detail, moodle_url $url): array {
        $gaps = [];
        foreach ($detail['gaps'] as $gap) {
            $alternatives = [];
            foreach ($gap['alternatives'] as $alt) {
                $alternatives[] = ['text' => self::str('report_gapalternative', (object) $alt)];
            }
            $a = (object) ['gapid' => $gap['gapid'], 'label' => $gap['canonicallabel'], 'tileid' => $gap['canonicaltileid']];
            $gaps[] = [
                'number' => $gap['number'],
                'gapid' => $gap['gapid'],
                'text' => self::str('report_gapanswer', $a),
                'hasalternatives' => !empty($alternatives),
                'alternatives' => $alternatives,
            ];
        }
        $revisions = [];
        foreach ($detail['revisions'] as $rev) {
            $revisions[] = [
                'label' => self::str('report_revisionn', $rev['revnum']),
                'current' => $rev['current'],
                'active' => $rev['qrevid'] === $detail['qrevid'],
                'url' => (new moodle_url($url, ['qrev' => $rev['qrevid']]))->out(false),
            ];
        }
        $summary = $detail['summary'];
        $first = $detail['firstsummary'];
        return [
            'heading' => self::str('report_questionheading', (object) ['qid' => $detail['qid'], 'revnum' => $detail['revnum']]),
            'qid' => $detail['qid'],
            'revnum' => $detail['revnum'],
            'qrevid' => $detail['qrevid'],
            'title' => $detail['title'],
            'hastitle' => $detail['title'] !== '',
            'sentence' => $detail['sentence'],
            'model' => $detail['model'],
            'weight' => format_float($detail['weight'], 2, true, true),
            'gaps' => $gaps,
            'alts' => $detail['alts'],
            'hasalts' => !empty($detail['alts']),
            'revisions' => $revisions,
            'hasrevisions' => count($revisions) > 1,
            'submissions' => self::fraction_text($summary['correct'], $summary['count']),
            'accuracy' => self::percent_text(report_data::percent($summary['correct'], $summary['count'])),
            'gapaccuracy' => self::percent_text(report_data::percent($summary['correctgaps'], $summary['gaps'])),
            'firstaccuracy' => self::percent_text(report_data::percent($first['correct'], $first['count'])),
            'firstfraction' => self::fraction_text($first['correct'], $first['count']),
            'learners' => $summary['learners'],
        ];
    }

    /**
     * Data for mod_missingphrase/report_learner.
     *
     * @param array $detail report_data::learner_detail()
     * @param moodle_url $url report URL in learner mode with the filters
     * @param bool $candelete whether the viewer may delete sessions
     * @return array
     */
    public static function learner(array $detail, moodle_url $url, bool $candelete): array {
        $userid = (int) $detail['user']->id;
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $deleteurl = new moodle_url($url, ['action' => 'delete', 'userid' => $userid, 'sesskey' => sesskey()]);
        $sessions = [];
        foreach ($detail['sessions'] as $session) {
            $slots = [];
            foreach ($session['slots'] as $slot) {
                $gaps = [];
                foreach ($slot['gaps'] as $gap) {
                    $gaps[] = $gap + ['expectedtext' => self::str('report_expected', $gap['expectedlabel'])];
                }
                $slots[] = [
                    'number' => $slot['number'],
                    'qid' => $slot['qid'],
                    'revnum' => $slot['revnum'],
                    'submitted' => $slot['status'] === 'submitted',
                    'statuslabel' => self::str('report_slot' . $slot['status']),
                    'submittedsentence' => $slot['submittedsentence'],
                    'modelsentence' => $slot['modelsentence'],
                    'alternative' => $slot['matchedanswer'] !== '' && $slot['matchedanswer'] !== evaluator::CANONICAL
                        ? self::str('report_alternativeanswer', $slot['matchedanswer']) : '',
                    'fullycorrect' => $slot['fullycorrect'],
                    'gapscore' => self::fraction_text($slot['correctgaps'], $slot['totalgaps']),
                    'earned' => $slot['earned'] === null ? '' : format_float($slot['earned'], 2, true, true) . ' / ' .
                        format_float($slot['weight'], 2, true, true),
                    'timesubmitted' => $slot['timesubmitted'] ? userdate($slot['timesubmitted'], $format) : '',
                    'gaps' => $gaps,
                    'plays' => self::str('report_playsummary', (object) $slot['plays']),
                ];
            }
            $isfull = $session['sessiontype'] === session::TYPE_FULL;
            $sessions[] = [
                'id' => $session['id'],
                'typelabel' => self::str($isfull ? 'report_sessionfull' : 'report_sessionrevision', $session['attemptnum']),
                'statelabel' => self::str($session['finished'] ? 'report_statefinished' : 'report_stateinprogress'),
                'timestart' => userdate($session['timestart'], $format),
                'timefinish' => $session['timefinish'] ? userdate($session['timefinish'], $format) : '',
                'submitted' => $session['submitted'],
                'omitted' => $session['omitted'],
                'hasomitted' => $session['omitted'] > 0,
                'score' => $session['percent'] === null ? '' : self::percent_text($session['percent']),
                'plays' => self::str('report_playsummary', (object) $session['plays']),
                'slots' => $slots,
                'candelete' => $candelete,
                'deleteurl' => (new moodle_url($deleteurl, ['attemptid' => $session['id']]))->out(false),
            ];
        }
        return [
            'fullname' => fullname($detail['user']),
            'userid' => $userid,
            'sessions' => $sessions,
            'hassessions' => !empty($sessions),
            'candelete' => $candelete && !empty($sessions),
            'deleteallurl' => $deleteurl->out(false),
        ];
    }

    /**
     * Data for mod_missingphrase/report_definitions: the metric definitions of brief section 6e.
     *
     * @return array
     */
    public static function definitions(): array {
        $keys = ['submitted', 'firstexposure', 'sentence', 'gap', 'participation', 'completion', 'improvement', 'plays',
            'revision', 'classification'];
        $items = [];
        foreach ($keys as $key) {
            $items[] = ['term' => self::str('report_def' . $key), 'definition' => self::str('report_def' . $key . '_desc')];
        }
        return ['items' => $items];
    }
}
