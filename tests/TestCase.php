<?php

declare(strict_types=1);

namespace Noxem\Tests;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase as Base;

abstract class TestCase extends Base
{
    public const KEY = '0123456789abcdef0123456789abcdef';

    /** O mesmo que `schemaErrors`, para testes que estendem outra classe base. */
    public static function schemaErrorsFor(array $event): array
    {
        return self::schemaErrors($event);
    }

    /** Erros do esquema v1 (lista vazia quando o evento é válido). */
    protected static function schemaErrors(array $event): array
    {
        $validator = new Validator();
        $schema = json_decode((string) file_get_contents(__DIR__ . '/../resources/event-v1.schema.json'));
        $data = json_decode((string) json_encode($event));
        $result = $validator->validate($data, $schema);
        if ($result->isValid()) {
            return [];
        }
        $error = $result->error();
        return [$error === null ? 'inválido' : (new \Opis\JsonSchema\Errors\ErrorFormatter())->formatOutput($error, 'basic')];
    }
}
