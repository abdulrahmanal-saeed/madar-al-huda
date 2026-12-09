# Topics & Semantic Classification

Implementation: `hosting/admin/topics.php`; tools `topics_*`.

## 1. Purpose

Topics organize content. They are not religious rulings and never replace a scholarly review. A topic label says “this content is about patience”, not “this is the ruling on patience”.

## 2. Record

```
id                 stable lowercase slug (a-z0-9_-)
title.ar / title.en  required
description.ar/en   optional
parentTopicId       optional; must exist; no cycles
synonyms[]          Arabic/English aliases
relatedTopics[]     must exist
classificationRules[]  free rules for editors
revision            integer, optimistic concurrency
reviewStatus        proposed | pending | approved | rejected | deprecated
origin              bootstrap_examples | import | dashboard
```

The table is `topics`; mappings are `content_topic_map(content_type, original_id, topic_id, confidence, origin)`.

## 3. Bootstrap and import

The brief listed 23 example topics. They are inserted **once**, only when the table is empty, with `reviewStatus: proposed`, `origin: bootstrap_examples`. They are not an approved taxonomy. The approved taxonomy is imported from the Content Relationships project via `topics-taxonomy.json`; an imported topic replaces the same id and keeps its own `reviewStatus`. An approved taxonomy is never mixed with a fresh bootstrap.

## 4. Arabic search

`catalogFold()` removes tashkeel and tatweel and normalizes alef/ya/ta-marbuta for matching only. It never writes the folded form back. `topics_search` also searches English titles and synonyms.

## 5. Tools

| Tool | Purpose |
|---|---|
| `topics_overview` | count and review-status distribution |
| `topics_list/search/get/get_children/get_related` | discovery |
| `topics_get_content` | content mapped to a topic; each reference resolved or its failure code |
| `topics_get_coverage` | count per topic + auditable mapping ratio |
| `topics_validate` | validate without saving |
| `topics_preview_upsert` / `topics_commit_upsert` | preview token then draft save |
| `topics_preview_content_mapping` / `topics_commit_content_mapping` | mapping preview/commit |
| `topics_find_duplicates` | shared folded title/synonym (review list) |
| `topics_list_unclassified_content` | content with no mapping |
| `topics_export` | re-importable taxonomy + mappings |

Writes require `ownerConfirmed: true` and the preview token. `topics_commit_upsert` does not publish anything. Setting `reviewStatus: approved` in a payload is a data entry, not a scholarly approval; the dashboard says so. There is no MCP tool that approves a topic.

## 6. Mapping rules

- The content must resolve in the catalog; an unknown id is refused.
- The topic must exist.
- One content record may map to several topics.
- Mapping does not change the source record; it only records the classification.
- Unclassified content is reported, not auto-classified. No AI output is applied automatically.

## 7. Coverage

`topics_get_coverage` returns:

```
topics, mappedContent (sum of per-topic counts), perTopic[{id,title,content}],
coverage {numerator: records with ≥1 mapping, denominator: all catalog records,
          value, calculation}
```

A record mapped twice counts once in the overall numerator and once in each topic's count.
