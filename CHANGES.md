# Changes

## 0.1.0 (2026-12-24)

First release (beta).

- Listening activity: learners fill one or more gaps in a sentence by tapping word tiles that each have a
  recording, then hear the complete sentence.
- Draft answers saved on the server; undo, reset, swap and clear before submitting; previous questions reviewable.
- Optional grading (whole sentence or partial credit, four aggregation methods, attempt limits) and a custom
  completion rule.
- Question editor with revisions, preview, and ZIP/CSV/loose-file import and export.
- Reports by activity, question, gap and learner, with CSV and anonymised downloads.
- Practice of difficult sentences, optional mascot image, privacy provider, backup and restore.

Changed since the test version of 3 December:

- A video or a phone photo (MP4, HEIC and similar) could be saved or imported as a recording, and then did not play as
  one. The plugin now looks inside the file and accepts it only when it has sound and no picture, so sound-only
  recordings from phones still work. Files already in a question stay there; one that is really a video or a photo is
  refused the next time the question is saved, and has to be replaced.
