<?php
declare(strict_types=1);

/*
 * Stable identifiers for Hisn al-Muslim topics.
 *
 * A topic's identity must never be its position in the list: topics are reordered, inserted and deleted, and a verified link from the hadith
 * encyclopedia has to keep opening the topic it was written for. Topics carry an `id` (the seed's topics already do, e.g. "daily"); this module
 * makes sure every topic has one, and never changes one that exists.
 *
 *   - a topic without an id gets one derived from its own content (titles and chapter list), `hisn-<10 hex>`, with a `-2`, `-3`… suffix only if two
 *     different topics would derive the same one;
 *   - an existing id is never rewritten; nothing else about a topic (content, order, references) changes except that `id` is added first;
 *   - hisnIdsMigrate() applies this once to the stored draft AND the published library (so a published copy and the draft agree on the id of the
 *     same topic), recorded in the `maintenance` table; it is safe to run again and when several requests arrive together.
 */

const HISN_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D';

/** What identifies a topic's content, whatever its position. */
function hisnTopicKey(array $topic): string
{
    $title = is_array($topic['title'] ?? null) ? $topic['title'] : [];
    $chapters = is_array($topic['chapterIds'] ?? null) ? array_values($topic['chapterIds']) : [];
    return json_encode([(string) ($title['ar'] ?? ''), (string) ($title['en'] ?? ''), $chapters], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
}

function hisnDerivedId(array $topic): string
{
    return 'hisn-' . substr(hash('sha256', hisnTopicKey($topic)), 0, 10);
}

/**
 * Gives every topic without an id one, keeping existing ids, content and order. [$reference] is another list of topics (the draft, when the
 * published list is being completed): a topic with the same content takes the reference's id, so both copies agree.
 *
 * @return array the payload, changed only if a topic lacked an id
 */
function hisnTopicsEnsureIds(array $payload, ?array $reference = null): array
{
    $topics = $payload['adhkar']['hisn']['topics'] ?? null;
    if (!is_array($topics) || !array_is_list($topics)) return $payload;
    $used = [];
    foreach ($topics as $topic) if (is_array($topic) && is_string($topic['id'] ?? null)) $used[$topic['id']] = true;
    $byKey = [];
    foreach ($reference ?? [] as $topic) if (is_array($topic) && is_string($topic['id'] ?? null)) $byKey[hisnTopicKey($topic)] ??= $topic['id'];
    foreach ($topics as $i => $topic) {
        if (!is_array($topic) || (is_string($topic['id'] ?? null) && $topic['id'] !== '')) continue;
        $id = $byKey[hisnTopicKey($topic)] ?? null;
        if ($id === null || isset($used[$id])) {
            $base = hisnDerivedId($topic);
            $id = $base;
            for ($n = 2; isset($used[$id]); $n++) $id = $base . '-' . $n;
        }
        $used[$id] = true;
        $topics[$i] = ['id' => $id] + $topic;
    }
    $payload['adhkar']['hisn']['topics'] = $topics;
    return $payload;
}

/** The topic's id exactly as stored, or null when it has none (never a position). */
function hisnTopicId(array $topic): ?string
{
    return is_string($topic['id'] ?? null) && preg_match(HISN_ID_PATTERN, $topic['id']) === 1 ? $topic['id'] : null;
}

/** Applies hisnTopicsEnsureIds to the stored draft and published library once. Idempotent. */
function hisnIdsMigrate(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec('CREATE TABLE IF NOT EXISTS maintenance (name TEXT PRIMARY KEY, applied_at INTEGER NOT NULL)');
    $applied = static fn (): bool => (bool) $db->query("SELECT 1 FROM maintenance WHERE name = 'hisn-topic-ids-v1'")->fetchColumn();
    if (!$applied() && (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'library'")->fetchColumn()) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            if (!$applied()) {
                $row = $db->query('SELECT draft, published FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
                if ($row !== false) {
                    $decode = static fn (mixed $raw): ?array => is_string($raw) && $raw !== '' ? (json_decode($raw, true, 64) ?: null) : null;
                    $draft = $decode($row['draft']);
                    $published = $decode($row['published']);
                    $newDraft = $draft === null ? null : hisnTopicsEnsureIds($draft);
                    $reference = $newDraft['adhkar']['hisn']['topics'] ?? [];
                    $newPublished = $published === null ? null : hisnTopicsEnsureIds($published, $reference);
                    if ($newDraft !== null && $newDraft !== $draft) {
                        $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([encode($newDraft)]);
                    }
                    if ($newPublished !== null && $newPublished !== $published) {
                        $db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([encode($newPublished)]);
                    }
                }
                $db->prepare("INSERT INTO maintenance(name, applied_at) VALUES ('hisn-topic-ids-v1', ?)")->execute([time()]);
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->exec('ROLLBACK');
            throw $error;
        }
    }
    $done[$db] = true;
}
