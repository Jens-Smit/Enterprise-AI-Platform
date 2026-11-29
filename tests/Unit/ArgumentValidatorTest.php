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
}
