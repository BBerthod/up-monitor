# AdSense: OAuth connection

Up reads AdSense earnings (domain KPIs and page revenue) through the AdSense
Management API v2. That API does not accept service accounts: with the
service-account token used for Search Console and GA4, `accounts.list` returns
no account and `reports:generate` returns `PERMISSION_DENIED`. Up therefore
reads AdSense with an OAuth 2.0 user grant, connected once by an admin.

- [Direct requests to the AdSense Management API](https://developers.google.com/adsense/management/direct_requests)
- [Refresh token expiration](https://developers.google.com/identity/protocols/oauth2#expiration)

## How it works

- `/admin/adsense` (admins only, sidebar entry "AdSense") starts the OAuth
  "web server" flow: scopes `openid email https://www.googleapis.com/auth/adsense.readonly`,
  `access_type=offline`, `prompt=consent`, and a single-use `state` bound to the
  admin's session and valid 10 minutes.
- The callback exchanges the code and stores the refresh token in
  `adsense_oauth_connections`, encrypted with `APP_KEY` (Eloquent `encrypted`
  cast), with the Google account address and the dates. One connection per team.
- `AdSenseCollector` asks for an access token minted from that refresh token,
  cached encrypted for at most 55 minutes. Without an active connection for the
  site's team, it keeps the service-account flow.
- `invalid_grant` (access revoked, password change, or the 7-day expiry of an
  app left in Testing) marks the connection in error. It is not retried until an
  admin reconnects; the page shows the error. Other failures are recorded and
  refreshing pauses for 5 minutes.
- "Disconnect" revokes the grant at Google (best effort) and deletes the row.
- Changing `APP_KEY` without listing the old key in `APP_PREVIOUS_KEYS` makes the
  stored token unreadable: the connection goes in error and must be reconnected.

## Environment

| Variable | Value |
|---|---|
| `ADSENSE_OAUTH_CLIENT_ID` | Client ID of the Google OAuth client |
| `ADSENSE_OAUTH_CLIENT_SECRET` | Client secret of the same client |
| `ADSENSE_OAUTH_REDIRECT_URI` | Optional. `https://<up host>/admin/adsense/callback`; when empty, the callback URL of the running app is used. It must match an authorized redirect URI of the client exactly. |
| `ADSENSE_ACCOUNT_ID` | Publisher id `pub-…` (default account for every site that does not set its own). `/admin/adsense` lists the accounts the connection can read. |

The configuration is cached at container start (`config:cache`): redeploy after
changing a variable.

## Google Cloud setup

1. In the Google Cloud project of Up, enable the **AdSense Management API**
   (APIs & Services, Library).
2. Configure the OAuth consent screen (Google Auth Platform):
   - audience **External**, unless the Google account that owns AdSense belongs
     to the project's Workspace organisation (then **Internal**);
   - add the scope `https://www.googleapis.com/auth/adsense.readonly`
     (`openid` and `email` are basic scopes);
   - set the publishing status to **In production**. In **Testing**, Google
     revokes the refresh token after 7 days and the connection falls into
     `invalid_grant` every week.
   - `adsense.readonly` may be treated as a sensitive scope. If the app is not
     verified, Google shows an "unverified app" warning during consent; the
     project owner can continue through "Advanced". Check the console for any
     verification requirement at that point.
3. Create the client: Credentials, Create credentials, **OAuth client ID**, type
   **Web application**. Authorized redirect URI:
   `https://<up host>/admin/adsense/callback`. Keep the client ID and secret.
4. Set the variables above in the deployment environment (Dokploy), then redeploy.
5. Sign in to Up as an admin, open `/admin/adsense`, click **Connect AdSense**,
   choose the Google account that has access to the AdSense account, and tick the
   AdSense permission on the consent screen.
6. Back on the page: if `ADSENSE_ACCOUNT_ID` is empty, copy one of the listed
   `pub-…` ids into it and redeploy; otherwise check that the page says the
   configured account is reachable.

The next daily `CollectAdSenseMetrics` run then uses the OAuth token. To fill
page revenue right away: `php artisan adsense:backfill-page-revenue` (see
`docs/api.md`).
