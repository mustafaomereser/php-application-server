# Mini PHP Application Server / Mini PHP Uygulama Sunucusu

## English Version

### Description
A small application server in plain PHP. Your application is constructed once per worker process, stays in memory, and answers many requests. It is meant to run behind nginx.

### How it works
- The first process opens the listening socket and never loads your application. It starts a second PHP process that forks the workers.
- All workers wait on the same socket. A worker takes a connection only when it is free and runs one request at a time, so a request does not wait behind a slow page while another worker has nothing to do.
- Connections that wait for the client (half a request, a slow reader) are set aside and do not hold a worker.
- The number of workers is the number of requests that run at the same time. With `max-workers` it grows while all of them wait for a database or another service, and shrinks again.

### Features
- Superglobals like under PHP-FPM: `$_GET`, `$_POST`, `$_FILES`, `$_COOKIE`, `$_REQUEST`, `$_SERVER`
- `multipart/form-data`, form and JSON bodies (JSON objects and arrays go to `$_POST`), chunked bodies
- Keep-alive, pipelined requests, `HEAD`, `Expect: 100-continue`
- Limits for headers and body, `400` for malformed requests
- Workers are replaced after `maxRequests`, and when they die
- Graceful stop, and reload to new code, options and server version without refusing a request
- A worker with nothing to do gives the memory of its requests back to the system
- A page that hangs is ended and named in the log, with `request-timeout`; a slow one is named with `slow-log`
- Uploads go to the disk while they arrive, responses can be sent in parts: neither needs the memory of the whole file
- Queue workers and scheduled commands run beside it, with `programs`
- After each request the superglobals, session, response code, `header()` list and uploaded temporary files are cleaned up, and `App::reset()` is called for the rest

### Requirements
- PHP 8.2 or higher (CLI) with the extensions `pcntl`, `posix` and `sockets`
- Linux. macOS has the needed functions too, but the server is not tested there: `-d` flags are not passed on to the workers, put them in `php.ini`. Windows: use WSL.
- nginx in front, for TLS, static files and slow clients

### The application
`App.php` defines a class `App`:

```php
class App
{
    public function __construct() {}                                    // once per worker: load the framework, connect to the database
    public function handle(object $req, bool $keepAlive): string|iterable {}     // the whole HTTP response, status line included, or its parts
    public function reset(): void {}                                    // after every request: forget everything about it
}
```

`$req` has `method`, `uri` (without the query string), `fullUri`, `headers` (lower case names), `query`, `body`, `contentType`.

- `header()`, `setcookie()` and `http_response_code()` can be called but are not sent. Put headers and cookies in the string you return.
- Send a `Content-Length`. Without one the connection is closed after the response.
- What you `echo` outside of an output buffer goes to the log.
- Static properties and globals live on into the next request, which belongs to somebody else. Clear them in `reset()`.
- An exception from `handle()` is logged and answered with a plain `500`. After `exit()` or a fatal error the worker is replaced. If `reset()` throws, the worker is replaced too.
- `WORKER_ID` is the number of the worker.

### Install
Clone the repository, or add it to a project with Composer:

```bash
composer require mustafaomereser/php-application-server
vendor/bin/app-server server.json       # the same as php server.php server.json
```

### server.json
Put it into your project and start the server with it:

```json
{
    "dir": ".",
    "app": "App.php",
    "listen": "unix:/run/myapp/app.sock",
    "workers": 8,
    "max-requests": 1000,
    "max-body": "16M",
    "pid-file": "/run/myapp/app.pid",
    "trusted-proxies": ["unix", "10.0.0.0/8"],
    "php": {
        "opcache.enable_cli": 1,
        "opcache.validate_timestamps": 0,
        "opcache.jit": "tracing",
        "opcache.jit_buffer_size": "64M"
    }
}
```

- `dir` is the working directory of the application. Default: the directory of the file. Other paths in the file start there.
- The names are those of the options below. All are optional.
- `php` holds settings for the workers, as with `php -d`.
- An option on the command line wins over the file.
- Without arguments, a `server.json` in the current directory is used.

### Start
```bash
php server.php /var/www/myapp/server.json
php server.php                      # 127.0.0.1:8080, 20 workers
php server.php 8080 4 1000          # [port] [workers] [maxRequests]
php server.php --listen=unix:/run/myapp/app.sock --workers=4
php server.php --help
```

| Option | Default | Description |
|--------|---------|-------------|
| `--port` | 8080 | TCP port on 127.0.0.1, same as the first argument |
| `--workers` | 20 | Worker processes, same as the second argument |
| `--max-workers` | 0 | Start more workers, up to this many, while all of them wait. 0: the number stays the same |
| `--max-requests` | 1000 | A worker is replaced after this many requests (up to 10 % earlier, so that not all go at once). 0: never. Same as the third argument |
| `--listen` | | `host:port` or `unix:/path`, instead of the port |
| `--socket-mode` | 0660 | File mode of the unix socket. nginx needs write access |
| `--backlog` | 16384 | Connections that may wait for a free worker. The kernel caps it at `net.core.somaxconn` |
| `--dir` | | Working directory of the application |
| `--app` | App.php | File with the `App` class. Default: in the working directory, else next to `server.php` |
| `--pid-file` | | The id of the first process is written here, for the signals below |
| `--max-head` | 16K | Largest request line and headers together, above it `431` |
| `--max-body` | 16M | Largest request body, above it `413`. It is held in memory |
| `--max-upload` | 0 | The same for `multipart/form-data`: files go to the disk, only the other fields count for `--max-body`. 0: as `--max-body` |
| `--read-timeout` | 30 | Seconds for the headers to arrive, and for a pause in the body, then `408` |
| `--write-timeout` | 30 | Seconds a client may stop reading the response |
| `--keep-alive` | 5 | Seconds an idle connection is kept. 0: close after each response |
| `--request-timeout` | 0 | Seconds a request may take. Then its worker is killed and replaced, the client gets no answer (nginx: `502`), and the log names the page. 0: no limit. See `AppServer::timeout()` below |
| `--slow-log` | 0 | A request that takes longer than this many seconds (`0.5` too) is written to the log, with how much of it was computing: the rest was waiting, for a database for example. Those with `AppServer::timeout()` or a response in parts are left out. 0: none |
| `--watch` | 0 | For development: a reload by itself when a file changes that the application has loaded, or a new one appears beside those it reads at the start |
| `--stop-timeout` | 30 | Seconds a running request gets to finish on stop and reload, then it is killed. A reload lets those with `AppServer::timeout()` go on |
| `--trusted-proxies` | 127.0.0.0/8,::1,unix | Addresses, networks or `unix` whose proxy headers are believed |

`upload_max_filesize` and `post_max_size` do not apply, `--max-upload` does. The files wait in `upload_tmp_dir`, by default `/tmp`: where that is a RAM disk (`df /tmp` says `tmpfs`), set it to a directory on the disk under `php` in `server.json`. `$req->body` is empty for a form with files. `max_file_uploads` and `max_input_vars` do.

**Behind a proxy:** for a trusted peer `REMOTE_ADDR` comes from `X-Real-IP` (else from the last entry of `X-Forwarded-For`), and `HTTPS` and `SERVER_PORT` from `X-Forwarded-Proto`. Without that header the request counts as plain `http`.

**Work that takes longer:** `request-timeout` is for pages that hang. Where you know that it takes long, say so in the code:
```php
AppServer::timeout(0);          // no limit from here on, until the work is done
$this->buildReport();
AppServer::timeout('default');  // the normal limit again, counted from here
```
- `AppServer::timeout(1800)` gives half an hour from that line on. Forgetting `'default'` does no harm, the next request starts with the normal limit.
- **A reload waits** for such a request: the new workers serve meanwhile. Stopping or restarting the server does not, it ends the request after `stop-timeout`. Work that must not be lost belongs in a queue.
- **Recommended:** let only a few of them run at once, half of the workers at most. Each one holds a worker, and when all are taken the whole site waits. The server does not enforce this.
- nginx gives up after 60 seconds and shows `504`; the work goes on, but nobody sees the answer. Raise `proxy_read_timeout` for that address, or answer at once and show the result later.
- With PHP-FPM the same line calls `set_time_limit()`, as long as the package is installed with Composer.

**A response in parts:** a string is held in memory as a whole. For a big file, or to show progress, let `handle()` return a generator. The first part is the complete head, each part is with the client before the next one is made:
```php
private function download(string $path): Generator
{
    yield "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nContent-Length: " . filesize($path) . "\r\n\r\n";
    for ($file = fopen($path, 'rb'); !feof($file);) yield fread($file, 262144);
}
```
- Without `Content-Length` the parts are sent as chunks (HTTP/1.1). nginx collects them before it passes them on; for progress add the header `X-Accel-Buffering: no`.
- As long as parts arrive, `request-timeout` starts again, and a reload waits.
- If the client leaves, the generator ends and its `finally` runs. With `ignore_user_abort(true)` it goes on to the end.
- An exception after the first part cuts the response short and closes the connection, so the client can tell.
- The worker is busy until the last part. An ordinary response takes the same way as before and costs nothing more.

**Programs beside it:** a queue worker or a scheduled command needs no service or crontab of its own.
```json
"programs": {
    "queue": "php worker.php",
    "mails": { "command": "php worker.php mails", "processes": 2 },
    "cleanup": { "command": "php cleanup.php", "every": 60 }
}
```
- They start when the workers are ready, in `dir`, and what they print goes to the log. `php` is the PHP that runs the server.
- One that ends is started again: at once, or after 1, 2, 4 ... 30 seconds if it ran for less than 5.
- `every`: run it, and again at the next full 60 seconds (or whatever the number is). A run that is due while the last one still works is left out.
- A reload tells them to end with `SIGTERM` and starts them with the new code as soon as they have, however long that takes. A stop gives them `stop-timeout`. A queue worker should finish its job on `SIGTERM`; PHP ends at once without a handler.
- None runs twice, not during a reload and not after a crash of the server.
- For a command with quotes, `&&` or `>` a shell is used; begin with `exec`, or `SIGTERM` reaches only the shell.

**What is going on:** `php server.php --status` lists the servers of this machine with every worker: memory, requests so far, and the request it works on with its time, the longest first. Run it as the user of the server or as root; the requests are known when `request-timeout` is set.

**How many workers:** measured on 4 cores with 64 connections. A page that only computes gains little above 1 to 2 workers per core (72,000 requests/s with 4 workers, 79,600 with 6, no more after that). A page with a MySQL query, the database running on other cores, went from 16,300 requests/s with 4 workers to 35,000 with 16, and not higher with 32. Pages that wait for other services need more, about as many as are waiting at the same time. Every worker holds its own copy of the application and its own database connection.

**Slow pages, `max-workers`:** when connections wait although most workers only wait themselves, half as many again are started, within about a tenth of a second and until `max-workers` is reached. When the workers compute, the CPU is the limit and none are added. After 10 seconds without waiting connections they leave again, a few per second. Measured with a page that waits 100 ms and 1,000 clients: 624 requests/s with 64 workers, 4,990 with `max-workers` 512, for 680 MB instead of 108. Writing to MySQL on one core went from 1,435 to 2,500 requests/s with 4 workers and `max-workers` 32. 

It stops by itself where there is no room:
- **Memory:** no worker is added when less than 15 % of the memory would stay free, of the machine or of the systemd or Docker limit, whichever is tighter. Below 5 % the added ones leave.
- **Database:** every worker holds a connection, and MySQL allows 151 by default. Give your `App` a method that says how many workers fit; it is asked after each request until it answers something other than `null`:
```php
public function maxWorkers(): ?int
{
    return $this->pdo ? (int) ($this->pdo->query('SELECT @@max_connections')->fetchColumn() * 0.8) : null;
}
```
Without it, keep `max-workers` below `max_connections` yourself.

**Thousands of connections at once:** they wait in a queue of the kernel, which allows 4096 on most systems. Above that nginx answers `502`. The `ExecStartPre` line of the systemd unit below raises it at every start. nginx needs room as well: `worker_connections 32768;` in `events` and `worker_rlimit_nofile 65536;`. `install.sh` does both, and the server says at the start when the kernel allows less. Without systemd: `sysctl -w net.core.somaxconn=16384` before the start, in Docker `--sysctl net.core.somaxconn=16384`. With 10,000 clients of a page with a MySQL query, 211,000 failed answers in 5 seconds became none.

### Signals and logs
| Signal to the first process | Effect |
|--------|--------|
| `SIGTERM`, `SIGINT` | Stop: running requests finish, then the server ends |
| `SIGHUP`, `SIGUSR2` | Reload: new workers start, and when all of them are ready the old ones finish and end |

- A reload replaces every process, the first one as well (its process id stays), so new code is used also with `opcache.validate_timestamps=0`. For the moment of the change both sets of workers are in memory.
- If the new workers do not start (a syntax error, an exception in the constructor), the old ones keep serving. The reason is in the log.
- A worker that cannot start is tried again after 1, 2, 4 ... 30 seconds.
- A reload reads all of `server.json` again and uses an updated server too. Only a change of the command line, for example in the systemd unit, needs a restart. A mistake in the file is logged and the old workers stay. Coming from 1.1 or older, restart once.
- The log goes to STDERR, with systemd to the journal.

### Production setup
```bash
bash install.sh
```

It asks for the app name, workers, max requests, domain and e-mail address, then:
1. installs PHP, nginx and Certbot if they are missing
2. copies the directory to `/var/www/<app>`, without `.git` and `*.pem`
3. creates and starts the systemd service
4. sets up nginx on port 80, gets the certificate, and adds the TLS part

It can be run again; an existing certificate is kept.

**Deploy:** copy the new code to `/var/www/<app>`, then
```bash
sudo systemctl reload myapp
```
If you deploy by switching a symlink, pass the path through the symlink as `--app=/var/www/myapp/current/App.php`.

### Manual production setup

**systemd**, `/etc/systemd/system/myapp.service`:
```ini
[Unit]
Description=PHP application server (myapp)
After=network.target

[Service]
# How many connections may wait for a worker: the kernel's 4096 are gone when thousands of visitors come at once. The + is for root.
ExecStartPre=-+/bin/sh -c 'read n < /proc/sys/net/core/somaxconn; [ "$$n" -ge 16384 ] || echo 16384 > /proc/sys/net/core/somaxconn'
ExecStart=/usr/bin/php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M /var/www/myapp/server.php --listen=unix:/run/myapp/app.sock --app=/var/www/myapp/App.php --workers=4 --max-requests=1000 --request-timeout=300
ExecReload=/bin/kill -HUP $MAINPID
WorkingDirectory=/var/www/myapp
RuntimeDirectory=myapp
User=www-data
Group=www-data
Restart=always
KillMode=mixed
# A worker that takes all the memory is replaced, the others go on.
OOMPolicy=continue
LimitNOFILE=65536
TimeoutStopSec=40

[Install]
WantedBy=multi-user.target
```
```bash
sudo systemctl daemon-reload
sudo systemctl enable --now myapp
```
If a page behaves differently than under PHP-FPM, try it without the two `jit` settings first.

**nginx**:
```nginx
upstream myapp_backend {
    # No keepalive: a worker serves one connection at a time, and a new one always goes to a free worker.
    server unix:/run/myapp/app.sock;
}

server {
    listen 443 ssl;
    server_name yourdomain.com;

    ssl_certificate /etc/letsencrypt/live/yourdomain.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/yourdomain.com/privkey.pem;

    client_max_body_size 16m;   # same as --max-upload

    location / {
        proxy_pass http://myapp_backend;
        proxy_http_version 1.1;
        proxy_set_header Connection close;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```
Leave `proxy_buffering` and `proxy_request_buffering` on, which is the default: nginx then waits for slow clients. A unix socket is faster here than TCP, because every request opens a connection.

### Not supported
- TLS, HTTP/2, WebSocket, static files: that is nginx's part
- `move_uploaded_file()` and `is_uploaded_file()`: PHP does not know these uploads. Use `rename()` or `copy()` with `tmp_name`
- Background programs started with `exec()` inherit the listening socket. Over TCP the port stays in use until they end

### Upgrading from the first version
- It listens on `127.0.0.1` and not on `0.0.0.0`. For the old behaviour: `--listen=0.0.0.0:8080`.
- `HTTPS` was always `on`. Now nginx has to send `X-Forwarded-Proto`, see above.
- Remove `keepalive` from the nginx upstream and set `Connection close`.
- The application is constructed in each worker, not once before all of them.

### Tests and debugging
```bash
php tests/run.php                   # all tests, about two minutes, Linux only
php tests/run.php --filter=reload

curl -i http://127.0.0.1:8080/
curl -i --unix-socket /run/myapp/app.sock http://localhost/
sudo journalctl -u myapp -f
```

---

## Türkçe Versiyon

### Tanım
Düz PHP ile yazılmış küçük bir uygulama sunucusu. Uygulamanız her worker sürecinde bir kez kurulur, bellekte kalır ve çok sayıda isteğe cevap verir. nginx arkasında çalışmak için yapılmıştır.

### Nasıl çalışır
- İlk süreç dinleme soketini açar ve uygulamanızı hiç yüklemez. Worker'ları fork eden ikinci bir PHP süreci başlatır.
- Bütün worker'lar aynı soketi bekler. Bir worker yalnız boşken bağlantı alır ve aynı anda tek istek çalıştırır. Böylece boşta worker varken hiçbir istek yavaş bir sayfanın arkasında beklemez.
- İstemciyi bekleyen bağlantılar (yarım gelmiş istek, yavaş okuyan istemci) kenara alınır, worker'ı tutmaz.
- Worker sayısı, aynı anda çalışan istek sayısıdır. `max-workers` verilirse, hepsi veritabanını veya başka bir servisi beklerken bu sayı artar, sonra geri iner.

### Özellikler
- Superglobal'ler PHP-FPM'deki gibi: `$_GET`, `$_POST`, `$_FILES`, `$_COOKIE`, `$_REQUEST`, `$_SERVER`
- `multipart/form-data`, form ve JSON gövdeleri (JSON nesne ve dizileri `$_POST`'a yazılır), chunked gövdeler
- Keep-alive, art arda gönderilen istekler (pipelining), `HEAD`, `Expect: 100-continue`
- Header ve gövde sınırları, bozuk isteğe `400`
- Worker'lar `maxRequests` sonrasında ve öldüklerinde yenilenir
- Düzgün durma ve istek reddetmeden yeni koda geçme
- Yüklemeler gelirken diske yazılır, cevaplar parça parça gönderilebilir: ikisi de dosyanın tamamı kadar bellek istemez
- `programs` ile kuyruk işçileri ve zamanlanmış komutlar sunucuyla birlikte çalışır
- Her istekten sonra superglobal'ler, session, cevap kodu, `header()` listesi ve yüklenen geçici dosyalar temizlenir; kalanı için `App::reset()` çağrılır

### Gereksinimler
- PHP 8.2 veya üstü (CLI), `pcntl`, `posix` ve `sockets` eklentileriyle
- Linux. Gereken fonksiyonlar macOS'ta da var ama sunucu orada denenmedi: `-d` ayarları worker'lara geçmez, `php.ini`'ye yazın. Windows'ta WSL kullanın.
- Önünde nginx: TLS, statik dosyalar ve yavaş istemciler için

### Uygulama
`App.php`, `App` sınıfını tanımlar:

```php
class App
{
    public function __construct() {}                                    // worker başına bir kez: framework'ü yükle, veritabanına bağlan
    public function handle(object $req, bool $keepAlive): string|iterable {}     // durum satırı dahil HTTP cevabının tamamı ya da parçaları
    public function reset(): void {}                                    // her istekten sonra: o istekle ilgili her şeyi unut
}
```

`$req` alanları: `method`, `uri` (query string'siz), `fullUri`, `headers` (adlar küçük harf), `query`, `body`, `contentType`.

- `header()`, `setcookie()` ve `http_response_code()` çağrılabilir ama gönderilmez. Header ve cookie'leri döndürdüğünüz metne yazın.
- `Content-Length` gönderin. Yoksa bağlantı cevaptan sonra kapatılır.
- Çıktı tamponu dışında `echo` edilenler log'a gider.
- Statik özellikler ve global'ler bir sonraki isteğe kalır; o istek başkasınındır. `reset()` içinde temizleyin.
- `handle()` içinden çıkan exception log'a yazılır, istemciye sade bir `500` gider. `exit()` veya fatal error sonrası worker yenilenir. `reset()` exception atarsa da yenilenir.
- `WORKER_ID` worker'ın numarasıdır.

### Kurulum
Repoyu klonlayın ya da Composer ile projeye ekleyin:

```bash
composer require mustafaomereser/php-application-server
vendor/bin/app-server server.json       # php server.php server.json ile aynı
```

### server.json
Projenize koyun ve sunucuyu onunla başlatın:

```json
{
    "dir": ".",
    "app": "App.php",
    "listen": "unix:/run/myapp/app.sock",
    "workers": 8,
    "max-requests": 1000,
    "max-body": "16M",
    "pid-file": "/run/myapp/app.pid",
    "trusted-proxies": ["unix", "10.0.0.0/8"],
    "php": {
        "opcache.enable_cli": 1,
        "opcache.validate_timestamps": 0,
        "opcache.jit": "tracing",
        "opcache.jit_buffer_size": "64M"
    }
}
```

- `dir` uygulamanın çalışma dizinidir. Varsayılan: dosyanın bulunduğu dizin. Dosyadaki diğer yollar buradan başlar.
- Adlar aşağıdaki seçeneklerle aynıdır. Hepsi isteğe bağlıdır.
- `php`, worker'ların PHP ayarlarıdır, `php -d` gibi.
- Komut satırındaki seçenek dosyadakini ezer.
- Parametre verilmezse bulunulan dizindeki `server.json` kullanılır.

### Başlatma
```bash
php server.php /var/www/myapp/server.json
php server.php                      # 127.0.0.1:8080, 20 worker
php server.php 8080 4 1000          # [port] [worker sayısı] [maxRequests]
php server.php --listen=unix:/run/myapp/app.sock --workers=4
php server.php --help
```

| Seçenek | Varsayılan | Açıklama |
|---------|------------|----------|
| `--port` | 8080 | 127.0.0.1 üzerindeki TCP portu, ilk parametreyle aynı |
| `--workers` | 20 | Worker süreci sayısı, ikinci parametreyle aynı |
| `--max-workers` | 0 | Worker'ların hepsi beklerken bu sayıya kadar yenileri açılır. 0: sayı değişmez |
| `--max-requests` | 1000 | Worker bu kadar istekten sonra yenilenir (hepsi aynı anda yenilenmesin diye %10'a kadar erken). 0: hiç. Üçüncü parametreyle aynı |
| `--listen` | | Port yerine `host:port` veya `unix:/yol` |
| `--socket-mode` | 0660 | Unix soketinin dosya izni. nginx'in yazma izni olmalı |
| `--backlog` | 16384 | Boş worker bekleyebilecek bağlantı sayısı. Çekirdek bunu `net.core.somaxconn` ile sınırlar |
| `--dir` | | Uygulamanın çalışma dizini |
| `--app` | App.php | `App` sınıfının dosyası. Varsayılan: çalışma dizininde, yoksa `server.php`'nin yanında |
| `--pid-file` | | İlk sürecin numarası buraya yazılır, aşağıdaki sinyaller için |
| `--max-head` | 16K | İstek satırı ve header'ların toplam sınırı, aşılırsa `431` |
| `--max-body` | 16M | İstek gövdesi sınırı, aşılırsa `413`. Gövde bellekte tutulur |
| `--max-upload` | 0 | Aynı sınır, `multipart/form-data` için: dosyalar diske gider, `--max-body` yalnız öteki alanlar için geçerlidir. 0: `--max-body` kadar |
| `--read-timeout` | 30 | Header'ların gelmesi ve gövdedeki duraklama için saniye, sonra `408` |
| `--write-timeout` | 30 | İstemcinin cevabı okumaya ara verebileceği saniye |
| `--keep-alive` | 5 | Boştaki bağlantının tutulacağı saniye. 0: her cevaptan sonra kapat |
| `--request-timeout` | 0 | Bir isteğin sürebileceği saniye. Aşılırsa worker'ı öldürülüp yenilenir, istemci cevap alamaz (nginx: `502`), sayfanın adı log'a yazılır. 0: sınır yok |
| `--slow-log` | 0 | Bu kadar saniyeden (`0.5` de olur) uzun süren istek log'a yazılır, ne kadarının hesaplama olduğuyla birlikte: kalanı beklemedir, örneğin veritabanı. `AppServer::timeout()` kullananlar ve parça parça cevaplar yazılmaz. 0: kapalı |
| `--watch` | 0 | Geliştirme için: uygulamanın yüklediği bir dosya değişince veya açılışta okunanların yanına yenisi eklenince kendisi yeniler |
| `--stop-timeout` | 30 | Durma ve yenilemede çalışan isteğe tanınan saniye, sonra öldürülür. Yenileme, `AppServer::timeout()` kullananları bekler |
| `--trusted-proxies` | 127.0.0.0/8,::1,unix | Proxy header'larına inanılacak adresler, ağlar veya `unix` |

`upload_max_filesize` ve `post_max_size` geçerli değildir, yerine `--max-upload` geçerlidir. Dosyalar `upload_tmp_dir` içinde bekler, varsayılanı `/tmp`: orası RAM diskiyse (`df /tmp` çıktısında `tmpfs`), `server.json` içinde `php` altında diskte bir klasör verin. Dosyalı formda `$req->body` boştur. `max_file_uploads` ve `max_input_vars` geçerlidir.

**Proxy arkasında:** güvenilen bir uçtan gelen istekte `REMOTE_ADDR` değeri `X-Real-IP`'den (yoksa `X-Forwarded-For`'un son değerinden), `HTTPS` ve `SERVER_PORT` ise `X-Forwarded-Proto`'dan alınır. Bu header yoksa istek düz `http` sayılır.

**Uzun süren işler:** `request-timeout` takılan sayfalar içindir. Uzun süreceğini bildiğiniz yerde kodda söyleyin:
```php
AppServer::timeout(0);          // buradan sonra sınır yok, iş bitene kadar sürer
$this->raporuHazirla();
AppServer::timeout('default');  // yine normal sınır, buradan itibaren sayılır
```
- `AppServer::timeout(1800)` o satırdan itibaren yarım saat verir. `'default'` yazmayı unutmak sorun olmaz, sonraki istek normal sınırla başlar.
- **Yenileme (reload) böyle bir isteği bekler**, yeni worker'lar bu sırada siteyi açık tutar. Durdurma ve yeniden başlatma beklemez, `stop-timeout` sonunda isteği keser. Kaybolmaması gereken iş kuyrukta durmalıdır.
- **Öneri:** aynı anda az sayıda çalışsın, en fazla worker'ların yarısı. Her biri bir worker tutar, hepsi dolarsa bütün site bekler. Sunucu bunu zorlamaz.
- nginx 60 saniye sonra vazgeçip `504` gösterir; iş sürer ama cevabı kimse görmez. O adres için `proxy_read_timeout`'u artırın ya da hemen cevap verip sonucu sonra gösterin.
- PHP-FPM'de aynı satır `set_time_limit()` çağırır, paket Composer ile kuruluysa.

**Parça parça cevap:** metin olarak dönen cevap tümüyle bellekte tutulur. Büyük dosya veya canlı ilerleme için `handle()` bir generator döndürsün (örnek İngilizce bölümde). İlk parça header'ların tamamıdır; her parça, sonraki üretilmeden önce istemciye ulaşır.
- `Content-Length` yoksa parçalar chunk olarak gider (HTTP/1.1). nginx bunları biriktirip gönderir; ilerleme göstermek için `X-Accel-Buffering: no` header'ı ekleyin.
- Parçalar geldikçe `request-timeout` baştan başlar, yenileme de bekler.
- İstemci ayrılırsa generator biter ve `finally` bloğu çalışır. `ignore_user_abort(true)` ile sonuna kadar sürer.
- İlk parçadan sonraki exception cevabı yarıda keser ve bağlantıyı kapatır, istemci bunu anlar.
- Worker son parçaya kadar meşguldür. Normal cevabın yolu değişmez, ek maliyeti yoktur.

**Yanında çalışan programlar:** kuyruk işçisi veya zamanlanmış komut için ayrı servis ya da crontab gerekmez, `server.json` içine `programs` yazılır (örnek İngilizce bölümde).
- Worker'lar hazır olunca `dir` içinde başlarlar, yazdıkları log'a gider. `php`, sunucuyu çalıştıran PHP'dir.
- Biten yeniden başlatılır: hemen, 5 saniyeden kısa sürdüyse 1, 2, 4 ... 30 saniye sonra.
- `every`: komutu çalıştırır, sonra her tam 60 saniyede (veya verilen sayıda) tekrarlar. Öncekisi sürerken sırası gelen çalıştırma atlanır.
- Yenileme `SIGTERM` ile bitmelerini ister, ne kadar sürerse sürsün bitince yeni kodla başlatır. Durdurma `stop-timeout` kadar bekler. Kuyruk işçisi `SIGTERM` gelince elindeki işi bitirmelidir; bunu ele almayan PHP hemen kapanır.
- Hiçbiri aynı anda iki kez çalışmaz: ne yenilemede ne de sunucu çöktükten sonra.
- Tırnak, `&&` veya `>` içeren komut shell ile çalışır; başına `exec` yazın, yoksa `SIGTERM` yalnız shell'e ulaşır.

**Ne oluyor:** `php server.php --status` bu makinedeki sunucuları ve her worker'ı listeler: bellek, o ana kadarki istek sayısı, üzerinde çalıştığı istek ve süresi, en uzunu üstte. Sunucunun kullanıcısıyla veya root olarak çalıştırın; istekler `request-timeout` verildiyse bilinir.

**Kaç worker:** 4 çekirdekte, 64 bağlantıyla ölçüldü. Yalnız hesap yapan bir sayfa çekirdek başına 1-2 worker'dan sonra az kazanır (4 worker ile saniyede 72.000 istek, 6 ile 79.600, sonrasında artış yok). MySQL sorgusu yapan bir sayfa, veritabanı başka çekirdeklerdeyken, 4 worker ile 16.300'den 16 worker ile 35.000'e çıktı, 32 ile artmadı. Başka servisleri bekleyen sayfalar daha fazlasını ister: aynı anda bekleyen istek sayısı kadar. Her worker uygulamanın kendi kopyasını ve kendi veritabanı bağlantısını tutar.

**Yavaş sayfalar, `max-workers`:** worker'ların çoğu yalnız beklediği halde bağlantılar kuyrukta kalıyorsa, saniyenin onda biri kadar sürede mevcut sayının yarısı kadar yeni worker açılır; bu, `max-workers`'a kadar sürer. Worker'lar hesap yapıyorsa sınır CPU'dur, yenisi açılmaz. 10 saniye boyunca bekleyen bağlantı olmazsa saniyede birkaç tanesi kapanır. 100 ms bekleyen bir sayfa ve 1.000 istemciyle ölçüldü: 64 worker ile saniyede 624 istek, `max-workers` 512 ile 4.990; bellek 108 MB yerine 680 MB. Tek çekirdekte MySQL'e yazma, 4 worker ve `max-workers` 32 ile 1.435'ten 2.500'e çıktı.

Yer kalmayınca kendiliğinden durur:
- **Bellek:** makinenin veya systemd/Docker sınırının (hangisi darsa) %15'inden azı boş kalacaksa yeni worker açılmaz. %5'in altında eklenenler kapanır. Boşa çıkan worker, isteklerin belleğini sisteme geri verir.
- **Veritabanı:** her worker bir bağlantı tutar, MySQL varsayılan olarak 151 tanesine izin verir. `App` sınıfınıza kaç worker sığdığını söyleyen `maxWorkers(): ?int` metodunu ekleyin (örnek İngilizce bölümde); `null` dışında bir şey dönene kadar her istekten sonra sorulur. Metot yoksa `max-workers`'ı `max_connections`'ın altında tutun.

**Aynı anda binlerce bağlantı:** çekirdeğin kuyruğunda beklerler, çoğu sistemde sınır 4096'dır. Üstünde nginx `502` döner. systemd birimindeki `ExecStartPre` satırı her açılışta yükseltir. nginx'te de yer gerekir: `events` içinde `worker_connections 32768;` ve `worker_rlimit_nofile 65536;`. İkisini de `install.sh` yapar; çekirdek sınırı düşükse sunucu açılışta söyler. MySQL sorgusu yapan bir sayfada 10.000 istemciyle 5 saniyede 211.000 hatalı cevap sıfıra indi.

### Sinyaller ve log
| İlk sürece sinyal | Etkisi |
|--------|--------|
| `SIGTERM`, `SIGINT` | Durma: çalışan istekler biter, sonra sunucu kapanır |
| `SIGHUP`, `SIGUSR2` | Yenileme: yeni worker'lar başlar, hepsi hazır olunca eskiler işini bitirip kapanır |

- Yenileme ilk süreç dahil hepsini değiştirir (ilk sürecin numarası aynı kalır); `opcache.validate_timestamps=0` ile de yeni kod kullanılır. Geçiş anında iki worker takımı birden bellektedir.
- Yeni worker'lar başlamazsa (sözdizimi hatası, constructor'da exception) eskiler çalışmaya devam eder. Nedeni log'dadır.
- Başlayamayan worker 1, 2, 4 ... 30 saniye arayla yeniden denenir.
- Yenileme `server.json`'ın tamamını yeniden okur, güncellenen sunucuyu da devreye alır. Yalnız komut satırı (örneğin systemd birimi) değiştiyse yeniden başlatın. 1.1 ve öncesinden geçerken bir kez yeniden başlatın. Dosyadaki hata log'a yazılır, eski worker'lar çalışmaya devam eder.
- Log STDERR'e yazılır, systemd ile journal'a gider.

### Üretim ortamı kurulumu
```bash
bash install.sh
```

Uygulama adı, worker sayısı, max istek, domain ve e-posta adresi sorar, sonra:
1. eksikse PHP, nginx ve Certbot kurar
2. dizini `.git` ve `*.pem` hariç `/var/www/<app>` altına kopyalar
3. systemd servisini oluşturur ve başlatır
4. nginx'i 80 portunda kurar, sertifikayı alır, TLS bölümünü ekler

Tekrar çalıştırılabilir; var olan sertifika korunur.

**Yeni sürüm yükleme:** yeni kodu `/var/www/<app>` altına kopyalayın, sonra
```bash
sudo systemctl reload myapp
```
Symlink değiştirerek yüklüyorsanız yolu symlink üzerinden verin: `--app=/var/www/myapp/current/App.php`.

### Elle kurulum
systemd birimi ve nginx ayarı İngilizce bölümdeki **Manual production setup** başlığındadır. Önemli noktalar:

- nginx upstream'ine `keepalive` yazmayın, `proxy_set_header Connection close;` kullanın: bir worker aynı anda tek bağlantıya bakar, yeni bağlantı her zaman boş worker'a gider.
- `proxy_buffering` ve `proxy_request_buffering` açık kalsın (varsayılan): yavaş istemciyi worker değil nginx bekler.
- `X-Real-IP`, `X-Forwarded-For` ve `X-Forwarded-Proto` header'larını gönderin.
- `client_max_body_size`, `--max-upload` ile aynı olsun.
- Her istek yeni bağlantı açtığı için unix soketi TCP'den hızlıdır.
- Bir sayfa PHP-FPM'dekinden farklı davranırsa önce iki `jit` ayarını kaldırıp deneyin.

### Desteklenmeyenler
- TLS, HTTP/2, WebSocket, statik dosya: bunlar nginx'in işi
- `move_uploaded_file()` ve `is_uploaded_file()`: PHP bu yüklemeleri tanımaz. `tmp_name` ile `rename()` veya `copy()` kullanın
- `exec()` ile başlatılan arka plan programları dinleme soketini devralır. TCP'de onlar bitene kadar port dolu kalır

### İlk sürümden geçiş
- `0.0.0.0` yerine `127.0.0.1` dinlenir. Eski davranış için: `--listen=0.0.0.0:8080`.
- `HTTPS` hep `on` idi. Artık nginx'in `X-Forwarded-Proto` göndermesi gerekir.
- nginx upstream'inden `keepalive`'ı kaldırın, `Connection close` yazın.
- Uygulama, hepsinden önce bir kez değil, her worker'ın içinde kurulur.

### Test ve hata ayıklama
```bash
php tests/run.php                   # bütün testler, yaklaşık iki dakika, yalnız Linux
php tests/run.php --filter=reload

curl -i http://127.0.0.1:8080/
curl -i --unix-socket /run/myapp/app.sock http://localhost/
sudo journalctl -u myapp -f
```
