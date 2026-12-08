# Visual lesson editor

Dashboard → Academy → «محرر الدروس» (`?section=academy&tab=editor&id=<lesson>&ed=<section>`).

Code:
- `hosting/admin/academy-lesson-editor.php`: merge, validation, saving, revisions, preview.
- `academy-admin-editor-view.php`: the page.
- `academy-editor.js`: the unsaved-changes warning, and adding and moving rows.

Tests: `hosting/tests/academy_lesson_editor_test.php`.

## States

There are only three states: draft, published and archived. There is no review tab, queue or approval step.

Every save creates a new **draft** revision of the records it changes. Publishing, unpublishing and archiving stay on the lesson's publish panel («الدروس والنشر»). They are the owner's explicit decision, and the editor never publishes anything.

## Sections

| Section | What it edits |
|---|---|
| General | Title, description, objective and prerequisites. Each is entered in Arabic (right to left) and English (left to right). Also the duration. |
| Article | Blocks in order: type, language (Arabic, English or both), heading level and text. Rows can be moved, added and removed. A block the editor cannot show as text, such as a figure, is kept as it is. |
| Evidence | Entries with labelled parts, one line per source line. Existing entries keep their id; a new entry takes the next `-E` id. |
| Research | Studies and evidence notes. The source register is shown read-only. |
| Quiz | Pass mark, question text, options, the correct option and feedback. A new question takes the next `-Q` id, and its options take `O01`, `O02` and so on. "Remove" takes a question out of the quiz but keeps its record. |
| Cards | Front and back. A new card takes the next `-R` id. |
| Activities | Type, grading and completion modes, texts, prompts and model answers, and for graded activities their items and key. A new activity is an open question with no automatic grading. |
| Media | The lesson's media slots. Upload a file or choose a Drive version in the Media tab. |
| Student preview | The draft as a learner would read it, in Arabic or English, without answer keys. |
| Revisions | The lesson's history. Any revision can be viewed. An earlier revision can be restored as a new draft, and nothing is deleted. |

## Data protection

**Nothing unseen is lost**
- Fields the editor does not show are kept, including internal fields such as `extraction`.
- Ids are stable and never renamed or reused.

**Conflicts**
- The form carries the revision each record had when the page opened.
- If anyone saved a record since then, the whole save is refused and nothing is written. The page shows what you typed so it can be applied again.

**Saving**
- A section is saved in one transaction: all of it, or none.
- Validation errors stop the save, and the form is shown again with your input.

**Warnings stay visible**
- Technical errors and content warnings appear inside the lesson.
- Original warnings are never removed.

**Rules that are not relaxed**
- Research and open activities cannot be given automatic grading through an unknown mode.
- Research is never turned into multiple choice.

**Access**
- Only the owner can save and restore.
- Other roles see the editor read-only.

**Without JavaScript**
- The page works fully: positions are numbers, and removal is a checkbox.
- The script adds the "unsaved changes" warning, move buttons and "add block".

**Advanced JSON editing** is still available on the lesson's record page, as an optional feature.

## Not covered by the editor

These are edited in the advanced JSON editor:
- matching, ordering and other graded question types beyond choice questions;
- the source register;
- table cells.
