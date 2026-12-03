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
 * Behat steps for mod_missingphrase's player.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

use Behat\Mink\Element\NodeElement;
use Behat\Mink\Exception\ExpectationException;

/**
 * Behat steps for the Missing Phrase player.
 *
 * Core steps cannot tell a tile from a filled gap that shows the same word (both are buttons with that text), so
 * these steps address tiles and gaps by their role and number.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_mod_missingphrase extends behat_base {
    /**
     * Tap a tile's main surface (play it and place it in the active gap).
     *
     * @When I choose the tile :label in the missing phrase player
     * @param string $label the tile's word or phrase
     */
    public function i_choose_the_tile(string $label): void {
        $this->find_tile($label)->click();
        $this->wait_for_pending_js();
    }

    /**
     * Focus a tile's main surface and press Enter, as a keyboard user would.
     *
     * @When I choose the tile :label in the missing phrase player with the keyboard
     * @param string $label the tile's word or phrase
     */
    public function i_choose_the_tile_with_the_keyboard(string $label): void {
        $this->press_enter_on($this->find_tile($label));
    }

    /**
     * Tap a gap to make it the target of the next tile.
     *
     * @When I select gap :number in the missing phrase player
     * @param int $number gap number (1-based)
     */
    public function i_select_gap(int $number): void {
        $this->find_gap($number)->click();
        $this->wait_for_pending_js();
    }

    /**
     * Press the clear control of a filled gap.
     *
     * @When I clear gap :number in the missing phrase player
     * @param int $number gap number (1-based)
     */
    public function i_clear_gap(int $number): void {
        $css = '.missingphrase-gap-clear[data-gapid="' . $this->gapid($number) . '"]';
        $this->find_visible($css, "the clear button of gap $number")->click();
        $this->wait_for_pending_js();
    }

    /**
     * Focus a player button by its data-action and press Enter.
     *
     * @When I press the missing phrase :action button with the keyboard
     * @param string $action data-action of the button (startsession, submit, next, previous, undo, reset...)
     */
    public function i_press_the_button_with_the_keyboard(string $action): void {
        $button = $this->find_visible('[data-action="' . $this->escape_attribute($action) . '"]', "the \"$action\" button");
        $this->press_enter_on($button);
    }

    /**
     * Check the word shown in a gap.
     *
     * @Then gap :number in the missing phrase player should contain :label
     * @param int $number gap number (1-based)
     * @param string $label expected word
     */
    public function gap_should_contain(int $number, string $label): void {
        $actual = $this->gap_text($number);
        if ($actual !== $label) {
            throw new ExpectationException("Gap $number shows \"$actual\", not \"$label\"", $this->getSession());
        }
    }

    /**
     * Check that a gap is empty.
     *
     * @Then gap :number in the missing phrase player should be empty
     * @param int $number gap number (1-based)
     */
    public function gap_should_be_empty(int $number): void {
        $actual = $this->gap_text($number);
        if ($actual !== '') {
            throw new ExpectationException("Gap $number shows \"$actual\", not nothing", $this->getSession());
        }
    }

    /**
     * Check a gap's mark after submission.
     *
     * @Then gap :number in the missing phrase player should be marked :state
     * @param int $number gap number (1-based)
     * @param string $state correct or incorrect
     */
    public function gap_should_be_marked(int $number, string $state): void {
        $gap = $this->find_gap($number);
        if (!$gap->hasClass('missingphrase-gap-' . $state)) {
            throw new ExpectationException("Gap $number is not marked $state", $this->getSession());
        }
    }

    /**
     * The main button of the visible tile with a label.
     *
     * @param string $label label
     * @return NodeElement
     */
    protected function find_tile(string $label): NodeElement {
        behat_base::require_javascript_in_session($this->getSession());
        foreach ($this->find_all('css', '[data-region="mod-missingphrase-player"] .missingphrase-tile-main') as $node) {
            $text = $node->find('css', '.missingphrase-tile-label');
            if ($node->isVisible() && $text && trim($text->getText()) === $label) {
                return $node;
            }
        }
        throw new ExpectationException("Could not find the tile \"$label\"", $this->getSession());
    }

    /**
     * The visible gap button with a number.
     *
     * @param int $number gap number (1-based)
     * @return NodeElement
     */
    protected function find_gap(int $number): NodeElement {
        return $this->find_visible('.missingphrase-gap[data-number="' . $number . '"]', "gap $number");
    }

    /**
     * The gap id of a gap number.
     *
     * @param int $number gap number (1-based)
     * @return string
     */
    protected function gapid(int $number): string {
        return $this->escape_attribute((string) $this->find_gap($number)->getAttribute('data-gapid'));
    }

    /**
     * The word shown in a gap.
     *
     * @param int $number gap number (1-based)
     * @return string
     */
    protected function gap_text(int $number): string {
        $text = $this->find_gap($number)->find('css', '[data-region="gaptext"]');
        return $text ? trim($text->getText()) : '';
    }

    /**
     * The first visible element matching a CSS selector inside a visible player.
     *
     * @param string $css CSS selector, relative to the player root
     * @param string $description for the error message
     * @return NodeElement
     */
    protected function find_visible(string $css, string $description): NodeElement {
        behat_base::require_javascript_in_session($this->getSession());
        foreach ($this->find_all('css', '[data-region="mod-missingphrase-player"]') as $player) {
            if (!$player->isVisible()) {
                continue;
            }
            foreach ($player->findAll('css', $css) as $node) {
                if ($node->isVisible()) {
                    return $node;
                }
            }
        }
        throw new ExpectationException("Could not find $description in the Missing Phrase player", $this->getSession());
    }

    /**
     * Give an element the keyboard focus and press Enter.
     *
     * @param NodeElement $node the element
     * @return void
     */
    protected function press_enter_on(NodeElement $node): void {
        $node->focus();
        behat_base::type_keys($this->getSession(), [behat_keys::ENTER]);
        $this->wait_for_pending_js();
    }

    /**
     * Escape a value for a CSS attribute selector in double quotes.
     *
     * @param string $value raw value
     * @return string
     */
    protected function escape_attribute(string $value): string {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }
}
