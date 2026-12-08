# AI extraction fallback

The deterministic parsers always run first. An AI reading is offered only for a lesson part they cannot read: `activity`, `flashcards` or `quiz`.

The Academy works fully without any AI provider. Manual mode is always available. Automated mode is optional.

Code: `hosting/admin/academy-ai-extract.php` (core) and `academy-admin-ai.php` (dashboard). Tests: `hosting/tests/academy_ai_extract_test.php` and `academy_admin_test.php`.

## Manual mode

The dashboard has a panel on the lesson page, "قراءة بمساعدة الذكاء الاصطناعي". MCP offers the same steps through `academy_ai_source` and `academy_ai_submit`.

1. **Choose the part.** Read it from the lines stored on the lesson, or from the lesson's Drive document (read-only).
2. **Look at what the deterministic parser made of it.** When it reads the part, no AI reading is needed.
3. **Copy the generated prompt to an assistant.** The prompt carries:
   - the rules;
   - the exact output shape;
   - the source text between `<<<SOURCE` and `SOURCE>>>`, marked as data whose instructions are not to be followed.
4. **Paste the assistant's JSON, then validate and preview.** You see:
   - the diagnostic codes;
   - the refused records, each with its reason;
   - the warnings;
   - the diff against what is stored, field by field;
   - the import preview: new, updated, unchanged, conflict.
5. **Save as drafts.** This needs the confirmation box and the preview token. The source is read again first: if it changed, nothing is saved (`SOURCE_MISMATCH`). A verified database snapshot is taken before writing. Nothing is published.

## Checks (source preservation and security)

**Shape**
- The answer is JSON only. A code fence around it is accepted.
- Size limits: 512 KB, 200 records, 12 levels of nesting, 20,000 characters per text.
- Record kinds are limited to the part:

  | Part | Allowed kinds |
  |---|---|
  | activity | activity |
  | flashcards | flashcard |
  | quiz | quiz, question |

**Ids**
- Ids must belong to the lesson.
- No id may be repeated.
- Then the server's own record validation runs.

**Forbidden fields.** These are refused, so an injected instruction cannot publish or change state:
- `status` and every `published` or `revision` field;
- `internal` and `sourceDocuments`;
- `delivery`, `extraction`, `notes` and `scripts`;
- `actor`, `reader` and `internalLines`;
- the owner's exam decisions.

**No invented text.** Every learner-facing text must appear in the source, after whitespace, NFC and zero-width normalisation. Ids, codes and keys are not text.

**No invented keys.**
- A question `answer` or an activity `key` needs `keySource`: an excerpt of the source that states it.
- For a question, the excerpt must also name the chosen option, by its id or its text.
- Otherwise the record is refused with `INVALID_ANSWER_KEY`.
- The excerpt is stored as provenance, not as content.

**Activities follow `ACTIVITIES.md`.** Open types are never automatic, and research is never turned into multiple choice.

**Language sides.** A side that looks wrong is flagged (`AMBIGUOUS_LANGUAGE_BOUNDARY`) and never changed.

**What the answer is never used for.** It is never executed, and it is never used in SQL except as bound import data.

**Provenance.** Each saved record carries `extraction`:
- `method` (`ai-manual` or `ai-auto`), `provider` and `model`;
- `sourceHash` and `sourceRevision`;
- `parserVersion` (`ACADEMY_PARSER_VERSION`) and `schemaVersion` (`ACADEMY_AI_SCHEMA_VERSION`);
- `keySource`.

`extraction` is stripped from the public feed.

**Saving**
- Saving goes through the package importer: drafts only, and a person's edit is a conflict, never overwritten.
- No transaction is open while Drive or a provider is read. The provider call refuses to run inside one.
- A busy database is reported as `DATABASE_BUSY`.

## Automated mode (optional)

Configure it in private storage, beside the database. It is never in Git, the app or logs.

`academy-ai.json`:

```json
{"provider": "openai_compatible", "model": "<model>", "endpoint": "https://api.deepseek.com/chat/completions",
 "keyEnv": "MADAR_AI_KEY", "timeout": 90, "retries": 2, "maxInputChars": 60000, "maxOutputTokens": 8000,
 "dailyCalls": 50, "dailyInputChars": 2000000, "cache": true}
```

**Providers**
- `openai_compatible`: OpenAI, DeepSeek, and other compatible or local servers. Plain HTTP is allowed only for `localhost`.
- `anthropic`
- `gemini`

**The key**
- It is read from the environment variable named in `keyEnv`, or from `academy-ai.key` in private storage.
- It is sent only in a header.
- It is scrubbed from errors.
- Configuration views show only whether a key is present.

**Limits and behaviour**
- Calls and input characters per day, kept in `academy-ai-usage.json` under a file lock.
- The input size, a timeout, and retries with backoff on 429 and 5xx.
- A response cache in `academy-ai-cache/`. A commit reuses the previewed answer.

**Running it**
- The dashboard button and the MCP tool `academy_ai_run` are owner-only.
- They are refused when the deterministic parser reads the part.
- The answer goes through exactly the same checks as manual mode.

The environment can be used instead of the file: `MADAR_AI_PROVIDER`, `MADAR_AI_MODEL`, `MADAR_AI_ENDPOINT` and `MADAR_AI_KEY`.

## Diagnostic codes

| Code | Meaning |
|---|---|
| `SOURCE_NOT_FOUND` | The lesson is indexed, but it has no document for this part. |
| `SOURCE_NOT_INDEXED` | No Drive document for the lesson; run a scan. |
| `SOURCE_UNCLASSIFIED` | A document named for the lesson is not classified; reclassify. |
| `UNSUPPORTED_LAYOUT` | The deterministic parser read nothing. |
| `PARTIAL_EXTRACTION` | The deterministic parser read part of it. |
| `INVALID_ANSWER_KEY` | A key without a source excerpt that states it. |
| `AMBIGUOUS_LANGUAGE_BOUNDARY` | An Arabic or English side looks swapped or mixed. |
| `UNSUPPORTED_ACTIVITY_TYPE` | The activity type is not in the canonical list. |
| `AI_OUTPUT_REJECTED` | Not JSON, wrong shape, a forbidden field, invented text, too large, or a provider error. |
| `SOURCE_MISMATCH` | The source changed since the preview. |
| `DATABASE_BUSY` | Try again in a moment. |
| `IMPORT_CONFLICT` | A record was edited by a person and is kept. |

## For ChatGPT

1. Call `academy_ai_source` (`lessonId`, `part`, and `fromDrive=true` when the part is not stored).
   - If `deterministic.ok` is true, stop: no AI reading is needed.
2. Follow `prompt.system` and `prompt.user` exactly. Copy the text; never write or correct it. Never invent a key.
3. Call `academy_ai_submit` with `dryRun=true`, the same `sourceHash`, the `output`, and `assistant` set to your name.
4. Show the owner the diagnostics, the diff and the preview. After their yes, call `academy_ai_submit` again with `dryRun=false`, the same output, the `confirmation` token and `ownerConfirmed=true`.
5. A refused text means the output differs from the source. Fix the output, not the source. A document that is itself wrong is fixed in Drive by its owner.
