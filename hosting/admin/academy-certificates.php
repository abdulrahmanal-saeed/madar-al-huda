<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-review.php';
require_once __DIR__ . '/m4-preview.php';

/*
 * Certificate templates (M4-02 / REQ-049).
 *
 * A certificate is produced on the learner's own device. The template only chooses wording: a title and an optional
 * completion line in Arabic and English, built from a short list of known fields. It never carries a name or contact
 * detail, never a link or markup, and it can never replace the fixed disclaimer, which the app always prints.
 * The learner's name stays on the device: the template has no field for it and the server never receives it.
 *
 * Eligibility is the rule every shipped reader already applies (a track exam, a level final or the academy final
 * passed). A template may restate exactly that and nothing else; any other criterion needs a newer reader, so it is
 * refused with that reason. Future achievements are recorded as a limit, not invented here.
 *
 * Like the curriculum, a template is a private draft until previewed and confirmed (m4-preview.php). No reader fetches
 * it yet: the projection below has no route, so publishing one changes nothing a learner sees until a release adds it.
 */

const ACADEMY_CERTIFICATE_DOMAIN = 'academy.certificate';
const ACADEMY_CERTIFICATE_SCHEMA = 1;
/** The fields a line of wording may use; {scope} is the track, level or academy named in the certificate's language. */
const ACADEMY_CERTIFICATE_TOKENS = ['scope', 'date', 'id'];
/** Top-level fields a template may have. Everything else (name, email, disclaimer, links, ...) is refused. */
const ACADEMY_CERTIFICATE_FIELDS = ['schema', 'title', 'line', 'criteria'];
/** The only eligibility rules any shipped reader applies today. */
const ACADEMY_CERTIFICATE_CRITERIA = ['track' => 'track_exam_passed', 'level' => 'level_final_passed', 'academy' => 'academy_final_passed'];
/** The wording the app prints with no template; kept in step with certificate_content.dart by a test. */
const ACADEMY_CERTIFICATE_DEFAULT_TITLE = ['ar' => 'شهادة إتمام دراسة ذاتية', 'en' => 'Self-study Completion Certificate'];
const ACADEMY_CERTIFICATE_MAX_TEXT = 120;

function academyCertificateEvent(PDO $db, int $version, string $event, string $actor, string $detail = ''): void
{
    $db->prepare('INSERT INTO academy_m4_events(domain, subject, event, actor, detail, at) VALUES (?,?,?,?,?,?)')
        ->execute([ACADEMY_CERTIFICATE_DOMAIN, (string) $version, $event, $actor, mb_substr($detail, 0, 1000), time()]);
}

/** The template a learner's device would use when none is published. */
function academyCertificateDefault(): array
{
    return ['schema' => ACADEMY_CERTIFICATE_SCHEMA, 'title' => ACADEMY_CERTIFICATE_DEFAULT_TITLE, 'line' => ['ar' => '', 'en' => ''], 'criteria' => ACADEMY_CERTIFICATE_CRITERIA];
}

/** Normal form: fields in a fixed order, text trimmed. */
function academyCertificateNormalize(array $template): array
{
    $text = static fn (mixed $v): string => is_string($v) ? trim(preg_replace('/\s+/u', ' ', $v) ?? '') : '';
    $pair = static fn (mixed $v): array => ['ar' => $text(is_array($v) ? ($v['ar'] ?? '') : ''), 'en' => $text(is_array($v) ? ($v['en'] ?? '') : '')];
    return ['schema' => (int) ($template['schema'] ?? ACADEMY_CERTIFICATE_SCHEMA), 'title' => $pair($template['title'] ?? null), 'line' => $pair($template['line'] ?? null),
        'criteria' => is_array($template['criteria'] ?? null) ? $template['criteria'] : ACADEMY_CERTIFICATE_CRITERIA];
}

/** @return list<string> owner-readable reasons the template cannot be used; empty means it can. */
function academyCertificateErrors(array $raw): array
{
    $errors = [];
    foreach (array_keys($raw) as $field) {
        if (!in_array($field, ACADEMY_CERTIFICATE_FIELDS, true)) {
            $errors[] = "field \"{$field}\" is not allowed in a certificate template" . (in_array($field, ['name', 'learnerName', 'email', 'phone', 'location', 'deviceId'], true)
                ? ': personal details never appear in a template; the learner\'s name is typed and kept on the device' : ($field === 'disclaimer' ? ': the disclaimer is fixed and always printed by the app' : ''));
        }
    }
    if (($raw['schema'] ?? ACADEMY_CERTIFICATE_SCHEMA) !== ACADEMY_CERTIFICATE_SCHEMA) $errors[] = 'unknown template schema';
    $t = academyCertificateNormalize($raw);
    foreach (['title' => true, 'line' => false] as $name => $required) {
        foreach (['ar', 'en'] as $language) {
            $value = $t[$name][$language];
            if ($value === '') {
                if ($required) $errors[] = "{$name}.{$language} is required";
                elseif (($t[$name]['ar'] !== '') !== ($t[$name]['en'] !== '')) $errors[] = "{$name} needs both Arabic and English, or neither";
                continue;
            }
            if (mb_strlen($value) > ACADEMY_CERTIFICATE_MAX_TEXT) $errors[] = "{$name}.{$language} is longer than " . ACADEMY_CERTIFICATE_MAX_TEXT . ' characters';
            if (preg_match('/[<>]|https?:|www\.|\bmailto:|[\x00-\x08\x0B-\x1F]/iu', $value) === 1) $errors[] = "{$name}.{$language} may not contain markup, links or control characters";
            if ($language === 'ar' && preg_match('/\p{Arabic}/u', $value) !== 1) $errors[] = "{$name}.ar must be Arabic text";
            if ($language === 'en' && preg_match('/\p{Latin}/u', $value) !== 1) $errors[] = "{$name}.en must be English text";
            $stripped = preg_replace('/\{(' . implode('|', ACADEMY_CERTIFICATE_TOKENS) . ')\}/u', '', $value) ?? $value;
            if (preg_match('/[{}]/u', $stripped) === 1) {
                preg_match_all('/\{([^{}]*)\}/u', $value, $found);
                $bad = array_values(array_filter($found[1], static fn (string $f): bool => !in_array($f, ACADEMY_CERTIFICATE_TOKENS, true)));
                $errors[] = "{$name}.{$language} uses " . ($bad === [] ? 'unbalanced braces' : 'unknown field {' . implode('}, {', $bad) . '}')
                    . '; the known fields are {' . implode('}, {', ACADEMY_CERTIFICATE_TOKENS) . '}';
            }
        }
    }
    $given = $t['criteria'];
    $known = ACADEMY_CERTIFICATE_CRITERIA;
    ksort($given);
    ksort($known);
    if ($given !== $known) {
        $errors[] = 'criteria must be exactly the rules every reader applies (' . implode(', ', ACADEMY_CERTIFICATE_CRITERIA) . '); any other criterion needs a newer reader';
    }
    return array_values(array_unique($errors));
}

/** Fills the known fields of one line. Names never pass through here: the app adds the learner's name itself. */
function academyCertificateFill(string $text, array $values): string
{
    return preg_replace_callback('/\{(' . implode('|', ACADEMY_CERTIFICATE_TOKENS) . ')\}/u', static fn (array $m): string => (string) ($values[$m[1]] ?? ''), $text) ?? $text;
}

/**
 * The words printed on a certificate for one kind and language, from [template] (null = the app's own wording).
 * The disclaimer is deliberately absent: the app prints its fixed text whatever the template says.
 * @return array{title: string, line: string}
 */
function academyCertificateRender(?array $template, string $language, array $values): array
{
    $t = academyCertificateNormalize($template ?? academyCertificateDefault());
    return ['title' => academyCertificateFill($t['title'][$language], $values), 'line' => academyCertificateFill($t['line'][$language], $values)];
}

/** Synthetic certificates, one per kind and language, so the owner sees the words before anything is published. */
function academyCertificateSamples(?array $template): array
{
    $scopes = ['track' => ['ar' => 'الفقه — الطهارة', 'en' => 'Foundation — Purification'], 'level' => ['ar' => 'المستوى التأسيسي', 'en' => 'Foundation level'], 'academy' => ['ar' => 'أكاديمية مدار الهدى', 'en' => 'Madar Al-Huda Academy']];
    $out = [];
    foreach ($scopes as $kind => $scope) {
        foreach (['ar', 'en'] as $language) {
            $out[$kind][$language] = academyCertificateRender($template, $language, ['scope' => $scope[$language], 'date' => '2026-01-01', 'id' => 'MAH-SAMPLE-0000-0000']);
        }
    }
    return $out;
}

// ---- Versions: one open draft, one published, history kept.
function academyCertificateRow(PDO $db, int $version): ?array
{
    $q = $db->prepare('SELECT * FROM academy_certificate_templates WHERE version = ?');
    $q->execute([$version]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function academyCertificateByStatus(PDO $db, string $status): ?array
{
    $q = $db->prepare('SELECT * FROM academy_certificate_templates WHERE status = ?');
    $q->execute([$status]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function academyCertificateBody(array $row): array
{
    return academyCertificateNormalize((array) json_decode((string) $row['body'], true));
}

/** Opens the one private draft (a copy of the published template, or the app's own wording). */
function academyCertificateOpenDraft(PDO $db, array $user): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user): array {
        $draft = academyCertificateByStatus($db, 'draft');
        if ($draft !== null) return $draft;
        $live = academyCertificateByStatus($db, 'published');
        $body = $live === null ? academyCertificateDefault() : academyCertificateBody($live);
        $json = academyCanonical($body);
        $actor = academyActor($user);
        $db->prepare("INSERT INTO academy_certificate_templates(status, body, body_hash, revision, created_by, created_at, updated_by, updated_at) VALUES ('draft', ?, ?, 1, ?, ?, ?, ?)")
            ->execute([$json, hash('sha256', $json), $actor, time(), $actor, time()]);
        $row = academyCertificateByStatus($db, 'draft');
        academyCertificateEvent($db, (int) $row['version'], 'draft_opened', $actor);
        return $row;
    });
}

/** Replaces the draft's wording. Nothing is published. A stale [baseRevision] or any invalid field saves nothing. */
function academyCertificateSave(PDO $db, array $user, int $version, int $baseRevision, array $template): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $version, $baseRevision, $template): array {
        $row = academyCertificateRow($db, $version);
        if ($row === null || $row['status'] !== 'draft') throw new InvalidArgumentException('Only the open draft can be edited.');
        if ((int) $row['revision'] !== $baseRevision) throw new RuntimeException('This template changed while you were editing (now revision ' . $row['revision'] . '). Reload and try again.');
        $errors = academyCertificateErrors($template);
        if ($errors !== []) throw new InvalidArgumentException(implode('; ', $errors));
        $body = academyCertificateNormalize($template);
        $json = academyCanonical($body);
        $actor = academyActor($user);
        $db->prepare('UPDATE academy_certificate_templates SET body = ?, body_hash = ?, revision = revision + 1, updated_by = ?, updated_at = ? WHERE version = ?')
            ->execute([$json, hash('sha256', $json), $actor, time(), $version]);
        academyCertificateEvent($db, $version, 'draft_saved', $actor, 'revision ' . ($baseRevision + 1));
        return academyCertificateRow($db, $version);
    });
}

/** Discards the open draft the window was looking at ([$baseRevision]); a newer revision, or a newer draft, is never touched. */
function academyCertificateDiscard(PDO $db, array $user, int $version, int $baseRevision): void
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    academyTx($db, function () use ($db, $user, $version, $baseRevision): void {
        $row = academyCertificateRow($db, $version);
        if ($row === null || $row['status'] !== 'draft') throw new InvalidArgumentException('Only the open draft can be discarded.');
        if ((int) $row['revision'] !== $baseRevision) throw new RuntimeException('This template changed while you were looking at it (now revision ' . $row['revision'] . '). Reload; nothing was discarded.');
        m4PreviewRevokeSubject($db, ACADEMY_CERTIFICATE_DOMAIN, (string) $version);
        $db->prepare("UPDATE academy_certificate_templates SET status = 'archived', withdrawn_at = ?, withdrawn_by = ? WHERE version = ?")->execute([time(), academyActor($user), $version]);
        academyCertificateEvent($db, $version, 'draft_discarded', academyActor($user));
    });
}

/** A new draft carrying the wording of an earlier published template. Previewed and published like any other. */
function academyCertificateRollbackDraft(PDO $db, array $user, int $toVersion): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $toVersion): array {
        $old = academyCertificateRow($db, $toVersion);
        if ($old === null || $old['published_at'] === null) throw new InvalidArgumentException('Only a template that was published once can be restored.');
        $draft = academyCertificateByStatus($db, 'draft');
        if ($draft !== null) throw new InvalidArgumentException('Finish or discard the open draft first.');
        $actor = academyActor($user);
        $db->prepare("INSERT INTO academy_certificate_templates(status, body, body_hash, revision, created_by, created_at, updated_by, updated_at) VALUES ('draft', ?, ?, 1, ?, ?, ?, ?)")
            ->execute([$old['body'], $old['body_hash'], $actor, time(), $actor, time()]);
        $row = academyCertificateByStatus($db, 'draft');
        academyCertificateEvent($db, (int) $row['version'], 'rollback_drafted', $actor, "wording of version {$toVersion}");
        return $row;
    });
}

function academyCertificateSimulate(PDO $db, int $version): array
{
    $row = academyCertificateRow($db, $version);
    if ($row === null) throw new InvalidArgumentException('Unknown template version.');
    $body = academyCertificateBody($row);
    $errors = academyCertificateErrors($body);
    $live = academyCertificateByStatus($db, 'published');
    $before = $live === null ? null : academyCertificateBody($live);
    return [
        'ok' => $errors === [] && $row['status'] === 'draft', 'errors' => $row['status'] === 'draft' ? $errors : ['only the open draft can be published'],
        'before' => academyCertificateSamples($before), 'after' => academyCertificateSamples($body),
        'changed' => academyCertificateSamples($before) !== academyCertificateSamples($body),
        'disclaimer' => 'fixed: printed by the app on every certificate, whatever the template says',
        'name' => 'typed and kept on the device; not part of the template and never sent',
        'eligibility' => 'unchanged: ' . implode(', ', ACADEMY_CERTIFICATE_CRITERIA),
        'readers' => 'none yet: no shipped reader fetches templates, so publishing changes nothing learners see until a release adds it',
    ];
}

function academyCertificatePreviewParts(PDO $db, int $version, string $action): array
{
    $row = academyCertificateRow($db, $version) ?? throw new InvalidArgumentException('Unknown template version.');
    $live = academyCertificateByStatus($db, 'published');
    return [
        'revision' => $action === 'withdraw' ? ($live === null ? null : (string) $live['body_hash']) : (string) $row['body_hash'] . '#' . (int) $row['revision'],
        'assets' => [],
        'dependencies' => ['criteria' => ACADEMY_CERTIFICATE_CRITERIA, 'tokens' => ACADEMY_CERTIFICATE_TOKENS],
        'liveBase' => ['version' => $live === null ? null : (int) $live['version'], 'bodyHash' => $live === null ? null : (string) $live['body_hash']],
        'renderer' => m4PreviewRendererDescriptor('academy-certificates/1'),
        'audience' => ['learners' => 'synthetic-certificates', 'readers' => 'none-yet'],
        'schedule' => null,
    ];
}

function academyCertificatePreview(PDO $db, array $user, int $version, string $action): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (!in_array($action, ['publish', 'withdraw'], true)) throw new InvalidArgumentException('Unknown action.');
    if ($action === 'withdraw') {
        $live = academyCertificateByStatus($db, 'published') ?? throw new InvalidArgumentException('Nothing is published, so there is nothing to withdraw.');
        $version = (int) $live['version'];
        $simulation = ['ok' => true, 'errors' => [], 'before' => academyCertificateSamples(academyCertificateBody($live)), 'after' => academyCertificateSamples(null), 'changed' => true,
            'note' => 'Withdrawing returns every certificate to the wording the app prints on its own.'];
    } else {
        $simulation = academyCertificateSimulate($db, $version);
    }
    $parts = academyCertificatePreviewParts($db, $version, $action);
    $publication = m4PreviewPublication(ACADEMY_CERTIFICATE_DOMAIN, $action, $parts);
    $confirmation = $simulation['ok'] && $publication['allowed'] ? m4PreviewIssue($db, academyActor($user), ACADEMY_CERTIFICATE_DOMAIN, (string) $version, $action, $parts) : null;
    return ['action' => $action, 'version' => $version, 'simulation' => $simulation, 'confirmation' => $confirmation, 'publication' => $publication];
}

function academyCertificatePublish(PDO $db, array $user, int $version, string $token): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $version, $token): array {
        $row = academyCertificateRow($db, $version);
        if ($row === null || $row['status'] !== 'draft') throw new InvalidArgumentException('Only the open draft can be published.');
        $actor = academyActor($user);
        m4PreviewConsume($db, $actor, $token, ACADEMY_CERTIFICATE_DOMAIN, (string) $version, 'publish', academyCertificatePreviewParts($db, $version, 'publish'));
        $errors = academyCertificateErrors(academyCertificateBody($row));
        if ($errors !== []) throw new InvalidArgumentException(implode('; ', $errors));
        $live = academyCertificateByStatus($db, 'published');
        if ($live !== null) $db->prepare("UPDATE academy_certificate_templates SET status = 'archived', withdrawn_at = ?, withdrawn_by = ? WHERE version = ?")->execute([time(), $actor, $live['version']]);
        $db->prepare("UPDATE academy_certificate_templates SET status = 'published', published_at = ?, published_by = ? WHERE version = ?")->execute([time(), $actor, $version]);
        academyCertificateEvent($db, $version, 'published', $actor, $live === null ? '' : 'replaced ' . $live['version']);
        return ['version' => $version, 'status' => 'published'];
    });
}

function academyCertificateWithdraw(PDO $db, array $user, string $token): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $token): array {
        $live = academyCertificateByStatus($db, 'published') ?? throw new InvalidArgumentException('Nothing is published.');
        $version = (int) $live['version'];
        $actor = academyActor($user);
        m4PreviewConsume($db, $actor, $token, ACADEMY_CERTIFICATE_DOMAIN, (string) $version, 'withdraw', academyCertificatePreviewParts($db, $version, 'withdraw'));
        $db->prepare("UPDATE academy_certificate_templates SET status = 'archived', withdrawn_at = ?, withdrawn_by = ? WHERE version = ?")->execute([time(), $actor, $version]);
        academyCertificateEvent($db, $version, 'withdrawn', $actor);
        return ['version' => $version, 'status' => 'archived'];
    });
}

/** What a template-aware reader would fetch, or null. No route serves it yet. */
function academyCertificateLiveProjection(PDO $db): ?array
{
    $live = academyCertificateByStatus($db, 'published');
    if ($live === null) return null;
    $body = academyCertificateBody($live);
    return ['schema' => ACADEMY_CERTIFICATE_SCHEMA, 'version' => (int) $live['version'], 'title' => $body['title'], 'line' => $body['line']];
}
