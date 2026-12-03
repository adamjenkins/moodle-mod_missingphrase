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
 * English strings for mod_missingphrase.
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['allowskip'] = 'Allow question skipping';
$string['allowskip_help'] = 'If enabled, learners can skip a question. Skipped questions stay unanswered, are shown at the end of the session, score zero when grading is on, and a session with skipped questions does not meet the "submit every question" completion condition.';
$string['area_altfull'] = 'Complete recordings of alternative answers';
$string['area_full'] = 'Complete-sentence recordings';
$string['area_mascot'] = 'Mascot image';
$string['area_prompt'] = 'Incomplete-sentence recordings';
$string['area_tile'] = 'Tile recordings';
$string['attemptfinished'] = 'This session has already finished.';
$string['autoadvance'] = 'Move on automatically';
$string['autoadvance_help'] = 'After a submission, move to the next question once the complete sentence has played and the feedback pause has passed. Learners can pause or cancel this, and a Next button is always shown.';
$string['canonicalanswer'] = 'the correct answer';
$string['completiondetail:submitall'] = 'Submit every question in one session';
$string['completionsubmitall'] = 'Learners must submit every question in one full session';
$string['completionsubmitall_desc'] = 'Learners must submit every question in one full session';
$string['completionsubmitall_help'] = 'The activity is complete once a learner has submitted an answer to every question in the same full session, whatever the answers were. This records participation, not mastery. Revision sessions alone do not count.';
$string['defaultsheading'] = 'Defaults for new activities';
$string['defaultsheading_desc'] = 'These values are preselected when a teacher adds a new Missing Phrase activity. Each activity can change them.';
$string['errorbadanswer'] = 'The answer does not match this question. Reload the page and try again.';
$string['errorbadqid'] = 'The question ID "{$a}" is not valid: use 1 to 30 letters, digits, hyphens or underscores.';
$string['errorbadslot'] = 'That question is not part of this session.';
$string['errorbusy'] = 'Your answer is still being saved. Please try again in a moment.';
$string['errorfeedbackpause'] = 'Enter a whole number of seconds from 0 to {$a}.';
$string['errorincomplete'] = 'Fill every gap before submitting.';
$string['errormascotmissing'] = 'Upload a mascot image, or choose another mascot option.';
$string['errornoscales'] = 'Scales are not supported. Choose "Point" or "None".';
$string['errorqidtaken'] = 'The question ID "{$a}" is already used in this activity.';
$string['errorquestionnotinactivity'] = 'That question does not belong to this activity.';
$string['errorquestionorder'] = 'The question order could not be saved: the list of questions has changed. Reload the page and try again.';
$string['errorungradedgradecompletion'] = 'This activity is not graded, so a grade completion condition could never be met.';
$string['feedbackpause'] = 'Feedback pause (seconds)';
$string['feedbackpause_help'] = 'How long to wait after the complete sentence has played before moving on automatically.';
$string['fullautoplay'] = 'Play the complete sentence after submitting';
$string['fullautoplay_help'] = 'After each submission, play the teacher\'s recording of the complete sentence automatically, whether the answer was right or not. A replay button is always shown.';
$string['gradefirst'] = 'First completed attempt';
$string['gradehighest'] = 'Highest completed attempt';
$string['gradelatest'] = 'Latest completed attempt';
$string['grademean'] = 'Mean of completed attempts';
$string['grademethod'] = 'Grade aggregation';
$string['grademethod_help'] = 'Which completed full attempts make up the grade sent to the gradebook. Revision sessions never count, and an attempt in progress never replaces a grade.';
$string['hintafter'] = 'After submitting';
$string['hintbefore'] = 'Before submitting';
$string['hintnever'] = 'Never';
$string['import'] = 'Import questions';
$string['export'] = 'Export questions';
$string['importmaxexpandedbytes'] = 'Import: largest unpacked size (bytes)';
$string['importmaxexpandedbytes_desc'] = 'The total size of the files inside an import package, once unpacked.';
$string['importmaxfiles'] = 'Import: most files per package';
$string['importmaxfiles_desc'] = 'The most files (media and manifests) an import package may hold.';
$string['importmaxquestions'] = 'Import: most questions per package';
$string['importmaxquestions_desc'] = 'The most questions one import may create or change.';
$string['importmaxzipbytes'] = 'Import: largest package (bytes)';
$string['importmaxzipbytes_desc'] = 'The largest ZIP file accepted for import. The site\'s upload limit also applies.';
$string['invalidmediafile'] = 'This file is not an accepted recording or image (accepted recordings: MP3, M4A, OGG, WAV; images: PNG, JPEG, GIF, WebP). The file content is checked, not only its name.';
$string['limitsheading'] = 'Safety limits';
$string['limitsheading_desc'] = 'Operational limits for authoring and import. They protect the site; learners never see them.';
$string['mascot'] = 'Mascot';
$string['mascot_help'] = 'An optional picture shown beside the question with the instructions in a speech bubble. It is decoration only: the activity works the same without it. "Site default" uses the image an administrator uploaded in the plugin settings.';
$string['mascotfile'] = 'Mascot image';
$string['mascotheading'] = 'Mascot';
$string['mascotheading_desc'] = 'An optional site-wide mascot image that activities can choose to show. No image is supplied with the plugin.';
$string['mascotnone'] = 'None';
$string['mascotsite'] = 'Site default';
$string['mascotuploaded'] = 'Uploaded image';
$string['maxattempts'] = 'Full attempts allowed';
$string['maxattempts_help'] = 'How many full assessed attempts each learner may start when grading is on. Revision sessions are not counted. Without grading, learners can practise without limit.';
$string['maxgaps'] = 'Most gaps per question';
$string['maxgaps_desc'] = 'From 1 to {$a}.';
$string['maxtiles'] = 'Most tiles per question';
$string['maxtiles_desc'] = 'From 2 to {$a}.';
$string['missingphrase:addinstance'] = 'Add a new Missing Phrase activity';
$string['missingphrase:attempt'] = 'Attempt Missing Phrase questions';
$string['missingphrase:exportreports'] = 'Download Missing Phrase reports';
$string['missingphrase:managequestions'] = 'Manage, import and export Missing Phrase questions';
$string['missingphrase:resetattempts'] = 'Delete learners\' Missing Phrase sessions';
$string['missingphrase:view'] = 'View Missing Phrase';
$string['missingphrase:viewreports'] = 'View Missing Phrase reports';
$string['modulename'] = 'Missing Phrase';
$string['modulename_help'] = 'Missing Phrase is a listening activity for after a lesson. Learners read a sentence with one or more gaps, listen to a recording of it with the words left out, and tap word tiles (each with its own recording) to fill the gaps. They can change their choices until they press Submit. Then they hear the complete sentence.

Teachers record the sentences and choose the right answers. Grading, attempt limits and completion are optional.';
$string['modulenameplural'] = 'Missing Phrase activities';
$string['nodifficult'] = 'There are no difficult sentences to practise: every question in your latest full session was correct.';
$string['nomoreattempts'] = 'You have used all your attempts.';
$string['noquestions'] = 'This activity has no questions ready yet.';
$string['notcurrentslot'] = 'That question cannot be answered now. Reload the page to continue.';
$string['pluginadministration'] = 'Missing Phrase administration';
$string['pluginname'] = 'Missing Phrase';
$string['presentationhdr'] = 'Presentation and audio';
$string['problem_altiscanonical'] = 'Alternative answer {$a} is the same as the correct answer.';
$string['problem_badanswerid'] = 'Alternative answer ID "{$a}" is not valid.';
$string['problem_badgapid'] = 'Gap "{$a}" is not valid: gap names use 1 to 30 letters, digits, hyphens or underscores.';
$string['problem_badqid'] = 'The question ID "{$a}" is not valid.';
$string['problem_badtileid'] = 'Tile ID "{$a}" is not valid: use 1 to 30 letters, digits, hyphens or underscores.';
$string['problem_badweight'] = 'The weight must be greater than 0.';
$string['problem_duplicateanswerid'] = 'Alternative answer ID "{$a}" is used twice.';
$string['problem_duplicategap'] = 'Gap "{$a}" appears more than once in the sentence.';
$string['problem_duplicatetile'] = 'Tile ID "{$a}" is used twice.';
$string['problem_gapunmapped'] = 'In {$a->answer}, gap {$a->id} has no tile.';
$string['problem_nofullaudio'] = 'The complete-sentence recording is missing.';
$string['problem_nogaps'] = 'The sentence has no gaps. Mark each missing word or phrase with a gap such as {g1}.';
$string['problem_nolabel'] = 'Tile "{$a}" has no text.';
$string['problem_nopromptaudio'] = 'The incomplete-sentence recording is missing.';
$string['problem_nosentence'] = 'The sentence is missing.';
$string['problem_notileaudio'] = 'Tile "{$a}" has no recording.';
$string['problem_tilereused'] = 'In {$a->answer}, tile {$a->id} fills more than one gap.';
$string['problem_toofewtiles'] = 'Add at least {$a} tiles.';
$string['problem_toomanygaps'] = 'A question can have at most {$a} gaps.';
$string['problem_toomanytiles'] = 'A question can have at most {$a} tiles.';
$string['problem_unknowngap'] = 'In {$a->answer}, gap {$a->id} is not in the sentence.';
$string['problem_unknowntile'] = 'In {$a->answer}, tile {$a->id} does not exist.';
$string['promptautoplay'] = 'Play the incomplete sentence automatically';
$string['promptautoplay_help'] = 'Play the recording with the missing words left out when a question opens, if the browser allows it. A Play sentence button is always shown.';
$string['questions'] = 'Questions';
$string['reports'] = 'Reports';
$string['resetattempts'] = 'Delete all sessions and responses';
$string['revisionoff'] = 'Difficult-sentence practice is turned off in this activity.';
$string['revisionpractice'] = 'Offer "Practise difficult sentences"';
$string['revisionpractice_help'] = 'After a full session, learners can practise the questions they did not get fully right. These revision sessions are never graded and never change completion.';
$string['scoring'] = 'Scoring';
$string['scoring_help'] = 'Whole sentence: a question earns its weight only when every gap is right. Partial: it earns its weight times the share of gaps placed correctly. Choosing the right words in the wrong order is not a whole correct sentence.';
$string['scoringpartial'] = 'Partial credit per gap';
$string['scoringwhole'] = 'Whole sentence';
$string['showhint'] = 'Show the hint or translation';
$string['showhint_help'] = 'When to show the optional hint or translation a question may have.';
$string['showsummary'] = 'Show the learner a progress summary';
$string['showsummary_help'] = 'At the end of a session, show the questions answered and a simple summary. It is not a measure of fluency.';
$string['shufflequestions'] = 'Randomise question order';
$string['shufflequestions_help'] = 'Give each full session its own question order. The order is kept when a learner leaves and comes back.';
$string['shuffletiles'] = 'Randomise tile order';
$string['shuffletiles_help'] = 'Show each question\'s tiles in a random order, kept for the session. Answers are checked by tile, never by position on screen.';
$string['sitemascot'] = 'Site default mascot';
$string['sitemascot_desc'] = 'A PNG, JPEG, GIF or WebP picture that activities can choose with "Site default". Leave empty for none.';
$string['skipnotallowed'] = 'Skipping questions is not allowed in this activity.';
$string['subtitle'] = 'Listening – Fill the missing words';
$string['tileaudio'] = 'Play a tile when it is placed';
$string['tileaudio_help'] = 'Play a tile\'s recording when the learner taps it to place it in a gap. Each tile\'s speaker button always plays it without placing it.';
