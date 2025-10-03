<?php
// post.php - generic POST/redirect helper
// Allows posting arbitrary hidden forms server-side to continue flows

declare(strict_types=1);

session_start();

function bad(string $msg, int $code = 400): void { http_response_code($code); echo $msg; exit; }

$method = strtoupper($_POST['method'] ?? 'POST');
$url = $_POST['url'] ?? '';
$payloadJson = $_POST['payload'] ?? '';
if (!$url) bad('Missing url');
if (!preg_match('#^https?://#i', $url)) bad('Invalid url');

$data = [];
if ($payloadJson) {
    $d = json_decode($payloadJson, true);
    if (is_array($d)) $data = $d;
}

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_MAXREDIRS, 10);
curl_setopt($ch, CURLOPT_TIMEOUT, 60);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (X11; Linux x86_64)');
if ($method === 'POST') {
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
}
$raw = curl_exec($ch);
if ($raw === false) bad('Network error: ' . curl_error($ch), 502);
$info = curl_getinfo($ch);
$headerSize = $info['header_size'] ?? 0;
$headers = substr($raw, 0, $headerSize);
$body = substr($raw, $headerSize);
curl_close($ch);

// If final URL is a redirect target we can just send it
$finalUrl = $info['url'] ?? $url;
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta http-equiv="refresh" content="0;url=<?php echo htmlspecialchars($finalUrl, ENT_QUOTES); ?>">
  <title>Redirecting…</title>
  <style> body{font-family:system-ui,Arial,sans-serif;padding:2rem} a{color:#0b5ed7} </style>
</head>
<body>
  <p>Continuing to <a href="<?php echo htmlspecialchars($finalUrl, ENT_QUOTES); ?>" rel="noopener" target="_blank"><?php echo htmlspecialchars($finalUrl, ENT_QUOTES); ?></a>…</p>
</body>
</html>
