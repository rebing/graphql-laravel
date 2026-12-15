<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Contracts;

/**
 * A directive changing an input value before it's validated by the rules of the field.
 *
 * Used for VARIABLE_DEFINITION, ARGUMENT_DEFINITION, INPUT_FIELD_DEFINITION,
 * INPUT_OBJECT and SCALAR, provided that there is a value.
 */
interface InputDirective
{
    /**
     * May be called multiple times for the same value, thus must not have side effects.
     *
     * @param array<string,mixed> $directiveArgs
     */
    public function transformInput(mixed $value, array $directiveArgs): mixed;
}
