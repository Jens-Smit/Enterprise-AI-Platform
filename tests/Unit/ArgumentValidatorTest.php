<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Tool\ArgumentValidator;
use PHPUnit\Framework\TestCase;

final class ArgumentValidatorTest extends TestCase
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'to' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254],
            'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10],
            'priority' => ['type' => 'string', 'enum' => ['low', 'high']],
            'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
        ],
        'required' => ['to', 'subject'],
        'additionalProperties' => false,
    ];

    public function testValidArguments(): void
    {
        self::assertSame([], (new ArgumentValidator())->validate(self::SCHEMA, ['to' => 'a@b.de', 'subject' => 'Hallo', 'priority' => 'low', 'count' => 3]));
    }

    public function testViolationsAreReported(): void
    {
        $errors = (new ArgumentValidator())->validate(self::SCHEMA, ['to' => 'keine-mail', 'subject' => 'viel zu langer Betreff', 'priority' => 'urgent', 'count' => 9, 'cc' => 'x@y.de']);

        self::assertGreaterThanOrEqual(5, \count($errors), implode(' | ', $errors));
    }

    public function testMissingRequiredAndWrongType(): void
    {
        $errors = (new ArgumentValidator())->validate(self::SCHEMA, ['subject' => 123]);

        self::assertNotEmpty($errors);
        self::assertGreaterThanOrEqual(2, \count($errors));
    }

    public function testSchemaRegistrationRejectsUnknownKeywords(): void
    {
        $schema = self::SCHEMA;
        $schema['properties']['to']['pattern'] = '^.*$';

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('pattern');
        (new ArgumentValidator())->assertSchema($schema);
    }

    public function testSchemaRegistrationRejectsUnsupportedTypesAndMalformedRules(): void
    {
        $validator = new ArgumentValidator();

        try {
            $validator->assertSchema(['type' => 'string']);
            self::fail('non-object top level accepted');
        } catch (\LogicException) {
        }
        try {
            $validator->assertSchema(['type' => 'object', 'properties' => ['a' => ['type' => 'anyOf']]]);
            self::fail('unsupported type accepted');
        } catch (\LogicException) {
        }
        try {
            $validator->assertSchema(['type' => 'object', 'properties' => ['a' => ['type' => 'integer', 'multipleOf' => 2]]]);
            self::fail('unsupported keyword accepted');
        } catch (\LogicException $e) {
            self::assertStringContainsString('multipleOf', $e->getMessage());
        }
    }

    public function testNestedObjectsAndArraysAreValidated(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'labels' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 10], 'minItems' => 1, 'maxItems' => 3],
                'meta' => [
                    'type' => 'object',
                    'properties' => ['source' => ['type' => 'string', 'enum' => ['a', 'b']], 'depth' => ['type' => 'integer', 'minimum' => 0]],
                    'required' => ['source'],
                    'additionalProperties' => false,
                ],
            ],
            'required' => ['labels'],
            'additionalProperties' => false,
        ];
        $validator = new ArgumentValidator();

        self::assertSame([], $validator->validate($schema, ['labels' => ['x', 'y'], 'meta' => ['source' => 'a', 'depth' => 2]]));

        $errors = $validator->validate($schema, ['labels' => [], 'meta' => ['source' => 'c', 'depth' => -1, 'extra' => 1]]);
        self::assertGreaterThanOrEqual(4, \count($errors), implode(' | ', $errors));
        $errors = $validator->validate($schema, ['labels' => [123]]);
        self::assertNotEmpty($errors, 'array items must be type-checked');
    }

    public function testNoImplicitTypeConversion(): void
    {
        $schema = ['type' => 'object', 'properties' => ['count' => ['type' => 'integer', 'minimum' => 1]], 'additionalProperties' => false];
        $errors = (new ArgumentValidator())->validate($schema, ['count' => '3']);

        self::assertNotEmpty($errors, 'numeric strings must not pass as integers');
    }

    public function testAdditionalPropertiesTrueAllowsExtraKeys(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => true];
        self::assertSame([], (new ArgumentValidator())->validate($schema, ['a' => 'x', 'extra' => 1]));
    }

    public function testToolRegistryRejectsToolsWithUnsupportedSchemas(): void
    {
        $tool = new class implements \App\Tool\ToolInterface {
            public function getName(): string
            {
                return 'bad_tool';
            }

            public function getLabel(): string
            {
                return 'Bad';
            }

            public function getDescription(): string
            {
                return 'Bad tool';
            }

            public function getParameters(): array
            {
                return ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => '', 'pattern' => '^x$']], 'required' => ['a'], 'additionalProperties' => false];
            }

            public function hasExternalEffect(): bool
            {
                return false;
            }

            public function execute(\App\Tool\ToolContext $context, array $arguments): \App\Tool\ToolResult
            {
                return \App\Tool\ToolResult::denied('never');
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('pattern');
        new \App\Tool\ToolRegistry([$tool], new ArgumentValidator());
    }
}
