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

use mod_missingphrase\local\importer;
use mod_missingphrase\local\questions;
use moodle_url;
use renderer_base;

/**
 * Import review screen (template mod_missingphrase/import_review).
 *
 * Per question: the id, state (new, update, conflict), the status it will be saved with (draft or published, from
 * the package's status column, the file-name match and the Publish box), the sentence with its gaps, the explicit
 * gap-to-tile mapping, the tiles with players, the incomplete and complete recordings, the reconstructed model sentence,
 * and row-specific errors, warnings and remaining problems. File-name matched questions get inputs for the sentence,
 * tile labels and mapping. Recordings are served from the teacher's own stage draft area (draftfile.php). Text is
 * plain; the template escapes it.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_review implements \renderable, \templatable {
    /** @var int course module id */
    protected $cmid;
    /** @var int stage draft item id (0 when the package was refused) */
    protected $stageid;
    /** @var string importer::MODE_* */
    protected $mode;
    /** @var array plan after importer::check_plan() */
    protected $plan;
    /** @var string plan hash */
    protected $hash;
    /** @var array files refused while staging: list of [name, code] */
    protected $rejected;
    /** @var bool publish questions without problems */
    protected $publish;
    /** @var int number of non-archived questions in the activity */
    protected $existing;

    /**
     * Constructor.
     *
     * @param int $cmid course module id
     * @param int $stageid stage draft item id, 0 when nothing was staged
     * @param string $mode importer::MODE_APPEND or MODE_REPLACE
     * @param array $plan plan after importer::check_plan()
     * @param string $hash importer::plan_hash() of the plan before choices
     * @param array $rejected rejected files from importer::stage()
     * @param bool $publish whether the publish box is ticked
     * @param int $existing questions the activity has now
     */
    public function __construct(
        int $cmid,
        int $stageid,
        string $mode,
        array $plan,
        string $hash,
        array $rejected,
        bool $publish,
        int $existing
    ) {
        $this->cmid = $cmid;
        $this->stageid = $stageid;
        $this->mode = $mode;
        $this->plan = $plan;
        $this->hash = $hash;
        $this->rejected = $rejected;
        $this->publish = $publish;
        $this->existing = $existing;
    }

    /**
     * Template context.
     *
     * @param renderer_base $output renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $files = importer::get_staged_files($this->stageid);
        $url = function (?string $relpath) use ($files): string {
            if ($relpath === null || !isset($files[$relpath])) {
                return '';
            }
            $file = $files[$relpath];
            return moodle_url::make_draftfile_url($this->stageid, $file->get_filepath(), $file->get_filename())->out(false);
        };
        $texts = fn(array $messages) => array_map(fn($m) => ['text' => importer::message_text($m)], $messages);

        $items = [];
        $counts = ['new' => 0, 'update' => 0, 'conflict' => 0];
        $editable = false;
        foreach ($this->plan['items'] as $i => $item) {
            $number = $i + 1;
            $state = $item['state'] ?? 'new';
            $counts[$state] = ($counts[$state] ?? 0) + 1;
            $editable = $editable || $item['editable'];
            $parsed = questions::parse_sentence($item['sentence']);
            $labels = [];
            foreach ($item['tiles'] as $tile) {
                $labels[$tile['tileid']] = $tile['label'] !== '' ? $tile['label'] : $tile['tileid'];
            }
            $segments = [];
            $gapnumber = 0;
            foreach ($parsed['segments'] as $segment) {
                if ($segment['type'] === 'gap') {
                    $gapnumber++;
                    $segments[] = ['isgap' => true, 'number' => $gapnumber, 'gapid' => $segment['gapid'], 'text' => ''];
                } else {
                    $segments[] = ['isgap' => false, 'number' => 0, 'gapid' => '', 'text' => $segment['text']];
                }
            }
            $answered = array_values($item['answer']);
            $tiles = [];
            foreach ($item['tiles'] as $t => $tile) {
                $tiles[] = [
                    'index' => $t,
                    'itemindex' => $i,
                    'tileid' => $tile['tileid'],
                    'label' => $tile['label'],
                    'notes' => $tile['notes'],
                    'audiourl' => $url($tile['audio']),
                    'filename' => $tile['audio'] !== null ? basename($tile['audio']) : '',
                    'inanswer' => in_array($tile['tileid'], $answered, true),
                    'playlabel' => get_string('importplaytile', 'mod_missingphrase', (object) [
                        'qid' => $item['qid'],
                        'tile' => $labels[$tile['tileid']] ?? $tile['tileid'],
                    ]),
                ];
            }
            $gaps = [];
            foreach ($parsed['gaps'] as $g => $gapid) {
                $tileid = $item['answer'][$gapid] ?? null;
                $options = [[
                    'value' => -1,
                    'label' => get_string('importnotile', 'mod_missingphrase'),
                    'selected' => $tileid === null,
                ]];
                foreach ($item['tiles'] as $t => $tile) {
                    $options[] = [
                        'value' => $t,
                        'label' => $tile['label'] !== '' ? $tile['label'] . ' (' . $tile['tileid'] . ')' : $tile['tileid'],
                        'selected' => $tileid === $tile['tileid'],
                    ];
                }
                $gaps[] = [
                    'number' => $g + 1,
                    'gapid' => $gapid,
                    'itemindex' => $i,
                    'hastile' => $tileid !== null,
                    'tileid' => (string) $tileid,
                    'tilelabel' => $tileid !== null ? ($labels[$tileid] ?? $tileid) : '',
                    'options' => $options,
                ];
            }
            $alts = [];
            foreach ($item['alts'] as $alt) {
                $alts[] = [
                    'answerid' => $alt['answerid'],
                    'sentence' => questions::fill_sentence($item['sentence'], $alt['answer'], $labels),
                    'audiourl' => $url($alt['fullaudio']),
                ];
            }
            $problems = questions::problem_messages($item['problems'] ?? []);
            // The status the question gets, given the package's status column and the Publish box (importer::apply()).
            $pkgstatus = $item['status'] ?? null;
            $isdraft = $item['editable'] || $pkgstatus === questions::STATUS_DRAFT;
            if ($item['editable']) {
                $outcome = get_string('importoutcome_filenames', 'mod_missingphrase');
            } else if ($pkgstatus === questions::STATUS_DRAFT) {
                $outcome = get_string('importoutcome_draft', 'mod_missingphrase');
            } else if ($problems) {
                $outcome = get_string('importoutcome_problems', 'mod_missingphrase');
            } else {
                $outcome = get_string('importoutcome_publish', 'mod_missingphrase');
            }
            $items[] = [
                'index' => $i,
                'number' => $number,
                'qid' => $item['qid'],
                'title' => $item['title'],
                'lang' => $item['lang'],
                'line' => (int) $item['line'],
                'statenew' => $state === 'new',
                'stateupdate' => $state === 'update',
                'stateconflict' => $state === 'conflict',
                'statusdraft' => $isdraft,
                'statuspublished' => !$isdraft && $pkgstatus === questions::STATUS_PUBLISHED,
                'outcome' => $state === 'conflict' || !empty($item['errors']) ? '' : $outcome,
                'editable' => (bool) $item['editable'],
                'sentence' => $item['sentence'],
                'segments' => $segments,
                'hassentence' => $item['sentence'] !== '',
                'gaps' => $gaps,
                'hasgaps' => !empty($gaps),
                'tiles' => $tiles,
                'hastiles' => !empty($tiles),
                'prompturl' => $url($item['promptaudio']),
                'promptname' => $item['promptaudio'] !== null ? basename($item['promptaudio']) : '',
                'fullurl' => $url($item['fullaudio']),
                'fullname' => $item['fullaudio'] !== null ? basename($item['fullaudio']) : '',
                'modelsentence' => questions::fill_sentence($item['sentence'], $item['answer'], $labels),
                'alts' => $alts,
                'hasalts' => !empty($alts),
                'errors' => $texts($item['errors']),
                'haserrors' => !empty($item['errors']),
                'warnings' => $texts($item['warnings']),
                'haswarnings' => !empty($item['warnings']),
                'problems' => array_map(fn($p) => ['text' => $p], $problems),
                'hasproblems' => !empty($problems),
            ];
        }

        $replace = $this->mode === importer::MODE_REPLACE;
        $total = count($items);
        $blocked = !empty($this->plan['blocked']) || $this->stageid <= 0;
        $ismanifest = $this->plan['source'] === importer::SOURCE_MANIFEST;
        $source = '';
        if ($ismanifest) {
            $source = get_string('importsourcemanifest', 'mod_missingphrase');
        } else if ($this->plan['source'] === importer::SOURCE_FILENAMES) {
            $source = get_string('importsourcefilenames', 'mod_missingphrase');
        }
        return [
            'cmid' => $this->cmid,
            'actionurl' => (new moodle_url('/mod/missingphrase/import.php'))->out(false),
            'backurl' => (new moodle_url('/mod/missingphrase/import.php', ['id' => $this->cmid]))->out(false),
            'sesskey' => sesskey(),
            'stageid' => $this->stageid,
            'hasstage' => $this->stageid > 0,
            'mode' => $this->mode,
            'planhash' => $this->hash,
            'source' => $source,
            'ismanifest' => $ismanifest,
            'iseditable' => $editable,
            'modetext' => $replace
                ? get_string('importreplacewarning', 'mod_missingphrase', $this->existing)
                : get_string('importappendnote', 'mod_missingphrase', $this->existing),
            'replace' => $replace && $this->existing > 0,
            'summary' => get_string('importsummary', 'mod_missingphrase', (object) $counts),
            'hasitems' => !empty($items),
            'items' => $items,
            'total' => $total,
            'publish' => $this->publish,
            'blocked' => $blocked,
            'canconfirm' => !$blocked && $total > 0,
            'confirmlabel' => get_string('importconfirm', 'mod_missingphrase', $total),
            'errors' => $texts($this->plan['errors']),
            'haserrors' => !empty($this->plan['errors']),
            'warnings' => $texts($this->plan['warnings']),
            'haswarnings' => !empty($this->plan['warnings']),
            'unused' => array_map(fn($name) => ['name' => $name], $this->plan['unused']),
            'hasunused' => !empty($this->plan['unused']),
            'rejected' => array_map(
                fn($r) => ['name' => $r['name'], 'reason' => get_string($r['code'], 'mod_missingphrase')],
                $this->rejected
            ),
            'hasrejected' => !empty($this->rejected),
        ];
    }
}
