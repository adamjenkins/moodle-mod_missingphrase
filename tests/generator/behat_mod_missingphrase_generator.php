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
 * Behat data generator for mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Behat data generator for mod_missingphrase.
 *
 * Usage:
 *     And the following "mod_missingphrase > questions" exist:
 *       | activity | qid | sentence                          | tiles          | answer               |
 *       | MP1      | 001 | Ka haere au ki te {g1} ānaianei.  | hongi,toa      | g1:toa               |
 *       | MP1      | 002 | Ka {g1} au {g2} te {g3} ānaianei. | toa,haere,ki   | g1:haere,g2:ki,g3:toa |
 *     And the following "mod_missingphrase > sessions" exist:
 *       | activity | user     | answers                      | finish |
 *       | MP1      | student1 | 001=g1:toa;002=g1:toa,g2:ki,g3:haere | 1 |
 *
 * "activity" is the activity's idnumber or name. Question columns: qid, title, sentence, tiles (comma-separated
 * labels, which are also the tile ids), answer ("g1:toa,g2:ki"), alts ("a2=g1:x,g2:y;a3=..."), weight,
 * status (0 draft, 1 published), hint, noaudio (comma-separated: prompt, full, tiles).
 *
 * @package    mod_missingphrase
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_mod_missingphrase_generator extends behat_generator_base {
    /**
     * Entities this generator can create.
     *
     * @return array
     */
    protected function get_creatable_entities(): array {
        return [
            'questions' => [
                'singular' => 'question',
                'datagenerator' => 'question',
                'required' => ['activity'],
                'switchids' => ['activity' => 'missingphraseid'],
            ],
            'sessions' => [
                'singular' => 'session',
                'datagenerator' => 'session',
                'required' => ['activity', 'user'],
                'switchids' => ['activity' => 'missingphraseid', 'user' => 'userid'],
            ],
        ];
    }

    /**
     * Instance id of an activity from its idnumber or name.
     *
     * @param string $identifier idnumber or name
     * @return int missingphrase id
     */
    protected function get_activity_id(string $identifier): int {
        $cm = $this->get_cm_by_activity_name('missingphrase', $identifier);
        return (int) $cm->instance;
    }

    /**
     * Turn the Behat columns into create_question() fields.
     *
     * @param array $data row data
     * @return array
     */
    protected function preprocess_question(array $data): array {
        if (isset($data['tiles']) && is_string($data['tiles'])) {
            $data['tiles'] = array_values(array_filter(array_map('trim', explode(',', $data['tiles'])), 'strlen'));
        }
        if (isset($data['noaudio']) && is_string($data['noaudio'])) {
            $data['noaudio'] = array_values(array_filter(array_map('trim', explode(',', $data['noaudio'])), 'strlen'));
        }
        if (isset($data['alts']) && is_string($data['alts'])) {
            $alts = [];
            foreach (array_filter(array_map('trim', explode(';', $data['alts']))) as $pair) {
                [$answerid, $mapping] = array_map('trim', explode('=', $pair, 2) + [1 => '']);
                $alts[$answerid] = $mapping;
            }
            $data['alts'] = $alts;
        }
        return $data;
    }

    /**
     * Turn the Behat columns into create_session() fields.
     *
     * @param array $data row data
     * @return array
     */
    protected function preprocess_session(array $data): array {
        $data['finish'] = !empty($data['finish']);
        $data['sessiontype'] = (int) ($data['sessiontype'] ?? 0);
        return $data;
    }
}
