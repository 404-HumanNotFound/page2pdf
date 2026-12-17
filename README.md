# page2pdf

A small, stateless HTTPS API: POST HTML (or a URL the API key may reach) with an API key, get a PDF streamed back. CodeIgniter 4 on the host under nginx + PHP-FPM; Gotenberg 9 (headless Chromium) in Docker, bound to `127.0.0.1` only.

Spec: [page2pdf — Service Specification](https://claude.ai/artifact/TN5hZTLqmfUkUaLJrE8jK3).

## Layout

| Path | What |
| --- | --- |
| `app/` | The API: `Controllers/V1/{Render,Health}.php`, auth (`Libraries/Auth`), limits, problem+json, streaming response |
| `packages/renderer/` | `page2pdf/renderer`, the framework-independent Composer package that talks to Gotenberg (installed via a path repository) |
| `packages/client/` | `page2pdf/client`, the PHP client for this API, for the apps that call it. Mirrored read-only to [page2pdf-client](https://github.com/404-HumanNotFound/page2pdf-client) for Composer (see [Releasing page2pdf/client](#releasing-page2pdfclient)) |
| `docker/` | Compose project for Gotenberg (`compose.yaml`, `compose.basic-auth.yaml`, `.env.example`) |
| `bin/install-renderer.sh` | Installs/starts Gotenberg and waits until healthy |
| `deploy/nginx/page2pdf.conf`, `deploy/php/page2pdf-fpm.conf` | Host config: bodies in memory, unbuffered PDF streaming, tmpfs temp dirs |
| `config/auth.example.json` | API key file format |

## Install

```bash
composer install --no-dev
cp env .env                       # then set PAGE2PDF_PEPPER (php -r 'echo bin2hex(random_bytes(32)), "\n";')
bin/install-renderer.sh           # add --basic-auth if the host has other apps or untrusted users
```

`install-renderer.sh` checks Docker, creates `docker/.env` (mode 600), pulls the pinned `gotenberg/gotenberg:9.11.0-chromium` image, starts it on `127.0.0.1:3000`, waits for `/health`, and prints the matching `.env` lines. With `--basic-auth` it generates credentials into `docker/.env`; copy them into the API's `.env`. Re-running is safe. To update Gotenberg: `bin/install-renderer.sh --version 9.x.y`.

Then deploy nginx and PHP-FPM from `deploy/` (read the comments: tmpfs for `sys_temp_dir`/`upload_tmp_dir`, swap off or encrypted, `CI_ENVIRONMENT=production`).

### API keys

```bash
PAGE2PDF_PEPPER=... php spark page2pdf:create-key reporting-app \
    --target '^https://[a-z0-9-]+\.example\.com/.*$' --rate 60
```

It prints the key once (`p2p_<keyId>_<secret>`; send it to the caller out of band) and the entry to add to `auth.json`, which stores only `HMAC-SHA256(secret, PAGE2PDF_PEPPER)`. The file is read on every request: disabling or removing an entry revokes at once. Any unreadable file, bad JSON or bad pattern fails closed (500 for every call). Keep `auth.json` outside the web root.

To let a caller forward credentials in URL mode (see [Credentials](#credentials-url-mode)), name each header and cookie it may send:

```bash
PAGE2PDF_PEPPER=... php spark page2pdf:create-key wq-invoices \
    --target '^https://wq\.example\.com/.*$' \
    --credential-header Authorization --credential-cookie ci_session
```

That adds `"allow-credentials": true`, `"credential-headers": ["Authorization"]` and `"credential-cookies": ["ci_session"]` to the entry. Keys without them forward nothing. Header names match case-insensitively, cookie names exactly.

### Local development

To render sites served by a Docker-based development nginx (`https://<site>.localhost`) by URL, two dev-only settings work together:

1. **Gotenberg** (`docker/.env`) adds `compose.dev-lemp.yaml`. It joins the `lemp-development_lemp` network, maps each site to the `nginx` container, allow-lists those sites (they would otherwise be refused as private addresses) and ignores certificate errors, because the sites use the local development CA:
   ```
   COMPOSE_FILE=compose.yaml:compose.dev-lemp.yaml
   GOTENBERG_DEV_HOST_RULES='MAP site.localhost nginx'
   GOTENBERG_DEV_ALLOW_LIST='^https://.*\.localhost(:|/|$)'
   ```
   Then run `docker compose -p page2pdf-renderer up -d --wait` from `docker/`. Keep the single quotes: Compose would otherwise expand the `$`.
2. **The API** (`.env`): `PAGE2PDF_DEV_HOST_MAP=site.localhost=nginx`. Inside the PHP containers every `*.localhost` name is loopback, which the URL check always refuses. This resolves the listed hosts as the nginx container instead. Loopback, link-local and metadata addresses stay refused. It's honoured only when `CI_ENVIRONMENT=development`; set anywhere else, every render fails closed (500).

While the overlay is on:
- **Only listed sites load as pages.** Gotenberg's allow-list restricts which URLs may be rendered, so dev URL renders of any other site get 403. The E2E URL tests skip.
- **HTML renders' assets still load.** The allow-list also applies to Gotenberg's own working files, so the overlay adds `^file:///tmp/` to it itself; `GOTENBERG_DEV_ALLOW_LIST` lists only sites. Any other allow-list needs the same exemption.
- **Redirects to other hosts fail.** An app's login redirect (for example, to `auth-server.localhost`) fails the render with 422, after Gotenberg's timeout (see "Redirects" under URL renders). Apps that answer 401 instead fail at once.

Never use either setting in production.

## API

`POST /v1/render` — `Authorization: Bearer <key>`, `Content-Type: application/json`, optional `X-Request-Id`.

```json
{
  "source": { "type": "html", "html": "<!doctype html>…<img src=\"logo.png\">", "assets": { "logo.png": "<base64>" } },
  "options": { "paper": "A4", "orientation": "portrait",
               "margins": { "top": "50mm", "bottom": "20mm", "left": "10mm", "right": "10mm" },
               "footerHtml": "<div style=\"font-size:9pt\">Page <span class=\"pageNumber\"></span> of <span class=\"totalPages\"></span></div>",
               "printBackground": true, "waitFor": "load", "filename": "report.pdf" }
}
```

URL mode: `"source": { "type": "url", "url": "https://app.example.com/x" }`, optionally with `credentials` (below).

Success: `200 application/pdf`, streamed, with `Content-Length` (treat a short body as an error), `Content-Disposition: inline; filename=…`, `X-Request-Id`. Errors are `application/problem+json`: 400 invalid body/options (or a credential name the key may not forward), 401 key, 403 target not allowed, plain HTTP, or credentials from a key without `allow-credentials`, 404 unknown path, 413 too large, 422 page failed to render, 429 rate limit (`Retry-After`), 502 renderer unavailable, 503 all render slots busy (`Retry-After`), 504 render timeout.

`GET /v1/health` — `{"status":"ok","renderer":"up"}` (200) or `{"status":"degraded","renderer":"down"}` (503).

`GET /v1/capabilities` — `Authorization: Bearer <key>`. The rules a render request must meet, and the calling key's own policy, so a client can refuse a bad request before sending it and choose its timeout. `200 application/json`, `Cache-Control: private, max-age=300`; it has its own limit of 30 reads a minute per key, separate from renders. Errors as for `/v1/render` (401, 403 for plain HTTP, 429).

```json
{
  "version": 1,
  "requestId":   { "maxLength": 128, "charset": "alnum._:-" },
  "request":     { "maxBodyBytes": 10485760 },
  "options":     { "keys": ["paper", "…"], "paper": ["A4", "A3", "Letter", "Legal"], "orientation": ["portrait", "landscape"],
                   "marginSides": ["top", "bottom", "left", "right"], "marginUnits": ["mm", "cm", "in", "px", "pt", "pc"],
                   "waitFor": { "keywords": ["load", "networkidle"], "selectorMaxLength": 256 },
                   "templateMaxBytes": 1048576, "filename": { "minLength": 5, "maxLength": 200, "extension": ".pdf" },
                   "defaults": { "paper": "A4", "orientation": "portrait", "margins": { "top": "50mm", "…": "…" }, "…": "…" } },
  "assets":      { "max": 100, "nameMaxLength": 128, "nameCharset": "alnum._-", "nameFirst": "alnum",
                   "reservedNames": ["index.html", "header.html", "footer.html"] },
  "credentials": { "maxHeaders": 10, "maxCookies": 10, "maxNameLength": 64, "nameCharset": "rfc9110-token",
                   "maxHeaderValueBytes": 8192, "maxCookieValueBytes": 4096, "maxCookiePathLength": 256,
                   "refusedHeaders": ["host", "…"], "refusedHeaderPrefixes": ["proxy-", "sec-"],
                   "cookieValueCharset": "rfc6265-cookie-octet" },
  "timeouts":    { "renderSeconds": 30, "queueWaitSeconds": 10, "suggestedClientSeconds": 45 },
  "key":         { "id": "…", "name": "reporting-app", "rateLimitPerMinute": 60, "allowCredentials": true,
                   "credentialHeaders": ["Authorization"], "credentialCookies": ["ci_session"] }
}
```

Every value is read from the constant or setting that enforces it (`App\Libraries\CapabilitiesDocument`). Character rules are published as names, never patterns: a client maps the names it knows to its own checks, and skips a check it doesn't recognise. `suggestedClientSeconds` is queue wait + render timeout + 5. A client should treat the document as advisory, to refuse early, and still accept page2pdf's answer as final.

**Not published:** the key's `allowed-targets` (a leaked key would otherwise map internal hosts), any other key, secret hashes, the pepper, the key file path, the renderer's address and credentials, `PAGE2PDF_MAX_CONCURRENCY`, `PAGE2PDF_REQUIRE_HTTPS`, `PAGE2PDF_BLOCK_PRIVATE_NETWORKS` and the dev host map.

### Credentials (URL mode)

page2pdf doesn't know any app's login scheme. It forwards whatever headers and cookies the caller gives it, **only to the target URL's origin**, so Chromium sees the page as the signed-in user:

```json
{
  "source": {
    "type": "url",
    "url": "https://app.example.com/invoices/42/print",
    "credentials": {
      "headers": { "Authorization": "Bearer eyJ…" },
      "cookies": [ { "name": "ci_session", "value": "abc…", "path": "/" } ]
    }
  }
}
```

- **Where they go:** headers carry a Gotenberg scope that page2pdf builds from the normalised target (`^https://app\.example\.com(?::443)?(?:[/?#]|$)`). Cookies are host-only, `Secure`, `HttpOnly` and `SameSite=Lax` on the target host. Images, scripts and other remote URLs the page references still load, subject to Gotenberg's deny lists, but get no credentials. Neither do redirect targets on other hosts. Like any browser cookie, a cookie also goes to the same host on another port.
- **What's refused (400):**
  - credentials in HTML mode;
  - more than 10 headers or 10 cookies;
  - control characters, including CR/LF;
  - a header value containing `;scope=`;
  - the headers `Host`, `Cookie`, `Content-Length`, `Content-Type`, `Transfer-Encoding`, `Connection`, `Keep-Alive`, `Upgrade`, `TE`, `Trailer`, `Expect`, `Origin`, `Referer`, `Proxy-*` and `Sec-*`;
  - cookie values outside RFC 6265 cookie-octets.
- **Isolation:** each conversion has its own browser context (`--chromium-shared-browser-context=false`, pinned in `docker/compose.yaml`), so nothing carries over to the next render.
- **No traces:** errors name the field, never the value. With credentials, Gotenberg's error body (which can quote form fields) is never reported, and any credential value is scrubbed from messages. Logs show only counts (`mode=url+cred:h1c1`).

**Send the narrowest credential you have.** Forwarding a credential lends page2pdf the user's access for as long as that credential lives:

| Credential | Exposure while in flight |
| --- | --- |
| One-time print token (header or cookie, never in the URL): single use, about 60 s, bound to one path and user | one page, once |
| OAuth access token (leave enough life for the render; some clients reject near-expiry tokens without a session) | the token's TTL |
| Session cookie | the whole session; the render may also rotate the session ID or touch "last active" |
| `Authorization: Basic …` | the password, indefinitely: last resort |

**Answer 401 or 403, not a redirect to a login page**, when a print request isn't authenticated. A 4xx/5xx main page fails the render at once (422). A redirect to another host also fails (see below), but only after Gotenberg's timeout.

### Redirects (URL mode)

A URL render must finish on the origin it asked for. Redirects within the origin are fine. A redirect to another host fails the render, and no PDF is returned. Gotenberg does block a redirect to a host off its allow-list, but it then prints Chromium's error page as a normal PDF. So page2pdf sends every URL render with a `waitForExpression` that is true only once `window.location.origin` is the target's origin.

The cost: the failure waits out Gotenberg's `--api-timeout` (30 s by default), and Gotenberg doesn't always say which wait gave up. It comes back either as 422 ("did not stay on the requested origin") or as 504, a timeout whose message names both causes. It's tested against a real Gotenberg in `tests/e2e/CredentialScopeTest.php`.


## Settings (`.env`)

| Variable | Default | Purpose |
| --- | --- | --- |
| `PAGE2PDF_RENDERER_URL` | `http://127.0.0.1:3000` | Gotenberg address |
| `PAGE2PDF_AUTH_CONFIG` | `/config/auth.json` | API keys and policies |
| `PAGE2PDF_PEPPER` | required | HMAC secret for key hashes |
| `PAGE2PDF_MAX_BODY_MB` | `10` | Request limit (match nginx) |
| `PAGE2PDF_RENDER_TIMEOUT` | `30` | Seconds per render (match `GOTENBERG_API_TIMEOUT`) |
| `PAGE2PDF_MAX_CONCURRENCY` | `4` | Renders in flight on the host |
| `PAGE2PDF_RENDERER_USER` / `_PASSWORD` | none | Gotenberg basic auth |
| `PAGE2PDF_TRANSFER_TIMEOUT` | `120` | Extra seconds to relay a PDF to a slow caller |
| `PAGE2PDF_QUEUE_WAIT` | `10` | Seconds to wait for a render slot before 503 |
| `PAGE2PDF_REQUIRE_HTTPS` | `true` | Refuse plain HTTP (set `false` only locally) |
| `PAGE2PDF_BLOCK_PRIVATE_NETWORKS` | `false` | API-side refusal of RFC 1918/ULA targets too (Gotenberg already refuses them by default) |
| `PAGE2PDF_LOCK_DIR` | `writable/locks` | Render-slot lock files (empty; no document data) |
| `PAGE2PDF_DEV_HOST_MAP` | none | Development only, see [Local development](#local-development) |

## Security notes

- **Forwarded credentials**: see [Credentials](#credentials-url-mode). The Docker test `tests/e2e/CredentialScopeTest.php` checks, against a real Gotenberg, that they reach the target origin only and never a subdomain, another host, a redirect target or a `fetch()`, and that the next render starts clean. Keep `--chromium-debug-protocol` off: it logs cookie and header values in full. `deploy/php/page2pdf-fpm.conf` sets `zend.exception_ignore_args` so stack traces carry no arguments.
- **URL mode**: the API normalises the URL (https, lowercase host, no userinfo, port 443), matches it against the key's `allowed-targets` (PCRE, `D` modifier), and refuses hosts resolving to loopback, link-local or metadata addresses. Gotenberg runs with `--chromium-deny-private-ips`, which applies to every page, redirect and subresource, with DNS-rebinding pinning. The final page must also stay on the requested origin, so a redirect to any other host, public or private, fails the render (see [Redirects](#redirects-url-mode)). A same-origin redirect to a path outside `allowed-targets` is not caught.
- **File reads**: Gotenberg's `--chromium-deny-list` refuses every scheme except http(s), ws(s), data, blob and its own `file:///tmp/`. Keep ws(s): Gotenberg's pinning proxy checks each HTTPS CONNECT as `wss://host/`.
- The `url` header/footer placeholder is refused for URL renders. Query strings are redacted from error messages. Logs hold only request ID, key ID, sizes, duration, status and outcome.
- Unused Gotenberg features (downloadFrom, webhooks, PDF routes and stages) are disabled. The container is read-only with tmpfs `/tmp`, `cap_drop: ALL` and `no-new-privileges`.
- Rate limits use CodeIgniter's throttler on the configured cache (file by default). Use Redis or Memcached if several hosts share keys.

## Tests

```bash
vendor/bin/phpunit                    # all suites
vendor/bin/phpunit --testsuite E2E    # needs Gotenberg on 127.0.0.1:3000 (skipped otherwise)
```

The renderer suite runs against a fake Gotenberg (`php -S`). The E2E suite runs the real API under PHP's built-in server against the real Gotenberg. `CredentialScopeTest` starts its own Docker stack (Gotenberg plus an HTTPS nginx target, `tests/e2e/credential-scope/`) and removes it afterwards. It's skipped without Docker, or with `P2P_E2E_SKIP_DOCKER=1`.

## Releasing page2pdf/client

`packages/client` is developed here and published to the read-only mirror [404-HumanNotFound/page2pdf-client](https://github.com/404-HumanNotFound/page2pdf-client) by `.github/workflows/client-mirror.yml`, so other projects can `composer require page2pdf/client` without cloning page2pdf:

- Every push to `main` that touches `packages/client` updates the mirror's `main` (`dev-main` in Composer). The mirror holds only that folder's history and is never force-pushed. Don't commit to it.
- To release, set `Page2PdfClient::VERSION` and add a `## X.Y.Z — date` entry to `packages/client/CHANGELOG.md`, push to `main`, then tag and push the tag:
  ```bash
  git tag client-v3.0.1 && git push origin client-v3.0.1
  ```
  The workflow checks that the version and changelog match, then tags the mirror `v3.0.1`. Composer picks it up from the tag.

Set up once: create the empty mirror repository, add a deploy key **with write access** to it, and store that key's private half in this repository as the Actions secret `CLIENT_MIRROR_DEPLOY_KEY`.
