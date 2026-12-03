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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests of the mapping evaluator (brief section 4c): whole and partial scoring, accepted alternatives, tie-break,
 * no mixing of references, repeated labels, classification and grade aggregation.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_missingphrase\local\evaluator
 */
#[CoversClass(evaluator::class)]
final class evaluator_test extends \advanced_testcase {
    /** @var string[] gaps of the brief's multi-gap example */
    const GAPS = ['g1', 'g2', 'g3'];
    /** @var array canonical answer of the brief's multi-gap example */
    const CANONICAL = ['g1' => 'haere', 'g2' => 'ki', 'g3' => 'toa'];

    /**
     * The brief's table: submitted order, correct gaps, whole-sentence fraction, partial fraction.
     *
     * @return array
     */
    public static function brief_table_provider(): array {
        return [
            'haere, ki, toa' => [['haere', 'ki', 'toa'], 3, 1.0, 1.0, evaluator::CLASS_CORRECT],
            'toa, ki, haere' => [['toa', 'ki', 'haere'], 1, 0.0, 1 / 3, evaluator::CLASS_WRONGORDER],
            'toa, haere, ki' => [['toa', 'haere', 'ki'], 0, 0.0, 0.0, evaluator::CLASS_WRONGORDER],
        ];
    }

    /**
     * The worked example of brief section 4c, both scoring rules.
     *
     * @param array $order submitted tiles for g1, g2, g3
     * @param int $correct expected correct gaps
     * @param float $whole expected whole-sentence fraction
     * @param float $partial expected partial fraction
     * @param string $class expected classification
     * @return void
     */
    #[DataProvider('brief_table_provider')]
    public function test_brief_table(array $order, int $correct, float $whole, float $partial, string $class): void {
        $submitted = array_combine(self::GAPS, $order);

        $result = evaluator::evaluate(self::GAPS, $submitted, self::CANONICAL, [], 1.0, instance_settings::SCORING_WHOLE);
        $this->assertSame($correct, $result['correctgaps']);
        $this->assertSame(3, $result['totalgaps']);
        $this->assertSame($correct === 3, $result['fullycorrect']);
        $this->assertEqualsWithDelta($whole, $result['fraction'], 1e-9);
        $this->assertEqualsWithDelta($whole, $result['earned'], 1e-9);
        $this->assertSame(evaluator::CANONICAL, $result['matchedanswer']);
        $this->assertSame($class, $result['classification']);

        $result = evaluator::evaluate(self::GAPS, $submitted, self::CANONICAL, [], 1.0, instance_settings::SCORING_PARTIAL);
        $this->assertSame($correct, $result['correctgaps']);
        $this->assertEqualsWithDelta($partial, $result['fraction'], 1e-9);
        $this->assertEqualsWithDelta($partial, $result['earned'], 1e-9);
        // Full precision is kept: a third is not rounded.
        if ($correct === 1) {
            $this->assertSame(1 / 3, $result['fraction']);
        }
    }

    public function test_weight_scales_earned_points(): void {
        $submitted = ['g1' => 'toa', 'g2' => 'ki', 'g3' => 'haere'];
        $result = evaluator::evaluate(self::GAPS, $submitted, self::CANONICAL, [], 3.0, instance_settings::SCORING_PARTIAL);
        $this->assertEqualsWithDelta(1.0, $result['earned'], 1e-9);
        $result = evaluator::evaluate(self::GAPS, self::CANONICAL, self::CANONICAL, [], 3.0, instance_settings::SCORING_WHOLE);
        $this->assertEqualsWithDelta(3.0, $result['earned'], 1e-9);
    }

    public function test_gap_results(): void {
        $submitted = ['g1' => 'toa', 'g2' => 'ki', 'g3' => 'haere'];
        $result = evaluator::evaluate(self::GAPS, $submitted, self::CANONICAL, [], 1.0, instance_settings::SCORING_WHOLE);
        $this->assertSame(self::GAPS, array_keys($result['gapresults']));
        $this->assertSame(
            ['gapid' => 'g1', 'tileid' => 'toa', 'expectedtileid' => 'haere', 'correct' => false],
            $result['gapresults']['g1']
        );
        $this->assertTrue($result['gapresults']['g2']['correct']);
        $this->assertSame(self::CANONICAL, $result['reference']);
    }

    public function test_alternative_best_match_is_chosen(): void {
        $gaps = ['g1', 'g2'];
        $canonical = ['g1' => 'a', 'g2' => 'b'];
        $alts = ['swap' => ['g1' => 'b', 'g2' => 'a']];
        $result = evaluator::evaluate($gaps, ['g1' => 'b', 'g2' => 'a'], $canonical, $alts, 1.0, instance_settings::SCORING_WHOLE);
        $this->assertTrue($result['fullycorrect']);
        $this->assertSame('swap', $result['matchedanswer']);
        $this->assertEqualsWithDelta(1.0, $result['earned'], 1e-9);
        $this->assertSame(evaluator::CLASS_CORRECT, $result['classification']);
    }

    public function test_tie_goes_to_canonical_then_authored_order(): void {
        $gaps = ['g1', 'g2', 'g3'];
        $canonical = ['g1' => 'a', 'g2' => 'b', 'g3' => 'c'];
        $alts = ['first' => ['g1' => 'a', 'g2' => 'c', 'g3' => 'b'], 'second' => ['g1' => 'c', 'g2' => 'b', 'g3' => 'a']];
        // One gap right against every reference: canonical wins.
        $result = evaluator::evaluate($gaps, ['g1' => 'a', 'g2' => 'x', 'g3' => 'y'], $canonical, $alts, 1.0, 1);
        $this->assertSame(1, $result['correctgaps']);
        $this->assertSame(evaluator::CANONICAL, $result['matchedanswer']);
        // Canonical 0, both alternatives 1: the first authored alternative wins.
        $result = evaluator::evaluate($gaps, ['g1' => 'c', 'g2' => 'x', 'g3' => 'b'], $canonical, $alts, 1.0, 1);
        $this->assertSame(1, $result['correctgaps']);
        $this->assertSame('first', $result['matchedanswer']);
        $result = evaluator::evaluate($gaps, ['g1' => 'x', 'g2' => 'y', 'g3' => 'z'], $canonical, $alts, 1.0, 1);
        $this->assertSame(0, $result['correctgaps']);
        $this->assertSame(evaluator::CANONICAL, $result['matchedanswer']);
    }

    public function test_fragments_of_references_are_never_mixed(): void {
        $gaps = ['g1', 'g2'];
        $canonical = ['g1' => 'a', 'g2' => 'b'];
        $alts = ['other' => ['g1' => 'c', 'g2' => 'd']];
        // Gap g1 from the canonical answer, g2 from the alternative: not an accepted sentence.
        $result = evaluator::evaluate($gaps, ['g1' => 'a', 'g2' => 'd'], $canonical, $alts, 1.0, instance_settings::SCORING_WHOLE);
        $this->assertFalse($result['fullycorrect']);
        $this->assertSame(1, $result['correctgaps']);
        $this->assertSame(0.0, $result['fraction']);
        $this->assertSame(evaluator::CANONICAL, $result['matchedanswer']);
        $this->assertFalse($result['gapresults']['g2']['correct']);
        $this->assertSame('b', $result['gapresults']['g2']['expectedtileid']);
    }

    public function test_repeated_labels_are_distinct_tile_ids(): void {
        // Sentence "Ka {g1} ... {g2} ... {g3}" needing "ki" twice: two tile instances ki1 and ki2 with the same label.
        $gaps = ['g1', 'g2', 'g3'];
        $canonical = ['g1' => 'ki1', 'g2' => 'te', 'g3' => 'ki2'];
        $result = evaluator::evaluate($gaps, $canonical, $canonical, [], 1.0, instance_settings::SCORING_WHOLE);
        $this->assertTrue($result['fullycorrect']);
        // By tile id alone the twins are different tiles.
        $swapped = ['g1' => 'ki2', 'g2' => 'te', 'g3' => 'ki1'];
        $result = evaluator::evaluate($gaps, $swapped, $canonical, [], 1.0, instance_settings::SCORING_PARTIAL);
        $this->assertSame(1, $result['correctgaps']);
        $this->assertSame(evaluator::CLASS_WRONGORDER, $result['classification']);
    }

    /**
     * Twins with an identical label cannot be told apart by the learner: placed either way round, the sentence is the
     * same, so it is correct. The equivalence (tileid => class) comes from questions::get_equivalent_tiles(); the
     * selected tile ids are still reported as chosen.
     *
     * Depends on the Lifecycle request "identical labels are interchangeable" (evaluator::evaluate() 7th argument).
     *
     * @return void
     */
    public function test_identical_labels_are_interchangeable(): void {
        $gaps = ['g1', 'g2', 'g3'];
        $canonical = ['g1' => 'ki1', 'g2' => 'te', 'g3' => 'ki2'];
        $equivalent = ['ki1' => 'ki1', 'ki2' => 'ki1', 'te' => 'te', 'toa' => 'toa'];
        $swapped = ['g1' => 'ki2', 'g2' => 'te', 'g3' => 'ki1'];
        $result = evaluator::evaluate($gaps, $swapped, $canonical, [], 1.0, instance_settings::SCORING_WHOLE, $equivalent);
        $this->assertTrue($result['fullycorrect']);
        $this->assertSame(3, $result['correctgaps']);
        $this->assertSame(evaluator::CLASS_CORRECT, $result['classification']);
        $this->assertSame('ki2', $result['gapresults']['g1']['tileid']);
        $this->assertTrue($result['gapresults']['g1']['correct']);
        // A different word is still wrong.
        $wrong = ['g1' => 'toa', 'g2' => 'te', 'g3' => 'ki1'];
        $result = evaluator::evaluate($gaps, $wrong, $canonical, [], 1.0, instance_settings::SCORING_WHOLE, $equivalent);
        $this->assertSame(2, $result['correctgaps']);
        $this->assertFalse($result['fullycorrect']);
        $this->assertSame(evaluator::CLASS_DISTRACTOR, $result['classification']);
    }

    public function test_classify(): void {
        $this->assertSame(evaluator::CLASS_CORRECT, evaluator::classify(self::GAPS, self::CANONICAL, self::CANONICAL));
        $this->assertSame(
            evaluator::CLASS_WRONGORDER,
            evaluator::classify(self::GAPS, ['g1' => 'ki', 'g2' => 'haere', 'g3' => 'toa'], self::CANONICAL)
        );
        // A distractor in place of a target tile.
        $this->assertSame(
            evaluator::CLASS_DISTRACTOR,
            evaluator::classify(self::GAPS, ['g1' => 'haere', 'g2' => 'ki', 'g3' => 'hongi'], self::CANONICAL)
        );
        // Single gap: a wrong tile is a distractor, never a wrong order.
        $this->assertSame(evaluator::CLASS_DISTRACTOR, evaluator::classify(['g1'], ['g1' => 'hongi'], ['g1' => 'toa']));
    }

    public function test_fraction(): void {
        $this->assertSame(0.0, evaluator::fraction(0, 0, instance_settings::SCORING_PARTIAL));
        $this->assertSame(1.0, evaluator::fraction(2, 2, instance_settings::SCORING_WHOLE));
        $this->assertSame(0.0, evaluator::fraction(1, 2, instance_settings::SCORING_WHOLE));
        $this->assertSame(0.5, evaluator::fraction(1, 2, instance_settings::SCORING_PARTIAL));
    }

    public function test_aggregate(): void {
        $fractions = [0.5, 1.0, 0.25];
        $this->assertSame(1.0, evaluator::aggregate($fractions, instance_settings::GRADE_HIGHEST));
        $this->assertSame(0.5, evaluator::aggregate($fractions, instance_settings::GRADE_FIRST));
        $this->assertSame(0.25, evaluator::aggregate($fractions, instance_settings::GRADE_LATEST));
        $this->assertEqualsWithDelta(1.75 / 3, evaluator::aggregate($fractions, instance_settings::GRADE_MEAN), 1e-9);
        foreach ([1, 2, 3, 4] as $method) {
            $this->assertNull(evaluator::aggregate([], $method));
        }
        // Keys do not matter, order does.
        $this->assertSame(0.25, evaluator::aggregate([7 => 0.5, 3 => 0.25], instance_settings::GRADE_LATEST));
    }
}
