<?php

declare(strict_types=1);

namespace App\Tool;

/**
 * Runtime validation of tool arguments against a strict subset of JSON Schema (P1.3).
 *
 * Supported subset (validated at tool registration, see assertSchema()):
 * - object: type, properties, required, additionalProperties (bool)
 * - property types: string, integer, number, boolean, array, object
 * - string: minLength, maxLength, format=email, enum
 * - number/integer: minimum, maximum, enum
 * - array: items (single supported type), minItems, maxItems
 * - enum on scalar values
 *
 * Anything else is rejected when the schema is registered — unsupported keywords are
 * never silently ignored. No automatic type conversion: "3" is not a valid integer.
 */
final class ArgumentValidator
{
    private const OBJECT_KEYWORDS = ['type', 'properties', 'required', 'additionalProperties', 'description'];
    private const PROPERTY_KEYWORDS = ['type', 'description', 'enum', 'minLength', 'maxLength', 'format', 'minimum', 'maximum', 'items', 'minItems', 'maxItems', 'properties', 'required', 'additionalProperties'];
    private const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    /**
     * Validates a tool schema at registration time. Must be called once per tool so that
     * programming errors surface at build time instead of silently weakening validation.
     *
     * @param array<string, mixed> $schema
     *
     * @throws \LogicException when the schema uses unsupported or malformed constructs
     */
    public function assertSchema(array $schema): void
    {
        if ('object' !== ($schema['type'] ?? null)) {
            throw new \LogicException('Tool schemas must be of type "object" at the top level.');
        }
        foreach (array_keys($schema) as $keyword) {
            if (!\in_array($keyword, self::OBJECT_KEYWORDS, true)) {
                throw new \LogicException(\sprintf('Unsupported JSON-schema keyword "%s" in tool schema (supported: %s).', (string) $keyword, implode(', ', self::OBJECT_KEYWORDS)));
            }
        }
        if (!\is_array($schema['properties'] ?? null)) {
            throw new \LogicException('Tool schema must declare a "properties" object.');
        }
        if (null !== ($schema['required'] ?? null) && !\is_array($schema['required'])) {
            throw new \LogicException('"required" must be an array of property names.');
        }
        if (null !== ($schema['additionalProperties'] ?? null) && !\is_bool($schema['additionalProperties'])) {
            throw new \LogicException('"additionalProperties" must be a boolean in tool schemas.');
        }
        foreach ($schema['properties'] as $name => $rules) {
            if (!\is_string($name) || !\is_array($rules)) {
                throw new \LogicException('Tool schema properties must be name => rule-object pairs.');
            }
            $this->assertPropertySchema((string) $name, $rules);
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<mixed>         $arguments
     *
     * @return list<string> validation errors
     */
    public function validate(array $schema, array $arguments): array
    {
        $errors = [];
        /** @var array<string, array<string, mixed>> $properties */
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = \is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $additionalProperties = $schema['additionalProperties'] ?? true;

        foreach ($arguments as $key => $_) {
            if (!\is_string($key) || (!\array_key_exists($key, $properties) && false === $additionalProperties)) {
                $errors[] = \sprintf('Unbekannter Parameter "%s".', (string) $key);
            }
        }
        foreach ($required as $name) {
            if (!\array_key_exists($name, $arguments) || null === $arguments[$name] || '' === $arguments[$name]) {
                $errors[] = \sprintf('Pflichtparameter "%s" fehlt.', $name);
            }
        }
        foreach ($properties as $name => $rules) {
            if (!\array_key_exists($name, $arguments) || null === $arguments[$name]) {
                continue;
            }
            foreach ($this->validateValue((string) $name, $arguments[$name], $rules) as $error) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $rules
     *
     * @return list<string>
     */
    private function validateValue(string $path, mixed $value, array $rules): array
    {
        $type = $rules['type'] ?? 'string';
        $ok = match ($type) {
            'string' => \is_string($value),
            'integer' => \is_int($value),
            'number' => \is_int($value) || \is_float($value),
            'boolean' => \is_bool($value),
            'array' => \is_array($value) && array_is_list($value),
            'object' => \is_array($value),
            default => false,
        };
        if (!$ok) {
            return [\sprintf('Parameter "%s" muss vom Typ %s sein.', $path, (string) $type)];
        }

        if (isset($rules['enum']) && \is_array($rules['enum']) && !\in_array($value, $rules['enum'], true)) {
            return [\sprintf('Parameter "%s" hat einen unzulässigen Wert.', $path)];
        }
        if (\is_string($value)) {
            return $this->validateString($path, $value, $rules);
        }
        if (\is_int($value) || \is_float($value)) {
            return $this->validateNumber($path, $value, $rules);
        }
        if (\is_array($value) && 'array' === $type) {
            \assert(array_is_list($value));

            return $this->validateArray($path, $value, $rules);
        }
        if (\is_array($value) && 'object' === $type) {
            return $this->validate($rules, $value);
        }

        return [];
    }

    /**
     * @param array<string, mixed> $rules
     *
     * @return list<string>
     */
    private function validateString(string $path, string $value, array $rules): array
    {
        $errors = [];
        $len = mb_strlen($value);
        if (isset($rules['minLength']) && $len < (int) $rules['minLength']) {
            $errors[] = \sprintf('Parameter "%s" ist zu kurz.', $path);
        }
        if (isset($rules['maxLength']) && $len > (int) $rules['maxLength']) {
            $errors[] = \sprintf('Parameter "%s" ist zu lang (max. %d Zeichen).', $path, (int) $rules['maxLength']);
        }
        if ('email' === ($rules['format'] ?? null) && false === filter_var($value, \FILTER_VALIDATE_EMAIL)) {
            $errors[] = \sprintf('Parameter "%s" ist keine gültige E-Mail-Adresse.', $path);
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $rules
     *
     * @return list<string>
     */
    private function validateNumber(string $path, int|float $value, array $rules): array
    {
        $errors = [];
        if (isset($rules['minimum']) && $value < $rules['minimum']) {
            $errors[] = \sprintf('Parameter "%s" ist zu klein.', $path);
        }
        if (isset($rules['maximum']) && $value > $rules['maximum']) {
            $errors[] = \sprintf('Parameter "%s" ist zu groß.', $path);
        }

        return $errors;
    }

    /**
     * @param list<mixed>          $value
     * @param array<string, mixed> $rules
     *
     * @return list<string>
     */
    private function validateArray(string $path, array $value, array $rules): array
    {
        $errors = [];
        if (isset($rules['minItems']) && \count($value) < (int) $rules['minItems']) {
            $errors[] = \sprintf('Parameter "%s" enthält zu wenige Einträge.', $path);
        }
        if (isset($rules['maxItems']) && \count($value) > (int) $rules['maxItems']) {
            $errors[] = \sprintf('Parameter "%s" enthält zu viele Einträge (max. %d).', $path, (int) $rules['maxItems']);
        }
        $itemRules = $rules['items'] ?? null;
        if (!\is_array($itemRules)) {
            return $errors;
        }
        foreach ($value as $i => $item) {
            foreach ($this->validateValue(\sprintf('%s[%d]', $path, $i), $item, $itemRules) as $error) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $rules
     */
    private function assertPropertySchema(string $name, array $rules): void
    {
        foreach (array_keys($rules) as $keyword) {
            if (!\in_array($keyword, self::PROPERTY_KEYWORDS, true)) {
                throw new \LogicException(\sprintf('Unsupported JSON-schema keyword "%s" for property "%s" (supported: %s).', (string) $keyword, $name, implode(', ', self::PROPERTY_KEYWORDS)));
            }
        }
        $type = $rules['type'] ?? null;
        if (!\in_array($type, self::TYPES, true)) {
            throw new \LogicException(\sprintf('Property "%s" must declare one of the supported types: %s.', $name, implode(', ', self::TYPES)));
        }
        if (isset($rules['enum']) && !\is_array($rules['enum'])) {
            throw new \LogicException(\sprintf('"enum" of property "%s" must be an array.', $name));
        }
        if ('array' === $type && isset($rules['items']) && !\is_array($rules['items'])) {
            throw new \LogicException(\sprintf('"items" of array property "%s" must be a type object.', $name));
        }
        if ('array' === $type && isset($rules['items'])) {
            $this->assertPropertySchema($name.'[]', $rules['items']);
        }
        if ('object' === $type) {
            $this->assertSchema($rules);
        }
    }
}
