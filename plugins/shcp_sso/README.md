# SHCP webmail login limiter

Password login failures are counted for five minutes in `shcp-login-attempts.sqlite` under Roundcube's `temp_dir`. The plugin hard limits ten failures from one client and ten failures for one account/client pair. A global account count adds one second of delay for each three failures, capped at three seconds; it never refuses a correct password from a new client. Expired counters are removed on checks and failures. If storage cannot be used or its bounded capacity is reached, password login fails closed.

The client is the immediate peer unless it matches `shcp_login_trusted_proxies` and supplies the configured `shcp_login_proxy_secret`. Only then does the plugin parse X-Forwarded-For, walking from the nearest proxy to the first untrusted address. Proxy declarations accept exact IPv4/IPv6 addresses or CIDRs.

After a successful password login, the plugin issues an HMAC-signed `shcp_login_success` cookie for that account and client, valid for one day. It is Secure, HttpOnly, SameSite=Lax, and scoped to the webmail script directory. The cookie skips only the global account delay; client and account/client hard limits still apply. The proxy secret is also the HMAC key, with a separate signing context. If no secret is configured, no bypass cookie is issued. Rotating the secret invalidates existing cookies.

SSO token logins do not use the password limiter. Throttle and storage failures are logged with the resolved client address.

## SSO hand-off origin (SC-682)

A token is accepted only from a POST the panel's hand-off page made. Which POSTs count depends on whether webmail still shares the panel's host:

- **Same host (`shcp_sso_panel_origin` absent or null):** `Sec-Fetch-Site` must be `same-origin`. A browser that sends no `Sec-Fetch-Site` must send an https `Origin` whose host is in `shcp_sso_panel_hosts`.
- **Own host (`shcp_sso_panel_origin` set, e.g. `https://panel.example.com`):** `Sec-Fetch-Site`, when sent, must be `same-origin` or `same-site`, and `Origin` must equal the panel origin exactly. A tenant site on a sibling host is also `same-site`, so the exact `Origin` is what refuses it. A missing `Origin`, `Origin: null`, `cross-site` and `none` are refused.

Write the origin the way a browser serializes it: `https`, a lower-case host, and no `:443`. Any other value, `''` included, means webmail has moved but the origin is malformed, so every hand-off is refused rather than falling back to the same-host rule.

## One browser, one mailbox

A hand-off is acted on whatever the browser had open. For another mailbox the open session ends on the server first, and nothing of it (language, folder names) reaches the next one. For the same mailbox the session goes on, so a draft in another tab is kept, takes the newer contacts ticket, and from then on lasts as long as the newer hand-off. A hand-off that opens nothing (expired, already used, not confirmed by the panel, or a genuine one posted from a sibling host of the same domain) leaves nothing open either: the browser goes to the sign-in, never back to the earlier mailbox.

A session opened by a hand-off ends with the panel or portal session that made it: signed out, ended from the sessions list, left the account, password changed, account suspended. The plugin asks the panel (`/api/internal/mail/sso-session`) before it opens anything and then at most every five seconds while webmail is used. With no answer it asks again a minute later and ends the session after the third time, so a panel restart signs nobody out. Signing out of webmail never signs out of the panel.

## Sign-in and sign-out

Roundcube's own login form is off. Webmail opens only through a signed hand-off: from the mailbox portal (on `mail.<domain>` or the webmail tool host, same origin as webmail at `/webmail/`) or from the panel. Every password login POST is refused before any password check, whatever the output mode, and there is no query parameter or cookie that brings the form back.

A request with no Roundcube session is sent with a relative 302 to `/` on the host that served it, which is the mailbox portal's sign-in. Roundcube's logout, including one clicked after the Roundcube session expired, goes to `/mail-account/webmail-signed-out`, which also ends the portal session. AJAX and framed requests leave with Roundcube's session error, whose script reloads the top window into the same redirect.

The installer writes `shcp_landing_url` as null, so both targets stay relative to the serving host. If set, it must be a plain `https://` URL (no query, fragment or userinfo) and replaces the host-relative base (`<landing>` and `<landing>/webmail-signed-out`); any other value is logged and ignored.
