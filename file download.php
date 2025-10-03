<?php
// file download.php - redirect or proxy remote downloads

declare(strict_types=1);

$url = $_GET['url'] ?? '';
$stream = isset($_GET['stream']);
if (!$url || !preg_match('#^https?://#i', $url)) {
    http_response_code(400);
    echo 'Invalid or missing url';
    exit;
}

if (!$stream) {
    header('Location: ' . $url, true, 302);
    exit;
}

// Simple streaming proxy (no range support)
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_MAXREDIRS, 10);
curl_setopt($ch, CURLOPT_TIMEOUT, 0);
curl_setopt($ch, CURLOPT_HEADER, true);
$response = curl_exec($ch);
if ($response === false) {
    http_response_code(502);
    echo 'Upstream error: ' . curl_error($ch);
    curl_close($ch);
    exit;
}
$info = curl_getinfo($ch);
$headerSize = $info['header_size'] ?? 0;
$headers = substr($response, 0, $headerSize);
$body = substr($response, $headerSize);
curl_close($ch);

// Pass through common headers
foreach (explode("\r\n", $headers) as $line) {
    if (stripos($line, 'content-type:') === 0 || stripos($line, 'content-length:') === 0 || stripos($line, 'content-disposition:') === 0) {
        header($line);
    }
}
echo $body;
