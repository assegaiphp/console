<?php

namespace Assegai\Console\Commands;

use Assegai\Console\Api\WorkspaceApiBridge;
use Assegai\Console\Core\CompiledDevelopmentOptions;
use Assegai\Console\Core\ForegroundCompiler;
use Assegai\Console\Core\ProjectCompiler;
use Assegai\Console\Core\ServerRuntime;
use Assegai\Console\Util\BrowserCommand;
use Assegai\Console\Util\Config\ProjectConfig;
use Assegai\Console\Util\Path;
use Assegai\Console\Util\ProcessRunner;
use Assegai\Console\WebComponents\HotReload\WebComponentWatchContext;
use Assegai\Console\WebComponents\WebComponentConfig;
use LogicException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
  name: 'serve',
  description: 'Serve the project',
  aliases: ['s'])
]
class Serve extends Command
{
  private const array EXPECTED_SHUTDOWN_EXIT_CODES = [Command::SUCCESS, 130, 143];

  protected ?ProjectConfig $projectConfig = null;
  protected ?bool $open = null;
  private ?string $webComponentStateDirectory = null;

  public function configure(): void
  {
    $this
      ->addOption('dev', null, InputOption::VALUE_NONE, 'Serve in development mode and run the Web Components watcher alongside the server.')
      ->addOption('compiler', null, InputOption::VALUE_REQUIRED, 'Use this absolute ++PHP compiler script to supervise an explicit --dev session.')
      ->addOption('state', null, InputOption::VALUE_REQUIRED, 'Existing external mutable state directory for --compiler.')
      ->addOption('environment', null, InputOption::VALUE_REQUIRED, 'Existing private external environment file for --compiler.')
      ->addOption('composer', null, InputOption::VALUE_REQUIRED, 'Installed Composer PHP entrypoint for --compiler.')
      ->addOption('generation-parent', null, InputOption::VALUE_REQUIRED, 'Existing private external worker workspace parent for --compiler.')
      ->addOption('build-timeout', null, InputOption::VALUE_REQUIRED, 'Optional compiler candidate limit from 1 to 600 seconds; otherwise use the engine default.')
      ->addOption('port', 'p', InputOption::VALUE_OPTIONAL, 'The port to serve the project on', null)
      ->addOption('host', 'H', InputOption::VALUE_OPTIONAL, 'The host to serve the project on', null)
      ->addOption('legacy-router', null, InputOption::VALUE_NONE, 'Use the existing root index.php with public/ as the PHP document root.')
      ->addOption('runtime', null, InputOption::VALUE_OPTIONAL, 'The HTTP runtime to serve with (php, openswoole)', null)
      ->addOption('https', 's', InputOption::VALUE_NONE, 'Serve the project over HTTPS')
      ->addOption('root', 'r', InputOption::VALUE_OPTIONAL, 'The root directory to serve the project from', getcwd())
      ->addOption('open', 'o', InputOption::VALUE_NONE, 'Open the url in the default browser');
  }

  public function execute(InputInterface $input, OutputInterface $output): int
  {
    $this->webComponentStateDirectory = null;
    $compiler = $input->getOption('compiler');
    $legacyRouter = (bool) $input->getOption('legacy-router');
    if ($legacyRouter && $compiler !== null) {
      $output->writeln('<error>--legacy-router is available for the native PHP development server.</error>');
      return Command::FAILURE;
    }
    if ($compiler !== null && (!is_string($compiler) || !$input->getOption('dev') || $input->getOption('https'))) {
      $output->writeln('<error>--compiler requires --dev and an HTTP development session.</error>');
      return Command::FAILURE;
    }
    foreach (['state', 'environment', 'composer', 'generation-parent', 'build-timeout'] as $option) {
      if ($compiler === null && $input->getOption($option) !== null) {
        $output->writeln('<error>--' . $option . ' requires --compiler and an explicit --dev session.</error>');
        return Command::FAILURE;
      }
    }
    $formatter = $this->getFormatterHelper();
    $root = $this->resolveProjectRoot((string) ($input->getOption('root') ?? (getcwd() ?: '')));

    $this->projectConfig = new ProjectConfig($input, $output, $root);

    if (Command::SUCCESS !== $this->projectConfig->load()) {
      $output->writeln("<error>Failed to load the project configuration</error>");
      return Command::FAILURE;
    }

    if ($compiler !== null) {
      return $this->serveCompiledDevelopment($compiler, $root, $input, $output);
    }

    $dev = (bool)$input->getOption('dev');
    $port = $input->getOption('port') ?? $this->projectConfig->get('development.server.port') ?? DEFAULT_DEV_SERVER_PORT;
    $host = $input->getOption('host') ?? $this->projectConfig->get('development.server.host') ?? DEFAULT_DEV_SERVER_HOST;
    $runtime = $this->resolveServeRuntime($input);
    $https = $input->getOption('https') ?? false;
    $this->open = $input->getOption('open') ?: $this->projectConfig->get('development.server.openBrowser') ?? false;
    $bootstrap = Path::join($root, 'bootstrap.php');
    $scheme = $https ? 'https' : 'http';
    $uri = "";
    $certPath = Path::join(Path::getCertificatesDirectory(), 'localhost.crt');
    $keyPath = Path::join(Path::getCertificatesDirectory(), 'localhost.key');

    if ($runtime === null) {
      $output->writeln('<error>Unsupported runtime. Supported runtimes: php, openswoole.</error>');
      return Command::FAILURE;
    }

    if ($legacyRouter && $runtime !== 'php') {
      $output->writeln('<error>--legacy-router is available for the native PHP development server.</error>');
      return Command::FAILURE;
    }

    $runtimeValidationError = $this->validateRuntimeAvailability($runtime, $root);

    if ($runtimeValidationError !== null) {
      $output->writeln('<error>' . $runtimeValidationError . '</error>');
      return Command::FAILURE;
    }

    $runtimeConfigurationError = $this->validateRuntimeConfiguration($runtime, (string) $host, (int) $port);

    if ($runtimeConfigurationError !== null) {
      $output->writeln('<error>' . $runtimeConfigurationError . '</error>');
      return Command::FAILURE;
    }

    $documentRoot = $this->resolveDocumentRoot($root);
    if ($documentRoot === null) {
      $output->writeln('<error>The project needs a real public/ directory before it can start.</error>');
      return Command::FAILURE;
    }

    $router = Path::join($legacyRouter ? $root : $documentRoot, 'index.php');
    $entrypoint = $runtime === 'php' ? $router : $bootstrap;
    if (!is_file($entrypoint) || is_link($entrypoint)) {
      $relativeEntrypoint = $runtime === 'php'
        ? ($legacyRouter ? 'index.php' : 'public/index.php')
        : 'bootstrap.php';
      $output->writeln('<error>The project server entrypoint ' . $relativeEntrypoint . ' must be a regular file.</error>');
      if ($runtime === 'php' && !$legacyRouter && !file_exists($router) && !is_link($router)
        && is_file(Path::join($root, 'index.php')) && !is_link(Path::join($root, 'index.php'))) {
        $output->writeln('For an existing project with a root index.php, run assegai serve --legacy-router during migration.');
      }
      return Command::FAILURE;
    }

    if ($runtime !== 'php' && $https) {
      $output->writeln('<error>The selected runtime does not support the --https serve path yet.</error>');
      return Command::FAILURE;
    }

    if (Command::SUCCESS !== $this->exportApiDocsIfConfigured($root, $output)) {
      return Command::FAILURE;
    }

    $uri = $this->buildServeUri((string) $host, (int) $port);
    $output->writeln($formatter->formatBlock([
      $dev
        ? "Assegai dev server listening on $scheme://$uri using the $runtime runtime"
        : "Assegai app listening on $scheme://$uri using the $runtime runtime",
      "CTRL+C to stop the server"
    ], 'question', true));
    $output->writeln('');
    $resultCode = 0;
    $output->writeln($formatter->formatBlock("Serving the project on $uri", 'question', true), OutputInterface::VERBOSITY_VERBOSE);
    if ($this->canOpenBrowser()) {
      $output->writeln([
        "",
        $formatter->formatBlock("Opening the browser...", 'question', true),
        "",
      ], OutputInterface::VERBOSITY_VERBOSE);

      $browser = BrowserCommand::forUri("$scheme://$uri");
      if ($browser === null || false === passthru(implode(' ', array_map(escapeshellarg(...), $browser)), $resultCode)) {
        $output->writeln('');
        $output->writeln("<error>Failed to open the browser</error>");
        return Command::FAILURE;
      }
    }

    $watchProcess = null;

    try {
      if ($dev) {
        $watchProcess = $this->startWebComponentWatchProcess($root, $output);

        if ($watchProcess === false) {
          $output->writeln("<error>Failed to start Web Components watch mode</error>");
          return Command::FAILURE;
        }
      }

      $resultCode = $this->runServeCommand($this->buildServeCommand(
        runtime: $runtime,
        uri: $uri,
        workingDirectory: $root,
        host: (string) $host,
        port: (int) $port,
        documentRoot: $documentRoot,
        router: $router,
        bootstrap: $bootstrap,
        https: (bool) $https,
        certPath: $certPath,
        keyPath: $keyPath,
      ), $root);
    } catch (\InvalidArgumentException | RuntimeException $error) {
      $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
      return Command::FAILURE;
    } finally {
      if ($dev) {
        $this->stopWebComponentWatchProcess($watchProcess, $root);
      }
    }

    if (!in_array($resultCode, self::EXPECTED_SHUTDOWN_EXIT_CODES, true)) {
      $output->writeln('');
      $output->writeln("<error>Failed to serve the project on $uri</error>");
      return Command::FAILURE;
    }

    return Command::SUCCESS;
  }

  private function serveCompiledDevelopment(string $compiler, string $root, InputInterface $input, OutputInterface $output): int
  {
    $runtime = ServerRuntime::tryFrom($this->resolveServeRuntime($input) ?? '');
    $host = $input->getOption('host') ?? $this->projectConfig?->get('development.server.host') ?? DEFAULT_DEV_SERVER_HOST;
    $port = $input->getOption('port') ?? $this->projectConfig?->get('development.server.port') ?? DEFAULT_DEV_SERVER_PORT;
    if ($runtime === null || !is_string($host) || !$this->isValidServeHost($host)
      || (!is_int($port) && (!is_string($port) || !ctype_digit($port))) || (int) $port < 1 || (int) $port > 65535) {
      $output->writeln('<error>Development serving requires a supported runtime, hostname or IP, and a port between 1 and 65535.</error>');
      return Command::FAILURE;
    }
    $entrypoint = realpath(__DIR__ . '/../../bin/assegai');
    if ($entrypoint === false) {
      $output->writeln('<error>Cannot identify this Console installation.</error>');
      return Command::FAILURE;
    }
    try {
      $paths = [];
      foreach (['state', 'environment', 'composer', 'generation-parent'] as $option) {
        $path = $input->getOption($option);
        if (!is_string($path) || $path === '') {
          throw new RuntimeException('--compiler requires explicit --state, --environment, --composer and --generation-parent paths.');
        }
        $paths[$option] = $path;
      }
      $timeout = $input->getOption('build-timeout');
      if ($timeout !== null && (!is_string($timeout) || !ctype_digit($timeout) || strlen($timeout) > 3 || (int) $timeout < 1 || (int) $timeout > 600)) {
        throw new RuntimeException('--build-timeout must be a whole number from 1 to 600 seconds.');
      }
      $options = new CompiledDevelopmentOptions($root, $paths['state'], $paths['environment'], $paths['composer'],
        $paths['generation-parent'], $timeout === null ? null : (int) $timeout);
      $command = (new ProjectCompiler($compiler))->developmentCommand(
        $options, $entrypoint, $runtime, $host, (int) $port,
        (bool) ($input->getOption('open') ?: $this->projectConfig?->get('development.server.openBrowser', false)),
      );
      return $this->runCompilerSession($command, $root);
    } catch (RuntimeException $error) {
      $output->writeln('<error>' . $error->getMessage() . '</error>');
      return Command::FAILURE;
    }
  }

  /** @param non-empty-list<string> $command */
  protected function runCompilerSession(array $command, string $workingDirectory): int
  {
    return ForegroundCompiler::run($command, $workingDirectory);
  }

  protected function resolveProjectRoot(string $root): string
  {
    $root = trim($root);

    if ($root === '') {
      $root = getcwd() ?: '.';
    }

    $absoluteRoot = Path::isAbsolute($root)
      ? $root
      : rtrim(getcwd() ?: '.', DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $root;
    $realRoot = realpath($absoluteRoot);

    return Path::normalize($realRoot !== false ? $realRoot : $absoluteRoot);
  }

  /**
   * Returns true if the browser can be opened, false otherwise.
   *
   * @return bool Returns true if the browser can be opened, false otherwise.
   */
  public function canOpenBrowser(): bool
  {
    if ($this->open === false) {
      return false;
    }

    return true;
  }

  /**
   * @return resource|false|null
   */
  protected function startWebComponentWatchProcess(string $root, OutputInterface $output): mixed
  {
    $entrypoint = $this->resolveConsoleEntrypoint();

    if ($entrypoint === null) {
      return false;
    }

    $command = [PHP_BINARY, $entrypoint, 'wc:watch', '--directory', $root];
    $environment = null;
    if (WebComponentConfig::isHotReloadEnabled($root)) {
      $this->webComponentStateDirectory = WebComponentWatchContext::stateDirectory($root);
      $environment = [WebComponentWatchContext::STATE_ENV => $this->webComponentStateDirectory] + getenv();
    }

    $descriptors = [
      0 => ['file', 'php://stdin', 'r'],
      1 => ['file', 'php://stdout', 'w'],
      2 => ['file', 'php://stderr', 'w'],
    ];

    $process = proc_open($command, $descriptors, $pipes, $root, $environment);

    if (!is_resource($process)) {
      return false;
    }

    $output->writeln(
      $this->getFormatterHelper()->formatBlock('Starting Web Components watch mode', 'question', true),
      OutputInterface::VERBOSITY_VERBOSE
    );

    usleep(200000);
    $status = proc_get_status($process);

    if (!$status['running']) {
      $exitCode = (int) $status['exitcode'];
      proc_close($process);

      return $exitCode === 0 ? null : false;
    }

    return $process;
  }

  protected function stopWebComponentWatchProcess(mixed $process, string $root): void
  {
    if (is_resource($process)) {
      proc_terminate($process);
      proc_close($process);
    }

  }

  protected function runServeCommand(string $command, string $workingDirectory): int
  {
    $previousWorkingDirectory = getcwd();

    if (!@chdir($workingDirectory)) {
      return Command::FAILURE;
    }

    try {
      $statusCode = 0;

      if (false === passthru($command, $statusCode)) {
        return Command::FAILURE;
      }

      return $statusCode;
    } finally {
      if ($previousWorkingDirectory !== false) {
        chdir($previousWorkingDirectory);
      }
    }
  }

  protected function resolveServeRuntime(InputInterface $input): ?string
  {
    $runtime = strtolower(trim((string) (
      $input->getOption('runtime')
      ?? $this->projectConfig?->get('development.server.runtime')
      ?? 'php'
    )));

    if ($runtime === '') {
      $runtime = 'php';
    }

    return ServerRuntime::tryFrom($runtime === 'swoole' ? 'openswoole' : $runtime)?->value;
  }

  protected function validateRuntimeAvailability(string $runtime, string $root): ?string
  {
    if ($runtime !== 'openswoole') {
      return null;
    }

    $autoload = Path::join($root, 'vendor', 'autoload.php');
    if (!is_file($autoload)) {
      return 'Install the project dependencies before serving with OpenSwoole.';
    }
    $probe = <<<'PHP'
      require $argv[1];
      $class = 'Assegai\Core\Runtimes\OpenSwoole\OpenSwooleRuntimeInspector';
      $error = class_exists($class) && method_exists($class, 'getAvailabilityError')
        ? (new $class())->getAvailabilityError()
        : 'The installed framework does not expose OpenSwoole runtime inspection.';
      echo json_encode($error, JSON_THROW_ON_ERROR);
      PHP;
    try {
      $result = (new ProcessRunner())->run([PHP_BINARY, '-r', $probe, '--', $autoload], $root, 5, 4096);
      $availabilityError = $result->successful ? json_decode($result->stdout, flags: JSON_THROW_ON_ERROR) : false;
    } catch (\JsonException | RuntimeException) {
      return 'Failed to determine OpenSwoole runtime availability.';
    }

    return is_string($availabilityError) || $availabilityError === null
      ? $availabilityError
      : 'Failed to determine OpenSwoole runtime availability.';
  }

  protected function validateRuntimeConfiguration(string $runtime, string $host, int $port): ?string
  {
    if (!$this->isValidServeHost($host)) {
      return 'The serve host must be a non-empty hostname or IP address.';
    }

    if ($port < 1 || $port > 65535) {
      return 'The serve port must be between 1 and 65535.';
    }

    if ($runtime !== 'openswoole') {
      return null;
    }

    $settings = $this->projectConfig?->get('development.server.openswoole');

    if (!is_array($settings)) {
      return null;
    }

    return $this->validateOpenSwooleSettings($settings);
  }

  /**
   * @param array<array-key, mixed> $settings
   */
  protected function validateOpenSwooleSettings(array $settings): ?string
  {
    $supportedSettings = [
      'workerNum',
      'taskWorkerNum',
      'maxRequest',
      'enableCoroutine',
      'hookFlags',
      'daemonize',
      'logFile',
      'pidFile',
    ];

    foreach (array_keys($settings) as $key) {
      if (is_string($key) && in_array($key, $supportedSettings, true)) {
        continue;
      }

      return sprintf(
        'Unsupported OpenSwoole setting [%s]. Supported settings are: %s.',
        (string) $key,
        implode(', ', $supportedSettings),
      );
    }

    $integerRules = [
      'workerNum' => 1,
      'taskWorkerNum' => 0,
      'maxRequest' => 0,
    ];

    foreach ($integerRules as $key => $minimum) {
      if (!array_key_exists($key, $settings)) {
        continue;
      }

      $value = is_string($settings[$key]) ? trim($settings[$key]) : $settings[$key];

      if ($value === '' || filter_var($value, FILTER_VALIDATE_INT) === false) {
        return sprintf('The OpenSwoole setting [%s] must be an integer.', $key);
      }

      if ((int) $value < $minimum) {
        return $minimum === 1
          ? sprintf('The OpenSwoole setting [%s] must be greater than or equal to 1.', $key)
          : sprintf('The OpenSwoole setting [%s] must be greater than or equal to %d.', $key, $minimum);
      }
    }

    foreach (['enableCoroutine', 'daemonize'] as $key) {
      if (!array_key_exists($key, $settings)) {
        continue;
      }

      if (filter_var($settings[$key], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === null) {
        return sprintf('The OpenSwoole setting [%s] must be a boolean.', $key);
      }
    }

    foreach (['logFile', 'pidFile'] as $key) {
      if (!array_key_exists($key, $settings)) {
        continue;
      }

      if (!is_scalar($settings[$key]) || trim((string) $settings[$key]) === '') {
        return sprintf('The OpenSwoole setting [%s] must be a non-empty string.', $key);
      }
    }

    if (array_key_exists('hookFlags', $settings) && !$this->isValidOpenSwooleHookFlags($settings['hookFlags'])) {
      return 'The OpenSwoole setting [hookFlags] must be an integer, string, list, or null.';
    }

    return null;
  }

  protected function isValidOpenSwooleHookFlags(mixed $hookFlags): bool
  {
    if ($hookFlags === null || is_int($hookFlags) || is_bool($hookFlags)) {
      return true;
    }

    if (is_string($hookFlags)) {
      return trim($hookFlags) !== '';
    }

    if (!is_array($hookFlags)) {
      return false;
    }

    foreach ($hookFlags as $flag) {
      if (!is_scalar($flag) || trim((string) $flag) === '') {
        return false;
      }
    }

    return true;
  }

  protected function buildServeCommand(
    string $runtime,
    string $uri,
    string $workingDirectory,
    string $host,
    int $port,
    string $documentRoot,
    string $router,
    string $bootstrap,
    bool $https = false,
    ?string $certPath = null,
    ?string $keyPath = null,
  ): string
  {
    $environmentPrefix = $this->buildRuntimeEnvironmentPrefix($runtime, $host, $port, $workingDirectory);

    if ($runtime === 'php') {
      $command = $environmentPrefix . ' php -S ' . escapeshellarg($uri)
        . ' -t ' . escapeshellarg($documentRoot)
        . ' ' . escapeshellarg($router);

      if ($https && $certPath !== null && $keyPath !== null) {
        $command .= ' --cert ' . escapeshellarg($certPath) . ' --key ' . escapeshellarg($keyPath);
      }

      return $command;
    }

    return $environmentPrefix . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bootstrap);
  }

  protected function resolveDocumentRoot(string $workingDirectory): ?string
  {
    $expected = Path::join($workingDirectory, 'public');
    $resolved = realpath($expected);

    return $resolved !== false && is_dir($resolved) && Path::normalize($resolved) === $expected
      ? $resolved
      : null;
  }

  protected function buildRuntimeEnvironmentPrefix(string $runtime, string $host, int $port, string $workingDirectory): string
  {
    $prefix = sprintf(
      'ASSEGAI_RUNTIME=%s ASSEGAI_HOST=%s ASSEGAI_PORT=%s ASSEGAI_WORKING_DIR=%s',
      escapeshellarg($runtime),
      escapeshellarg($host),
      escapeshellarg((string) $port),
      escapeshellarg($workingDirectory),
    );
    $prefix .= ' ' . WebComponentWatchContext::LAUNCH_ENV . '=' . ($this->webComponentStateDirectory === null ? '0' : '1');
    if ($this->webComponentStateDirectory !== null) {
      $prefix .= ' ' . WebComponentWatchContext::STATE_ENV . '=' . escapeshellarg($this->webComponentStateDirectory);
    }

    return $prefix;
  }


  protected function buildServeUri(string $host, int $port): string
  {
    return $this->normalizeServeHostForUri($host) . ':' . $port;
  }

  protected function normalizeServeHostForUri(string $host): string
  {
    $host = trim($host);

    if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
      return $host;
    }

    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
      return '[' . $host . ']';
    }

    return $host;
  }

  protected function isValidServeHost(string $host): bool
  {
    $host = trim($host);

    if ($host === '' || preg_match('/\s/', $host) === 1 || strpbrk($host, "\"'`;\$&|<>") !== false) {
      return false;
    }

    if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
      return true;
    }

    if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
      $ipv6 = substr($host, 1, -1);
      return $ipv6 !== '' && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
  }

  protected function exportApiDocsIfConfigured(string $root, OutputInterface $output): int
  {
    if (!$this->shouldAutoExportOpenApi()) {
      return Command::SUCCESS;
    }

    return $this->writeOpenApiExport($root, $this->resolveApiDocsExportPath($root), $output);
  }

  protected function shouldAutoExportOpenApi(): bool
  {
    return (bool) ($this->projectConfig?->get('apiDocs.exportOnServe', false) ?? false);
  }

  protected function resolveApiDocsExportPath(string $root): string
  {
    $configuredPath = trim((string) ($this->projectConfig?->get('apiDocs.exportPath', 'generated/openapi.json') ?? 'generated/openapi.json'));

    if ($configuredPath === '') {
      $configuredPath = 'generated/openapi.json';
    }

    if (str_starts_with($configuredPath, '/')) {
      return Path::normalize($configuredPath);
    }

    return Path::join($root, $configuredPath);
  }

  protected function writeOpenApiExport(string $root, string $outputFile, OutputInterface $output): int
  {
    try {
      $bridge = new WorkspaceApiBridge($root);
      $document = $bridge->generateOpenApiDocument();
      $directory = dirname($outputFile);

      if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Failed to create the OpenAPI export directory.');
      }

      $payload = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;

      if (false === file_put_contents($outputFile, $payload)) {
        throw new RuntimeException('Failed to write the OpenAPI export.');
      }

      $output->writeln('<info>CREATE</info> ' . $outputFile, OutputInterface::VERBOSITY_VERBOSE);

      return Command::SUCCESS;
    } catch (RuntimeException $exception) {
      $output->writeln('<error>' . $exception->getMessage() . '</error>');
      return Command::FAILURE;
    }
  }

  protected function resolveConsoleEntrypoint(): ?string
  {
    $candidates = [
      isset($_SERVER['argv'][0]) && is_string($_SERVER['argv'][0]) ? realpath($_SERVER['argv'][0]) : false,
      realpath(__DIR__ . '/../../bin/assegai'),
    ];

    foreach ($candidates as $candidate) {
      if ($candidate !== false && is_file($candidate)) {
        return $candidate;
      }
    }

    return null;
  }

  protected function getFormatterHelper(): FormatterHelper
  {
    try {
      /** @var FormatterHelper $formatter */
      $formatter = $this->getHelper('formatter');
      return $formatter;
    } catch (LogicException) {
      return new FormatterHelper();
    }
  }
}
