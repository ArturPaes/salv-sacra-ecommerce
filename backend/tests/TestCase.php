<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Trava de segurança: os testes nunca podem rodar contra o banco de
     * desenvolvimento/produção (RefreshDatabase apaga todas as tabelas).
     */
    protected function setUp(): void
    {
        parent::setUp();

        $conexao = config('database.default');
        $banco = (string) config("database.connections.{$conexao}.database");

        if (! str_ends_with($banco, '_test') && $banco !== ':memory:') {
            throw new RuntimeException(
                "Testes abortados: o banco \"{$banco}\" não é um banco de testes (deve terminar em _test)."
            );
        }
    }
}
