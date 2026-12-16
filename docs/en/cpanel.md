# cPanel and shared hosting

Select the PHP version used by the panel and confirm the CLI binary for the same account. Keep private state and configuration outside public folders and aliases. Set the private environment file for both PHP handlers. If your host cannot set environment variables for Web, use a trusted legacy PHP configuration under the documented precedence.

Run the Worker once from Terminal before scheduling it. Example command using placeholders

```sh
HOSTFILEFORGE_ENV_FILE=/srv/private/hostfileforge.env /opt/php/bin/php /srv/www/panel/worker.php --scheduled --budget=45
```

Set the interval above the actual Worker budget and align it with account limits. Read the host's maximum request size and CloudLinux process, I/O and memory quotas. Verify HTTPS, download routing and denied access to private markers over HTTP. LiteSpeed compatibility requires testing under the actual vhost and PHP SAPI. [cPanel Cron documentation](https://docs.cpanel.net/cpanel/advanced/cron-jobs/)
