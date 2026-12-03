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
 * Data generator for mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_missingphrase\local\instance_settings;
use mod_missingphrase\local\questions;

/**
 * Data generator for mod_missingphrase: instances and questions with recordings.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_missingphrase_generator extends testing_module_generator {
    /** @var string Bytes that pass the MP3 content check when the fixture file is missing (an ID3 header). */
    const MP3 = "ID3\x03\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00 test audio";

    /**
     * Create an instance with the built-in defaults unless given (ungraded, completion rule off).
     *
     * @param array|stdClass|null $record instance fields
     * @param array|null $options generator options
     * @return stdClass the instance record with cmid
     */
    public function create_instance($record = null, ?array $options = null) {
        $record = (array) ($record ?? []);
        $record += ['completionsubmitall' => 0];
        foreach (instance_settings::get_builtin_defaults() as $name => $value) {
            if (!isset($record[$name])) {
                $record[$name] = $value;
            }
        }
        return parent::create_instance($record, (array) $options);
    }

    /**
     * Content of a small playable MP3 (tests/fixtures/tiny.mp3: silent MPEG-1 Layer III frames).
     *
     * @return string
     */
    public function get_mp3(): string {
        global $CFG;
        $path = $CFG->dirroot . '/mod/missingphrase/tests/fixtures/tiny.mp3';
        return is_readable($path) ? file_get_contents($path) : self::MP3;
    }

    /**
     * Content of a small PNG (tests/fixtures/tiny.png).
     *
     * @return string
     */
    public function get_png(): string {
        global $CFG;
        return file_get_contents($CFG->dirroot . '/mod/missingphrase/tests/fixtures/tiny.png');
    }

    /**
     * Create a question with every recording, published unless told otherwise.
     *
     * Defaults to the brief's single-gap example "Ka haere au ki te {g1} ānaianei." with tiles hongi, toa and
     * g1 -> toa. Give 'sentence', 'tiles' (list of labels, or of [tileid, label]) and 'answer' (gapid => tileid, or
     * "g1:toa|g2:ki") for others.
     *
     * @param array $record missingphraseid (required), qid, title, sentence, tiles, answer, alts (answerid =>
     *     mapping), weight, status, noaudio (list of: prompt, full, tiles), hint, feedbackcorrect, feedbackincorrect,
     *     lang
     * @return stdClass the question record, with ->qrev (current revision) and ->tiles (tile rows in authored order,
     *     keyed by stable tile id)
     */
    public function create_question(array $record): stdClass {
        global $DB;
        $instance = $DB->get_record('missingphrase', ['id' => $record['missingphraseid']], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('missingphrase', $instance->id, $instance->course, false, MUST_EXIST);
        $context = context_module::instance($cm->id);
        $noaudio = (array) ($record['noaudio'] ?? []);
        $mp3 = $this->get_mp3();

        $tiles = [];
        foreach ((array) ($record['tiles'] ?? ['hongi', 'toa']) as $tile) {
            if (is_string($tile)) {
                $tile = ['tileid' => $tile, 'label' => $tile];
            } else if (array_is_list($tile)) {
                $tile = ['tileid' => $tile[0], 'label' => $tile[1]];
            }
            $tile['audio'] = in_array('tiles', $noaudio, true) ? null : ['string' => $mp3];
            $tiles[] = (object) $tile;
        }
        $answer = $record['answer'] ?? ['g1' => 'toa'];
        if (is_string($answer)) {
            $answer = self::parse_mapping($answer);
        }
        $alts = [];
        foreach ((array) ($record['alts'] ?? []) as $answerid => $mapping) {
            $alts[] = (object) [
                'answerid' => (string) $answerid,
                'answer' => is_string($mapping) ? self::parse_mapping($mapping) : $mapping,
                'fullaudio' => null,
            ];
        }
        $spec = (object) [
            'qid' => $record['qid'] ?? questions::next_qid((int) $instance->id),
            'title' => $record['title'] ?? '',
            'sentence' => $record['sentence'] ?? 'Ka haere au ki te {g1} ānaianei.',
            'instructions' => $record['instructions'] ?? '',
            'lang' => $record['lang'] ?? 'mi',
            'notes' => $record['notes'] ?? '',
            'hint' => $record['hint'] ?? '',
            'feedbackcorrect' => $record['feedbackcorrect'] ?? '',
            'feedbackincorrect' => $record['feedbackincorrect'] ?? '',
            'weight' => $record['weight'] ?? 1,
            'answer' => $answer,
            'tiles' => $tiles,
            'alts' => $alts,
            'promptaudio' => in_array('prompt', $noaudio, true) ? null : ['string' => $mp3],
            'fullaudio' => in_array('full', $noaudio, true) ? null : ['string' => $mp3],
            'status' => $record['status'] ?? questions::STATUS_PUBLISHED,
        ];
        $questionid = questions::save($context, $instance, $spec);
        $question = questions::get_question($questionid);
        $question->qrev = questions::get_revision((int) $question->currentrevid);
        $question->tiles = [];
        foreach (questions::get_tiles((int) $question->currentrevid) as $tile) {
            $question->tiles[$tile->tileid] = $tile;
        }
        return $question;
    }

    /**
     * Create a learner session through the real session API (start, submit in slot order, finish).
     *
     * Slots are answered in the session's (possibly shuffled) order; each slot's answer is looked up by question id.
     * A question with no answer given stops the run there: the session stays in progress unless finish is set, which
     * finishes it with the rest omitted.
     *
     * @param array $record missingphraseid, userid (required); answers (qid => "g1:toa|g2:ki", or the string form
     *     "001=g1:toa;002=g1:hongi"; the value "correct" submits the canonical answer); sessiontype (0 full, 1
     *     revision); finish (bool)
     * @return \mod_missingphrase\local\session
     */
    public function create_session(array $record): \mod_missingphrase\local\session {
        global $DB;
        $instance = $DB->get_record('missingphrase', ['id' => $record['missingphraseid']], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('missingphrase', $instance->id, $instance->course, false, MUST_EXIST);
        $answers = $record['answers'] ?? [];
        if (is_string($answers)) {
            $parsed = [];
            foreach (array_filter(array_map('trim', explode(';', $answers))) as $pair) {
                [$qid, $mapping] = array_map('trim', explode('=', $pair, 2) + [1 => '']);
                $parsed[$qid] = $mapping;
            }
            $answers = $parsed;
        }
        $session = \mod_missingphrase\local\session::start(
            $instance,
            $cm,
            (int) $record['userid'],
            (int) ($record['sessiontype'] ?? \mod_missingphrase\local\session::TYPE_FULL),
            true
        );
        foreach ($session->get_layout() as $slot => $item) {
            $question = questions::get_question((int) $item['questionid']);
            if (!array_key_exists($question->qid, $answers)) {
                break;
            }
            $qrev = questions::get_revision((int) $item['qrevid']);
            $mapping = $answers[$question->qid] === 'correct' ? questions::get_answer($qrev)
                : self::parse_mapping((string) $answers[$question->qid]);
            $rowids = [];
            foreach (questions::get_tiles((int) $qrev->id) as $tile) {
                $rowids[$tile->tileid] = (int) $tile->id;
            }
            $answer = [];
            foreach ($mapping as $gapid => $tileid) {
                $answer[$gapid] = $rowids[$tileid];
            }
            $session->submit($slot, $answer);
        }
        if (!empty($record['finish'])) {
            $session->finish();
        }
        return \mod_missingphrase\local\session::get($session->get_id());
    }

    /**
     * Parse "g1:toa|g2:ki" (or "g1:toa,g2:ki", for Behat tables) into [g1 => toa, g2 => ki].
     *
     * @param string $mapping mapping text
     * @return array
     */
    public static function parse_mapping(string $mapping): array {
        $result = [];
        foreach (array_filter(array_map('trim', preg_split('/[|,]/', $mapping))) as $pair) {
            [$gap, $tile] = array_map('trim', explode(':', $pair, 2) + [1 => '']);
            $result[$gap] = $tile;
        }
        return $result;
    }

    /**
     * The browser-side answer for a question: gapid => tile row id, from gapid => stable tile id.
     *
     * @param stdClass $question a create_question() result
     * @param array|string $mapping gapid => stable tileid, or "g1:toa|g2:ki"
     * @return array
     */
    public function answer_for(stdClass $question, $mapping): array {
        if (is_string($mapping)) {
            $mapping = self::parse_mapping($mapping);
        }
        $answer = [];
        foreach ($mapping as $gapid => $tileid) {
            $answer[$gapid] = (int) $question->tiles[$tileid]->id;
        }
        return $answer;
    }
}
