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
