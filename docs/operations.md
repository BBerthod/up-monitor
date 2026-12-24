# Operations

Settings that only matter once Up runs in production: the reverse proxy in front of it and the
board that receives its work. Every variable named here is described in
[`.env.example`](../.env.example).

## Behind a reverse proxy

TLS ends at the reverse proxy, so Up learns the scheme and the client address from
`X-Forwarded-Proto` and `X-Forwarded-For`. It only believes them from a trusted peer.

| Variable | Role | Default |
|----------|------|---------|
| `TRUSTED_PROXIES` | Peers allowed to set the forwarded headers (comma-separated, CIDR accepted) | private ranges and loopback |
| `TRUST_CLOUDFLARE` | Use `CF-Connecting-IP` as the client address when the forwarded address is a Cloudflare edge | `true` |
| `TRUSTED_PROXY_SECRET` | Shared secret the proxy must send as `X-Proxy-Secret` | empty (off) |

Without a trusted proxy, generated URLs use `http`, the redirect after login is blocked as mixed
content, and rate limiters and logs see the proxy instead of the visitor.

### Why a shared secret

The default trusts every private peer. Any other container on the proxy's network is one: it can
call the application directly and forge `X-Forwarded-For` and `CF-Connecting-IP`, choosing the
address that rate limiters and logs record. Narrowing `TRUSTED_PROXIES` does not help, since that
container sits in the same subnet as the proxy.

With `TRUSTED_PROXY_SECRET` set, the forwarded headers are honoured only from a listed peer that
also sends `X-Proxy-Secret` with the same value. Any other request still goes through, with the
peer's own address and the real scheme, so internal calls and the health probe keep working. The
header is removed from the request as soon as it has been checked.

### Enabling it

The order matters. Proxy first, application second: the other way round, the `https` scheme is no
longer trusted, generated URLs fall back to `http` and login breaks.

1. Generate a random value, for example `openssl rand -hex 32`. Avoid `null`, `(empty)`, `true`
   and `false`: `env()` converts them.
2. Make the proxy add the header on the router that serves Up. With Traefik, a headers middleware:

   ```yaml
   http:
     middlewares:
       proxy-secret:
         headers:
           customRequestHeaders:
             X-Proxy-Secret: "<your-secret>"
   ```

   Attach `proxy-secret` to the HTTPS router. A header sent by the visitor is overwritten.
3. Check that the site still answers.
4. Set `TRUSTED_PROXY_SECRET=<your-secret>` in the application environment and redeploy.

To verify, submit the login form with wrong credentials: the `Location` header of the redirect
must start with `https://`.

To roll back, empty `TRUSTED_PROXY_SECRET` and redeploy. If the proxy configuration is ever
regenerated without the middleware, login breaks the same way: restore the middleware or empty
the variable.

### Cloudflare ranges

The Cloudflare ranges live in `config/trustedproxy.php`. `php artisan
proxies:check-cloudflare-ranges` runs weekly, compares them with the published lists and reports
a difference. It never rewrites the file.

## Content security policy

Every HTML page carries a content security policy: scripts only run from the application itself or
with the nonce of the page. It is built in `app/Http/Middleware/ContentSecurityPolicy.php`.

| Variable | Role | Default |
|----------|------|---------|
| `CSP_ENFORCE` | `false`: browsers report what the policy would block and block nothing. `true`: they block it. | `false` |
| `VITE_REVERB_HOST`, `_PORT`, `_SCHEME` | Websocket address allowed by the policy, the one built in the JavaScript bundle. Falls back to `REVERB_*`. | - |

A websocket on the host and port of the application is always allowed.

### Reading the reports

Browsers post each gap to `/api/csp-report`: no session, 16 KB at most, 60 a minute per address and
600 in total. To read them:

```bash
php artisan csp:summary               # one line per directive and blocked origin
php artisan csp:summary --extensions  # also what browser extensions injected
php artisan csp:summary --clear       # show, then start a new observation
```

The totals live in the cache (Redis), so they survive a deploy but not a `cache:clear`.
`storage/logs/csp-*.log` gets one line per group and per day; those files go away with the container
unless `storage/logs` is a volume. Neither keeps a URL: a blocked address is cut to its origin and a
page is named by its route (`/reset-password/{token}`).

Anyone can post a report, so a line proves nothing by itself: look for the ones that come back on
several days. The journal holds 200 groups; past that, the command says how many it left out.

### What Cloudflare adds

Cloudflare can inject scripts the application knows nothing about:

| In the summary | Feature |
|----------------|---------|
| `script-src-elem` `https://static.cloudflareinsights.com`, `connect-src` `https://cloudflareinsights.com` | Web Analytics |
| `script-src-elem` `https://ajax.cloudflare.com` | Rocket Loader |
| `script-src-elem` `inline`, on every page | JavaScript Detections (bot protection). Cloudflare documents that it copies the nonce of the policy, without saying whether it does so while the policy is only observed. |

Scripts served from `/cdn-cgi/` on the application's own domain are allowed and never appear. For
the others, turn the feature off for this domain or add its origin to the policy.

### Switching to blocking

1. Run `csp:summary` after two weeks. Fix or allow each remaining line, then `--clear` and check it
   does not come back.
2. Set `CSP_ENFORCE=true` and redeploy. Reports keep coming, now for what is really blocked.
3. To roll back, empty the variable and redeploy.

`/health`, the framework's own page, loads its styles from other sites: opened in a browser, it is
reported, and shows unstyled once the policy blocks. Probes only read its status.

## AdSense connection

AdSense earnings need an OAuth grant connected from `/admin/adsense`: the AdSense
API rejects service accounts. Variables, Google Cloud setup and failure modes:
[adsense-oauth.md](adsense-oauth.md).

## Board integration (Tascinx)

Up stays the inbox; the board receives work. A problem earns a card by lasting, not by being
detected, so a transient alert never reaches the board.

The integration is off by default. Nothing is published unless both conditions hold:

- the environment carries `TASCINX_ENABLED=true`, `TASCINX_BASE_URL`, `TASCINX_SERVICE_KEY` and
  `TASCINX_BOARD_ID`;
- the team switched Tascinx on in Settings > Alerts.

`php artisan tascinx:doctor` checks the key and the target board, and exits with 0 when the
wiring is sound. The service key should be scoped to the single board Up writes to.

### What the sync does

`SyncTascinxTasks` runs every fifteen minutes, in three phases.

| Phase | What happens |
|-------|--------------|
| Observe | Each open problem gets a link with a stable key and the date it was first seen. Local, no remote call. |
| Promote | A critical problem still open after `TASCINX_PERSISTENCE_HOURS` (6) gets a card; transient types wait `TASCINX_TRANSIENT_PERSISTENCE_HOURS` (24); deadline types (certificate, domain, CMS) are published at once. At most `TASCINX_MAX_PER_RUN` (5) cards per run. |
| Reconcile | A card finished by hand acknowledges the problem in Up. A problem gone for `TASCINX_RESOLVED_AFTER_HOURS` (2) moves its card to the done column with a comment. A card being worked on is only commented, never closed. A card deleted, archived or moved to another board closes its link. |

Warnings are never published automatically; the board button on a triage card sends one by hand.

Every write carries a stable request id, so a replayed job creates neither a second card nor a
second comment. On a rate limit, remote calls stop until the next run.

### Vikunja

The earlier Vikunja integration is still in the code. The two never run for the same team: once
Tascinx is enabled for a team, the Vikunja sync skips it. Its nightly doctor only runs while
Vikunja is configured.

### Known limits

- The connector accepts 60 requests a minute: past about 55 open cards, a run stops before
  reading the last ones.
- The card fields are kept in cache for seven days under the request id. If the cache is lost in
  between, a second card can be created for the same problem.
- Warnings promoted by hand to Vikunja are not republished to Tascinx.
