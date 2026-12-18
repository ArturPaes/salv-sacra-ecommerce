<?php

namespace Tests\Feature;

use App\Http\Controllers\ConfiguracaoController;
use App\Models\Configuracao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConfiguracaoSegredosDbTest extends TestCase
{
    use RefreshDatabase;

    private function salvar(array $dados): array
    {
        $resp = (new ConfiguracaoController())->updateBatch(Request::create('/x', 'PUT', $dados));
        return $resp->getData(true);
    }

    public function test_token_gravado_criptografado_e_lido_em_texto_puro(): void
    {
        Configuracao::set('mercadopago_access_token', 'APP_USR-segredo-1234', 'pagamento');

        $bruto = DB::table('configuracoes')->where('chave', 'mercadopago_access_token')->value('valor');
        $this->assertStringStartsWith('enc:', $bruto);
        $this->assertStringNotContainsString('segredo', $bruto);
        $this->assertSame('APP_USR-segredo-1234', Configuracao::where('chave', 'mercadopago_access_token')->value('valor'));
        $this->assertSame('APP_USR-segredo-1234', Configuracao::get('mercadopago_access_token'));
    }

    public function test_pluck_e_all_tambem_descriptografam(): void
    {
        Configuracao::set('melhor_envio_sandbox_token', 'sandbox-ABCD');

        $a = Configuracao::whereIn('chave', ['melhor_envio_sandbox_token'])->pluck('valor', 'chave');
        $this->assertSame('sandbox-ABCD', $a['melhor_envio_sandbox_token']);

        $b = Configuracao::all()->pluck('valor', 'chave');
        $this->assertSame('sandbox-ABCD', $b['melhor_envio_sandbox_token']);
    }

    public function test_valor_legado_em_texto_puro_continua_legivel(): void
    {
        DB::table('configuracoes')->updateOrInsert(['chave' => 'melhor_envio_token'], ['valor' => 'legado-abcd']);
        $this->assertSame('legado-abcd', Configuracao::where('chave', 'melhor_envio_token')->value('valor'));
    }

    public function test_api_devolve_token_mascarado(): void
    {
        $r = $this->salvar(['mercadopago_access_token' => 'APP_USR-segredo-9876', 'nome_loja' => 'Salv Sacra']);

        $this->assertSame('••••••••9876', $r['configuracoes']['mercadopago_access_token']);
        $this->assertSame('Salv Sacra', $r['configuracoes']['nome_loja']);

        $index = (new ConfiguracaoController())->index()->getData(true);
        $this->assertSame('••••••••9876', $index['mercadopago_access_token']);
    }

    public function test_valor_mascarado_ou_vazio_mantem_token_atual(): void
    {
        $this->salvar(['melhor_envio_token' => 'token-original-ABCD']);
        $this->salvar(['melhor_envio_token' => '••••••••ABCD']);
        $this->salvar(['melhor_envio_token' => '']);

        $this->assertSame('token-original-ABCD', Configuracao::get('melhor_envio_token'));

        $this->salvar(['melhor_envio_token' => 'token-novo-WXYZ']);
        $this->assertSame('token-novo-WXYZ', Configuracao::get('melhor_envio_token'));
    }

    public function test_chaves_fora_da_lista_sao_ignoradas(): void
    {
        $this->salvar(['password' => 'x', 'chave_inventada' => 'y', 'nome_loja' => 'Ok']);

        $this->assertNull(Configuracao::find('password'));
        $this->assertNull(Configuracao::find('chave_inventada'));
        $this->assertSame('Ok', Configuracao::get('nome_loja'));
    }
}
