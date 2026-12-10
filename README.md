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

Requires MediaWiki 1.47+ and Chromium's headless shell on the web server.

## How it renders

1. Parses the page as an anonymous reader would see it (parser cache shared with readers).
2. Builds one HTML document: the content, the CSS from ResourceLoader, a `<base>` of
   `$wgCanonicalServer` for CSS images and links, and images rewritten to `file://` paths
   in `$wgUploadDirectory` (lazy loading removed; paths resolving outside it are not read).
   Nothing is fetched from the public site except images referenced by CSS and files missing
   on disk.
3. Runs `$wgPrintPdfChromePath --headless --print-to-pdf` on it in a private temp directory,
   without MediaWiki's shell memory and CPU limits (Chromium reserves far more virtual memory
   than it uses), with a 120 s wall-clock limit, and streams the PDF inline
   (`Cache-Control: private, no-store`). Chromium may only reach the wiki's own host
   (`$wgCanonicalServer`): every other host, loopback included, goes to a proxy that doesn't
   exist. Chromium runs without its own sandbox (Ubuntu's AppArmor and systemd's
   `RestrictNamespaces` block it), as the PHP user.

## Server setup (Ubuntu 24.04)

As root. Chrome for Testing pinned in a versioned directory; `current` links to the one in use.

```bash
apt-get update
apt-get install -y --no-install-recommends \
  unzip ca-certificates fontconfig fonts-noto-core fonts-liberation \
  libglib2.0-0t64 libnss3 libnspr4 libatk1.0-0t64 libatk-bridge2.0-0t64 libatspi2.0-0t64 \
  libdbus-1-3 libdrm2 libexpat1 libgbm1 libudev1 libxkbcommon0 libasound2t64 \
  libx11-6 libxcb1 libxcomposite1 libxdamage1 libxext6 libxfixes3 libxi6 \
  libxrandr2 libxrender1 libxres1
fc-cache -f

V=159.0.8154.59
D=/opt/chrome-headless-shell/$V
mkdir -p "$D" && curl -fsSLo "$D/chs.zip" "https://storage.googleapis.com/chrome-for-testing-public/$V/linux64/chrome-headless-shell-linux64.zip" && echo "175781202ddace36fc99c5f7ea3d610bb43a6e0bebe318ac61fd4480b0d3f693  $D/chs.zip" | sha256sum -c - && unzip -q "$D/chs.zip" -d "$D" && rm "$D/chs.zip" && ln -sfn "$D/chrome-headless-shell-linux64/chrome-headless-shell" /opt/chrome-headless-shell/current && echo "OK: Chromium $V installed and active"
/opt/chrome-headless-shell/current --version
ldd /opt/chrome-headless-shell/current | grep 'not found' || echo "all libraries found"
```

Upgrading Chromium: unpack the new version next to the old one, move the `current` link.

## Installing the extension

1. Copy this directory to `$IP/extensions/PrintPdf`.
2. In LocalSettings.php:

   ```php
   wfLoadExtension( 'PrintPdf' );
   // Optional, if Chromium lives elsewhere:
   // $wgPrintPdfChromePath = '/opt/chrome-headless-shell/current';
   ```

3. Who may print: the right `printpdf`, granted to sysops by default. Every request starts
   Chromium (no render cache or concurrency limit yet), so grant it to readers
   (`$wgGroupPermissions['*']['printpdf'] = true;`) only for a test, behind a CDN challenge.

Users with the right see a **PDF** item among the page actions (not on old revisions: the
action prints the current revision); the URL is `<page URL>?action=printpdf`.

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
cd $IP && echo 'var_export( [ "ShellRestrictionMethod" => $wgShellRestrictionMethod, "ShellboxUrls" => $wgShellboxUrls, "UploadDirectory" => $wgUploadDirectory, "TmpDirectory" => $wgTmpDirectory ] ); echo "\n";' | sudo -u www-data php maintenance/run.php eval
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
