# MCP V2 Production Audit

Date: 9 December 2026
Production endpoint: `https://quran.abdulrahmanalsaeed.com` (MCP namespace `personal_quran_abdulrahmanalsaee`)
Branch under repair: `fix/mcp-v2-production-hardening`

## Live baseline (read-only)

| Measure | Value |
|---|---:|
| MCP tools | 198 |
| Catalog records | 71,794 |
| Published catalog records | 7,933 |
| Hadith records | 48,300 |
| Relationships | 654 |
| Legacy hadith relationships | 649 |
| Legacy academy relationships | 5 |
| Published relationships | 189 |
| Draft relationships | 465 |
| Topics | 23 (all `proposed`) |
| Content-topic mappings | 0 |
| Published academy lessons | 360 |
| Ready academy audio slots | 720 |
| Ready academy subtitle slots | 720 |
| Ready academy video slots | 62 |
| Ready academy media without a recorded duration | 0 |

The numbers are a snapshot, not constants in code. Every report recomputes them.

## Confirmed defects

1. **Resolver:** `mh:nawawi-1`, `seerah/s1/ep1`, `QTJ-001` returned `NOT_FOUND`.
2. **Broken legacy relationships:** 11, all `legacy_hadith`, all `target: NOT_FOUND`.
3. **Academy media:** catalog showed `availableMedia: []` and null durations even though the media store had ready active files.
4. **Readiness:** published relationship numerator was 0 instead of 189 because it only queried the new table and ignored legacy adapters.
5. **Catalog coverage:** actual records covered 22 types; prophet story records and some derived types were not discoverable.
6. **Eghtanem:** topic query returned zero because the taxonomy has no mappings yet; that part is data production, not a filter bug.
7. **Performance:** the prior 3,000/2,000 test was not representative of 71k+ records.

## Decisions

- No content or relationship is rewritten by this audit.
- No topic or relationship is auto-approved.
- Unknown identifiers stay unresolved; no placeholder records.
- Production is not modified by the audit or tests.
