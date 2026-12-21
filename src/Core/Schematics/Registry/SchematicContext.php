<?php

namespace Assegai\Console\Core\Schematics\Registry;

use Assegai\Console\Core\SourceLayout;
use Assegai\Console\Util\Path;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class SchematicContext
{
  private string $requestedName;
  private string $baseName;
  private string $subdirectory;
  private string $workspace;
  private string $baseNamespace;
  private string $sourceRoot;
  private bool $flat;
  public private(set) SourceLayout $sourceLayout;

  public function __construct(
    public readonly InputInterface $input,
    public readonly OutputInterface $output,
    public readonly SchematicDefinition $definition,
    string $directory,
    ?string $requestedName = null,
  )
  {
    $this->workspace = Path::normalize($directory);
    $this->requestedName = trim(str_replace('\\', '/', (string) ($requestedName ?? '')), '/');
    if ($this->requestedName !== '') {
      SourceLayout::validateRelativePath($this->requestedName);
    }
    $this->baseName = $this->requestedName === '' ? '' : basename($this->requestedName);

    $language = $this->getOption('language');
    if ($language !== null && !is_string($language)) {
      throw new \RuntimeException('The source language must be php or ppphp.');
    }
    $this->sourceLayout = SourceLayout::load($this->workspace, $language);
    $this->baseNamespace = $this->sourceLayout->namespace;
    $this->sourceRoot = $this->sourceLayout->sourceRoot;
    $this->subdirectory = $this->resolveSubdirectory();
    $this->flat = (bool) $this->getOption('flat', false);
  }

  public function getWorkspace(): string
  {
    return $this->workspace;
  }

  public function getRequestedName(): string
  {
    return $this->requestedName;
  }

  public function getBaseName(): string
  {
    return $this->baseName;
  }

  public function getSubdirectory(): string
  {
    return $this->subdirectory;
  }

  public function getBaseNamespace(): string
  {
    return $this->baseNamespace;
  }

  public function getSourceRoot(): string
  {
    return $this->sourceRoot;
  }

  public function isFlat(): bool
  {
    return $this->flat;
  }

  public function getArgument(string $name, mixed $default = null): mixed
  {
    if (! $this->input->hasArgument($name)) {
      return $default;
    }

    $value = $this->input->getArgument($name);

    return $value === null ? $default : $value;
  }

  public function getOption(string $name, mixed $default = null): mixed
  {
    if (! $this->input->hasOption($name)) {
      return $default;
    }

    $value = $this->input->getOption($name);

    return $value === null ? $default : $value;
  }

  /**
   * @return array<string, mixed>
   */
  public function getArgumentValues(): array
  {
    $values = [];

    foreach ($this->definition->arguments as $argument) {
      $values[$argument->name] = $this->getArgument($argument->name, $argument->default);
    }

    return $values;
  }

  /**
   * @return array<string, mixed>
   */
  public function getOptionValues(): array
  {
    $values = [];

    foreach ($this->definition->options as $option) {
      $values[$option->name] = $this->getOption($option->name, $option->default);
    }

    return $values;
  }

  /**
   * @return array<string, string>
   */
  public function getTemplateVariables(): array
  {
    return SchematicTemplateVariables::build(
      $this->getEffectiveRequestedName(),
      $this->baseNamespace,
      $this->sourceRoot,
      $this->getArgumentValues(),
      $this->getOptionValues(),
    ) + [
      '__LANGUAGE__' => $this->sourceLayout->language->value,
      '__SOURCE_EXTENSION__' => $this->sourceLayout->language->getExtension(),
    ];
  }

  private function resolveSubdirectory(): string
  {
    $pathOption = str_replace('\\', '/', (string) $this->getOption('path', ''));

    if ($pathOption !== '' && $pathOption !== '.') {
      SourceLayout::validateRelativePath($pathOption);
      return $this->normalizeOutputPath($pathOption);
    }

    $subdirectory = dirname($this->requestedName);

    if ($subdirectory === '.' || $subdirectory === DIRECTORY_SEPARATOR) {
      return '';
    }

    return trim(str_replace('\\', '/', $subdirectory), '/');
  }

  private function normalizeOutputPath(string $path): string
  {
    $path = trim(str_replace('\\', '/', $path), '/');

    if ($path === '' || $path === '.') {
      return '';
    }

    $sourceRoot = trim(str_replace('\\', '/', $this->sourceRoot), '/');

    if ($path === $sourceRoot) {
      return '';
    }

    if (str_starts_with($path, $sourceRoot . '/')) {
      return substr($path, strlen($sourceRoot) + 1);
    }

    return $path;
  }

  private function getEffectiveRequestedName(): string
  {
    if ($this->baseName === '') {
      return '';
    }

    $segments = [];

    if ($this->subdirectory !== '') {
      $segments[] = $this->subdirectory;
    }

    $segments[] = $this->baseName;

    return implode('/', $segments);
  }
}
