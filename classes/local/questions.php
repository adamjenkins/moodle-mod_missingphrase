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

use context_module;
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Questions, their immutable revisions, tiles and accepted answers.
 *
 * A question has a stable teacher-facing id (qid) and a current revision. A revision is replaced on save until a learner
 * session includes it ({@see self::mark_in_use()}); after that, saving creates a new revision and the old one stays
 * unchanged for the sessions, responses and reports that refer to it.
 *
 * Content is described by a "spec" (stdClass), used by the edit form, the importer, the exporter, the generator and
 * duplication: see {@see self::save()}.
 *
 * Callers check mod/missingphrase:managequestions before any write.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class questions {
    /** @var int Draft: not offered to learners. */
    const STATUS_DRAFT = 0;
    /** @var int Published: offered to learners when it has no problems. */
    const STATUS_PUBLISHED = 1;
    /** @var int Archived: deleted by a teacher but kept because learner data refers to it. */
    const STATUS_ARCHIVED = 2;

    /** @var string Safe character set for question, tile, gap and answer ids. */
    const ID_PATTERN = '/^[A-Za-z0-9_-]{1,30}$/';

    /**
     * Whether a string is a valid question/tile/gap/answer id.
     *
     * @param string $id id
     * @return bool
     */
    public static function is_valid_id(string $id): bool {
        return (bool) preg_match(self::ID_PATTERN, $id);
    }

    /**
     * Clean a single-line plain-text field: no HTML, no control characters, trimmed. Unicode (macrons) is kept.
     *
     * @param mixed $value raw value
     * @return string
     */
    public static function clean_line($value): string {
        $value = clean_param((string) $value, PARAM_TEXT);
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
        return trim((string) $value);
    }

    /**
     * Clean a multi-line plain-text field: no HTML, trimmed, line breaks kept.
     *
     * @param mixed $value raw value
     * @return string
     */
    public static function clean_multiline($value): string {
        $value = str_replace(["\r\n", "\r"], "\n", (string) $value);
        $value = clean_param($value, PARAM_TEXT);
        $value = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $value);
        return trim((string) $value);
    }

    /**
     * Clean a language code ("mi", "en_us"), or ''.
     *
     * @param mixed $lang raw value
     * @return string
     */
    public static function clean_lang($lang): string {
        $lang = clean_param((string) $lang, PARAM_ALPHANUMEXT);
        return \core_text::substr($lang, 0, 30);
    }

    // Sentence templates.

    /**
     * Split a sentence template into text and gap segments.
     *
     * Placeholders are {gapid}; gap ids follow ID_PATTERN and must be unique. A brace pair holding anything else is
     * reported as an error. A lone "{" or "}" is plain text.
     *
     * @param string $sentence template
     * @return array keys segments (list of [type => text|gap, text|gapid]), gaps (ids in order) and errors
     *     (list of [code, a])
     */
    public static function parse_sentence(string $sentence): array {
        $segments = [];
        $gaps = [];
        $errors = [];
        $offset = 0;
        if (preg_match_all('/\{([^{}]*)\}/u', $sentence, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $i => $match) {
                [$whole, $pos] = $match;
                $gapid = $matches[1][$i][0];
                if ($pos > $offset) {
                    $segments[] = ['type' => 'text', 'text' => substr($sentence, $offset, $pos - $offset)];
                }
                $offset = $pos + strlen($whole);
                if (!self::is_valid_id($gapid)) {
                    $errors[] = ['code' => 'problem_badgapid', 'a' => $gapid];
                    $segments[] = ['type' => 'text', 'text' => $whole];
                    continue;
                }
                if (in_array($gapid, $gaps, true)) {
                    $errors[] = ['code' => 'problem_duplicategap', 'a' => $gapid];
                    $segments[] = ['type' => 'text', 'text' => $whole];
                    continue;
                }
                $gaps[] = $gapid;
                $segments[] = ['type' => 'gap', 'gapid' => $gapid];
            }
        }
        if ($offset < strlen($sentence)) {
            $segments[] = ['type' => 'text', 'text' => substr($sentence, $offset)];
        }
        return ['segments' => $segments, 'gaps' => $gaps, 'errors' => $errors];
    }

    /**
     * The sentence with each gap filled by a tile label (plain text). A gap with no tile shows "___".
     *
     * @param string $sentence template
     * @param array $mapping gapid => stable tileid
     * @param array $labels stable tileid => label
     * @return string
     */
    public static function fill_sentence(string $sentence, array $mapping, array $labels): string {
        $out = '';
        foreach (self::parse_sentence($sentence)['segments'] as $segment) {
            if ($segment['type'] === 'text') {
                $out .= $segment['text'];
            } else {
                $tileid = $mapping[$segment['gapid']] ?? null;
                $out .= ($tileid !== null && isset($labels[$tileid])) ? $labels[$tileid] : '___';
            }
        }
        return $out;
    }

    // Reading.

    /**
     * Questions of an activity in display order (archived ones only when asked).
     *
     * @param int $instanceid missingphrase id
     * @param bool $includearchived include archived questions
     * @return stdClass[] keyed by id
     */
    public static function get_questions(int $instanceid, bool $includearchived = false): array {
        global $DB;
        $where = 'missingphraseid = ?';
        $params = [$instanceid];
        if (!$includearchived) {
            $where .= ' AND status <> ?';
            $params[] = self::STATUS_ARCHIVED;
        }
        return $DB->get_records_select('missingphrase_question', $where, $params, 'sortorder ASC, id ASC');
    }

    /**
     * A question.
     *
     * @param int $questionid id
     * @param int $strictness MUST_EXIST or IGNORE_MISSING
     * @return stdClass|false
     */
    public static function get_question(int $questionid, int $strictness = MUST_EXIST) {
        global $DB;
        return $DB->get_record('missingphrase_question', ['id' => $questionid], '*', $strictness);
    }

    /**
     * A question by its teacher-facing id.
     *
     * @param int $instanceid missingphrase id
     * @param string $qid question id
     * @return stdClass|null
     */
    public static function get_question_by_qid(int $instanceid, string $qid): ?stdClass {
        global $DB;
        return $DB->get_record('missingphrase_question', ['missingphraseid' => $instanceid, 'qid' => $qid]) ?: null;
    }

    /**
     * A revision.
     *
     * @param int $qrevid id
     * @param int $strictness MUST_EXIST or IGNORE_MISSING
     * @return stdClass|false
     */
    public static function get_revision(int $qrevid, int $strictness = MUST_EXIST) {
        global $DB;
        return $DB->get_record('missingphrase_qrev', ['id' => $qrevid], '*', $strictness);
    }

    /**
     * All revisions of a question, oldest first.
     *
     * @param int $questionid question id
     * @return stdClass[] keyed by id
     */
    public static function get_revisions(int $questionid): array {
        global $DB;
        return $DB->get_records('missingphrase_qrev', ['questionid' => $questionid], 'revnum ASC');
    }

    /**
     * Tiles of a revision in authored order.
     *
     * @param int $qrevid revision id
     * @return stdClass[] keyed by row id
     */
    public static function get_tiles(int $qrevid): array {
        global $DB;
        return $DB->get_records('missingphrase_tile', ['qrevid' => $qrevid], 'sortorder ASC, id ASC');
    }

    /**
     * Alternative accepted answers of a revision in authored order.
     *
     * @param int $qrevid revision id
     * @return stdClass[] keyed by row id
     */
    public static function get_alts(int $qrevid): array {
        global $DB;
        return $DB->get_records('missingphrase_alt', ['qrevid' => $qrevid], 'sortorder ASC, id ASC');
    }

    /**
     * Decode a stored JSON value.
     *
     * @param string|null $json JSON
     * @return array
     */
    public static function decode(?string $json): array {
        if ($json === null || $json === '') {
            return [];
        }
        $value = json_decode($json, true);
        return is_array($value) ? $value : [];
    }

    /**
     * Gap ids of a revision in sentence order.
     *
     * @param stdClass $qrev revision
     * @return string[]
     */
    public static function get_gaps(stdClass $qrev): array {
        return array_map('strval', self::decode($qrev->gaps));
    }

    /**
     * Canonical answer of a revision.
     *
     * @param stdClass $qrev revision
     * @return array gapid => stable tileid
     */
    public static function get_answer(stdClass $qrev): array {
        return array_map('strval', self::decode($qrev->answer));
    }

    /**
     * Alternative answers of a revision for the evaluator.
     *
     * @param int $qrevid revision id
     * @return array answerid => (gapid => tileid), in authored order
     */
    public static function get_alt_answers(int $qrevid): array {
        $answers = [];
        foreach (self::get_alts($qrevid) as $alt) {
            $answers[$alt->answerid] = array_map('strval', self::decode($alt->answer));
        }
        return $answers;
    }

    /**
     * Tile labels of a revision by stable tile id.
     *
     * @param int $qrevid revision id
     * @return array tileid => label
     */
    public static function get_labels(int $qrevid): array {
        $labels = [];
        foreach (self::get_tiles($qrevid) as $tile) {
            $labels[$tile->tileid] = $tile->label;
        }
        return $labels;
    }

    /**
     * The canonical model sentence of a revision (plain text).
     *
     * @param stdClass $qrev revision
     * @return string
     */
    public static function model_sentence(stdClass $qrev): string {
        return self::fill_sentence((string) $qrev->sentence, self::get_answer($qrev), self::get_labels((int) $qrev->id));
    }

    /**
     * A short teacher-facing label for a question: title, else the sentence template.
     *
     * @param stdClass $qrev revision
     * @return string plain text
     */
    public static function display_name(stdClass $qrev): string {
        $title = trim((string) $qrev->title);
        return $title !== '' ? $title : shorten_text((string) $qrev->sentence, 80);
    }

    // Specs.

    /**
     * Build the spec of a revision (what save() takes), with file sources pointing at the revision's files.
     *
     * @param context_module $context module context
     * @param stdClass $question question record
     * @param stdClass $qrev revision
     * @return stdClass spec
     */
    public static function get_spec(context_module $context, stdClass $question, stdClass $qrev): stdClass {
        $tiles = [];
        foreach (self::get_tiles((int) $qrev->id) as $tile) {
            $file = media::get_file($context, media::AREA_TILE, (int) $tile->id);
            $tiles[] = (object) [
                'tileid' => $tile->tileid,
                'label' => $tile->label,
                'notes' => (string) $tile->notes,
                'audio' => $file ? ['file' => $file] : null,
            ];
        }
        $alts = [];
        foreach (self::get_alts((int) $qrev->id) as $alt) {
            $file = media::get_file($context, media::AREA_ALTFULL, (int) $alt->id);
            $alts[] = (object) [
                'answerid' => $alt->answerid,
                'answer' => array_map('strval', self::decode($alt->answer)),
                'fullaudio' => $file ? ['file' => $file] : null,
            ];
        }
        $prompt = media::get_file($context, media::AREA_PROMPT, (int) $qrev->id);
        $full = media::get_file($context, media::AREA_FULL, (int) $qrev->id);
        return (object) [
            'qid' => $question->qid,
            'title' => (string) $qrev->title,
            'sentence' => (string) $qrev->sentence,
            'instructions' => (string) $qrev->instructions,
            'lang' => (string) $qrev->lang,
            'notes' => (string) $qrev->notes,
            'hint' => (string) $qrev->hint,
            'feedbackcorrect' => (string) $qrev->feedbackcorrect,
            'feedbackincorrect' => (string) $qrev->feedbackincorrect,
            'weight' => (float) $qrev->weight,
            'answer' => self::get_answer($qrev),
            'tiles' => $tiles,
            'alts' => $alts,
            'promptaudio' => $prompt ? ['file' => $prompt] : null,
            'fullaudio' => $full ? ['file' => $full] : null,
            'status' => (int) $question->status,
        ];
    }

    /**
     * Normalise a spec in place: clean every text field, cast numbers, turn arrays into objects.
     *
     * @param stdClass $spec spec
     * @return void
     */
    public static function clean_spec(stdClass $spec): void {
        $spec->qid = trim((string) ($spec->qid ?? ''));
        $spec->title = \core_text::substr(self::clean_line($spec->title ?? ''), 0, 255);
        $spec->sentence = self::clean_line($spec->sentence ?? '');
        foreach (['instructions', 'notes', 'hint', 'feedbackcorrect', 'feedbackincorrect'] as $field) {
            $spec->$field = self::clean_multiline($spec->$field ?? '');
        }
        $spec->lang = self::clean_lang($spec->lang ?? '');
        $spec->weight = isset($spec->weight) && is_numeric($spec->weight) ? (float) $spec->weight : 1.0;
        $answer = [];
        foreach ((array) ($spec->answer ?? []) as $gapid => $tileid) {
            $answer[trim((string) $gapid)] = trim((string) $tileid);
        }
        $spec->answer = $answer;
        $tiles = [];
        foreach ((array) ($spec->tiles ?? []) as $tile) {
            $tile = (object) $tile;
            $tiles[] = (object) [
                'tileid' => trim((string) ($tile->tileid ?? '')),
                'label' => \core_text::substr(self::clean_line($tile->label ?? ''), 0, 255),
                'notes' => self::clean_multiline($tile->notes ?? ''),
                'audio' => $tile->audio ?? null,
            ];
        }
        $spec->tiles = $tiles;
        $alts = [];
        foreach ((array) ($spec->alts ?? []) as $alt) {
            $alt = (object) $alt;
            $altanswer = [];
            foreach ((array) ($alt->answer ?? []) as $gapid => $tileid) {
                $altanswer[trim((string) $gapid)] = trim((string) $tileid);
            }
            $alts[] = (object) [
                'answerid' => trim((string) ($alt->answerid ?? '')),
                'answer' => $altanswer,
                'fullaudio' => $alt->fullaudio ?? null,
            ];
        }
        $spec->alts = $alts;
        $spec->promptaudio = $spec->promptaudio ?? null;
        $spec->fullaudio = $spec->fullaudio ?? null;
        $spec->status = (int) ($spec->status ?? self::STATUS_DRAFT) === self::STATUS_PUBLISHED
            ? self::STATUS_PUBLISHED : self::STATUS_DRAFT;
    }

    /**
     * Structural problems of a spec (no files checked). An empty result means the content is consistent.
     *
     * @param stdClass $spec spec (cleaned or not)
     * @return array list of [code => lang key, a => string|array|null]
     */
    public static function validate_spec(stdClass $spec): array {
        $spec = clone $spec;
        self::clean_spec($spec);
        $errors = [];
        if (!self::is_valid_id($spec->qid)) {
            $errors[] = ['code' => 'problem_badqid', 'a' => $spec->qid];
        }
        if ($spec->sentence === '') {
            $errors[] = ['code' => 'problem_nosentence', 'a' => null];
        }
        $parsed = self::parse_sentence($spec->sentence);
        $errors = array_merge($errors, $parsed['errors']);
        $gaps = $parsed['gaps'];
        if ($spec->sentence !== '' && !$gaps) {
            $errors[] = ['code' => 'problem_nogaps', 'a' => null];
        }
        if (count($gaps) > instance_settings::max_gaps()) {
            $errors[] = ['code' => 'problem_toomanygaps', 'a' => instance_settings::max_gaps()];
        }
        if ($spec->weight <= 0) {
            $errors[] = ['code' => 'problem_badweight', 'a' => null];
        }
        $tileids = [];
        $labels = [];
        foreach ($spec->tiles as $tile) {
            if (!self::is_valid_id($tile->tileid)) {
                $errors[] = ['code' => 'problem_badtileid', 'a' => $tile->tileid];
            } else if (in_array($tile->tileid, $tileids, true)) {
                $errors[] = ['code' => 'problem_duplicatetile', 'a' => $tile->tileid];
            }
            if ($tile->label === '') {
                $errors[] = ['code' => 'problem_nolabel', 'a' => $tile->tileid];
            }
            $tileids[] = $tile->tileid;
            $labels[] = $tile->label;
        }
        if (count($spec->tiles) > instance_settings::max_tiles()) {
            $errors[] = ['code' => 'problem_toomanytiles', 'a' => instance_settings::max_tiles()];
        }
        if ($gaps && count($spec->tiles) < max(count($gaps), count($gaps) === 1 ? 2 : 1)) {
            $errors[] = ['code' => 'problem_toofewtiles', 'a' => max(count($gaps), count($gaps) === 1 ? 2 : 1)];
        }
        if ($gaps) {
            foreach (self::validate_mapping($gaps, $spec->answer, $tileids) as $error) {
                $errors[] = $error;
            }
        }
        $answerids = [];
        foreach ($spec->alts as $alt) {
            if (!self::is_valid_id($alt->answerid) || $alt->answerid === evaluator::CANONICAL) {
                $errors[] = ['code' => 'problem_badanswerid', 'a' => $alt->answerid];
            } else if (in_array($alt->answerid, $answerids, true)) {
                $errors[] = ['code' => 'problem_duplicateanswerid', 'a' => $alt->answerid];
            }
            $answerids[] = $alt->answerid;
            if ($gaps) {
                foreach (self::validate_mapping($gaps, $alt->answer, $tileids, $alt->answerid) as $error) {
                    $errors[] = $error;
                }
                if ($alt->answer == $spec->answer) {
                    $errors[] = ['code' => 'problem_altiscanonical', 'a' => $alt->answerid];
                }
            }
        }
        return $errors;
    }

    /**
     * Check one complete mapping: every gap exactly once, known tiles, no tile twice.
     *
     * @param string[] $gaps gap ids
     * @param array $mapping gapid => tileid
     * @param string[] $tileids known tile ids
     * @param string|null $answerid alternative answer id, null for the canonical answer
     * @return array errors
     */
    public static function validate_mapping(array $gaps, array $mapping, array $tileids, ?string $answerid = null): array {
        $errors = [];
        $a = (object) ['answer' => $answerid ?? get_string('canonicalanswer', 'mod_missingphrase'), 'id' => ''];
        foreach ($gaps as $gapid) {
            if (!isset($mapping[$gapid]) || $mapping[$gapid] === '') {
                $a->id = $gapid;
                $errors[] = ['code' => 'problem_gapunmapped', 'a' => clone $a];
            } else if (!in_array((string) $mapping[$gapid], $tileids, true)) {
                $a->id = (string) $mapping[$gapid];
                $errors[] = ['code' => 'problem_unknowntile', 'a' => clone $a];
            }
        }
        foreach (array_keys($mapping) as $gapid) {
            if (!in_array((string) $gapid, $gaps, true)) {
                $a->id = (string) $gapid;
                $errors[] = ['code' => 'problem_unknowngap', 'a' => clone $a];
            }
        }
        $used = array_filter(array_map('strval', array_values($mapping)), fn($t) => $t !== '');
        foreach (array_count_values($used) as $tileid => $count) {
            if ($count > 1) {
                $a->id = (string) $tileid;
                $errors[] = ['code' => 'problem_tilereused', 'a' => clone $a];
            }
        }
        return $errors;
    }

    /**
     * Render a list of problems as plain-text messages.
     *
     * @param array $problems list of [code, a]
     * @return string[]
     */
    public static function problem_messages(array $problems): array {
        return array_map(fn($p) => get_string($p['code'], 'mod_missingphrase', $p['a'] ?? null), $problems);
    }

    // Writing.

    /**
     * Create or update a question from a spec.
     *
     * Spec fields: qid, title, sentence, instructions, lang, notes, hint, feedbackcorrect, feedbackincorrect, weight,
     * answer (gapid => tileid), tiles (list of {tileid, label, notes, audio}), alts (list of {answerid, answer,
     * fullaudio}), promptaudio, fullaudio, status (STATUS_DRAFT or STATUS_PUBLISHED).
     *
     * A file source is null (keep: on update, the file of the same item in the current revision, matched by tileid or
     * answerid), ['draft' => draftitemid] (filemanager; an empty draft removes the file), ['file' => stored_file],
     * ['string' => bytes] or ['delete' => true].
     *
     * The content is stored even when incomplete (imports from file names make drafts); a question asked to be
     * published is stored as a draft while it has problems. Every save writes a new revision row: when the current
     * revision is not in use it is replaced (same revision number, removed with its files), otherwise it is kept and
     * the new one gets the next number. The replacement is conditional on inuse = 0 in the database, so a session that
     * starts at the same moment keeps a revision that never changes.
     *
     * @param context_module $context module context
     * @param stdClass $instance missingphrase record
     * @param stdClass $spec spec
     * @param int|null $questionid question to update, null to create
     * @return int question id
     * @throws moodle_exception errorbadqid, errorqidtaken, invalidmediafile
     */
    public static function save(context_module $context, stdClass $instance, stdClass $spec, ?int $questionid = null): int {
        global $DB, $USER;
        self::clean_spec($spec);
        if (!self::is_valid_id($spec->qid)) {
            throw new moodle_exception('errorbadqid', 'mod_missingphrase', '', s($spec->qid));
        }
        $existing = self::get_question_by_qid((int) $instance->id, $spec->qid);
        if ($existing && (int) $existing->id !== (int) $questionid) {
            throw new moodle_exception('errorqidtaken', 'mod_missingphrase', '', s($spec->qid));
        }
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        $created = false;
        if ($questionid === null) {
            $question = (object) [
                'missingphraseid' => $instance->id,
                'qid' => $spec->qid,
                'sortorder' => self::next_sortorder((int) $instance->id),
                'currentrevid' => 0,
                'status' => self::STATUS_DRAFT,
                'timecreated' => $now,
                'timemodified' => $now,
            ];
            $question->id = $DB->insert_record('missingphrase_question', $question);
            $current = null;
            $created = true;
        } else {
            $question = self::get_question($questionid);
            if ((int) $question->missingphraseid !== (int) $instance->id) {
                throw new moodle_exception('errorquestionnotinactivity', 'mod_missingphrase');
            }
            $current = $question->currentrevid ? self::get_revision((int) $question->currentrevid, IGNORE_MISSING) : null;
        }

        $parsed = self::parse_sentence($spec->sentence);
        $fields = [
            'title' => $spec->title,
            'sentence' => $spec->sentence,
            'instructions' => $spec->instructions,
            'lang' => $spec->lang,
            'notes' => $spec->notes,
            'hint' => $spec->hint,
            'feedbackcorrect' => $spec->feedbackcorrect,
            'feedbackincorrect' => $spec->feedbackincorrect,
            'weight' => $spec->weight > 0 ? $spec->weight : 1.0,
            'gaps' => json_encode($parsed['gaps']),
            'answer' => json_encode((object) $spec->answer),
        ];

        // Every save writes a new revision row. The current revision is replaced (deleted) only while no session uses
        // it: the DELETE carries the condition inuse = 0, so a session that marks it in use first wins, and whether the
        // row survived is read back afterwards (a transaction always sees its own delete). The old rows stay until the
        // end so their files can be copied.
        $oldtiles = [];
        $oldalts = [];
        $replaced = false;
        $revnum = 1;
        if ($current) {
            foreach (self::get_tiles((int) $current->id) as $tile) {
                $oldtiles[$tile->tileid] = $tile;
            }
            foreach (self::get_alts((int) $current->id) as $alt) {
                $oldalts[$alt->answerid] = $alt;
            }
            $DB->delete_records_select('missingphrase_qrev', 'id = ? AND inuse = 0', [$current->id]);
            $replaced = !$DB->record_exists('missingphrase_qrev', ['id' => $current->id]);
            $max = (int) $DB->get_field_sql('SELECT MAX(revnum) FROM {missingphrase_qrev} WHERE questionid = ?', [$question->id]);
            $revnum = $replaced ? max((int) $current->revnum, $max + 1) : $max + 1;
        }
        $qrev = (object) array_merge($fields, [
            'questionid' => $question->id,
            'revnum' => $revnum,
            'inuse' => 0,
            'timecreated' => $now,
            'createdby' => $USER->id ?? 0,
        ]);
        $qrev->id = $DB->insert_record('missingphrase_qrev', $qrev);

        // Sentence recordings: from the source, else copied from the revision before.
        foreach ([media::AREA_PROMPT => 'promptaudio', media::AREA_FULL => 'fullaudio'] as $area => $field) {
            self::apply_source(
                $context,
                $area,
                (int) $qrev->id,
                $spec->$field,
                $current ? [$area, (int) $current->id] : null
            );
        }

        // Tiles: new rows; audio from the source, else from the old tile with the same tile id.
        $sortorder = 0;
        $newtileids = [];
        foreach ($spec->tiles as $tile) {
            if (in_array($tile->tileid, $newtileids, true) || !self::is_valid_id($tile->tileid)) {
                // Only consistent rows are stored; validate_spec() reports the rest.
                continue;
            }
            $tilerow = (object) [
                'qrevid' => $qrev->id,
                'tileid' => $tile->tileid,
                'label' => $tile->label,
                'notes' => $tile->notes,
                'sortorder' => $sortorder++,
            ];
            $tilerow->id = $DB->insert_record('missingphrase_tile', $tilerow);
            $newtileids[] = $tile->tileid;
            $old = $oldtiles[$tile->tileid] ?? null;
            $fallback = $old ? [media::AREA_TILE, (int) $old->id] : null;
            self::apply_source($context, media::AREA_TILE, (int) $tilerow->id, $tile->audio, $fallback);
        }

        // Alternative answers.
        $sortorder = 0;
        $newanswerids = [];
        foreach ($spec->alts as $alt) {
            if (in_array($alt->answerid, $newanswerids, true) || !self::is_valid_id($alt->answerid)) {
                continue;
            }
            $altrow = (object) [
                'qrevid' => $qrev->id,
                'answerid' => $alt->answerid,
                'answer' => json_encode((object) $alt->answer),
                'sortorder' => $sortorder++,
            ];
            $altrow->id = $DB->insert_record('missingphrase_alt', $altrow);
            $newanswerids[] = $alt->answerid;
            $old = $oldalts[$alt->answerid] ?? null;
            $fallback = $old ? [media::AREA_ALTFULL, (int) $old->id] : null;
            self::apply_source($context, media::AREA_ALTFULL, (int) $altrow->id, $alt->fullaudio, $fallback);
        }

        if ($current && $replaced) {
            // The replaced revision was never used: its rows and files go.
            self::delete_tiles_and_alts($context, $oldtiles, $oldalts);
            $fs = get_file_storage();
            foreach ([media::AREA_PROMPT, media::AREA_FULL] as $area) {
                $fs->delete_area_files($context->id, media::COMPONENT, $area, (int) $current->id);
            }
        }

        $question->currentrevid = $qrev->id;
        $question->qid = $spec->qid;
        $question->timemodified = $now;
        $question->status = self::STATUS_DRAFT;
        $DB->update_record('missingphrase_question', $question);
        if ($spec->status === self::STATUS_PUBLISHED && !self::get_problems($context, $question)) {
            $DB->set_field('missingphrase_question', 'status', self::STATUS_PUBLISHED, ['id' => $question->id]);
        }
        $transaction->allow_commit();

        $eventclass = $created ? \mod_missingphrase\event\question_created::class
            : \mod_missingphrase\event\question_updated::class;
        $eventclass::create([
            'objectid' => $question->id,
            'context' => $context,
            'other' => ['qid' => $question->qid, 'qrevid' => (int) $qrev->id],
        ])->trigger();
        return (int) $question->id;
    }

    /**
     * Apply a file source to an area item.
     *
     * @param context_module $context module context
     * @param string $area file area
     * @param int $itemid item id
     * @param array|null $source see save()
     * @param array|null $fallback [area, itemid] to copy from when $source is null
     * @return void
     */
    private static function apply_source(
        context_module $context,
        string $area,
        int $itemid,
        ?array $source,
        ?array $fallback
    ): void {
        if ($source === null || !empty($source['keep'])) {
            if ($fallback) {
                media::copy($context, $fallback[0], $fallback[1], $area, $itemid);
            }
            return;
        }
        if (!empty($source['delete'])) {
            get_file_storage()->delete_area_files($context->id, media::COMPONENT, $area, $itemid);
        } else if (isset($source['draft'])) {
            media::save_from_draft($context, $area, $itemid, (int) $source['draft']);
        } else if (isset($source['file']) && $source['file'] instanceof stored_file) {
            $file = $source['file'];
            $same = media::get_file($context, $area, $itemid);
            if (!$same || $same->get_id() !== $file->get_id()) {
                media::save_from_stored_file($context, $area, $itemid, $file);
            }
        } else if (isset($source['string'])) {
            media::save_from_string($context, $area, $itemid, (string) $source['string']);
        }
    }

    /**
     * Delete tile and alternative rows with their files.
     *
     * @param context_module|null $context module context
     * @param stdClass[] $tiles tile rows
     * @param stdClass[] $alts alternative rows
     * @return void
     */
    private static function delete_tiles_and_alts(?context_module $context, array $tiles, array $alts): void {
        global $DB;
        $fs = get_file_storage();
        foreach ($tiles as $tile) {
            if ($context) {
                $fs->delete_area_files($context->id, media::COMPONENT, media::AREA_TILE, (int) $tile->id);
            }
            $DB->delete_records('missingphrase_tile', ['id' => $tile->id]);
        }
        foreach ($alts as $alt) {
            if ($context) {
                $fs->delete_area_files($context->id, media::COMPONENT, media::AREA_ALTFULL, (int) $alt->id);
            }
            $DB->delete_records('missingphrase_alt', ['id' => $alt->id]);
        }
    }

    /**
     * Problems that stop a question from being published or played: structural problems and missing recordings.
     *
     * @param context_module $context module context
     * @param stdClass $question question record
     * @return array list of [code, a]; empty when the question is fine
     */
    public static function get_problems(context_module $context, stdClass $question): array {
        if (empty($question->currentrevid)) {
            return [['code' => 'problem_nosentence', 'a' => null]];
        }
        $qrev = self::get_revision((int) $question->currentrevid);
        $spec = (object) [
            'qid' => $question->qid,
            'sentence' => $qrev->sentence,
            'weight' => $qrev->weight,
            'answer' => self::get_answer($qrev),
            'tiles' => array_map(
                fn($t) => (object) ['tileid' => $t->tileid, 'label' => $t->label],
                array_values(self::get_tiles((int) $qrev->id))
            ),
            'alts' => array_map(
                fn($a) => (object) ['answerid' => $a->answerid, 'answer' => self::decode($a->answer)],
                array_values(self::get_alts((int) $qrev->id))
            ),
        ];
        $problems = self::validate_spec($spec);
        if (!media::get_file($context, media::AREA_PROMPT, (int) $qrev->id)) {
            $problems[] = ['code' => 'problem_nopromptaudio', 'a' => null];
        }
        if (!media::get_file($context, media::AREA_FULL, (int) $qrev->id)) {
            $problems[] = ['code' => 'problem_nofullaudio', 'a' => null];
        }
        foreach (self::get_tiles((int) $qrev->id) as $tile) {
            if (!media::get_file($context, media::AREA_TILE, (int) $tile->id)) {
                $problems[] = ['code' => 'problem_notileaudio', 'a' => $tile->tileid];
            }
        }
        return $problems;
    }

    /**
     * Whether a question is offered to learners: published, with no problems.
     *
     * @param context_module $context module context
     * @param stdClass $question question record
     * @return bool
     */
    public static function is_playable(context_module $context, stdClass $question): bool {
        return (int) $question->status === self::STATUS_PUBLISHED && !self::get_problems($context, $question);
    }

    /**
     * Playable questions of an activity in display order.
     *
     * @param context_module $context module context
     * @param int $instanceid missingphrase id
     * @return stdClass[] keyed by id
     */
    public static function get_playable(context_module $context, int $instanceid): array {
        return array_filter(
            self::get_questions($instanceid),
            fn($q) => self::is_playable($context, $q)
        );
    }

    /**
     * Publish or unpublish a question. Publishing refuses a question with problems.
     *
     * @param context_module $context module context
     * @param int $questionid question id
     * @param bool $publish true to publish
     * @return bool whether the status is now the one asked for
     */
    public static function set_published(context_module $context, int $questionid, bool $publish): bool {
        global $DB;
        $question = self::get_question($questionid);
        if ((int) $question->status === self::STATUS_ARCHIVED) {
            return false;
        }
        if ($publish && self::get_problems($context, $question)) {
            return false;
        }
        $status = $publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT;
        $DB->set_field('missingphrase_question', 'status', $status, ['id' => $questionid]);
        $DB->set_field('missingphrase_question', 'timemodified', time(), ['id' => $questionid]);
        return true;
    }

    /**
     * Mark revisions as used by a learner session: from now on they are never changed.
     *
     * @param int[] $qrevids revision ids
     * @return void
     */
    public static function mark_in_use(array $qrevids): void {
        global $DB;
        if (!$qrevids) {
            return;
        }
        [$sql, $params] = $DB->get_in_or_equal(array_values(array_unique(array_map('intval', $qrevids))));
        $DB->set_field_select('missingphrase_qrev', 'inuse', 1, "id $sql AND inuse = 0", $params);
    }

    /**
     * Whether any revision of a question has been used by a learner session.
     *
     * @param int $questionid question id
     * @return bool
     */
    public static function has_learner_data(int $questionid): bool {
        global $DB;
        return $DB->record_exists('missingphrase_qrev', ['questionid' => $questionid, 'inuse' => 1]);
    }

    /**
     * Delete a question. A question with learner data is archived (hidden, kept for reports); otherwise it is removed
     * with its revisions and files.
     *
     * @param context_module $context module context
     * @param int $questionid question id
     * @return void
     */
    public static function delete(context_module $context, int $questionid): void {
        global $DB;
        $question = self::get_question($questionid);
        if (self::has_learner_data($questionid)) {
            $DB->update_record('missingphrase_question', (object) [
                'id' => $questionid,
                'status' => self::STATUS_ARCHIVED,
                'timemodified' => time(),
            ]);
        } else {
            self::purge_question($context, $question);
        }
        self::resequence((int) $question->missingphraseid);
        \mod_missingphrase\event\question_deleted::create([
            'objectid' => $questionid,
            'context' => $context,
            'other' => ['qid' => $question->qid],
        ])->trigger();
    }

    /**
     * Remove a question, its revisions, tiles, alternatives and files (no learner data check).
     *
     * @param context_module|null $context module context
     * @param stdClass $question question record
     * @return void
     */
    private static function purge_question(?context_module $context, stdClass $question): void {
        global $DB;
        $fs = get_file_storage();
        foreach (self::get_revisions((int) $question->id) as $qrev) {
            self::delete_tiles_and_alts($context, self::get_tiles((int) $qrev->id), self::get_alts((int) $qrev->id));
            if ($context) {
                $fs->delete_area_files($context->id, media::COMPONENT, media::AREA_PROMPT, (int) $qrev->id);
                $fs->delete_area_files($context->id, media::COMPONENT, media::AREA_FULL, (int) $qrev->id);
            }
            $DB->delete_records('missingphrase_qrev', ['id' => $qrev->id]);
        }
        $DB->delete_records('missingphrase_question', ['id' => $question->id]);
    }

    /**
     * Drop what only learner history kept alive (course reset, after the sessions are deleted): archived questions,
     * superseded revisions, all with their files, and the in-use mark of the current revisions, so the activity
     * starts again as if no learner had used it.
     *
     * @param context_module $context module context
     * @param int $instanceid missingphrase id
     * @return void
     */
    public static function prune_history(context_module $context, int $instanceid): void {
        global $DB;
        $fs = get_file_storage();
        foreach (self::get_questions($instanceid, true) as $question) {
            if ((int) $question->status === self::STATUS_ARCHIVED) {
                self::purge_question($context, $question);
                continue;
            }
            foreach (self::get_revisions((int) $question->id) as $qrev) {
                if ((int) $qrev->id === (int) $question->currentrevid) {
                    continue;
                }
                self::delete_tiles_and_alts($context, self::get_tiles((int) $qrev->id), self::get_alts((int) $qrev->id));
                $fs->delete_area_files($context->id, media::COMPONENT, media::AREA_PROMPT, (int) $qrev->id);
                $fs->delete_area_files($context->id, media::COMPONENT, media::AREA_FULL, (int) $qrev->id);
                $DB->delete_records('missingphrase_qrev', ['id' => $qrev->id]);
            }
            $DB->set_field('missingphrase_qrev', 'inuse', 0, ['id' => $question->currentrevid]);
        }
        self::resequence($instanceid);
    }

    /**
     * Delete every question of an activity with all revisions and files (activity deletion).
     *
     * @param context_module|null $context module context, null when it is already gone
     * @param int $instanceid missingphrase id
     * @return void
     */
    public static function delete_all(?context_module $context, int $instanceid): void {
        foreach (self::get_questions($instanceid, true) as $question) {
            self::purge_question($context, $question);
        }
    }

    /**
     * Duplicate a question as a new draft (current revision only, files copied).
     *
     * @param context_module $context module context
     * @param stdClass $instance missingphrase record
     * @param int $questionid question id
     * @return int new question id
     */
    public static function duplicate(context_module $context, stdClass $instance, int $questionid): int {
        $question = self::get_question($questionid);
        $spec = self::get_spec($context, $question, self::get_revision((int) $question->currentrevid));
        $spec->qid = self::unique_qid((int) $instance->id, \core_text::substr($question->qid, 0, 24) . '-copy');
        $spec->status = self::STATUS_DRAFT;
        $newid = self::save($context, $instance, $spec);
        // Place the copy right after the original.
        $ids = array_keys(self::get_questions((int) $instance->id));
        $ids = array_values(array_diff($ids, [$newid]));
        $pos = array_search($questionid, $ids);
        array_splice($ids, $pos === false ? count($ids) : $pos + 1, 0, [$newid]);
        self::reorder((int) $instance->id, $ids);
        return $newid;
    }

    /**
     * A question id not yet used in the activity, derived from a wanted one.
     *
     * @param int $instanceid missingphrase id
     * @param string $wanted wanted id (must already be valid)
     * @return string
     */
    public static function unique_qid(int $instanceid, string $wanted): string {
        global $DB;
        $candidate = $wanted;
        $n = 2;
        while ($DB->record_exists('missingphrase_question', ['missingphraseid' => $instanceid, 'qid' => $candidate])) {
            $suffix = '-' . $n++;
            $candidate = \core_text::substr($wanted, 0, 30 - strlen($suffix)) . $suffix;
        }
        return $candidate;
    }

    /**
     * The next free numeric question id, zero-padded to three digits ("001", "002"...).
     *
     * @param int $instanceid missingphrase id
     * @return string
     */
    public static function next_qid(int $instanceid): string {
        global $DB;
        $max = 0;
        foreach ($DB->get_fieldset_select('missingphrase_question', 'qid', 'missingphraseid = ?', [$instanceid]) as $qid) {
            if (ctype_digit((string) $qid)) {
                $max = max($max, (int) $qid);
            }
        }
        return self::unique_qid($instanceid, sprintf('%03d', $max + 1));
    }

    /**
     * Put the questions of an activity in the given order (archived ones go last).
     *
     * @param int $instanceid missingphrase id
     * @param int[] $questionids every non-archived question id once
     * @return void
     * @throws moodle_exception errorquestionorder
     */
    public static function reorder(int $instanceid, array $questionids): void {
        global $DB;
        $current = array_keys(self::get_questions($instanceid));
        $questionids = array_map('intval', $questionids);
        $sorted = $questionids;
        sort($sorted);
        sort($current);
        if ($sorted !== array_map('intval', $current)) {
            throw new moodle_exception('errorquestionorder', 'mod_missingphrase');
        }
        foreach (array_values($questionids) as $i => $id) {
            $DB->set_field('missingphrase_question', 'sortorder', $i, ['id' => $id]);
        }
        self::resequence($instanceid);
    }

    /**
     * Move a question one place up or down.
     *
     * @param int $questionid question id
     * @param int $direction -1 up, 1 down
     * @return void
     */
    public static function move(int $questionid, int $direction): void {
        $question = self::get_question($questionid);
        $ids = array_keys(self::get_questions((int) $question->missingphraseid));
        $pos = array_search($questionid, $ids);
        $to = $pos + ($direction < 0 ? -1 : 1);
        if ($pos === false || $to < 0 || $to >= count($ids)) {
            return;
        }
        [$ids[$pos], $ids[$to]] = [$ids[$to], $ids[$pos]];
        self::reorder((int) $question->missingphraseid, $ids);
    }

    /**
     * Renumber sortorder 0..n-1 (non-archived first, in their order).
     *
     * @param int $instanceid missingphrase id
     * @return void
     */
    public static function resequence(int $instanceid): void {
        global $DB;
        $i = 0;
        foreach (self::get_questions($instanceid) as $question) {
            if ((int) $question->sortorder !== $i) {
                $DB->set_field('missingphrase_question', 'sortorder', $i, ['id' => $question->id]);
            }
            $i++;
        }
        $archived = $DB->get_records(
            'missingphrase_question',
            ['missingphraseid' => $instanceid, 'status' => self::STATUS_ARCHIVED],
            'sortorder ASC, id ASC',
            'id, sortorder'
        );
        foreach ($archived as $question) {
            $DB->set_field('missingphrase_question', 'sortorder', $i++, ['id' => $question->id]);
        }
    }

    /**
     * Next free sortorder.
     *
     * @param int $instanceid missingphrase id
     * @return int
     */
    private static function next_sortorder(int $instanceid): int {
        global $DB;
        $max = $DB->get_field_sql('SELECT MAX(sortorder) FROM {missingphrase_question} WHERE missingphraseid = ?', [$instanceid]);
        return $max === null || $max === false ? 0 : (int) $max + 1;
    }

    // Data for the learner screen and feedback.

    /**
     * What the browser needs to show a question before submission. Never contains the answer, the model sentence or
     * the complete recording. Tiles are identified by tokens (1-based display positions), never by row id; in a session
     * their recordings are addressed by attempt, slot and token too, so neither reveals the authored order.
     *
     * @param context_module $context module context
     * @param stdClass $instance missingphrase record
     * @param stdClass $qrev revision
     * @param int[] $tileorder tile row ids in display order (from the session; default authored order)
     * @param int $attemptid the session (0 for a teacher's preview: direct recording URLs)
     * @param int $slot the session slot
     * @return array keys qrevid, questionid, title, instructions, lang, hint, segments, gapcount, tiles, prompturl
     */
    public static function learner_data(
        context_module $context,
        stdClass $instance,
        stdClass $qrev,
        array $tileorder = [],
        int $attemptid = 0,
        int $slot = 0
    ): array {
        $tiles = self::get_tiles((int) $qrev->id);
        $tiledata = [];
        foreach (self::effective_order((int) $qrev->id, $tileorder) as $index => $tilerowid) {
            $tile = $tiles[$tilerowid];
            if ($attemptid) {
                $url = self::tile_audio_url($context, $attemptid, $slot, $index + 1, (int) $tile->id);
            } else {
                $url = media::get_url($context, media::AREA_TILE, (int) $tile->id);
            }
            $tiledata[] = [
                'id' => $index + 1,
                'label' => $tile->label,
                'audiourl' => $url ? $url->out(false) : '',
            ];
        }
        $segments = [];
        $number = 0;
        foreach (self::parse_sentence((string) $qrev->sentence)['segments'] as $segment) {
            if ($segment['type'] === 'gap') {
                $segments[] = [
                    'isgap' => true,
                    'istext' => false,
                    'gapid' => $segment['gapid'],
                    'number' => ++$number,
                    'text' => '',
                ];
            } else {
                $segments[] = ['isgap' => false, 'istext' => true, 'gapid' => '', 'number' => 0, 'text' => $segment['text']];
            }
        }
        $prompt = media::get_url($context, media::AREA_PROMPT, (int) $qrev->id);
        $showhint = (int) $instance->showhint === instance_settings::HINT_BEFORE;
        return [
            'qrevid' => (int) $qrev->id,
            'questionid' => (int) $qrev->questionid,
            'title' => (string) $qrev->title,
            'instructions' => (string) $qrev->instructions,
            'lang' => (string) $qrev->lang,
            'hint' => $showhint ? (string) $qrev->hint : '',
            'segments' => $segments,
            'gapcount' => $number,
            'tiles' => $tiledata,
            'prompturl' => $prompt ? $prompt->out(false) : '',
        ];
    }

    /**
     * The tile row ids of a revision in display order: the session's frozen order, then (defensively) any tile it lacks
     * in authored order. A tile's token, the only tile reference the browser ever sees, is its 1-based position here.
     *
     * @param int $qrevid revision id
     * @param int[] $tileorder tile row ids in display order ([] = authored order)
     * @return int[] tile row ids, 0-based
     */
    public static function effective_order(int $qrevid, array $tileorder): array {
        $tiles = self::get_tiles($qrevid);
        $order = [];
        foreach ($tileorder as $tilerowid) {
            if (isset($tiles[(int) $tilerowid]) && !in_array((int) $tilerowid, $order, true)) {
                $order[] = (int) $tilerowid;
            }
        }
        foreach (array_keys($tiles) as $tilerowid) {
            if (!in_array((int) $tilerowid, $order, true)) {
                $order[] = (int) $tilerowid;
            }
        }
        return $order;
    }

    /**
     * Browser tokens to tile row ids (gapid => token becomes gapid => tile row id; empty gaps are dropped).
     *
     * @param int $qrevid revision id
     * @param int[] $tileorder the display order the tokens refer to
     * @param array $answer gapid => token (1-based)
     * @return array gapid => tile row id
     * @throws moodle_exception errorbadanswer for a token that is not a tile
     */
    public static function tokens_to_rows(int $qrevid, array $tileorder, array $answer): array {
        $order = self::effective_order($qrevid, $tileorder);
        $rows = [];
        foreach ($answer as $gapid => $token) {
            if ($token === null || $token === '' || (int) $token === 0) {
                continue;
            }
            $index = (int) $token - 1;
            if (!isset($order[$index])) {
                throw new moodle_exception('errorbadanswer', 'mod_missingphrase');
            }
            $rows[(string) $gapid] = $order[$index];
        }
        return $rows;
    }

    /**
     * Tile row ids to browser tokens (the reverse of tokens_to_rows(); unknown rows are dropped).
     *
     * @param int $qrevid revision id
     * @param int[] $tileorder display order
     * @param array $answer gapid => tile row id
     * @return array gapid => token
     */
    public static function rows_to_tokens(int $qrevid, array $tileorder, array $answer): array {
        $positions = array_flip(self::effective_order($qrevid, $tileorder));
        $tokens = [];
        foreach ($answer as $gapid => $tilerowid) {
            if (isset($positions[(int) $tilerowid])) {
                $tokens[(string) $gapid] = $positions[(int) $tilerowid] + 1;
            }
        }
        return $tokens;
    }

    /**
     * URL of a tile recording for a session, addressed by attempt, slot and token (never by tile row id).
     *
     * @param context_module $context module context
     * @param int $attemptid session
     * @param int $slot slot
     * @param int $token tile token
     * @param int $tilerowid the tile row behind the token (to find the file)
     * @return moodle_url|null
     */
    public static function tile_audio_url(
        context_module $context,
        int $attemptid,
        int $slot,
        int $token,
        int $tilerowid
    ): ?\moodle_url {
        $file = media::get_file($context, media::AREA_TILE, $tilerowid);
        if (!$file) {
            return null;
        }
        return \moodle_url::make_pluginfile_url(
            $context->id,
            media::COMPONENT,
            media::AREA_TILEAUDIO,
            $attemptid,
            '/' . $slot . '/' . $token . '/',
            $file->get_filename()
        );
    }

    /**
     * Map a browser mapping (gapid => tile row id) onto stable tile ids, validating it against the revision.
     *
     * @param stdClass $qrev revision
     * @param array $answer gapid => tile row id
     * @param bool $complete require every gap to be filled
     * @return array gapid => stable tileid
     * @throws moodle_exception errorincomplete, errorbadanswer
     */
    public static function to_stable_mapping(stdClass $qrev, array $answer, bool $complete = true): array {
        $gaps = self::get_gaps($qrev);
        $tiles = self::get_tiles((int) $qrev->id);
        $mapping = [];
        $used = [];
        foreach ($answer as $gapid => $tilerowid) {
            $gapid = (string) $gapid;
            if (!in_array($gapid, $gaps, true)) {
                throw new moodle_exception('errorbadanswer', 'mod_missingphrase');
            }
            if ($tilerowid === null || $tilerowid === '' || (int) $tilerowid === 0) {
                continue;
            }
            $tilerowid = (int) $tilerowid;
            if (!isset($tiles[$tilerowid]) || isset($used[$tilerowid])) {
                throw new moodle_exception('errorbadanswer', 'mod_missingphrase');
            }
            $used[$tilerowid] = true;
            $mapping[$gapid] = (string) $tiles[$tilerowid]->tileid;
        }
        if ($complete && count($mapping) !== count($gaps)) {
            throw new moodle_exception('errorincomplete', 'mod_missingphrase');
        }
        return $mapping;
    }

    /**
     * Evaluate a stable mapping against a revision with the instance's (or a frozen) scoring rule.
     *
     * @param stdClass $qrev revision
     * @param array $mapping gapid => stable tileid (complete)
     * @param int $scoring instance_settings::SCORING_*
     * @return array evaluator::evaluate() result
     */
    public static function evaluate(stdClass $qrev, array $mapping, int $scoring): array {
        return evaluator::evaluate(
            self::get_gaps($qrev),
            $mapping,
            self::get_answer($qrev),
            self::get_alt_answers((int) $qrev->id),
            (float) $qrev->weight,
            $scoring,
            self::get_equivalent_tiles((int) $qrev->id)
        );
    }

    /**
     * Tiles that are interchangeable: exactly the same label AND the same recording (content hash), i.e. a word
     * repeated in the sentence. A distractor that only looks the same (another recording) is never equivalent.
     *
     * @param int $qrevid revision id
     * @return array stable tileid => the first stable tileid with the same label and recording
     */
    public static function get_equivalent_tiles(int $qrevid): array {
        global $DB;
        $tiles = self::get_tiles($qrevid);
        $hashes = [];
        if ($tiles) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($tiles));
            $hashes = $DB->get_records_sql_menu(
                "SELECT itemid, contenthash
                   FROM {files}
                  WHERE component = ? AND filearea = ? AND filename <> '.' AND itemid $in",
                array_merge([media::COMPONENT, media::AREA_TILE], $params)
            );
        }
        $first = [];
        $result = [];
        foreach ($tiles as $tile) {
            $key = (string) $tile->label . "\0" . ($hashes[$tile->id] ?? '');
            if (!isset($first[$key])) {
                $first[$key] = (string) $tile->tileid;
            }
            $result[(string) $tile->tileid] = $first[$key];
        }
        return $result;
    }

    /**
     * Labels used by more than one tile of a spec (for an authoring warning: learners cannot tell such tiles apart by
     * sight, and they are only interchangeable when their recordings are identical too).
     *
     * @param stdClass $spec spec (tiles with label)
     * @return string[] the repeated labels
     */
    public static function duplicate_labels(stdClass $spec): array {
        $count = [];
        foreach ($spec->tiles as $tile) {
            $label = trim((string) ($tile->label ?? ''));
            if ($label !== '') {
                $count[$label] = ($count[$label] ?? 0) + 1;
            }
        }
        return array_keys(array_filter($count, fn($n) => $n > 1));
    }

    /**
     * What the browser shows after a valid submission: the outcome per gap, the submitted and model sentences, the
     * complete recording and the feedback text.
     *
     * The model shown is the matched alternative when it has its own recording; otherwise the canonical sentence and
     * recording, labelled as the model answer when the learner's (correct) answer was a different accepted one.
     *
     * @param context_module $context module context
     * @param stdClass $instance missingphrase record
     * @param stdClass $qrev revision
     * @param array $mapping submitted gapid => stable tileid
     * @param array $evaluation evaluator::evaluate() result
     * @param int[] $tileorder display order the tile tokens refer to ([] = authored order)
     * @return array keys fullycorrect, correctgaps, totalgaps, fraction, earned, weight, classification, gaps,
     *     submittedsentence, modelsentence, ismodelanswer, fullurl, feedback, hint
     */
    public static function feedback_data(
        context_module $context,
        stdClass $instance,
        stdClass $qrev,
        array $mapping,
        array $evaluation,
        array $tileorder = []
    ): array {
        $tiles = self::get_tiles((int) $qrev->id);
        $positions = array_flip(self::effective_order((int) $qrev->id, $tileorder));
        $labels = [];
        $rowids = [];
        foreach ($tiles as $tile) {
            $labels[$tile->tileid] = $tile->label;
            $rowids[$tile->tileid] = $positions[(int) $tile->id] + 1;
        }
        $canonical = self::get_answer($qrev);
        $modelmapping = $canonical;
        $fullurl = media::get_url($context, media::AREA_FULL, (int) $qrev->id);
        $ismodel = false;
        if ($evaluation['matchedanswer'] !== evaluator::CANONICAL) {
            $alt = null;
            foreach (self::get_alts((int) $qrev->id) as $row) {
                if ($row->answerid === $evaluation['matchedanswer']) {
                    $alt = $row;
                }
            }
            $alturl = $alt ? media::get_url($context, media::AREA_ALTFULL, (int) $alt->id) : null;
            if ($alt && $alturl) {
                $modelmapping = array_map('strval', self::decode($alt->answer));
                $fullurl = $alturl;
            } else {
                $ismodel = true;
            }
        }
        $gaps = [];
        $number = 0;
        foreach ($evaluation['gapresults'] as $gapid => $result) {
            $number++;
            $gaps[] = [
                'gapid' => (string) $gapid,
                'number' => $number,
                'selectedtile' => $result['tileid'] !== null ? ($rowids[$result['tileid']] ?? 0) : 0,
                'selectedlabel' => $result['tileid'] !== null ? ($labels[$result['tileid']] ?? '') : '',
                'expectedlabel' => $result['expectedtileid'] !== null ? ($labels[$result['expectedtileid']] ?? '') : '',
                'correct' => (bool) $result['correct'],
            ];
        }
        $fully = (bool) $evaluation['fullycorrect'];
        $feedback = $fully ? (string) $qrev->feedbackcorrect : (string) $qrev->feedbackincorrect;
        $showhint = in_array(
            (int) $instance->showhint,
            [instance_settings::HINT_BEFORE, instance_settings::HINT_AFTER],
            true
        );
        return [
            'fullycorrect' => $fully,
            'correctgaps' => (int) $evaluation['correctgaps'],
            'totalgaps' => (int) $evaluation['totalgaps'],
            'fraction' => (float) $evaluation['fraction'],
            'earned' => (float) $evaluation['earned'],
            'weight' => (float) $qrev->weight,
            'classification' => (string) $evaluation['classification'],
            'gaps' => $gaps,
            'submittedsentence' => self::fill_sentence((string) $qrev->sentence, $mapping, $labels),
            'modelsentence' => self::fill_sentence((string) $qrev->sentence, $modelmapping, $labels),
            'ismodelanswer' => $ismodel,
            'fullurl' => $fullurl ? $fullurl->out(false) : '',
            'feedback' => $feedback,
            'hint' => $showhint ? (string) $qrev->hint : '',
        ];
    }
}
