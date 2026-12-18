# Security

Use the latest security update for a supported PHP branch in deployed environments. Check the PHP patch level separately for Web and CLI/Cron. [PHP supported versions](https://www.php.net/supported-versions.php)

Keep the password hash, environment, state, logs and jobs outside all publicly served paths. Install HTTPS and verify the host and TLS termination. The application uses PHP password verification, CSRF tokens, strict sessions, regenerated session IDs and rate limits. Changing the password hash invalidates older sessions. The upload owner is derived from the username, so a password rotation with the same username retains upload ownership. A deliberate username change requires an ownership review.

On Apache or LiteSpeed install the provided `.htaccess` and check that overrides and authorization rules actually apply. Verify a synthetic private marker responds with 403 or 404 and the public download route never runs scripts. The PHP development server has no production HTTP policy. [Apache authorization](https://httpd.apache.org/docs/2.4/mod/mod_authz_core.html#require)

The download directory policy uses `Options None` and the static handler. Upgrades preserve a recognized earlier policy. In staging, back up the installed policy and compare it with `ops/download.htaccess`. When the server uses a custom policy, have the hosting administrator apply the equivalent scoped rules and verify both successful media delivery and denied access to incomplete and executable files.

For Nginx, include deny rules in the actual server block before permissive regex locations. The following example assumes the app is mounted at the web root. Scope the directory regex to your install prefix for a subdirectory.

```nginx
location ~ (^|/)\. { deny all; }
location ~* ^/(lib|locales|tools|docs|tests|ops|templates|logs|meta|progress|locks|downloadFileManager/lib)(/|$) { deny all; }
location ~* (^|/)(config[^/]*\.php(\.[^/]*)?|bootstrap\.php|worker\.php)$ { deny all; }
location ~* (^|/)[^/]+\.env(\.[^/]*)?$ { deny all; }
location ~* ^/assets/site-branding/[a-z0-9][a-z0-9_-]*(/[a-z0-9][a-z0-9_-]*)*\.(png|jpe?g|webp|gif|ico)$ { try_files $uri =404; }
location /assets/site-branding/ { return 404; }
```

Configure the separate public download location as static-only with no script handlers, no directory browsing, and denials for incomplete, hidden and executable files. Review aliases and location precedence. [Nginx access module](https://nginx.org/en/docs/http/ngx_http_access_module.html#deny)

The password setup tool uses Argon2id when available, with a fallback to PHP's default algorithm. In that fallback the setup input is limited to 72 bytes. [PHP password hashing](https://www.php.net/manual/en/function.password-hash.php)
