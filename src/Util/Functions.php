<?php

use Assegai\Console\Core\Database\Enumerations\DatabaseType;
use Assegai\Console\Core\SourceLayout;
use Assegai\Console\Core\Packages\RootModuleIntegrator;
use Assegai\Console\Prompts\CliPrompt;
use Assegai\Console\Util\Config\AppConfig;
use Assegai\Console\Util\Config\ProjectConfig;
use Assegai\Console\Util\Enumerations\ParameterKey;
use Assegai\Console\Util\Path;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use function Laravel\Prompts\select;

/**
 * Copies a directory recursively.
 *
 * @param string $source The source directory.
 * @param string $destination The destination directory.
 * @return bool True if the directory was copied successfully, false otherwise.
 */
function copy_directory(string $source, string $destination): bool
{
    $directory = dir($source);

    if (false === $directory) {
        return false;
    }

    if (!is_dir($destination)) {
        mkdir($destination, 0755, true);
    }

    while (false !== ($entry = $directory->read())) {
        if ($entry == '.' || $entry == '..') {
            continue;
        }
        if (is_dir($source . '/' . $entry)) {
            copy_directory($source . '/' . $entry, $destination . '/' . $entry);
            continue;
        }
        if (false === copy($source . '/' . $entry, $destination . '/' . $entry)) {
            return false;
        }
    }
    $directory->close();

    return true;
}

/**
 * Converts an array to a string.
 *
 * @param array<string, mixed> $array The array to convert.
 * @return false|string The string representation of the array.
 */
function array_to_string(array $array): false|string
{
    $output = json_encode($array, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    if (false === $output) {
        return false;
    }

    $output = str_replace('{', '[', $output);
    $output = str_replace('}', ']', $output);
    return str_replace('":', '" =>', $output);
}


/**
 * Locate the bounds of a top-level PHP array section inside a config file.
 *
 * @return array{int, int, int}|null
 */
function find_php_array_section_bounds(string $contents, string $sectionName): ?array
{
    $needle = "'" . $sectionName . "' =>";
    $sectionStart = strpos($contents, $needle);

    if ($sectionStart === false) {
        return null;
    }

    $arrayStart = strpos($contents, '[', $sectionStart);

    if ($arrayStart === false) {
        return null;
    }

    $depth = 0;
    $inSingleQuote = false;
    $inDoubleQuote = false;
    $escaped = false;
    $length = strlen($contents);

    for ($index = $arrayStart; $index < $length; $index++) {
        $character = $contents[$index];

        if ($escaped) {
            $escaped = false;
            continue;
        }

        if (($inSingleQuote || $inDoubleQuote) && $character === '\\') {
            $escaped = true;
            continue;
        }

        if (! $inDoubleQuote && $character === "'") {
            $inSingleQuote = ! $inSingleQuote;
            continue;
        }

        if (! $inSingleQuote && $character === '"') {
            $inDoubleQuote = ! $inDoubleQuote;
            continue;
        }

        if ($inSingleQuote || $inDoubleQuote) {
            continue;
        }

        if ($character === '[') {
            $depth++;
            continue;
        }

        if ($character === ']') {
            $depth--;

            if ($depth === 0) {
                return [$sectionStart, $arrayStart, $index];
            }
        }
    }

    return null;
}

/**
 * Insert or replace a top-level PHP array section while preserving the rest of the config source.
 *
 * @param array<string, mixed> $sectionValue
 */
function upsert_php_array_config_section(string $contents, string $sectionName, array $sectionValue): false|string
{
    $renderedArray = array_to_string($sectionValue);

    if ($renderedArray === false) {
        return false;
    }

    $replacement = "  '$sectionName' => $renderedArray";
    $replacement = preg_replace("/\n\]$/", "\n  ]", $replacement) ?? $replacement;
    $bounds = find_php_array_section_bounds($contents, $sectionName);

    if (is_array($bounds)) {
        [$sectionStart, , $sectionEnd] = $bounds;
        return substr_replace($contents, $replacement, $sectionStart, $sectionEnd - $sectionStart + 1);
    }

    $closing = strrpos($contents, '];');

    if ($closing === false) {
        return false;
    }

    $prefix = rtrim(substr($contents, 0, $closing));
    $separator = "\n";

    if ($prefix !== '' && ! str_ends_with($prefix, '[') && ! str_ends_with($prefix, ',')) {
        $separator = ",\n";
    }

    return substr_replace($contents, $separator . $replacement . ",\n", $closing, 0);
}

/**
 * Checks if a program is installed.
 *
 * @param string $programName The name of the program.
 * @return bool True if the program is installed, false otherwise.
 */
function is_installed(string $programName): bool
{
    $command = (PHP_OS_FAMILY === 'Windows') ? 'where' : 'which';
    $command = $command . ' ' . escapeshellarg($programName);
    return !empty(shell_exec($command));
}

if (!function_exists('format_bytes')) {
    /**
     * Formats bytes into a human-readable string.
     *
     * @param int $bytes The number of bytes.
     * @return string The formatted string.
     */
    function format_bytes(int $bytes): string
    {
        $units = ['bytes', 'kb', 'mb', 'gb', 'tb'];
        $unit = ' bytes';

        for ($exponent = 0; $exponent < count($units); $exponent++) {
            if ($bytes < 1024) {
                $unit = $units[$exponent];
                break;
            }
            $bytes /= 1024;
        }

        return round($bytes, 2) . " $unit";
    }
}

if (!function_exists('env')) {
    /**
     * Retrieve an environment value with an optional default.
     */
    function env(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $_ENV)) {
            return $_ENV[$key];
        }

        if (array_key_exists($key, $_SERVER)) {
            return $_SERVER[$key];
        }

        $value = getenv($key);

        return $value === false ? $default : $value;
    }
}

if (!function_exists('update_module_file')) {
    /**
     * Updates the module file.
     *
     * @param array{use?: ?string[], declarations?: ?string[], imports?: ?string[], controllers?: ?string[], providers?: ?string[], exports?: ?string[], config?: ?string[]} $data The data to update the module file with.
     * @param string $filename The name of the module file to update. Defaults to 'AppModule'.
     * @param OutputInterface|null $output The output instance to write status messages to.
     * @return int Returns a status code.
     */
    function update_module_file(array $data, string $filename = 'AppModule', ?OutputInterface $output = null): int
    {
        $output ??= new ConsoleOutput(formatter: new OutputFormatter());
        $workspace = getcwd() ?: '';
        $layout = SourceLayout::load($workspace);
        if ($filename === 'AppModule') {
            $filename = RootModuleIntegrator::resolveRootModuleFilename($workspace) ?? $filename;
        }
        $relativeFilename = $filename;
        $filename = $layout->findSourceFile($filename);

        if ($filename === null) {
            $output->writeln("<error>Module $relativeFilename does not exist in the authored source tree.</error>");
            return Command::FAILURE;
        }

        # Read the file
        $contents = file_get_contents($filename) ?: throw new RuntimeException("Failed to read file $filename.");
        $originalBytes = strlen($contents);

        $contents = append_module_use_statements($contents, $data['use'] ?? []);

        $moduleAttributePattern = '/#\[Module\((?<body>[\s\S]*?)\)\]/';
        $moduleMatches = [];

        if (preg_match($moduleAttributePattern, $contents, $moduleMatches, PREG_OFFSET_CAPTURE) !== 1) {
            $output->writeln("<error>Failed to parse the Module attribute in $filename.</error>");
            return Command::FAILURE;
        }

        $moduleBody = $moduleMatches['body'][0];

        $modulePropertyNames = ['declarations', 'imports', 'controllers', 'providers', 'exports', 'config'];

        foreach ($modulePropertyNames as $propertyName) {
            if (!array_key_exists($propertyName, $data) || empty($data[$propertyName])) {
                continue;
            }

            $moduleBody = update_module_attribute_property(
                $moduleBody,
                $propertyName,
                $data[$propertyName] ?? [],
                $contents
            );
        }

        $contents = substr_replace(
            $contents,
            $moduleBody,
            $moduleMatches['body'][1],
            strlen($moduleMatches['body'][0])
        );

        # Write the file
        $bytes = file_put_contents($filename, $contents) ?: throw new RuntimeException("Failed to write file $filename.");

        $bytes = format_bytes(abs($bytes - $originalBytes));
        $relativeFilename = substr($filename, strlen($layout->sourceDirectory) + 1);

        if ((int)$bytes > 0) {
            $output->writeln("<fg=bright-blue>UPDATE</> $relativeFilename ($bytes)");
        }
        return Command::SUCCESS;
    }
}

if (!function_exists('append_module_use_statements')) {
    /**
     * Appends missing use statements while preserving the file's newline style.
     *
     * @param string[] $imports
     */
    function append_module_use_statements(string $contents, array $imports): string
    {
        $imports = array_values(array_filter($imports, fn(string $import): bool => $import !== ''));

        if (empty($imports)) {
            return $contents;
        }

        $missingImports = [];

        foreach ($imports as $import) {
            if (!str_contains($contents, "use $import;")) {
                $missingImports[] = $import;
            }
        }

        if (empty($missingImports)) {
            return $contents;
        }

        $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $renderedImports = implode($newline, array_map(
            fn(string $import): string => "use $import;",
            $missingImports
        ));

        $useMatches = [];
        if (false !== preg_match_all('/^use\s+[^;]+;$/m', $contents, $useMatches, PREG_OFFSET_CAPTURE) && !empty($useMatches[0])) {
            $lastUse = end($useMatches[0]);

            if ($lastUse !== false) {
                return substr_replace(
                    $contents,
                    $newline . $renderedImports,
                    $lastUse[1] + strlen($lastUse[0]),
                    0
                );
            }
        }

        $namespaceMatch = [];
        if (preg_match('/^namespace\s+[^;]+;$/m', $contents, $namespaceMatch, PREG_OFFSET_CAPTURE) === 1) {
            return substr_replace(
                $contents,
                $newline . $renderedImports,
                $namespaceMatch[0][1] + strlen($namespaceMatch[0][0]),
                0
            );
        }

        return $renderedImports . $newline . $contents;
    }
}

if (!function_exists('update_module_attribute_property')) {
    /**
     * Updates or inserts a Module attribute property while preserving its formatting.
     *
     * @param string[] $newEntries
     */
    function update_module_attribute_property(
        string $moduleBody,
        string $propertyName,
        array  $newEntries,
        string $context
    ): string
    {
        $newEntries = array_values(array_filter($newEntries, fn(string $entry): bool => $entry !== ''));

        if (empty($newEntries)) {
            return $moduleBody;
        }

        $pattern = '/(?P<indent>^[ \t]*)' . preg_quote($propertyName, '/') . '(?P<afterName>\s*:\s*)\[(?P<body>.*?)\](?P<comma>,?)/ms';
        $matches = [];

        if (preg_match($pattern, $moduleBody, $matches, PREG_OFFSET_CAPTURE) === 1) {
            $existingEntries = parse_module_attribute_entries($matches['body'][0]);
            $updatedEntries = $existingEntries;

            foreach ($newEntries as $entry) {
                if (!in_array($entry, $updatedEntries, true)) {
                    $updatedEntries[] = $entry;
                }
            }

            if ($updatedEntries === $existingEntries) {
                return $moduleBody;
            }

            $replacement = render_module_attribute_property(
                $propertyName,
                $matches['indent'][0],
                $matches['afterName'][0],
                $updatedEntries,
                $matches['comma'][0],
                $matches['body'][0],
                $context
            );

            return substr_replace(
                $moduleBody,
                $replacement,
                $matches[0][1],
                strlen($matches[0][0])
            );
        }

        return insert_module_attribute_property($moduleBody, $propertyName, $newEntries, $context);
    }
}

if (!function_exists('insert_module_attribute_property')) {
    /**
     * Inserts a missing Module attribute property using the module's existing style.
     *
     * @param string[] $entries
     */
    function insert_module_attribute_property(
        string $moduleBody,
        string $propertyName,
        array  $entries,
        string $context
    ): string
    {
        $entries = array_values(array_filter($entries, fn(string $entry): bool => $entry !== ''));

        if (empty($entries)) {
            return $moduleBody;
        }

        $newline = str_contains($context, "\r\n") ? "\r\n" : "\n";
        $format = detect_module_property_format($moduleBody, $context);
        $property = render_module_attribute_property(
            $propertyName,
            $format['indent'],
            $format['after_name'],
            $entries,
            $format['trailing_comma'],
            $format['sample_body'],
            $context
        );

        $trimmedBody = rtrim($moduleBody);
        $trailingWhitespace = substr($moduleBody, strlen($trimmedBody));

        if ($trimmedBody === '') {
            $leadingBreak = '';
            if (preg_match('/^\R/', $moduleBody, $leadingBreakMatch) === 1) {
                $leadingBreak = $leadingBreakMatch[0];
                $trailingWhitespace = substr($moduleBody, strlen($leadingBreak));
            }

            return $leadingBreak . $property . $trailingWhitespace;
        }

        if (!str_ends_with($trimmedBody, ',')) {
            $trimmedBody .= ',';
        }

        return $trimmedBody . $newline . $property . $trailingWhitespace;
    }
}

if (!function_exists('render_module_attribute_property')) {
    /**
     * Renders a Module attribute property using an existing property's layout as the sample.
     *
     * @param string[] $entries
     */
    function render_module_attribute_property(
        string $propertyName,
        string $indent,
        string $afterName,
        array  $entries,
        string $trailingComma,
        string $sampleBody,
        string $context
    ): string
    {
        $newline = str_contains($context, "\r\n") ? "\r\n" : "\n";

        if (str_contains($sampleBody, "\n") || str_contains($sampleBody, "\r")) {
            $entryIndent = detect_module_array_entry_indent($sampleBody, $indent, $context);
            $renderedEntries = implode($newline, array_map(
                fn(string $entry): string => $entryIndent . $entry . ',',
                $entries
            ));
            $body = $newline . $renderedEntries . $newline . $indent;

            return $indent . $propertyName . $afterName . '[' . $body . ']' . $trailingComma;
        }

        $leadingWhitespace = '';
        if (preg_match('/^\s*/', $sampleBody, $leadingWhitespaceMatch) === 1) {
            $leadingWhitespace = $leadingWhitespaceMatch[0];
        }

        $trailingWhitespace = '';
        if (preg_match('/\s*$/', $sampleBody, $trailingWhitespaceMatch) === 1) {
            $trailingWhitespace = $trailingWhitespaceMatch[0];
        }

        $separator = ', ';
        if (preg_match('/,(?<spacing>\s*)/', $sampleBody, $separatorMatch) === 1) {
            $separator = ',' . $separatorMatch['spacing'];
        } elseif (str_contains($sampleBody, ',')) {
            $separator = ',';
        }

        $body = $leadingWhitespace . implode($separator, $entries) . $trailingWhitespace;

        return $indent . $propertyName . $afterName . '[' . $body . ']' . $trailingComma;
    }
}

if (!function_exists('parse_module_attribute_entries')) {
    /**
     * @return string[]
     */
    function parse_module_attribute_entries(string $body): array
    {
        $trimmedBody = trim($body);

        if ($trimmedBody === '') {
            return [];
        }

        $entries = array_map('trim', explode(',', $trimmedBody));

        return array_values(array_filter($entries, fn(string $entry): bool => $entry !== ''));
    }
}

if (!function_exists('detect_module_property_format')) {
    /**
     * @return array{indent: string, after_name: string, sample_body: string, trailing_comma: string}
     */
    function detect_module_property_format(string $moduleBody, string $context): array
    {
        $matches = [];
        $pattern = '/(?P<indent>^[ \t]*)(?:declarations|imports|controllers|providers|exports|config)(?P<after_name>\s*:\s*)\[(?P<body>.*?)\](?P<comma>,?)/ms';

        if (preg_match($pattern, $moduleBody, $matches) === 1) {
            $trimmedModuleBody = rtrim($moduleBody);

            return [
                'indent' => $matches['indent'],
                'after_name' => $matches['after_name'],
                'sample_body' => $matches['body'],
                'trailing_comma' => str_ends_with($trimmedModuleBody, ',') ? ',' : '',
            ];
        }

        return [
            'indent' => detect_indent_unit($context),
            'after_name' => ': ',
            'sample_body' => '',
            'trailing_comma' => '',
        ];
    }
}

if (!function_exists('detect_module_array_entry_indent')) {
    /**
     * Detect the indentation used for array entries inside a Module property.
     */
    function detect_module_array_entry_indent(string $sampleBody, string $propertyIndent, string $context): string
    {
        $matches = [];

        if (preg_match('/\R([ \t]*)\S/', $sampleBody, $matches) === 1) {
            return $matches[1];
        }

        return $propertyIndent . detect_indent_unit($context, $propertyIndent);
    }
}

if (!function_exists('detect_indent_unit')) {
    /**
     * Detect the prevailing indentation unit in a document.
     */
    function detect_indent_unit(string $context, string $referenceIndent = ''): string
    {
        if ($referenceIndent !== '') {
            if (str_starts_with($referenceIndent, "\t")) {
                return "\t";
            }

            if (str_starts_with($referenceIndent, ' ')) {
                return str_repeat(' ', max(1, greatest_common_divisor(strlen($referenceIndent), 8)));
            }
        }

        $matches = [];

        if (false === preg_match_all('/^(?<indent>[ \t]+)\S/m', $context, $matches) || empty($matches['indent'])) {
            return '  ';
        }

        foreach ($matches['indent'] as $indent) {
            if (str_starts_with($indent, "\t")) {
                return "\t";
            }
        }

        $lengths = array_values(array_unique(array_map('strlen', $matches['indent'])));

        $unitLength = (int) array_shift($lengths);

        foreach ($lengths as $length) {
            $unitLength = greatest_common_divisor($unitLength, $length);
        }

        return str_repeat(' ', max(1, $unitLength));
    }
}

if (!function_exists('greatest_common_divisor')) {
    /**
     * Calculates the greatest common divisor between two integers.
     */
    function greatest_common_divisor(int $left, int $right): int
    {
        while ($right !== 0) {
            $remainder = $left % $right;
            $left = $right;
            $right = $remainder;
        }

        return abs($left);
    }
}

if (!function_exists('get_input_datasource_name')) {
    function get_input_datasource_name(InputInterface $input, string $optionName = 'database_name'): string
    {
        $dataSourceName = null;

        if ($input->hasArgument($optionName)) {
            $dataSourceName = $input->getArgument($optionName);
        }

        if ($input->hasOption($optionName)) {
            $dataSourceName = $input->getOption($optionName);
        }

        return is_string($dataSourceName) ? trim($dataSourceName) : '';
    }
}

if (!function_exists('get_project_database_configurations')) {
    /**
     * @return array<string, array<string, mixed>>
     */
    function get_project_database_configurations(): array
    {
        $workingDirectory = Path::getProjectRootPath() ?: Path::getWorkingDirectory() ?: '';
        $configFilenames = ['secure.php', 'local.php', 'dev.php', 'default.php'];
        $configPath = null;

        foreach ($configFilenames as $configFilename) {
            $filename = Path::join($workingDirectory, 'config', $configFilename);

            if (file_exists($filename)) {
                $configPath = $filename;
                break;
            }
        }

        if (! is_string($configPath)) {
            return [];
        }

        $config = require $configPath;

        if (! is_array($config)) {
            return [];
        }

        $databases = $config['databases'] ?? [];

        return is_array($databases) ? $databases : [];
    }
}

if (!function_exists('get_configured_datasource_type')) {
    function get_configured_datasource_type(string $dataSourceName): string|false
    {
        if ($dataSourceName === '') {
            return false;
        }

        $matches = [];
        $databases = get_project_database_configurations();

        foreach (DatabaseType::toArray() as $databaseType) {
            $configuredDatabases = $databases[$databaseType] ?? null;

            if (is_array($configuredDatabases) && array_key_exists($dataSourceName, $configuredDatabases)) {
                $matches[] = $databaseType;
            }
        }

        return count($matches) === 1 ? $matches[0] : false;
    }
}

if (!function_exists('has_configured_datasource')) {
    function has_configured_datasource(string $datasourceType, string $dataSourceName): bool
    {
        if ($datasourceType === '' || $dataSourceName === '') {
            return false;
        }

        $databases = get_project_database_configurations();
        $configuredDatabases = $databases[$datasourceType] ?? null;

        return is_array($configuredDatabases) && array_key_exists($dataSourceName, $configuredDatabases);
    }
}

if (!function_exists('get_datasource_option')) {
    function get_datasource_option(InputInterface $input, string $optionName): mixed
    {
        return $input->hasOption($optionName) ? $input->getOption($optionName) : null;
    }
}

if (!function_exists('build_datasource_config')) {
    /**
     * @return array<string, mixed>|false
     */
    function build_datasource_config(
        InputInterface $input,
        OutputInterface $output,
        string $datasourceType,
        string $dataSourceName,
        bool $promptForSqliteStorage = true
    ): array|false
    {
        $prompts = new CliPrompt($input, $output);

        if ($datasourceType === DatabaseType::SQLITE->value) {
            $path = Path::join('.data', "$dataSourceName.sq3");

            if ($promptForSqliteStorage) {
                $storageType = $prompts->select('How do you want to store your data?', [
                    'on-disk' => 'on-disk',
                    'in-memory' => 'in-memory',
                    'in-memory (persistent)' => 'in-memory (persistent)',
                ], 'on-disk');

                $path = match ((string) $storageType) {
                    'in-memory' => ':memory:',
                    'in-memory (persistent)' => 'file::memory:?cache=shared',
                    default => $path,
                };
            }

            return ['path' => $path];
        }

        $defaultHost = match ($datasourceType) {
            DatabaseType::MYSQL->value => DEFAULT_MYSQL_HOST,
            DatabaseType::MARIADB->value => DEFAULT_MARIADB_HOST,
            DatabaseType::POSTGRESQL->value => DEFAULT_POSTGRES_HOST,
            DatabaseType::MSSQL->value => DEFAULT_MSSQL_HOST,
            default => '',
        };
        $defaultPort = match ($datasourceType) {
            DatabaseType::MYSQL->value => DEFAULT_MYSQL_PORT,
            DatabaseType::MARIADB->value => DEFAULT_MARIADB_PORT,
            DatabaseType::POSTGRESQL->value => DEFAULT_POSTGRES_PORT,
            DatabaseType::MSSQL->value => DEFAULT_MSSQL_PORT,
            default => 0,
        };
        $defaultUser = match ($datasourceType) {
            DatabaseType::MYSQL->value => DEFAULT_MYSQL_USER,
            DatabaseType::MARIADB->value => DEFAULT_MARIADB_USER,
            DatabaseType::POSTGRESQL->value => DEFAULT_POSTGRES_USER,
            DatabaseType::MSSQL->value => DEFAULT_MSSQL_USER,
            default => '',
        };

        if ($defaultHost === '' || $defaultPort === 0 || $defaultUser === '') {
            return false;
        }

        $host = get_datasource_option($input, 'host');
        $port = get_datasource_option($input, 'port');
        $user = get_datasource_option($input, 'user');
        $password = get_datasource_option($input, 'password');

        if (! is_scalar($host) || (string) $host === '') {
            $host = $prompts->text('Host', $defaultHost);
        }

        if (! is_scalar($port) || (string) $port === '') {
            $port = $prompts->text('Port', (string) $defaultPort);
        }

        if (! is_scalar($user) || (string) $user === '') {
            $user = $prompts->text('User', $defaultUser);
        }

        if (! is_scalar($password) && $password !== null) {
            $password = null;
        }

        if ($password === null || $password === false) {
            $password = $prompts->password('Password');
        }

        return [
            'host' => (string) $host,
            'port' => (int) $port,
            'user' => (string) $user,
            'password' => (string) $password,
        ];
    }
}

if (!function_exists('configure_datasource')) {
    function configure_datasource(
        InputInterface $input,
        OutputInterface $output,
        string $datasourceType,
        string $dataSourceName,
        ?string $projectPath = null,
        bool $promptForSqliteStorage = true
    ): int
    {
        if (! DatabaseType::isValid($datasourceType) || $dataSourceName === '') {
            $output->writeln('<error>Invalid database configuration.</error>');
            return Command::FAILURE;
        }

        $databaseConfig = build_datasource_config($input, $output, $datasourceType, $dataSourceName, $promptForSqliteStorage);

        if ($databaseConfig === false) {
            $output->writeln('<error>Failed to build database configuration.</error>');
            return Command::FAILURE;
        }

        $projectPath ??= Path::getProjectRootPath() ?: Path::getWorkingDirectory() ?: '';
        $projectConfig = new ProjectConfig($input, $output);

        $bytes = $projectConfig->updateDatabaseConfig([
            'databases' => [
                $datasourceType => [
                    $dataSourceName => $databaseConfig,
                ],
            ],
        ], $projectPath);

        if ($bytes === false) {
            $output->writeln('<error>Failed to save database configuration.</error>');
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}

if (!function_exists('get_datasource_type')) {
    function get_datasource_type(
        InputInterface $input,
        OutputInterface $output,
        string $optionName = 'database_type',
        string $databaseNameOption = 'database_name'
    ): string|false
    {
        foreach (DatabaseType::toArray() as $databaseType) {
            if ($input->hasOption($databaseType) && $input->getOption($databaseType)) {
                return $databaseType;
            }
        }

        if ($input->hasOption($optionName)) {
            $optionValue = $input->getOption($optionName);

            if (is_string($optionValue) && $optionValue !== '') {
                return $optionValue;
            }
        }

        $configuredType = get_configured_datasource_type(get_input_datasource_name($input, $databaseNameOption));

        if ($configuredType) {
            return $configuredType;
        }

        $prompts = new CliPrompt($input, $output);
        $selectedType = $prompts->select("Which type of data source do you want to use?", DatabaseType::toArray());

        return is_string($selectedType) ? $selectedType : false;
    }
}

if (!function_exists('qualify_datasource_name')) {
    function qualify_datasource_name(string $datasourceType, string $dataSourceName): string
    {
        if (preg_match('/^[a-z0-9_]+:.+$/i', $dataSourceName)) {
            return $dataSourceName;
        }

        $normalizedType = match ($datasourceType) {
            'postgres', 'postgresql' => DatabaseType::POSTGRESQL->value,
            'maria', 'mariadb' => DatabaseType::MARIADB->value,
            'sqlserver', 'sqlsrv', 'mssql' => DatabaseType::MSSQL->value,
            default => $datasourceType,
        };

        return sprintf('%s:%s', $normalizedType, $dataSourceName);
    }
}

if (!function_exists('get_datasource_name')) {
    function get_datasource_name(InputInterface $input, OutputInterface $output, string $datasourceType, string $optionName = ParameterKey::DB_NAME->value): string|false
    {
        $appConfig = new AppConfig($input, $output);

        if ($appConfig->load() !== Command::SUCCESS) {
            $output->writeln('<error>Failed to load the configuration file</error>');
            return false;
        }

        /** @var array<string, array<string, mixed>> $dataSources */
        $dataSources = $appConfig->get("databases.$datasourceType", []);
        $dataSourceChoices = array_keys($dataSources);

        if (!$dataSourceChoices) {
            $output->writeln("<error>No $datasourceType databases found</error>");
            return false;
        }

        $dataSourceName = '';

        if ($input->hasArgument($optionName)) {
            $dataSourceName = $input->getArgument($optionName);
        };

        if ($input->hasOption($optionName)) {
            $dataSourceName = $input->getOption($optionName);
        }

        if (!$dataSourceName) {
            $dataSourceName = select("Which $datasourceType data source do you want to use? ", $dataSourceChoices);
        }

        if (!$dataSourceName) {
            $output->writeln("<error>Invalid database name</error>\n");
            return false;
        }

        return $dataSourceName;
    }
}
