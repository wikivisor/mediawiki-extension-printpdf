# PrintPdf

MediaWiki extension: `?action=printpdf` prints a page to PDF with Chromium (headless shell).
The PDF is styled by the wiki's own print styles: the default skin's style modules, the
page's content style modules and `site.styles` (MediaWiki:Common.css, MediaWiki:Print.css),
printed with print media. Page size, margins, page numbers and what is hidden are set in
MediaWiki:Print.css (`@page`, `display: none`); the extension has no layout options.

For identifying the source, the extension adds a header with the site's logo
(`.printpdf-header`, `img.printpdf-logo`) and sets three CSS strings on the root element, for
Print.css to place, e.g. in `@page` margin boxes with `content: var(--printpdf-permalink)`:

| Custom property | Value |
|---|---|
| `--printpdf-sitename` | `$wgSitename` |
| `--printpdf-permalink` | canonical URL of the printed revision (`?oldid=`) |
| `--printpdf-revision-date` | date of that revision, in the content language |

Requires MediaWiki 1.47+ and Chromium's headless shell on the web server. The server setup
below is for Ubuntu 24.04 on x86-64.

## How it renders

1. Parses the page as an anonymous reader would see it (parser cache shared with readers).
2. Builds one HTML document: the content, the CSS from ResourceLoader, a `<base>` of
   `$wgCanonicalServer` for CSS images and links, and images rewritten to `file://` paths
   in `$wgUploadDirectory` (lazy loading removed; paths resolving outside it are not read).
   Chromium can also request resources referenced by the document, including CSS images,
   fonts and images without a matching local file.
3. Pipes it through `bin/render`, which runs `$wgPrintPdfChromePath --headless --print-to-pdf`
   in a private temporary directory and returns the PDF, without MediaWiki's shell memory and
   CPU limits (Chromium reserves far more virtual memory than it uses), with a 120 s
   wall-clock limit. Both cached and freshly rendered PDFs stream inline with
   `Cache-Control: private, no-store`.
   Chromium may only reach the wiki's own host (`$wgCanonicalServer`): every other host,
   loopback included, goes to a proxy at `127.0.0.1:9`, so nothing may listen on that port.
   Chromium runs without its own sandbox (Ubuntu's AppArmor and systemd's
   `RestrictNamespaces` block it); with `$wgPrintPdfRunAs` it runs as that system user
   through sudo instead of the PHP user, so its file permissions, not the PHP user's, decide
   what it can read and write (see "Chromium as its own user").

Step 3 runs only when the PDF isn't cached. The cache key is a hash of the document (content,
CSS, source), the paths, sizes and modification times of the local files it shows, the
renderer command (including the resolved Chromium path and any sudo user), and Chromium's
flags. Changes to these inputs produce a cache miss. An image replacement that preserves
both size and modification time can stay cached until expiry. Images and fonts
that CSS references aren't in the key: they catch up when the PDF expires
(`$wgPrintPdfCacheExpiryDays` after its render). A cached PDF is
`<page id>-<revision id>-<key>.pdf` in `$wgPrintPdfCacheDirectory`; storing one removes the
page's other cached PDFs. The render path admits at most `$wgPrintPdfMaxRenders` + 4 requests
at a time, with at most `$wgPrintPdfMaxRenders` active renders. An admitted request waits up
to 150 seconds for its page lock and, if it still needs to render, up to 30 seconds for a
render slot. Ticket exhaustion or either lock timeout returns `503` with `Retry-After: 30`.
Requests build the document and check the cache before acquiring a ticket. The response
header `X-PrintPdf-Cache` says `hit` or `miss`.

| Setting | Default | Purpose |
|---|---|---|
| `$wgPrintPdfChromePath` | `/opt/chrome-headless-shell/current` | Chromium headless shell |
| `$wgPrintPdfRunAs` | `null` (the PHP user) | system user running Chromium through sudo |
| `$wgPrintPdfCacheDirectory` | `$wgCacheDirectory/printpdf`, else `printpdf-cache` in the temporary directory | dedicated to PrintPdf, outside the web root, owned by the PHP user and writable only by it (else PDFs fail with a logged error); not a symlink |
| `$wgPrintPdfMaxRenders` | `2` | renders at once |
| `$wgPrintPdfCacheExpiryDays` | `30` | maximum age for a cache hit, in days. Occasional sweeps remove expired files |

A shared temporary directory works, but a dedicated one is safer, for example
`install -d -m 700 -o www-data -g www-data /var/cache/printpdf` with
`$wgPrintPdfCacheDirectory = '/var/cache/printpdf';`.

## Server setup (Ubuntu 24.04)

Run the Bash commands as root. Chrome for Testing is pinned in a versioned directory, and
`current` links to the executable in use.

```bash
apt-get update
apt-get install -y --no-install-recommends \
  curl unzip ca-certificates fontconfig fonts-noto-core fonts-liberation \
  libglib2.0-0t64 libnss3 libnspr4 libatk1.0-0t64 libatk-bridge2.0-0t64 libatspi2.0-0t64 \
  libdbus-1-3 libdrm2 libexpat1 libgbm1 libudev1 libxkbcommon0 libasound2t64 \
  libx11-6 libxcb1 libxcomposite1 libxdamage1 libxext6 libxfixes3 libxi6 \
  libxrandr2 libxrender1 libxres1
fc-cache -f

V=159.0.8154.59
D=/opt/chrome-headless-shell/$V
mkdir -p "$D" && curl -fsSLo "$D/chs.zip" "https://storage.googleapis.com/chrome-for-testing-public/$V/linux64/chrome-headless-shell-linux64.zip" && echo "175781202ddace36fc99c5f7ea3d610bb43a6e0bebe318ac61fd4480b0d3f693  $D/chs.zip" | sha256sum -c - && unzip -q "$D/chs.zip" -d "$D" && rm "$D/chs.zip" && ln -sfn "$D/chrome-headless-shell-linux64/chrome-headless-shell" /opt/chrome-headless-shell/current && echo "OK: Chromium $V installed and active"
/opt/chrome-headless-shell/current --version
L=$(ldd /opt/chrome-headless-shell/current) && { grep 'not found' <<< "$L" && echo "STOP: Chromium libraries missing" || echo "all libraries found"; } || echo "STOP: ldd failed"
```

Upgrading Chromium: unpack the new version next to the old one, move the `current` link.

### Chromium as its own user (recommended)

A system user `printpdf` runs Chromium; PHP (`www-data`) may start only `bin/render` as that
user. The rule allows any arguments, and `render` runs its first argument as Chromium, so
`www-data` can run any program as `printpdf`: give that user nothing `www-data` doesn't have.
The isolation holds only through file permissions: `printpdf` must not be able to read the
wiki's secrets (LocalSettings.php and any file it includes) or write the wiki's code and
uploads. It also needs PHP-FPM to be allowed to change users (systemd `NoNewPrivileges=no`,
the Ubuntu default).

Install the extension files first and make sure `sudo` and `visudo` are available. Run these
commands in one root shell, with `IP` set to the wiki directory containing LocalSettings.php.
The sudoers line names the script's real path (symlinks resolved), the path PHP calls:

```bash
IP=/path/to/the/wiki
R=$(readlink -e "$IP/extensions/PrintPdf/bin/render")
if [ ! -x "$R" ]; then echo "STOP: $IP/extensions/PrintPdf/bin/render missing or not executable"
elif [ -n "${R//[A-Za-z0-9\/._-]/}" ]; then echo "STOP: $R needs escaping in sudoers; use a path without spaces or special characters"
else
  echo "render: $R"
  useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin printpdf
  chmod 640 "$IP/LocalSettings.php"
  F=$(mktemp) && printf '%s\n' "www-data ALL=(printpdf) NOPASSWD: $R" > "$F" && visudo -cf "$F" && install -m 440 -o root -g root "$F" /etc/sudoers.d/printpdf; rm -f "$F"
fi
```

LocalSettings.php must stay readable by `www-data` (its group or owner), and `bin/render`
must not be writable by `www-data`. Verify, in the same shell:

```bash
sudo -u printpdf cat "$IP/LocalSettings.php" > /dev/null; echo "read LocalSettings.php: exit=$? (want 1: Permission denied)"
sudo -u printpdf test -w "$IP/images"; echo "write images/: exit=$? (want 1: not writable)"
printf '<h1>x</h1>' | sudo -u www-data /usr/bin/sudo -n -u printpdf -- "$R" /opt/chrome-headless-shell/current --headless --no-sandbox --disable-gpu 2>/dev/null | head -c 5; echo " (want %PDF-)"
sudo -u www-data /usr/bin/sudo -n -u printpdf -- /usr/bin/id; echo "other commands: exit=$? (want 1: a password is required)"
```

Repeat the first line for every file with secrets that LocalSettings.php includes. `printpdf`
needs to read (not write) the uploads and `$IP/resources` (images are read from disk); with
uploads it can't read, PDFs come out without their images. Then set
`$wgPrintPdfRunAs = 'printpdf';` and check `?action=printpdf` on a page with an uploaded image.

## Installing the extension

1. Copy this directory to `$IP/extensions/PrintPdf` before configuring the optional sudo rule.
   Keep `bin/render` executable.
2. In LocalSettings.php:

   ```php
   wfLoadExtension( 'PrintPdf' );
   // Optional, if Chromium lives elsewhere:
   // $wgPrintPdfChromePath = '/opt/chrome-headless-shell/current';
   // Recommended, after "Chromium as its own user":
   // $wgPrintPdfRunAs = 'printpdf';
   ```

3. Who may print: the right `printpdf`, granted to sysops by default. With the cache and the
   render limit, readers can have it too: `$wgGroupPermissions['*']['printpdf'] = true;`.

Users with the right see a **PDF** item among the page actions (not on old revisions: the
action prints the current revision). Follow the menu link or add the `action=printpdf`
query parameter to the page URL.

## Checking the server

Chromium and font check as the PHP user: the binary, its libraries and the Gujarati font, on
a local test page (the end-to-end check is `?action=printpdf` on a wiki page). As root; each
block stands alone. Expect `exit=0`, then `%PDF-1.4` and a `NotoSansGujarati` font.

```bash
rm -rf /tmp/printpdf-test && mkdir /tmp/printpdf-test
printf '%s\n' '<!doctype html><meta charset="utf-8"><style>@page{size:A4;margin:15mm}</style>' '<h1>PrintPdf check</h1><p>Latin text. Gujarati: ગુજરાતી</p>' > /tmp/printpdf-test/t.html
chown -R www-data:www-data /tmp/printpdf-test
```

```bash
sudo -u www-data env -i PATH=/usr/bin:/bin HOME=/tmp/printpdf-test XDG_CACHE_HOME=/tmp/printpdf-test/cache timeout 60 /opt/chrome-headless-shell/current --headless --no-sandbox --disable-gpu --no-pdf-header-footer --virtual-time-budget=10000 --user-data-dir=/tmp/printpdf-test/profile --print-to-pdf=/tmp/printpdf-test/t.pdf file:///tmp/printpdf-test/t.html > /tmp/printpdf-test/chrome.log 2>&1; echo "exit=$?"
```

```bash
head -c 8 /tmp/printpdf-test/t.pdf; echo
grep -aoE '/BaseFont */[A-Za-z0-9+_-]+' /tmp/printpdf-test/t.pdf | sort -u
grep -v -e dbus -e Fontconfig -e '^\s' -e '^$' /tmp/printpdf-test/chrome.log | tail -5
```

```bash
rm -rf /tmp/printpdf-test
```

Settings that can stop Chromium (adjust the PHP version and `$IP`):

```bash
grep -rnE '^\s*(disable_functions|open_basedir)' /etc/php/8.3/fpm/ || echo "no disable_functions/open_basedir set"
systemctl show php8.3-fpm -p PrivateTmp -p ProtectSystem -p ProtectHome -p NoNewPrivileges -p MemoryDenyWriteExecute -p RestrictNamespaces
aa-status 2>/dev/null | grep -iE 'php|fpm' || echo "php-fpm not confined"
cd "$IP" && echo 'var_export( [ "ShellRestrictionMethod" => $wgShellRestrictionMethod, "ShellboxUrls" => $wgShellboxUrls, "UploadDirectory" => $wgUploadDirectory, "TmpDirectory" => $wgTmpDirectory ] ); echo "\n";' | sudo -u www-data php maintenance/run.php eval
```

`proc_open` must not be disabled; `MemoryDenyWriteExecute=yes` stops Chromium's JavaScript
engine; `open_basedir` must allow the Chromium path and the temp directory.

## Troubleshooting

- "The PDF renderer is not installed": `$wgPrintPdfChromePath` is not an executable file.
- "The PDF renderer failed (exit code N)": Chromium's output is logged to the `PrintPdf` log
  channel (`$wgDebugLogGroups['PrintPdf'] = '/var/log/mediawiki/printpdf.log';`); with
  `$wgShowExceptionDetails = true;` it is also shown on the error page.
- Chromium always runs on the web server itself (`$wgShellboxUrls` doesn't apply: the
  extension's command is not boxed), so Chromium and the upload directory must be there.
