<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Codegen\Writer;

use Smithy\Client\Endpoint\Bytecode\Compiler\BytecodeSourceGenerator;

/**
 * PHP code generation writer with indentation management and import tracking.
 */
final class PhpCodeWriter
{
    /** Maximum width for generated declarations. */
    public const MAX_GENERATED_LINE_WIDTH = 120;

    /**
     * Default docblock text width. 117 characters of content plus the
     * three-character ` * ` prefix yields a 120-column budget.
     */
    public const DOC_WRAP_WIDTH = 117;

    private string $buffer = '';
    private int $indentLevel = 0;
    private string $indentString = '    ';

    /** @var array<string, string> FQCN => short name */
    private array $imports = [];

    /** @var array<string, string> Same-namespace FQCN => short name */
    private array $sameNamespaceReferences = [];

    private string $namespace = '';

    public function __construct(string $namespace = '')
    {
        $this->namespace = $namespace;
    }

    /**
     * Add a use import statement.
     *
     * @param string $fqcn Fully-qualified class name
     * @param string|null $alias Optional alias
     *
     * @return void
     */
    public function addImport(string $fqcn, ?string $alias = null): void
    {
        if (str_starts_with($fqcn, '\\')) {
            $fqcn = ltrim($fqcn, '\\');
        }

        $fqcnNamespace = $this->extractNamespace($fqcn);
        $fqcnShortName = $this->extractShortName($fqcn);
        if ($fqcnNamespace === $this->namespace) {
            $this->sameNamespaceReferences[$fqcn] = $fqcnShortName;
            if ($alias === null || $alias === $fqcnShortName) {
                return;
            }
        }

        $shortName = $alias ?? $fqcnShortName;
        $this->imports[$fqcn] = $shortName;
    }

    /**
     * Add an import and return the name that should reference it.
     *
     * When the class's short name is already imported or reserved, a unique
     * alias derived from `$aliasBase` is used.
     *
     * @param list<string> $reservedNames
     */
    public function addImportReference(
        string $fqcn,
        string $aliasBase,
        array $reservedNames = []
    ): string
    {
        $fqcn = \ltrim($fqcn, '\\');
        if (isset($this->imports[$fqcn])) {
            return $this->imports[$fqcn];
        }
        if (isset($this->sameNamespaceReferences[$fqcn])) {
            return $this->sameNamespaceReferences[$fqcn];
        }

        $usedNames = [];
        foreach ([
            ...\array_values($this->imports),
            ...\array_values($this->sameNamespaceReferences),
            ...$reservedNames
        ] as $usedName) {
            $usedNames[\strtolower($usedName)] = true;
        }
        $shortName = $this->extractShortName($fqcn);
        $reference = $shortName;
        if (isset($usedNames[\strtolower($reference)])) {
            $reference = $aliasBase;
            $suffix = 2;
            while (isset($usedNames[\strtolower($reference)])) {
                $reference = $aliasBase . $suffix;
                ++$suffix;
            }
        }

        $this->addImport(
            $fqcn,
            $reference === $shortName ? null : $reference
        );

        return $reference;
    }

    /**
     * Write a line of code (with automatic indentation).
     */
    public function writeLine(string $line = ''): self
    {
        if ($line === '') {
            $this->buffer .= "\n";
        } else {
            $this->buffer .= $this->indent() . $line . "\n";
        }
        return $this;
    }

    /**
     * Write text without a trailing newline.
     */
    public function write(string $text): self
    {
        if ($this->buffer === '' || str_ends_with($this->buffer, "\n")) {
            $this->buffer .= $this->indent();
        }
        $this->buffer .= $text;
        return $this;
    }

    /**
     * Open a block (write line + increase indent).
     */
    public function openBlock(string $line): self
    {
        $this->writeLine($line);
        $this->indentLevel++;
        return $this;
    }

    /**
     * Close a block (decrease indent + write closing line).
     */
    public function closeBlock(string $line = '}'): self
    {
        $this->indentLevel--;
        $this->writeLine($line);
        return $this;
    }

    /**
     * Increase indentation level.
     */
    public function indent(): string
    {
        return str_repeat($this->indentString, $this->indentLevel);
    }

    /**
     * Push indent level.
     */
    public function pushIndent(): self
    {
        $this->indentLevel++;
        return $this;
    }

    /**
     * Pop indent level.
     */
    public function popIndent(): self
    {
        $this->indentLevel--;
        return $this;
    }

    /**
     * Write a PHPDoc comment block.
     *
     * Each input line is soft-wrapped at {@see DOC_WRAP_WIDTH} chars,
     * breaking on whitespace so no word crosses the boundary. Lines that
     * are already inside the budget pass through unchanged. Empty
     * strings and pre-wrapped short lines (paragraph breaks, `@param`
     * tags, etc.) are emitted verbatim so callers stay in control of
     * paragraph structure.
     *
     * Each `"` is written as `&quot;` when the double quotes of the
     * block sit in more than one tag section, so that no string hides a
     * tag line; see {@see quotesSpanTagSections()}.
     *
     * @param string[] $lines
     */
    public function writeDocBlock(array $lines): self
    {
        $lines = \str_replace('*/', '* /', $lines);
        $wrapped = self::wrapDocLines($lines);
        if (self::quotesSpanTagSections($wrapped)) {
            // Escape, then wrap again: `&quot;` is longer than `"`.
            $wrapped = self::wrapDocLines(
                \str_replace('"', '&quot;', $lines)
            );
        }

        $this->writeLine('/**');
        foreach ($wrapped as $line) {
            $this->writeLine($line === '' ? ' *' : ' * ' . $line);
        }
        $this->writeLine(' */');

        return $this;
    }

    /**
     * Render a supported value as a PHP source literal.
     */
    public static function exportLiteral(mixed $value): string
    {
        if ($value === null
            || \is_bool($value)
            || \is_int($value)
            || \is_float($value)
            || \is_string($value)
        ) {
            return \var_export($value, true);
        }
        if (!\is_array($value)) {
            throw new \InvalidArgumentException(
                'Cannot export unsupported PHP literal value'
            );
        }

        $parts = [];
        $isList = \array_is_list($value);
        foreach ($value as $key => $member) {
            $prefix = $isList
                ? ''
                : self::exportLiteral($key) . ' => ';
            $parts[] = $prefix . self::exportLiteral($member);
        }

        return '[' . \implode(', ', $parts) . ']';
    }

    /**
     * Write a generated class declaration.
     *
     * @param list<string> $interfaces
     */
    public function writeClassDeclaration(
        string $declaration,
        array $interfaces = []
    ): self
    {
        if ($interfaces === []) {
            return $this->writeLine($declaration);
        }

        $singleLine = $declaration
            . ' implements '
            . \implode(', ', $interfaces);
        if (\strlen($singleLine) <= self::MAX_GENERATED_LINE_WIDTH) {
            return $this->writeLine($singleLine);
        }

        $this->writeLine($declaration . ' implements');
        $this->pushIndent();
        $lastIndex = \count($interfaces) - 1;
        foreach ($interfaces as $index => $interface) {
            $suffix = $index === $lastIndex ? '' : ',';
            $this->writeLine($interface . $suffix);
        }
        $this->popIndent();

        return $this;
    }

    /**
     * Word-wrap a docblock line at `$width` chars, breaking on
     * whitespace. Returns the input as a single-element list when it
     * already fits or contains no whitespace break point.
     *
     * The break scan uses `strrpos` on a `$width + 1` prefix so the
     * boundary is the last space that keeps the emitted line at or
     * below the budget. Falls back to a hard split at the boundary
     * only when the prefix has no whitespace at all - rare enough
     * (`URL`s, single tokens) that a mid-word break is acceptable.
     * The hard split moves before a `&quot;` that starts in the last
     * five characters before the boundary, so that a quote that
     * {@see writeDocBlock()} escaped stays whole.
     *
     * @return list<string>
     */
    public static function wrapDocLine(string $text, int $width = self::DOC_WRAP_WIDTH): array
    {
        if (\strlen($text) <= $width) {
            return [$text];
        }

        // A `@param` tag only parses when its type and `$name` share a line,
        // so the first break may not come before the end of `$name`.
        $minBreak = 0;
        $nameStart = \str_starts_with($text, '@param ')
            ? \strpos($text, ' $')
            : false;
        if ($nameStart !== false) {
            $nameEnd = \strpos($text, ' ', $nameStart + 2);
            if ($nameEnd === false) {
                return [$text];
            }

            $minBreak = $nameEnd;
        }

        $lines = [];
        $remaining = $text;
        while (\strlen($remaining) > $width) {
            $breakAt = \strrpos(\substr($remaining, 0, $width + 1), ' ');
            if ($breakAt === false || $breakAt === 0) {
                // The search starts after the first character, so the
                // split point stays above 0.
                $entity = \strpos(
                    $remaining,
                    '&quot;',
                    \max(1, $width - 5)
                );
                $breakAt = $entity !== false && $entity < $width
                    ? $entity
                    : $width;
            }
            if ($breakAt < $minBreak) {
                $breakAt = $minBreak;
            }
            $minBreak = 0;
            $lines[] = \substr($remaining, 0, $breakAt);
            $remaining = \ltrim(\substr($remaining, $breakAt));
        }
        if ($remaining !== '') {
            $lines[] = $remaining;
        }
        return $lines;
    }

    /**
     * Wrap each docblock line with {@see wrapDocLine()}.
     *
     * @param string[] $lines
     *
     * @return list<string>
     */
    private static function wrapDocLines(array $lines): array
    {
        $wrapped = [];
        foreach ($lines as $line) {
            \array_push($wrapped, ...self::wrapDocLine($line));
        }

        return $wrapped;
    }

    /**
     * Whether double quotes appear in more than one tag section.
     *
     * A tag section is the description, or a tag line with the lines up
     * to the next tag line. phpstan/phpdoc-parser can read a `"` up to
     * the next `"` as one string, also over line ends (its Doctrine
     * annotation string token). A tag line inside such a string
     * is text to the parser, and its tag is lost. That needs a `"` before
     * the tag line and a `"` on or after it, so a block whose double
     * quotes all sit in one section keeps every tag.
     *
     * @param list<string> $lines Docblock lines as written.
     */
    private static function quotesSpanTagSections(array $lines): bool
    {
        $section = 0;
        $sectionsWithQuote = [];
        foreach ($lines as $line) {
            if (\str_starts_with(\ltrim($line), '@')) {
                $section++;
            }
            if (\str_contains($line, '"')) {
                $sectionsWithQuote[$section] = true;
            }
        }

        return \count($sectionsWithQuote) > 1;
    }

    /**
     * Generate the complete file content including header, namespace, imports.
     */
    public function toFileContent(): string
    {
        $output = "<?php\n\n";
        $output .= BytecodeSourceGenerator::LICENSE_HEADER . "\n\n";
        $output .= "declare(strict_types=1);\n\n";

        if ($this->namespace !== '') {
            $output .= "namespace {$this->namespace};\n\n";
        }

        if (!empty($this->imports)) {
            ksort($this->imports);
            foreach ($this->imports as $fqcn => $shortName) {
                $shortNameFromFqcn = $this->extractShortName($fqcn);
                if ($shortName !== $shortNameFromFqcn) {
                    $output .= "use {$fqcn} as {$shortName};\n";
                } else {
                    $output .= "use {$fqcn};\n";
                }
            }
            $output .= "\n";
        }

        $output .= $this->buffer;

        return self::removeTrailingCommas($output);
    }

    /**
     * Remove trailing commas from generated arrays and argument lists.
     */
    private static function removeTrailingCommas(string $source): string
    {
        $tokens = \token_get_all($source);
        $output = '';
        $tokenCount = \count($tokens);

        foreach ($tokens as $index => $token) {
            if ($token !== ',') {
                $output .= \is_array($token) ? $token[1] : $token;

                continue;
            }

            $nextIndex = $index + 1;
            while ($nextIndex < $tokenCount) {
                $next = $tokens[$nextIndex];
                if (\is_array($next)
                    && \in_array(
                        $next[0],
                        [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT],
                        true
                    )
                ) {
                    ++$nextIndex;

                    continue;
                }

                break;
            }

            $next = $tokens[$nextIndex] ?? null;
            if ($next !== ']' && $next !== ')') {
                $output .= ',';
            }
        }

        return $output;
    }

    /**
     * Get just the body buffer (no header/imports).
     */
    public function getBuffer(): string
    {
        return $this->buffer;
    }

    /**
     * Reset the writer state.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->buffer = '';
        $this->indentLevel = 0;
        $this->imports = [];
        $this->sameNamespaceReferences = [];
    }

    private function extractNamespace(string $fqcn): string
    {
        $lastSlash = strrpos($fqcn, '\\');
        if ($lastSlash === false) {
            return '';
        }
        return substr($fqcn, 0, $lastSlash);
    }

    private function extractShortName(string $fqcn): string
    {
        $lastSlash = strrpos($fqcn, '\\');
        if ($lastSlash === false) {
            return $fqcn;
        }
        return substr($fqcn, $lastSlash + 1);
    }
}
