# Academy stable IDs

Observed in the Foundation production files (read 2026-12-07). The importer must keep these exactly and must not renumber, rename or reorder.

| Kind | Form | Examples |
|---|---|---|
| Level | `FND`, `INT`, `ADV` | |
| Track | three letters: `AQD` `PUR` `SAL` `FST` `ZAK` `HAJ` `ETH` `QUR` `HAD` `USL` | `USL` has no Foundation lessons |
| Lesson | `<LEVEL>-<TRACK>-<nn>` (two digits, order within the level's track) | `FND-AQD-01`, `ADV-USL-20` |
| Quiz | `<lesson>-QUIZ` | `FND-AQD-01-QUIZ` |
| Question | `<lesson>-Q<nn>` | `FND-AQD-01-Q01` |
| Option | `O<nn>`, local to its question, kept when the display order is shuffled | `O02` |
| Evidence | `<lesson>-E<nn>` | `FND-AQD-01-E03` |
| Review card | `<lesson>-R<nn>` (production). `-F<nn>` is accepted as a legacy alias and stored as `-R<nn>` | `FND-AQD-05-R01` |
| Track exam | `<LEVEL>-<TRACK>-EXAM` | `FND-HAD-EXAM` |
| Level final | `<LEVEL>-FINAL` | `FND-FINAL` |
| Comprehensive final | `ACADEMY-FINAL` | |
| Media file (target name) | `<lesson>-<AR\|EN>.mp3` | `FND-AQD-01-AR.mp3` |

Distribution: Foundation 80 / Intermediate 121 / Advanced 159 = 360 lessons; 9 + 10 + 10 = 29 level-tracks.

Question lines also carry `type` (`multiple_choice`, `true_false`, `scenario`, …) and `eligible_for` (`lesson_quiz`, `course_exam`, `final_exam`, `placement`, `review`). Option IDs for true/false are `T` and `F`.

**Not yet verified:** the Intermediate and Advanced files and trackers have not been read; the track-exam, evidence and media naming above is taken from Foundation only and must be checked against the INT and ADV trackers before their import.

## Layouts seen in the real Drive files (structure only, no lesson text)
Read on 2026-12-07, one lesson per level. The extractor must pick the layout per document and report anything it cannot place.

| Part | Foundation (FND-AQD-01..) | Intermediate (INT-AQD-01) | Advanced (ADV-AQD-01) |
|---|---|---|---|
| Question head | `<L>-Q01 • type • skill • الهدف: … • eligible_for: …` | `# <L>-Q01 \| O1 \| kind • skill` | `# Q01 • OBJ1 • kind \| skill • E05/S05` (prefix `<L>-` is stated in the header, not repeated) |
| Option id | `O01`, `O02`, `T`/`F` | words, upper case (`SUMMARY`), `CODE — ar — en` | words, lower case (`mean`), `code • ar en` |
| Answer key | `المفتاح O02.` then `صواب:` / `تصحيح:` | `المفتاح / key: CODE.` then `عند الخطأ / retry:` | `المفتاح code.` one paragraph with `صواب:` and `عند الخطأ:` |
| Evidence reference | `الدليل <L>-E03` | `الدليل والموضع / source locator: E01 — …` | in the question head (`E05/S05`) |
| Pass mark | `النجاح ٤ من ٥` in a Scoring heading | `نجاح 4/5` in the intro | `5 من 6 تحقق حد 80%` in the intro |
| Review card | `<L>-R01 • O1 • E02` (legacy `-F01`) | `# <L>-R01 \| O1 \| kind`, `وجه/ظهر`, `Front/Back`, `E01 •` line | `# R01 • OBJ1 • kind`, `أمام/خلف`, `Front/Back`, `E04/S04.` at the end |
| Activity | not read here (FND-AQD-05 matching) | `<L>-A01 • … • type • n • minutes`, items `<L>-A01-I01`, key `I01 → TEXT \| E03` | `<L>-A01 • … • OBJ1…`, cards `B1 •`, categories `T —`, key `B1=T، E03` |
| Evidence file | per lesson | `<L>-E01 • kind • SRC-Q4 …`, `-S01` guided reading, `-C01` case, `SRC-*` register, cross-reference map | not read yet (a separate JSON-source evidence document exists per three-lesson group) |

Option ids: the server grammar accepts `O01`/`T`/`F`, single-letter codes in either case (`A`, or `a` as the Advanced quizzes write them; accepted since 2026-12-08 so those ids are kept as written) or word codes (2–32 ASCII letters, digits, underscore, starting with a letter), unique per question.

Consequences: option ids and activity item ids are kept exactly as written (never renamed to `O01`); objective codes are `O1` or `OBJ1` and are not option ids; a short id gets the lesson prefix when the header says so.
