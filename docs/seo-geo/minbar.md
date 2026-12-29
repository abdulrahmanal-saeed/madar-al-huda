# Friday sermons (minbar) · administration and app

Madar Al-Huda admins access /admin/?section=minbar through Library. Arabic editing, English navigation label only. No separate public HTML page, sitemap entry, structured data or translated sermons. Both app feeds expose only released revisions via library.minbar. A local Thursday reminder is opt-in. An offline device can retain its last successful library snapshot until refresh.

The existing private library.sqlite3 gains minbar_sources, minbar_sermons, minbar_history, minbar_sync and minbar_origin on first authorized use. Each Friday has at most one entry per source. Editors create or revise drafts. Owners manage source availability. Reviewers and owners can attest to source and rights checks, approve internally or archive. Approval applies only to the saved revision. Editing returns it to draft. Only the owner can publish the approved revision with an explicit rights attestation in minbar_releases. Disable a source, archive a sermon or edit its text to remove it from subsequent feeds. Revisions retain private snapshots, staff ID and time. Automatic imports use actor 0 and the audit name minbar-sync. The admin audit log stores identifiers rather than sermon text. Do not expose history to app clients.

## Daily draft collection

The minbar-daily workflow runs on main at 05:17 UTC or by manual dispatch. Deploy the matching admin PHP files first. It uses the existing Hostinger SSH settings and pinned host key. Only enabled UAE collection runs on GitHub. Egypt returned HTTP 403 to GitHub and Hostinger on 2026-12-29. Run the same collector with --sources eg on an authorized local device and send the resulting UTF-8 JSON via stdin to the private minbar-sync.php import command over verified SSH. Scheduling on a personal device requires the owner’s choice. Method and browser dependencies are pinned in the workflow. Public pages never run in the job holding SSH credentials. A CLI-only receiver checks source state again, parses up to two recent archive entries per source, and persists private drafts. No automatic publication, translation, transcription or PDF fallback.

The import screen shows the last result by source. A changed URL for a known date, or a manually created entry, raises a conflict. A changed text on the same URL stays separate for comparison. Check the revised saved fields before marking the change reviewed. Existing drafts, approvals and archives are never silently replaced. The job reports partial failures with a nonzero exit after storing successful records. Investigate SSH or dependency errors in the workflow log. Disable a source in the admin to pause it. The rolling sample permits 21 days back and 7 days ahead. Older corrections require manual review.

Local smoke test from the repository root with the workflow dependencies and Chromium installed (use a private temporary directory outside web roots for the JSON).

    python hosting/tools/minbar_collect.py /tmp/minbar-sample.json
    php hosting/admin/minbar-sync.php test < /tmp/minbar-sample.json
    php hosting/tests/minbar_sync_test.php
    python -m unittest discover -s hosting/tests -p minbar_collect_test.py

Test mode uses an in-memory database. No live deployment or remote SSH run was performed.

## Supplementary transcripts

The [Khutabaa archive](https://khutabaa.com/ar/khutub/haramyn) includes other venues too. Eight written entries sampled across four consecutive Fridays had both sermon sections and Saturday publication dates. Match the official speaker and delivery date before comparing wording. This is evidence of recurring coverage, not confirmation of official status, licensing or future availability. These sources do not participate in automated ingestion.

| Friday in December 2026 | Makkah speaker | Madinah speaker |
| --- | --- | --- |
| 4 | [السديس](https://khutabaa.com/ar/article/فقه-مقاصد-الشرع) | [المهنا](https://khutabaa.com/ar/article/فضائل-الإسلام-ومحاسنه) |
| 11 | [الجهني](https://khutabaa.com/ar/article/قل-هو-الله-أحد) | [أحمد الحذيفي](https://khutabaa.com/ar/article/شرف-العبودية-لله) |
| 18 | [ابن حميد](https://khutabaa.com/ar/article/ليس-منا-من-لم-يوقر-كبيرنا3) | [علي الحذيفي](https://khutabaa.com/ar/article/ادعوني-أستجب-لكم2) |
| 25 | [خياط](https://www.khutabaa.com/ar/article/الاستجابة-لله-حياة-القلوب) | [الثبيتي](https://khutabaa.com/index.php/ar/article/أطوار-خلق-الإنسان-ودلالاتها) |

The import tab accepts one UTF-8 JSON object via paste or file. Mandatory fields are source, friday (YYYY-MM-DD), title and url. Optional fields are preacher, first_part, second_part and transcript_url. Both parts must be present together for text approval. An empty pair means link only. Main URL must use the selected official host. Supplemental URLs are references only, never fetched by this module.

## Source checks
- [Egypt](https://awkafonline.gov.eg/friday-sermon) and [UAE](https://www.awqaf.gov.ae/khutba-archive) have written samples. Exclude Egyptian preacher guides.
- [Makkah](https://haramain.prh.gov.sa/ar/speeches/146605) and [Madinah](https://haramain.prh.gov.sa/ar/speeches/146868) samples offered video. The [Makkah archive](https://qurangallery.com/maktabah/book/37755/p/1) has both parts in the 4 Muharram 1432 sermon. [Sheikh Al-Qasim](https://a-alqasim.com/khotab/14470516/) has the written Madinah sermon of 16 Jumada I 1447. Neither establishes weekly coverage or redistribution rights. Match venue, preacher, date and text before associating sources. Do not reconstruct missing text.

Local verification uses php hosting/tests/minbar_test.php with synthetic in-memory SQLite data and rendered PHP views. The hosting deployment and schema initialization succeeded on 2026-12-29.
