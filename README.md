# Missing Phrase (mod_missingphrase)

A Moodle activity for listening practice after a lesson. Learners read a sentence with one or
more gaps, listen to a recording of the sentence with the words left out, and tap word tiles
(each with its own recording) to fill the gaps. They can change, swap or clear their choices
until they press **Submit**; the server then marks the answer and the learner sees and hears
the complete sentence.

- **Single-gap and multi-gap questions.** `Ka haere au ki te {g1} ānaianei.` with the tiles
  *hongi* and *toa*, or `Ka {g1} au {g2} te {g3} ānaianei.` with *toa*, *haere* and *ki*. A
  word needed twice is given as two tiles with the same text and the same recording; such
  tiles are accepted in place of each other. Tiles that only look the same (another recording)
  are different tiles, and the editor warns when two tiles share a text.
- **No drag and drop.** Tapping a tile fills the next empty gap (or the gap the learner chose)
  and plays the tile's recording; a separate speaker button plays it without changing the
  sentence. It works with a keyboard, a mouse or a touch screen.
- **Answers are checked on the server.** The correct answer is never sent to the browser
  before submission, and tiles are identified to the browser only by their position in the
  learner's shuffled order. Each question takes one answer per session: a repeated or retried
  submission for the same question returns the result already recorded (one stored response per
  session and question, written under a lock; the client's request key is kept only for
  diagnosis).
- **Alternative accepted answers.** A question can accept more than one complete answer, each
  optionally with its own complete recording.
- **Optional grading.** Off by default. When on: whole-sentence scoring (all gaps right or
  nothing) or partial credit per gap, question weights, an attempt limit and the grading method
  (highest, first, latest or mean of the completed full attempts). Only attempts started while
  grading is on are assessed: practice made while it was off never counts towards the limit or
  the grade.
- **Completion** when every question has been submitted in one full session, right or wrong.
- **Practise difficult sentences.** After a full attempt, learners can revise the questions
  they did not get fully right. Revision sessions are never graded.
- **Question history.** Once learners have used a question, editing it creates a new version;
  sessions already started keep the version they began with, and reports stay accurate.
- **Teachers preview.** People who manage the questions open a preview instead of a session, so
  no answers, grade or completion are stored for them.
- **Idle sessions are closed.** A daily task marks sessions left in progress for longer than a
  site setting (30 days by default) as abandoned: their answers stay in the reports, they are
  never graded, and their unsent drafts are deleted.
- **Bulk import and export** as a ZIP of CSV files and recordings (see below).
- **Reports** for teachers: overview, questions, gaps and tiles chosen, learners, with CSV
  download (optionally anonymised).
- An optional static mascot picture, per activity or a site default.

## Requirements

Moodle 5.2 or 5.3.

## Installation

Copy this folder to `mod/missingphrase` in your Moodle code (under `public/` on Moodle 5.1 and
later), then visit *Site administration > Notifications* to finish the installation.

## Settings

Site administrators set the defaults for new activities under *Site administration > Plugins >
Activity modules > Missing Phrase*: scoring rule, grading method, attempt limit, feedback pause
and when the hint is shown; the limits on gaps and tiles per question and on imports (questions,
files and ZIP sizes); after how many idle days a session is closed; and an optional site mascot
picture.

In each activity, teachers choose question and tile shuffling, autoplay of the recordings,
automatic progression after the feedback, whether learners may skip questions, the hint,
grading, the attempt limit, revision practice, the learner summary and the mascot.

## Capabilities

| Capability | Default roles | Allows |
|---|---|---|
| `mod/missingphrase:addinstance` | Teacher, Manager | Adding the activity to a course |
| `mod/missingphrase:view` | Guest, Student, Non-editing teacher, Teacher, Manager | Opening the activity |
| `mod/missingphrase:attempt` | Student | Answering questions (not for those who can manage the questions: they preview) |
| `mod/missingphrase:managequestions` | Teacher, Manager | Writing, importing and exporting questions |
| `mod/missingphrase:viewreports` | Non-editing teacher, Teacher, Manager | Seeing the reports |
| `mod/missingphrase:exportreports` | Non-editing teacher, Teacher, Manager | Downloading the reports |
| `mod/missingphrase:resetattempts` | Teacher, Manager | Deleting learners' sessions |

## Import format

Upload a ZIP file holding `questions.csv`, `tiles.csv`, optionally `accepted_answers.csv` and
`manifest.json`, and the recordings (MP3, M4A, OGG or WAV; an MP4 file with sound and no picture counts as M4A). Files are UTF-8 CSV with a header
row; macrons and other Unicode text are kept. Question, tile, gap and answer ids use only
letters, digits, `-` and `_` (at most 30 characters) and are read as text, so `001` keeps its
leading zeros. A mapping such as `g1:haere|g2:ki|g3:toa` lists each gap with its tile; `:` and
`|` are reserved for it.

```text
missing_phrase_wiki_12.zip
├── questions.csv
├── tiles.csv
├── accepted_answers.csv     (optional)
├── manifest.json            (optional)
└── audio/
    ├── 001-prompt.mp3
    ├── 002-prompt.mp3
    ├── full-toa.mp3
    ├── hongi.mp3
    ├── toa.mp3
    ├── haere.mp3
    └── ki.mp3
```

`questions.csv` (optional extra columns: `title`, `instructions`, `hint`, `feedback_correct`,
`feedback_incorrect`, `notes`, `status`). A `status` of `draft` keeps a question back as a
draft; `published` publishes it only when the teacher ticks "Publish the questions that have no
problems" on the review screen. With that box unticked every imported question is a draft.

```csv
question_id,sentence_template,promptaudio,fullaudio,correct_tiles,weight,lang
001,Ka haere au ki te {g1} ānaianei.,audio/001-prompt.mp3,audio/full-toa.mp3,g1:toa,1,mi
002,Ka {g1} au {g2} te {g3} ānaianei.,audio/002-prompt.mp3,audio/full-toa.mp3,g1:haere|g2:ki|g3:toa,1,mi
```

`tiles.csv` (optional extra column: `notes`):

```csv
question_id,tile_id,text,audio
001,hongi,hongi,audio/hongi.mp3
001,toa,toa,audio/toa.mp3
002,toa,toa,audio/toa.mp3
002,haere,haere,audio/haere.mp3
002,ki,ki,audio/ki.mp3
```

`accepted_answers.csv` lists further complete answers (not the one in `questions.csv`), each
optionally with its own complete recording:

```csv
question_id,answer_id,correct_tiles,fullaudio
```

`manifest.json` holds `{"format": "mod_missingphrase", "version": 1}`; a package without it is
read as version 1, and other versions are refused.

Without the CSV files, recordings named `001-prompt.mp3`, `001-full.mp3` and `001-<tile id>.mp3`
are matched by name and create draft questions for the teacher to complete.

Questions and tiles keep the order of their rows. One recording may be used by several tiles or
questions. Every import is checked and previewed before anything is saved; the teacher then
chooses to add the questions or to replace the existing ones (questions learners have answered
are revised or archived, never lost). Export writes the same format, without learner data.

## Privacy

The activity stores, for each learner: their sessions (full attempts and revision sessions),
the answer submitted to each question with its marking per gap, unsubmitted answers in
progress (so a session can be resumed), and how many times each recording was started. It also
records which teacher wrote each version of a question. Grades go to the Moodle gradebook.
No microphone, camera or speech recording is used.

The plugin implements Moodle's Privacy API: this data is included in data exports and removed
by data deletion requests. A course reset can delete all sessions while keeping the current
questions (older versions and archived questions, kept only for the deleted sessions, go too),
and a course backup includes learner data only when user data is selected.

## Licence

GNU GPL v3 or later; see `LICENSE`.

© 2026 Adam Jenkins <adam@wisecat.net>
