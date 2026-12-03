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
 * Evaluation of a submitted gap-to-tile mapping. Pure functions, no database.
 *
 * Rules (brief sections 4c and 6c):
 * - The submission is compared with each complete accepted mapping (the canonical one first, then the alternatives in
 *   their authored order). The reference with the most correctly placed gaps is used; a tie goes to the earlier
 *   reference (canonical before alternatives), so the result is deterministic. Fragments of different mappings are
 *   never combined.
 * - Whole-sentence scoring: weight when every gap matches the chosen reference, else 0.
 * - Partial scoring: weight x correctly placed gaps / total gaps. Full precision is kept; round only for display.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class evaluator {
    /** @var string Name of the canonical reference in results and stored responses. */
    const CANONICAL = 'canonical';

    /** @var string Classification: every gap correct. */
    const CLASS_CORRECT = 'correct';
    /** @var string Classification: the right set of tiles, in the wrong order. */
    const CLASS_WRONGORDER = 'wrongorder';
    /** @var string Classification: at least one target tile missing, replaced by a distractor or another tile. */
    const CLASS_DISTRACTOR = 'distractor';

    /**
     * Evaluate a submission.
     *
     * @param string[] $gaps gap ids in sentence order
     * @param array $submitted gapid => stable tileid (every gap must be present; the caller validates)
     * @param array $canonical gapid => tileid, the canonical answer
     * @param array $alternatives answerid => (gapid => tileid), alternative accepted answers in authored order
     * @param float $weight question weight
     * @param int $scoring instance_settings::SCORING_*
     * @param array $equivalent tileid => class key: tiles with the same label are interchangeable (a repeated word)
     * @return array keys correctgaps, totalgaps, fullycorrect, fraction, earned, matchedanswer, reference,
     *     gapresults (gapid => [gapid, tileid, expectedtileid, correct]) and classification
     */
    public static function evaluate(
        array $gaps,
        array $submitted,
        array $canonical,
        array $alternatives,
        float $weight,
        int $scoring,
        array $equivalent = []
    ): array {
        $references = [self::CANONICAL => $canonical] + $alternatives;
        $best = null;
        $bestcount = -1;
        foreach ($references as $name => $reference) {
            $count = self::count_correct($gaps, $submitted, $reference, $equivalent);
            if ($count > $bestcount) {
                $best = (string) $name;
                $bestcount = $count;
            }
        }
        $reference = $references[$best];
        $total = count($gaps);
        $gapresults = [];
        foreach ($gaps as $gapid) {
            $selected = isset($submitted[$gapid]) ? (string) $submitted[$gapid] : null;
            $expected = isset($reference[$gapid]) ? (string) $reference[$gapid] : null;
            $gapresults[$gapid] = [
                'gapid' => (string) $gapid,
                'tileid' => $selected,
                'expectedtileid' => $expected,
                'correct' => $selected !== null && $expected !== null
                    && ($equivalent[$selected] ?? $selected) === ($equivalent[$expected] ?? $expected),
            ];
        }
        $fully = $total > 0 && $bestcount === $total;
        $fraction = self::fraction($bestcount, $total, $scoring);
        return [
            'correctgaps' => $bestcount,
            'totalgaps' => $total,
            'fullycorrect' => $fully,
            'fraction' => $fraction,
            'earned' => $weight * $fraction,
            'matchedanswer' => $best,
            'reference' => $reference,
            'gapresults' => $gapresults,
            'classification' => self::classify($gaps, $submitted, $reference, $equivalent),
        ];
    }

    /**
     * Number of gaps whose submitted tile equals the reference tile.
     *
     * @param string[] $gaps gap ids
     * @param array $submitted gapid => tileid
     * @param array $reference gapid => tileid
     * @param array $equivalent tileid => class key (see evaluate())
     * @return int
     */
    public static function count_correct(array $gaps, array $submitted, array $reference, array $equivalent = []): int {
        $count = 0;
        foreach ($gaps as $gapid) {
            if (!isset($submitted[$gapid], $reference[$gapid])) {
                continue;
            }
            $selected = (string) $submitted[$gapid];
            $expected = (string) $reference[$gapid];
            if (($equivalent[$selected] ?? $selected) === ($equivalent[$expected] ?? $expected)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Fraction of the weight earned.
     *
     * @param int $correct correctly placed gaps
     * @param int $total total gaps
     * @param int $scoring instance_settings::SCORING_*
     * @return float 0..1
     */
    public static function fraction(int $correct, int $total, int $scoring): float {
        if ($total <= 0) {
            return 0.0;
        }
        if ($scoring === instance_settings::SCORING_PARTIAL) {
            return $correct / $total;
        }
        return $correct === $total ? 1.0 : 0.0;
    }

    /**
     * Descriptive classification of a committed mapping against its reference (not a guess at intent).
     *
     * @param string[] $gaps gap ids
     * @param array $submitted gapid => tileid
     * @param array $reference gapid => tileid
     * @param array $equivalent tileid => class key (see evaluate())
     * @return string CLASS_* constant
     */
    public static function classify(array $gaps, array $submitted, array $reference, array $equivalent = []): string {
        if (self::count_correct($gaps, $submitted, $reference, $equivalent) === count($gaps)) {
            return self::CLASS_CORRECT;
        }
        $chosen = [];
        $wanted = [];
        foreach ($gaps as $gapid) {
            $selected = (string) ($submitted[$gapid] ?? '');
            $expected = (string) ($reference[$gapid] ?? '');
            $chosen[] = (string) ($equivalent[$selected] ?? $selected);
            $wanted[] = (string) ($equivalent[$expected] ?? $expected);
        }
        sort($chosen);
        sort($wanted);
        return $chosen === $wanted ? self::CLASS_WRONGORDER : self::CLASS_DISTRACTOR;
    }

    /**
     * Aggregate completed full-attempt percentages into one grade fraction.
     *
     * @param float[] $fractions attempt fractions (sumearned / sumweight) in attempt order (oldest first)
     * @param int $method instance_settings::GRADE_*
     * @return float|null null when there is no completed attempt
     */
    public static function aggregate(array $fractions, int $method): ?float {
        $fractions = array_values($fractions);
        if (!$fractions) {
            return null;
        }
        switch ($method) {
            case instance_settings::GRADE_FIRST:
                return (float) $fractions[0];
            case instance_settings::GRADE_LATEST:
                return (float) $fractions[count($fractions) - 1];
            case instance_settings::GRADE_MEAN:
                return array_sum($fractions) / count($fractions);
            case instance_settings::GRADE_HIGHEST:
            default:
                return (float) max($fractions);
        }
    }
}
