<?php

namespace Assegai\Console\Util;

use Atatusoft\Plural\Plural;
use Stringable;

/**
 * Represents a text.
 *
 * @package Assegai\Console\Util
 */
class Text implements Stringable
{
  /**
   * Text constructor.
   *
   * @param string $value The text value.
   */
  public function __construct(protected string $value)
  {
    Plural::loadLanguage('en');
  }

  /**
   * Returns the length of the text.
   *
   * @return int The length of the text.
   */
  public function getLength(): int
  {
    return $this->length();
  }

  /**
   * Returns the length of the text.
   *
   * @return int The length of the text.
   * @deprecated Use getLength(). Scheduled for removal in 0.13.0.
   */
  public function length(): int
  {
    return strlen($this->value);
  }

  /**
   * Returns the character at the specified index.
   *
   * @param int $index The index of the character.
   * @return string|null The character at the specified index.
   */
  public function getCharacterAt(int $index): ?string
  {
    return $this->charAt($index);
  }

  /**
   * Returns the character at the specified index.
   *
   * @param int $index The index of the character.
   * @return string|null The character at the specified index.
   * @deprecated Use getCharacterAt(). Scheduled for removal in 0.13.0.
   */
  public function charAt(int $index): ?string
  {
    return $this->value[$index] ?? null;
  }

  /**
   * Returns the substring of the text.
   *
   * @param Text|string $text The text to get the substring from.
   * @param int $offset The offset. Default is 0.
   * @param int|null $length The length. Default is null.
   * @return string
   */
  public function extractSubstring(Text|string $text, int $offset = 0, ?int $length = null): string
  {
    return $this->substring($text, $offset, $length);
  }

  /**
   * Returns the substring of the text.
   *
   * @param Text|string $text The text to get the substring from.
   * @param int $offset The offset. Default is 0.
   * @param int|null $length The length. Default is null.
   * @return string
   * @deprecated Use extractSubstring(). Scheduled for removal in 0.13.0.
   */
  public function substring(Text|string $text, int $offset = 0, ?int $length = null): string
  {
    return substr($this->value, $offset, $length);
  }

  /**
   * Compares this text to another text.
   *
   * @param Text|string $text The text to compare to.
   * @param bool $ignoreCase Whether to ignore the case.
   * @return int
   */
  public function compareTo(Text|string $text, bool $ignoreCase = false): int
  {
    if ($ignoreCase)
    {
      return strtolower($this->value) <=> strtolower(strval($text));
    }

    return $this->value <=> strval($text);
  }

  /**
   * Checks if the text is equal to another text.
   *
   * @param Text|string $text The text to compare to.
   * @return bool True if the text is equal to the other text, false otherwise.
   */
  public function equals(Text|string $text): bool
  {
    return $this->compareTo($text) === 0;
  }

  /**
   * Concatenates the text with another text.
   *
   * @param Text|string $text The text to concatenate.
   * @return Text The concatenated text.
   */
  public function concat(Text|string $text): Text
  {
    $this->value .= $text;

    return $this;
  }

  /**
   * Checks if the text is empty.
   *
   * @param Text|string $text The text to check.
   * @return bool True if the text is empty, false otherwise.
   */
  public function contains(Text|string $text): bool
  {
    return str_contains($this->value, $text);
  }

  /**
   * Finds the index of the given text.
   *
   * @param Text|string $text The text to find.
   * @param int $offset The offset. Default is 0.
   * @return false|int The index of the text, or false if not found.
   */
  public function findFirstIndexOf(Text|string $text, int $offset = 0): false|int
  {
    return $this->indexOf($text, $offset);
  }

  /**
   * Finds the index of the given text.
   *
   * @param Text|string $text The text to find.
   * @param int $offset The offset. Default is 0.
   * @return false|int The index of the text, or false if not found.
   * @deprecated Use findFirstIndexOf(). Scheduled for removal in 0.13.0.
   */
  public function indexOf(Text|string $text, int $offset = 0): false|int
  {
    return strpos($this->value, $text, $offset);
  }

  /**
   * Finds the last index of the given text.
   *
   * @param Text|string $text The text to find.
   * @param int $offset The offset. Default is 0.
   * @return false|int The last index of the text. False if not found.
   */
  public function findLastIndexOf(Text|string $text, int $offset = 0): false|int
  {
    return $this->lastIndexOf($text, $offset);
  }

  /**
   * Finds the last index of the given text.
   *
   * @param Text|string $text The text to find.
   * @param int $offset The offset. Default is 0.
   * @return false|int The last index of the text. False if not found.
   * @deprecated Use findLastIndexOf(). Scheduled for removal in 0.13.0.
   */
  public function lastIndexOf(Text|string $text, int $offset = 0): false|int
  {
    return strripos($this->value, $text, $offset);
  }

  /**
   * Determines whether the text is empty.
   *
   * @return bool True if the text is empty, false otherwise.
   */
  public function isEmpty(): bool
  {
    return empty($this->value);
  }

  /**
   * Determines whether the text is blank. A text is considered blank if it is empty or contains only
   * whitespace characters.
   *
   * @return bool True if the text is blank, false otherwise.
   */
  public function isBlank(): bool
  {
    return ($this->isEmpty() || preg_match('/^\s+$/', $this->value) > 0);
  }

  /**
   * Converts a camel case string to snake case.
   *
   * @param string $input The camel case string.
   * @return string The snake case string.
   */
  public static function convertCamelCaseToSnakeCase(string $input): string
  {
    return static::camelCaseToSnakeCase($input);
  }

  /**
   * Converts a camel case string to snake case.
   *
   * @param string $input The camel case string.
   * @return string The snake case string.
   * @deprecated Use convertCamelCaseToSnakeCase(). Scheduled for removal in 0.13.0.
   */
  public static function camelCaseToSnakeCase(string $input): string
  {
    $length = strlen($input);
    $word = '';
    $tokens = [];

    for ($x = 0; $x < $length; $x++)
    {
      $ch = substr($input, $x, 1);

      if (ctype_upper($ch))
      {
        $tokens[] = $word;
        $word = '';
      }

      $word .= $ch;
    }

    $tokens[] = $word;
    $output = implode('_', $tokens);

    return strtolower($output);
  }

  /**
   * Converts a snake case string to camel case.
   *
   * @param string $input The snake case string.
   * @return string The camel case string.
   */
  public static function convertSnakeCaseToCamelCase(string $input): string
  {
    return static::snakeCaseToCamelCase($input);
  }

  /**
   * Converts a snake case string to camel case.
   *
   * @param string $input The snake case string.
   * @return string The camel case string.
   * @deprecated Use convertSnakeCaseToCamelCase(). Scheduled for removal in 0.13.0.
   */
  public static function snakeCaseToCamelCase(string $input): string
  {
    $replacement = str_replace('_', ' ', $input);
    $buffer = ucwords($replacement);
    $output = str_replace(' ', '', $buffer);

    return lcfirst($output);
  }

  /**
   * Converts a camel case string to snake case.
   *
   * @param string $input The camel case string.
   * @return string The snake case string.
   */
  public static function convertPascalCaseToSnakeCase(string $input): string
  {
    return static::pascalCaseToSnakeCase($input);
  }

  /**
   * Converts a camel case string to snake case.
   *
   * @param string $input The camel case string.
   * @return string The snake case string.
   * @deprecated Use convertPascalCaseToSnakeCase(). Scheduled for removal in 0.13.0.
   */
  public static function pascalCaseToSnakeCase(string $input): string
  {
    $output = self::convertPascalCaseToCamelCase(input: $input);

    return self::convertCamelCaseToSnakeCase(input: $output);
  }

  /**
   * Converts a snake case string to pascal case.
   *
   * @param string $input The snake case string.
   * @return string The pascal case string.
   */
  public static function convertSnakeCaseToPascalCase(string $input): string
  {
    return static::snakeCaseToPascalCase($input);
  }

  /**
   * Converts a snake case string to pascal case.
   *
   * @param string $input The snake case string.
   * @return string The pascal case string.
   * @deprecated Use convertSnakeCaseToPascalCase(). Scheduled for removal in 0.13.0.
   */
  public static function snakeCaseToPascalCase(string $input): string
  {
    $tokens = explode('_', $input);

    $output = array_map(function ($token) {
      return strtoupper(substr($token, 0, 1)) . strtolower(substr($token, 1));
    }, $tokens);

    return implode($output);
  }

  /**
   * Converts a camel case string to pascal case.
   *
   * @param string $input The camel case string.
   * @return string The pascal case string.
   */
  public static function convertPascalCaseToCamelCase(string $input): string
  {
    return static::pascalCaseToCamelCase($input);
  }

  /**
   * Converts a camel case string to pascal case.
   *
   * @param string $input The camel case string.
   * @return string The pascal case string.
   * @deprecated Use convertPascalCaseToCamelCase(). Scheduled for removal in 0.13.0.
   */
  public static function pascalCaseToCamelCase(string $input): string
  {
    return lcfirst($input);
  }

  /**
   * Converts a pascal case string to snake case.
   *
   * @param string $input The pascal case string.
   * @return string The snake case string.
   */
  public static function convertCamelCaseToPascalCase(string $input): string
  {
    return static::camelCaseToPascalCase($input);
  }

  /**
   * Converts a pascal case string to snake case.
   *
   * @param string $input The pascal case string.
   * @return string The snake case string.
   * @deprecated Use convertCamelCaseToPascalCase(). Scheduled for removal in 0.13.0.
   */
  public static function camelCaseToPascalCase(string $input): string
  {
    return ucfirst($input);
  }

  /**
   * Converts a camel case string to kebab case.
   *
   * @param string $input The camel case string.
   * @return string The kebab case string.
   */
  public static function convertKebabToSnakeCase(string $input): string
  {
    return static::kebabToSnakeCase($input);
  }

  /**
   * Converts a camel case string to kebab case.
   *
   * @param string $input The camel case string.
   * @return string The kebab case string.
   * @deprecated Use convertKebabToSnakeCase(). Scheduled for removal in 0.13.0.
   */
  public static function kebabToSnakeCase(string $input): string
  {
    return str_replace('-', '_', $input);
  }

  /**
   * Converts a kebab case string to camel case.
   *
   * @param string $input The kebab case string.
   * @return string The camel case string.
   */
  public static function convertKebabToCamelCase(string $input): string
  {
    return static::kebabToCamelCase($input);
  }

  /**
   * Converts a kebab case string to camel case.
   *
   * @param string $input The kebab case string.
   * @return string The camel case string.
   * @deprecated Use convertKebabToCamelCase(). Scheduled for removal in 0.13.0.
   */
  public static function kebabToCamelCase(string $input): string
  {
    $tokens = explode('-', $input);
    $output = '';

    foreach ($tokens as $index => $token)
    {
      $word = strtolower($token);
      if ($index !== 0)
      {
        $word = ucfirst($word);
      }

      $output .= $word;
    }

    return $output;
  }

  /**
   * Converts a kebab case string to pascal case.
   *
   * @param string $input The kebab case string.
   * @return string The pascal case string.
   */
  public static function convertKebabToPascal(string $input): string
  {
    return static::kebabToPascal($input);
  }

  /**
   * Converts a kebab case string to pascal case.
   *
   * @param string $input The kebab case string.
   * @return string The pascal case string.
   * @deprecated Use convertKebabToPascal(). Scheduled for removal in 0.13.0.
   */
  public static function kebabToPascal(string $input): string
  {
    return ucfirst(self::convertKebabToCamelCase($input));
  }

  /**
   * Returns the kebab case of this text.
   *
   * @return string The kebab case of the text.
   */
  public function toKebabCase(): string
  {
    return $this->kebabCase();
  }

  /**
   * Returns the kebab case of this text.
   *
   * @return string The kebab case of the text.
   * @deprecated Use toKebabCase(). Scheduled for removal in 0.13.0.
   */
  public function kebabCase(): string
  {
    $tokens = preg_split('/[\W_]/', $this->value);
    if (false === $tokens)
    {
      return '';
    }

    $output = [];

    foreach ($tokens as $token)
    {
      $output[] = strtolower($token);
    }

    return implode('-', $output);
  }

  /**
   * Returns the snake case of the word.
   *
   * @return string The snake case of the word.
   */
  public function toSnakeCase(): string
  {
    return $this->snakeCase();
  }

  /**
   * Returns the snake case of the word.
   *
   * @return string The snake case of the word.
   * @deprecated Use toSnakeCase(). Scheduled for removal in 0.13.0.
   */
  public function snakeCase(): string
  {
    $tokens = preg_split('/\W/', $this->value);
    if (false === $tokens)
    {
      return '';
    }

    $output = [];

    foreach ($tokens as $token)
    {
      $output[] = strtolower($token);
    }

    return implode('_', $output);
  }

  /**
   * Returns the pascal case of the word.
   *
   * @return string The pascal case of the word.
   */
  public function toPascalCase(): string
  {
    return $this->pascalCase();
  }

  /**
   * Returns the pascal case of the word.
   *
   * @return string The pascal case of the word.
   * @deprecated Use toPascalCase(). Scheduled for removal in 0.13.0.
   */
  public function pascalCase(): string
  {
    $tokens = preg_split('/[\W_]/', $this->value);
    if (false === $tokens)
    {
      return '';
    }

    $output = [];
    foreach ($tokens as $token)
    {
      $output[] = ucfirst($token);
    }

    return implode('', $output);
  }

  /**
   * Returns the title case of the word.
   *
   * @return string
   */
  public function toTitleCase(): string
  {
    return $this->titleCase();
  }

  /**
   * Returns the title case of the word.
   *
   * @return string
   * @deprecated Use toTitleCase(). Scheduled for removal in 0.13.0.
   */
  public function titleCase(): string
  {
    $tokens = preg_split('/[\W_]/', $this->value);
    if (false === $tokens)
    {
      return '';
    }

    $output = [];
    foreach ($tokens as $token)
    {
      $output[] = ucfirst($token);
    }

    return implode(' ', $output);
  }

  /**
   * Returns the camel case of the word.
   *
   * @return string The camel case of the word.
   */
  public function toCamelCase(): string
  {
    return $this->camelCase();
  }

  /**
   * Returns the camel case of the word.
   *
   * @return string The camel case of the word.
   * @deprecated Use toCamelCase(). Scheduled for removal in 0.13.0.
   */
  public function camelCase(): string
  {
    return lcfirst($this->toPascalCase());
  }

  /**
   * Returns the sentence case of the word.
   *
   * @return string The sentence case of the word.
   */
  public function toSentenceCase(): string
  {
    return $this->sentenceCase();
  }

  /**
   * Returns the sentence case of the word.
   *
   * @return string The sentence case of the word.
   * @deprecated Use toSentenceCase(). Scheduled for removal in 0.13.0.
   */
  public function sentenceCase(): string
  {
    $tokens = preg_split('/[!.?]/', $this->value);
    if (false === $tokens)
    {
      return '';
    }

    $output = [];
    foreach ($tokens as $token)
    {
      $output[] = strtolower($token);
    }

    $output = implode(' ', $output);
    return ucfirst($output);
  }

  /**
   * Returns the plural form of the word.
   *
   * @return string The plural form of the word.
   */
  public function getPluralForm(): string
  {
    return Plural::pluralize($this->value);
  }

  /**
   * Returns the singular form of the word.
   *
   * @return string The singular form of the word.
   */
  public function getSingularForm(?string $prefixArticle = null): string
  {
    $output = Plural::singularize($this->value);
    $vowels = ['a', 'e', 'i', 'o', 'u'];

    if ($prefixArticle && in_array(strtolower($output[0]), $vowels)) {
      $output = match($prefixArticle) {
          'a' => "an ",
          'A' => "An ",
          'the' => "the ",
          'The' => "The ",
          default => "$prefixArticle "
        } . "$output";
    }

    return trim($output);
  }

  /**
   * Determines whether a string of text ends with
   *
   * @return bool True if the text ends with punctuation, false otherwise.
   */
  public function endsWithPunctuation(): bool
  {
    return (bool)preg_match('/[!?.]$/', $this->value);
  }

  /**
   * Adds terminal punctuation to given text.
   *
   * @param string $terminator The terminating punctuation. Default is '.'.
   * @return string The text with terminal punctuation.
   */
  public function terminate(string $terminator = '.'): string
  {
    if (!in_array($terminator, ['.', '!', '?']))
    {
      $terminator = '.';
    }

    return $this->endsWithPunctuation() ? $this->value : "$this->value$terminator";
  }

  /**
   * @inheritDoc
   */
  public function __toString(): string
  {
    return $this->value;
  }
}