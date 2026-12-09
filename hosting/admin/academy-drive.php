<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';

/*
 * Google Drive source for the Academy (CMP-05). Read-only.
 *
 *  - Access is a Google service account with the single scope drive.readonly. The owner shares the Academy
 *    folder with the service account's e-mail address ("Viewer"). The key file is uploaded to the host by the
 *    owner (outside the web root, mode 0600); it never enters the repository, a chat, the database or a log.
 *  - Only fixed Google hosts are ever called; file and folder ids are validated before they enter a URL.
 *  - A scan mirrors the folder tree into academy_drive_files (id, name, path, revision markers). It never
 *    changes content. Jobs are resumable: the cursor lives in the database and each run has a time/call budget.
 *  - Transient failures (429, 5xx, network) retry with exponential backoff; everything else fails once and is
 *    recorded against the file so it can be retried on purpose.
 */

const ACADEMY_DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.readonly';
const ACADEMY_DRIVE_FOLDER_MIME = 'application/vnd.google-apps.folder';
const ACADEMY_DRIVE_DOC_MIME = 'application/vnd.google-apps.document';
const ACADEMY_DRIVE_MAX_ATTEMPTS = 5;
const ACADEMY_DRIVE_MAX_DEPTH = 8;
const ACADEMY_DRIVE_MAX_FILES = 20000;
const ACADEMY_DRIVE_MAX_DOC_BYTES = 8 * 1024 * 1024;

function academyDriveId(string $id): bool
{
    return preg_match('/^[A-Za-z0-9_-]{10,128}$/', $id) === 1;
}

/** Where the owner puts the service-account key: a constant, an environment variable, or next to the database. */
function academyDriveCredentialsPath(?string $dbDir = null): string
{
    if (defined('ACADEMY_DRIVE_CREDENTIALS')) return (string) constant('ACADEMY_DRIVE_CREDENTIALS');
    $env = getenv('MADAR_DRIVE_CREDENTIALS');
    if (is_string($env) && $env !== '') return $env;
    // Next to library.sqlite3: the private folder outside the web root (storage()). Never inside the web root.
    $dir = $dbDir ?? (function_exists('storage') ? storage() : (defined('DB_DIR') ? (string) constant('DB_DIR') : __DIR__));
    return rtrim($dir, '/') . '/drive-service-account.json';
}

/** What the dashboard may say about the setup without revealing anything secret. */
function academyDriveSetupStatus(?string $path = null): array
{
    $path ??= academyDriveCredentialsPath();
    if (!is_file($path)) return ['configured' => false, 'reason' => 'no key file at the expected place on the host'];
    clearstatcache(true, $path);
    $perms = @fileperms($path);
    $warn = $perms !== false && ($perms & 0o077) !== 0 ? 'the key file is readable by other users; set it to 0600' : '';
    $json = json_decode((string) @file_get_contents($path), true);
    if (!is_array($json) || ($json['type'] ?? '') !== 'service_account' || !isset($json['client_email'], $json['private_key'])) {
        return ['configured' => false, 'reason' => 'the key file is not a service-account key'];
    }
    return ['configured' => true, 'shareWith' => (string) $json['client_email'], 'scope' => ACADEMY_DRIVE_SCOPE, 'warning' => $warn];
}

/** Source of Drive data. The real one talks to Google; tests use academyFakeDrive. */
interface AcademyDriveClient
{
    /** @return array{files: list<array<string, mixed>>, next: ?string} one page of a folder's children */
    public function listFolder(string $folderId, ?string $pageToken): array;
    /** @return array<string, mixed> the Google Docs API document JSON */
    public function exportDocument(string $fileId): array;
    /** Streams a binary file to $path; returns the byte count. Refuses to exceed $maxBytes. */
    public function downloadTo(string $fileId, string $path, int $maxBytes): int;

    /**
     * Appends bytes [$offset, $offset + $length) of a file to $path (a partial download), so a large file arrives over
     * several calls and a broken connection resumes where it stopped. Returns the number of bytes appended (0 at the end).
     */
    public function downloadRange(string $fileId, string $path, int $offset, int $length): int;
}

/** Calls $work, retrying transient failures with exponential backoff (and jitter). */
function academyDriveRetry(callable $work, ?callable $sleep = null, int $attempts = ACADEMY_DRIVE_MAX_ATTEMPTS): mixed
{
    $sleep ??= static function (float $s): void { usleep((int) ($s * 1_000_000)); };
    for ($try = 1;; $try++) {
        try {
            return $work();
        } catch (AcademyDriveTransient $e) {
            if ($try >= $attempts) throw new RuntimeException('Drive kept failing after ' . $try . ' attempts: ' . $e->getMessage());
            $sleep(min(30.0, 0.5 * (2 ** ($try - 1))) + mt_rand(0, 250) / 1000);
        }
    }
}

final class AcademyDriveTransient extends RuntimeException {}

/** Production client: service-account JWT, REST calls over curl. $http is injectable for tests. */
final class AcademyGoogleDrive implements AcademyDriveClient
{
    private ?string $token = null;
    private int $tokenUntil = 0;
    /** @var callable */
    private $http;
    /** @var callable */
    private $sleep;

    public function __construct(private readonly array $key, ?callable $http = null, ?callable $sleep = null)
    {
        $this->http = $http ?? [self::class, 'curl'];
        $this->sleep = $sleep ?? static function (float $s): void { usleep((int) ($s * 1_000_000)); };
    }

    public static function fromFile(string $path, ?callable $http = null): self
    {
        $key = json_decode((string) @file_get_contents($path), true);
        if (!is_array($key) || ($key['type'] ?? '') !== 'service_account') throw new RuntimeException('Drive is not configured');
        return new self($key, $http);
    }

    /** Signed JWT assertion for the token endpoint (RS256). Exposed for tests. */
    public function assertion(int $now): string
    {
        $b64 = static fn(string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_UNESCAPED_SLASHES));
        $claims = $b64(json_encode(['iss' => $this->key['client_email'], 'scope' => ACADEMY_DRIVE_SCOPE,
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600], JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (!openssl_sign("{$head}.{$claims}", $signature, (string) $this->key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Drive key could not sign');
        }
        return "{$head}.{$claims}." . $b64($signature);
    }

    private function accessToken(): string
    {
        if ($this->token !== null && time() < $this->tokenUntil - 60) return $this->token;
        $body = http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $this->assertion(time())]);
        [$status, $raw] = ($this->http)('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'], $body, null);
        $json = json_decode((string) $raw, true);
        if ($status !== 200 || !is_array($json) || !isset($json['access_token'])) throw new RuntimeException("Drive sign-in failed (HTTP {$status})");
        $this->token = (string) $json['access_token'];
        $this->tokenUntil = time() + (int) ($json['expires_in'] ?? 3000);
        return $this->token;
    }

    /** @return array{0:int,1:string} */
    private function call(string $url, ?string $sinkPath = null): array
    {
        if (preg_match('#^https://(www\.googleapis\.com|docs\.googleapis\.com)/#', $url) !== 1) throw new RuntimeException('Refusing to call a host that is not Google');
        return academyDriveRetry(function () use ($url, $sinkPath): array {
            [$status, $raw] = ($this->http)('GET', $url, ['Authorization: Bearer ' . $this->accessToken()], null, $sinkPath);
            if ($status === 429 || $status >= 500 || $status === 0) throw new AcademyDriveTransient("HTTP {$status}");
            if ($status === 401) { $this->token = null; throw new AcademyDriveTransient('HTTP 401'); }
            if ($status >= 400) throw new RuntimeException("Drive refused the request (HTTP {$status})");
            return [$status, (string) $raw];
        }, $this->sleep);
    }

    public function listFolder(string $folderId, ?string $pageToken): array
    {
        if (!academyDriveId($folderId)) throw new InvalidArgumentException('invalid folder id');
        $query = ['q' => "'{$folderId}' in parents and trashed = false", 'pageSize' => 100, 'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true', 'orderBy' => 'name',
            'fields' => 'nextPageToken,files(id,name,mimeType,modifiedTime,version,md5Checksum,size)'];
        if ($pageToken !== null && $pageToken !== '') $query['pageToken'] = $pageToken;
        [, $raw] = $this->call('https://www.googleapis.com/drive/v3/files?' . http_build_query($query));
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new RuntimeException('Drive answered with something that is not JSON');
        return ['files' => (array) ($json['files'] ?? []), 'next' => $json['nextPageToken'] ?? null];
    }

    public function exportDocument(string $fileId): array
    {
        if (!academyDriveId($fileId)) throw new InvalidArgumentException('invalid file id');
        [, $raw] = $this->call('https://docs.googleapis.com/v1/documents/' . rawurlencode($fileId) . '?includeTabsContent=true');
        if (strlen($raw) > ACADEMY_DRIVE_MAX_DOC_BYTES) throw new RuntimeException('document is larger than the import limit');
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new RuntimeException('Docs answered with something that is not JSON');
        return $json;
    }

    public function downloadTo(string $fileId, string $path, int $maxBytes): int
    {
        if (!academyDriveId($fileId)) throw new InvalidArgumentException('invalid file id');
        $this->call('https://www.googleapis.com/drive/v3/files/' . rawurlencode($fileId) . '?alt=media&supportsAllDrives=true', $path);
        $size = (int) @filesize($path);
        if ($size > $maxBytes) { @unlink($path); throw new RuntimeException('file is larger than the allowed size'); }
        return $size;
    }

    public function downloadRange(string $fileId, string $path, int $offset, int $length): int
    {
        if (!academyDriveId($fileId)) throw new InvalidArgumentException('invalid file id');
        if ($offset < 0 || $length < 1) throw new InvalidArgumentException('invalid range');
        $url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($fileId) . '?alt=media&supportsAllDrives=true';
        $chunk = $path . '.chunk';
        try {
            $status = academyDriveRetry(function () use ($url, $offset, $length, $chunk): int {
                [$status] = ($this->http)('GET', $url, ['Authorization: Bearer ' . $this->accessToken(), 'Range: bytes=' . $offset . '-' . ($offset + $length - 1)], null, $chunk);
                if ($status === 429 || $status >= 500 || $status === 0) throw new AcademyDriveTransient("HTTP {$status}");
                if ($status === 401) { $this->token = null; throw new AcademyDriveTransient('HTTP 401'); }
                return $status;
            }, $this->sleep);
            if ($status === 416) return 0; // past the end: the file is complete
            if ($status >= 400) throw new RuntimeException("Drive refused the request (HTTP {$status})");
            // A server that ignores Range answers 200 with the whole file: only usable from the start.
            if ($status === 200 && $offset > 0) throw new RuntimeException('Drive ignored the byte range; the download restarts from the beginning');
            $got = (int) @filesize($chunk);
            $in = fopen($chunk, 'rb');
            $out = fopen($path, 'ab');
            if ($in === false || $out === false) throw new RuntimeException('partial download could not be written');
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            return $got;
        } finally {
            @unlink($chunk);
        }
    }

    /** Default transport. A sink path streams the body to disk instead of memory. @return array{0:int,1:string} */
    public static function curl(string $method, string $url, array $headers, ?string $body, ?string $sink): array
    {
        $ch = curl_init($url);
        $out = $sink !== null ? fopen($sink, 'wb') : null;
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => $out === null]);
        if ($out !== null) curl_setopt($ch, CURLOPT_FILE, $out);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (is_resource($out)) fclose($out);
        return [$status, $out === null ? (is_string($raw) ? $raw : '') : ''];
    }
}

/** In-memory Drive for tests: $tree maps folder id => list of file rows; $docs maps id => Docs JSON; $blobs id => bytes. */
final class AcademyFakeDrive implements AcademyDriveClient
{
    public int $calls = 0;
    /** @var array<string, int> failures to inject: key "list:<id>" or "doc:<id>", value = how many times to throw first */
    public array $fail = [];

    public function __construct(public array $tree = [], public array $docs = [], public array $blobs = [], public int $pageSize = 100) {}

    private function maybeFail(string $key): void
    {
        if (($this->fail[$key] ?? 0) > 0) { $this->fail[$key]--; throw new AcademyDriveTransient('injected'); }
    }

    public function listFolder(string $folderId, ?string $pageToken): array
    {
        $this->calls++;
        $this->maybeFail("list:{$folderId}");
        $all = $this->tree[$folderId] ?? [];
        $offset = $pageToken === null || $pageToken === '' ? 0 : (int) $pageToken;
        $page = array_slice($all, $offset, $this->pageSize);
        $next = $offset + $this->pageSize < count($all) ? (string) ($offset + $this->pageSize) : null;
        return ['files' => $page, 'next' => $next];
    }

    public function exportDocument(string $fileId): array
    {
        $this->calls++;
        $this->maybeFail("doc:{$fileId}");
        if (!isset($this->docs[$fileId])) throw new RuntimeException('Drive refused the request (HTTP 404)');
        return $this->docs[$fileId];
    }

    public function downloadTo(string $fileId, string $path, int $maxBytes): int
    {
        $this->calls++;
        $this->maybeFail("blob:{$fileId}");
        if (!isset($this->blobs[$fileId])) throw new RuntimeException('Drive refused the request (HTTP 404)');
        if (strlen($this->blobs[$fileId]) > $maxBytes) throw new RuntimeException('file is larger than the allowed size');
        file_put_contents($path, $this->blobs[$fileId]);
        return strlen($this->blobs[$fileId]);
    }

    public function downloadRange(string $fileId, string $path, int $offset, int $length): int
    {
        $this->calls++;
        $this->maybeFail("blob:{$fileId}");
        if (!isset($this->blobs[$fileId])) throw new RuntimeException('Drive refused the request (HTTP 404)');
        $part = substr($this->blobs[$fileId], $offset, $length);
        if ($part === '') return 0;
        file_put_contents($path, $part, FILE_APPEND);
        return strlen($part);
    }
}

const ACADEMY_TRACK_RE = 'AQD|PUR|SAL|FST|ZAK|HAD|HAJ|ETH|QUR|USL';

/**
 * The first lesson id in a text, or null. Unlike \b, the bounds treat "_" and spaces alike, so
 * "FND-AQD-01_AR.mp3", "FND-AQD-01-AR.mp3", "fnd-aqd-01 AR" and "FND-AQD-01 — title" all give FND-AQD-01.
 * A longer number ("FND-AQD-012") is not a lesson id.
 */
function academyDriveLessonId(string $text): ?string
{
    return preg_match('/(?<![A-Za-z0-9])((?:FND|INT|ADV)-(?:' . ACADEMY_TRACK_RE . ')-\d{2,3})(?!\d)/iu', $text, $m) === 1 ? strtoupper($m[1]) : null;
}

/** Part named by one folder (or file-name fragment) such as "01 - Lesson AR", "09 - Media Production", "Voiceover-AR". */
function academyDrivePartFromLabel(string $label): ?string
{
    $n = mb_strtolower(trim($label));
    // A lesson id and a leading number ("01 - ", "INT-AQD-01 - 05 - ") are not part of the label.
    $n = (string) preg_replace('/(?<![a-z0-9])(?:fnd|int|adv)-[a-z]{3}-\d{2,3}(?!\d)/u', ' ', $n);
    $n = (string) preg_replace('/\bv\d+(?:\.\d+)*\b/u', ' ', $n);
    $n = trim((string) preg_replace('/[\s\-–—_.|•:]+/u', ' ', $n));
    $n = trim((string) preg_replace('/^(?:\d{1,2}\s+)+/u', '', $n));
    $rules = [
        // Order matters: "review cards" is flashcards, "voiceover ar" is a script, "بطاقات المراجعة" before "المراجعة".
        'flashcards' => '/^(?:flash ?cards?|review cards?)\b|بطاقات المراجعة|^بطاقات/u',
        'script_ar' => '/^voice ?over ar\b|^recording (?:script )?ar\b|نص التسجيل العربي|^التسجيل العربي/u',
        'script_en' => '/^voice ?over en\b|^recording (?:script )?en\b|english recording script|^recording script\b/u',
        'article_ar' => '/^lesson ar\b|^article ar\b|المقال العربي/u',
        'article_en' => '/^lesson en\b|^article en\b|english article/u',
        'activity' => '/^activit(?:y|ies)\b|نشاط|أنشطة/u',
        'quiz' => '/^quiz\b|^quizzes\b|اختبار/u',
        'evidence' => '/^evidence\b|^sources?\b|الأدلة/u',
        'visual' => '/^visuals?\b|^media production\b|^diagrams?\b|^images?\b|الخريطة التعليمية|النص البديل|المخطط|الصور/u',
        'review' => '/^review\b|^lesson card\b|بطاقة الدرس|سجل المراجعة|^المراجعة/u',
    ];
    foreach ($rules as $part => $re) {
        if (preg_match($re, $n) === 1) return $part;
    }
    return null;
}

/** Language named in a media file name or its folder: "_AR", "-EN", " ar ", "Voiceover AR". */
function academyDriveLangFromText(string $text): ?string
{
    return preg_match('/(?<![A-Za-z])(AR|EN)(?![A-Za-z])/i', $text, $m) === 1 ? strtoupper($m[1]) : null;
}

/**
 * Parsed media name: language, type, variant and version. The original name is kept elsewhere; this is only
 * the reading of it. "FND-AQD-01_AR_illustrated_v2.mp4" -> AR, video, illustrated, 2.
 *
 * @return array{lang: ?string, type: string, variant: string, version: int, ext: string}|null
 */
function academyMediaParseName(string $name, string $folderPath = ''): ?array
{
    if (preg_match('/\.([A-Za-z0-9]{2,5})$/', $name, $m) !== 1) return null;
    $ext = strtolower($m[1]);
    $type = match ($ext) {
        'mp3', 'm4a', 'aac', 'wav', 'ogg', 'oga', 'opus' => 'audio',
        'mp4', 'm4v', 'mov', 'webm' => 'video',
        'srt', 'vtt' => 'subtitle',
        'png', 'jpg', 'jpeg', 'webp', 'gif', 'svg' => 'image',
        'pdf' => 'pdf',
        default => null,
    };
    if ($type === null) return null;
    $stem = substr($name, 0, -strlen($ext) - 1);
    $rest = $stem;
    $id = academyDriveLessonId($stem);
    if ($id !== null) $rest = (string) preg_replace('/(?<![A-Za-z0-9])' . preg_quote($id, '/') . '(?!\d)/i', ' ', $stem);
    $lang = academyDriveLangFromText($rest);
    if ($lang === null && $folderPath !== '') {
        foreach (array_reverse(explode('/', $folderPath)) as $segment) {
            if (preg_match('/voice ?over|recording|lesson|audio|video|subtitles?/i', $segment) === 1 && ($lang = academyDriveLangFromText($segment)) !== null) break;
        }
    }
    $version = preg_match('/(?<![A-Za-z0-9])v(\d{1,3})(?!\d)/i', $rest, $vm) === 1 ? (int) $vm[1] : 1;
    $variant = 'plain';
    $clean = mb_strtolower(trim((string) preg_replace('/[\s_\-.]+/u', ' ', (string) preg_replace('/(?<![A-Za-z])(?:AR|EN|v\d{1,3})(?![A-Za-z0-9])/i', ' ', $rest))));
    if ($clean !== '') $variant = (string) preg_replace('/[^a-z0-9]+/', '-', $clean) ?: 'plain';
    if ($type === 'image' || $type === 'pdf') $variant = $clean === '' ? 'image' : $variant;
    return ['lang' => $lang, 'type' => $type, 'variant' => trim($variant, '-') ?: 'plain', 'version' => max(1, $version), 'ext' => $ext];
}

/**
 * Classifies one Drive file from its name, its MIME type and the folders above it (path relative to the scanned root).
 * Parts: article_ar, article_en, script_ar, script_en, activity, quiz, flashcards, evidence, review, visual (a document of
 * diagrams and alt text), media (audio/video), subtitle, image, pdf, group_source, other.
 * Supplemental inventory-only parts: visual_presentation, research_project, audio_model, video_storyboard,
 * caption_draft and production_tracker. They never enter ACADEMY_IMPORT_PARTS or playable media.
 *
 * Rules, in order: a known media/subtitle/image extension decides by itself; otherwise a part folder ("06 - Quiz") decides;
 * otherwise the file name. The lesson comes from the file name, else from the nearest folder that carries an id.
 * Renaming files in Drive is never needed. The reason says which rule applied, so a file in "other" can be explained.
 *
 * @return array{0: ?string, 1: string, 2: string, 3: ?array}
 */
const ACADEMY_EXAM_ID_RE = '(?:FND|INT|ADV)-(?:AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-EXAM|(?:FND|INT|ADV)-FINAL|ACADEMY-FINAL';
const ACADEMY_EXAM_PARTS = ['exam_ar', 'exam_en', 'exam_paper', 'exam_key', 'exam_bank', 'exam_coverage', 'exam_evidence', 'exam_review', 'exam_tracker',
    'exam_results', 'exam_certificate', 'exam_other'];

/**
 * [examId, part] for an exam document ("03 - ADV-FINAL - Answer Key"), else null. The exam id may stand anywhere in the
 * name. A learner paper is recognised by any of its usual names ("Questions AR-EN", "Exam Questions", "Student Assessment
 * AR EN", "Course Exam", "Learner Paper", "ورقة الطالب", "امتحان المسار" …); a name carrying both "AR" and "EN" is one
 * bilingual paper, never the Arabic form. A document with the exam id and no recognised word is kept as exam_other, so
 * it is listed and its content can be inspected, instead of disappearing into "other".
 */
function academyDriveExamPart(string $name): ?array
{
    if (preg_match('/(?<![A-Za-z0-9])(' . ACADEMY_EXAM_ID_RE . ')(?![A-Za-z0-9])/i', $name, $m) !== 1) return null;
    $rest = mb_strtolower(str_replace($m[1], ' ', $name));
    $isKey = preg_match('/answer\s*key|مفتاح/u', $rest) === 1;
    $bilingual = preg_match('/(?<![a-z])ar(?:\s*[-–\/&+]\s*|\s+|\s*and\s*)en(?![a-z])/u', $rest) === 1;
    $part = match (true) {
        $isKey => 'exam_key',
        $bilingual => 'exam_paper',
        (bool) preg_match('/exam\s*ar\b|الامتحان العربي/u', $rest) => 'exam_ar',
        (bool) preg_match('/exam\s*en\b/u', $rest) => 'exam_en',
        (bool) preg_match('/question\s*paper|exam\s*paper|learner\s*paper|student\s*(?:exam|paper|assessment)|exam\s*questions|questions?\s*paper|course\s*exam|track\s*exam|ورقة الأسئلة|ورقة الطالب|اختبار المسار|امتحان المسار/u', $rest) => 'exam_paper',
        (bool) preg_match('/question bank|بنك الأسئلة/u', $rest) => 'exam_bank',
        (bool) preg_match('/coverage|مصفوفة/u', $rest) => 'exam_coverage',
        (bool) preg_match('/evidence|الأدلة/u', $rest) => 'exam_evidence',
        (bool) preg_match('/review|validation|المراجعة/u', $rest) => 'exam_review',
        (bool) preg_match('/tracker|متابعة/u', $rest) => 'exam_tracker',
        (bool) preg_match('/results|scoring|النتائج/u', $rest) => 'exam_results',
        (bool) preg_match('/certificate|الشهادة/u', $rest) => 'exam_certificate',
        default => 'exam_other',
    };
    return [strtoupper($m[1]), $part];
}

/**
 * Supplemental production assets are inventory-only, not core lesson components or playable media.
 * Called only after regular Doc classification fails (or for a native presentation).
 * Numbered production labels and explicit research/project labels keep arbitrary unknown files in "other".
 */
function academyDriveSupplementalPart(string $name, string $mime, ?string $lesson, array $folders): ?string
{
    $n = trim($name);
    if ($lesson === null) {
        return $mime === ACADEMY_DRIVE_DOC_MIME && preg_match('/^(?:Foundation|Intermediate|Advanced) Production Tracker$/iu', $n) === 1
            ? 'production_tracker' : null;
    }
    $label = trim((string) preg_replace('/^(?:FND|INT|ADV)-[A-Z]{3}-\d{2,3}\s*[-–—|:]?\s*/iu', '', $n));
    if ($mime === 'application/vnd.google-apps.presentation') {
        $visualFolder = false;
        foreach ($folders as $folder) {
            if (academyDrivePartFromLabel($folder) === 'visual') { $visualFolder = true; break; }
        }
        return $visualFolder || preg_match('/^09B\s*[-–—]\s*(?:Visual|Performance Diagram|Following Simulation|Rakah Simulation|Occasion Visual)\b/iu', $label) === 1
            ? 'visual_presentation' : null;
    }
    if ($mime !== ACADEMY_DRIVE_DOC_MIME) return null;
    if (preg_match('/^12\s*[-–—]\s*Captions\b/iu', $label) === 1) return 'caption_draft';
    if (preg_match('/^11\s*[-–—]\s*Video Script\b/iu', $label) === 1) return 'video_storyboard';
    if (preg_match('/^(?:(?:06|11|P\d{2})\s*[-–—]\s*)?(?:Research Project|Guided Project|Model Answer)\b/iu', $label) === 1) return 'research_project';
    if (preg_match('/\b(?:specialist|speciali[sz]ed)?\s*audio (?:models?|scripts?)\b/iu', $label) === 1
        && (preg_match('/^09\s*[-–—]/u', $label) === 1 || preg_match('/^09\s*[-–—]\s*Audio Models$/iu', implode('', array_slice($folders, -1))) === 1)) return 'audio_model';
    if (preg_match('/^09\s*[-–—]\s*(?:Text Concept Map|Text Comparison|Comparative Worksheet|Case Matrix|Comparison Matrix|Flowchart|Decision Flowchart|Referral Flowchart|Decision Tree|Comparative Matrix|Simulation Media|Travel Case Matrix|Referral Flow|Occasion Matrix|Research Worksheet|Fictional Prayer Timetable|Recitation Roles Matrix|Decision Chart|Decision Comparison|Timeline Case Matrix|Table Analysis|Medical Referral Card|Educational Simulation|Classification Calendar|Timeline & Media|Case Table & Media|Ownership Classification|Hypothetical Budget Matrix|Hypothetical Balance Timeline|Guardianship Case Matrix|Hypothetical Shop Balance Sheet|Synthetic Financial Report|Property Case Comparison|Selected Zakah Schedules|Classification and Referral Matrix|Recipient Case Cards|Disbursement Workflow|Giving Types Comparison|Project Dataset and Worksheet|Ability Case Cards|Proxy Pilgrimage Case Table|Fictional Miqat Route|Pilgrimage Types Comparison|Restrictions and Excuses Matrix|Alternative Paths|Comparative Timeline|Sequence Simulation|Comparative Cases|Comparative Table|Comparison)\b/iu', $label) === 1) return 'visual';
    return null;
}

function academyDriveClassify(string $name, string $mime, string $path = ''): array
{
    $folders = $path === '' ? [] : array_slice(explode('/', $path), 0, -1);
    $lesson = academyDriveLessonId($name);
    $lessonFrom = 'name';
    if ($lesson === null) {
        foreach (array_reverse($folders) as $segment) {
            if (($lesson = academyDriveLessonId($segment)) !== null) { $lessonFrom = 'folder'; break; }
        }
    }
    $n = mb_strtolower($name);
    if (str_starts_with($name, 'REL-ACADEMY-EVIDENCE') || str_contains($n, 'json source')) return [null, 'group_source', 'shared evidence source (not one lesson)', null];
    if ($mime === ACADEMY_DRIVE_DOC_MIME && ($exam = academyDriveExamPart($name)) !== null) return [null, $exam[1], "exam document of {$exam[0]}", null];

    $media = academyMediaParseName($name, implode('/', $folders));
    if ($media === null && preg_match('#^(audio|video|image)/#', $mime, $mm) === 1) {
        // No usable extension, but Drive says what it is.
        $media = ['lang' => academyDriveLangFromText((string) preg_replace('/(?:FND|INT|ADV)-[A-Z]{3}-\d{2,3}/i', ' ', $name)), 'type' => $mm[1], 'variant' => 'plain', 'version' => 1, 'ext' => ''];
    }
    $noLesson = $lesson === null ? '; no lesson id in the file name or its folders' : '';
    if ($media !== null) {
        $part = match ($media['type']) { 'audio', 'video' => 'media', 'subtitle' => 'subtitle', 'image' => 'image', default => 'pdf' };
        $lang = $media['lang'] === null && in_array($media['type'], ['audio', 'video', 'subtitle'], true) ? '; language not found (add _AR or _EN)' : '';
        return [$lesson, $part, "{$media['type']} by extension, lesson from {$lessonFrom}{$noLesson}{$lang}", $media];
    }

    $isDoc = $mime === ACADEMY_DRIVE_DOC_MIME;
    $folderPart = null;
    $folderName = '';
    foreach (array_reverse($folders) as $segment) {
        if (($folderPart = academyDrivePartFromLabel($segment)) !== null) { $folderName = $segment; break; }
    }
    $namePart = academyDrivePartFromLabel($name);
    if (!$isDoc) {
        $supplement = academyDriveSupplementalPart($name, $mime, $lesson, $folders);
        if ($supplement !== null) return [$lesson, $supplement, 'supplemental native presentation; inventory only', null];
        $why = $mime === '' ? 'unknown type' : "not a Google Doc ({$mime})";
        return [$lesson, 'other', "{$why}; only Google Docs are read{$noLesson}", null];
    }
    if ($folderPart !== null) return [$lesson, $folderPart, "folder \"{$folderName}\"{$noLesson}", null];
    if ($namePart !== null) return [$lesson, $namePart, "file name{$noLesson}", null];
    // Older names put the part word anywhere in the title.
    $legacy = null;
    if (preg_match('/voiceover[\s-]*ar|نص التسجيل العربي/u', $n)) $legacy = 'script_ar';
    elseif (preg_match('/voiceover[\s-]*en|recording script/u', $n)) $legacy = 'script_en';
    elseif (preg_match('/lesson[\s-]*ar|المقال العربي/u', $n)) $legacy = 'article_ar';
    elseif (preg_match('/lesson[\s-]*en|english article/u', $n)) $legacy = 'article_en';
    elseif (str_contains($n, 'activit') || str_contains($n, 'نشاط')) $legacy = 'activity';
    elseif (str_contains($n, 'quiz') || str_contains($n, 'اختبار')) $legacy = 'quiz';
    elseif (str_contains($n, 'flashcard') || str_contains($n, 'بطاقات')) $legacy = 'flashcards';
    elseif (str_contains($n, 'evidence') || str_contains($n, 'الأدلة')) $legacy = 'evidence';
    elseif (str_contains($n, 'review') || str_contains($n, 'سجل المراجعة') || str_contains($n, 'بطاقة الدرس')) $legacy = 'review';
    elseif (str_contains($n, 'النص البديل') || str_contains($n, 'الخريطة التعليمية') || str_contains($n, 'diagram')) $legacy = 'visual';
    if ($legacy !== null) return [$lesson, $legacy, "word in the file name{$noLesson}", null];
    $supplement = academyDriveSupplementalPart($name, $mime, $lesson, $folders);
    if ($supplement !== null) return [$lesson, $supplement, 'supplemental production material; inventory only', null];
    return [$lesson, 'other', 'no part folder (e.g. "02 - Lesson EN") and no part word in the name' . $noLesson, null];
}

/**
 * Re-runs the classifier over the stored inventory (no Drive calls), e.g. after the rules improved. A file whose
 * lesson or part changes goes back to "changed" so the next import reads it; nothing imported is removed.
 *
 * @return array{checked: int, changed: int, byPart: array<string, int>, moves: list<array<string, mixed>>}
 */
function academyDriveReclassify(PDO $db, ?string $prefix = null, int $limitMoves = 200): array
{
    $sql = 'SELECT file_id, name, path, mime, lesson_id, part, reason, media_lang, media_type, media_variant, media_version, state FROM academy_drive_files WHERE removed = 0';
    $args = [];
    if ($prefix !== null && $prefix !== '') { $sql .= ' AND (lesson_id LIKE ? OR path LIKE ? OR name LIKE ?)'; $p = preg_replace('/[^A-Za-z0-9-]/', '', $prefix) . '%'; $args = [$p, '%' . $p, '%' . $p]; }
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $out = ['checked' => 0, 'changed' => 0, 'byPart' => [], 'moves' => []];
    academyTx($db, function () use ($db, $rows, &$out, $limitMoves): void {
        $update = $db->prepare('UPDATE academy_drive_files SET lesson_id=?, part=?, reason=?, media_lang=?, media_type=?, media_variant=?, media_version=?, state=? WHERE file_id=?');
        foreach ($rows as $row) {
            $out['checked']++;
            [$lesson, $part, $reason, $media] = academyDriveClassify((string) $row['name'], (string) $row['mime'], (string) $row['path']);
            $out['byPart'][$part] = ($out['byPart'][$part] ?? 0) + 1;
            $moved = $lesson !== $row['lesson_id'] || $part !== $row['part'];
            $state = $moved && $row['state'] === 'unchanged' ? 'changed' : (string) $row['state'];
            if ($moved) {
                $out['changed']++;
                if (count($out['moves']) < $limitMoves) $out['moves'][] = ['fileId' => $row['file_id'], 'name' => $row['name'], 'from' => [$row['lesson_id'], $row['part']], 'to' => [$lesson, $part], 'reason' => $reason];
            }
            $update->execute([$lesson, $part, $reason, (string) ($media['lang'] ?? ''), (string) ($media['type'] ?? ''), (string) ($media['variant'] ?? ''), (int) ($media['version'] ?? 0), $state, $row['file_id']]);
        }
    });
    ksort($out['byPart']);
    return $out;
}

// ---------- jobs ----------

function academyJobLog(PDO $db, string $jobId, string $level, string $message, string $fileId = ''): void
{
    $db->prepare('INSERT INTO academy_import_log(job_id, level, message, file_id, at) VALUES (?,?,?,?,?)')
        ->execute([$jobId, $level, mb_substr($message, 0, 500), $fileId, time()]);
}

function academyJobCreate(PDO $db, string $kind, array $scope, string $actor): string
{
    $id = 'job-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
    $now = time();
    $db->prepare('INSERT INTO academy_import_jobs(id, kind, scope, status, actor, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$id, $kind, json_encode($scope, JSON_UNESCAPED_UNICODE), 'queued', $actor, $now, $now]);
    academyJobLog($db, $id, 'info', "created {$kind} job");
    return $id;
}

function academyJobGet(PDO $db, string $id): ?array
{
    $row = $db->prepare('SELECT * FROM academy_import_jobs WHERE id = ?');
    $row->execute([$id]);
    $job = $row->fetch(PDO::FETCH_ASSOC);
    if (!is_array($job)) return null;
    foreach (['scope', 'cursor', 'counts'] as $field) $job[$field] = json_decode((string) $job[$field], true) ?: [];
    unset($job['lease_owner'], $job['lease_until']);
    return $job;
}

const ACADEMY_JOB_LEASE_SECONDS = 120;

/**
 * Takes the job's lease for one step, or returns null when another request is stepping it now. Two callers can then
 * never read the same lesson or overwrite each other's counts. A lease left by a crashed request expires by itself.
 */
function academyJobLease(PDO $db, string $id): ?string
{
    $owner = bin2hex(random_bytes(6));
    $now = time();
    $take = $db->prepare('UPDATE academy_import_jobs SET lease_until = ?, lease_owner = ? WHERE id = ? AND lease_until < ?');
    $take->execute([$now + ACADEMY_JOB_LEASE_SECONDS, $owner, $id, $now]);
    return $take->rowCount() === 1 ? $owner : null;
}

function academyJobRelease(PDO $db, string $id, string $owner): void
{
    $db->prepare("UPDATE academy_import_jobs SET lease_until = 0, lease_owner = '' WHERE id = ? AND lease_owner = ?")->execute([$id, $owner]);
}

/** Runs one step under the job's lease; a busy job is returned unchanged with busy=true (not an error). */
function academyJobWithLease(PDO $db, string $id, callable $step): array
{
    $owner = academyJobLease($db, $id);
    if ($owner === null) {
        $job = academyJobGet($db, $id);
        if ($job === null) throw new InvalidArgumentException('unknown job');
        return $job + ['busy' => true];
    }
    try {
        return $step();
    } finally {
        academyJobRelease($db, $id, $owner);
    }
}

function academyJobSave(PDO $db, string $id, string $status, array $cursor, array $counts, string $error = ''): void
{
    $done = in_array($status, ['done', 'failed'], true);
    $db->prepare('UPDATE academy_import_jobs SET status=?, cursor=?, counts=?, error=?, updated_at=?, finished_at=? WHERE id=?')
        ->execute([$status, json_encode($cursor), json_encode($counts), mb_substr($error, 0, 500), time(), $done ? time() : null, $id]);
}

/** @return list<array<string, mixed>> newest first; pageable. */
function academyJobList(PDO $db, int $limit = 20, int $offset = 0, ?string $kind = null): array
{
    $sql = 'SELECT id, kind, status, counts, actor, created_at, updated_at, finished_at, error FROM academy_import_jobs'
        . ($kind !== null ? ' WHERE kind = ?' : '') . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?';
    $stmt = $db->prepare($sql);
    $stmt->execute($kind !== null ? [$kind, max(1, min(100, $limit)), max(0, $offset)] : [max(1, min(100, $limit)), max(0, $offset)]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) $row['counts'] = json_decode((string) $row['counts'], true) ?: [];
    return $rows;
}

function academyJobLogLines(PDO $db, string $jobId, int $after = 0, int $limit = 200): array
{
    $stmt = $db->prepare('SELECT id, level, message, file_id, at FROM academy_import_log WHERE job_id = ? AND id > ? ORDER BY id LIMIT ?');
    $stmt->execute([$jobId, $after, max(1, min(500, $limit))]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ---------- scan ----------

/** Starts a scan of one Drive folder tree. The job is resumable; run it with academyDriveScanStep. */
function academyDriveScanStart(PDO $db, string $rootId, string $actor): string
{
    if (!academyDriveId($rootId)) throw new InvalidArgumentException('invalid folder id');
    $id = academyJobCreate($db, 'scan', ['root' => $rootId], $actor);
    academyJobSave($db, $id, 'running', ['queue' => [['id' => $rootId, 'path' => '', 'depth' => 0]], 'page' => null, 'started' => time()],
        ['folders' => 0, 'files' => 0, 'new' => 0, 'changed' => 0, 'unchanged' => 0, 'removed' => 0]);
    return $id;
}

/**
 * Advances a scan until the call or time budget is spent. Safe to call repeatedly (resume) and after a crash:
 * the cursor is saved after every page. Returns the job.
 */
function academyDriveScanStep(PDO $db, AcademyDriveClient $drive, string $jobId, int $maxCalls = 40, float $maxSeconds = 20.0): array
{
    return academyJobWithLease($db, $jobId, static fn (): array => academyDriveScanStepLeased($db, $drive, $jobId, $maxCalls, $maxSeconds));
}

function academyDriveScanStepLeased(PDO $db, AcademyDriveClient $drive, string $jobId, int $maxCalls, float $maxSeconds): array
{
    $job = academyJobGet($db, $jobId);
    if ($job === null || $job['kind'] !== 'scan') throw new InvalidArgumentException('unknown scan job');
    if ($job['status'] !== 'running') return $job; // a paused or finished job does not move until it is resumed
    $root = (string) $job['scope']['root'];
    $cursor = $job['cursor'];
    $counts = $job['counts'];
    $started = microtime(true);
    $calls = 0;
    while ($cursor['queue'] !== [] && $calls < $maxCalls && (microtime(true) - $started) < $maxSeconds) {
        $folder = $cursor['queue'][0];
        try {
            $page = $drive->listFolder((string) $folder['id'], $cursor['page'] ?? null);
        } catch (Throwable $e) {
            academyJobLog($db, $jobId, 'error', 'listing ' . $folder['path'] . ' failed: ' . $e->getMessage(), (string) $folder['id']);
            academyJobSave($db, $jobId, 'failed', $cursor, $counts, $e->getMessage());
            return academyJobGet($db, $jobId) ?? $job;
        }
        $calls++;
        academyTx($db, function () use ($db, $jobId, $page, $folder, $root, &$counts, &$cursor): void {
            foreach ($page['files'] as $file) {
                $mime = (string) ($file['mimeType'] ?? '');
                $name = (string) ($file['name'] ?? '');
                $fid = (string) ($file['id'] ?? '');
                if (!academyDriveId($fid) || $name === '') continue;
                $path = ($folder['path'] === '' ? '' : $folder['path'] . '/') . $name;
                if ($mime === ACADEMY_DRIVE_FOLDER_MIME) {
                    $counts['folders']++;
                    if ($folder['depth'] < ACADEMY_DRIVE_MAX_DEPTH) $cursor['queue'][] = ['id' => $fid, 'path' => $path, 'depth' => $folder['depth'] + 1];
                    continue;
                }
                if ($counts['files'] >= ACADEMY_DRIVE_MAX_FILES) continue;
                $counts['files']++;
                [$lesson, $part, $reason, $media] = academyDriveClassify($name, $mime, $path);
                $state = academyDriveUpsert($db, $jobId, $root, (string) $folder['id'], $fid, $name, $path, $mime, $file, $lesson, $part, $reason, $media);
                $counts[$state]++;
            }
        });
        if ($page['next'] !== null) {
            $cursor['page'] = $page['next'];
        } else {
            array_shift($cursor['queue']);
            $cursor['page'] = null;
        }
        academyJobSave($db, $jobId, 'running', $cursor, $counts);
    }
    if ($cursor['queue'] === []) {
        $gone = $db->prepare('UPDATE academy_drive_files SET removed = 1, state = \'removed\' WHERE root_id = ? AND seen_job != ? AND removed = 0');
        $gone->execute([$root, $jobId]);
        $counts['removed'] = $gone->rowCount();
        academyJobLog($db, $jobId, 'info', sprintf('scan finished: %d files, %d new, %d changed, %d removed', $counts['files'], $counts['new'], $counts['changed'], $counts['removed']));
        academyJobSave($db, $jobId, 'done', $cursor, $counts);
    }
    return academyJobGet($db, $jobId) ?? $job;
}

/** Inserts or refreshes one file row and returns its change state: new | changed | unchanged. */
function academyDriveUpsert(PDO $db, string $jobId, string $root, string $parent, string $fid, string $name, string $path, string $mime, array $file, ?string $lesson, string $part, string $reason = '', ?array $media = null): string
{
    $mediaFields = [(string) ($media['lang'] ?? ''), (string) ($media['type'] ?? ''), (string) ($media['variant'] ?? ''), (int) ($media['version'] ?? 0)];
    $now = time();
    $fields = [(string) ($file['modifiedTime'] ?? ''), (string) ($file['version'] ?? ''), (string) ($file['md5Checksum'] ?? ''), (int) ($file['size'] ?? 0)];
    $row = $db->prepare('SELECT modified_time, version, md5, imported_modified, lesson_id, part FROM academy_drive_files WHERE file_id = ?');
    $row->execute([$fid]);
    $old = $row->fetch(PDO::FETCH_ASSOC);
    if (!is_array($old)) {
        $db->prepare('INSERT INTO academy_drive_files(file_id, root_id, parent_id, name, path, mime, modified_time, version, md5, size, lesson_id, part, state, first_seen, last_seen, seen_job, reason, media_lang, media_type, media_variant, media_version)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$fid, $root, $parent, $name, $path, $mime, ...$fields, $lesson, $part, 'new', $now, $now, $jobId, $reason, ...$mediaFields]);
        return 'new';
    }
    // A file whose content is the same but whose classification moved (better rules) is read again by the next import.
    $changed = $old['modified_time'] !== $fields[0] || $old['version'] !== $fields[1] || $old['md5'] !== $fields[2]
        || $old['lesson_id'] !== $lesson || $old['part'] !== $part;
    // A file that was imported and is unchanged since stays "unchanged"; one never imported keeps its "new" state.
    $imported = $old['imported_modified'] !== null;
    $state = $changed ? 'changed' : ($imported ? 'unchanged' : 'new');
    $db->prepare('UPDATE academy_drive_files SET root_id=?, parent_id=?, name=?, path=?, mime=?, modified_time=?, version=?, md5=?, size=?, lesson_id=?, part=?, state=?, last_seen=?, seen_job=?, removed=0, reason=?, media_lang=?, media_type=?, media_variant=?, media_version=? WHERE file_id=?')
        ->execute([$root, $parent, $name, $path, $mime, ...$fields, $lesson, $part, $state, $now, $jobId, $reason, ...$mediaFields, $fid]);
    return $changed ? 'changed' : ($imported ? 'unchanged' : 'new');
}

/** Inventory page: filters by lesson, part, state. Pageable. */
function academyDriveInventory(PDO $db, array $filter = [], int $limit = 100, int $offset = 0): array
{
    $where = ['removed = 0'];
    $args = [];
    foreach (['lesson_id' => 'lesson', 'part' => 'part', 'state' => 'state', 'root_id' => 'root'] as $column => $key) {
        if (isset($filter[$key]) && $filter[$key] !== '') { $where[] = "{$column} = ?"; $args[] = (string) $filter[$key]; }
    }
    if (isset($filter['prefix']) && $filter['prefix'] !== '') { $where[] = 'lesson_id LIKE ?'; $args[] = preg_replace('/[^A-Z0-9-]/', '', (string) $filter['prefix']) . '%'; }
    $limit = max(1, min(500, $limit));
    $stmt = $db->prepare('SELECT file_id, name, path, mime, modified_time, md5, size, lesson_id, part, state, imported_modified, reason, media_lang, media_type, media_variant, media_version, extract_error FROM academy_drive_files WHERE '
        . implode(' AND ', $where) . ' ORDER BY path LIMIT ? OFFSET ?');
    $stmt->execute([...$args, $limit, max(0, $offset)]);
    $total = $db->prepare('SELECT COUNT(*) FROM academy_drive_files WHERE ' . implode(' AND ', $where));
    $total->execute($args);
    return ['total' => (int) $total->fetchColumn(), 'items' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/** Counts by part and state for the dashboard and the readiness report. */
function academyDriveSummary(PDO $db): array
{
    $rows = $db->query('SELECT part, state, COUNT(*) c FROM academy_drive_files WHERE removed = 0 GROUP BY part, state')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) $out[$r['part']][$r['state']] = (int) $r['c'];
    return $out;
}
