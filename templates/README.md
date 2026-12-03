<div align="center">
  <a href="https://assegaiphp.com/" target="blank"><img src="https://assegaiphp.com/images/logos/logo-cropped.png" width="200" alt="Assegai Logo"></a>
</div>

# AssegaiPHP Application

This project was scaffolded with `assegai new`.

It gives you a working Assegai app with:
- a root module in `src/AppModule.php`
- a controller and service in `src/`
- project settings in `assegai.json`
- shared app config in `config/default.php`
- authentication and session policy in `config/auth.php`
- sensitive overrides in `config/secure.php`

## Requirements

- PHP 8.4+
- Composer 2.x

## Getting Started

If you created this app with `assegai new`, dependencies were already installed for you.

If you cloned the repository later, install them with:

```bash
composer install
assegai key:generate
```

`assegai key:generate` creates `.env` from `.env.example` if needed and generates a fresh `APP_SECRET_KEY` when it is missing, empty, or still a scaffold placeholder. Keep `.env.example` in Git and keep `.env` private. Projects created with `assegai new` already have a generated key.

To replace an existing key, run `assegai key:generate` and confirm, or use `assegai key:generate --force`. Rotation may invalidate tokens and encrypted data using the old key. Restart long-running processes afterward, and share the same key across instances of one environment. Do not run forced key generation on every deployment.

Then start the app:

```bash
assegai serve
```

You can also use the project Composer script if you prefer:

```bash
composer run start
```

For Apache or shared hosting, see [Deploy with AssegaiPHP public routing](docs/public-routing.md).

## Useful Commands

Run the test suite:

```bash
assegai test
```

Generate a new feature:

```bash
assegai generate resource movies
```

Configure a database:

```bash
assegai database:configure cinema_db
```

Add ORM support when you need the data layer:

```bash
assegai add orm
```

## Runtime Options

The default local runtime uses PHP's built-in server.

If you want to try the long-lived runtime path, you can use OpenSwoole:

```bash
assegai serve --runtime=openswoole
```

The OpenSwoole path is currently experimental. Treat it as an opt-in runtime for careful testing, not a required switch for every app.

## Project Layout

- `src/AppModule.php`: the root module for your app
- `src/AppController.php`: a starter controller
- `src/AppService.php`: a starter service
- `config/default.php`: shared app configuration
- `config/auth.php`: authentication redirect policy and framework-owned session settings
- `config/secure.php`: database credentials, auth secrets, and other sensitive overrides; it overrides the lower-priority config files when present
- `assegai.json`: Assegai project settings, scripts, runtime config, and CLI behavior
- `bootstrap.php`: entry point used by the local server
- `app.php`: reusable application factory; keep application setup inside its returned callable

The HTTP bootstrap and other launchers can use the same `app.php` factory.
Loading that file does not create or run the application. Composer metadata
under `extra.assegai` declares `appFactory` and the fully qualified `rootModule`
for tools that discover the application without executing it.

Trusted process configuration can supply `ASSEGAI_STARTUP` as a JSON object
containing `autoload` and `paths`. The autoloader must be an absolute readable
local file. The paths object must explicitly contain `applicationRoot`,
`configurationDirectory`, `secretsDirectory`, `stateDirectory`,
`composerDirectory`, `environmentFile` (string or null), and `readOnly` (boolean).
The application root must identify this application's directory. Invalid or
empty explicit configuration fails startup. The payload is limited to 16 KiB.
Without that environment variable, the app uses its adjacent Composer autoloader
and existing `ASSEGAI_WORKING_DIR` behavior.

Existing customized bootstraps require an explicit migration: move application
creation and all custom setup into the factory, use the maintained bootstrap,
and declare matching Composer metadata. Ordinary updates preserve legacy
bootstraps and do not claim that they implement this contract.

## Learn More

- Guide: [https://assegaiphp.com/guide](https://assegaiphp.com/guide)
- Support: [https://assegaiphp.com/support](https://assegaiphp.com/support)
- Website: [https://assegaiphp.com](https://assegaiphp.com)

## License

This project is released under the MIT License.
