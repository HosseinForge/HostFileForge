# Site branding

Site identity belongs to the installation. HostFileForge remains the official software name and version. Edit the private ENV file to set any of these optional values.

```dotenv
HOSTFILEFORGE_SITE_NAME="Example Media"
HOSTFILEFORGE_SITE_URL="https://example.com/media"
HOSTFILEFORGE_SITE_LOGO_URL="assets/site-branding/example-logo.png"
HOSTFILEFORGE_SITE_FAVICON_URL="assets/site-branding/example-icon.png"
```

In legacy PHP configuration the corresponding array keys are `site_name`, `site_url`, `site_logo_url` and `site_favicon_url`. [Precedence and migration](../../ENV_MIGRATION_GUIDE.md)

Names may contain up to 120 Unicode characters, including Persian, mixed-direction text and punctuation. Empty, oversized or disallowed values use the project name. Control characters and explicit bidi overrides are rejected.

Prefer local raster assets. Place PNG, JPEG, WebP, GIF or ICO files in the installation's `assets/site-branding/` folder. Use single-extension names with ASCII letters, digits, underscores or hyphens. The loader caps local files at 2 MiB and checks the raster signature. Treat that folder as static-only. Keep the original or private branding files outside the web root and source archives.

An absolute HTTPS URL with a DNS hostname and a simple path is also supported. Image paths must end in an allowed raster suffix. Credentials, explicit ports, queries, percent escapes, fragments, encoded or dot segments, plain HTTP and custom SVG are rejected. The browser requests remote images directly in image context. PHP neither fetches nor proxies them. The image CSP adds only the configured image origins. Use a host you trust, because it controls the remote response. The bundled logo and icon are used when the optional image is invalid or fails to load.
