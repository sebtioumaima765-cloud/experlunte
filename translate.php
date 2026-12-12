<?php
header('Content-Type: application/json; charset=utf-8');

function respond($status, $extra = [])
{
    echo json_encode(array_merge(['status' => $status], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond('error', ['message' => 'Invalid request method.']);
}

$text   = trim($_POST['text'] ?? '');
$target = $_POST['target'] ?? '';

if ($text === '' || !in_array($target, ['en', 'fr', 'ar'], true)) {
    respond('error', ['message' => 'Missing text or invalid target language.']);
}

if (mb_strlen($text) > 3000) {
    $text = mb_substr($text, 0, 3000);
}

function httpGet($url)
{
    if (!function_exists('curl_init')) {
        $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            throw new Exception('Request failed (enable php_curl or allow_url_fopen in php.ini).');
        }
        return $body;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_USERAGENT      => 'Mozilla/5.0',
        // Local XAMPP often has no CA bundle; fine for local development only
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);

    $body = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new Exception($err ?: 'Request failed.');
    }

    return $body;
}

$errors = [];

// 1) Google (free endpoint, no key)
try {
    $url = 'https://translate.googleapis.com/translate_a/single?client=gtx&dt=t&sl=auto&tl='
        . $target . '&q=' . rawurlencode($text);

    $data = json_decode(httpGet($url), true);

    if (is_array($data) && isset($data[0]) && is_array($data[0])) {
        $out = '';
        foreach ($data[0] as $part) {
            $out .= $part[0] ?? '';
        }
        if (trim($out) !== '') {
            respond('success', ['translation' => $out, 'provider' => 'google']);
        }
    }
    $errors[] = 'google: empty response';
} catch (Throwable $e) {
    $errors[] = 'google: ' . $e->getMessage();
}

// 2) MyMemory (backup)
try {
    $source = preg_match('/\p{Arabic}/u', $text) ? 'ar' : 'en';

    if ($source !== $target) {
        $url = 'https://api.mymemory.translated.net/get?q=' . rawurlencode($text)
            . '&langpair=' . $source . '|' . $target;

        $data = json_decode(httpGet($url), true);
        $tr   = $data['responseData']['translatedText'] ?? '';

        if (($data['responseStatus'] ?? 0) == 200 && $tr !== '' && stripos($tr, 'MYMEMORY WARNING') === false) {
            respond('success', ['translation' => $tr, 'provider' => 'mymemory']);
        }
    }
    $errors[] = 'mymemory: failed';
} catch (Throwable $e) {
    $errors[] = 'mymemory: ' . $e->getMessage();
}

respond('error', ['message' => implode(' | ', $errors)]);