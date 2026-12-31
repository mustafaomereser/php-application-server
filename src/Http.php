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
        'size'    => 0,     // how much of the body has arrived
        'max'     => 0,     // how much may
        'chunk'   => null,  // what the current chunk still brings; 0: only its line end
        'form'    => null,  // takes the body instead of 'body'
    ];
}

/** A part of the body, as it arrives. */
function take_body(object $head, string $data): void
{
    $head->size += strlen($data);
    if ($head->form) $head->form->feed($data);
    else $head->body .= $data;
}

/**
 * Moves what $in holds of a chunked body to the request. Returns true once the last chunk was read.
 */
function read_chunks(string &$in, object $head, int $maxHead): bool
{
    $at   = 0;
    $done = false;
    while (true) {
        if ($head->chunk === null) {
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
            if ($head->size + $size > $head->max) throw new HttpError('body', 413);
            $head->chunk = $size;
            $at          = $end + 2;
        }

        if ($head->chunk > 0) {
            $size = min($head->chunk, strlen($in) - $at);
            if ($size > 0) take_body($head, substr($in, $at, $size));
            $at          += $size;
            $head->chunk -= $size;
            if ($head->chunk > 0) break;
        }

        if (strlen($in) - $at < 2) break;
        if (substr($in, $at, 2) !== "\r\n") throw new HttpError('chunk end', 400);
        $at          += 2;
        $head->chunk  = null;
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

    if ($raw->form) {
        $raw->form->finish($_POST, $_FILES, $uploads);
    } elseif ($body !== '' && $method !== 'GET' && $method !== 'HEAD') {
        $type = strtolower($contentType);
        if (str_contains($type, 'application/x-www-form-urlencoded')) {
            parse_str($body, $_POST);
        } elseif (str_contains($type, 'application/json')) {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) $_POST = $decoded;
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
        'CONTENT_LENGTH'     => $headers['content-length'] ?? ($raw->chunked ? (string) $raw->size : ''),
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

/** Where uploads are kept until the application moves them. */
function upload_dir(): string
{
    return ini_get('upload_tmp_dir') ?: sys_get_temp_dir();
}

/**
 * A multipart/form-data body, read while it arrives: files go straight to the disk, so their size does
 * not matter for the memory. In the end $_POST and $_FILES have the shape PHP gives them.
 */
final class Multipart
{
    private const MAX_PART_HEAD = 16384;

    private string $mark;
    private string $buffer = "\r\n";    // so the first delimiter looks like the others
    private bool $inHead   = false;     // between a delimiter and the data that follows it
    private bool $done     = false;
    private int $skip      = 0;         // line end of the part's head, still in the buffer: it may belong to the next delimiter
    private int $text      = 0;
    private array $fields  = [];        // "name=index" pairs for parse_str, which knows PHP's naming rules
    private array $values  = [];
    private array $fileFields = [];
    private array $fileValues = [];
    private array $paths      = [];     // removed with this object, unless finish() has passed them on
    private int $files        = 0;
    private int $maxFiles;
    private int $maxFields;
    private ?object $part     = null;   // the current one, null if it is ignored
    private int $owner;

    public static function of(object $head, int $maxText): ?self
    {
        $type = $head->headers['content-type'] ?? '';
        if ($head->method === 'GET' || $head->method === 'HEAD' || stripos($type, 'multipart/form-data') === false) return null;
        return preg_match('/boundary=(?:"([^"]+)"|([^\s;,]+))/i', $type, $m) ? new self($m[2] ?? $m[1], $maxText) : null;
    }

    /** @param int $maxText bytes for everything that is not a file, because that is held in memory */
    public function __construct(string $boundary, private int $maxText)
    {
        $this->mark      = "\r\n--$boundary";
        $this->maxFiles  = (int) ini_get('max_file_uploads');
        $this->maxFields = (int) ini_get('max_input_vars');
        $this->owner     = getmypid();
    }

    /** Dropped half way: the client has left, or its request was refused. */
    public function __destruct()
    {
        if ($this->owner === getmypid()) foreach ($this->paths as $path) @unlink($path);
    }

    public function feed(string $data): void
    {
        if ($this->done) return;
        $this->buffer .= $data;
        $length = strlen($this->buffer);
        $mark   = strlen($this->mark);
        $at     = 0;
        while (true) {
            if ($this->inHead) {
                if ($length - $at < 2) break;
                if (substr_compare($this->buffer, '--', $at, 2) === 0) {
                    $this->done   = true;
                    $this->buffer = '';
                    return;
                }
                $split = strpos($this->buffer, "\r\n\r\n", $at);
                $next  = strpos($this->buffer, $this->mark, $at);
                if ($next !== false && ($split === false || $next < $split)) {
                    $at = $next + $mark; // a part without an end of its head
                    continue;
                }
                if (($split === false ? $length : $split) - $at > self::MAX_PART_HEAD) throw new HttpError('part head', 431);
                if ($split === false) break;
                $this->begin((string) strstr(substr($this->buffer, $at, $split - $at), "\r\n"));
                $this->inHead = false;
                $this->skip   = 2;
                $at           = $split + 2;
            }

            $next = strpos($this->buffer, $this->mark, $at);
            if ($next === false) {
                $size = $length - $at - $mark + 1; // the rest may be the start of a delimiter
                if ($size > 0) {
                    $this->take(substr($this->buffer, $at, $size));
                    $at += $size;
                }
                break;
            }
            $this->take(substr($this->buffer, $at, $next - $at));
            $this->end();
            $this->inHead = true;
            $at           = $next + $mark;
        }
        $this->buffer = substr($this->buffer, $at);
    }

    /** $uploads collects the temporary files, so they can be removed even if the application changed $_FILES. */
    public function finish(array &$post, array &$files, array &$uploads): void
    {
        $this->drop(); // cut off
        parse_str(implode('&', $this->fields), $post);
        parse_str(implode('&', $this->fileFields), $files);
        array_walk_recursive($post, function (&$value) { $value = $this->values[(int) $value]; });
        array_walk_recursive($files, function (&$value) { $value = $this->fileValues[(int) $value]; });
        array_push($uploads, ...array_values($this->paths));
        $this->paths = [];
    }

    private function begin(string $head): void
    {
        $this->part = null;
        $this->count(strlen($head));
        if (!preg_match('/^Content-Disposition:(.*)$/im', $head, $m)) return;
        $name     = multipart_parameter($m[1], 'name');
        $filename = multipart_parameter($m[1], 'filename');
        if ($name === null || $name === '') return;

        $part = (object) ['name' => $name, 'value' => null, 'file' => null, 'stream' => null, 'path' => null];
        if ($filename === null) {
            if (count($this->values) >= $this->maxFields) return;
            $part->value = '';
        } else {
            if (count($this->fileValues) + 6 > $this->maxFields) return;
            $part->file = ['name' => '', 'full_path' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];
            if ($filename !== '') {
                if ($this->files >= $this->maxFiles) return;
                $this->files++;
                $part->file = [
                    'name'      => basename(strtr($filename, '\\', '/')),
                    'full_path' => $filename,
                    'type'      => preg_match('/^Content-Type:[ \t]*([^\r\n]*)/im', $head, $m) ? trim($m[1]) : '',
                    'tmp_name'  => '',
                    'error'     => UPLOAD_ERR_CANT_WRITE,
                    'size'      => 0,
                ];
                // The process id: after a kill the pool finds them by it, see Pool::reap().
                $part->path = @tempnam(upload_dir(), 'php_upload_' . $this->owner . '_') ?: null;
                if ($part->path !== null) {
                    $this->paths[$part->path] = $part->path;
                    $part->stream             = @fopen($part->path, 'wb') ?: null;
                }
            }
        }
        $this->part = $part;
    }

    private function take(string $data): void
    {
        if ($this->skip > 0 && $data !== '') {
            $skipped     = min($this->skip, strlen($data));
            $data        = substr($data, $skipped);
            $this->skip -= $skipped;
        }
        if (!$this->part || $data === '') return;
        if ($this->part->value !== null) {
            $this->count(strlen($data));
            $this->part->value .= $data;
        } elseif ($this->part->stream) {
            // On a full disk the rest is read and thrown away; the application sees the error.
            if (@fwrite($this->part->stream, $data) === strlen($data)) $this->part->file['size'] += strlen($data);
            else $this->drop(false);
        }
    }

    private function end(): void
    {
        $part       = $this->part;
        $this->part = null;
        if (!$part) return;
        if ($part->value !== null) {
            $this->fields[] = urlencode($part->name) . '=' . count($this->values);
            $this->values[] = $part->value;
            return;
        }
        if ($part->stream) {
            fclose($part->stream);
            $part->file['tmp_name'] = $part->path;
            $part->file['error']    = UPLOAD_ERR_OK;
        }
        // "u[a]" becomes u[name][a], u[size][a], ...
        [$base, $keys] = preg_match('/^([^\[]+)(\[.*)$/s', $part->name, $m) ? [$m[1], $m[2]] : [$part->name, ''];
        foreach ($part->file as $key => $value) {
            $this->fileFields[] = urlencode($base . "[$key]" . $keys) . '=' . count($this->fileValues);
            $this->fileValues[] = $value;
        }
    }

    /** Gives up the file of the current part, and the part itself unless it is to be reported. */
    private function drop(bool $part = true): void
    {
        if ($this->part?->stream) {
            fclose($this->part->stream);
            @unlink($this->part->path);
            unset($this->paths[$this->part->path]);
            $this->part->stream       = null;
            $this->part->file['size'] = 0;
        }
        if ($part) $this->part = null;
    }

    private function count(int $bytes): void
    {
        $this->text += $bytes;
        if ($this->text > $this->maxText) throw new HttpError('form fields', 413);
    }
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
