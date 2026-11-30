# Deploy with AssegaiPHP public routing

Place browser assets in `public/`. Keep application code, Composer
dependencies, configuration, secrets, logs, and writable state outside
`public/`. AssegaiPHP serves public assets at their regular URLs and handles
application routes through `index.php`.

## Configure Apache or a compatible host

The generated [`.htaccess`](../.htaccess) sends requests to the application
entry point. It denies hidden paths except for the host's ACME challenge
files. Do not add a general rule that serves existing files directly.

If the document root is fixed, such as `public_html`, install the app in
that directory and ensure the host reads the shipped routing rules. On
Apache, the [virtual host example](../apache.conf.example) shows which
directives the directory must allow. Configure the PHP handler for the
application and make sure that `index.php` is the only PHP entry point
that can run. Remove conflicting aliases or rules that serve app files
without going through these checks.

Check the effective configuration on every site hostname. Apply the
configuration on a staging site first. Load an application route and a
public asset. Place a harmless validation file outside `public/` and
confirm a browser cannot fetch it. If the host ignores the rules or sends
files directly, do not serve the checkout with that configuration.

## Update an existing project

1. Back up the server configuration and the application's data.
2. Replace the scaffold's previous Apache example or active rule set with
   the generated routing policy. Preserve site-specific TLS, hostname, and
   PHP-handler settings only when they keep all app requests inside this
   policy. Review changes with whoever manages the server.
3. For an unmodified scaffold, use the current `index.php` as the HTTP
   entry point. Keep your bootstrap and application initialization. If
   the entry point contains custom code, migrate that behavior before
   replacing it and verify the routes that use it.
4. Keep writable state outside `public/` and retain your existing
   application key, database configuration, and data. Confirm the browser
   checks above before switching traffic.

For local development, use `assegai serve` or `composer run start` from the
project directory. PHP's development server uses `public/` as its document
root and sends requests through the project's `index.php`.

For OpenSwoole, use the default non-coroutine HTTP mode. If an existing
project explicitly sets `development.server.openswoole.enableCoroutine` to
`true`, remove that setting and its `hookFlags` before starting the server.
