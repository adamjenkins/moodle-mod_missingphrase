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

/**
 * The report filters (brief section 6e): dates, group, question and revision, session type, attempt scope and
 * completion state. Read from the URL, so a filtered report can be bookmarked, and applied to every mode and download.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_filter {
    /** @var string Session type filter: full attempts only (the default). */
    const TYPE_FULL = 'full';
    /** @var string Session type filter: targeted revision sessions only. */
    const TYPE_REVISION = 'revision';
    /** @var string Session type filter: both. */
    const TYPE_BOTH = 'both';

    /** @var string Attempt scope: first full-session exposure of each learner, question and revision (the default). */
    const SCOPE_FIRST = 'first';
    /** @var string Attempt scope: every full attempt. */
    const SCOPE_ALL = 'all';
    /** @var string Attempt scope: each learner's latest full attempt. */
    const SCOPE_LATEST = 'latest';

    /** @var string Completion filter: any learner. */
    const COMPLETION_ANY = 'any';
    /** @var string Completion filter: learners whose activity completion is complete. */
    const COMPLETION_COMPLETE = 'complete';
    /** @var string Completion filter: learners whose activity completion is not complete. */
    const COMPLETION_INCOMPLETE = 'incomplete';

    /** @var string first day (YYYY-MM-DD, the viewer's time zone), '' = no limit */
    public $fromdate = '';
    /** @var string last day, included (YYYY-MM-DD), '' = no limit */
    public $todate = '';
    /** @var int question id, 0 = all */
    public $questionid = 0;
    /** @var int revision id, 0 = all revisions of the question(s) */
    public $qrevid = 0;
    /** @var string TYPE_* */
    public $sessiontype = self::TYPE_FULL;
    /** @var string SCOPE_* (applies to full-attempt responses only) */
    public $scope = self::SCOPE_FIRST;
    /** @var string COMPLETION_* */
    public $completion = self::COMPLETION_ANY;
    /** @var int course group chosen in the filter form when the activity has no group mode, 0 = everyone */
    public $groupid = 0;

    /**
     * Read the filters of this request. Unknown values fall back to the defaults.
     *
     * @return self
     */
    public static function from_request(): self {
        $filter = new self();
        $filter->fromdate = self::clean_date(optional_param('from', '', PARAM_RAW_TRIMMED));
        $filter->todate = self::clean_date(optional_param('to', '', PARAM_RAW_TRIMMED));
        $filter->questionid = max(0, optional_param('questionid', 0, PARAM_INT));
        $filter->qrevid = max(0, optional_param('qrevid', 0, PARAM_INT));
        $filter->set_choices(
            optional_param('stype', self::TYPE_FULL, PARAM_ALPHA),
            optional_param('scope', self::SCOPE_FIRST, PARAM_ALPHA),
            optional_param('completion', self::COMPLETION_ANY, PARAM_ALPHA)
        );
        $filter->groupid = max(0, optional_param('fgroup', 0, PARAM_INT));
        return $filter;
    }

    /**
     * Set the choice filters, keeping the defaults for unknown values.
     *
     * @param string $sessiontype TYPE_*
     * @param string $scope SCOPE_*
     * @param string $completion COMPLETION_*
     * @return self
     */
    public function set_choices(string $sessiontype, string $scope, string $completion): self {
        $this->sessiontype = in_array($sessiontype, [self::TYPE_FULL, self::TYPE_REVISION, self::TYPE_BOTH], true)
            ? $sessiontype : self::TYPE_FULL;
        $this->scope = in_array($scope, [self::SCOPE_FIRST, self::SCOPE_ALL, self::SCOPE_LATEST], true)
            ? $scope : self::SCOPE_FIRST;
        $this->completion = in_array(
            $completion,
            [self::COMPLETION_ANY, self::COMPLETION_COMPLETE, self::COMPLETION_INCOMPLETE],
            true
        ) ? $completion : self::COMPLETION_ANY;
        return $this;
    }

    /**
     * A date parameter when it is a real YYYY-MM-DD date, else ''.
     *
     * @param string $value parameter value
     * @return string
     */
    public static function clean_date(string $value): string {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }
        return $value;
    }

    /**
     * Start of the first day as a timestamp, 0 when not set.
     *
     * @return int
     */
    public function get_from(): int {
        return $this->fromdate === '' ? 0 : self::day_start($this->fromdate);
    }

    /**
     * Start of the day after the last day as a timestamp (exclusive end), 0 when not set. A day may be 23 or 25 hours.
     *
     * @return int
     */
    public function get_to(): int {
        if ($this->todate === '') {
            return 0;
        }
        $start = new \DateTimeImmutable('@' . self::day_start($this->todate));
        return $start->setTimezone(\core_date::get_user_timezone_object())->modify('+1 day')->getTimestamp();
    }

    /**
     * Midnight at the start of a day in the viewer's time zone.
     *
     * @param string $date YYYY-MM-DD
     * @return int timestamp
     */
    protected static function day_start(string $date): int {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, \core_date::get_user_timezone_object());
        return $day ? $day->getTimestamp() : 0;
    }

    /**
     * Whether a time is inside the date range.
     *
     * @param int $time timestamp
     * @return bool
     */
    public function in_range(int $time): bool {
        $from = $this->get_from();
        $to = $this->get_to();
        return (!$from || $time >= $from) && (!$to || $time < $to);
    }

    /**
     * Session types (session::TYPE_*) the filter selects.
     *
     * @return int[]
     */
    public function get_types(): array {
        switch ($this->sessiontype) {
            case self::TYPE_REVISION:
                return [session::TYPE_REVISION];
            case self::TYPE_BOTH:
                return [session::TYPE_FULL, session::TYPE_REVISION];
            default:
                return [session::TYPE_FULL];
        }
    }

    /**
     * URL parameters of the filters that differ from the defaults.
     *
     * @return array
     */
    public function get_params(): array {
        $params = [
            'from' => $this->fromdate,
            'to' => $this->todate,
            'questionid' => $this->questionid,
            'qrevid' => $this->qrevid,
            'stype' => $this->sessiontype === self::TYPE_FULL ? '' : $this->sessiontype,
            'scope' => $this->scope === self::SCOPE_FIRST ? '' : $this->scope,
            'completion' => $this->completion === self::COMPLETION_ANY ? '' : $this->completion,
            'fgroup' => $this->groupid,
        ];
        return array_filter($params, fn($value) => $value !== '' && $value !== 0);
    }

    /**
     * Whether any filter differs from the defaults.
     *
     * @return bool
     */
    public function is_active(): bool {
        return (bool) $this->get_params();
    }
}
