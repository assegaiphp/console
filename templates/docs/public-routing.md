# Deploy an AssegaiPHP app

Point your site's document root at the application's `public/` directory.
Put browser assets in that directory. Keep code, configuration, Composer
dependencies, secrets and writable state outside it.

## Apache

Use the [virtual host example](../apache.conf.example) to configure your
hostname, document root and PHP-FPM socket. Enable Apache's rewrite, proxy
and FastCGI proxy modules. The example allows Apache to read
[`public/.htaccess`](../public/.htaccess) and run `public/index.php` through
PHP-FPM. The rules route app and asset requests through AssegaiPHP and
let the host serve existing ACME challenge tokens.

## Hosting with a fixed document root

Keep the application outside the site's web directory. Ask your hosting
provider to map the site's fixed directory (for example, `public_html`)
to the application's `public/` directory. If the provider supports a
directory symlink for this purpose, have it point to that same directory
and confirm that PHP can load the application files outside it.

A host that cannot map or link its fixed directory to `public/` cannot
use this deployment layout. Before switching traffic, check the effective
configuration on every hostname. Load an application route and a public
asset, and confirm a harmless file placed alongside `bootstrap.php`
cannot be fetched through the site.

## Upgrade an existing app

1. Back up your web server configuration and application data.
2. Point the server at `public/` and apply the routing rules there.
   Move any custom request handling from the old project-root
   `index.php` into your application before switching entry points.
3. Keep your application key, database configuration and writable data
   outside the document root. Verify your application on staging before
   switching traffic.

For local development, run `assegai serve` from the project directory. The
PHP development server serves files from `public/` and routes requests
through `public/index.php`. If that file is absent, Console uses the
project-root `index.php`. Use `assegai serve --legacy-router` to select
the project-root router explicitly. For the `public/index.php` layout,
you can also run `composer run start`.

For OpenSwoole, use the default non-coroutine HTTP mode. If your app
sets `development.server.openswoole.enableCoroutine` to `true`, remove
that setting and its `hookFlags` before starting the server.
