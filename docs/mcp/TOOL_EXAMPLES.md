# Tool Examples

All examples are synthetic. Replace ids with real ones resolved by `catalog_resolve_id`.

## A. Discover the creed lessons

```json
{"name":"catalog_search","arguments":{"query":"العقيدة","contentType":"academy_lesson","publicationStatus":"published","limit":50}}
```

The answer is summaries. To read text:

```json
{"name":"catalog_get_item","arguments":{"id":"academy_lesson:FND-AQD-01","includeText":true}}
```

Children of a track/season/chapter:

```json
{"name":"catalog_get_children","arguments":{"parentId":"academy_track:AQD","limit":50}}
```

## B. Link Ayat al-Kursi to a hadith, a dhikr, a name and a lesson

1. Resolve everything:

```json
{"name":"catalog_resolve_ids","arguments":{"references":["2:255","mh:nawawi-1","morning-1","name-1","FND-AQD-01"]}}
```

2. Review existing links:

```json
{"name":"relationships_get_for_content","arguments":{"contentType":"quran_verse","contentId":"2:255"}}
```

3. Validate a batch (nothing saved):

```json
{"name":"relationships_validate_batch","arguments":{"payload":{"schemaVersion":2,"relationships":[
 {"sourceType":"quran_verse","sourceId":"2:255","targetType":"hadith","targetId":"mh:nawawi-1","relationType":"supporting_evidence",
  "description":{"ar":"…","en":"…"},"evidence":[{"reference":"…","note":{"ar":"","en":""}}]},
 {"sourceType":"quran_verse","sourceId":"2:255","targetType":"adhkar","targetId":"morning-1","relationType":"thematic",
  "description":{"ar":"…","en":"…"}}
]}}}
```

4. Preview and get the token:

```json
{"name":"relationships_preview_batch","arguments":{"payload":{…same…}}}
```

5. Commit the exact payload after the owner says yes:

```json
{"name":"relationships_commit_batch","arguments":{"payload":{…same…},"confirmation":"rt2.…","ownerConfirmed":true}}
```

The result has `saved: true`, `published: false`, and the persisted records.

## C. Import a package

```json
{"name":"relationships_import_contract","arguments":{}}
```

```json
{"name":"relationships_preview_import","arguments":{"package":{"schemaVersion":2,"importManifest":{"schemaVersion":2},"newRelationships":[…]}}}
```

Check `counts.duplicates`, `counts.unresolved`, `counts.invalid`, then:

```json
{"name":"relationships_commit_import","arguments":{"package":{…same…},"confirmation":"rt2.…","ownerConfirmed":true}}
```

## D. Coverage

```json
{"name":"knowledge_graph_overview","arguments":{}}
{"name":"knowledge_graph_section_coverage","arguments":{}}
{"name":"knowledge_graph_import_readiness","arguments":{}}
```

Every ratio returns `numerator`, `denominator`, `value`, `calculation`.

## E. Unresolved reference

```json
{"name":"relationships_preview_import","arguments":{"package":{… "newRelationships":[{"sourceType":"hadith","sourceId":"mh:does-not-exist",…}]}}}
```

The preview reports `outcome: "unresolved"`. Commit queues it under `catalog_list_unresolved`; no hadith and no link is created.

## F. Eghtanem Waqtak

```json
{"name":"catalog_get_eligible_content","arguments":{"availableMinutes":10,"topic":"الصبر","language":"ar","mode":"any"}}
```

If a record has no duration, it is not returned for a finite time window; it is not estimated. Drafts require `includeDrafts: true` and are for preparation only.

## G. Graph

```json
{"name":"relationships_get_graph","arguments":{"contentType":"quran_verse","contentId":"2:255","depth":2,"maxNodes":40,"maxEdges":80}}
{"name":"relationships_find_path","arguments":{"fromType":"quran_verse","fromId":"2:255","toType":"academy_lesson","toId":"FND-AQD-01","maxDepth":3}}
```

## H. Topics

```json
{"name":"topics_search","arguments":{"query":"الصَّبْر"}}
{"name":"topics_preview_content_mapping","arguments":{"mappings":[{"contentType":"article","originalId":"article-1","topicId":"sabr"}]}}
{"name":"topics_commit_content_mapping","arguments":{"mappings":[…same…],"confirmation":"rt2.…","ownerConfirmed":true}}
```

## Rules an assistant must follow

1. Resolve before linking.
2. Show the preview; do not commit without an explicit owner yes.
3. Never invent evidence, ids, durations, review states or publication states.
4. Never create a second copy of a legacy link.
5. `thematic` is not evidence.
6. MCP can save drafts only.
