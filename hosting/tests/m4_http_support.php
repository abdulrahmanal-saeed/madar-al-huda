<?php
declare(strict_types=1);

/*
 * M4 test helper: the assembled dashboard over real HTTP with a synthetic owner signed in through the page. Forms are read from
 * the page and posted back the way a browser does, so a test can only do what the owner can do by hand.
 */
final class M4Site
{
    public string $tmp;
    public string $last = '';
    public int $status = 0;
    public array $headers = [];
    private int $port;
    private array $cookies = [];
    private mixed $server;
    private string $password;

    public function __construct(public string $name)
    {
        $root = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/madar-' . $name . '-' . bin2hex(random_bytes(4));
        mkdir("{$this->tmp}/site", 0700, true);
        exec('python3 ' . escapeshellarg("$root/hosting/prepare_admin.py") . ' ' . escapeshellarg("{$this->tmp}/site/admin") . ' ' . escapeshellarg("{$this->tmp}/code.txt") . ' 2>&1', $out, $code);
        if ($code !== 0) throw new RuntimeException('the dashboard is not assembled: ' . implode("\n", $out));
        $this->password = $password = 'Synthetic-' . bin2hex(random_bytes(6));
        file_put_contents("{$this->tmp}/seed.php", '<?php
foreach (["hadith-package","hadith-agent","content","sections","library-media","storage","account","governance"] as $f) require_once $argv[1] . "/$f.php";
$db = database();
usersTable($db);
$hash = password_hash($argv[2], PASSWORD_DEFAULT);
$db->prepare("INSERT OR REPLACE INTO admin(id, password) VALUES(1, ?)")->execute([$hash]);
$db->exec("DELETE FROM users");
$db->prepare("INSERT INTO users(id, username, password, role, totp_secret, totp_last, disabled, created) VALUES(1, \'owner\', ?, \'owner\', NULL, 0, 0, ?)")->execute([$hash, time()]);
$body = ["version" => 1, "schemaVersion" => 1, "library" => ["articles" => [], "articleCategories" => articleDefaultCategories(), "articleSchemaVersion" => 1], "appearance" => ["sections" => defaultSections()]];
$db->prepare("INSERT OR REPLACE INTO library(id, draft, revision, published) VALUES(1, ?, 7, ?)")->execute([encode($body), encode($body)]);
');
        exec(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', ["{$this->tmp}/seed.php", "{$this->tmp}/site/admin", $password])) . ' 2>&1', $seeded, $code);
        if ($code !== 0) throw new RuntimeException('the store is not seeded: ' . implode("\n", $seeded));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        // Compiled once per server instead of once per request, where this PHP has the extension; every file is still checked each time.
        exec(escapeshellarg(PHP_BINARY) . ' -d zend_extension=opcache -r "echo (int) function_exists(\'opcache_get_status\');" 2>&1', $cache, $code);
        $fast = $code === 0 && $cache === ['1'] ? ['-d', 'zend_extension=opcache', '-d', 'opcache.enable_cli=1', '-d', 'opcache.revalidate_freq=0'] : [];
        $this->server = proc_open([PHP_BINARY, ...$fast, '-S', "127.0.0.1:{$this->port}", '-t', "{$this->tmp}/site"], [['pipe', 'r'], ['file', "{$this->tmp}/server.log", 'w'], ['file', "{$this->tmp}/server.log", 'a']], $pipes);
        register_shutdown_function($this->close(...));
        for ($i = 0; $i < 50 && !($c = @fsockopen('127.0.0.1', $this->port)); $i++) usleep(100000);
        if ($c) fclose($c);
        $page = $this->get('');
        $this->send('', [['action', 'login'], ['csrf', self::csrf($page)], ['username', 'owner'], ['password', $password]]);
        if ($this->status !== 303) throw new RuntimeException('the owner did not sign in: ' . $this->status);
    }

    public function close(): void
    {
        if ($this->server === null) return;
        proc_terminate($this->server);
        proc_close($this->server);
        $this->server = null;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($this->tmp);
    }

    public function db(): PDO { return new PDO("sqlite:{$this->tmp}/.madar-admin/library.sqlite3", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
    public static function csrf(string $html): string { preg_match('/name="csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
    public function get(string $query, array $headers = []): string { return $this->request($query, null, $headers); }
    /** A query of the dashboard, or (starting with "/") a path under index.php or under the site. */
    public function url(string $query): string
    {
        if (str_starts_with($query, '/admin/')) return "http://127.0.0.1:{$this->port}{$query}";
        return "http://127.0.0.1:{$this->port}/admin/index.php" . (str_starts_with($query, '/') ? $query : "?{$query}");
    }

    /** Where the last answer sends the browser, whole. */
    public function target(): string
    {
        foreach ($this->headers as $line) if (preg_match('/^Location: (\S+)/i', $line, $m)) return $m[1];
        return '';
    }

    /** Forgets or restores who is signed in. */
    public function signedIn(?array $cookies = null): array
    {
        $was = $this->cookies;
        $this->cookies = $cookies ?? [];
        return $was;
    }

    /** Turns two-step sign-in on from the account page, as M1 asks before anything else opens. */
    public function enrol(): void
    {
        require_once dirname(__DIR__) . '/admin/account.php';
        $page = $this->get('section=account');
        if (preg_match('#class="secret">([A-Z2-7 ]+)<#', $page, $m) !== 1) throw new RuntimeException('the account page offers no key');
        // The step before the current one turns it on, so the current one is still unused for signing in.
        // A step that ends between here and the server would make that code too old, so its last seconds are waited out.
        if (time() % 30 > 25) sleep(31 - time() % 30);
        $code = static fn (int $step): string => totpCode(str_replace(' ', '', $m[1]), intdiv(time(), 30) + $step);
        $this->send('section=account', [['action', 'totp_enable'], ['csrf', self::csrf($page)], ['code', $code(-1)]]);
        $this->signedIn();
        $page = $this->get('');
        $this->send('', [['action', 'login'], ['csrf', self::csrf($page)], ['username', 'owner'], ['password', $this->password], ['code', $code(0)]]);
        if ($this->status !== 303) throw new RuntimeException('no sign-in with two steps: ' . $this->status);
    }

    /** Any PHP complaint the pages left behind. */
    public function complaints(): string
    {
        return implode("\n", array_filter(explode("\n", (string) file_get_contents("{$this->tmp}/server.log")), static fn (string $l): bool => preg_match('/PHP (Fatal|Parse|Warning|Notice|Deprecated)/', $l) === 1));
    }

    /** @param list<array{0: string, 1: string}> $fields */
    public function send(string $query, array $fields, array $headers = []): string
    {
        return $this->request($query, implode('&', array_map(static fn (array $f): string => urlencode($f[0]) . '=' . urlencode($f[1]), $fields)), [...$headers, 'Content-Type: application/x-www-form-urlencoded']);
    }

    /** A multipart post, as the upload script sends it. */
    public function multipart(string $query, array $fields, ?string $chunk): array
    {
        $mark = 'x' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $n => $v) $body .= "--{$mark}\r\nContent-Disposition: form-data; name=\"{$n}\"\r\n\r\n{$v}\r\n";
        if ($chunk !== null) $body .= "--{$mark}\r\nContent-Disposition: form-data; name=\"chunk\"; filename=\"blob\"\r\nContent-Type: application/octet-stream\r\n\r\n{$chunk}\r\n";
        return (array) json_decode($this->request($query, $body . "--{$mark}--\r\n", ["Content-Type: multipart/form-data; boundary={$mark}", 'Accept: application/json', 'X-Requested-With: XMLHttpRequest']), true);
    }

    public function request(string $query, ?string $body, array $headers): string
    {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        $this->last = (string) file_get_contents($this->url($query), false, stream_context_create(['http' => ['method' => $body === null ? 'GET' : 'POST', 'header' => $headers, 'content' => (string) $body, 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 60]]));
        $this->headers = $http_response_header;
        preg_match('/ (\d{3})/', $http_response_header[0], $status);
        $this->status = (int) $status[1];
        foreach ($http_response_header as $line) if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $m)) $this->cookies[$m[1]] = $m[2];
        return $this->last;
    }

    public function location(): string
    {
        foreach ($this->headers as $line) if (preg_match('/^Location: \S*?\?(\S*)/i', $line, $m)) return $m[1];
        return '';
    }

    /** The first form of [$html] whose markup holds every one of [$needles]: [query it posts to, its fields as a browser would send them]. */
    public static function form(string $html, string ...$needles): ?array
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        foreach ($dom->getElementsByTagName('form') as $f) {
            $markup = html_entity_decode($dom->saveHTML($f), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach ($needles as $n) if (!str_contains($markup, $n)) continue 2;
            $fields = [];
            foreach ((new DOMXPath($dom))->query('.//input|.//select|.//textarea', $f) as $in) {
                $name = $in->getAttribute('name');
                $type = $in->getAttribute('type');
                if ($name === '' || in_array($type, ['submit', 'button', 'file'], true) || (in_array($type, ['checkbox', 'radio'], true) && !$in->hasAttribute('checked'))) continue;
                if ($in->nodeName !== 'select') { $fields[] = [$name, $in->nodeName === 'input' ? $in->getAttribute('value') : ltrim($in->textContent, "\n")]; continue; }
                $options = iterator_to_array($in->getElementsByTagName('option'));
                $picked = array_values(array_filter($options, static fn (DOMElement $o): bool => $o->hasAttribute('selected')));
                if ($picked === [] && !$in->hasAttribute('multiple') && $options !== []) $picked = [$options[0]];
                foreach ($picked as $o) $fields[] = [$name, $o->hasAttribute('value') ? $o->getAttribute('value') : trim($o->textContent)];   // as a browser does
            }
            return [str_contains($f->getAttribute('action'), '?') ? explode('?', $f->getAttribute('action'), 2)[1] : '', $fields];
        }
        return null;
    }

    /** Fills a form as a person would: a name is replaced, null unticks a box, a list picks several. The field must exist on the page. */
    public static function fill(array $fields, array $values, string $html): array
    {
        foreach ($values as $name => $value) {
            if (!str_contains($html, 'name="' . $name . '"')) throw new RuntimeException("no field {$name} on the page");
            $fields = array_values(array_filter($fields, static fn (array $f): bool => $f[0] !== $name));
            foreach ($value === null ? [] : (array) $value as $v) $fields[] = [$name, (string) $v];
        }
        return $fields;
    }

    /** Opens [$query], fills the form holding [$needles], posts it and follows the redirect. Returns the page after it. */
    public function submit(string $query, array $needles, array $values = []): string
    {
        $page = $this->get($query);
        $form = self::form($page, ...$needles) ?? throw new RuntimeException("no such form at {$query}: " . implode(', ', $needles));
        $this->send($form[0] !== '' ? $form[0] : $query, self::fill($form[1], $values, $page));
        if ($this->status !== 303) return $this->last;
        $to = $this->location();
        $page = $this->get($to);
        $this->at = $to;
        return $page;
    }
    public string $at = '';
}
