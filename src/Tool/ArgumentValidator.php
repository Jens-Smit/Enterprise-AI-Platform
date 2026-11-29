<?php

declare(strict_types=1);

namespace App\Tool;

/**
 * Validates tool arguments against the JSON-schema subset used by the built-in tools:
 * object with properties of type string/integer/number/boolean, required, enum,
 * minLength/maxLength, minimum/maximum, format=email. Unknown properties are rejected.
 */
final class ArgumentValidator
{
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

        foreach ($arguments as $key => $_) {
            if (!\is_string($key) || !isset($properties[$key])) {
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
            $value = $arguments[$name];
            $type = $rules['type'] ?? 'string';
            $ok = match ($type) {
                'string' => \is_string($value),
                'integer' => \is_int($value),
                'number' => \is_int($value) || \is_float($value),
                'boolean' => \is_bool($value),
                default => false,
            };
            if (!$ok) {
                $errors[] = \sprintf('Parameter "%s" muss vom Typ %s sein.', $name, (string) $type);
                continue;
            }
            if (isset($rules['enum']) && \is_array($rules['enum']) && !\in_array($value, $rules['enum'], true)) {
                $errors[] = \sprintf('Parameter "%s" hat einen unzulässigen Wert.', $name);
            }
            if (\is_string($value)) {
                $len = mb_strlen($value);
                if (isset($rules['minLength']) && $len < (int) $rules['minLength']) {
                    $errors[] = \sprintf('Parameter "%s" ist zu kurz.', $name);
                }
                if (isset($rules['maxLength']) && $len > (int) $rules['maxLength']) {
                    $errors[] = \sprintf('Parameter "%s" ist zu lang (max. %d Zeichen).', $name, (int) $rules['maxLength']);
                }
                if ('email' === ($rules['format'] ?? null) && false === filter_var($value, \FILTER_VALIDATE_EMAIL)) {
                    $errors[] = \sprintf('Parameter "%s" ist keine gültige E-Mail-Adresse.', $name);
                }
            }
            if (\is_int($value) || \is_float($value)) {
                if (isset($rules['minimum']) && $value < $rules['minimum']) {
                    $errors[] = \sprintf('Parameter "%s" ist zu klein.', $name);
                }
                if (isset($rules['maximum']) && $value > $rules['maximum']) {
                    $errors[] = \sprintf('Parameter "%s" ist zu groß.', $name);
                }
            }
        }

        return $errors;
    }
}
