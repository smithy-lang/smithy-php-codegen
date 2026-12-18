<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Codegen\Generator;

use Smithy\Codegen\CodegenSettings;
use Smithy\Codegen\Model\SensitiveShapeDetector;
use Smithy\Codegen\Model\SmithyModel;
use Smithy\Codegen\PhpSymbolProvider;
use Smithy\Codegen\PhpSymbolProviderInterface;
use Smithy\Codegen\PhpType;
use Smithy\Codegen\Writer\PhpCodeWriter;

/**
 * Generates PHP union types from Smithy union shapes.
 *
 * Smithy unions become an abstract readonly class with:
 * - A private constructor (prevents external subclassing)
 * - Static factory methods for each variant
 * - Separate files for each variant class (PSR-4 compliant)
 *
 * Generated file structure:
 *   Payload.php              - abstract readonly class with factory methods
 *   PayloadStringValue.php   - final readonly class extending Payload
 *   PayloadIntValue.php      - final readonly class extending Payload
 */
final class UnionGenerator
{
    private const RESERVED_FACTORY_METHODS = [
        '__construct',
        'create',
        'createByIndex',
        'getMemberIndex',
        'getSchema',
        'jsonSerialize',
        'schema',
        'serialize',
        'tag',
        'unknown',
        'value'
    ];

    private readonly SensitiveShapeDetector $sensitiveShapeDetector;

    /** @var array<string, array<string, array{factory: string, class: string}>>|null */
    private ?array $variantNames = null;

    /**
     * Names that the union base class file uses for its member classes.
     *
     * @var array<string, string>
     */
    private array $memberClassReferences = [];

    /**
     * @internal
     */
    public function __construct(
        private readonly SmithyModel $model,
        private readonly PhpSymbolProviderInterface $symbolProvider,
        private readonly CodegenSettings $settings,
        ?SensitiveShapeDetector $sensitiveShapeDetector = null
    )
    {
        $this->sensitiveShapeDetector = $sensitiveShapeDetector
            ?? new SensitiveShapeDetector($model);
    }

    /**
     * Generate PHP code for a union shape.
     *
     * Returns multiple GeneratedFile instances: one for the abstract base class
     * and one for each variant subclass.
     *
     * @param string $shapeId Fully-qualified shape ID
     * @return list<GeneratedFile>
     */
    public function generate(string $shapeId): array
    {
        $shape = $this->model->getShape($shapeId);
        if ($shape === null) {
            throw new \InvalidArgumentException("Shape not found: {$shapeId}");
        }

        if (($shape['type'] ?? '') !== 'union') {
            throw new \InvalidArgumentException(
                "Shape {$shapeId} is not a union"
            );
        }

        $variantNames = $this->allocateVariantNames($shapeId);
        $files = [];

        // Generate the abstract base class
        $files[] = $this->generateBaseClass($shapeId, $variantNames);

        // Generate each variant as a separate file
        $members = $this->model->getMembers($shapeId);
        $className = $this->symbolProvider->toShortClassName($shapeId);

        $memberIndex = 0;
        foreach ($members as $memberName => $memberDef) {
            $files[] = $this->generateVariantClass(
                $shapeId,
                $memberName,
                $memberDef,
                $className,
                $variantNames[$memberName]['class'],
                $memberIndex
            );
            $memberIndex++;
        }

        // Generate the Unknown variant
        $files[] = $this->generateUnknownVariant($shapeId, $className);

        return $files;
    }

    /** @param array<string, array{factory: string, class: string}> $variantNames */
    private function generateBaseClass(
        string $shapeId,
        array $variantNames
    ): GeneratedFile
    {
        $className = $this->symbolProvider->toShortClassName($shapeId);
        $category = $this->model->categorizeShape($shapeId);
        $namespace = $this->settings->resolveNamespace($category);
        $outputDir = $this->settings->resolveOutputDir($category);

        $writer = new PhpCodeWriter($namespace);

        // Add imports
        $writer->addImport('Smithy\\Core\\Shape\\UnionInterface');
        $writer->addImport('Smithy\\Core\\Shape\\Utils\\ArrayShapeSerializer');
        $writer->addImport('Smithy\\Core\\Serde\\ShapeSerializerInterface');
        $writer->addImport('Smithy\\Core\\Shape\\ShapeType');

        // Register modeled member imports first. A member type may have the
        // short name `Schema`, and the model class keeps that name. The
        // runtime unit class and a modeled class can share a short name, so
        // the second of the two gets an alias. No import takes the name of
        // a class that this file declares or names.
        $fileClassNames = [
            $className,
            ...\array_column($variantNames, 'class'),
            $className . 'Unknown'
        ];
        $this->memberClassReferences = [];
        foreach ($this->model->getMembers($shapeId) as $memberName => $member) {
            $phpType = $this->symbolProvider->toMemberType(
                $shapeId,
                $memberName
            );
            $fqcns = [];
            if ($phpType->requiresImport() && $phpType->fqcn !== null) {
                $fqcns[] = \ltrim($phpType->fqcn, '\\');
            }
            // create() builds the structures and unions in a list or map.
            $elementId = $this->collectionElementTarget(
                $member['target'] ?? null
            );
            if ($elementId !== null) {
                $fqcns[] = \ltrim(
                    $this->symbolProvider->toClassName($elementId),
                    '\\'
                );
            }
            foreach ($fqcns as $fqcn) {
                $this->memberClassReferences[$fqcn] ??=
                    $writer->addImportReference(
                        $fqcn,
                        $this->shortName($fqcn) . 'Shape',
                        $this->namesOfOtherClasses(
                            $namespace,
                            $fqcn,
                            $fileClassNames
                        )
                    );
            }
        }
        $schemaClass = $writer->addImportReference(
            'Smithy\\Core\\Serde\\Schema',
            'SmithySchema',
            [$className, ...\array_column($variantNames, 'class')]
        );
        // A member class can have the short name of the service-level
        // `Schemas` class too, so that class is also registered after the
        // member classes.
        $schemasClass = $writer->addImportReference(
            $this->settings->namespace . '\\Schemas',
            'ServiceSchemas',
            $fileClassNames
        );

        $withSensitiveStringable =
            $this->sensitiveShapeDetector->containsSensitiveData($shapeId);
        $jsonSerializable = null;
        $sensitiveStringableTrait = null;
        if ($withSensitiveStringable) {
            $jsonSerializable = $writer->addImportReference(
                'JsonSerializable',
                'PhpJsonSerializable',
                [$className, ...\array_column($variantNames, 'class')]
            );
            $sensitiveStringableTrait = $writer->addImportReference(
                'Smithy\\Core\\Shape\\SensitiveStringableTrait',
                'SmithySensitiveStringableTrait',
                $fileClassNames
            );
        }

        // Write doc comment
        $documentation = $this->model->getTrait(
            $shapeId,
            'smithy.api#documentation'
        );
        if ($documentation !== null) {
            $cleanDoc = $this->cleanDocumentation((string) $documentation);
            $writer->writeDocBlock([$cleanDoc]);
        }

        // Open the abstract class - implements UnionInterface, which extends
        // SerializableShapeInterface for the universal `serialize()` entry
        // point. The variant-dispatching body is concrete (lives on the
        // abstract base) so every variant inherits it. active-variant
        // accessors stay abstract since they vary per variant.
        $interfaces = ['UnionInterface'];
        if ($jsonSerializable !== null) {
            $interfaces[] = $jsonSerializable;
        }
        $writer->writeClassDeclaration(
            "abstract readonly class {$className}",
            $interfaces
        );
        $writer->openBlock('{');

        if ($sensitiveStringableTrait !== null) {
            $writer->writeLine("use {$sensitiveStringableTrait};");
            $writer->writeLine();
        }

        // Public shape-ID constant for typed lookups (logging, metrics,
        // type registries) that need the Smithy ID without a schema load.
        // Inherited by every variant subclass.
        $writer->writeLine(
            "public const SHAPE_ID = '" . \addslashes($shapeId) . "';"
        );
        $writer->writeLine();

        // No per-class Schema cache here. The generated union base is an
        // `abstract readonly class`, and PHP 8.2+ propagates `readonly`
        // to every property - including static ones - which the engine
        // then rejects at declare time ("Static property ... cannot be
        // readonly"). The `Schemas::foo()` factory this class proxies to
        // already carries its own isset-guard + memoized static, so a
        // second local cache layer would be pure overhead anyway.

        // Abstract active-variant methods from UnionInterface.
        $writer->writeLine('abstract public function getMemberIndex(): int;');
        $writer->writeLine();
        $writer->writeLine('abstract public function tag(): string;');
        $writer->writeLine();
        $writer->writeLine('abstract public function value(): mixed;');
        $writer->writeLine();

        // Universal `serialize()` entry point - concrete on the base class
        // so every variant inherits the same dispatch into
        // `serializeUnion()`.
        $writer->writeDocBlock([
            'Serialize the shape to the desired wire format.',
            '',
            '@return void'
        ]);
        $writer->writeLine(
            'public function serialize(ShapeSerializerInterface $serializer, '
            . 'int $idx): void'
        );
        $writer->openBlock('{');
        $writer->writeLine(
            '$serializer->serializeUnion(self::schema(), $this, $idx);'
        );
        $writer->closeBlock();
        $writer->writeLine();

        // Static factory methods
        $this->writeFactoryMethods(
            $writer,
            $shapeId,
            $className,
            $variantNames
        );

        // schema() method
        $this->writeSchemaMethod(
            $writer,
            $shapeId,
            $schemaClass,
            $schemasClass
        );
        $writer->writeLine();

        // create() method for internal deserialization
        $this->writeCreateMethod(
            $writer,
            $shapeId,
            $className,
            $variantNames
        );
        $this->writeCreateByIndexMethod(
            $writer,
            $shapeId,
            $className,
            $variantNames
        );

        // Close the abstract class
        $writer->closeBlock();

        $filePath = $outputDir . DIRECTORY_SEPARATOR . $className . '.php';

        return new GeneratedFile(
            path: $filePath,
            content: $writer->toFileContent()
        );
    }

    /**
     * @param array<string, mixed> $memberDef
     */
    private function generateVariantClass(
        string $shapeId,
        string $memberName,
        array $memberDef,
        string $baseClassName,
        string $variantClassName,
        int $memberIndex
    ): GeneratedFile
    {
        $category = $this->model->categorizeShape($shapeId);
        $namespace = $this->settings->resolveNamespace($category);
        $outputDir = $this->settings->resolveOutputDir($category);

        $phpType = $this->symbolProvider->toMemberType($shapeId, $memberName);
        $writer = new PhpCodeWriter($namespace);

        // Import the value type under a name that neither this class nor
        // the base class takes.
        $typeHint = $phpType->typeHint;
        $docType = $phpType->docType;
        if ($phpType->requiresImport() && $phpType->fqcn !== null) {
            $fqcn = \ltrim($phpType->fqcn, '\\');
            $shortName = $this->shortName($fqcn);
            $reference = $writer->addImportReference(
                $fqcn,
                $shortName . 'Shape',
                $this->namesOfOtherClasses(
                    $namespace,
                    $fqcn,
                    [$variantClassName, $baseClassName]
                )
            );
            $typeHint = $this->withClassReference(
                $typeHint,
                $shortName,
                $reference
            );
            $docType = $docType === null
                ? null
                : $this->withClassReference($docType, $shortName, $reference);
        }

        // Doc comment
        $traits = $memberDef['traits'] ?? [];
        $memberDoc = $traits['smithy.api#documentation'] ?? null;
        if ($memberDoc !== null) {
            $writer->writeDocBlock([(string) $memberDoc]);
        }

        $writer->writeLine("/** @internal */");
        $writer->writeLine(
            "final readonly class {$variantClassName} extends {$baseClassName}"
        );
        $writer->openBlock('{');
        $valueDocType = $docType !== null && $docType !== $typeHint
            ? $docType
            : null;
        if ($valueDocType !== null) {
            $writer->writeDocBlock(["@param {$valueDocType} \$value"]);
        }
        $writer->writeLine(
            "public function __construct(public {$typeHint} \$value) {}"
        );
        $writer->writeLine();
        $writer->writeLine('public function getMemberIndex(): int');
        $writer->openBlock('{');
        $writer->writeLine("return {$memberIndex};");
        $writer->closeBlock();
        $writer->writeLine();
        $writer->writeLine('public function tag(): string');
        $writer->openBlock('{');
        $writer->writeLine("return '{$memberName}';");
        $writer->closeBlock();
        $writer->writeLine();
        if ($valueDocType !== null) {
            $writer->writeDocBlock(["@return {$valueDocType}"]);
        }
        $writer->writeLine("public function value(): {$typeHint}");
        $writer->openBlock('{');
        $writer->writeLine('return $this->value;');
        $writer->closeBlock();
        $writer->closeBlock();

        $filePath = $outputDir
            . DIRECTORY_SEPARATOR
            . $variantClassName
            . '.php';

        return new GeneratedFile(
            path: $filePath,
            content: $writer->toFileContent()
        );
    }

    private function generateUnknownVariant(
        string $shapeId,
        string $baseClassName
    ): GeneratedFile
    {
        $category = $this->model->categorizeShape($shapeId);
        $namespace = $this->settings->resolveNamespace($category);
        $outputDir = $this->settings->resolveOutputDir($category);

        $variantClassName = $baseClassName . 'Unknown';

        $writer = new PhpCodeWriter($namespace);

        $writer->writeDocBlock(['Unknown variant for forward-compatibility.']);
        $writer->writeLine("/** @internal */");
        $writer->writeClassDeclaration(
            "final readonly class {$variantClassName} extends {$baseClassName}"
        );
        $writer->openBlock('{');
        $writer->writeLine(
            'public function __construct('
            . 'private string $unknownTag, '
            . 'private mixed $unknownValue'
            . ') {}'
        );
        $writer->writeLine();
        $writer->writeLine('public function getMemberIndex(): int');
        $writer->openBlock('{');
        $writer->writeLine('return -1;');
        $writer->closeBlock();
        $writer->writeLine();
        $writer->writeLine('public function tag(): string');
        $writer->openBlock('{');
        $writer->writeLine('return $this->unknownTag;');
        $writer->closeBlock();
        $writer->writeLine();
        $writer->writeLine('public function value(): mixed');
        $writer->openBlock('{');
        $writer->writeLine('return $this->unknownValue;');
        $writer->closeBlock();
        $writer->closeBlock();

        $filePath = $outputDir
            . DIRECTORY_SEPARATOR
            . $variantClassName
            . '.php';

        return new GeneratedFile(
            path: $filePath,
            content: $writer->toFileContent()
        );
    }

    /**
     * @param array<string, array{factory: string, class: string}> $variantNames
     */
    private function writeFactoryMethods(
        PhpCodeWriter $writer,
        string $shapeId,
        string $className,
        array $variantNames
    ): void
    {
        $members = $this->model->getMembers($shapeId);

        foreach ($members as $memberName => $memberDef) {
            $phpType = $this->symbolProvider->toMemberType(
                $shapeId,
                $memberName
            );
            $factoryName = $variantNames[$memberName]['factory'];
            $variantClassName = $variantNames[$memberName]['class'];
            // generateBaseClass() imported the member class.
            $typeHint = $this->withMemberClassReference(
                $phpType,
                $phpType->typeHint
            );
            $docType = $phpType->docType === null
                ? null
                : $this->withMemberClassReference($phpType, $phpType->docType);

            // Write documentation
            $traits = $memberDef['traits'] ?? [];
            $memberDoc = $traits['smithy.api#documentation'] ?? null;
            $docLines = $memberDoc !== null ? [(string) $memberDoc] : [];
            if ($docType !== null && $docType !== $typeHint) {
                if ($docLines !== []) {
                    $docLines[] = '';
                }
                $docLines[] = "@param {$docType} \$value";
            }
            if ($docLines !== []) {
                $writer->writeDocBlock($docLines);
            }

            $writer->writeLine(
                "public static function {$factoryName}("
                . "{$typeHint} \$value): self"
            );
            $writer->openBlock('{');
            $writer->writeLine("return new {$variantClassName}(\$value);");
            $writer->closeBlock();
            $writer->writeLine();
        }

        // Unknown factory
        $writer->writeDocBlock(
            ['Create an unknown variant for forward-compatibility.']
        );
        $writer->writeLine(
            "public static function unknown(string \$tag, mixed \$value): self"
        );
        $writer->openBlock('{');
        $writer->writeLine("return new {$className}Unknown(\$tag, \$value);");
        $writer->closeBlock();
        $writer->writeLine();
    }

    /**
     * Emit `public static function schema(): Schema` as a thin proxy onto
     * `Schemas::foo()`. The `Schemas::foo()` factory already carries its
     * own isset-guarded static, so this method just forwards.
     *
     * Unlike the struct proxy in {@see StructureGenerator::writeSchemaMethod},
     * we do NOT declare a per-class `$SCHEMA` static here - the union base
     * is an `abstract readonly class`, and PHP 8.2+ propagates `readonly`
     * to every property including statics, which the engine rejects at
     * declare time ("Static property ... cannot be readonly").
     *
     * `$schemasClass` is the name under which the file imports the
     * service-level `Schemas` class.
     *
     * @return void
     */
    private function writeSchemaMethod(
        PhpCodeWriter $writer,
        string $shapeId,
        string $schemaClass,
        string $schemasClass
    ): void
    {
        $className = $this->symbolProvider->toShortClassName($shapeId);
        $methodName = lcfirst($className);

        $writer->writeDocBlock(['Get the shape schema.']);
        $writer->writeLine("public static function schema(): {$schemaClass}");
        $writer->openBlock('{');
        $writer->writeLine("return {$schemasClass}::{$methodName}();");
        $writer->closeBlock();
        $writer->writeLine();

        $writer->writeDocBlock(['Get the shape schema for this instance.']);
        $writer->writeLine("public function getSchema(): {$schemaClass}");
        $writer->openBlock('{');
        $writer->writeLine('return self::schema();');
        $writer->closeBlock();
    }


    /**
     * @param array<string, array{factory: string, class: string}> $variantNames
     */
    private function writeCreateMethod(
        PhpCodeWriter $writer,
        string $shapeId,
        string $className,
        array $variantNames
    ): void
    {
        $members = $this->model->getMembers($shapeId);

        $writer->writeLine();
        $writer->writeDocBlock([
            'Create a union variant from a tag and value.',
            '',
            '@param string $tag The variant name',
            '@param mixed $value The variant value',
            '@return self'
        ]);
        $writer->writeLine('public static function create(string $tag, mixed $value): self');
        $writer->openBlock('{');
        $writer->writeLine('return match ($tag) {');
        $writer->pushIndent();

        foreach ($members as $memberName => $memberDef) {
            $writer->writeLine(
                "'{$memberName}' => "
                . $this->buildVariantConstructionExpression(
                    $shapeId,
                    $memberName,
                    $memberDef,
                    $variantNames[$memberName]['class']
                )
                . ','
            );
        }

        $writer->writeLine(
            "default => new {$className}Unknown(\$tag, \$value),"
        );
        $writer->popIndent();
        $writer->writeLine('};');
        $writer->closeBlock();
    }

    /**
     * @param array<string, array{factory: string, class: string}> $variantNames
     */
    private function writeCreateByIndexMethod(
        PhpCodeWriter $writer,
        string $shapeId,
        string $className,
        array $variantNames
    ): void
    {
        $members = $this->model->getMembers($shapeId);

        $writer->writeLine();
        $writer->writeDocBlock([
            'Create a known union variant from its schema member index.',
            '',
            '@param int $index The variant member index',
            '@param mixed $value The variant value',
            '@return self'
        ]);
        $writer->writeLine(
            'public static function createByIndex(int $index, mixed $value): self'
        );
        $writer->openBlock('{');
        $writer->writeLine('return match ($index) {');
        $writer->pushIndent();

        $index = 0;
        foreach ($members as $memberName => $memberDef) {
            $writer->writeLine(
                "{$index} => "
                . $this->buildVariantConstructionExpression(
                    $shapeId,
                    $memberName,
                    $memberDef,
                    $variantNames[$memberName]['class']
                )
                . ','
            );
            $index++;
        }

        $writer->writeLine(
            "default => throw new \\InvalidArgumentException("
            . "'Unknown {$className} variant index: ' . \$index),"
        );
        $writer->popIndent();
        $writer->writeLine('};');
        $writer->closeBlock();
    }

    /**
     * Build a direct generated union variant construction expression.
     *
     * @param array<string, mixed> $memberDef
     */
    private function buildVariantConstructionExpression(
        string $shapeId,
        string $memberName,
        array $memberDef,
        string $variantClass
    ): string
    {
        $targetId = $memberDef['target'] ?? null;
        $targetType = $targetId !== null
            ? $this->model->getShapeType($targetId)
            : null;

        if ($targetType === 'structure' || $targetType === 'union') {
            $targetClass = $this->memberClassReference($targetId);
            $value = "\$value instanceof {$targetClass}"
                . " ? \$value"
                . " : ArrayShapeSerializer::fromArray("
                . "{$targetClass}::class, \$value)";

            return "new {$variantClass}({$value})";
        }

        if ($targetType === 'list' || $targetType === 'map') {
            $value = $this->collectionConstructionExpression(
                $targetId,
                '$value',
                1
            );
            if ($value !== null) {
                return "new {$variantClass}({$value})";
            }
        }

        if ($targetType === 'boolean') {
            return "new {$variantClass}((bool) \$value)";
        }

        if (\in_array(
            $targetType,
            ['integer', 'long', 'short', 'byte'],
            true
        )) {
            return "new {$variantClass}((int) \$value)";
        }

        if (\in_array($targetType, ['float', 'double'], true)) {
            return "new {$variantClass}((float) \$value)";
        }

        if ($targetType === 'enum' || $targetType === 'intEnum') {
            $targetClass = $this->memberClassReference($targetId);
            $value = "\$value instanceof {$targetClass}"
                . " ? \$value"
                . " : {$targetClass}::fromValue(\$value)";

            return "new {$variantClass}({$value})";
        }

        return "new {$variantClass}(\$value)";
    }

    /**
     * Build the expression that turns each array element of a list or map
     * into its structure or union, at each depth, as
     * `ArrayShapeSerializer::fromArray()` does for the same data. A list
     * keeps no keys. An element that is not an array, such as an object or
     * a null of a sparse list, stays as it is. Returns null when the
     * elements hold no structure or union.
     */
    private function collectionConstructionExpression(
        ?string $targetId,
        string $variable,
        int $depth
    ): ?string
    {
        if ($targetId === null) {
            return null;
        }

        $targetType = $this->model->getShapeType($targetId);
        if ($targetType === 'structure' || $targetType === 'union') {
            $targetClass = $this->memberClassReference($targetId);

            return "\\is_array({$variable})"
                . " ? ArrayShapeSerializer::fromArray("
                . "{$targetClass}::class, {$variable})"
                . " : {$variable}";
        }

        if ($targetType !== 'list' && $targetType !== 'map') {
            return null;
        }

        $element = "\$v{$depth}";
        $elementExpression = $this->collectionConstructionExpression(
            $this->collectionMemberTarget($targetId),
            $element,
            $depth + 1
        );
        if ($elementExpression === null) {
            return null;
        }

        $map = "\\array_map(static fn(mixed {$element}): mixed => "
            . "{$elementExpression}, {$variable})";
        if ($targetType === 'list') {
            $map = "\\array_values({$map})";
        }

        return "\\is_array({$variable}) ? {$map} : {$variable}";
    }

    /**
     * Return the structure or union at the end of a list or map target,
     * through nested lists and maps, or null when there is none.
     */
    private function collectionElementTarget(?string $targetId): ?string
    {
        $type = $targetId === null
            ? null
            : $this->model->getShapeType($targetId);
        if ($type !== 'list' && $type !== 'map') {
            return null;
        }

        $elementId = $this->collectionMemberTarget($targetId);
        $elementType = $elementId === null
            ? null
            : $this->model->getShapeType($elementId);
        if ($elementType === 'structure' || $elementType === 'union') {
            return $elementId;
        }

        return $this->collectionElementTarget($elementId);
    }

    /**
     * Return the target of the member of a list or of the value of a map.
     */
    private function collectionMemberTarget(string $targetId): ?string
    {
        $shape = $this->model->getShape($targetId);
        $key = $this->model->getShapeType($targetId) === 'list'
            ? 'member'
            : 'value';
        $target = $shape[$key]['target'] ?? null;

        return \is_string($target) ? $target : null;
    }

    /**
     * Name that the union base class file uses for the class of a target.
     */
    private function memberClassReference(string $targetId): string
    {
        $fqcn = \ltrim($this->symbolProvider->toClassName($targetId), '\\');

        return $this->memberClassReferences[$fqcn]
            ?? $this->symbolProvider->toShortClassName($targetId);
    }

    /**
     * Put the name from {@see $memberClassReferences} into a type text.
     */
    private function withMemberClassReference(
        PhpType $phpType,
        string $type
    ): string
    {
        if ($phpType->fqcn === null) {
            return $type;
        }
        $fqcn = \ltrim($phpType->fqcn, '\\');
        $shortName = $this->shortName($fqcn);

        return $this->withClassReference(
            $type,
            $shortName,
            $this->memberClassReferences[$fqcn] ?? $shortName
        );
    }

    /**
     * Put the name that a file uses for a class into a type text that
     * names the class by its short name.
     */
    private function withClassReference(
        string $type,
        string $shortName,
        string $reference
    ): string
    {
        if ($reference === $shortName) {
            return $type;
        }

        return (string) \preg_replace(
            '/(?<![\w\\\\])' . \preg_quote($shortName, '/') . '(?![\w\\\\])/',
            $reference,
            $type
        );
    }

    /**
     * Return the class names of a union file that an import of `$fqcn`
     * must not take. A name of `$fqcn` itself is no clash, so a member
     * that targets its own union keeps its plain name.
     *
     * @param list<string> $classNames classes in `$namespace`
     * @return list<string>
     */
    private function namesOfOtherClasses(
        string $namespace,
        string $fqcn,
        array $classNames
    ): array
    {
        return \array_values(\array_filter(
            $classNames,
            static fn(string $name): bool => \strcasecmp(
                \ltrim($namespace . '\\' . $name, '\\'),
                $fqcn
            ) !== 0
        ));
    }

    private function shortName(string $fqcn): string
    {
        $position = \strrpos($fqcn, '\\');

        return $position === false ? $fqcn : \substr($fqcn, $position + 1);
    }

    /** @return array<string, array{factory: string, class: string}> */
    private function allocateVariantNames(string $shapeId): array
    {
        return $this->allVariantNames()[$shapeId] ?? [];
    }

    /**
     * Name the variants of every union in the model once, in sorted shape
     * ID order, so each variant class name is unique across the model and
     * the same whichever union is generated first.
     *
     * A variant class name avoids every structure, enum and union class
     * name, the short name of the runtime unit class (a union file can
     * import that class), every union's `Unknown` variant, and every
     * variant named before it. On a clash it gains a `Variant` suffix
     * until it is free.
     *
     * @return array<string, array<string, array{factory: string, class: string}>>
     */
    private function allVariantNames(): array
    {
        if ($this->variantNames !== null) {
            return $this->variantNames;
        }

        $unionIds = \array_keys($this->model->getUnionShapes());
        \sort($unionIds);

        $usedClassNames = $this->shapeClassNames();
        $unitName = $this->symbolProvider->toShortClassName(
            PhpSymbolProvider::UNIT_SHAPE_ID
        );
        $usedClassNames[\strtolower($unitName)] = true;
        foreach ($unionIds as $unionId) {
            $name = $this->symbolProvider->toShortClassName($unionId) . 'Unknown';
            $usedClassNames[\strtolower($name)] = true;
        }

        $variantNames = [];
        foreach ($unionIds as $unionId) {
            $variantNames[$unionId] = $this->allocateUnionVariantNames(
                $unionId,
                $usedClassNames
            );
        }

        return $this->variantNames = $variantNames;
    }

    /**
     * @param array<string, true> $usedClassNames Lowercase class names
     *     already taken. Each allocated variant class name is added.
     * @return array<string, array{factory: string, class: string}>
     */
    private function allocateUnionVariantNames(
        string $shapeId,
        array &$usedClassNames
    ): array
    {
        $className = $this->symbolProvider->toShortClassName($shapeId);
        $usedMethodNames = [];
        foreach (self::RESERVED_FACTORY_METHODS as $methodName) {
            $usedMethodNames[\strtolower($methodName)] = true;
        }

        $names = [];
        foreach ($this->model->getMembers($shapeId) as $memberName => $_) {
            $factoryName = $this->symbolProvider->toPropertyName($memberName);
            while (isset($usedMethodNames[\strtolower($factoryName)])) {
                $factoryName .= 'Value';
            }
            $usedMethodNames[\strtolower($factoryName)] = true;
            $variantClassName = $className . \ucfirst($factoryName);
            while (isset($usedClassNames[\strtolower($variantClassName)])) {
                $variantClassName .= 'Variant';
            }
            $usedClassNames[\strtolower($variantClassName)] = true;
            $names[$memberName] = [
                'factory' => $factoryName,
                'class' => $variantClassName
            ];
        }

        return $names;
    }

    /**
     * Return the lowercase short class names of every structure, enum and
     * union shape in the model.
     *
     * @return array<string, true>
     */
    private function shapeClassNames(): array
    {
        $names = [];
        $shapes = $this->model->getStructureShapes()
            + $this->model->getEnumShapes()
            + $this->model->getUnionShapes();
        foreach (\array_keys($shapes) as $shapeId) {
            $name = $this->symbolProvider->toShortClassName($shapeId);
            $names[\strtolower($name)] = true;
        }

        return $names;
    }

    private function cleanDocumentation(string $text): string
    {
        $text = strip_tags($text);
        $text = preg_replace('/\s+/', ' ', $text)
            ?? throw new \RuntimeException('Unable to collapse documentation whitespace.');
        return trim($text);
    }
}
