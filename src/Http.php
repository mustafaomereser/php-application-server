<?php

/** A request that is answered by the server itself; the code is the HTTP status. */
final class HttpError extends Exception
{
}

const STATUS_TEXTS = [
    400 => 'Bad Request',
    408 => 'Request Timeout',
    413 => 'Content Too Large',
    431 => 'Request Header Fields Too Large',
    500 => 'Internal Server Error',
    501 => 'Not Implemented',
];

function plain_response(int $status, string $body = ''): string
{
    $body = $body ?: "$status " . STATUS_TEXTS[$status] . "\n";
    return "HTTP/1.1 $status " . STATUS_TEXTS[$status] . "\r\n"
        . "Content-Type: text/plain\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body";
}

/**
 * Reads the request line and the headers, without the blank line that ends them.
 *
 * Strict on purpose: when nginx and this server disagree about where a request ends, the rest of
 * one client's request is taken as the start of another one's (request smuggling).
 */
function parse_head(string $head): object
{
    [$line, $rest] = explode("\r\n", $head, 2) + [1 => ''];

    if (!preg_match("~^([!#$%&'*+.^_`|\\~0-9A-Za-z-]+) ([^\\x00-\\x20\\x7f]+) HTTP/(1\\.[01])$~D", $line, $m)) throw new HttpError('request line', 400);
    [, $method, $target, $version] = $m;

    // Proxies may send the absolute form, "GET http://host/path".
    if ($target[0] !== '/' && preg_match('~^https?://[^/?#]+(.*)$~i', $target, $m)) $target = str_starts_with($m[1], '/') ? $m[1] : "/$m[1]";
    if ($target[0] !== '/' && $target !== '*') throw new HttpError('request target', 400);

    $headers = [];
    if ($rest !== '') {
        // No space before the colon, no folded lines, no bare CR, LF or NUL.
        preg_match_all("~^([!#$%&'*+.^_`|\\~0-9A-Za-z-]+):[ \t]*([^\r\n\\0]*)(?:\r\n|\\z)~m", $rest, $found);
        if (strlen(implode('', $found[0])) !== strlen($rest)) throw new HttpError('header line', 400);

        foreach ($found[1] as $i => $name) {
            $name  = strtolower($name);
            $value = rtrim($found[2][$i], " \t");
            if (!isset($headers[$name])) $headers[$name] = $value;
            elseif ($name === 'host') throw new HttpError('two Host headers', 400);
            else $headers[$name] .= ($name === 'cookie' ? '; ' : ', ') . $value;
        }
    }

    if ($version === '1.1' && !isset($headers['host'])) throw new HttpError('no Host header', 400);

    $length = $headers['content-length'] ?? null;
    if ($length !== null && !preg_match('/^\d{1,18}$/D', $length)) throw new HttpError('Content-Length', 400);

    $encoding = $headers['transfer-encoding'] ?? null;
    if ($encoding !== null) {
        if ($length !== null || $version === '1.0') throw new HttpError('Transfer-Encoding', 400);
        if (strtolower($encoding) !== 'chunked') throw new HttpError('Transfer-Encoding', 501);
    }

    return (object) [
        'method'  => $method,
        'target'  => $target,
        'version' => $version,
        'headers' => $headers,
        'chunked' => $encoding !== null,
        'length'  => (int) $length,
        'body'    => '',
    ];
}

/**
 * Moves the complete chunks from $in to $body. Returns true once the last one was read.
 */
function read_chunks(string &$in, string &$body, int $maxBody, int $maxHead): bool
{
    $at   = 0;
    $done = false;
    while (true) {
        $end = strpos($in, "\r\n", $at);
        if ($end === false) {
            if (strlen($in) - $at > 1024) throw new HttpError('chunk size line', 400);
            break;
        }
        if (!preg_match('/^([0-9a-f]{1,15})[ \t]*(?:;[^\r\n]*)?$/iD', substr($in, $at, $end - $at), $m)) throw new HttpError('chunk size', 400);
        $size = hexdec($m[1]);

        if ($size === 0) {
            // Trailers are allowed here and dropped. A blank line ends them.
            $stop = strpos($in, "\r\n\r\n", $end);
            if ($stop === false) {
                if (strlen($in) - $end > $maxHead) throw new HttpError('trailers', 431);
                break;
            }
            $at   = $stop + 4;
            $done = true;
            break;
        }

        if (strlen($body) + $size > $maxBody) throw new HttpError('body', 413);
        if (strlen($in) < $end + 2 + $size + 2) break;
        if (substr($in, $end + 2 + $size, 2) !== "\r\n") throw new HttpError('chunk end', 400);
        $body .= substr($in, $end + 2, $size);
        $at    = $end + 2 + $size + 2;
    }

    if ($at > 0) $in = substr($in, $at);
    return $done;
}

/**
 * Fills the superglobals and returns the object App::handle() gets.
 *
 * $peer: address of the other end, '' for a unix socket. $trusted: it may speak for the client.
 */
function build_request(object $raw, string $peer, bool $trusted, int $port, array &$uploads): object
{
    ['method' => $method, 'target' => $target, 'headers' => $headers, 'body' => $body] = (array) $raw;

    [$uri, $queryString] = explode('?', $target, 2) + [1 => ''];
    $contentType         = $headers['content-type'] ?? '';

    $_GET = $_POST = $_FILES = $_COOKIE = [];
    if ($queryString !== '') parse_str($queryString, $_GET);
    if (isset($headers['cookie'])) $_COOKIE = parse_cookies($headers['cookie']);

    if ($body !== '' && $method !== 'GET' && $method !== 'HEAD') {
        $type = strtolower($contentType);
        if (str_contains($type, 'application/x-www-form-urlencoded')) {
            parse_str($body, $_POST);
        } elseif (str_contains($type, 'application/json')) {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) $_POST = $decoded;
        } elseif (str_contains($type, 'multipart/form-data') && preg_match('/boundary=(?:"([^"]+)"|([^\s;,]+))/i', $contentType, $m)) {
            parse_multipart($body, $m[2] ?? $m[1], $_POST, $_FILES, $uploads);
        }
    }
    $_REQUEST = array_merge($_GET, $_POST);

    $host    = $headers['host'] ?? '';
    $name    = preg_replace('/:\d+$/', '', $host);
    $address = $peer !== '' ? $peer : '127.0.0.1';
    $https   = false;
    if ($trusted) {
        // The last entry of X-Forwarded-For is the one our proxy added; the ones before it are the client's claim.
        $forwarded = $headers['x-real-ip'] ?? trim(substr(strrchr(',' . ($headers['x-forwarded-for'] ?? ''), ','), 1));
        if (filter_var($forwarded, FILTER_VALIDATE_IP)) $address = $forwarded;
        if (isset($headers['x-forwarded-proto'])) {
            $https = strtolower($headers['x-forwarded-proto']) === 'https';
            $port  = $https ? 443 : 80;
        }
    }

    $now     = microtime(true);
    $_SERVER = [
        'REQUEST_METHOD'     => $method,
        'REQUEST_URI'        => $target,
        'PATH_INFO'          => $uri,
        'QUERY_STRING'       => $queryString,
        'HTTP_HOST'          => $host,
        'HTTP_USER_AGENT'    => '',
        'HTTP_ACCEPT'        => '',
        'CONTENT_TYPE'       => $contentType,
        'CONTENT_LENGTH'     => $headers['content-length'] ?? ($raw->chunked ? (string) strlen($body) : ''),
        'REMOTE_ADDR'        => $address,
        'SERVER_NAME'        => $name,
        'SERVER_PORT'        => (string) $port,
        'SERVER_PROTOCOL'    => "HTTP/$raw->version",
        'REQUEST_SCHEME'     => $https ? 'https' : 'http',
        'REQUEST_TIME'       => (int) $now,
        'REQUEST_TIME_FLOAT' => $now,
    ];
    if ($https) $_SERVER['HTTPS'] = 'on';

    foreach ($headers as $key => $value) {
        // "X_Real_IP" would end up under the same key as "X-Real-IP", so a client could replace the proxy's value.
        if (!str_contains($key, '_')) $_SERVER['HTTP_' . strtoupper(strtr($key, '-', '_'))] = $value;
    }

    return (object) [
        'method'      => $method,
        'uri'         => $uri,
        'fullUri'     => $target,
        'headers'     => $headers,
        'query'       => $_GET,
        'body'        => $body,
        'contentType' => $contentType,
    ];
}

/** Like PHP: values are decoded, names are not, and of two cookies with one name the first one counts. */
function parse_cookies(string $header): array
{
    $cookies = $nested = [];
    foreach (explode(';', $header) as $pair) {
        [$name, $value] = explode('=', ltrim($pair), 2) + [1 => ''];
        if ($name === '') continue;
        if (strpbrk($name, '[. ') === false) {
            $cookies[$name] ??= rawurldecode($value);
        } else {
            $nested[] = strtr($name, ['&' => '%26', '%' => '%25', '+' => '%2B']) . '=' . rawurlencode(rawurldecode($value));
        }
    }
    if ($nested) {
        parse_str(implode('&', $nested), $values);
        $cookies += $values;
    }
    return $cookies;
}

/**
 * $_POST and $_FILES in the shape PHP gives them, nested names included. $uploads collects the
 * temporary files, so they can be removed even if the application changed $_FILES.
 */
function parse_multipart(string $body, string $boundary, array &$post, array &$files, array &$uploads): void
{
    $fields = $fileFields = [];         // "name=index" pairs for parse_str, which knows PHP's naming rules
    $values = $fileValues = [];
    $body   = "\r\n$body";              // so the first delimiter looks like the others
    $mark   = "\r\n--$boundary";
    $at     = strpos($body, $mark);
    $limit  = (int) ini_get('max_file_uploads');

    while ($at !== false) {
        $at += strlen($mark);
        if (substr($body, $at, 2) === '--') break;
        $next  = strpos($body, $mark, $at);
        $start = strpos($body, "\r\n", $at);
        if ($next === false || $start === false) break; // cut off
        $split = strpos($body, "\r\n\r\n", $start);
        if ($split === false || $split > $next - 2) {
            $at = $next;
            continue;
        }

        $headers = substr($body, $start, $split - $start);
        $from    = $split + 4;
        $size    = max(0, $next - $from);
        $at      = $next;

        if (!preg_match('/^Content-Disposition:(.*)$/im', $headers, $m)) continue;
        $name     = multipart_parameter($m[1], 'name');
        $filename = multipart_parameter($m[1], 'filename');
        if ($name === null || $name === '') continue;

        if ($filename === null) {
            $fields[] = urlencode($name) . '=' . count($values);
            $values[] = substr($body, $from, $size);
            continue;
        }

        $file = ['name' => '', 'full_path' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];
        if ($filename !== '') {
            if (count($uploads) >= $limit) continue;
            $path  = tempnam(sys_get_temp_dir(), 'php_upload_');
            $saved = $path !== false && @file_put_contents($path, substr($body, $from, $size)) === $size;
            if ($path !== false) $uploads[] = $path;
            $file = [
                'name'      => basename(strtr($filename, '\\', '/')),
                'full_path' => $filename,
                'type'      => preg_match('/^Content-Type:[ \t]*([^\r\n]*)/im', $headers, $m) ? trim($m[1]) : '',
                'tmp_name'  => $saved ? $path : '',
                'error'     => $saved ? UPLOAD_ERR_OK : UPLOAD_ERR_CANT_WRITE,
                'size'      => $saved ? $size : 0,
            ];
        }
        // "u[a]" becomes u[name][a], u[size][a], ...
        [$base, $keys] = preg_match('/^([^\[]+)(\[.*)$/s', $name, $m) ? [$m[1], $m[2]] : [$name, ''];
        foreach ($file as $key => $value) {
            $fileFields[] = urlencode($base . "[$key]" . $keys) . '=' . count($fileValues);
            $fileValues[] = $value;
        }
    }

    parse_str(implode('&', $fields), $post);
    parse_str(implode('&', $fileFields), $files);
    array_walk_recursive($post, function (&$value) use ($values) { $value = $values[(int) $value]; });
    array_walk_recursive($files, function (&$value) use ($fileValues) { $value = $fileValues[(int) $value]; });
}

function multipart_parameter(string $line, string $parameter): ?string
{
    if (!preg_match('/;\s*' . $parameter . '=(?:"((?:[^"\\\\]|\\\\.)*)"|([^\s;]*))/i', $line, $m)) return null;
    return isset($m[2]) ? $m[2] : str_replace('\\"', '"', $m[1]);
}

/** Does $address belong to one of these addresses or networks ("10.0.0.0/8")? '' is a unix socket. */
function is_trusted(string $address, array $trusted): bool
{
    if ($address === '') return in_array('unix', $trusted, true);
    $binary = inet_pton(preg_replace('/^::ffff:(?=\d+\.)/', '', $address));
    foreach ($trusted as $entry) {
        [$network, $bits] = explode('/', $entry) + [1 => null];
        $network          = @inet_pton($network);
        if ($network === false || strlen($network) !== strlen($binary)) continue;
        $bits ??= strlen($network) * 8;
        $mask   = substr(str_repeat("\xff", $bits >> 3) . chr(0xff << (8 - $bits % 8) & 0xff) . str_repeat("\0", 16), 0, strlen($network));
        if (($binary & $mask) === ($network & $mask)) return true;
    }
    return false;
}
