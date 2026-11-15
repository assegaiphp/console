<?php

namespace Assegai\Console\Core\Schematics;

use PhpToken;
use RuntimeException;

/** Renders maintained PHP templates without changing their documented contracts. */
final class PpphpSourceRenderer
{
  public function render(string $source): string
  {
    if (!extension_loaded('tokenizer')) {
      throw new RuntimeException('++PHP source generation requires the PHP tokenizer extension.');
    }
    if (!str_starts_with($source, '<?php')) {
      throw new RuntimeException('A ++PHP source template must start with <?php.');
    }
    $tokens = array_values(PhpToken::tokenize($source));
    if (($tokens[0]->id ?? null) !== T_OPEN_TAG) {
      throw new RuntimeException('A ++PHP source template must start with a PHP opening tag.');
    }
    $edits = [];
    $strictTypes = false;
    foreach ($tokens as $index => $token) {
      if ($token->id === T_DECLARE) {
        for ($cursor = $index + 1; isset($tokens[$cursor]) && $tokens[$cursor]->text !== ')'; $cursor++) {
          if ($tokens[$cursor]->id !== T_STRING || strtolower($tokens[$cursor]->text) !== 'strict_types') {
            continue;
          }
          $equals = $this->nextSignificant($tokens, $cursor + 1);
          $value = $this->nextSignificant($tokens, $equals + 1);
          if (($tokens[$equals]->text ?? '') !== '=' || !in_array($tokens[$value]->text ?? '', ['0', '1'], true)) {
            throw new RuntimeException('The strict_types declaration must have a literal value.');
          }
          $strictTypes = true;
          if ($tokens[$value]->text === '0') {
            $edits[$tokens[$value]->pos] = [1, '1'];
          }
        }
      }
      if (!in_array($token->id, [T_FUNCTION, T_FN], true)) {
        continue;
      }
      $errors = $this->documentedErrors($this->docComment($tokens, $index));
      if ($errors === []) {
        continue;
      }
      $name = $this->nextSignificant($tokens, $index + 1);
      if (($tokens[$name]->text ?? '') === '&') {
        $name = $this->nextSignificant($tokens, $name + 1);
      }
      if ($token->id === T_FN || ($tokens[$name]->id ?? null) !== T_STRING || strtolower($tokens[$name]->text) === '__destruct') {
        throw new RuntimeException('Checked errors in anonymous callables or destructors must be handled before they escape.');
      }
      $depth = 0;
      $parameters = false;
      $tail = $token;
      $nativeThrows = false;
      for ($cursor = $name + 1; isset($tokens[$cursor]); $cursor++) {
        $current = $tokens[$cursor];
        if (!$parameters) {
          if ($current->text === '(') {
            $depth++;
          } elseif ($current->text === ')' && --$depth === 0) {
            $parameters = true;
            $tail = $current;
          }
          continue;
        }
        if (in_array($current->text, ['{', ';'], true)) {
          if (!$nativeThrows) {
            $edits[$tail->pos + strlen($tail->text)] = [0, ' throws ' . implode(', ', $errors)];
          }
          break;
        }
        if (!$current->isIgnorable()) {
          if ($current->id === T_STRING && strtolower($current->text) === 'throws'
            && !in_array($tail->text, [':', '?', '|', '&', '(', ',', '<'], true)) {
            $nativeThrows = true;
          }
          $tail = $current;
        }
      }
    }
    if (!$strictTypes) {
      $edits[5] = [0, "\n\ndeclare(strict_types=1);"];
    }
    krsort($edits, SORT_NUMERIC);
    foreach ($edits as $position => [$length, $replacement]) {
      $source = substr_replace($source, $replacement, $position, $length);
    }
    return $source;
  }

  /** @param list<PhpToken> $tokens */
  private function nextSignificant(array $tokens, int $index): int
  {
    while (isset($tokens[$index]) && $tokens[$index]->isIgnorable()) {
      $index++;
    }
    return $index;
  }

  /** @param list<PhpToken> $tokens */
  private function docComment(array $tokens, int $function): string
  {
    $attributeDepth = 0;
    for ($index = $function - 1; $index >= 0; $index--) {
      $token = $tokens[$index];
      if ($token->text === ']') {
        $attributeDepth++;
      } elseif ($attributeDepth > 0 && ($token->text === '[' || $token->id === T_ATTRIBUTE)) {
        $attributeDepth--;
      } elseif ($attributeDepth === 0) {
        if ($token->id === T_DOC_COMMENT) {
          return $token->text;
        }
        if (!$token->isIgnorable() && !in_array($token->id, [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT], true)) {
          break;
        }
      }
    }
    return '';
  }

  /** @return list<string> */
  private function documentedErrors(string $comment): array
  {
    preg_match_all('~(?:^/\*\*|\R)[ \t]*\*?[ \t]*@throws\b[ \t]*([^\r\n]*)~', $comment, $matches);
    $identifier = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
    $separator = preg_quote('\\', '~');
    $name = '(?:' . $separator . ')?' . $identifier . '(?:' . $separator . $identifier . ')*';
    $errors = [];
    foreach ($matches[1] as $line) {
      if (preg_match('~^(' . $name . '(?:[ \t]*\|[ \t]*' . $name . ')*)(?=[ \t]|\*/|$)~', $line, $types) !== 1
        || preg_match('/^[|&<\[?]/', ltrim(substr($line, strlen($types[1]))))) {
        throw new RuntimeException('A generated @throws contract must list exception class names separated by |.');
      }
      foreach (explode('|', $types[1]) as $type) {
        $type = trim($type);
        $errors[strtolower($type)] ??= $type;
      }
    }
    return array_values($errors);
  }
}
