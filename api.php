<?php
// api.php - JSON API for Movies Indexer
declare(strict_types=1);

session_start();
set_time_limit(120);
header('Content-Type: application/json');

// Basic router
$action = $_GET['action'] ?? $_POST['action'] ?? '';

function respond($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function requireParam(string $name): string {
    $v = $_GET[$name] ?? $_POST[$name] ?? '';
    if ($v === '') respond(['status' => 'error', 'message' => "Missing param: $name"], 400);
    return $v;
}

final class HttpClient {
    private string $cookieFile;
    private array $defaultHeaders = [];

    public function __construct() {
        $this->cookieFile = sys_get_temp_dir() . '/movies_indexer_' . session_id() . '.cookies.txt';
        if (!file_exists($this->cookieFile)) {
            @file_put_contents($this->cookieFile, '');
        }
        $this->defaultHeaders = [
            'User-Agent: Mozilla/5.0 (X11; Linux x86_64; rv:129.0) Gecko/20100101 Firefox/129.0',
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.5',
            'Connection: keep-alive'
        ];
    }

    public function get(string $url, array $opts = []): array { return $this->request('GET', $url, $opts); }
    public function post(string $url, array $data, array $opts = []): array { $opts['post_fields'] = $data; return $this->request('POST', $url, $opts); }

    private function request(string $method, string $url, array $opts = []): array {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 10);
        curl_setopt($ch, CURLOPT_ENCODING, '');
        curl_setopt($ch, CURLOPT_COOKIEFILE, $this->cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $this->cookieFile);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        $headers = $this->defaultHeaders;
        if (!empty($opts['headers'])) $headers = array_merge($headers, $opts['headers']);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if (!empty($opts['referer'])) curl_setopt($ch, CURLOPT_REFERER, $opts['referer']);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $postFields = $opts['post_fields'] ?? [];
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        }
        curl_setopt($ch, CURLOPT_HEADER, true);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            return ['status' => 0, 'error' => $err];
        }
        $info = curl_getinfo($ch);
        $headerSize = $info['header_size'] ?? 0;
        $rawHeaders = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        curl_close($ch);
        $headersArr = self::parseHeaders($rawHeaders);
        return [
            'status' => $info['http_code'] ?? 0,
            'headers' => $headersArr,
            'body' => $body,
            'info' => $info,
            'url' => $info['url'] ?? $url,
        ];
    }

    private static function parseHeaders(string $raw): array {
        $headers = [];
        foreach (explode("\r\n", $raw) as $line) {
            if (strpos($line, ':') !== false) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))][] = trim($v);
            }
        }
        return $headers;
    }
}

final class Html {
    public static function toDom(string $html): DOMXPath {
        libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_clear_errors();
        return new DOMXPath($doc);
    }

    public static function text(?DOMNode $n): string { return trim($n?->textContent ?? ''); }
    public static function attr(?DOMNode $n, string $name): string { return $n instanceof DOMElement ? trim($n->getAttribute($name)) : ''; }
}

final class Scraper {
    private HttpClient $http;
    public function __construct(HttpClient $http) { $this->http = $http; }

    public function resolveBaseFromModlist(string $type = 'hollywood'): array {
        $start = 'https://modlist.in/?type=' . rawurlencode($type);
        $r = $this->http->get($start);
        if (($r['status'] ?? 0) === 0) return ['error' => 'Network error: ' . ($r['error'] ?? 'unknown')];
        // Wait 6 seconds per instruction
        sleep(6);
        // Check meta refresh or obvious links
        $xp = Html::toDom($r['body']);
        // Meta refresh
        $metas = $xp->query("//meta[translate(@http-equiv, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')='refresh']");
        foreach ($metas as $m) {
            $content = Html::attr($m, 'content');
            if (preg_match('/url=([^;]+)$/i', $content, $murl)) {
                $url = trim($murl[1], "'\"");
                return ['ok' => true, 'baseUrl' => $url];
            }
        }
        // Look for anchors that look like the destination
        $a = $xp->query("//a[contains(@href, 'moviesmod') or contains(@href, 'moviesmod.') or contains(@href,'/search/') or contains(@class,'btn')]/@href");
        if ($a->length > 0) {
            $url = trim($a->item(0)->nodeValue);
            return ['ok' => true, 'baseUrl' => $url];
        }
        // Fallback to last effective URL
        $last = $r['url'] ?? $start;
        return ['ok' => true, 'baseUrl' => $last];
    }

    public function search(string $baseUrl, string $query, int $page = 1): array {
        $queryTrim = trim($query);
        $page = max(1, $page);
        $searchUrls = [];
        $baseUrl = rtrim($baseUrl, '/');
        $searchUrls[] = $baseUrl . '/search/' . rawurlencode($queryTrim) . ($page > 1 ? '/page/' . $page . '/' : '/');
        $searchUrls[] = $baseUrl . '/?s=' . rawurlencode($queryTrim) . ($page > 1 ? '&paged=' . $page : '');

        $resp = null; $usedUrl = null;
        foreach ($searchUrls as $su) {
            $resp = $this->http->get($su);
            if (($resp['status'] ?? 0) >= 200 && ($resp['status'] ?? 0) < 400) { $usedUrl = $su; break; }
        }
        if (!$resp || ($resp['status'] ?? 0) < 200) return ['error' => 'Search failed'];
        $xp = Html::toDom($resp['body']);
        $results = [];
        $articles = $xp->query("//article[contains(@class,'latestPost') and contains(@class,'excerpt')]");
        foreach ($articles as $art) {
            $img = $xp->query(".//img/@src", $art)->item(0)?->nodeValue ?? '';
            $title = $xp->query(".//h2[contains(@class,'title')]/a", $art)->item(0);
            $href = $title?->getAttribute('href') ?? '';
            $text = Html::text($title);
            if ($href) {
                $results[] = [
                    'title' => $text,
                    'url' => $href,
                    'image' => $img,
                ];
            }
        }
        $next = $xp->query("//a[contains(@class,'next') and contains(@class,'page-numbers')]/@href");
        $nextPage = null;
        if ($next->length > 0) {
            $nextHref = trim($next->item(0)->nodeValue);
            if ($nextHref !== '') $nextPage = $page + 1; // heuristic
        }
        return ['ok' => true, 'results' => $results, 'nextPage' => $nextPage, 'used' => $usedUrl];
    }

    public function details(string $url): array {
        $resp = $this->http->get($url);
        if (($resp['status'] ?? 0) < 200) return ['error' => 'Fetch failed'];
        $xp = Html::toDom($resp['body']);
        $titleNode = $xp->query("//h1|//title")->item(0);
        $poster = $xp->query("//img[contains(@class,'imdbwp__img')]/@src")->item(0)?->nodeValue ?? '';
        // Groups: series h3+links
        $groups = [];
        $h3s = $xp->query("//h3");
        foreach ($h3s as $h3) {
            $heading = Html::text($h3);
            $p = $h3->nextSibling;
            while ($p && !($p instanceof DOMElement)) $p = $p->nextSibling;
            if ($p && strtolower($p->nodeName) === 'p') {
                $links = [];
                $as = (new DOMXPath($p->ownerDocument))->query('.//a', $p);
                foreach ($as as $a) {
                    $href = Html::attr($a, 'href'); if (!$href) continue;
                    $labelNode = $a->getElementsByTagName('span')->item(0) ?: $a;
                    $label = Html::text($labelNode);
                    $links[] = ['label' => $label ?: 'Link', 'url' => $href];
                }
                if ($links) $groups[] = ['heading' => $heading, 'links' => $links];
            }
        }
        // Movies: h4 + links
        $h4s = $xp->query("//h4");
        foreach ($h4s as $h4) {
            $heading = Html::text($h4);
            $p = $h4->nextSibling;
            while ($p && !($p instanceof DOMElement)) $p = $p->nextSibling;
            if ($p && strtolower($p->nodeName) === 'p') {
                $links = [];
                $as = (new DOMXPath($p->ownerDocument))->query('.//a[contains(@class,\'maxbutton-\')]', $p);
                foreach ($as as $a) {
                    $href = Html::attr($a, 'href'); if (!$href) continue;
                    $labelNode = $a->getElementsByTagName('span')->item(0) ?: $a;
                    $label = Html::text($labelNode);
                    $links[] = ['label' => $label ?: 'Download', 'url' => $href];
                }
                if ($links) $groups[] = ['heading' => $heading, 'links' => $links];
            }
        }
        return [
            'ok' => true,
            'title' => Html::text($titleNode) ?: 'Details',
            'posterImdb' => $poster,
            'groups' => $groups
        ];
    }

    public function extract(string $url): array {
        $chain = [];
        $current = $url;
        // Step 0: decode modrefer.in encoded URL if present
        $parts = parse_url($current);
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $q);
            if (!empty($q['url'])) {
                $decoded = base64_decode($q['url'], true);
                if ($decoded) { $current = $decoded; $chain[] = ['step' => 'decoded', 'url' => $current]; }
            }
        }

        // Step 1: open links.mod*. wait 6s then try to find server links
        $resp = $this->http->get($current);
        if (($resp['status'] ?? 0) === 0) return ['error' => 'Network error at initial link'];
        sleep(6);
        $xp = Html::toDom($resp['body']);
        $serverHref = '';
        // Prefer G-Drive server buttons
        $candidates = $xp->query("//a[contains(@class,'maxbutton')]/@href | //a[contains(@href,'sid=') or contains(@href,'?sid=')]/@href");
        if ($candidates->length > 0) {
            $serverHref = trim($candidates->item(0)->nodeValue);
        }
        if (!$serverHref) {
            // try any anchor with google drive mention
            $cand2 = $xp->query("//a[contains(.,'Drive') or contains(.,'Server')]/@href");
            if ($cand2->length > 0) $serverHref = trim($cand2->item(0)->nodeValue);
        }
        if (!$serverHref) {
            return ['error' => 'No server link found after timer', 'chain' => $chain, 'redirectNowUrl' => $current];
        }
        $chain[] = ['step' => 'server', 'url' => $serverHref];

        // Step 2: landing page with form id=landing
        $landing = $this->http->get($serverHref);
        if (($landing['status'] ?? 0) === 0) return ['error' => 'Network error at server', 'chain' => $chain, 'redirectNowUrl' => $serverHref];
        $chain[] = ['step' => 'landing', 'url' => $landing['url'] ?? $serverHref];
        $xpL = Html::toDom($landing['body']);
        $form = $xpL->query("//form[@id='landing']")->item(0);
        if ($form instanceof DOMElement) {
            $action = Html::attr($form, 'action') ?: ($landing['url'] ?? $serverHref);
            $inputs = (new DOMXPath($form->ownerDocument))->query('.//input', $form);
            $payload = [];
            foreach ($inputs as $in) {
                $name = Html::attr($in, 'name'); $val = Html::attr($in, 'value');
                if ($name !== '') $payload[$name] = $val;
            }
            $after = $this->http->post($action, $payload, ['referer' => $landing['url'] ?? $serverHref]);
            $chain[] = ['step' => 'post-landing', 'url' => $after['url'] ?? $action];
            $xpL = Html::toDom($after['body']);
        }

        // Step 3: wait possibly 9s and look for two_steps_btn or ?go=
        sleep(9);
        $btn = $xpL->query("//*[@id='two_steps_btn']/@href")->item(0)?->nodeValue ?? '';
        if (!$btn) {
            // Try reloading current page to let dynamic buttons appear
            $reload = $this->http->get($landing['url'] ?? $serverHref);
            $xpReload = Html::toDom($reload['body']);
            $btn = $xpReload->query("//*[@id='two_steps_btn']/@href")->item(0)?->nodeValue ?? '';
        }
        if (!$btn) {
            // Look for any ?go= link
            $anyGo = $xpL->query("//a[contains(@href,'?go=')]/@href");
            if ($anyGo->length > 0) $btn = trim($anyGo->item(0)->nodeValue);
        }
        if ($btn) {
            $chain[] = ['step' => 'final-go', 'url' => $btn];
            return ['ok' => true, 'finalUrl' => $btn, 'chain' => $chain];
        }

        // Fallback to redirect user now
        return ['error' => 'Verification required in browser', 'redirectNowUrl' => ($landing['url'] ?? $serverHref), 'chain' => $chain];
    }
}

$http = new HttpClient();
$scraper = new Scraper($http);

switch ($action) {
    case 'resolveBase': {
        $r = $scraper->resolveBaseFromModlist('hollywood');
        if (!($r['ok'] ?? false)) respond(['status' => 'error', 'message' => $r['error'] ?? 'Failed']);
        respond(['status' => 'ok', 'baseUrl' => $r['baseUrl']]);
    }
    case 'search': {
        $q = requireParam('q');
        $page = (int)($_GET['page'] ?? 1);
        $base = $_GET['base'] ?? '';
        if ($base === '') { $rb = $scraper->resolveBaseFromModlist('hollywood'); $base = $rb['baseUrl'] ?? 'https://moviesmod.plus'; }
        $r = $scraper->search($base, $q, $page);
        if (!($r['ok'] ?? false)) respond(['status' => 'error', 'message' => $r['error'] ?? 'Search failed']);
        respond(['status' => 'ok', 'results' => $r['results'], 'nextPage' => $r['nextPage']]);
    }
    case 'details': {
        $u = requireParam('url');
        $r = $scraper->details($u);
        if (!($r['ok'] ?? false)) respond(['status' => 'error', 'message' => $r['error'] ?? 'Failed']);
        respond(['status' => 'ok'] + $r);
    }
    case 'extract': {
        $u = requireParam('url');
        $r = $scraper->extract($u);
        if (!($r['ok'] ?? false)) {
            respond(['status' => 'error', 'message' => $r['error'] ?? 'Failed', 'redirectNowUrl' => $r['redirectNowUrl'] ?? null, 'chain' => $r['chain'] ?? []]);
        }
        respond(['status' => 'ok', 'finalUrl' => $r['finalUrl'], 'chain' => $r['chain']]);
    }
    default:
        respond(['status' => 'error', 'message' => 'Unknown action']);
}
