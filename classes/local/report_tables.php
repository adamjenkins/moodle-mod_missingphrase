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

use moodle_url;

/**
 * The report tables (screen and download) built from report_data. Stable ids (question id, qid, revision number and
 * id, gap id, tile id, user id) are in every download; the anonymised learners download has none of the identifying
 * fields.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_tables {
    /** @var report_data figures */
    protected $data;

    /**
     * Constructor.
     *
     * @param report_data $data figures
     */
    public function __construct(report_data $data) {
        $this->data = $data;
    }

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
     * The overview figures as a table: metric, value, numerator, denominator.
     *
     * @param array $overview report_data::overview()
     * @return report_table
     */
    public function overview(array $overview): report_table {
        $table = new report_table(self::str('report_overview'), false);
        $table->column('metric', self::str('report_metric'))
            ->column('value', self::str('report_value'), true)
            ->column('numerator', self::str('report_numerator'), true)
            ->column('denominator', self::str('report_denominator'), true);
        $n = $overview['learners'];
        $add = function (string $key, $value, $numerator = null, $denominator = null) use ($table): void {
            $table->add_row([
                'metric' => report_table::cell(self::str($key)),
                'value' => $value,
                'numerator' => report_table::number($numerator),
                'denominator' => report_table::number($denominator),
            ]);
        };
        $add('report_eligible', report_table::number($n));
        $add('report_started', report_table::percent(report_data::percent($overview['started'], $n)), $overview['started'], $n);
        $add('report_notattempted', report_table::number($overview['notattempted']), $overview['notattempted'], $n);
        if ($overview['completionenabled']) {
            $rate = report_table::percent(report_data::percent($overview['complete'], $n));
            $add('report_completionrate', $rate, $overview['complete'], $n);
        } else {
            $add('report_completionrate', report_table::cell(self::str('report_completionnottracked')));
        }
        $add('report_fullstarted', report_table::number($overview['fullstarted']));
        $add('report_fullfinished', report_table::number($overview['fullfinished']));
        $add('report_revisionsessions', report_table::number($overview['revisionsessions']));
        $parts = ['initial' => 'report_initialrecognition', 'latest' => 'report_latestrecognition',
            'scope' => 'report_sentenceaccuracy'];
        foreach ($parts as $part => $key) {
            $sum = $overview[$part];
            $value = report_table::percent(report_data::percent($sum['correct'], $sum['count']));
            $add($key, $value, $sum['correct'], $sum['count']);
        }
        $sum = $overview['scope'];
        $value = report_table::percent(report_data::percent($sum['correctgaps'], $sum['gaps']));
        $add('report_gapaccuracy', $value, $sum['correctgaps'], $sum['gaps']);
        if ($overview['graded']) {
            $grades = $overview['grades'];
            $add('report_grademean', report_table::number($grades['mean'], 2), $grades['count'], $n);
            $add('report_grademedian', report_table::number($grades['median'], 2), $grades['count'], $n);
            $add('report_grademax', report_table::number($grades['max'], 2));
        }
        $improvement = $overview['improvement'];
        $value = report_table::percent($improvement['change'], false, true);
        $add('report_improvement', $value, $improvement['learners'], $improvement['learners'] + $improvement['excluded']);
        return $table;
    }

    /**
     * One row per question revision (6b).
     *
     * @param moodle_url|null $questionurl report URL in question mode, to add qrev to for the drill-down, null for none
     * @return report_table
     */
    public function questions(?moodle_url $questionurl = null): report_table {
        $table = new report_table(self::str('report_questions'));
        $table->column('qid', self::str('report_qid'))
            ->column('questionid', self::str('report_questionid'), true, 'download')
            ->column('revnum', self::str('report_revision'), true)
            ->column('qrevid', self::str('report_revisionid'), true, 'download')
            ->column('status', self::str('report_status'))
            ->column('sentence', self::str('report_sentencetemplate'))
            ->column('model', self::str('report_modelsentence'))
            ->column('gapcount', self::str('report_gapcount'), true)
            ->column('weight', self::str('report_weight'), true)
            ->column('learners', self::str('report_learnerssubmitted'), true)
            ->column('participation', self::str('report_participation'), true)
            ->column('submissions', self::str('report_submissions'), true)
            ->column('correct', self::str('report_correct'), true)
            ->column('incorrect', self::str('report_incorrect'), true)
            ->column('correctpct', self::str('report_sentenceaccuracy'), true)
            ->column('firstcount', self::str('report_firstsubmissions'), true)
            ->column('firstpct', self::str('report_initialrecognition'), true)
            ->column('gappct', self::str('report_gapaccuracy'), true)
            ->column('avgearned', self::str('report_avgearned'), true)
            ->column('avgweight', self::str('report_avgavailable'), true)
            ->column('promptplays', self::str('report_promptplays'), true)
            ->column('fullplays', self::str('report_fullplays'), true)
            ->column('tileplays', self::str('report_tileplays'), true);
        foreach ($this->data->questions() as $row) {
            $status = $row['archived'] ? 'report_statusarchived' : ($row['current'] ? 'report_statuscurrent' : 'report_statusold');
            $extra = $questionurl ? ['url' => self::question_link($questionurl, $row)] : [];
            $table->add_row([
                'qid' => report_table::cell($row['qid'], null, $extra),
                'questionid' => report_table::number($row['questionid']),
                'revnum' => report_table::number($row['revnum']),
                'qrevid' => report_table::number($row['qrevid']),
                'status' => report_table::cell(self::str($status)),
                'sentence' => report_table::cell($row['sentence']),
                'model' => report_table::cell($row['model']),
                'gapcount' => report_table::number($row['gapcount']),
                'weight' => report_table::number($row['weight'], 2),
                'learners' => report_table::number($row['learners']),
                'participation' => report_table::percent($row['participation']),
                'submissions' => report_table::number($row['submissions']),
                'correct' => report_table::number($row['correct']),
                'incorrect' => report_table::number($row['incorrect']),
                'correctpct' => report_table::percent($row['correctpct'], true),
                'firstcount' => report_table::number($row['firstcount']),
                'firstpct' => report_table::percent($row['firstpct'], true),
                'gappct' => report_table::percent($row['gappct']),
                'avgearned' => report_table::number($row['avgearned'], 2),
                'avgweight' => report_table::number($row['avgweight'], 2),
                'promptplays' => report_table::number($row['plays']['prompt']),
                'fullplays' => report_table::number($row['plays']['full']),
                'tileplays' => report_table::number($row['plays']['tile']),
            ]);
        }
        return $table;
    }

    /**
     * One row per question revision, gap and selected tile (6c).
     *
     * @param int|null $qrevid one revision, or null for all
     * @param moodle_url|null $questionurl report URL for the drill-down link, null for none
     * @return report_table
     */
    public function gaps(?int $qrevid = null, ?moodle_url $questionurl = null): report_table {
        $table = new report_table(self::str('report_gaps'));
        $table->column('qid', self::str('report_qid'))
            ->column('questionid', self::str('report_questionid'), true, 'download')
            ->column('revnum', self::str('report_revision'), true)
            ->column('qrevid', self::str('report_revisionid'), true, 'download')
            ->column('gapid', self::str('report_gap'))
            ->column('context', self::str('report_gapcontext'))
            ->column('tileid', self::str('report_tileid'))
            ->column('label', self::str('report_selectedtile'))
            ->column('accepted', self::str('report_accepted'))
            ->column('selections', self::str('report_selections'), true)
            ->column('selectionpct', self::str('report_selectionpct'), true)
            ->column('correct', self::str('report_correct'), true)
            ->column('incorrect', self::str('report_incorrect'), true)
            ->column('first', self::str('report_phasefirst'), true)
            ->column('later', self::str('report_phaselater'), true)
            ->column('revision', self::str('report_phaserevision'), true)
            ->column('outcome', self::str('report_outcome'));
        foreach ($this->data->gap_options($qrevid) as $row) {
            $accepted = [];
            if ($row['canonical']) {
                $accepted[] = self::str('report_canonicalreference');
            }
            foreach ($row['alternatives'] as $answerid) {
                $accepted[] = self::str('report_alternativeanswer', $answerid);
            }
            $extra = $questionurl ? ['url' => self::question_link($questionurl, $row)] : [];
            $table->add_row([
                'qid' => report_table::cell($row['qid'], null, $extra),
                'questionid' => report_table::number($row['questionid']),
                'revnum' => report_table::number($row['revnum']),
                'qrevid' => report_table::number($row['qrevid']),
                'gapid' => report_table::cell($row['gapid'], $row['gapnumber']),
                'context' => report_table::cell($row['context']),
                'tileid' => report_table::cell($row['tileid']),
                'label' => report_table::cell($row['label']),
                'accepted' => report_table::cell(implode(', ', $accepted)),
                'selections' => report_table::number($row['selections']),
                'selectionpct' => report_table::percent($row['selectionpct'], true),
                'correct' => report_table::number($row['correct']),
                'incorrect' => report_table::number($row['incorrect']),
                'first' => report_table::number($row['first']),
                'later' => report_table::number($row['later']),
                'revision' => report_table::number($row['revision']),
                'outcome' => report_table::cell(self::str('report_outcome' . $row['outcome'])),
            ]);
        }
        return $table;
    }

    /**
     * Confusion table of one revision: one row per gap, one column per tile (selections in scope).
     *
     * @param array $detail report_data::question_detail()
     * @return report_table
     */
    public function confusion(array $detail): report_table {
        $table = new report_table(self::str('report_confusion'), false);
        $table->column('gap', self::str('report_gap'));
        $i = 0;
        $keys = [];
        foreach ($detail['tiles'] as $tileid => $label) {
            $keys[(string) $tileid] = 't' . $i++;
            $table->column($keys[(string) $tileid], $label . ' (' . $tileid . ')', true);
        }
        $expected = [];
        foreach ($detail['gaps'] as $gap) {
            $expected[$gap['gapid']] = $gap['canonicaltileid'];
        }
        foreach ($detail['confusion'] as $gapid => $counts) {
            $expectedlabel = $detail['tiles'][$expected[$gapid] ?? ''] ?? '';
            $cells = ['gap' => report_table::cell($gapid . ' (' . self::str('report_expected', $expectedlabel) . ')')];
            foreach ($keys as $tileid => $key) {
                $cells[$key] = report_table::number($counts[$tileid] ?? 0);
            }
            $table->add_row($cells);
        }
        return $table;
    }

    /**
     * Descriptive classification of committed mappings of one revision by phase.
     *
     * @param array $detail report_data::question_detail()
     * @return report_table
     */
    public function classes(array $detail): report_table {
        $table = new report_table(self::str('report_classification'), false);
        $table->column('phase', self::str('report_phase'))
            ->column(evaluator::CLASS_CORRECT, self::str('report_classcorrect'), true)
            ->column(evaluator::CLASS_WRONGORDER, self::str('report_classwrongorder'), true)
            ->column(evaluator::CLASS_DISTRACTOR, self::str('report_classdistractor'), true);
        foreach ($detail['classes'] as $phase => $counts) {
            $cells = ['phase' => report_table::cell(self::str('report_phase' . $phase))];
            foreach ($counts as $class => $count) {
                $cells[$class] = report_table::number($count);
            }
            $table->add_row($cells);
        }
        return $table;
    }

    /**
     * Most common incorrect reconstructions of one revision.
     *
     * @param array $detail report_data::question_detail()
     * @return report_table
     */
    public function incorrect(array $detail): report_table {
        $table = new report_table(self::str('report_commonincorrect'), false);
        $table->column('sentence', self::str('report_reconstruction'))
            ->column('count', self::str('report_frequency'), true)
            ->column('percent', self::str('report_ofincorrect'), true);
        foreach ($detail['incorrect'] as $item) {
            $table->add_row([
                'sentence' => report_table::cell($item['sentence']),
                'count' => report_table::number($item['count']),
                'percent' => report_table::percent($item['percent'], true),
            ]);
        }
        return $table;
    }

    /**
     * Pseudonyms for an anonymised export: L001, L002... in an order set by a hash of each user id with a random salt
     * made for this export, so the numbers are stable within the file and say nothing about the order of user ids.
     *
     * @param int[] $userids user ids
     * @param string|null $salt salt (tests); a new random one by default
     * @return array userid => pseudonym, in pseudonym order
     */
    public static function pseudonyms(array $userids, ?string $salt = null): array {
        $salt = $salt ?? random_string(32);
        $hashes = [];
        foreach ($userids as $userid) {
            $hashes[(int) $userid] = hash('sha256', $salt . ':' . (int) $userid);
        }
        asort($hashes, SORT_STRING);
        $result = [];
        $i = 0;
        $width = max(3, strlen((string) count($hashes)));
        foreach (array_keys($hashes) as $userid) {
            $result[$userid] = 'L' . str_pad((string) ++$i, $width, '0', STR_PAD_LEFT);
        }
        return $result;
    }

    /**
     * One row per eligible learner (6d), learners with no sessions included.
     *
     * @param moodle_url|null $learnerurl report URL to add userid to for the drill-down, null for none
     * @param bool $anonymised no names, emails, usernames, user ids or groups; pseudonyms; dates as days
     * @return report_table
     */
    public function learners(?moodle_url $learnerurl = null, bool $anonymised = false): report_table {
        $table = new report_table(self::str('report_learners'));
        if ($anonymised) {
            $table->column('pseudonym', self::str('report_pseudonym'));
        } else {
            $table->column('fullname', get_string('fullname'))
                ->column('userid', self::str('report_userid'), true)
                ->column('groups', get_string('groups'));
        }
        $table->column('status', self::str('report_status'))
            ->column('completion', self::str('report_completion'))
            ->column('overridden', self::str('report_overridden'))
            ->column('completiondate', self::str('report_completiondate'))
            ->column('fullsessions', self::str('report_fullsessions'), true)
            ->column('revisionsessions', self::str('report_revisionsessions'), true)
            ->column('questionssubmitted', self::str('report_questionssubmitted'), true)
            ->column('submissions', self::str('report_submissions'), true)
            ->column('sentencepct', self::str('report_sentenceaccuracy'), true)
            ->column('gappct', self::str('report_gapaccuracy'), true)
            ->column('firstpct', self::str('report_firstresult'), true)
            ->column('latestpct', self::str('report_latestresult'), true);
        $graded = instance_settings::is_graded($this->data_instance());
        if ($graded) {
            $table->column('grade', get_string('gradenoun'), true);
        }
        $table->column('lastactivity', self::str('report_lastactivity'));

        $rows = $this->data->learners();
        $pseudonyms = [];
        if ($anonymised) {
            $pseudonyms = self::pseudonyms(array_column($rows, 'userid'));
            $order = array_flip(array_keys($pseudonyms));
            usort($rows, fn($a, $b) => $order[$a['userid']] <=> $order[$b['userid']]);
        }
        $yes = get_string('yes');
        $no = get_string('no');
        foreach ($rows as $row) {
            $cells = [];
            if ($anonymised) {
                $cells['pseudonym'] = report_table::cell($pseudonyms[$row['userid']]);
            } else {
                $extra = $learnerurl ? ['url' => (new moodle_url($learnerurl, ['userid' => $row['userid']]))->out(false)] : [];
                $cells['fullname'] = report_table::cell(fullname($row['user']), null, $extra);
                $cells['userid'] = report_table::number($row['userid']);
                $cells['groups'] = report_table::cell(implode(', ', $row['groups']));
            }
            if ($row['completionstate'] === null) {
                $completion = self::str('report_completionnottracked');
            } else {
                $completion = self::str($row['complete'] ? 'report_complete' : 'report_notcomplete');
            }
            $cells += [
                'status' => report_table::cell(self::str($row['attempted'] ? 'report_attempted' : 'report_notattempted')),
                'completion' => report_table::cell($completion),
                'overridden' => report_table::cell($row['completionstate'] === null ? '' : ($row['overridden'] ? $yes : $no)),
                'completiondate' => report_table::date((int) $row['completiondate'], $anonymised),
                'fullsessions' => report_table::number($row['fullsessions']),
                'revisionsessions' => report_table::number($row['revisionsessions']),
                'questionssubmitted' => report_table::number($row['questionssubmitted']),
                'submissions' => report_table::number($row['submissions']),
                'sentencepct' => report_table::percent($row['sentencepct']),
                'gappct' => report_table::percent($row['gappct']),
                'firstpct' => self::result_cell($row['firstpct'], $row['firstomitted']),
                'latestpct' => self::result_cell($row['latestpct'], $row['latestomitted']),
                'lastactivity' => report_table::date((int) $row['lastactivity'], $anonymised),
            ];
            if ($graded) {
                $cells['grade'] = report_table::number($row['grade'], 2);
            }
            $table->add_row($cells);
        }
        return $table;
    }

    /**
     * A full-session result cell, labelled when the session has omitted questions.
     *
     * @param float|null $percent result in percent, null when none
     * @param int $omitted omitted questions
     * @return array
     */
    protected static function result_cell(?float $percent, int $omitted): array {
        $cell = report_table::percent($percent);
        if ($percent !== null && $omitted > 0) {
            $cell['text'] = self::str('report_withomissions', (object) ['result' => $cell['text'], 'omitted' => $omitted]);
        }
        return $cell;
    }

    /**
     * Link to the question drill-down of a row.
     *
     * @param moodle_url $questionurl report URL in question mode
     * @param array $row row with qrevid
     * @return string
     */
    protected static function question_link(moodle_url $questionurl, array $row): string {
        $params = ['qrev' => $row['qrevid']];
        return (new moodle_url($questionurl, $params))->out(false);
    }

    /**
     * The activity record behind the data.
     *
     * @return \stdClass
     */
    protected function data_instance(): \stdClass {
        return $this->data->get_instance();
    }
}
