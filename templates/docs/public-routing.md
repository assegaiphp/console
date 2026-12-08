# Deploy an AssegaiPHP app

Point your site's document root at the application's `public/` directory.
Put browser assets in that directory. Keep code, configuration, Composer
dependencies, secrets and writable state outside it.

## Apache

Use the [virtual host example](../apache.conf.example) to configure your
hostname, document root and PHP-FPM socket. Enable Apache's alias, rewrite,
proxy and FastCGI proxy modules. The example maps the single
project-root `index.php` to PHP-FPM. The [public routing rules](../public/.htaccess)
send requests through AssegaiPHP and let Apache serve existing ACME
challenge tokens.

## Hosting with a fixed document root

Keep the application outside the site's web directory. Ask your hosting
provider to map the site's fixed directory (for example, `public_html`)
to the application's `public/` directory. If the provider supports a
directory symlink for this purpose, have it point to that same directory
and ask the provider to configure the same front-controller mapping.
The mapping requires access to the Apache virtual host configuration.

A host that cannot map or link its fixed directory to `public/` cannot
use this deployment layout. Before switching traffic, check the effective
configuration on every hostname. Load an application route and a public
asset, and confirm a harmless file placed alongside `bootstrap.php`
cannot be fetched through the site.

## Upgrade an existing app

1. Back up your web server configuration and application data.
2. Point the server at `public/` and apply the routing rules there.
   Map the project-root `index.php` as shown in the virtual host example.
3. Keep your application key, database configuration and writable data
   outside the document root. Verify your application on staging before
   switching traffic.

For local development, run `assegai serve` or `composer run start` from the
project directory. Both use `public/` as the document root and the
scaffold's project-root `index.php` as the router.

For OpenSwoole, use the default non-coroutine HTTP mode. If your app
sets `development.server.openswoole.enableCoroutine` to `true`, remove
that setting and its `hookFlags` before starting the server.
