<?php

namespace Tests\Unit;

use App\Models\Configuracao;
use Tests\TestCase;

/**
 * Valida criptografia/máscara no model sem consultar tabelas.
 */
class ConfiguracaoSegredosTest extends TestCase
{
    public function test_nao_criptografa_duas_vezes(): void
    {
        $c = new Configuracao(['chave' => 'melhor_envio_token']);
        $c->valor = 'abc';
        $uma = $c->getAttributes()['valor'];
        $c->valor = $uma;
        $this->assertSame($uma, $c->getAttributes()['valor']);
        $this->assertSame('abc', $c->valor);
    }

    public function test_chave_comum_nao_e_criptografada(): void
    {
        $c = new Configuracao(['chave' => 'nome_loja']);
        $c->valor = 'Salv Sacra';
        $this->assertSame('Salv Sacra', $c->getAttributes()['valor']);
    }

    public function test_mascara(): void
    {
        $this->assertSame('••••••••1234', Configuracao::mascarar('APP_USR-xxxx-1234'));
        $this->assertSame('', Configuracao::mascarar(null));
    }
}
